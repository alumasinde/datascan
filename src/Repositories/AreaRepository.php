<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Support\Str;

/**
 * Counties, constituencies and wards. Public identifiers are IEBC codes (stable across
 * snapshots); URLs use slugs. Nothing here is hard-coded: every area comes from imports.
 */
final class AreaRepository
{
    public const LEVELS = ['county' => 1, 'constituency' => 2, 'ward' => 3];
    public const TABLES = ['county' => 'counties', 'constituency' => 'constituencies', 'ward' => 'wards'];

    public function __construct(private readonly Database $db)
    {
    }

    /** Accepts "47", "047" or a slug. */
    public function county(string $idOrSlug): ?array
    {
        $sql = 'SELECT c.id, c.iebc_code, c.name, c.display_name, c.slug, k.code AS kind
                FROM counties c JOIN area_kinds k ON k.id = c.area_kind_id WHERE ';
        if (ctype_digit($idOrSlug)) {
            return $this->db->one($sql . 'c.iebc_code = ?', [str_pad(ltrim($idOrSlug, '0') ?: '0', 3, '0', STR_PAD_LEFT)]);
        }
        return $this->db->one($sql . 'c.slug = ?', [$idOrSlug]);
    }

    public function constituency(string $idOrSlug, ?int $countyId = null): ?array
    {
        $sql = 'SELECT cn.id, cn.iebc_code, cn.name, cn.display_name, cn.slug, cn.county_id,
                       c.iebc_code AS county_code, c.display_name AS county_name, c.slug AS county_slug
                FROM constituencies cn JOIN counties c ON c.id = cn.county_id WHERE ';
        if (ctype_digit($idOrSlug)) {
            return $this->db->one($sql . 'cn.iebc_code = ?', [str_pad(ltrim($idOrSlug, '0') ?: '0', 3, '0', STR_PAD_LEFT)]);
        }
        if ($countyId === null) {
            return null;
        }
        return $this->db->one($sql . 'cn.slug = ? AND cn.county_id = ?', [$idOrSlug, $countyId]);
    }

    public function ward(string $idOrSlug, ?int $countyId = null): ?array
    {
        $sql = 'SELECT w.id, w.iebc_code, w.name, w.display_name, w.slug, w.constituency_id,
                       cn.iebc_code AS constituency_code, cn.display_name AS constituency_name, cn.slug AS constituency_slug,
                       c.id AS county_id, c.iebc_code AS county_code, c.display_name AS county_name, c.slug AS county_slug
                FROM wards w JOIN constituencies cn ON cn.id = w.constituency_id JOIN counties c ON c.id = cn.county_id WHERE ';
        if (ctype_digit($idOrSlug)) {
            return $this->db->one($sql . 'w.iebc_code = ?', [str_pad(ltrim($idOrSlug, '0') ?: '0', 4, '0', STR_PAD_LEFT)]);
        }
        if ($countyId === null) {
            return null;
        }
        // Ward names repeat across a county only rarely; the constituency code is added to the slug when they do.
        return $this->db->one($sql . 'w.slug = ? AND c.id = ?', [$idOrSlug, $countyId]);
    }

    public function find(string $level, string $idOrSlug): ?array
    {
        return match ($level) {
            'county' => $this->county($idOrSlug),
            'constituency' => $this->constituency($idOrSlug),
            'ward' => $this->ward($idOrSlug),
            default => null,
        };
    }

    /** @return list<array<string,mixed>> */
    public function counties(): array
    {
        return $this->db->all('SELECT c.id, c.iebc_code, c.display_name AS name, c.slug, k.code AS kind
            FROM counties c JOIN area_kinds k ON k.id = c.area_kind_id ORDER BY c.iebc_code');
    }

    /** @return list<array<string,mixed>> */
    public function constituencies(?int $countyId = null): array
    {
        $sql = 'SELECT cn.id, cn.iebc_code, cn.display_name AS name, cn.slug, c.iebc_code AS county_code, c.slug AS county_slug
                FROM constituencies cn JOIN counties c ON c.id = cn.county_id';
        return $countyId === null ? $this->db->all("$sql ORDER BY cn.iebc_code")
            : $this->db->all("$sql WHERE cn.county_id = ? ORDER BY cn.iebc_code", [$countyId]);
    }

    /** @return list<array<string,mixed>> */
    public function wards(?int $countyId = null, ?int $constituencyId = null): array
    {
        $sql = 'SELECT w.id, w.iebc_code, w.display_name AS name, w.slug, cn.iebc_code AS constituency_code,
                       c.iebc_code AS county_code, c.slug AS county_slug
                FROM wards w JOIN constituencies cn ON cn.id = w.constituency_id JOIN counties c ON c.id = cn.county_id';
        if ($constituencyId !== null) {
            return $this->db->all("$sql WHERE w.constituency_id = ? ORDER BY w.iebc_code", [$constituencyId]);
        }
        if ($countyId !== null) {
            return $this->db->all("$sql WHERE cn.county_id = ? ORDER BY w.iebc_code", [$countyId]);
        }
        return $this->db->all("$sql ORDER BY w.iebc_code");
    }

    /**
     * Name search across all three levels, best matches first.
     * @return list<array<string,mixed>>
     */
    public function search(string $q, int $limit = 12): array
    {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $prefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $sql = "(SELECT 'county' AS level, c.iebc_code AS id, c.display_name AS name, c.slug, NULL AS parent_name,
                        c.slug AS county_slug, NULL AS constituency_slug, 1 AS lvl, (c.display_name LIKE ?) AS starts
                 FROM counties c WHERE c.display_name LIKE ? OR c.name LIKE ?)
                UNION ALL
                (SELECT 'constituency', cn.iebc_code, cn.display_name, cn.slug, c.display_name, c.slug, cn.slug, 2, (cn.display_name LIKE ?)
                 FROM constituencies cn JOIN counties c ON c.id = cn.county_id WHERE cn.display_name LIKE ? OR cn.name LIKE ?)
                UNION ALL
                (SELECT 'ward', w.iebc_code, w.display_name, w.slug, CONCAT(cn.display_name, ', ', c.display_name), c.slug, cn.slug, 3, (w.display_name LIKE ?)
                 FROM wards w JOIN constituencies cn ON cn.id = w.constituency_id JOIN counties c ON c.id = cn.county_id
                 WHERE w.display_name LIKE ? OR w.name LIKE ?)
                ORDER BY starts DESC, lvl, name LIMIT " . max(1, min(50, $limit));
        $rows = $this->db->all($sql, [$prefix, $like, $like, $prefix, $like, $like, $prefix, $like, $like]);
        foreach ($rows as &$r) {
            $r['path'] = match ($r['level']) {
                'county' => '/counties/' . $r['slug'],
                'constituency' => '/counties/' . $r['county_slug'] . '/constituencies/' . $r['slug'],
                default => '/counties/' . $r['county_slug'] . '/wards/' . $r['slug'],
            };
        }
        return $rows;
    }

    /**
     * Fill display names and URL slugs for areas that have none (new areas after an import).
     * Existing values are kept, so URLs never change once published.
     */
    public function fillDisplayNamesAndSlugs(): int
    {
        $n = 0;
        foreach ($this->db->all('SELECT id, name, display_name, slug FROM counties') as $r) {
            $n += $this->fillOne('counties', $r, fn (string $slug) => (bool) $this->db->value('SELECT 1 FROM counties WHERE slug = ? AND id <> ?', [$slug, $r['id']]));
        }
        foreach ($this->db->all('SELECT id, name, display_name, slug, county_id, iebc_code FROM constituencies') as $r) {
            $n += $this->fillOne('constituencies', $r, fn (string $slug) => (bool) $this->db->value(
                'SELECT 1 FROM constituencies WHERE slug = ? AND county_id = ? AND id <> ?', [$slug, $r['county_id'], $r['id']]), $r['iebc_code']);
        }
        foreach ($this->db->all('SELECT w.id, w.name, w.display_name, w.slug, w.iebc_code, cn.county_id FROM wards w JOIN constituencies cn ON cn.id = w.constituency_id') as $r) {
            $n += $this->fillOne('wards', $r, fn (string $slug) => (bool) $this->db->value(
                'SELECT 1 FROM wards w JOIN constituencies cn ON cn.id = w.constituency_id WHERE w.slug = ? AND cn.county_id = ? AND w.id <> ?',
                [$slug, $r['county_id'], $r['id']]), $r['iebc_code']);
        }
        return $n;
    }

    private function fillOne(string $table, array $r, callable $taken, string $code = ''): int
    {
        if ($r['display_name'] !== null && $r['slug'] !== null) {
            return 0;
        }
        $display = $r['display_name'] ?? Str::displayName($r['name']);
        $slug = $r['slug'];
        if ($slug === null) {
            $slug = Str::slug($display);
            if ($taken($slug)) {
                $slug .= '-' . ltrim($code, '0');
            }
        }
        $this->db->run("UPDATE $table SET display_name = ?, slug = ? WHERE id = ?", [$display, $slug, $r['id']]);
        return 1;
    }

    public function updateNames(string $level, int $id, string $displayName, string $slug): void
    {
        $table = self::TABLES[$level] ?? throw new \InvalidArgumentException('Bad level');
        $this->db->run("UPDATE $table SET display_name = ?, slug = ? WHERE id = ?", [$displayName, $slug, $id]);
    }
}
