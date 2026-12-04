<?php
declare(strict_types=1);

namespace App;

use PDO;

final class Db
{
    private PDO $pdo;

    public function __construct(string $file, string $schemaFile)
    {
        $this->pdo = new PDO('sqlite:' . $file, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL; PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
        $this->pdo->exec((string)file_get_contents($schemaFile));
    }

    /** @param array<int|string,mixed> $params */
    private function run(string $sql, array $params): \PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st;
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function one(string $sql, array $params = []): ?array
    {
        return $this->run($sql, $params)->fetch() ?: null;
    }

    public function value(string $sql, array $params = []): mixed
    {
        return $this->run($sql, $params)->fetchColumn();
    }

    public function exec(string $sql, array $params = []): void
    {
        $this->run($sql, $params);
    }

    /** @param array<string,mixed> $data column names come from code, never from input */
    public function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $this->run(sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(',', $cols), implode(',', array_fill(0, count($cols), '?'))), array_values($data));
        return (int)$this->pdo->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public function update(string $table, int $id, array $data): void
    {
        $set = implode(',', array_map(static fn($c) => "$c = ?", array_keys($data)));
        $this->run("UPDATE $table SET $set WHERE id = ?", [...array_values($data), $id]);
    }

    public function transaction(callable $fn): mixed
    {
        // IMMEDIATE takes SQLite's write lock now, so values read inside cannot go stale.
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $fn();
            $this->pdo->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }
}
