<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Services\Migrator;

/**
 * database/schema.sql must be complete on its own: a fresh install runs only that file. Every migration in
 * database/migrations/ is for upgrading existing databases, so applying them all on top of a fresh schema must
 * change nothing (tables, columns, indexes, constraints, seed rows).
 */
class SchemaTest extends DbTestCase
{
    private function psql(string $db, string $sql): string
    {
        $pgBin = getenv('PG_BIN') ?: '';
        $psql = ($pgBin ? rtrim($pgBin, '/') . '/' : '') . 'psql';
        exec('LC_ALL=en_US.UTF-8 ' . escapeshellarg($psql) . ' -X -At -d ' . escapeshellarg($db) . ' -c ' . escapeshellarg($sql) . ' 2>&1', $out);
        return implode("\n", $out);
    }

    /** Structure and seed data in a comparable form. */
    private function fingerprint(string $db): array
    {
        $q = [
            'columns' => "SELECT table_name||'.'||column_name||' '||data_type||' '||COALESCE(column_default,'')||' '||is_nullable FROM information_schema.columns WHERE table_schema='public' ORDER BY 1",
            'indexes' => "SELECT indexdef FROM pg_indexes WHERE schemaname='public' ORDER BY 1",
            'constraints' => "SELECT conrelid::regclass||' '||pg_get_constraintdef(oid) FROM pg_constraint WHERE connamespace='public'::regnamespace ORDER BY 1",
            'scheduler' => "SELECT task_name||' '||interval_minutes||' '||enabled FROM scheduler_tasks ORDER BY 1",
            'zones' => "SELECT zone_id||' '||zone_name||' '||COALESCE(is_federation::text,'') FROM zones ORDER BY 1",
        ];
        $out = [];
        foreach ($q as $k => $sql) {
            $out[$k] = explode("\n", $this->psql($db, $sql));
        }
        return $out;
    }

    private function build(string $db, array $files, bool $singleTransaction = false): array
    {
        $pgBin = getenv('PG_BIN') ?: '';
        $bin = fn(string $b) => ($pgBin ? rtrim($pgBin, '/') . '/' : '') . $b;
        exec('LC_ALL=en_US.UTF-8 ' . escapeshellarg($bin('dropdb')) . ' --if-exists ' . escapeshellarg($db) . ' 2>&1');
        exec('LC_ALL=en_US.UTF-8 ' . escapeshellarg($bin('createdb')) . ' ' . escapeshellarg($db) . ' 2>&1');
        $errors = [];
        foreach ($files as $file) {
            exec(escapeshellarg($bin('psql')) . ' -X -q ' . ($singleTransaction ? '-v ON_ERROR_STOP=1 --single-transaction ' : '') . '-d ' . escapeshellarg($db) . ' -f ' . escapeshellarg($file) . ' 2>&1', $out);
            $errors = array_merge($errors, array_filter($out ?? [], fn($l) => str_contains($l, 'ERROR:')));
            $out = [];
        }
        return array_values($errors);
    }

    public function testMigrationsAddNothingToAFreshSchema(): void
    {
        $root = dirname(__DIR__, 2);
        $fresh = self::$dbName . '_fresh';
        $mig = self::$dbName . '_mig';
        $pgBin = getenv('PG_BIN') ?: '';
        try {
            // Exactly what scripts/init_db.sh does: one transaction, no migrations.
            $this->assertSame([], $this->build($fresh, [$root . '/database/schema.sql'], true), 'schema.sql loads cleanly in one transaction');
            $this->build($mig, array_merge([$root . '/database/schema.sql'], self::migrations($root)));
            $a = $this->fingerprint($fresh);
            $b = $this->fingerprint($mig);
            foreach ($a as $kind => $rows) {
                $this->assertSame([], array_values(array_diff($b[$kind], $rows)), "migrations add $kind that schema.sql lacks");
                $this->assertSame([], array_values(array_diff($rows, $b[$kind])), "schema.sql has $kind the migrations do not produce");
            }
            $this->assertTrue(count($a['columns']) > 200, 'fingerprint actually read the schema');
            $this->assertTrue(count($a['scheduler']) >= 15, 'seed rows are in schema.sql');
        } finally {
            foreach ([$fresh, $mig] as $d) {
                exec(escapeshellarg(($pgBin ? rtrim($pgBin, '/') . '/' : '') . 'dropdb') . ' --if-exists ' . escapeshellarg($d) . ' 2>&1');
            }
        }
    }
    /**
     * Issue #123: a server on 2.2.0 upgrades straight to this version through Admin -> Database. Start from the schema
     * 2.2.0 shipped, with the migrations 2.2.0 recorded and a planet left in sector 1 with a ship landed on it; the
     * Migrator must list exactly the migrations added since, apply them all, move the planet and the ship, and leave
     * the database identical in structure to a fresh install of this version.
     */
    public function testA220DatabaseUpgradesToTheFreshSchema(): void
    {
        $root = dirname(__DIR__, 2);
        $fixtures = dirname(__DIR__) . '/fixtures';
        $old = self::$dbName . '_v220';
        $fresh = self::$dbName . '_fresh';
        $pgBin = getenv('PG_BIN') ?: '';
        try {
            $this->assertSame([], $this->build($old, [$fixtures . '/schema-2.2.0.sql'], true), '2.2.0 schema loads');
            $this->assertSame([], $this->build($fresh, [$root . '/database/schema.sql'], true), 'fresh schema loads');
            // What scripts/init_db.sh and the 2.2.0 installer recorded, plus a game with a planet in sector 1.
            $recorded = array_values(array_filter(array_map('trim', file($fixtures . '/migrations-2.2.0.txt'))));
            $sql = [];
            foreach ($recorded as $name) {
                $path = $root . '/database/migrations/' . $name . '.sql';
                $this->assertTrue(is_file($path), "2.2.0 migration $name is still shipped");
                $sql[] = sprintf("INSERT INTO schema_migrations (name, checksum) VALUES ('%s', '%s')", $name, Migrator::checksum($path));
            }
            $sql[] = "INSERT INTO universe (sector_id, sector_name, zone_id, port_type, is_starbase) VALUES
                (1, 'Sol', 2, 'special', TRUE), (2, 'Fed', 2, 'none', FALSE), (3, 'Base', 1, 'none', TRUE), (4, 'Open', 1, 'ore', FALSE)";
            $sql[] = "INSERT INTO ships (ship_id, email, password_hash, character_name, ship_type, sector, hull, cloak)
                VALUES (1, 'old@example.com', 'x', 'Oldtimer', 'warship', 1, 12, 45)";
            $sql[] = "INSERT INTO planets (planet_id, planet_name, sector_id, owner) VALUES (1, 'Homeworld', 1, 1)";
            $sql[] = "UPDATE ships SET on_planet = TRUE, planet_id = 1 WHERE ship_id = 1";
            $seeded = $this->psql($old, implode("; ", $sql));
            $this->assertTrue(!str_contains($seeded, "ERROR"), $seeded);

            Database::disconnect();
            $db = new Database(['database' => array_replace(self::$config['database'], ['database' => $old])]);
            $migrator = new Migrator($db, $root);
            $new = array_values(array_diff(array_keys($migrator->files()), $recorded));
            $this->assertSame($new, $migrator->pending(), 'Admin -> Database offers exactly the migrations added since 2.2.0');
            $this->assertTrue(count($new) >= 7, '3.0.0 adds at least seven migrations');
            $result = $migrator->migrate();
            $this->assertTrue($result['success'], (string)($result['error'] ?? ''));
            $this->assertSame($new, array_column($result['results'], 'name'), 'only the new ones ran');
            $this->assertSame([], $migrator->pending());

            $row = $db->fetchOne('SELECT p.sector_id, s.sector, s.on_planet, s.hull, s.cloak, s.ship_type FROM planets p JOIN ships s ON s.planet_id = p.planet_id');
            $this->assertSame([4, 4, true, 12, 45, 'warship'], [(int)$row['sector_id'], (int)$row['sector'], (bool)$row['on_planet'], (int)$row['hull'], (int)$row['cloak'], $row['ship_type']], 'the planet moved to the only open sector, the landed ship with it, the ship kept its levels');

            $a = $this->fingerprint($fresh);
            $b = $this->fingerprint($old);
            foreach (['columns', 'indexes', 'constraints', 'scheduler', 'zones'] as $kind) {
                $this->assertSame([], array_values(array_diff($b[$kind], $a[$kind])), "the upgraded database has $kind a fresh install lacks");
                $this->assertSame([], array_values(array_diff($a[$kind], $b[$kind])), "a fresh install has $kind the upgraded database lacks");
            }
        } finally {
            Database::disconnect();
            self::$db = new Database(self::$config);
            foreach ([$old, $fresh] as $d) {
                exec(escapeshellarg(($pgBin ? rtrim($pgBin, '/') . '/' : '') . 'dropdb') . ' --if-exists ' . escapeshellarg($d) . ' 2>&1');
            }
        }
    }
}
