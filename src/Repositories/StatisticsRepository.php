<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Reads of area_statistics (precomputed per snapshot). Every query is keyed on
 * (registration_snapshot_id, area_level_id, ...) and served by an index. One query per list,
 * names joined in, so there are no N+1 lookups.
 */
final class StatisticsRepository
{
    public const LEVEL_IDS = ['county' => 1, 'constituency' => 2, 'ward' => 3];

    /** Public metric name => SQL expression. Only these can be sorted or mapped. */
    public const METRICS = [
        'total' => 'a.total_voters',
        'male' => 'a.male_voters',
        'female' => 'a.female_voters',
        'youth' => 'a.age_18_35',
        'age_36_plus' => 'a.age_36_plus',
        'youth_share' => 'a.youth_share',
        'female_share' => 'a.female_share',
        'male_share' => '(a.male_voters / NULLIF(a.total_voters, 0))',
    ];
    /** Metrics that need an age or sex breakdown in the source. */
    public const BREAKDOWN_METRICS = ['male', 'female', 'youth', 'age_36_plus', 'youth_share', 'female_share', 'male_share'];

    public function __construct(private readonly Database $db)
    {
    }

    private function base(string $level): string
    {
        $cols = 'a.*, k.code AS kind, co.iebc_code AS county_code, co.display_name AS county_name, co.slug AS county_slug';
        $joins = 'JOIN counties co ON co.id = a.county_id JOIN area_kinds k ON k.id = co.area_kind_id';
        return match ($level) {
            'county' => "SELECT $cols, co.iebc_code AS code, co.display_name AS name, co.name AS official_name, co.slug AS slug,
                    NULL AS constituency_code, NULL AS constituency_name, NULL AS constituency_slug
                FROM area_statistics a $joins",
            'constituency' => "SELECT $cols, cn.iebc_code AS code, cn.display_name AS name, cn.name AS official_name, cn.slug AS slug,
                    cn.iebc_code AS constituency_code, cn.display_name AS constituency_name, cn.slug AS constituency_slug
                FROM area_statistics a $joins JOIN constituencies cn ON cn.id = a.area_id",
            'ward' => "SELECT $cols, w.iebc_code AS code, w.display_name AS name, w.name AS official_name, w.slug AS slug,
                    cn.iebc_code AS constituency_code, cn.display_name AS constituency_name, cn.slug AS constituency_slug
                FROM area_statistics a $joins JOIN wards w ON w.id = a.area_id JOIN constituencies cn ON cn.id = w.constituency_id",
            default => throw new \InvalidArgumentException('Unknown level'),
        };
    }

    /**
     * @param array{county_id?:int|null,constituency_id?:int|null,include_special?:bool,area_ids?:list<int>,require_metric?:string|null} $f
     * @return array{rows:list<array>,total:int}
     */
    public function list(int $rsId, string $level, array $f, string $sort = 'total', string $order = 'desc', int $limit = 50, int $offset = 0): array
    {
        [$where, $args] = $this->where($rsId, $level, $f);
        $sortSql = $sort === 'name' ? 'name' : (self::METRICS[$sort] ?? 'a.total_voters');
        $dir = strtolower($order) === 'asc' ? 'ASC' : 'DESC';
        $total = (int) $this->db->value('SELECT COUNT(*) FROM area_statistics a JOIN counties co ON co.id = a.county_id
            JOIN area_kinds k ON k.id = co.area_kind_id WHERE ' . $where, $args);
        $sql = $this->base($level) . " WHERE $where ORDER BY $sortSql $dir, code ASC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        return ['rows' => $this->db->all($sql, $args), 'total' => $total];
    }

    public function one(int $rsId, string $level, int $areaId): ?array
    {
        return $this->db->one($this->base($level) . ' WHERE a.registration_snapshot_id = ? AND a.area_level_id = ? AND a.area_id = ?',
            [$rsId, self::LEVEL_IDS[$level], $areaId]);
    }

    /** @return list<array> rows for the given area ids, in no particular order */
    public function many(int $rsId, string $level, array $areaIds): array
    {
        if ($areaIds === []) {
            return [];
        }
        return $this->db->all($this->base($level) . ' WHERE a.registration_snapshot_id = ? AND a.area_level_id = ? AND a.area_id IN ('
            . implode(',', array_map('intval', $areaIds)) . ')', [$rsId, self::LEVEL_IDS[$level]]);
    }

    /**
     * 1-based rank of a value among peers at a level (largest first), optionally within one parent.
     * Diaspora and prisons are never counted as peers.
     */
    public function rank(int $rsId, string $level, string $metric, int|float|string|null $value, ?string $parentCol = null, ?int $parentId = null): ?array
    {
        $expr = self::METRICS[$metric] ?? null;
        if ($expr === null || $value === null) {
            return null;
        }
        $sql = "SELECT SUM($expr > ?) + 1 AS position, COUNT(*) AS out_of FROM area_statistics a
            JOIN counties co ON co.id = a.county_id JOIN area_kinds k ON k.id = co.area_kind_id
            WHERE a.registration_snapshot_id = ? AND a.area_level_id = ? AND k.code = 'county' AND $expr IS NOT NULL";
        $args = [$value, $rsId, self::LEVEL_IDS[$level]];
        if ($parentCol !== null && in_array($parentCol, ['county_id', 'constituency_id'], true)) {
            $sql .= " AND a.$parentCol = ?";
            $args[] = $parentId;
        }
        $row = $this->db->one($sql, $args);
        return $row && (int) $row['out_of'] > 0 ? ['position' => (int) $row['position'], 'out_of' => (int) $row['out_of']] : null;
    }

    /**
     * One area across every published snapshot, oldest first.
     * @return list<array>
     */
    public function series(string $level, int $areaId): array
    {
        return $this->db->all('SELECT rs.id AS snapshot_id, rs.as_at_date, a.total_voters, a.male_voters, a.female_voters,
                a.others_voters, a.age_18_35, a.age_36_plus, a.youth_share, a.female_share
            FROM area_statistics a JOIN registration_snapshots rs ON rs.id = a.registration_snapshot_id
            JOIN snapshot_statuses ss ON ss.id = rs.snapshot_status_id
            WHERE ss.is_public = 1 AND a.area_level_id = ? AND a.area_id = ? ORDER BY rs.as_at_date', [self::LEVEL_IDS[$level], $areaId]);
    }

    /**
     * Change between two snapshots for every area present in both.
     * @return array{rows:list<array>,total:int}
     */
    public function growth(int $fromId, int $toId, string $level, array $f, string $sort, string $order, int $limit, int $offset): array
    {
        [$where, $args] = $this->where($toId, $level, $f);
        $join = 'JOIN area_statistics p ON p.registration_snapshot_id = ? AND p.area_level_id = a.area_level_id AND p.area_id = a.area_id';
        $sortSql = match ($sort) {
            'change' => '(CAST(a.total_voters AS SIGNED) - CAST(p.total_voters AS SIGNED))',
            'name' => 'name',
            'total' => 'a.total_voters',
            default => '((CAST(a.total_voters AS SIGNED) - CAST(p.total_voters AS SIGNED)) / NULLIF(p.total_voters, 0))',
        };
        $dir = strtolower($order) === 'asc' ? 'ASC' : 'DESC';
        $total = (int) $this->db->value("SELECT COUNT(*) FROM area_statistics a $join JOIN counties co ON co.id = a.county_id
            JOIN area_kinds k ON k.id = co.area_kind_id WHERE $where", [$fromId, ...$args]);
        $sql = str_replace('FROM area_statistics a ', "FROM area_statistics a $join ", $this->base($level));
        $sql = str_replace('SELECT a.*,', 'SELECT a.*, p.total_voters AS prev_total, p.age_18_35 AS prev_youth, p.female_voters AS prev_female, p.male_voters AS prev_male,', $sql);
        $rows = $this->db->all("$sql WHERE $where ORDER BY $sortSql $dir, code LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), [$fromId, ...$args]);
        return ['rows' => $rows, 'total' => $total];
    }

    /** @return array{0:string,1:list<mixed>} */
    private function where(int $rsId, string $level, array $f): array
    {
        $w = ['a.registration_snapshot_id = ?', 'a.area_level_id = ?'];
        $args = [$rsId, self::LEVEL_IDS[$level]];
        if (!empty($f['county_id'])) {
            $w[] = 'a.county_id = ?';
            $args[] = (int) $f['county_id'];
        }
        if (!empty($f['constituency_id'])) {
            $w[] = 'a.constituency_id = ?';
            $args[] = (int) $f['constituency_id'];
        }
        if (empty($f['include_special']) && empty($f['county_id'])) {
            $w[] = "k.code = 'county'";
        }
        if (!empty($f['area_ids'])) {
            $w[] = 'a.area_id IN (' . implode(',', array_map('intval', $f['area_ids'])) . ')';
        }
        if (!empty($f['require_metric']) && isset(self::METRICS[$f['require_metric']])) {
            $w[] = self::METRICS[$f['require_metric']] . ' IS NOT NULL';
        }
        return [implode(' AND ', $w), $args];
    }
}
