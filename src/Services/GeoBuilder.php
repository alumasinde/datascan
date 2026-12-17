<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Support\Str;

/**
 * Turns third-party boundary files (geoBoundaries ADM1/ADM2/ADM3 for Kenya) into map files
 * keyed by IEBC code. Boundary files carry names only, so each shape is matched to an area
 * already imported from IEBC data: by name, then by which parent shape contains it, then by
 * closest spelling inside that parent. Nothing is invented: a shape that cannot be matched is
 * left out and listed in the report.
 *
 * Output (public/geo): counties.geojson, constituencies.geojson, wards/{county_code}.geojson,
 * each feature with properties {code, name}. Coordinates are simplified and rounded.
 */
final class GeoBuilder
{
    /** Boundary-file names that differ from IEBC county names. Matching is still checked by shape. */
    private const COUNTY_ALIASES = ['nairobi' => 'nairobicity', 'tharaka' => 'tharakanithi'];

    private array $report = [];

    public function __construct(private readonly Database $db)
    {
    }

    public function build(string $adm1, string $adm2, string $adm3, string $outDir): array
    {
        $this->report = ['unmatched' => [], 'missing' => [], 'fuzzy' => [], 'outside_own_constituency' => []];
        $counties = $this->features($adm1);
        $consts = $this->features($adm2);
        $wards = $this->features($adm3);

        // ---- counties: by name (with a short alias list) ----
        $dbCounties = $this->db->all("SELECT c.id, c.iebc_code AS code, c.name, c.display_name FROM counties c
            JOIN area_kinds k ON k.id = c.area_kind_id WHERE k.code = 'county'");
        $byName = [];
        foreach ($dbCounties as $c) {
            $byName[Str::normaliseForMatch($c['name'])] = $c;
        }
        $countyShapes = [];
        foreach ($counties as $f) {
            $n = Str::normaliseForMatch($f['properties']['shapeName']);
            $n = self::COUNTY_ALIASES[$n] ?? $n;
            $c = $byName[$n] ?? $this->closest($n, $byName, 'county', $f['properties']['shapeName']);
            if ($c === null) {
                $this->report['unmatched'][] = 'county: ' . $f['properties']['shapeName'];
                continue;
            }
            $countyShapes[$c['id']] = ['row' => $c, 'feature' => $f];
        }

        // ---- wards, first pass: exact names inside the county shape that holds them ----
        $dbWards = $this->db->all('SELECT w.id, w.iebc_code AS code, w.name, w.display_name, w.constituency_id, cn.county_id
            FROM wards w JOIN constituencies cn ON cn.id = w.constituency_id');
        $takenWards = [];
        [$wardShapes, $leftWards] = $this->matchLevel($wards, $dbWards, 'county_id', $countyShapes, 'ward', $takenWards, false);

        // ---- constituencies: by which IEBC constituency the wards inside each shape belong to ----
        // Boundary files use some pre-2013 constituency names, so the wards decide, not the name.
        $dbConsts = $this->db->all('SELECT cn.id, cn.iebc_code AS code, cn.name, cn.display_name, cn.county_id FROM constituencies cn');
        $constById = array_column($dbConsts, null, 'id');
        $points = [];
        foreach ($wardShapes as $w) {
            $points[] = [$this->interiorPoint($w['feature']['geometry']), (int) $w['row']['constituency_id']];
        }
        $constShapes = [];
        $leftConsts = [];
        $takenConsts = [];
        foreach ($consts as $f) {
            $votes = [];
            $box = $this->bbox($f['geometry']);
            foreach ($points as [$pt, $cid]) {
                if ($pt[0] >= $box[0] && $pt[0] <= $box[2] && $pt[1] >= $box[1] && $pt[1] <= $box[3]) {
                    foreach ($this->polygons($f['geometry']) as $poly) {
                        if ($this->inPolygon($pt, $poly)) {
                            $votes[$cid] = ($votes[$cid] ?? 0) + 1;
                            break;
                        }
                    }
                }
            }
            arsort($votes);
            $top = array_key_first($votes);
            $total = array_sum($votes);
            if ($top !== null && $votes[$top] >= 2 && $votes[$top] / $total >= 0.6 && !isset($takenConsts[$top])) {
                if ($votes[$top] / $total < 1) {
                    $this->report['fuzzy'][] = "constituency: \"{$f['properties']['shapeName']}\" -> {$constById[$top]['code']} {$constById[$top]['name']} ({$votes[$top]} of $total wards)";
                }
                $takenConsts[$top] = true;
                $constShapes[$top] = ['row' => $constById[$top], 'feature' => $f];
            } else {
                $leftConsts[] = $f;
            }
        }
        $rest = array_values(array_filter($dbConsts, fn ($c) => !isset($takenConsts[$c['id']])));
        [$more] = $this->matchLevel($leftConsts, $rest, 'county_id', $countyShapes, 'constituency', $takenConsts, true);
        $constShapes += $more;

        // ---- wards, second pass: the rest, by closest name inside the constituency shape ----
        $restWards = array_values(array_filter($dbWards, fn ($w) => !isset($takenWards[$w['id']])));
        [$moreWards] = $this->matchLevel($leftWards, $restWards, 'constituency_id', $constShapes, 'ward', $takenWards, true, $countyShapes);
        $wardShapes += $moreWards;

        // ---- check: every ward should sit inside its own constituency's shape ----
        foreach ($wardShapes as $w) {
            $pt = $this->interiorPoint($w['feature']['geometry']);
            $cs = $constShapes[$w['row']['constituency_id']] ?? null;
            if ($cs === null) {
                continue;
            }
            $inside = false;
            foreach ($this->polygons($cs['feature']['geometry']) as $poly) {
                $inside = $inside || $this->inPolygon($pt, $poly);
            }
            if (!$inside) {
                $this->report['outside_own_constituency'][] = "ward {$w['row']['code']} {$w['row']['name']} (shape \"{$w['feature']['properties']['shapeName']}\")";
            }
        }

        foreach ([[$dbCounties, $countyShapes, 'county'], [$dbConsts, $constShapes, 'constituency'], [$dbWards, $wardShapes, 'ward']] as [$all, $got, $lvl]) {
            foreach ($all as $a) {
                if (!isset($got[$a['id']])) {
                    $this->report['missing'][] = "$lvl {$a['code']} {$a['name']}";
                }
            }
        }

        // ---- write ----
        if (!is_dir($outDir . '/wards')) {
            mkdir($outDir . '/wards', 0775, true);
        }
        $this->write($outDir . '/counties.geojson', array_map(fn ($s) => $this->out($s, [], 0.004), $countyShapes));
        $countyCode = [];
        foreach ($dbCounties as $c) {
            $countyCode[$c['id']] = $c['code'];
        }
        $this->write($outDir . '/constituencies.geojson', array_map(fn ($s) => $this->out($s, ['county' => $countyCode[$s['row']['county_id']] ?? null], 0.002), $constShapes));
        $byCounty = [];
        foreach ($wardShapes as $s) {
            $byCounty[$countyCode[$s['row']['county_id']] ?? 'x'][] = $this->out($s, [], 0.0006);
        }
        foreach (glob($outDir . '/wards/*.geojson') ?: [] as $old) {
            unlink($old);
        }
        foreach ($byCounty as $code => $features) {
            $this->write($outDir . "/wards/$code.geojson", $features);
        }
        return [
            'counties' => count($countyShapes) . '/' . count($dbCounties),
            'constituencies' => count($constShapes) . '/' . count($dbConsts),
            'wards' => count($wardShapes) . '/' . count($dbWards),
        ] + $this->report;
    }

    /**
     * @param array<int,array{row:array,feature:array}> $parents keyed by parent id
     * @param array<int,bool> $taken ids already matched (updated)
     * @return array{0:array<int,array{row:array,feature:array}>,1:list<array>} matches, features left over
     */
    private function matchLevel(array $features, array $rows, string $parentCol, array $parents, string $level, array &$taken, bool $fuzzy, array $counties = []): array
    {
        $byName = [];
        $byParent = [];
        foreach ($rows as $r) {
            $byName[Str::normaliseForMatch($r['name'])][] = $r;
            $tk = $this->tokenKey($r['name']);
            if ($tk !== Str::normaliseForMatch($r['name'])) {
                $byName[$tk][] = $r;
            }
            $byParent[$r[$parentCol]][Str::normaliseForMatch($r['name'])] = $r;
        }
        $parentBoxes = [];
        foreach ($parents as $pid => $p) {
            $parentBoxes[$pid] = $this->bbox($p['feature']['geometry']);
        }
        $out = [];
        $later = [];
        foreach ($features as $f) {
            $name = $f['properties']['shapeName'];
            $n = Str::normaliseForMatch($name);
            if (!isset($byName[$n]) && isset($byName[$this->tokenKey($name)])) {
                $n = $this->tokenKey($name); // same words, other order: "Kisau/Kiteta" = "KITETA/KISAU"
            }
            $pt = $this->interiorPoint($f['geometry']);
            $parentId = $this->containing($pt, $parents, $parentBoxes);
            $cands = array_values(array_filter($byName[$n] ?? [], fn ($r) => !isset($taken[$r['id']])));
            if (count($cands) > 1 && $parentId !== null) {
                $cands = array_values(array_filter($cands, fn ($r) => (int) $r[$parentCol] === $parentId)) ?: $cands;
            }
            if (count($cands) === 1 && ($parentId === null || (int) $cands[0][$parentCol] === $parentId || count($byName[$n]) === 1)) {
                $taken[$cands[0]['id']] = true;
                $out[$cands[0]['id']] = ['row' => $cands[0], 'feature' => $f];
                continue;
            }
            $later[] = [$f, $n, $parentId, $name];
        }
        if (!$fuzzy) {
            return [$out, array_map(fn ($l) => $l[0], $later)];
        }
        // Second pass: closest spelling among the parent's areas not yet matched.
        foreach ($later as [$f, $n, $parentId, $name]) {
            $pool = [];
            foreach ($parentId !== null ? ($byParent[$parentId] ?? []) : [] as $k => $r) {
                if (!isset($taken[$r['id']])) {
                    $pool[$k] = $r;
                }
            }
            $r = $this->closest($n, $pool, $level, $name);
            if ($r === null && $counties !== []) {
                // Boundary sources differ a little; try the whole county.
                $cid = $this->containing($this->interiorPoint($f['geometry']), $counties, array_map(fn ($c) => $this->bbox($c['feature']['geometry']), $counties));
                $pool = [];
                foreach ($rows as $row) {
                    if ((int) $row['county_id'] === $cid && !isset($taken[$row['id']])) {
                        $pool[Str::normaliseForMatch($row['name'])] = $row;
                    }
                }
                $r = $this->closest($n, $pool, $level, $name);
            }
            if ($r === null) {
                $this->report['unmatched'][] = "$level: $name";
                continue;
            }
            $taken[$r['id']] = true;
            $out[$r['id']] = ['row' => $r, 'feature' => $f];
        }
        return [$out, []];
    }

    /** Words sorted, so word order does not matter. */
    private function tokenKey(string $name): string
    {
        $words = preg_split('/[^a-z0-9]+/', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        sort($words);
        return '~' . implode('', $words);
    }

    /** Closest name by similarity; accepted only when clearly close. */
    private function closest(string $n, array $pool, string $level, string $shapeName): ?array
    {
        $best = null;
        $bestScore = 0.0;
        foreach ($pool as $k => $r) {
            similar_text($n, (string) $k, $pct);
            $lev = levenshtein($n, (string) $k);
            $score = $pct - $lev;
            if (str_starts_with((string) $k, $n) || str_starts_with($n, (string) $k)) {
                $score += 20;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $r;
            }
        }
        if ($best === null || $bestScore < 55) {
            return null;
        }
        $this->report['fuzzy'][] = "$level: \"$shapeName\" -> {$best['code']} {$best['name']}";
        return $best;
    }

    private function features(string $file): array
    {
        if (!is_file($file)) {
            throw new \InvalidArgumentException("No such file: $file");
        }
        $d = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        return $d['features'] ?? [];
    }

    private function out(array $s, array $extra, float $tolerance): array
    {
        return [
            'type' => 'Feature',
            'properties' => ['code' => $s['row']['code'], 'name' => $s['row']['display_name'] ?: Str::displayName($s['row']['name'])] + $extra,
            'geometry' => $this->simplifyGeometry($s['feature']['geometry'], $tolerance),
        ];
    }

    private function write(string $path, array $features): void
    {
        usort($features, fn ($a, $b) => strcmp($a['properties']['code'], $b['properties']['code']));
        $json = json_encode(['type' => 'FeatureCollection', 'features' => array_values($features)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        file_put_contents($path, $json);
    }

    // ---- geometry ------------------------------------------------------------------------

    /** @return list<list<list<array{0:float,1:float}>>> polygons -> rings -> points */
    private function polygons(array $g): array
    {
        return match ($g['type']) {
            'Polygon' => [$g['coordinates']],
            'MultiPolygon' => $g['coordinates'],
            default => [],
        };
    }

    private function bbox(array $g): array
    {
        $b = [INF, INF, -INF, -INF];
        foreach ($this->polygons($g) as $poly) {
            foreach ($poly[0] as $p) {
                $b = [min($b[0], $p[0]), min($b[1], $p[1]), max($b[2], $p[0]), max($b[3], $p[1])];
            }
        }
        return $b;
    }

    /** A point inside the largest polygon: centroid if inside, else the midpoint of a horizontal scan line. */
    private function interiorPoint(array $g): array
    {
        $largest = null;
        $maxA = -1;
        foreach ($this->polygons($g) as $poly) {
            $a = abs($this->ringArea($poly[0]));
            if ($a > $maxA) {
                $maxA = $a;
                $largest = $poly;
            }
        }
        if ($largest === null) {
            return [0, 0];
        }
        $c = $this->centroid($largest[0]);
        if ($this->inPolygon($c, $largest)) {
            return $c;
        }
        // Scan line through the centroid's latitude: midpoint of the widest inside segment.
        $y = $c[1];
        $xs = [];
        $ring = $largest[0];
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            [$x1, $y1] = $ring[$i];
            [$x2, $y2] = $ring[$i + 1];
            if (($y1 > $y) !== ($y2 > $y)) {
                $xs[] = $x1 + ($y - $y1) * ($x2 - $x1) / ($y2 - $y1);
            }
        }
        sort($xs);
        $best = $c;
        $w = 0;
        for ($i = 0; $i + 1 < count($xs); $i += 2) {
            if ($xs[$i + 1] - $xs[$i] > $w) {
                $w = $xs[$i + 1] - $xs[$i];
                $best = [($xs[$i] + $xs[$i + 1]) / 2, $y];
            }
        }
        return $best;
    }

    private function containing(array $pt, array $parents, array $boxes): ?int
    {
        foreach ($parents as $pid => $p) {
            $b = $boxes[$pid];
            if ($pt[0] < $b[0] || $pt[0] > $b[2] || $pt[1] < $b[1] || $pt[1] > $b[3]) {
                continue;
            }
            foreach ($this->polygons($p['feature']['geometry']) as $poly) {
                if ($this->inPolygon($pt, $poly)) {
                    return (int) $pid;
                }
            }
        }
        return null;
    }

    private function inPolygon(array $pt, array $poly): bool
    {
        if (!$this->inRing($pt, $poly[0])) {
            return false;
        }
        for ($i = 1; $i < count($poly); $i++) {
            if ($this->inRing($pt, $poly[$i])) {
                return false;
            }
        }
        return true;
    }

    private function inRing(array $pt, array $ring): bool
    {
        $in = false;
        [$x, $y] = $pt;
        for ($i = 0, $j = count($ring) - 1; $i < count($ring); $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];
            if ((($yi > $y) !== ($yj > $y)) && ($x < ($xj - $xi) * ($y - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
                $in = !$in;
            }
        }
        return $in;
    }

    private function ringArea(array $ring): float
    {
        $a = 0.0;
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            $a += $ring[$i][0] * $ring[$i + 1][1] - $ring[$i + 1][0] * $ring[$i][1];
        }
        return $a / 2;
    }

    private function centroid(array $ring): array
    {
        $a = $this->ringArea($ring);
        if (abs($a) < 1e-12) {
            return $ring[0];
        }
        $cx = $cy = 0.0;
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            $f = $ring[$i][0] * $ring[$i + 1][1] - $ring[$i + 1][0] * $ring[$i][1];
            $cx += ($ring[$i][0] + $ring[$i + 1][0]) * $f;
            $cy += ($ring[$i][1] + $ring[$i + 1][1]) * $f;
        }
        return [$cx / (6 * $a), $cy / (6 * $a)];
    }

    private function simplifyGeometry(array $g, float $tol): array
    {
        $polys = [];
        foreach ($this->polygons($g) as $poly) {
            $rings = [];
            foreach ($poly as $ri => $ring) {
                $s = $this->douglasPeucker($ring, $tol);
                if (count($s) < 4) {
                    $s = count($ring) <= 8 ? $ring : $this->douglasPeucker($ring, $tol / 4);
                }
                if (count($s) < 4) {
                    if ($ri === 0) {
                        continue 2;
                    }
                    continue;
                }
                $rings[] = array_map(fn ($p) => [round($p[0], 4), round($p[1], 4)], $s);
            }
            $polys[] = $rings;
        }
        if ($polys === []) {
            return $g;
        }
        return count($polys) === 1 ? ['type' => 'Polygon', 'coordinates' => $polys[0]] : ['type' => 'MultiPolygon', 'coordinates' => $polys];
    }

    private function douglasPeucker(array $pts, float $tol): array
    {
        $n = count($pts);
        if ($n < 3) {
            return $pts;
        }
        $keep = array_fill(0, $n, false);
        $keep[0] = $keep[$n - 1] = true;
        $stack = [[0, $n - 1]];
        while ($stack) {
            [$a, $b] = array_pop($stack);
            $max = 0.0;
            $idx = -1;
            for ($i = $a + 1; $i < $b; $i++) {
                $d = $this->segDist($pts[$i], $pts[$a], $pts[$b]);
                if ($d > $max) {
                    $max = $d;
                    $idx = $i;
                }
            }
            if ($idx !== -1 && $max > $tol) {
                $keep[$idx] = true;
                $stack[] = [$a, $idx];
                $stack[] = [$idx, $b];
            }
        }
        $out = [];
        foreach ($pts as $i => $p) {
            if ($keep[$i]) {
                $out[] = $p;
            }
        }
        return $out;
    }

    private function segDist(array $p, array $a, array $b): float
    {
        $dx = $b[0] - $a[0];
        $dy = $b[1] - $a[1];
        if ($dx == 0 && $dy == 0) {
            return hypot($p[0] - $a[0], $p[1] - $a[1]);
        }
        $t = max(0, min(1, (($p[0] - $a[0]) * $dx + ($p[1] - $a[1]) * $dy) / ($dx * $dx + $dy * $dy)));
        return hypot($p[0] - ($a[0] + $t * $dx), $p[1] - ($a[1] + $t * $dy));
    }
}
