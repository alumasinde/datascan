<?php

declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Thin PDO wrapper: prepared statements only, exceptions on error, small fetch helpers.
 */
final class Database
{
    private ?PDO $pdo = null;

    public function __construct(
        private readonly string $dsn,
        private readonly ?string $user,
        private readonly ?string $pass,
    ) {
    }

    public static function fromEnv(): self
    {
        $dsn = Env::get('DB_DSN');
        if (!$dsn) {
            $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                Env::get('DB_HOST', '127.0.0.1'), Env::get('DB_PORT', '3306'), Env::get('DB_DATABASE', 'voter_explorer'));
        }
        return new self($dsn, Env::get('DB_USERNAME', Env::get('DB_USER')), Env::get('DB_PASSWORD', Env::get('DB_PASS')));
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = new PDO($this->dsn, $this->user, $this->pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            if (str_starts_with($this->dsn, 'mysql:')) {
                $this->pdo->exec("SET time_zone = '+00:00'");
            }
        }
        return $this->pdo;
    }

    /** @param array<int|string,mixed> $args */
    public function run(string $sql, array $args = []): \PDOStatement
    {
        $st = $this->pdo()->prepare($sql);
        $st->execute($args);
        return $st;
    }

    /** @return array<string,mixed>|null */
    public function one(string $sql, array $args = []): ?array
    {
        $row = $this->run($sql, $args)->fetch();
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function all(string $sql, array $args = []): array
    {
        return $this->run($sql, $args)->fetchAll();
    }

    public function value(string $sql, array $args = []): mixed
    {
        $v = $this->run($sql, $args)->fetchColumn();
        return $v === false ? null : $v;
    }

    public function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(',', $cols), rtrim(str_repeat('?,', count($cols)), ','));
        $this->run($sql, array_values($data));
        return (int) $this->pdo()->lastInsertId();
    }

    /** Run $fn in a transaction; roll back and rethrow on any error. */
    public function transaction(callable $fn): mixed
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $result = $fn($this);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Build "?,?,?" for an IN list. */
    public static function placeholders(int $n): string
    {
        return rtrim(str_repeat('?,', max(1, $n)), ',');
    }
}
