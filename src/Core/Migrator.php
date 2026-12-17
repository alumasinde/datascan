<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Applies database/migrations/*.sql in name order and records each in schema_migrations.
 * Statements are split on ";" at the end of a line, so keep one statement ending per line.
 */
final class Migrator
{
    public function __construct(private readonly Database $db, private readonly string $dir)
    {
    }

    /** @return list<string> names applied in this run */
    public function migrate(?callable $log = null): array
    {
        $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            name VARCHAR(190) NOT NULL PRIMARY KEY,
            applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB');
        $done = array_column($this->db->all('SELECT name FROM schema_migrations'), 'name');
        $files = glob(rtrim($this->dir, '/') . '/*.sql') ?: [];
        sort($files);
        $applied = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (in_array($name, $done, true)) {
                continue;
            }
            foreach (self::statements((string) file_get_contents($file)) as $sql) {
                $this->db->pdo()->exec($sql);
            }
            $this->db->run('INSERT INTO schema_migrations (name) VALUES (?)', [$name]);
            $applied[] = $name;
            if ($log) {
                $log("migrated: $name");
            }
        }
        return $applied;
    }

    /** @return list<string> */
    public static function statements(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        $parts = preg_split('/;\s*$/m', $sql) ?: [];
        return array_values(array_filter(array_map('trim', $parts), fn ($s) => $s !== ''));
    }
}
