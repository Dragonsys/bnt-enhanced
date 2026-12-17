<?php

declare(strict_types=1);

namespace BNT\Core;

use PDO;
use PDOException;

class Database
{
    private static ?PDO $connection = null;
    private array $config;

    public function __construct(array $config)
    {
        $this->config = $config;
    }

    /** Drop the shared connection, so the next query connects again (the installer tries new connection details). */
    public static function disconnect(): void
    {
        self::$connection = null;
        self::$columnsFound = [];
    }

    /** Columns already found to exist ("table.column"): a column does not go away, so a hit is remembered for the request. */
    private static array $columnsFound = [];

    /** Forget what hasColumn() and hasTable() remembered (for tests that add or drop a column or table). */
    public static function forgetColumns(): void
    {
        self::$columnsFound = [];
    }

    /**
     * Whether the table exists, for a table a later database update adds (see database/migrations). Like hasColumn(),
     * only a hit is remembered, so applying the update takes effect at once.
     */
    public function hasTable(string $table): bool
    {
        $key = $table . '.*';
        if (isset(self::$columnsFound[$key])) {
            return true;
        }
        $found = $this->fetchOne(
            'SELECT 1 AS found FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = :t',
            ['t' => $table]
        ) !== null;
        if ($found) {
            self::$columnsFound[$key] = true;
        }
        return $found;
    }

    /**
     * Whether $table has $column. For a column a later database update adds (see database/migrations), so code can
     * leave it out until the admin has applied the update. Only a hit is remembered: a missing column is asked again,
     * so applying the update takes effect at once.
     */
    public function hasColumn(string $table, string $column): bool
    {
        $key = $table . '.' . $column;
        if (isset(self::$columnsFound[$key])) {
            return true;
        }
        $found = $this->fetchOne(
            'SELECT 1 AS found FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :t AND column_name = :c',
            ['t' => $table, 'c' => $column]
        ) !== null;
        if ($found) {
            self::$columnsFound[$key] = true;
        }
        return $found;
    }

    public function getConnection(): PDO
    {
        if (self::$connection === null) {
            $cfg = $this->config['database'];
            if (!in_array($cfg['driver'], PDO::getAvailableDrivers(), true)) {
                throw new \RuntimeException(sprintf(
                    'PDO driver "%s" is unavailable. Install and enable the PHP pdo_%s extension for this PHP runtime (CLI scripts use the CLI configuration).',
                    $cfg['driver'],
                    $cfg['driver']
                ));
            }

            $dsn = sprintf(
                '%s:host=%s;port=%d;dbname=%s',
                $cfg['driver'],
                $cfg['host'],
                $cfg['port'],
                $cfg['database']
            );

            try {
                self::$connection = new PDO(
                    $dsn,
                    $cfg['username'],
                    $cfg['password'],
                    $cfg['options']
                );
            } catch (PDOException $e) {
                throw new \RuntimeException('Database connection failed: ' . $e->getMessage());
            }
        }

        return self::$connection;
    }

    public function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->getConnection()->prepare($sql);
        
        // Bind parameters with explicit type casting for PostgreSQL
        foreach ($params as $key => $value) {
            // Parameter name should include colon for named parameters
            $paramName = (strpos($key, ':') === 0) ? $key : ':' . $key;
            
            if ($value === null) {
                // Handle NULL values explicitly
                $stmt->bindValue($paramName, null, PDO::PARAM_NULL);
            } elseif (is_bool($value)) {
                // Explicitly bind boolean values
                $stmt->bindValue($paramName, $value, PDO::PARAM_BOOL);
            } elseif ($value === 'true' || $value === '1') {
                $stmt->bindValue($paramName, true, PDO::PARAM_BOOL);
            } elseif ($value === 'false' || $value === '0') {
                $stmt->bindValue($paramName, false, PDO::PARAM_BOOL);
            } elseif (is_int($value)) {
                $stmt->bindValue($paramName, $value, PDO::PARAM_INT);
            } else {
                $stmt->bindValue($paramName, $value);
            }
        }
        
        $stmt->execute();
        return $stmt;
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->query($sql, $params);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->query($sql, $params);
        return $stmt->fetchAll();
    }

    public function execute(string $sql, array $params = []): bool
    {
        $stmt = $this->query($sql, $params);
        return $stmt->rowCount() > 0;
    }

    public function lastInsertId(): string
    {
        return $this->getConnection()->lastInsertId();
    }

    public function beginTransaction(): bool
    {
        return $this->getConnection()->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->getConnection()->commit();
    }

    public function rollback(): bool
    {
        return $this->getConnection()->rollback();
    }
}
