<?php

declare(strict_types=1);

namespace BNT\Models;

use BNT\Core\Database;

abstract class Model
{
    protected Database $db;
    protected string $table;
    protected string $primaryKey = 'id';

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function find(int $id): ?array
    {
        $sql = "SELECT * FROM {$this->table} WHERE {$this->primaryKey} = :id LIMIT 1";
        return $this->db->fetchOne($sql, ['id' => $id]);
    }

    public function findBy(string $column, mixed $value): ?array
    {
        $sql = "SELECT * FROM {$this->table} WHERE {$column} = :value LIMIT 1";
        return $this->db->fetchOne($sql, ['value' => $value]);
    }

    public function all(): array
    {
        return $this->db->fetchAll("SELECT * FROM {$this->table}");
    }

    public function create(array $data): int
    {
        $columns = self::columns($data);
        $placeholders = array_map(fn($col) => ":$col", $columns);

        $sql = sprintf(
            "INSERT INTO %s (%s) VALUES (%s) RETURNING %s",
            $this->table,
            implode(', ', $columns),
            implode(', ', $placeholders),
            $this->primaryKey
        );

        $stmt = $this->db->query($sql, $data);
        $result = $stmt->fetch();
        return (int)$result[$this->primaryKey];
    }

    public function update(int $id, array $data): bool
    {
        $sets = array_map(fn($col) => "$col = :$col", self::columns($data));
        $data['id'] = $id;

        $sql = sprintf(
            "UPDATE %s SET %s WHERE %s = :id",
            $this->table,
            implode(', ', $sets),
            $this->primaryKey
        );

        return $this->db->execute($sql, $data);
    }

    public function delete(int $id): bool
    {
        $sql = "DELETE FROM {$this->table} WHERE {$this->primaryKey} = :id";
        return $this->db->execute($sql, ['id' => $id]);
    }

    public function getDb(): Database
    {
        return $this->db;
    }

    /**
     * The column names of a row to write. They go into the SQL itself (the values are bound), so each must be a plain
     * identifier: the callers pass fixed keys, and this makes sure no request data can ever become a column name.
     *
     * @return list<string>
     */
    private static function columns(array $data): array
    {
        $columns = [];
        foreach (array_keys($data) as $col) {
            if (!is_string($col) || !preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $col)) {
                throw new \InvalidArgumentException('Not a column name: ' . var_export($col, true));
            }
            $columns[] = $col;
        }
        return $columns;
    }
}
