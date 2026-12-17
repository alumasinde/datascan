<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/** Lookup tables (no ENUMs): code <-> id, cached for the request. */
final class LookupRepository
{
    private array $cache = [];

    public function __construct(private readonly Database $db)
    {
    }

    public function id(string $table, string $code): int
    {
        $map = $this->map($table);
        if (!isset($map[$code])) {
            throw new \RuntimeException("Lookup $table has no code '$code'.");
        }
        return $map[$code];
    }

    public function code(string $table, int $id): string
    {
        $flip = array_flip($this->map($table));
        return $flip[$id] ?? throw new \RuntimeException("Lookup $table has no id $id.");
    }

    /** @return array<string,int> */
    public function map(string $table): array
    {
        if (!preg_match('/^[a-z_]+$/', $table)) {
            throw new \InvalidArgumentException('Bad lookup table');
        }
        return $this->cache[$table] ??= array_map('intval', array_column($this->db->all("SELECT id, code FROM $table ORDER BY id"), 'id', 'code'));
    }

    /** @return list<array<string,mixed>> */
    public function rows(string $table): array
    {
        if (!preg_match('/^[a-z_]+$/', $table)) {
            throw new \InvalidArgumentException('Bad lookup table');
        }
        return $this->db->all("SELECT * FROM $table ORDER BY id");
    }
}
