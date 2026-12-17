<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Checks a parsed report before anything is saved.
 * Errors block the import; warnings are shown but do not.
 */
final class Validator
{
    /** Kenya's electoral units since 2012. A full national table should have exactly these. */
    public const EXPECTED = ['county' => 47, 'constituency' => 290, 'ward' => 1450];
    /** County codes that are not counties: diaspora and prisons. */
    public const SPECIAL_COUNTIES = ['048', '049'];
    public const DEPTH = ['county' => 1, 'constituency' => 2, 'ward' => 3, 'centre' => 4, 'station' => 5];
    private const PLURAL = ['county' => 'counties', 'constituency' => 'constituencies', 'ward' => 'wards',
        'centre' => 'registration centres', 'station' => 'polling stations'];

    public function validate(Report $r): void
    {
        if ($r->tables === []) {
            $r->errors[] = 'No data rows found.';
            return;
        }
        $levelsSeen = [];
        foreach ($r->tables as $n => $t) {
            $tag = 'Table ' . ($n + 1) . " ({$t->level})";
            if (isset($levelsSeen[$t->level])) {
                $r->errors[] = "$tag: two tables at the same level in one file.";
            }
            $levelsSeen[$t->level] = true;
            $this->validateTable($t, $tag, count($r->measures), $r);
        }
        // Tables at different levels in the same file must agree with each other.
        $this->crossCheck($r);
    }

    /** The code that identifies a row at its own level. */
    public static function ownCode(array $row): string
    {
        return $row['station_code'] ?? $row['centre_code'] ?? $row['ward_code'] ?? $row['const_code'] ?? $row['county_code'];
    }

    private function validateTable(Table $t, string $tag, int $width, Report $r): void
    {
        $level = $t->level;
        $seen = [];
        $parents = [];
        $sumByCounty = [];
        $grand = array_fill(0, $width, 0);
        $unitCount = 0;

        foreach ($t->rows as $row) {
            $key = self::ownCode($row);
            $keyLevel = $row['level'];
            if (isset($seen[$keyLevel][$key])) {
                $r->errors[] = "$tag line {$row['line']}: duplicate $keyLevel code $key.";
            }
            $seen[$keyLevel][$key] = true;

            if ($row['level'] !== $level) {
                if ($row['level'] === 'county' && in_array($row['county_code'], self::SPECIAL_COUNTIES, true)) {
                    // Diaspora / Prisons: a county-level row inside a ward or constituency table.
                } else {
                    $r->errors[] = "$tag line {$row['line']}: {$row['level']} row inside a $level table.";
                }
            } elseif (!in_array($row['county_code'], self::SPECIAL_COUNTIES, true)) {
                $unitCount++;
            }

            // Every code must sit under one parent only, and the long codes must start with
            // the codes of the areas printed on the same row.
            $chain = [['constituency', $row['const_code'], $row['county_code']],
                ['ward', $row['ward_code'], $row['const_code']],
                ['centre', $row['centre_code'], $row['ward_code']],
                ['station', $row['station_code'], $row['centre_code']]];
            foreach ($chain as [$lvl, $code, $parent]) {
                if ($code === null) {
                    continue;
                }
                $p = $parents[$lvl][$code] ?? null;
                if ($p !== null && $p !== $parent) {
                    $r->errors[] = "$tag line {$row['line']}: $lvl $code appears under $p and $parent.";
                }
                $parents[$lvl][$code] = $parent;
            }
            if ($row['centre_code'] !== null && (strlen($row['centre_code']) !== 13
                || !str_starts_with($row['centre_code'], $row['county_code'] . $row['const_code'] . $row['ward_code']))) {
                $r->errors[] = "$tag line {$row['line']}: centre code {$row['centre_code']} does not start with county {$row['county_code']}, constituency {$row['const_code']} and ward {$row['ward_code']}.";
            }
            if ($row['station_code'] !== null && !str_starts_with($row['station_code'], $row['centre_code'])) {
                $r->errors[] = "$tag line {$row['line']}: station code {$row['station_code']} does not start with centre code {$row['centre_code']}.";
            }

            foreach ($row['values'] as $i => $v) {
                $sumByCounty[$row['county_code']][$i] = ($sumByCounty[$row['county_code']][$i] ?? 0) + $v;
                $grand[$i] += $v;
            }
        }

        $expected = self::EXPECTED[$level] ?? null;
        if ($expected !== null && $t->scope === 'ALL' && $unitCount !== $expected) {
            $r->warnings[] = "$tag: $unitCount " . self::PLURAL[$level] . ", a full national table has $expected. Partial file or new boundaries?";
        }
        if ($t->scope !== 'ALL') {
            $r->warnings[] = "$tag: covers only county " . substr($t->scope, 1) . ' (' . ($t->rows[0]['county_name'] ?? '') . '), '
                . count($t->rows) . ' ' . self::PLURAL[$level] . '. Stored as a partial snapshot for that county.';
        }

        // County totals rows (ward and constituency tables may print them).
        foreach ($t->countyTotals as $code => $tot) {
            $sum = $sumByCounty[$code] ?? null;
            if ($sum === null) {
                $r->errors[] = "$tag: totals row for county $code but no rows for it.";
            } elseif ($sum !== $tot) {
                $r->errors[] = "$tag: county $code rows add up to " . implode('/', $sum)
                    . ' but its totals row says ' . implode('/', $tot) . '.';
            }
        }
        if ($t->countyTotals !== []) {
            foreach (array_keys($sumByCounty) as $code) {
                if (!isset($t->countyTotals[$code]) && !in_array((string) $code, self::SPECIAL_COUNTIES, true)) {
                    $r->warnings[] = "$tag: no totals row found for county $code, so it was not cross-checked.";
                }
            }
        }

        if ($t->grandTotal === null) {
            $r->errors[] = "$tag: no grand total row found, so the table cannot be checked.";
        } elseif ($t->grandTotal !== $grand) {
            $r->errors[] = "$tag: rows add up to " . implode('/', $grand) . ' but the grand total says '
                . implode('/', $t->grandTotal) . '.';
        }
    }

    private function crossCheck(Report $r): void
    {
        $n = count($r->tables);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $a = $r->tables[$i];
                $b = $r->tables[$j];
                [$errs] = self::compareTables($a->rows, $a->level, $b->rows, $b->level);
                foreach ($errs as $e) {
                    $r->errors[] = "{$a->level} table vs {$b->level} table: $e";
                }
            }
        }
    }

    /** Key of a row once rolled up to $level (a row above that level keeps its own key). */
    public static function keyAt(array $row, string $level): string
    {
        $d = self::DEPTH[$level];
        if ($d >= 5 && $row['station_code'] !== null) {
            return 'S' . $row['station_code'];
        }
        if ($d >= 4 && $row['centre_code'] !== null) {
            return 'R' . $row['centre_code'];
        }
        if ($d >= 3 && $row['ward_code'] !== null) {
            return 'W' . $row['ward_code'];
        }
        if ($d >= 2 && $row['const_code'] !== null) {
            return 'C' . $row['const_code'];
        }
        return 'K' . $row['county_code'];
    }

    /**
     * Do two tables of the same date agree? Both are rolled up to the coarser of the two levels
     * and compared area by area. Rows must carry comparable 'values' (same measures, same order).
     *
     *  - A file that covers one county only (prisons, diaspora) is compared for that county only.
     *  - Diaspora and Prisons may be missing from one side: the 2022 county, constituency and
     *    ward files leave them out, the centre file includes them. That is a note, not an error.
     *  - Where one side has a county only as a single county-level row (the Dec 2026 ward file
     *    prints Diaspora and Prisons that way), that county is compared on its county total.
     *
     * Used inside one file, by bin/crosscheck.php across files, and by the importer against
     * snapshots already in the database.
     *
     * @return array{0:list<string>,1:list<string>} errors, notes
     */
    public static function compareTables(array $rowsA, string $levelA, array $rowsB, string $levelB): array
    {
        $coarse = self::DEPTH[$levelA] <= self::DEPTH[$levelB] ? $levelA : $levelB;
        $roll = function (array $rows) use ($coarse): array {
            $out = [];
            foreach ($rows as $row) {
                $k = self::keyAt($row, $coarse);
                foreach ($row['values'] as $i => $v) {
                    $out[$row['county_code']][$k][$i] = ($out[$row['county_code']][$k][$i] ?? 0) + $v;
                }
            }
            return $out;
        };
        $a = $roll($rowsA);
        $b = $roll($rowsB);
        $onlyA = count($a) === 1 ? array_key_first($a) : null;
        $onlyB = count($b) === 1 ? array_key_first($b) : null;

        $errors = [];
        $notes = [];
        $compared = 0;
        $counties = array_unique([...array_keys($a), ...array_keys($b)]);
        sort($counties);
        foreach ($counties as $c) {
            $c = (string) $c;
            if (!isset($a[$c], $b[$c])) {
                if (($onlyA !== null && (string) $onlyA !== $c) || ($onlyB !== null && (string) $onlyB !== $c)) {
                    continue; // the other file only covers one county
                }
                if (in_array($c, self::SPECIAL_COUNTIES, true)) {
                    $notes[] = "county $c (" . ($c === '048' ? 'diaspora' : 'prisons') . ') is only in one of the two files, not compared.';
                } else {
                    $errors[] = "county $c is missing from one of the two files.";
                }
                continue;
            }
            $ka = $a[$c];
            $kb = $b[$c];
            // One side holds this county at a coarser level than the other: compare its total.
            $prefixes = fn (array $x) => array_unique(array_map(fn ($k) => $k[0], array_keys($x)));
            if ($prefixes($ka) !== $prefixes($kb)) {
                $sum = function (array $x): array {
                    $s = [];
                    foreach ($x as $vals) {
                        foreach ($vals as $i => $v) {
                            $s[$i] = ($s[$i] ?? 0) + $v;
                        }
                    }
                    return $s;
                };
                $ka = ['K' . $c => $sum($ka)];
                $kb = ['K' . $c => $sum($kb)];
            }
            foreach (array_unique([...array_keys($ka), ...array_keys($kb)]) as $k) {
                $compared++;
                if (!isset($ka[$k]) || !isset($kb[$k])) {
                    $errors[] = "$k is in one file but not the other.";
                } elseif ($ka[$k] !== $kb[$k]) {
                    $errors[] = "$k differs: " . implode('/', $ka[$k]) . ' vs ' . implode('/', $kb[$k]) . '.';
                }
            }
        }
        if ($compared === 0) {
            $notes[] = 'the two files share no areas, nothing compared.';
        }
        return [$errors, $notes];
    }

    /**
     * Polling stations listed per centre (station-level file) against the polling-station count
     * the centre file prints. Only centres present in the station file are checked.
     *
     * @return list<string>
     */
    public static function compareStationCounts(array $stationRows, array $centreRows, int $stationsIndex): array
    {
        $listed = [];
        foreach ($stationRows as $row) {
            $listed[$row['centre_code']] = ($listed[$row['centre_code']] ?? 0) + 1;
        }
        $printed = [];
        foreach ($centreRows as $row) {
            $printed[$row['centre_code']] = $row['values'][$stationsIndex];
        }
        $errs = [];
        foreach ($listed as $code => $n) {
            if (!isset($printed[$code])) {
                $errs[] = "centre $code has polling stations but is not in the centre file.";
            } elseif ($printed[$code] !== $n) {
                $errs[] = "centre $code: $n polling station(s) listed, centre file says {$printed[$code]}.";
            }
        }
        return $errs;
    }
}
