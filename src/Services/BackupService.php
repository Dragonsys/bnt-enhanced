<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Core\GameSchedule;
use PDO;

/**
 * Admin -> Backups and scripts/backup.php: the whole game database as one gzipped file, made and restored by PHP alone
 * (no pg_dump needed on the web server).
 *
 * A backup holds every table's rows (PostgreSQL's own JSON for each row, one line each, so every column type round-trips) and every
 * sequence's value. It is one JSON value per line: a header (format, when, the migrations applied, the tables and their
 * columns, the sequences), then for each table a {"$table": name} line followed by its rows, then an {"$end": ...} line
 * with the row counts, so a cut-short file is noticed. It is read inside one repeatable-read snapshot, so it is
 * consistent while the game runs. The database's own migration record and the request statistics are not included.
 *
 * Restoring replaces the game: it first makes a "before-restore" backup, then in one transaction drops the foreign
 * keys, empties every table, loads the rows, sets the sequences and puts the foreign keys back (which checks the data).
 * Anything wrong and nothing changes. A backup taken before later migrations restores into the newer database (new
 * columns take their defaults); one with a table, column or migration this database does not have is refused. The
 * maintenance switch and the cron marker stay as they are, and every scheduled task's clock restarts at the restore,
 * so the game does not "catch up" on the time since the backup.
 *
 * Files are named bnt-YYYYMMDD-HHMMSS-KIND.bnt.gz (KIND: manual, auto, before-restore, upload) in `backup.dir`.
 * The scheduler's backup task makes an "auto" backup every `backup.auto_hours` and keeps the newest `backup.keep`.
 */
class BackupService
{
    public const FORMAT = 'bnt-backup';
    public const VERSION = 1;

    /** Never backed up nor emptied by a restore: the migration record (it describes this database) and request statistics. */
    public const SKIP = ['schema_migrations', 'request_metrics'];

    public const KINDS = ['manual', 'auto', 'before-restore', 'upload'];

    private const BATCH = 500;

    public function __construct(private Database $db, private array $config) {}

    public function dir(): string
    {
        return rtrim((string)($this->config['backup']['dir'] ?? dirname(__DIR__, 2) . '/storage/backups'), '/\\');
    }

    /** Make the folder if needed. Null when it is ready, else why not. */
    public function prepareDir(): ?string
    {
        $dir = $this->dir();
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return "Cannot create the backup folder $dir";
        }
        if (!is_writable($dir)) {
            return "The web server cannot write to the backup folder $dir";
        }
        // In case the folder ends up under the web root: refuse web access (Apache).
        if (!is_file("$dir/.htaccess")) {
            @file_put_contents("$dir/.htaccess", "Require all denied\nDeny from all\n");
        }
        return null;
    }

    public static function validName(string $name): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,150}\.bnt\.gz$/', $name) && !str_contains($name, '..');
    }

    /** The full path of a backup in the folder, or null for a name that is not one. */
    public function path(string $name): ?string
    {
        if (!self::validName($name)) {
            return null;
        }
        $path = $this->dir() . '/' . $name;
        return is_file($path) ? $path : null;
    }

    /**
     * The backups in the folder, newest first.
     * @return list<array{name: string, size: int, kind: string, created_at: ?string, note: string, rows: ?int, tables: ?int, error: ?string}>
     */
    public function list(): array
    {
        $out = [];
        foreach (glob($this->dir() . '/*.bnt.gz') ?: [] as $path) {
            $name = basename($path);
            if (!self::validName($name)) {
                continue;
            }
            $head = $this->header($path);
            $out[] = [
                'name' => $name,
                'size' => (int)filesize($path),
                'modified' => (int)filemtime($path),
                'kind' => $head['kind'] ?? (preg_match('/-(manual|auto|before-restore|upload)\.bnt\.gz$/', $name, $m) ? $m[1] : 'manual'),
                'created_at' => $head['created_at'] ?? null,
                'note' => (string)($head['note'] ?? ''),
                'tables' => isset($head['tables']) ? count($head['tables']) : null,
                'error' => $head === null ? 'Not a BlackNova Traders backup' : null,
            ];
        }
        usort($out, fn($a, $b) => [$b['created_at'] ?? '', $b['modified'], $b['name']] <=> [$a['created_at'] ?? '', $a['modified'], $a['name']]);
        return $out;
    }

    /** A backup's header line, or null if the file is not a backup this version can read. */
    public function header(string $path): ?array
    {
        $gz = @gzopen($path, 'rb');
        if (!$gz) {
            return null;
        }
        $line = gzgets($gz, 16 * 1024 * 1024);
        gzclose($gz);
        $head = $line !== false ? json_decode($line, true) : null;
        return is_array($head) && ($head['format'] ?? null) === self::FORMAT && (int)($head['version'] ?? 0) === self::VERSION ? $head : null;
    }

    // ------------------------------------------------------------------ making a backup

    /** @return array{success: bool, name?: string, size?: int, rows?: int, tables?: int, message?: string, error?: string} */
    public function create(string $kind = 'manual', string $note = ''): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            $kind = 'manual';
        }
        if (($err = $this->prepareDir()) !== null) {
            return ['success' => false, 'error' => $err];
        }
        $name = 'bnt-' . date('Ymd-His') . "-$kind.bnt.gz";
        for ($i = 2; is_file($this->dir() . "/$name"); $i++) {
            $name = 'bnt-' . date('Ymd-His') . "-$kind-$i.bnt.gz";
        }
        $final = $this->dir() . "/$name";
        $part = "$final.part";
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        $gz = @gzopen($part, 'wb6');
        if (!$gz) {
            return ['success' => false, 'error' => "Cannot write $part"];
        }
        $rows = [];
        try {
            if ($own) {
                $pdo->exec('BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            }
            $tables = $this->tables();
            $columns = [];
            foreach ($tables as $t) {
                $columns[$t] = $this->columns($t);
            }
            $head = [
                'format' => self::FORMAT, 'version' => self::VERSION, 'kind' => $kind, 'note' => mb_substr(trim($note), 0, 200),
                'created_at' => (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.uP'), 'game_version' => (string)($this->config['game']['version'] ?? ''),
                'database' => (string)$this->db->fetchOne('SELECT current_database() AS d')['d'],
                'migrations' => $this->migrations(), 'tables' => $columns, 'sequences' => $this->sequences(),
            ];
            gzwrite($gz, json_encode($head, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            foreach ($tables as $t) {
                gzwrite($gz, json_encode(['$table' => $t]) . "\n");
                $rows[$t] = 0;
                // A whole-row reference (bnt_backup_row.*), so a column that happens to share the alias cannot stand in for the row.
                $pdo->exec('DECLARE bnt_backup NO SCROLL CURSOR FOR SELECT to_jsonb(bnt_backup_row.*)::text FROM ' . self::q($t) . ' bnt_backup_row');
                do {
                    $batch = $pdo->query('FETCH 1000 FROM bnt_backup')->fetchAll(PDO::FETCH_COLUMN);
                    if ($batch) {
                        if (in_array(null, $batch, true)) {
                            throw new \RuntimeException("a row of $t could not be read");
                        }
                        gzwrite($gz, implode("\n", $batch) . "\n");
                        $rows[$t] += count($batch);
                    }
                } while (count($batch) === 1000);
                $pdo->exec('CLOSE bnt_backup');
            }
            gzwrite($gz, json_encode(['$end' => ['rows' => $rows]]) . "\n");
            if ($own) {
                $pdo->exec('COMMIT');
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            gzclose($gz);
            @unlink($part);
            return ['success' => false, 'error' => 'Backup failed: ' . $e->getMessage()];
        }
        gzclose($gz);
        if (!@rename($part, $final)) {
            @unlink($part);
            return ['success' => false, 'error' => "Cannot save $final"];
        }
        @chmod($final, 0640);
        $total = array_sum($rows);
        return ['success' => true, 'name' => $name, 'size' => (int)filesize($final), 'rows' => $total, 'tables' => count($rows),
            'message' => "Backup $name made: " . number_format($total) . ' rows from ' . count($rows) . ' tables, ' . PerformanceMetrics::bytes((int)filesize($final))];
    }

    /** The scheduler's backup task: an automatic backup, then only the newest `backup.keep` automatic ones are kept. */
    public function autoBackup(): string
    {
        $r = $this->create('auto');
        if (!$r['success']) {
            throw new \RuntimeException($r['error']);
        }
        $pruned = $this->prune();
        return $r['message'] . ($pruned ? ", $pruned old automatic backup" . ($pruned === 1 ? '' : 's') . ' deleted' : '');
    }

    /** Delete the oldest automatic backups beyond `backup.keep`. Returns how many. */
    public function prune(): int
    {
        $keep = max(1, (int)($this->config['backup']['keep'] ?? 7));
        $auto = array_values(array_filter($this->list(), fn($b) => $b['kind'] === 'auto'));
        $n = 0;
        foreach (array_slice($auto, $keep) as $b) {
            $n += @unlink($this->dir() . '/' . $b['name']) ? 1 : 0;
        }
        return $n;
    }

    public function delete(string $name): array
    {
        $path = $this->path($name);
        if ($path === null) {
            return ['success' => false, 'error' => 'No such backup'];
        }
        return @unlink($path) ? ['success' => true, 'message' => "Deleted $name"] : ['success' => false, 'error' => "Cannot delete $name"];
    }

    /** Keep an uploaded backup file in the folder (checked first: it must be a whole, readable backup). */
    public function import(string $tmpPath): array
    {
        if (($err = $this->prepareDir()) !== null) {
            return ['success' => false, 'error' => $err];
        }
        $check = $this->verify($tmpPath);
        if (!$check['success']) {
            return $check;
        }
        $name = 'bnt-' . date('Ymd-His') . '-upload.bnt.gz';
        for ($i = 2; is_file($this->dir() . "/$name"); $i++) {
            $name = 'bnt-' . date('Ymd-His') . "-upload-$i.bnt.gz";
        }
        $dest = $this->dir() . "/$name";
        if (!(is_uploaded_file($tmpPath) ? @move_uploaded_file($tmpPath, $dest) : @copy($tmpPath, $dest))) {
            return ['success' => false, 'error' => 'Cannot save the uploaded file'];
        }
        @chmod($dest, 0640);
        return ['success' => true, 'name' => $name, 'message' => "Uploaded as $name (" . number_format($check['rows']) . ' rows, made ' . date('M j, Y g:i A', strtotime($check['header']['created_at'])) . ')'];
    }

    // ------------------------------------------------------------------ restoring

    /**
     * Read a whole backup: every line must be JSON, the rows must match its last line's counts.
     * @return array{success: bool, header?: array, rows?: int, error?: string}
     */
    public function verify(string $path): array
    {
        $head = $this->header($path);
        if ($head === null) {
            return ['success' => false, 'error' => 'Not a BlackNova Traders backup (or made by a newer version)'];
        }
        $gz = gzopen($path, 'rb');
        gzgets($gz, 16 * 1024 * 1024);
        $counts = [];
        $table = null;
        $end = null;
        $lineNo = 1;
        while (($line = gzgets($gz, 64 * 1024 * 1024)) !== false) {
            $lineNo++;
            if (trim($line) === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (!is_array($row) || $end !== null) {
                gzclose($gz);
                return ['success' => false, 'error' => "The backup is damaged (line $lineNo)"];
            }
            if (isset($row['$table']) && count($row) === 1) {
                $table = (string)$row['$table'];
                $counts[$table] = 0;
            } elseif (isset($row['$end']) && count($row) === 1) {
                $end = $row['$end'];
            } elseif ($table === null) {
                gzclose($gz);
                return ['success' => false, 'error' => "The backup is damaged (a row before any table, line $lineNo)"];
            } else {
                $counts[$table]++;
            }
        }
        gzclose($gz);
        if ($end === null || ($end['rows'] ?? null) != $counts) {
            return ['success' => false, 'error' => 'The backup is incomplete (it was cut short or changed)'];
        }
        return ['success' => true, 'header' => $head, 'rows' => array_sum($counts), 'counts' => $counts];
    }

    /** Why this database cannot take the backup, or null when it can. */
    public function incompatible(array $head): ?string
    {
        $missingMigrations = array_diff($head['migrations'] ?? [], $this->migrations());
        if ($missingMigrations) {
            return 'The backup was made after migrations this database does not have yet: ' . implode(', ', $missingMigrations)
                . '. Apply them on Admin -> Database first.';
        }
        $here = array_flip($this->tables());
        foreach ($head['tables'] ?? [] as $table => $cols) {
            if (!isset($here[$table])) {
                return "The backup has a table this database does not: $table";
            }
            $missing = array_diff($cols, $this->columns($table));
            if ($missing) {
                return "The backup has columns this database does not: $table." . implode(", $table.", $missing);
            }
        }
        return null;
    }

    /**
     * Replace the whole game with a backup.
     * @return array{success: bool, message?: string, error?: string, safety?: ?string, rows?: int}
     */
    public function restore(string $name, bool $safetyBackup = true): array
    {
        $path = $this->path($name);
        if ($path === null) {
            return ['success' => false, 'error' => 'No such backup'];
        }
        $check = $this->verify($path);
        if (!$check['success']) {
            return $check;
        }
        if (($why = $this->incompatible($check['header'])) !== null) {
            return ['success' => false, 'error' => $why];
        }
        $safety = null;
        if ($safetyBackup) {
            $s = $this->create('before-restore', "Before restoring $name");
            if (!$s['success']) {
                return ['success' => false, 'error' => 'Nothing restored: the backup of the game as it is now failed. ' . $s['error']];
            }
            $safety = $s['name'];
        }

        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        $loaded = 0;
        try {
            // The switches that describe this server rather than the game: kept as they are.
            $keep = $this->db->fetchAll("SELECT * FROM npc_settings WHERE key LIKE 'maintenance.%' OR key = :cron", ['cron' => GameSchedule::CRON_KEY]);

            $fks = $this->db->fetchAll(
                "SELECT conrelid::regclass::text AS tbl, conname, pg_get_constraintdef(oid) AS def
                 FROM pg_constraint WHERE contype = 'f' AND connamespace = current_schema()::regnamespace ORDER BY conrelid::regclass::text, conname"
            );
            foreach ($fks as $fk) {
                $pdo->exec('ALTER TABLE ' . $fk['tbl'] . ' DROP CONSTRAINT ' . self::q($fk['conname']));
            }
            $tables = $this->tables();
            if ($tables) {
                $pdo->exec('TRUNCATE ' . implode(', ', array_map([self::class, 'q'], $tables)));
            }

            $gz = gzopen($path, 'rb');
            gzgets($gz, 16 * 1024 * 1024);
            $table = null;
            $cols = [];
            $batch = [];
            $flush = function () use (&$batch, &$table, &$cols, &$loaded, $pdo): void {
                if (!$batch || !$cols) {
                    $batch = [];
                    return;
                }
                $list = implode(', ', array_map([self::class, 'q'], $cols));
                $stmt = $pdo->prepare('INSERT INTO ' . self::q($table) . " ($list)" . ($this->identityAlways($table) ? ' OVERRIDING SYSTEM VALUE' : '')
                    . " SELECT $list FROM json_populate_recordset(NULL::" . self::q($table) . ', CAST(:rows AS json))');
                $stmt->bindValue('rows', '[' . implode(',', $batch) . ']', PDO::PARAM_STR);
                $stmt->execute();
                $loaded += count($batch);
                $batch = [];
            };
            while (($line = gzgets($gz, 64 * 1024 * 1024)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    continue;
                }
                if (str_starts_with($line, '{"$table":') || str_starts_with($line, '{"$end":')) {
                    $row = json_decode($line, true);
                    if (isset($row['$table']) && count($row) === 1) {
                        $flush();
                        $table = (string)$row['$table'];
                        $cols = array_values(array_intersect($check['header']['tables'][$table] ?? [], $this->columns($table, true)));
                        continue;
                    }
                    if (isset($row['$end']) && count($row) === 1) {
                        break;
                    }
                }
                $batch[] = $line;
                if (count($batch) >= self::BATCH) {
                    $flush();
                }
            }
            $flush();
            gzclose($gz);

            $here = array_flip(array_keys($this->sequences()));
            foreach ($check['header']['sequences'] ?? [] as $seq => $value) {
                if (!isset($here[$seq])) {
                    continue;
                }
                if ($value === null) {
                    $pdo->exec('ALTER SEQUENCE ' . self::q($seq) . ' RESTART');
                } else {
                    $pdo->prepare('SELECT setval(CAST(:s AS regclass), :v, true)')->execute(['s' => self::q($seq), 'v' => (int)$value]);
                }
            }

            $this->db->execute("DELETE FROM npc_settings WHERE key LIKE 'maintenance.%' OR key = :cron", ['cron' => GameSchedule::CRON_KEY]);
            foreach ($keep as $row) {
                $cols2 = array_keys($row);
                $this->db->getConnection()->prepare('INSERT INTO npc_settings (' . implode(', ', array_map([self::class, 'q'], $cols2)) . ') VALUES ('
                    . implode(', ', array_map(fn($c) => ":$c", $cols2)) . ')')->execute(array_map(fn($v) => is_bool($v) ? ($v ? 't' : 'f') : $v, $row));
            }
            // The game carries on from the backup: no catch-up for the time since it was made.
            $pdo->exec('UPDATE scheduler_tasks SET last_run = NOW()');

            foreach ($fks as $fk) {
                $pdo->exec('ALTER TABLE ' . $fk['tbl'] . ' ADD CONSTRAINT ' . self::q($fk['conname']) . ' ' . $fk['def']);
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['success' => false, 'safety' => $safety, 'error' => 'Nothing restored: ' . $e->getMessage()];
        }
        return ['success' => true, 'safety' => $safety, 'rows' => $loaded,
            'message' => "Restored $name (made " . date('M j, Y g:i A', strtotime($check['header']['created_at'])) . '): ' . number_format($loaded) . ' rows'
                . ($safety ? ". The game as it was is saved as $safety" : '')];
    }

    // ------------------------------------------------------------------ the database

    /** The game's tables (this schema, without SKIP), by name. */
    public function tables(): array
    {
        $rows = $this->db->fetchAll('SELECT tablename FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename');
        return array_values(array_diff(array_column($rows, 'tablename'), self::SKIP));
    }

    /** A table's columns in order; with $insertable, without generated columns. */
    public function columns(string $table, bool $insertable = false): array
    {
        $rows = $this->db->fetchAll(
            "SELECT attname FROM pg_attribute WHERE attrelid = to_regclass(:t) AND attnum > 0 AND NOT attisdropped"
            . ($insertable ? " AND attgenerated = ''" : '') . ' ORDER BY attnum',
            ['t' => self::q($table)]
        );
        return array_column($rows, 'attname');
    }

    private function identityAlways(string $table): bool
    {
        return (bool)$this->db->fetchOne(
            "SELECT 1 AS x FROM pg_attribute WHERE attrelid = to_regclass(:t) AND attidentity = 'a' AND NOT attisdropped LIMIT 1",
            ['t' => self::q($table)]
        );
    }

    /** @return array<string, ?int> each sequence's last value (null: never used) */
    public function sequences(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT sequencename, last_value FROM pg_sequences WHERE schemaname = current_schema() ORDER BY sequencename') as $s) {
            $out[(string)$s['sequencename']] = $s['last_value'] !== null ? (int)$s['last_value'] : null;
        }
        return $out;
    }

    /** The migrations applied to this database (none recorded on a server that predates the record). */
    public function migrations(): array
    {
        // Checked first: a failed query would abort the transaction a backup runs in.
        if (!$this->db->fetchOne("SELECT to_regclass('schema_migrations') IS NOT NULL AS present")['present']) {
            return [];
        }
        return array_column($this->db->fetchAll('SELECT name FROM schema_migrations ORDER BY name'), 'name');
    }

    /** A quoted identifier. */
    public static function q(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }
}
