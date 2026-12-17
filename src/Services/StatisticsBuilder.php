<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Repositories\AreaRepository;
use App\Repositories\LookupRepository;
use App\Repositories\SnapshotRepository;

/**
 * Builds area_statistics for one registration snapshot from the stored base cells, then runs
 * the reconciliation checks (ward -> constituency -> county -> national -> printed total).
 *
 * Which source file feeds each level: IEBC may publish several files for one date (2022:
 * county, constituency, ward, centre, prisons and diaspora lists). For each level the builder
 * uses the richest national file (age/sex breakdown first) closest to that level, and fills in
 * any county that file leaves out (IEBC's 2022 county/constituency/ward files omit Diaspora
 * and Prisons) from another file of the same date. A figure that no file publishes stays NULL.
 */
final class StatisticsBuilder
{
    private const DEPTH = ['county' => 1, 'constituency' => 2, 'ward' => 3, 'centre' => 4, 'station' => 5];
    private const AREA_COL = ['county' => 'county_id', 'constituency' => 'constituency_id', 'ward' => 'ward_id'];
    private const CELLS = [
        'male_18_35' => ['18_35', 'male'], 'female_18_35' => ['18_35', 'female'], 'others_18_35' => ['18_35', 'others'],
        'male_36_plus' => ['36_plus', 'male'], 'female_36_plus' => ['36_plus', 'female'], 'others_36_plus' => ['36_plus', 'others'],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly SnapshotRepository $snapshots,
        private readonly AreaRepository $areas,
        private readonly LookupRepository $lookups,
    ) {
    }

    /**
     * Rebuild statistics and validation for the snapshot of $date (created as a draft if new).
     * $dataChanged is true after an import: a published snapshot then goes back to draft for review.
     * A plain rebuild of the same data keeps its status and any accepted exceptions, unless the
     * checks now fail.
     * @return array{id:int,validation_status:string,report:array}
     */
    public function build(string $date, bool $dataChanged = true): array
    {
        $this->areas->fillDisplayNamesAndSlugs();
        $rsId = $this->snapshots->ensureForDate($date);
        $sources = $this->db->all('SELECT s.id, l.code AS level, s.scope_key, rt.code AS report_type, s.grand_total
            FROM snapshots s JOIN area_levels l ON l.id = s.area_level_id JOIN report_types rt ON rt.id = s.report_type_id
            WHERE s.as_at_date = ?', [$date]);

        return $this->db->transaction(function () use ($rsId, $date, $sources, $dataChanged) {
            $this->db->run('DELETE FROM area_statistics WHERE registration_snapshot_id = ?', [$rsId]);
            $checks = [];
            if ($sources === []) {
                $checks[] = ['check' => 'sources', 'status' => 'fail', 'detail' => 'No imported source file for this date.'];
                return $this->finish($rsId, $date, $checks, [], null, $dataChanged);
            }

            $built = [];
            foreach (['county', 'constituency', 'ward'] as $level) {
                $built[$level] = $this->buildLevel($rsId, $level, $sources);
            }

            // National figures come from the county level, which covers every county the files list.
            $nat = $this->db->one('SELECT SUM(total_voters) total, COUNT(*) n,
                    SUM(male_voters) male, SUM(female_voters) female, SUM(others_voters) others, SUM(age_18_35) youth,
                    SUM(male_voters IS NULL) no_sex, SUM(age_18_35 IS NULL) no_age
                FROM area_statistics WHERE registration_snapshot_id = ? AND area_level_id = 1', [$rsId]);

            // Reconciliation value: the printed grand total of the national file covering the most
            // counties, plus the printed totals of county-only files (prisons, diaspora lists) for
            // counties that national file leaves out.
            $best = $this->db->one("SELECT s.id, s.grand_total, COUNT(DISTINCT vc.county_id) counties
                FROM snapshots s JOIN voter_counts vc ON vc.snapshot_id = s.id
                WHERE s.as_at_date = ? AND s.scope_key = 'ALL' GROUP BY s.id, s.grand_total
                ORDER BY counties DESC, s.grand_total DESC LIMIT 1", [$date]);
            $expectedTotal = null;
            if ($best) {
                $expectedTotal = (int) $best['grand_total'];
                $inBest = array_map('intval', array_column($this->db->all('SELECT DISTINCT county_id FROM voter_counts WHERE snapshot_id = ?', [$best['id']]), 'county_id'));
                $scoped = $this->db->all("SELECT s.scope_key, MAX(s.grand_total) AS grand_total, MAX(vc.county_id) AS county_id
                    FROM snapshots s JOIN voter_counts vc ON vc.snapshot_id = s.id
                    WHERE s.as_at_date = ? AND s.scope_key <> 'ALL' GROUP BY s.scope_key", [$date]);
                foreach ($scoped as $sc) {
                    if (!in_array((int) $sc['county_id'], $inBest, true)) {
                        $expectedTotal += (int) $sc['grand_total'];
                    }
                }
            }
            $total = (int) $nat['total'];

            $checks[] = $expectedTotal === null
                ? ['check' => 'national_total', 'status' => 'warn', 'detail' => 'No national file with a printed grand total.']
                : ['check' => 'national_total', 'status' => $total === $expectedTotal ? 'pass' : 'fail',
                    'detail' => 'Counties add up to ' . number_format($total) . '; printed total(s) ' . number_format($expectedTotal) . '.'];

            $checks = [...$checks, ...$this->rollUpChecks($rsId)];

            $countyCount = (int) $this->db->value("SELECT COUNT(*) FROM area_statistics a JOIN counties c ON c.id = a.area_id
                JOIN area_kinds k ON k.id = c.area_kind_id WHERE a.registration_snapshot_id = ? AND a.area_level_id = 1 AND k.code = 'county'", [$rsId]);
            foreach (['county' => [$countyCount, 47]] + ['constituency' => [$built['constituency']['regular'], 290], 'ward' => [$built['ward']['regular'], 1450]] as $lvl => [$have, $want]) {
                $checks[] = ['check' => "{$lvl}_count", 'status' => $have === $want ? 'pass' : ($have === 0 ? 'info' : 'warn'),
                    'detail' => $have === 0 ? "No $lvl-level figures in this snapshot." : "$have of $want {$lvl} areas have figures."];
            }

            $discrepancies = $this->snapshots->discrepancies($date);
            $hasSex = $nat['n'] > 0 && (int) $nat['no_sex'] === 0;
            $hasAge = $nat['n'] > 0 && (int) $nat['no_age'] === 0;
            $deepest = $built['ward']['rows'] > 0 ? 'ward' : ($built['constituency']['rows'] > 0 ? 'constituency' : 'county');

            $this->snapshots->update($rsId, [
                'expected_total' => $expectedTotal,
                'total_registered' => $total,
                'male_voters' => $hasSex ? (int) $nat['male'] : null,
                'female_voters' => $hasSex ? (int) $nat['female'] : null,
                'others_voters' => $hasSex ? (int) $nat['others'] : null,
                'youth_voters' => $hasAge ? (int) $nat['youth'] : null,
                'has_sex_breakdown' => (int) $hasSex,
                'has_age_breakdown' => (int) $hasAge,
                'deepest_area_level_id' => $this->lookups->id('area_levels', $deepest),
                'stats_built_at' => gmdate('Y-m-d H:i:s'),
            ]);
            return $this->finish($rsId, $date, $checks, $discrepancies, $built, $dataChanged);
        });
    }

    /** @return array{rows:int,regular:int,sources:list<int>} */
    private function buildLevel(int $rsId, string $level, array $sources): array
    {
        $depth = self::DEPTH[$level];
        $candidates = array_values(array_filter($sources, fn ($s) => $s['scope_key'] === 'ALL' && self::DEPTH[$s['level']] >= $depth));
        usort($candidates, fn ($a, $b) => [$a['report_type'] !== 'registration_disaggregated', self::DEPTH[$a['level']]]
            <=> [$b['report_type'] !== 'registration_disaggregated', self::DEPTH[$b['level']]]);
        // County-only files (prisons, diaspora station lists) can fill gaps after the national ones.
        $scoped = array_values(array_filter($sources, fn ($s) => $s['scope_key'] !== 'ALL' && self::DEPTH[$s['level']] >= $depth));
        $order = [...$candidates, ...$scoped];

        $covered = [];
        $used = [];
        $rows = 0;
        foreach ($order as $src) {
            $n = $this->insertFrom($rsId, $level, (int) $src['id'], $src['report_type'] === 'registration_disaggregated', $covered);
            if ($n > 0) {
                $used[] = (int) $src['id'];
                $rows += $n;
                $covered = array_map('intval', array_column($this->db->all('SELECT DISTINCT county_id FROM area_statistics
                    WHERE registration_snapshot_id = ? AND area_level_id = ?', [$rsId, $depth]), 'county_id'));
            }
        }
        $regular = (int) $this->db->value("SELECT COUNT(*) FROM area_statistics a JOIN counties c ON c.id = a.county_id
            JOIN area_kinds k ON k.id = c.area_kind_id WHERE a.registration_snapshot_id = ? AND a.area_level_id = ? AND k.code = 'county'", [$rsId, $depth]);
        return ['rows' => $rows, 'regular' => $regular, 'sources' => $used];
    }

    /** Aggregate one source file to $level for counties not yet covered. */
    private function insertFrom(int $rsId, string $level, int $sourceId, bool $disaggregated, array $skipCounties): int
    {
        $col = self::AREA_COL[$level];
        $levelId = self::DEPTH[$level];
        $ageIds = $this->lookups->map('age_bands');
        $sexIds = $this->lookups->map('sexes');

        $cellSql = [];
        $args = [];
        foreach (self::CELLS as $name => [$age, $sex]) {
            $cellSql[] = $disaggregated ? "SUM(CASE WHEN vc.age_band_id = ? AND vc.sex_id = ? THEN vc.voters ELSE 0 END) AS $name" : "NULL AS $name";
            if ($disaggregated) {
                array_push($args, $ageIds[$age], $sexIds[$sex]);
            }
        }
        $constCol = $level === 'county' ? 'NULL' : 'MAX(vc.constituency_id)';
        $skip = $skipCounties === [] ? '' : ' AND vc.county_id NOT IN (' . implode(',', array_map('intval', $skipCounties)) . ')';
        $sql = "SELECT vc.$col AS area_id, MAX(vc.county_id) AS county_id, $constCol AS constituency_id,
                       SUM(vc.voters) AS total_voters, " . implode(', ', $cellSql) . "
                FROM voter_counts vc WHERE vc.snapshot_id = ? AND vc.$col IS NOT NULL $skip
                GROUP BY vc.$col";
        $rows = $this->db->all($sql, [...$args, $sourceId]);
        if ($rows === []) {
            return 0;
        }
        $ins = $this->db->pdo()->prepare('INSERT INTO area_statistics (registration_snapshot_id, area_level_id, area_id, county_id, constituency_id,
                source_snapshot_id, total_voters, male_voters, female_voters, others_voters, age_18_35, age_36_plus,
                male_18_35, female_18_35, others_18_35, male_36_plus, female_36_plus, others_36_plus, youth_share, female_share)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($rows as $r) {
            $t = (int) $r['total_voters'];
            $c = array_map(fn ($k) => $r[$k] === null ? null : (int) $r[$k], array_combine(array_keys(self::CELLS), array_keys(self::CELLS)));
            $male = $disaggregated ? $c['male_18_35'] + $c['male_36_plus'] : null;
            $female = $disaggregated ? $c['female_18_35'] + $c['female_36_plus'] : null;
            $others = $disaggregated ? $c['others_18_35'] + $c['others_36_plus'] : null;
            $youth = $disaggregated ? $c['male_18_35'] + $c['female_18_35'] + $c['others_18_35'] : null;
            $older = $disaggregated ? $c['male_36_plus'] + $c['female_36_plus'] + $c['others_36_plus'] : null;
            $ins->execute([$rsId, $levelId, $r['area_id'], $r['county_id'], $r['constituency_id'], $sourceId, $t,
                $male, $female, $others, $youth, $older, ...array_values($c),
                $youth !== null && $t > 0 ? round($youth / $t, 5) : null,
                $female !== null && $t > 0 ? round($female / $t, 5) : null]);
        }
        return count($rows);
    }

    /** Wards must add up to their constituency, constituencies to their county. */
    private function rollUpChecks(int $rsId): array
    {
        $checks = [];
        $plural = ['ward' => 'wards', 'constituency' => 'constituencies'];
        foreach ([[3, 2, 'constituency_id', 'ward', 'constituency'], [2, 1, 'county_id', 'constituency', 'county']] as [$child, $parent, $col, $cName, $pName]) {
            $rows = $this->db->all("SELECT p.area_id, p.total_voters AS parent_total, SUM(c.total_voters) AS child_total
                FROM area_statistics c JOIN area_statistics p
                  ON p.registration_snapshot_id = c.registration_snapshot_id AND p.area_level_id = ? AND p.area_id = c.$col
                WHERE c.registration_snapshot_id = ? AND c.area_level_id = ?
                GROUP BY p.area_id, p.total_voters HAVING SUM(c.total_voters) <> p.total_voters", [$parent, $rsId, $child]);
            $count = (int) $this->db->value('SELECT COUNT(DISTINCT ' . $col . ') FROM area_statistics WHERE registration_snapshot_id = ? AND area_level_id = ?', [$rsId, $child]);
            if ($count === 0) {
                continue;
            }
            $checks[] = ['check' => "{$cName}_to_{$pName}", 'status' => $rows === [] ? 'pass' : 'fail',
                'detail' => $rows === [] ? "Every {$pName} equals the sum of its {$plural[$cName]} ($count checked)."
                    : count($rows) . " {$pName}(s) do not equal the sum of their {$plural[$cName]}.",
                'mismatches' => array_slice($rows, 0, 20)];
        }
        return $checks;
    }

    private function finish(int $rsId, string $date, array $checks, array $discrepancies, ?array $built, bool $dataChanged): array
    {
        $failed = array_filter($checks, fn ($c) => $c['status'] === 'fail');
        $status = $failed !== [] ? 'failed' : ($discrepancies !== [] ? 'exceptions' : 'passed');
        $report = [
            'date' => $date,
            'built_at' => gmdate('c'),
            'checks' => $checks,
            'discrepancies' => $discrepancies,
            'sources_used' => $built === null ? [] : array_map(fn ($b) => $b['sources'], $built),
        ];
        $current = $this->snapshots->find($rsId);
        $update = [
            'validation_status_id' => $this->lookups->id('validation_statuses', $status),
            'validation_report' => json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
        $sameReview = !$dataChanged && $current !== null && $status === $current['validation_status'];
        if (!$sameReview) {
            // New data, or different check results: review and publish again.
            if ($current && $current['status'] === 'published') {
                $update['snapshot_status_id'] = $this->lookups->id('snapshot_statuses', 'draft');
            }
            // Accepted exceptions no longer apply once the data changes.
            $update['exception_note'] = null;
            $update['exceptions_resolved_by'] = null;
            $update['exceptions_resolved_at'] = null;
        }
        $this->snapshots->update($rsId, $update);
        return ['id' => $rsId, 'validation_status' => $status, 'report' => $report];
    }
}
