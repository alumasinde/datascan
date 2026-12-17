<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Support\Str;

/**
 * Registration centres and polling stations, read from the most detailed source file loaded for
 * a published date: the per-polling-station list when there is one, else the registration centre
 * list (which prints a polling-station count per centre). Figures are as IEBC printed them.
 */
final class PollingStationRepository
{
    private const LEVEL_COL = ['county' => 'county_id', 'constituency' => 'constituency_id', 'ward' => 'ward_id'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The source table to read for $date, or, when that date has no centre or station file, the
     * newest published date before it that does.
     *
     * @return array{snapshot_id:int,as_at_date:string,level:string}|null
     */
    public function source(string $date): ?array
    {
        $row = $this->db->one("SELECT s.id, s.as_at_date, l.code AS level
            FROM snapshots s
            JOIN area_levels l ON l.id = s.area_level_id
            JOIN registration_snapshots rs ON rs.as_at_date = s.as_at_date
            JOIN snapshot_statuses ss ON ss.id = rs.snapshot_status_id AND ss.is_public = 1
            WHERE s.scope_key = 'ALL' AND l.code IN ('centre', 'station') AND s.as_at_date <= ?
            ORDER BY s.as_at_date DESC, l.depth DESC LIMIT 1", [$date]);
        return $row ? ['snapshot_id' => (int) $row['id'], 'as_at_date' => $row['as_at_date'], 'level' => $row['level']] : null;
    }

    /** @return array{centres:int,stations:?int} for a county, constituency or ward */
    public function counts(array $src, string $level, int $areaId): array
    {
        $col = self::LEVEL_COL[$level];
        if ($src['level'] === 'station') {
            $r = $this->db->one("SELECT COUNT(DISTINCT registration_centre_id) c, COUNT(*) s FROM voter_counts
                WHERE snapshot_id = ? AND $col = ?", [$src['snapshot_id'], $areaId]);
            return ['centres' => (int) $r['c'], 'stations' => (int) $r['s']];
        }
        $r = $this->db->one("SELECT COUNT(*) c, SUM(csc.polling_stations) s FROM voter_counts vc
            LEFT JOIN centre_station_counts csc ON csc.snapshot_id = vc.snapshot_id AND csc.registration_centre_id = vc.registration_centre_id
            WHERE vc.snapshot_id = ? AND vc.$col = ?", [$src['snapshot_id'], $areaId]);
        return ['centres' => (int) $r['c'], 'stations' => $r['s'] === null ? null : (int) $r['s']];
    }

    /** @return array{centres:int,stations:?int} for the whole country */
    public function nationalCounts(array $src): array
    {
        if ($src['level'] === 'station') {
            $r = $this->db->one('SELECT COUNT(DISTINCT registration_centre_id) c, COUNT(*) s FROM voter_counts WHERE snapshot_id = ?', [$src['snapshot_id']]);
            return ['centres' => (int) $r['c'], 'stations' => (int) $r['s']];
        }
        $r = $this->db->one('SELECT COUNT(*) c, (SELECT SUM(polling_stations) FROM centre_station_counts WHERE snapshot_id = ?) s
            FROM voter_counts WHERE snapshot_id = ?', [$src['snapshot_id'], $src['snapshot_id']]);
        return ['centres' => (int) $r['c'], 'stations' => $r['s'] === null ? null : (int) $r['s']];
    }

    /**
     * Centres in a ward with their polling stations, largest centre first.
     *
     * @return list<array{code:string,name:string,voters:int,station_count:?int,stations:list<array{code:string,name:string,voters:int}>}>
     */
    public function centresInWard(array $src, int $wardId): array
    {
        if ($src['level'] === 'station') {
            $rows = $this->db->all('SELECT rc.iebc_code AS centre_code, rc.name AS centre_name, ps.iebc_code AS station_code,
                    ps.name AS station_name, vc.voters
                FROM voter_counts vc
                JOIN registration_centres rc ON rc.id = vc.registration_centre_id
                JOIN polling_stations ps ON ps.id = vc.polling_station_id
                WHERE vc.snapshot_id = ? AND vc.ward_id = ?
                ORDER BY rc.iebc_code, ps.iebc_code', [$src['snapshot_id'], $wardId]);
            $centres = [];
            foreach ($rows as $r) {
                $c = &$centres[$r['centre_code']];
                $c ??= ['code' => $r['centre_code'], 'name' => $r['centre_name'], 'voters' => 0, 'station_count' => 0, 'stations' => []];
                $c['voters'] += (int) $r['voters'];
                $c['station_count']++;
                $c['stations'][] = ['code' => $r['station_code'], 'name' => $r['station_name'], 'voters' => (int) $r['voters']];
                unset($c);
            }
            $centres = array_values($centres);
        } else {
            $centres = array_map(fn ($r) => ['code' => $r['code'], 'name' => $r['name'], 'voters' => (int) $r['voters'],
                'station_count' => $r['n'] === null ? null : (int) $r['n'], 'stations' => []],
                $this->db->all('SELECT rc.iebc_code AS code, rc.name, vc.voters, csc.polling_stations AS n
                    FROM voter_counts vc
                    JOIN registration_centres rc ON rc.id = vc.registration_centre_id
                    LEFT JOIN centre_station_counts csc ON csc.snapshot_id = vc.snapshot_id AND csc.registration_centre_id = vc.registration_centre_id
                    WHERE vc.snapshot_id = ? AND vc.ward_id = ?', [$src['snapshot_id'], $wardId]));
        }
        usort($centres, fn ($a, $b) => [$b['voters'], $a['code']] <=> [$a['voters'], $b['code']]);
        // IEBC prints names in capitals; keep them as printed and add a readable form for pages.
        foreach ($centres as &$c) {
            $c['display_name'] = Str::displayName($c['name']);
            foreach ($c['stations'] as &$s) {
                $s['display_name'] = Str::displayName($s['name']);
            }
            unset($s);
        }
        unset($c);
        return $centres;
    }
}
