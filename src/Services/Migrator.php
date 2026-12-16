<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Installs database/schema.sql on an empty database and applies the files in database/migrations/ from the browser
 * (setup page and Admin -> Database), so a server needs no terminal. Applied migrations are recorded in
 * schema_migrations. Every migration is written to be re-runnable, so a server that predates the table can simply
 * apply them all once: that brings it up to date and records them.
 */
class Migrator
{
    /**
     * The order migrations are applied in (tests and scripts/npc_simulate.php use it too). New migrations go at the end;
     * a file that is missing from this list is applied after these, in name order.
     */
    public const ORDER = [
        'add_api_tokens', 'add_attack_logs', 'add_planet_economy_news', 'add_port_colonists', 'add_scheduler',
        'add_ship_types', 'add_skills', 'add_starbases', 'fix_database_setup', 'fix_planet_owner_nullable', 'add_alignment_npcs',
        'add_contraband', 'add_protection_news_rumours', 'add_password_resets', 'add_trade_routes', 'add_special_devices',
        'add_traderoute_planets', 'add_bounty_extras', 'add_game_events', 'add_milestones', 'add_team_treasury', 'add_admin_tools',
        'add_schema_migrations', 'add_realspace', 'add_ring_tier', 'add_ironman', 'add_rogue_defences', 'add_salvage', 'add_smuggling_detection', 'add_customs_stops', 'add_customs_dropoff', 'add_rounds', 'add_hall_of_fame', 'add_citadel', 'add_xenobe_swarm', 'add_cold_war', 'add_pirate_havens', 'add_asymmetric_factions', 'add_last_stand', 'add_ascension', 'add_request_metrics', 'add_turn_credit', 'add_message_deletes', 'fix_no_planets_in_sector_1', 'add_ship_refit', 'add_scarcity', 'add_ship_classes', 'add_port_snapshots', 'add_turn_reminder', 'add_upgrade_target', 'add_explored_sectors',
    ];

    /** The oldest PostgreSQL the game supports (server_version_num), and how it is shown. */
    public const MIN_POSTGRES = 160000;
    public const MIN_POSTGRES_NAME = 'PostgreSQL 16';

    /** Advisory lock key, so two admins clicking at once cannot run the same file twice in parallel. */
    private const LOCK = 7341502;

    private string $dir;

    public function __construct(private Database $db, ?string $root = null)
    {
        $root ??= dirname(__DIR__, 2);
        $this->dir = $root . '/database';
    }

    // ------------------------------------------------------------------ files

    /** @return array<string,string> migration name => path, in apply order */
    public function files(): array
    {
        $found = [];
        foreach (glob($this->dir . '/migrations/*.sql') ?: [] as $path) {
            $found[basename($path, '.sql')] = $path;
        }
        $ordered = [];
        foreach (self::ORDER as $name) {
            if (isset($found[$name])) {
                $ordered[$name] = $found[$name];
                unset($found[$name]);
            }
        }
        ksort($found);
        return $ordered + $found;
    }

    /** sha1 of a file with line endings normalised, so Windows and Linux checkouts agree. */
    public static function checksum(string $path): string
    {
        // A change detector for our own files, not a security check; schema_migrations stores these 40-character values.
        return sha1(str_replace("\r\n", "\n", (string)file_get_contents($path)));   // NOSONAR
    }

    // ------------------------------------------------------------------ state

    /** True when the public schema has any table at all: the setup page refuses to run then. */
    public function schemaInstalled(): bool
    {
        $row = $this->db->fetchOne("SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = 'public'");
        return (int)($row['c'] ?? 0) > 0;
    }

    /** True when the game's tables are missing (an empty database, or one that is not BNT's). */
    public function gameTablesMissing(): bool
    {
        return $this->db->fetchOne("SELECT to_regclass('public.ships') IS NULL AS missing")['missing'] === true;
    }

    private function trackingTableExists(): bool
    {
        return $this->db->fetchOne("SELECT to_regclass('public.schema_migrations') IS NOT NULL AS present")['present'] === true;
    }

    private function ensureTrackingTable(): void
    {
        $this->db->getConnection()->exec((string)file_get_contents($this->dir . '/migrations/add_schema_migrations.sql'));
    }

    /** @return array<string,array{name:string,checksum:string,applied_at:string}> */
    private function applied(): array
    {
        if (!$this->trackingTableExists()) {
            return [];
        }
        $rows = $this->db->fetchAll('SELECT name, checksum, applied_at FROM schema_migrations');
        return array_column($rows, null, 'name');
    }

    /**
     * Every migration file with its state: applied (and whether the file changed since), or pending.
     * @return list<array{name:string,applied:bool,applied_at:?string,changed:bool,description:string}>
     */
    public function status(): array
    {
        $applied = $this->applied();
        $out = [];
        foreach ($this->files() as $name => $path) {
            $row = $applied[$name] ?? null;
            $out[] = [
                'name' => $name,
                'applied' => $row !== null,
                'applied_at' => $row['applied_at'] ?? null,
                'changed' => $row !== null && trim((string)$row['checksum']) !== self::checksum($path),
                'description' => self::describe($path),
            ];
        }
        return $out;
    }

    /** @return list<string> names of migrations not yet recorded as applied */
    public function pending(): array
    {
        return array_values(array_map(fn($m) => $m['name'], array_filter($this->status(), fn($m) => !$m['applied'])));
    }

    /** True when this database has never recorded a migration (a server set up before tracking existed). */
    public function untracked(): bool
    {
        return $this->applied() === [];
    }

    /** First comment line of a migration file, as a one-line summary for the admin page. */
    public static function describe(string $path): string
    {
        foreach (explode("\n", str_replace("\r\n", "\n", (string)file_get_contents($path))) as $line) {
            $line = trim($line);
            if (str_starts_with($line, '--')) {
                $text = trim(ltrim($line, '-'));
                if ($text !== '' && !preg_match('/^(apply\b|safe to re-?run|run[: ]|usage|psql)/i', $text)) {
                    return mb_strlen($text) > 160 ? mb_substr($text, 0, 157) . '...' : $text;
                }
            } elseif ($line !== '') {
                break;
            }
        }
        return '';
    }

    /** The database server's version, e.g. "16.4", or null when it cannot be read. */
    public function serverVersion(): ?string
    {
        try {
            $v = $this->db->fetchOne('SHOW server_version');
        } catch (\Throwable) {
            return null;
        }
        return $v ? trim((string)preg_replace('/\s.*/', '', (string)($v['server_version'] ?? ''))) : null;
    }

    /** Why this PostgreSQL server is too old for the game, or null when it is new enough (or cannot be read). */
    public function serverTooOld(): ?string
    {
        try {
            $num = (int)($this->db->fetchOne('SHOW server_version_num')['server_version_num'] ?? 0);
        } catch (\Throwable) {
            return null;
        }
        if ($num <= 0 || $num >= self::MIN_POSTGRES) {
            return null;
        }
        return 'This database runs PostgreSQL ' . ($this->serverVersion() ?? (string)$num) . '; the game needs '
            . self::MIN_POSTGRES_NAME . ' or newer. Upgrade the database server first (docs/INSTALL.md).';
    }

    // ------------------------------------------------------------------ actions

    /**
     * Load database/schema.sql into an empty database in one transaction, then record every migration as applied
     * (schema.sql already contains them). Refuses when any table exists.
     * @return array{success: bool, error?: string, message?: string}
     */
    public function install(): array
    {
        if (($old = $this->serverTooOld()) !== null) {
            return ['success' => false, 'error' => $old];
        }
        $pdo = $this->db->getConnection();
        try {
            $pdo->beginTransaction();
            $pdo->exec('SELECT pg_advisory_xact_lock(' . self::LOCK . ')');
            if ($this->schemaInstalled()) {
                $pdo->rollBack();
                return ['success' => false, 'error' => 'The database already has tables, so the schema was not loaded. Use Admin -> Database to apply migrations instead.'];
            }
            $pdo->exec((string)file_get_contents($this->dir . '/schema.sql'));
            foreach ($this->files() as $name => $path) {
                $this->record($name, $path);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['success' => false, 'error' => 'Loading the schema failed and nothing was changed: ' . self::clean($e->getMessage())];
        }
        $tables = (int)$this->db->fetchOne("SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = 'public'")['c'];
        return ['success' => true, 'message' => "Schema installed: $tables tables created and " . count($this->files()) . ' migrations recorded as applied.'];
    }

    /**
     * Apply pending migrations in order, each in its own transaction, stopping at the first failure (later files may
     * depend on it). With $only, apply just that migration if it is pending or its file changed since it was applied.
     * @return array{success: bool, results: list<array{name:string,ok:bool,ms:int,error?:string}>, error?: string, message?: string}
     */
    public function migrate(?string $only = null): array
    {
        if (($old = $this->serverTooOld()) !== null) {
            return ['success' => false, 'results' => [], 'error' => $old];
        }
        $pdo = $this->db->getConnection();
        $this->ensureTrackingTable();
        $files = $this->files();
        $todo = $this->pending();
        if ($only !== null) {
            if (!isset($files[$only])) {
                return ['success' => false, 'results' => [], 'error' => "No migration called \"$only\""];
            }
            // One file: pending, or applied but changed since (re-runnable, so running it again is safe).
            $row = array_values(array_filter($this->status(), fn($m) => $m['name'] === $only))[0];
            $todo = !$row['applied'] || $row['changed'] ? [$only] : [];
        }
        $results = [];
        foreach ($todo as $name) {
            $start = microtime(true);
            try {
                $pdo->beginTransaction();
                $pdo->exec('SELECT pg_advisory_xact_lock(' . self::LOCK . ')');
                // Re-check under the lock: another admin may have applied it meanwhile.
                $done = $this->db->fetchOne('SELECT checksum FROM schema_migrations WHERE name = :n', ['n' => $name]);
                if (!$done || trim((string)$done['checksum']) !== self::checksum($files[$name])) {
                    $pdo->exec((string)file_get_contents($files[$name]));
                    $this->record($name, $files[$name]);
                }
                $pdo->commit();
                $results[] = ['name' => $name, 'ok' => true, 'ms' => (int)round((microtime(true) - $start) * 1000)];
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $results[] = ['name' => $name, 'ok' => false, 'ms' => (int)round((microtime(true) - $start) * 1000), 'error' => self::clean($e->getMessage())];
                $left = count($todo) - count($results);
                return ['success' => false, 'results' => $results,
                    'error' => "$name failed and was rolled back" . ($left ? "; $left later migration" . ($left === 1 ? ' was' : 's were') . ' not run' : '') . '.'];
            }
        }
        $n = count($results);
        return ['success' => true, 'results' => $results,
            'message' => $n === 0 ? 'Nothing to apply: the database is up to date.' : "Applied $n migration" . ($n === 1 ? '' : 's') . '.'];
    }

    private function record(string $name, string $path): void
    {
        $this->db->getConnection()->prepare(
            'INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (:n, :c, now())
             ON CONFLICT (name) DO UPDATE SET checksum = EXCLUDED.checksum, applied_at = EXCLUDED.applied_at'
        )->execute(['n' => $name, 'c' => self::checksum($path)]);
    }

    /** PDO messages repeat the SQLSTATE prefix; keep the PostgreSQL part. */
    private static function clean(string $message): string
    {
        return trim(preg_replace('/^SQLSTATE\[\w+\]:\s*[^:]*:\s*\d+\s*/', '', $message) ?? $message);
    }
}
