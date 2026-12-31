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
        'add_schema_migrations', 'add_realspace', 'add_ring_tier', 'add_ironman', 'add_rogue_defences', 'add_salvage', 'add_smuggling_detection', 'add_customs_stops', 'add_customs_dropoff', 'add_rounds', 'add_hall_of_fame', 'add_citadel', 'add_xenobe_swarm', 'add_cold_war', 'add_pirate_havens', 'add_asymmetric_factions', 'add_last_stand', 'add_ascension', 'add_request_metrics', 'add_turn_credit', 'add_message_deletes', 'fix_no_planets_in_sector_1', 'add_ship_refit', 'add_scarcity', 'add_ship_classes', 'add_port_snapshots', 'add_turn_reminder', 'add_upgrade_target', 'add_explored_sectors', 'add_blind_navigation', 'add_free_rebuild', 'add_planet_scans', 'add_planet_independence', 'add_missions', 'add_forced_password_reset', 'add_contacts_blocks', 'add_contact_requests', 'add_mission_settings', 'add_component_damage', 'add_combat_replay', 'add_lottery', 'add_planet_markets', 'add_self_destruct', 'add_alert_email', 'add_damage_ranking', 'add_ship_docked', 'add_ship_replaced_by', 'add_player_badges',
    ];

    /** The oldest PostgreSQL the game supports (server_version_num), and how it is shown. */
    public const MIN_POSTGRES = 160000;
    public const MIN_POSTGRES_NAME = 'PostgreSQL 16';

    /** Advisory lock key, so two admins clicking at once cannot run the same file twice in parallel. */
    private const LOCK = 7341502;

    /** Seconds a migration waits for a table lock before it gives up (config database.migration_lock_timeout). */
    public const LOCK_TIMEOUT = 10;

    /** Seconds one migration may run before PostgreSQL cancels it (config database.migration_statement_timeout). */
    public const STATEMENT_TIMEOUT = 120;

    /** A transaction must be at least this many seconds old to be listed as open (and to be ended from the admin page). */
    public const OPEN_TRANSACTION_MIN_AGE = 5;

    private string $dir;
    private int $lockTimeout;
    private int $statementTimeout;

    /**
     * @param array $options the config 'database' section; only migration_lock_timeout and migration_statement_timeout
     *                       (seconds) are read, and a missing or invalid value falls back to the default
     */
    public function __construct(private Database $db, ?string $root = null, array $options = [])
    {
        $root ??= dirname(__DIR__, 2);
        $this->dir = $root . '/database';
        $this->lockTimeout = max(1, (int)($options['migration_lock_timeout'] ?? self::LOCK_TIMEOUT));
        $this->statementTimeout = max(1, (int)($options['migration_statement_timeout'] ?? self::STATEMENT_TIMEOUT));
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
                // Never wait for ever: an ALTER TABLE queued behind a long transaction would also block every other query on
                // that table until PHP gave up. SET LOCAL ends with this transaction.
                $pdo->exec('SET LOCAL lock_timeout = ' . ($this->lockTimeout * 1000));
                $pdo->exec('SET LOCAL statement_timeout = ' . ($this->statementTimeout * 1000));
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
                $state = $e instanceof \PDOException ? (string)($e->errorInfo[0] ?? $e->getCode()) : '';
                $blockers = $state === '55P03' ? $this->openTransactions(0) : [];
                $error = match ($state) {
                    '55P03' => "$name waited {$this->lockTimeout} s for a table another connection is using and was rolled back; nothing changed. "
                        . 'Try again, or end the connection holding it below.' . self::describeBlockers($blockers),
                    '57014' => "$name ran longer than {$this->statementTimeout} s and was rolled back; nothing changed.",
                    default => self::clean($e->getMessage()),
                };
                $row = ['name' => $name, 'ok' => false, 'ms' => (int)round((microtime(true) - $start) * 1000), 'error' => $error];
                if ($blockers) {
                    $row['blockers'] = $blockers;
                }
                $results[] = $row;
                $left = count($todo) - count($results);
                return ['success' => false, 'results' => $results,
                    'error' => in_array($state, ['55P03', '57014'], true) ? $error
                        : "$name failed and was rolled back" . ($left ? "; $left later migration" . ($left === 1 ? ' was' : 's were') . ' not run' : '') . '.'];
            }
        }
        $n = count($results);
        return ['success' => true, 'results' => $results,
            'message' => $n === 0 ? 'Nothing to apply: the database is up to date.' : "Applied $n migration" . ($n === 1 ? '' : 's') . '.'];
    }

    // ------------------------------------------------------------------ open transactions

    /**
     * Other connections to this database that have had a transaction open for at least $minAgeSeconds, oldest first: the
     * usual reason a migration cannot get a table lock. Empty when they cannot be read.
     * @return list<array{pid:int,state:string,application_name:string,client_addr:string,age:int,query:string}>
     */
    public function openTransactions(int $minAgeSeconds = self::OPEN_TRANSACTION_MIN_AGE): array
    {
        try {
            $rows = $this->db->fetchAll(
                "SELECT pid, state, application_name, COALESCE(client_addr::text, '') AS client_addr,
                        EXTRACT(EPOCH FROM (now() - xact_start))::int AS age, LEFT(COALESCE(query, ''), 100) AS query
                   FROM pg_stat_activity
                  WHERE datname = current_database() AND pid <> pg_backend_pid() AND backend_type = 'client backend'
                    AND xact_start IS NOT NULL AND xact_start <= now() - interval '1 second' * " . max(0, $minAgeSeconds) . '
                  ORDER BY xact_start'
            );
        } catch (\Throwable) {
            return [];
        }
        return array_map(fn($r) => [
            'pid' => (int)$r['pid'], 'state' => (string)$r['state'], 'application_name' => (string)$r['application_name'],
            'client_addr' => (string)$r['client_addr'], 'age' => (int)$r['age'], 'query' => (string)$r['query'],
        ], $rows);
    }

    /**
     * End one of the connections openTransactions() lists (PostgreSQL rolls its transaction back). Any other pid, this
     * connection's own included, is refused.
     * @return array{success: bool, message?: string, error?: string}
     */
    public function terminate(int $pid, int $minAgeSeconds = self::OPEN_TRANSACTION_MIN_AGE): array
    {
        if (!in_array($pid, array_column($this->openTransactions($minAgeSeconds), 'pid'), true)) {
            return ['success' => false, 'error' => "Connection $pid is not a long-open transaction on this database (it may have finished already), so it was left alone."];
        }
        $ended = $this->db->fetchOne('SELECT pg_terminate_backend(:pid) AS ended', ['pid' => $pid]);
        return !empty($ended['ended'])
            ? ['success' => true, 'message' => "Connection $pid was ended and its transaction rolled back. Apply the migrations again."]
            : ['success' => false, 'error' => "PostgreSQL did not end connection $pid (the database user may not be allowed to)."];
    }

    /** A short " Blocking: ..." tail for an error message. */
    private static function describeBlockers(array $blockers): string
    {
        if (!$blockers) {
            return '';
        }
        $parts = array_map(fn($b) => "connection {$b['pid']} (" . $b['state'] . ', open ' . $b['age'] . ' s'
            . ($b['application_name'] !== '' ? ', ' . $b['application_name'] : '') . ($b['client_addr'] !== '' ? ', ' . $b['client_addr'] : '') . ')',
            array_slice($blockers, 0, 5));
        return ' Open transactions: ' . implode('; ', $parts) . '.';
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
