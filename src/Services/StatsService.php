<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Repositories\AreaRepository;
use App\Repositories\PollingStationRepository;
use App\Repositories\SnapshotRepository;
use App\Repositories\StatisticsRepository;

/**
 * Every figure the public site and the API show is shaped here, so the dashboard, the area
 * pages, the share graphics and /api/v1 can never disagree.
 *
 * Output keeps three kinds of number apart:
 *  - "official": counts exactly as IEBC published them (or summed from IEBC rows);
 *  - "calculated": ratios and changes computed by this site from the official counts;
 *  - insights (in describe()): plain-language statements derived from the calculated values.
 * A figure the source does not contain is null, never estimated.
 */
final class StatsService
{
    public const LEVELS = ['county', 'constituency', 'ward'];

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly SnapshotRepository $snapshots,
        private readonly StatisticsRepository $stats,
        private readonly AreaRepository $areas,
        private readonly PollingStationRepository $stations,
    ) {
    }

    // ---- registration centres and polling stations ------------------------------------------

    /**
     * Centre and polling-station counts for Kenya ($level null) or one area, from the newest
     * published centre or station list up to the snapshot's date. With $withList, a ward also
     * gets its centres and their stations. Null when no such list has been published.
     */
    public function pollingStations(array $rs, ?string $level = null, ?array $area = null, bool $withList = false): ?array
    {
        $src = $this->stations->source($rs['as_at_date']);
        if ($src === null) {
            return null;
        }
        $counts = $level === null ? $this->stations->nationalCounts($src) : $this->stations->counts($src, $level, (int) $area['id']);
        if ($counts['centres'] === 0) {
            return null;
        }
        $out = $counts + [
            'as_at_date' => $src['as_at_date'],
            'same_date' => $src['as_at_date'] === $rs['as_at_date'],
            'source_level' => $src['level'],
        ];
        if ($withList && $level === 'ward') {
            $out['list'] = $this->stations->centresInWard($src, (int) $area['id']);
        }
        return $out;
    }

    // ---- snapshots -------------------------------------------------------------------------

    /** Published snapshot by id/date, or the latest one. Throws 404 when none is published. */
    public function snapshot(?string $idOrDate = null): array
    {
        $rs = ($idOrDate === null || $idOrDate === '' || $idOrDate === 'latest')
            ? $this->snapshots->latestPublished()
            : $this->snapshots->findPublished($idOrDate);
        if ($rs === null) {
            throw $idOrDate ? HttpException::notFound('No published snapshot matches "' . $idOrDate . '".')
                : new HttpException(404, 'No registration snapshot has been published yet.', 'no_published_snapshot');
        }
        return $rs;
    }

    /** @return list<array> newest first */
    public function publishedSnapshots(): array
    {
        return array_map(fn ($r) => $this->snapshotMeta($r), $this->snapshots->published());
    }

    public function previous(array $rs): ?array
    {
        return $this->snapshots->previousPublished($rs['as_at_date']);
    }

    public function snapshotMeta(array $rs, bool $withSources = false): array
    {
        $meta = [
            'id' => (int) $rs['id'],
            'as_at_date' => $rs['as_at_date'],
            'title' => $rs['title'] ?: 'Registered voters as at ' . date('j F Y', strtotime($rs['as_at_date'])),
            'source' => $this->config->get('DATA_SOURCE_LABEL', 'IEBC'),
            'total_registered' => (int) $rs['total_registered'],
            'has_sex_breakdown' => (bool) $rs['has_sex_breakdown'],
            'has_age_breakdown' => (bool) $rs['has_age_breakdown'],
            'deepest_level' => $rs['deepest_level'],
            'validation_status' => $rs['validation_status'],
            'published_at' => $rs['published_at'],
        ];
        if ($rs['validation_status'] === 'exceptions' && $rs['exception_note']) {
            $meta['documented_exceptions'] = $rs['exception_note'];
        }
        if ($withSources) {
            $meta['source_documents'] = array_map(fn ($s) => [
                'file' => $s['original_filename'],
                'title' => $s['title'],
                'level' => $s['level'],
                'scope' => $s['scope_key'],
                'printed_total' => $s['grand_total'] !== null ? (int) $s['grand_total'] : null,
                'areas' => (int) $s['area_count'],
                'sha256' => $s['sha256'],
            ], $this->snapshots->sources($rs['as_at_date']));
            $report = json_decode((string) $rs['validation_report'], true) ?: [];
            $meta['validation'] = array_map(fn ($c) => ['check' => $c['check'], 'status' => $c['status'], 'detail' => $c['detail']], $report['checks'] ?? []);
        }
        return $meta;
    }

    // ---- national ---------------------------------------------------------------------------

    public function overview(array $rs): array
    {
        $n = $this->national((int) $rs['id']);
        $prev = $this->previous($rs);
        $p = $prev ? $this->national((int) $prev['id']) : null;
        $counts = $this->db->one('SELECT SUM(area_level_id = 1) AS counties, SUM(area_level_id = 2) AS constituencies,
                SUM(area_level_id = 3) AS wards FROM area_statistics a
                JOIN counties co ON co.id = a.county_id JOIN area_kinds k ON k.id = co.area_kind_id
                WHERE registration_snapshot_id = ? AND k.code = \'county\'', [$rs['id']]);
        $special = $this->stats->list((int) $rs['id'], 'county', ['include_special' => true], 'total', 'desc', 10)['rows'];
        $special = array_values(array_filter($special, fn ($r) => $r['kind'] !== 'county'));

        return [
            'area' => ['level' => 'national', 'code' => 'KE', 'name' => 'Kenya'],
            'official' => $this->officialBlock($n),
            'calculated' => $this->calculatedBlock($n, null, $p),
            'area_counts' => array_map('intval', $counts ?: []),
            'special_areas' => array_map(fn ($r) => ['code' => $r['code'], 'name' => $r['name'], 'kind' => $r['kind'],
                'registered_voters' => (int) $r['total_voters']], $special),
            'previous_snapshot' => $prev ? ['id' => (int) $prev['id'], 'as_at_date' => $prev['as_at_date']] : null,
        ];
    }

    /** National figures: the sum of every county-level row (diaspora and prisons included). */
    public function national(int $rsId): array
    {
        $cols = ['total_voters', 'male_voters', 'female_voters', 'others_voters', 'age_18_35', 'age_36_plus',
            'male_18_35', 'female_18_35', 'others_18_35', 'male_36_plus', 'female_36_plus', 'others_36_plus'];
        // SUM over NULLs gives NULL only when every row is NULL; a partial breakdown must stay NULL too.
        $sel = implode(', ', array_map(fn ($c) => "IF(COUNT($c) = COUNT(*), SUM($c), NULL) AS $c", $cols));
        $row = $this->db->one("SELECT $sel FROM area_statistics WHERE registration_snapshot_id = ? AND area_level_id = 1", [$rsId]) ?: [];
        $total = (int) ($row['total_voters'] ?? 0);
        $row['youth_share'] = $row['age_18_35'] !== null && $total > 0 ? $row['age_18_35'] / $total : null;
        $row['female_share'] = $row['female_voters'] !== null && $total > 0 ? $row['female_voters'] / $total : null;
        return $row;
    }

    // ---- areas ------------------------------------------------------------------------------

    /** Resolve "47", "047", or a slug (slug needs a parent county for constituencies and wards). */
    public function area(string $level, string $idOrSlug, ?int $countyId = null): array
    {
        $a = match ($level) {
            'county' => $this->areas->county($idOrSlug),
            'constituency' => $this->areas->constituency($idOrSlug, $countyId),
            'ward' => $this->areas->ward($idOrSlug, $countyId),
            default => null,
        };
        if ($a === null) {
            throw HttpException::notFound("No $level matches \"$idOrSlug\".");
        }
        return $a;
    }

    /** County filter value from the query string: IEBC code or slug. */
    public function countyFilter(?string $v): ?array
    {
        if ($v === null || $v === '') {
            return null;
        }
        $c = $this->areas->county($v);
        if ($c === null) {
            throw HttpException::badRequest('Unknown county.', ['county_id' => 'No county with that code or slug.']);
        }
        return $c;
    }

    public function constituencyFilter(?string $v, ?int $countyId = null): ?array
    {
        if ($v === null || $v === '') {
            return null;
        }
        $c = $this->areas->constituency($v, $countyId);
        if ($c === null) {
            throw HttpException::badRequest('Unknown constituency.', ['constituency_id' => 'No constituency with that code or slug.']);
        }
        return $c;
    }

    /** Full profile of one area in one snapshot, with ranks, change and child areas. */
    public function profile(array $rs, string $level, array $area): array
    {
        $rsId = (int) $rs['id'];
        $row = $this->stats->one($rsId, $level, (int) $area['id']);
        if ($row === null) {
            throw new HttpException(404, 'This area has no figures in the selected snapshot.', 'not_in_snapshot');
        }
        $prev = $this->previous($rs);
        $prevRow = $prev ? $this->stats->one((int) $prev['id'], $level, (int) $area['id']) : null;
        $parent = match ($level) {
            'county' => null,
            'constituency' => ['county_id', (int) $row['county_id'], 'county'],
            'ward' => ['constituency_id', (int) $row['constituency_id'], 'constituency'],
        };
        $parentRow = null;
        if ($parent) {
            $parentRow = $this->stats->one($rsId, $parent[2], $parent[1]);
        }
        $national = $this->national($rsId);
        $out = $this->present($row, $level, $national, $parentRow, $prevRow);
        $out['ranks'] = $this->ranks($rsId, $level, $row, null, null);
        if ($parent) {
            $out['ranks_within_' . $parent[2]] = $this->ranks($rsId, $level, $row, $parent[0], $parent[1]);
        }
        $child = ['county' => 'constituency', 'constituency' => 'ward', 'ward' => null][$level];
        if ($child) {
            $filter = $level === 'county' ? ['county_id' => (int) $area['id']] : ['constituency_id' => (int) $area['id']];
            $kids = $this->stats->list($rsId, $child, $filter, 'total', 'desc', 500)['rows'];
            $out['children'] = ['level' => $child, 'items' => array_map(fn ($k) => $this->present($k, $child, $national, $row), $kids)];
        }
        $out['previous_snapshot'] = $prev ? ['id' => (int) $prev['id'], 'as_at_date' => $prev['as_at_date']] : null;
        return $out;
    }

    /** @return array<string, array{position:int,out_of:int}|null> */
    private function ranks(int $rsId, string $level, array $row, ?string $parentCol, ?int $parentId): array
    {
        if ($row['kind'] !== 'county') {
            return [];
        }
        $out = [];
        foreach (['total' => 'total_voters', 'youth_share' => 'youth_share', 'female_share' => 'female_share'] as $metric => $col) {
            $out[$metric] = $this->stats->rank($rsId, $level, $metric, $row[$col], $parentCol, $parentId);
        }
        return $out;
    }

    /**
     * @param array{county_id?:int|null,constituency_id?:int|null,include_special?:bool} $filters
     * @return array{items:list<array>,total:int}
     */
    public function list(array $rs, string $level, array $filters, string $sort, string $order, int $limit, int $offset): array
    {
        $rsId = (int) $rs['id'];
        if (in_array($sort, StatisticsRepository::BREAKDOWN_METRICS, true)) {
            $filters['require_metric'] = $sort;
        }
        $res = $this->stats->list($rsId, $level, $filters, $sort, $order, $limit, $offset);
        $national = $this->national($rsId);
        $parents = $this->parentRows($rsId, $level, $res['rows']);
        return [
            'items' => array_map(fn ($r) => $this->present($r, $level, $national, $parents[$this->parentKey($level, $r)] ?? null), $res['rows']),
            'total' => $res['total'],
        ];
    }

    /** Side-by-side comparison of 2-6 areas at one level. */
    public function compare(array $rs, string $level, array $areaIds): array
    {
        $rsId = (int) $rs['id'];
        $rows = $this->stats->many($rsId, $level, $areaIds);
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['area_id']] = $r;
        }
        $national = $this->national($rsId);
        $prev = $this->previous($rs);
        $prevRows = [];
        if ($prev) {
            foreach ($this->stats->many((int) $prev['id'], $level, $areaIds) as $r) {
                $prevRows[(int) $r['area_id']] = $r;
            }
        }
        $items = [];
        foreach ($areaIds as $id) {
            if (isset($byId[$id])) {
                $items[] = $this->present($byId[$id], $level, $national, null, $prevRows[$id] ?? null);
            }
        }
        return ['level' => $level, 'items' => $items, 'previous_snapshot' => $prev ? $prev['as_at_date'] : null];
    }

    /** One area (or the nation) across all published snapshots, oldest first. */
    public function series(string $level, ?array $area): array
    {
        if ($level === 'national') {
            $points = [];
            foreach (array_reverse($this->snapshots->published()) as $s) {
                $n = $this->national((int) $s['id']);
                $points[] = ['as_at_date' => $s['as_at_date']] + $this->seriesPoint($n);
            }
        } else {
            $points = array_map(fn ($r) => ['as_at_date' => $r['as_at_date']] + $this->seriesPoint($r), $this->stats->series($level, (int) $area['id']));
        }
        $prev = null;
        foreach ($points as &$p) {
            $p['change'] = $prev ? $p['registered_voters'] - $prev['registered_voters'] : null;
            $p['change_pct'] = $prev && $prev['registered_voters'] > 0 ? round(($p['registered_voters'] - $prev['registered_voters']) / $prev['registered_voters'], 6) : null;
            $prev = $p;
        }
        unset($p);
        return [
            'area' => $level === 'national' ? ['level' => 'national', 'code' => 'KE', 'name' => 'Kenya'] : $this->areaRef($area, $level),
            'points' => $points,
        ];
    }

    private function seriesPoint(array $r): array
    {
        return [
            'registered_voters' => (int) $r['total_voters'],
            'male' => $this->int($r['male_voters']),
            'female' => $this->int($r['female_voters']),
            'age_18_35' => $this->int($r['age_18_35']),
            'youth_share' => $this->ratio($r['youth_share']),
        ];
    }

    /** Change between two published snapshots for every area present in both. */
    public function growth(array $from, array $to, string $level, array $filters, string $sort, string $order, int $limit, int $offset): array
    {
        if ($from['as_at_date'] >= $to['as_at_date']) {
            throw HttpException::badRequest('"from" must be an earlier snapshot than "to".');
        }
        $nFrom = $this->national((int) $from['id']);
        $nTo = $this->national((int) $to['id']);
        $res = $this->stats->growth((int) $from['id'], (int) $to['id'], $level, $filters, $sort, $order, $limit, $offset);
        $items = array_map(function ($r) use ($level) {
            $change = (int) $r['total_voters'] - (int) $r['prev_total'];
            return [
                'area' => $this->areaRef($r, $level),
                'from' => (int) $r['prev_total'],
                'to' => (int) $r['total_voters'],
                'change' => $change,
                'change_pct' => (int) $r['prev_total'] > 0 ? round($change / (int) $r['prev_total'], 6) : null,
            ];
        }, $res['rows']);
        $nChange = (int) $nTo['total_voters'] - (int) $nFrom['total_voters'];
        return [
            'from' => $this->snapshotMeta($from),
            'to' => $this->snapshotMeta($to),
            'national' => ['from' => (int) $nFrom['total_voters'], 'to' => (int) $nTo['total_voters'], 'change' => $nChange,
                'change_pct' => (int) $nFrom['total_voters'] > 0 ? round($nChange / (int) $nFrom['total_voters'], 6) : null],
            'items' => $items,
            'total' => $res['total'],
        ];
    }

    /**
     * Values for colouring the map: code => value, plus five quantile breaks.
     * @return array{metric:string,values:array<string,float|int|null>,breaks:list<float|int>,available:bool}
     */
    public function mapValues(array $rs, string $level, string $metric, ?int $countyId): array
    {
        $col = ['total' => 'total_voters', 'youth_share' => 'youth_share', 'female_share' => 'female_share', 'youth' => 'age_18_35'][$metric] ?? 'total_voters';
        $filters = $countyId ? ['county_id' => $countyId] : [];
        $rows = $this->stats->list((int) $rs['id'], $level, $filters, 'total', 'desc', 2000)['rows'];
        $values = [];
        foreach ($rows as $r) {
            $values[$r['code']] = $r[$col] === null ? null : ($col === 'youth_share' || $col === 'female_share' ? (float) $r[$col] : (int) $r[$col]);
        }
        $nums = array_values(array_filter($values, fn ($v) => $v !== null));
        sort($nums);
        $breaks = [];
        if ($nums !== []) {
            foreach ([0.2, 0.4, 0.6, 0.8] as $q) {
                $breaks[] = $nums[(int) floor($q * (count($nums) - 1))];
            }
        }
        return ['metric' => $metric, 'values' => $values, 'breaks' => $breaks, 'available' => $nums !== []];
    }

    // ---- presentation -----------------------------------------------------------------------

    /** One area row in the public shape. */
    public function present(array $r, string $level, ?array $national = null, ?array $parent = null, ?array $previous = null): array
    {
        return [
            'area' => $this->areaRef($r, $level),
            'official' => $this->officialBlock($r),
            'calculated' => $this->calculatedBlock($r, $national, $previous, $parent, $level),
        ];
    }

    public function areaRef(array $r, string $level): array
    {
        $ref = [
            'level' => $level,
            'code' => $r['code'] ?? $r['iebc_code'],
            'name' => $r['display_name'] ?? $r['name'],
            'slug' => $r['slug'],
            'kind' => $r['kind'] ?? 'county',
        ];
        if ($level !== 'county') {
            $ref['county'] = ['code' => $r['county_code'], 'name' => $r['county_name'], 'slug' => $r['county_slug']];
        }
        if ($level === 'ward') {
            $ref['constituency'] = ['code' => $r['constituency_code'], 'name' => $r['constituency_name'], 'slug' => $r['constituency_slug']];
        }
        $ref['path'] = $this->path($level, $ref);
        return $ref;
    }

    /** Public page path for an area. */
    public function path(string $level, array $ref): string
    {
        return match ($level) {
            'county' => '/counties/' . $ref['slug'],
            'constituency' => '/counties/' . $ref['county']['slug'] . '/constituencies/' . $ref['slug'],
            'ward' => '/counties/' . $ref['county']['slug'] . '/wards/' . $ref['slug'],
            default => '/',
        };
    }

    private function officialBlock(array $r): array
    {
        return [
            'registered_voters' => (int) $r['total_voters'],
            'male' => $this->int($r['male_voters'] ?? null),
            'female' => $this->int($r['female_voters'] ?? null),
            'others' => $this->int($r['others_voters'] ?? null),
            'age_18_35' => $this->int($r['age_18_35'] ?? null),
            'age_36_plus' => $this->int($r['age_36_plus'] ?? null),
            'by_age_and_sex' => ($r['male_18_35'] ?? null) === null ? null : [
                '18_35' => ['male' => (int) $r['male_18_35'], 'female' => (int) $r['female_18_35'], 'others' => (int) $r['others_18_35']],
                '36_plus' => ['male' => (int) $r['male_36_plus'], 'female' => (int) $r['female_36_plus'], 'others' => (int) $r['others_36_plus']],
            ],
        ];
    }

    private function calculatedBlock(array $r, ?array $national, ?array $previous, ?array $parent = null, ?string $level = null): array
    {
        $total = (int) $r['total_voters'];
        $out = [
            'youth_share' => $this->ratio($r['youth_share'] ?? null),
            'female_share' => $this->ratio($r['female_share'] ?? null),
            'male_share' => ($r['male_voters'] ?? null) !== null && $total > 0 ? round($r['male_voters'] / $total, 6) : null,
        ];
        if ($national !== null && (int) $national['total_voters'] > 0) {
            $out['share_of_national'] = round($total / (int) $national['total_voters'], 6);
        }
        if ($parent !== null && (int) $parent['total_voters'] > 0) {
            $out['share_of_' . ($level === 'ward' ? 'constituency' : 'county')] = round($total / (int) $parent['total_voters'], 6);
        }
        if ($previous !== null) {
            $pt = (int) $previous['total_voters'];
            $out['change_since_previous'] = [
                'registered_voters' => $total - $pt,
                'registered_voters_pct' => $pt > 0 ? round(($total - $pt) / $pt, 6) : null,
                'male_pct' => $this->pctChange($r['male_voters'] ?? null, $previous['male_voters'] ?? null),
                'female_pct' => $this->pctChange($r['female_voters'] ?? null, $previous['female_voters'] ?? null),
                'age_18_35_pct' => $this->pctChange($r['age_18_35'] ?? null, $previous['age_18_35'] ?? null),
            ];
        }
        return $out;
    }

    /** Short factual statements for an area page, built only from calculated values. */
    public function describe(array $profile, array $rs): array
    {
        $a = $profile['area'];
        $o = $profile['official'];
        $c = $profile['calculated'];
        $out = [];
        $date = date('j F Y', strtotime($rs['as_at_date']));
        $out[] = sprintf('%s had %s registered voters as at %s.', $a['name'], number_format($o['registered_voters']), $date);
        if (isset($c['share_of_national'])) {
            $out[] = sprintf('That is %s%% of all registered voters in Kenya.', $this->pctText($c['share_of_national']));
        }
        if (($profile['ranks']['total'] ?? null) && $a['kind'] === 'county') {
            $r = $profile['ranks']['total'];
            $out[] = sprintf('It ranks %s of %d %s by number of registered voters.', $this->ordinal($r['position']), $r['out_of'], $this->plural($a['level']));
        }
        if ($c['youth_share'] !== null) {
            $out[] = sprintf('Voters aged 18 to 35 make up %s%% of its register.', $this->pctText($c['youth_share']));
        }
        if ($c['female_share'] !== null) {
            $out[] = sprintf('Women make up %s%% of registered voters.', $this->pctText($c['female_share']));
        }
        if (isset($c['change_since_previous'], $profile['previous_snapshot'])) {
            $ch = $c['change_since_previous'];
            $out[] = sprintf('The register %s by %s (%s%%) since %s.', $ch['registered_voters'] >= 0 ? 'grew' : 'shrank',
                number_format(abs($ch['registered_voters'])), $this->pctText(abs((float) $ch['registered_voters_pct'])),
                date('j F Y', strtotime($profile['previous_snapshot']['as_at_date'])));
        }
        return $out;
    }

    // ---- helpers ----------------------------------------------------------------------------

    /** @return array<string,array> parent rows keyed by parentKey */
    private function parentRows(int $rsId, string $level, array $rows): array
    {
        if ($level === 'county' || $rows === []) {
            return [];
        }
        $parentLevel = $level === 'ward' ? 'constituency' : 'county';
        $col = $level === 'ward' ? 'constituency_id' : 'county_id';
        $ids = array_values(array_unique(array_map(fn ($r) => (int) $r[$col], $rows)));
        $out = [];
        foreach ($this->stats->many($rsId, $parentLevel, $ids) as $p) {
            $out[$parentLevel . ':' . $p['area_id']] = $p;
        }
        return $out;
    }

    private function parentKey(string $level, array $r): string
    {
        return $level === 'ward' ? 'constituency:' . $r['constituency_id'] : 'county:' . $r['county_id'];
    }

    private function int(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    private function ratio(mixed $v): ?float
    {
        return $v === null ? null : round((float) $v, 6);
    }

    private function pctChange(mixed $now, mixed $before): ?float
    {
        if ($now === null || $before === null || (int) $before === 0) {
            return null;
        }
        return round(((int) $now - (int) $before) / (int) $before, 6);
    }

    private function pctText(float $ratio): string
    {
        return number_format($ratio * 100, 1);
    }

    private function ordinal(int $n): string
    {
        $s = ['th', 'st', 'nd', 'rd'];
        $v = $n % 100;
        return $n . ($s[($v - 20) % 10] ?? $s[$v] ?? $s[0]);
    }

    private function plural(string $level): string
    {
        return ['county' => 'counties', 'constituency' => 'constituencies', 'ward' => 'wards'][$level] ?? $level;
    }
}
