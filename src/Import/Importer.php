<?php

declare(strict_types=1);

namespace App\Import;

use PDO;

/**
 * Saves a validated Report into the schema in sql/schema.sql.
 *
 * Rules:
 *  - A report with any validation error is never saved; the attempt is logged as rejected.
 *  - Everything for one file happens in one transaction: all of it lands or none of it does.
 *  - Same file again (same SHA-256)                      -> "unchanged", nothing written.
 *  - Different file, same date and level, no $replace    -> "conflict", nothing written.
 *  - Different file, same date and level, with $replace  -> old counts deleted, new ones saved.
 *  - Area codes are the keys. Stored names are never overwritten; a different spelling is kept
 *    in area_name_variants. A constituency or ward that moves to another parent is an error.
 *  - Only base cells are stored (age band x sex); printed sub-totals were checked by the parser.
 *  - If the same date already exists at another level, the two must roll up to the same
 *    numbers, otherwise the import is rejected. IEBC's own files sometimes disagree (the 2022
 *    centre and ward files differ by 87 voters between two Kimilili wards); with
 *    $acceptDifferences the file is imported and every difference is kept in
 *    snapshot_discrepancies so the site can show it.
 *  - A snapshot is one date + level + scope. Scope is 'ALL' or one county ('K049' for the
 *    prisons list), so the prisons and diaspora station lists do not clash with each other.
 *
 * The SQL is kept portable so the test can run it on SQLite; production is MySQL/MariaDB.
 */
final class Importer
{
    /** report measure index => [age_band code, sex code]; sub-totals and total are skipped */
    private const DISAGG_CELLS = [
        0 => ['18_35', 'male'], 1 => ['18_35', 'female'], 2 => ['18_35', 'others'],
        4 => ['36_plus', 'male'], 5 => ['36_plus', 'female'], 6 => ['36_plus', 'others'],
    ];

    private array $ids = [];
    /** "table:code" => [id, parent id] for areas already looked up in this run */
    private array $areaCache = [];

    public function __construct(private PDO $db)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /** @return list<array{level:string, outcome:string, message:string, snapshot_id:?int}> */
    public function import(Report $r, string $originalName, bool $replace = false, bool $acceptDifferences = false): array
    {
        $results = [];
        $this->db->beginTransaction();
        try {
            $docId = $this->sourceDocument($r, $originalName);

            if (!$r->ok()) {
                $msg = implode("\n", $r->errors);
                $this->logRun($docId, null, 'rejected', $msg);
                $this->db->commit();
                return [['level' => '-', 'outcome' => 'rejected', 'message' => $msg, 'snapshot_id' => null]];
            }

            foreach ($r->tables as $t) {
                $results[] = $this->importTable($r, $t, $docId, $replace, $acceptDifferences);
            }

            $blocking = array_filter($results, fn ($x) => in_array($x['outcome'], ['conflict', 'rejected'], true));
            if ($blocking !== []) {
                // Nothing from this file is kept, only the log of why.
                $this->db->rollBack();
                $this->areaCache = [];
                $this->db->beginTransaction();
                $docId = $this->sourceDocument($r, $originalName);
                foreach ($blocking as $b) {
                    $this->logRun($docId, null, $b['outcome'], $b['message']);
                }
                $this->db->commit();
                return $results;
            }
            foreach ($results as $x) {
                $this->logRun($docId, $x['snapshot_id'], $x['outcome'], $x['message']);
            }
            $this->db->commit();
            return $results;
        } catch (\Throwable $e) {
            $this->areaCache = [];
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function importTable(Report $r, Table $t, int $docId, bool $replace, bool $acceptDifferences): array
    {
        $levelId = $this->id('area_levels', $t->level);
        $typeId = $this->id('report_types', $r->type);
        $grand = (int) $t->grandTotal[$r->totalIndex()];
        $what = $t->level . ($t->scope === 'ALL' ? '' : ' (county ' . substr($t->scope, 1) . ' only)');

        $existing = $this->one('SELECT id, source_document_id, grand_total FROM snapshots WHERE as_at_date = ? AND area_level_id = ? AND scope_key = ?',
            [$r->asAt, $levelId, $t->scope]);

        if ($existing && (int) $existing['source_document_id'] === $docId) {
            return ['level' => $t->level, 'outcome' => 'unchanged', 'snapshot_id' => (int) $existing['id'],
                'message' => "Already imported: $what snapshot for {$r->asAt}."];
        }
        if ($existing && !$replace) {
            return ['level' => $t->level, 'outcome' => 'conflict', 'snapshot_id' => (int) $existing['id'],
                'message' => "A different file is already loaded for {$r->asAt} ($what); grand total there "
                    . number_format((int) $existing['grand_total']) . ', this file ' . number_format($grand)
                    . '. Re-run with replace to swap it.'];
        }

        // Areas first, so a boundary problem stops the import before any counts are written.
        $areaIds = [];
        foreach ($t->rows as $row) {
            $areaIds[] = $this->areas($row, $docId);
        }

        if ($existing) {
            $snapId = (int) $existing['id'];
            foreach (['voter_counts', 'centre_station_counts', 'snapshot_discrepancies'] as $tbl) {
                $this->db->prepare("DELETE FROM $tbl WHERE snapshot_id = ?")->execute([$snapId]);
            }
            $this->db->prepare('UPDATE snapshots SET source_document_id = ?, report_type_id = ?, grand_total = ?, area_count = ? WHERE id = ?')
                ->execute([$docId, $typeId, $grand, count($t->rows), $snapId]);
            $outcome = 'replaced';
        } else {
            $this->db->prepare('INSERT INTO snapshots (as_at_date, area_level_id, scope_key, report_type_id, source_document_id, grand_total, area_count) VALUES (?,?,?,?,?,?,?)')
                ->execute([$r->asAt, $levelId, $t->scope, $typeId, $docId, $grand, count($t->rows)]);
            $snapId = (int) $this->db->lastInsertId();
            $outcome = 'imported';
        }

        $ins = $this->db->prepare('INSERT INTO voter_counts (snapshot_id, county_id, constituency_id, ward_id, registration_centre_id, polling_station_id, area_key, age_band_id, sex_id, voters) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $cells = $r->type === 'registration_disaggregated' ? self::DISAGG_CELLS : [$r->totalIndex() => ['all', 'all']];
        $stationsIdx = array_search('polling_stations', $r->measures, true);
        $insStations = $this->db->prepare('INSERT INTO centre_station_counts (snapshot_id, registration_centre_id, polling_stations) VALUES (?,?,?)');
        foreach ($t->rows as $n => $row) {
            [$countyId, $constId, $wardId, $centreId, $stationId] = $areaIds[$n];
            $key = Validator::keyAt($row, 'station');
            foreach ($cells as $i => [$age, $sex]) {
                $ins->execute([$snapId, $countyId, $constId, $wardId, $centreId, $stationId, $key,
                    $this->id('age_bands', $age), $this->id('sexes', $sex), $row['values'][$i]]);
            }
            if ($stationsIdx !== false && $centreId !== null) {
                $insStations->execute([$snapId, $centreId, $row['values'][$stationsIdx]]);
            }
        }

        // Same date at another level must agree (e.g. ward PDF vs county annex).
        [$mismatch, $notes] = $this->crossLevelCheck($r->asAt, $snapId, $t->level);
        $notes = array_values(array_unique(array_filter($notes, fn ($n) => !str_contains($n, 'share no areas'))));
        $noteText = $notes === [] ? '' : ' Note: ' . implode(' ', array_map('ucfirst', $notes));
        if ($mismatch !== []) {
            $list = implode('; ', array_map(fn ($x) => rtrim($x, '.'), array_slice(array_column($mismatch, 'text'), 0, 5))) . (count($mismatch) > 5 ? '; ...' : '');
            if (!$acceptDifferences) {
                return ['level' => $t->level, 'outcome' => 'rejected', 'snapshot_id' => null,
                    'message' => "Does not match another file already loaded for {$r->asAt} (" . count($mismatch)
                        . " difference(s)): $list. Import with accept-differences to load it and record them."];
            }
            $insD = $this->db->prepare('INSERT INTO snapshot_discrepancies (snapshot_id, other_snapshot_id, area_key, detail) VALUES (?,?,?,?)');
            foreach ($mismatch as $m) {
                $insD->execute([$snapId, $m['other'], $m['area'], mb_substr($m['text'], 0, 255)]);
            }
            return ['level' => $t->level, 'outcome' => 'imported_with_differences', 'snapshot_id' => $snapId,
                'message' => "Imported $what snapshot for {$r->asAt}, " . count($t->rows) . ' areas, ' . number_format($grand)
                    . ' voters, with ' . count($mismatch) . " recorded difference(s) from another file: $list.$noteText"];
        }

        return ['level' => $t->level, 'outcome' => $outcome, 'snapshot_id' => $snapId,
            'message' => ucfirst($outcome) . ": $what snapshot for {$r->asAt}, " . count($t->rows)
                . ' areas, ' . number_format($grand) . " voters.$noteText"];
    }

    /** @return array{0:int,1:?int,2:?int,3:?int,4:?int} county, constituency, ward, centre, station ids */
    private function areas(array $row, int $docId): array
    {
        $kind = ['048' => 'diaspora', '049' => 'prisons'][$row['county_code']] ?? 'county';
        $countyId = $this->area('counties', 'county', $row['county_code'], $row['county_name'], null, null,
            ['area_kind_id' => $this->id('area_kinds', $kind)], $docId);
        $constId = $row['const_code'] === null ? null
            : $this->area('constituencies', 'constituency', $row['const_code'], $row['const_name'], 'county_id', $countyId, [], $docId);
        $wardId = $row['ward_code'] === null ? null
            : $this->area('wards', 'ward', $row['ward_code'], $row['ward_name'], 'constituency_id', $constId, [], $docId);
        $centreId = $row['centre_code'] === null ? null
            : $this->area('registration_centres', 'centre', $row['centre_code'], $row['centre_name'], 'ward_id', $wardId,
                ['centre_no' => substr($row['centre_code'], -3)], $docId);
        $stationId = $row['station_code'] === null ? null
            : $this->area('polling_stations', 'station', $row['station_code'], $row['station_name'], 'registration_centre_id', $centreId,
                ['station_no' => substr($row['station_code'], -2)], $docId);
        return [$countyId, $constId, $wardId, $centreId, $stationId];
    }

    private function area(string $table, string $level, string $code, string $name, ?string $parentCol, ?int $parentId, array $extra, int $docId): int
    {
        $ck = "$table:$code:$name";
        if (isset($this->areaCache[$ck]) && $this->areaCache[$ck][1] === $parentId) {
            return $this->areaCache[$ck][0];
        }
        $id = $this->lookupArea($table, $level, $code, $name, $parentCol, $parentId, $extra, $docId);
        $this->areaCache[$ck] = [$id, $parentId];
        return $id;
    }

    private function lookupArea(string $table, string $level, string $code, string $name, ?string $parentCol, ?int $parentId, array $extra, int $docId): int
    {
        $cols = 'id, name' . ($parentCol ? ", $parentCol AS parent_id" : '');
        $found = $this->one("SELECT $cols FROM $table WHERE iebc_code = ?", [$code]);
        if ($found) {
            if ($parentCol && (int) $found['parent_id'] !== $parentId) {
                throw new \RuntimeException("Boundary change? $level $code ($name) is under a different parent than before. Import stopped.");
            }
            if ($found['name'] !== $name) {
                $exists = $this->one('SELECT id FROM area_name_variants WHERE area_level_id = ? AND iebc_code = ? AND name = ?',
                    [$this->id('area_levels', $level), $code, $name]);
                if (!$exists) {
                    $this->db->prepare('INSERT INTO area_name_variants (area_level_id, iebc_code, name, first_seen_source_document_id) VALUES (?,?,?,?)')
                        ->execute([$this->id('area_levels', $level), $code, $name, $docId]);
                }
            }
            return (int) $found['id'];
        }
        $data = ['iebc_code' => $code, 'name' => $name] + ($parentCol ? [$parentCol => $parentId] : []) + $extra;
        $sql = "INSERT INTO $table (" . implode(',', array_keys($data)) . ') VALUES (' . rtrim(str_repeat('?,', count($data)), ',') . ')';
        $this->db->prepare($sql)->execute(array_values($data));
        return (int) $this->db->lastInsertId();
    }

    /**
     * Compare a new snapshot with every other snapshot of the same date, using the same rules as
     * the parser (Validator::compareTables), plus polling-station counts per centre.
     *
     * @return array{0:list<array{other:int,area:string,text:string}>,1:list<string>}
     */
    private function crossLevelCheck(string $date, int $snapId, string $level): array
    {
        $others = $this->all('SELECT s.id, l.code AS level FROM snapshots s JOIN area_levels l ON l.id = s.area_level_id WHERE s.as_at_date = ? AND s.id <> ?',
            [$date, $snapId]);
        if ($others === []) {
            return [[], []];
        }
        $mine = $this->snapshotRows($snapId);
        $mismatch = [];
        $notes = [];
        foreach ($others as $o) {
            $theirs = $this->snapshotRows((int) $o['id']);
            $a = $mine;
            $b = $theirs;
            // Compare cell by cell only when both hold the same cells; otherwise on totals.
            $width = fn (array $rows) => array_unique(array_map(fn ($x) => count($x['values']), $rows));
            if ($width($a) !== $width($b) || $width($a) === [1]) {
                $a = array_map(fn ($x) => ['values' => [array_sum($x['values'])]] + $x, $a);
                $b = array_map(fn ($x) => ['values' => [array_sum($x['values'])]] + $x, $b);
            }
            [$errs, $n] = Validator::compareTables($a, $level, $b, $o['level']);
            $notes = [...$notes, ...$n];

            // Polling stations listed in a station file against the centre file's counts.
            $stationFile = $level === 'station' ? $mine : ($o['level'] === 'station' ? $theirs : null);
            $centreSnap = $level === 'centre' ? $snapId : ($o['level'] === 'centre' ? (int) $o['id'] : null);
            if ($stationFile !== null && $centreSnap !== null) {
                $counts = $this->all('SELECT rc.iebc_code AS centre_code, c.polling_stations AS n FROM centre_station_counts c JOIN registration_centres rc ON rc.id = c.registration_centre_id WHERE c.snapshot_id = ?', [$centreSnap]);
                if ($counts !== []) {
                    $centreRows = array_map(fn ($x) => ['centre_code' => $x['centre_code'], 'values' => [(int) $x['n']]], $counts);
                    $errs = [...$errs, ...Validator::compareStationCounts($stationFile, $centreRows, 0)];
                }
            }
            foreach ($errs as $e) {
                preg_match('/^(?:centre\s+)?(\S+)/', $e, $m);
                $mismatch[] = ['other' => (int) $o['id'], 'area' => rtrim($m[1] ?? '?', ':.'), 'text' => $e];
            }
        }
        return [$mismatch, $notes];
    }

    /** A stored snapshot as parser-style rows: codes plus the cell values in a fixed order. */
    private function snapshotRows(int $snapId): array
    {
        $rows = $this->all('SELECT vc.area_key, co.iebc_code AS county_code, cn.iebc_code AS const_code, w.iebc_code AS ward_code,
                rc.iebc_code AS centre_code, ps.iebc_code AS station_code, vc.voters
            FROM voter_counts vc
            JOIN counties co ON co.id = vc.county_id
            LEFT JOIN constituencies cn ON cn.id = vc.constituency_id
            LEFT JOIN wards w ON w.id = vc.ward_id
            LEFT JOIN registration_centres rc ON rc.id = vc.registration_centre_id
            LEFT JOIN polling_stations ps ON ps.id = vc.polling_station_id
            WHERE vc.snapshot_id = ?
            ORDER BY vc.area_key, vc.age_band_id, vc.sex_id', [$snapId]);
        $out = [];
        foreach ($rows as $x) {
            $k = $x['area_key'];
            if (!isset($out[$k])) {
                $out[$k] = ['county_code' => $x['county_code'], 'const_code' => $x['const_code'], 'ward_code' => $x['ward_code'],
                    'centre_code' => $x['centre_code'], 'station_code' => $x['station_code'], 'values' => []];
            }
            $out[$k]['values'][] = (int) $x['voters'];
        }
        return array_values($out);
    }

    private function sourceDocument(Report $r, string $name): int
    {
        $found = $this->one('SELECT id FROM source_documents WHERE sha256 = ?', [$r->sha256]);
        if ($found) {
            return (int) $found['id'];
        }
        $this->db->prepare('INSERT INTO source_documents (sha256, original_filename, storage_path, title, page_count) VALUES (?,?,?,?,?)')
            ->execute([$r->sha256, $name, $r->sourcePath, $r->title, $r->pageCount]);
        return (int) $this->db->lastInsertId();
    }

    private function logRun(?int $docId, ?int $snapId, string $outcome, string $msg): void
    {
        $this->db->prepare('INSERT INTO import_runs (source_document_id, snapshot_id, import_outcome_id, message) VALUES (?,?,?,?)')
            ->execute([$docId, $snapId, $this->id('import_outcomes', $outcome), $msg]);
    }

    private function id(string $table, string $code): int
    {
        if (!isset($this->ids[$table][$code])) {
            $row = $this->one("SELECT id FROM $table WHERE code = ?", [$code]);
            if (!$row) {
                throw new \RuntimeException("Lookup $table has no code '$code' (seed the lookups first).");
            }
            $this->ids[$table][$code] = (int) $row['id'];
        }
        return $this->ids[$table][$code];
    }

    private function one(string $sql, array $args): ?array
    {
        $st = $this->db->prepare($sql);
        $st->execute($args);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function all(string $sql, array $args): array
    {
        $st = $this->db->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
