<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Reads IEBC-style figures from a CSV or Excel (.xlsx) sheet into the same Report the PDF parser
 * produces, so both go through one Validator and one Importer.
 *
 * Expected columns (header row, any order, case and spaces ignored):
 *   county_code, county_name, [constituency_code, constituency_name], [ward_code, ward_name]
 *   then EITHER  male_18_35, female_18_35, others_18_35, male_36_plus, female_36_plus, others_36_plus [, total]
 *   OR           total
 * A last row whose county_name is "GRAND TOTAL" (or county_code "TOTAL") is the printed total.
 * Without one, an expected total must be supplied, so the file can still be reconciled.
 * Values are never guessed: an empty cell in a numeric column is an error, not a zero,
 * except in the "others" columns, which IEBC leaves blank for zero.
 */
final class TabularReader
{
    private const ALIASES = [
        'county_code' => ['countycode', 'county', 'countyno', 'ccode'],
        'county_name' => ['countyname'],
        'const_code' => ['constituencycode', 'constcode', 'constituencyno'],
        'const_name' => ['constituencyname', 'constname', 'constituency'],
        'ward_code' => ['wardcode', 'cawcode', 'wardno'],
        'ward_name' => ['wardname', 'cawname', 'ward', 'countyassemblyward'],
        'm_18_35' => ['male1835', 'm1835'], 'f_18_35' => ['female1835', 'f1835'], 'o_18_35' => ['others1835', 'o1835'],
        'm_36_plus' => ['male36plus', 'm36plus', 'male36'], 'f_36_plus' => ['female36plus', 'f36plus', 'female36'],
        'o_36_plus' => ['others36plus', 'o36plus', 'others36'],
        'total' => ['total', 'totalvoters', 'registeredvoters', 'voters'],
    ];

    public function readFile(string $path, ?string $asAt, ?int $expectedTotal = null): Report
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $rows = match ($ext) {
            'csv' => $this->csvRows($path),
            'xlsx' => $this->xlsxRows($path),
            default => throw new \InvalidArgumentException("Unsupported spreadsheet type .$ext"),
        };
        $r = $this->fromRows($rows, $asAt, $expectedTotal);
        $r->sourcePath = $path;
        $r->sha256 = hash_file('sha256', $path);
        $r->title = $r->title ?? basename($path);
        return $r;
    }

    /** @param list<list<string>> $rows first row is the header */
    public function fromRows(array $rows, ?string $asAt, ?int $expectedTotal = null): Report
    {
        $r = new Report();
        $r->pageCount = 1;
        $r->asAt = $asAt;
        if ($asAt === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $asAt)) {
            $r->errors[] = 'A spreadsheet has no printed "as at" date: enter the date the figures are for (YYYY-MM-DD).';
        }
        $rows = array_values(array_filter($rows, fn ($row) => implode('', array_map('trim', $row)) !== ''));
        if (count($rows) < 2) {
            $r->errors[] = 'The sheet has no data rows.';
            return $r;
        }
        $map = $this->mapHeader(array_shift($rows));
        if (!isset($map['county_code'])) {
            $r->errors[] = 'No county_code column found. See the import guide for the expected columns.';
            return $r;
        }
        $disagg = isset($map['m_18_35'], $map['f_18_35'], $map['m_36_plus'], $map['f_36_plus']);
        if (!$disagg && !isset($map['total'])) {
            $r->errors[] = 'Need either the six age/sex columns (male_18_35 ... others_36_plus) or a total column.';
            return $r;
        }
        $r->type = $disagg ? 'registration_disaggregated' : 'registration_total';
        $r->measures = $disagg ? IebcParser::DISAGG_MEASURES : IebcParser::TOTAL_MEASURES;

        $t = new Table();
        $line = 1;
        foreach ($rows as $raw) {
            $line++;
            $get = fn (string $k) => isset($map[$k]) ? trim((string) ($raw[$map[$k]] ?? '')) : '';
            $cc = strtoupper($get('county_code'));
            $isTotal = $cc === 'TOTAL' || $cc === 'GRAND TOTAL' || preg_match('/^grand\s*total$/i', $get('county_name'));
            $values = $this->values($get, $disagg, $line, $r);
            if ($values === null) {
                continue;
            }
            if ($isTotal) {
                $t->grandTotal = $values;
                continue;
            }
            if (!ctype_digit($cc)) {
                $r->errors[] = "Row $line: county_code '$cc' is not a number.";
                continue;
            }
            $const = $get('const_code');
            $ward = $get('ward_code');
            foreach (['const_code' => $const, 'ward_code' => $ward] as $k => $v) {
                if ($v !== '' && !ctype_digit($v)) {
                    $r->errors[] = "Row $line: $k '$v' is not a number.";
                    continue 2;
                }
            }
            $row = [
                'level' => $ward !== '' ? 'ward' : ($const !== '' ? 'constituency' : 'county'),
                'county_code' => str_pad($cc, 3, '0', STR_PAD_LEFT),
                'county_name' => $this->name($get('county_name')) ?: (IebcParser::SPECIAL_COUNTY_NAMES[str_pad($cc, 3, '0', STR_PAD_LEFT)] ?? ''),
                'const_code' => $const === '' ? null : str_pad($const, 3, '0', STR_PAD_LEFT),
                'const_name' => $const === '' ? null : $this->name($get('const_name')),
                'ward_code' => $ward === '' ? null : str_pad($ward, 4, '0', STR_PAD_LEFT),
                'ward_name' => $ward === '' ? null : $this->name($get('ward_name')),
                'centre_code' => null, 'centre_name' => null, 'station_code' => null, 'station_name' => null,
                'values' => $values, 'line' => $line,
            ];
            foreach (['county_name', 'const_name', 'ward_name'] as $nameKey) {
                if ($row[$nameKey] === '') {
                    $r->errors[] = "Row $line: $nameKey is empty.";
                    continue 2;
                }
            }
            $t->rows[] = $row;
        }
        if ($t->rows === []) {
            $r->errors[] = 'No usable data rows.';
            return $r;
        }
        $t->level = $t->deepestLevel();
        $counties = array_unique(array_column($t->rows, 'county_code'));
        $t->scope = count($counties) === 1 ? 'K' . reset($counties) : 'ALL';

        if ($t->grandTotal === null) {
            if ($expectedTotal === null) {
                $r->errors[] = 'No GRAND TOTAL row and no expected total entered, so the file cannot be reconciled.';
            } else {
                $sum = array_fill(0, count($r->measures), 0);
                foreach ($t->rows as $row) {
                    foreach ($row['values'] as $i => $v) {
                        $sum[$i] += $v;
                    }
                }
                $totalIdx = count($r->measures) - 1;
                if ($sum[$totalIdx] !== $expectedTotal) {
                    $r->errors[] = 'Rows add up to ' . number_format($sum[$totalIdx]) . ' but the expected total entered is ' . number_format($expectedTotal) . '.';
                }
                $t->grandTotal = $sum[$totalIdx] === $expectedTotal ? $sum : null;
                $r->warnings[] = 'No GRAND TOTAL row in the sheet: reconciled against the expected total entered (' . number_format($expectedTotal) . ').';
            }
        }
        $r->tables[] = $t;
        if ($r->errors === []) {
            (new Validator())->validate($r);
        }
        return $r;
    }

    /** @return list<int>|null */
    private function values(callable $get, bool $disagg, int $line, Report $r): ?array
    {
        $num = function (string $k, bool $blankIsZero) use ($get, $line, $r): ?int {
            $v = str_replace([',', ' '], '', $get($k));
            if ($v === '' || $v === '-') {
                if ($blankIsZero) {
                    return 0;
                }
                $r->errors[] = "Row $line: $k is empty.";
                return null;
            }
            if (!ctype_digit($v)) {
                $r->errors[] = "Row $line: $k '$v' is not a whole number.";
                return null;
            }
            return (int) $v;
        };
        if (!$disagg) {
            $t = $num('total', false);
            return $t === null ? null : [$t];
        }
        $c = [];
        foreach (['m_18_35' => false, 'f_18_35' => false, 'o_18_35' => true, 'm_36_plus' => false, 'f_36_plus' => false, 'o_36_plus' => true] as $k => $soft) {
            $c[$k] = $num($k, $soft);
            if ($c[$k] === null) {
                return null;
            }
        }
        $sub1 = $c['m_18_35'] + $c['f_18_35'] + $c['o_18_35'];
        $sub2 = $c['m_36_plus'] + $c['f_36_plus'] + $c['o_36_plus'];
        $total = $sub1 + $sub2;
        if ($get('total') !== '') {
            $printed = $num('total', false);
            if ($printed !== $total) {
                $r->errors[] = "Row $line: age/sex cells add up to " . number_format($total) . ' but total says ' . number_format((int) $printed) . '.';
                return null;
            }
        }
        return [$c['m_18_35'], $c['f_18_35'], $c['o_18_35'], $sub1, $c['m_36_plus'], $c['f_36_plus'], $c['o_36_plus'], $sub2, $total];
    }

    private function name(string $s): string
    {
        return strtoupper(preg_replace('/\s+/', ' ', trim($s)) ?? '');
    }

    /** @return array<string,int> */
    private function mapHeader(array $header): array
    {
        $map = [];
        foreach ($header as $i => $h) {
            $norm = preg_replace('/[^a-z0-9]/', '', strtolower(str_replace('+', 'plus', (string) $h))) ?? '';
            foreach (self::ALIASES as $key => $aliases) {
                if (!isset($map[$key]) && ($norm === str_replace('_', '', $key) || in_array($norm, $aliases, true))) {
                    $map[$key] = $i;
                    break;
                }
            }
        }
        return $map;
    }

    /** @return list<list<string>> */
    private function csvRows(string $path): array
    {
        $fh = fopen($path, 'r');
        if ($fh === false) {
            throw new \RuntimeException('Cannot open CSV');
        }
        $first = (string) fgets($fh);
        rewind($fh);
        $delim = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $rows = [];
        while (($row = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
            if ($rows === [] && isset($row[0])) {
                $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]);
            }
            $rows[] = array_map('strval', $row);
        }
        fclose($fh);
        return $rows;
    }

    /**
     * First worksheet of an .xlsx, read with ZipArchive + SimpleXML (no extra dependency).
     * @return list<list<string>>
     */
    private function xlsxRows(string $path): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('Reading .xlsx needs the PHP zip extension.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Not a valid .xlsx file.');
        }
        $shared = [];
        if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            $sx = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
            foreach ($sx->si ?? [] as $si) {
                $shared[] = isset($si->t) ? (string) $si->t : implode('', array_map('strval', iterator_to_array($si->xpath('.//*[local-name()="t"]') ?: [], false)));
            }
        }
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        if ($sheetXml === false) {
            throw new \RuntimeException('The workbook has no first worksheet.');
        }
        $sx = simplexml_load_string($sheetXml, \SimpleXMLElement::class, LIBXML_NONET);
        $rows = [];
        foreach ($sx->sheetData->row ?? [] as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $ref = (string) $c['r'];
                $col = $this->colIndex(preg_replace('/\d+/', '', $ref) ?? 'A');
                $type = (string) $c['t'];
                $v = (string) ($c->v ?? '');
                if ($type === 's') {
                    $v = $shared[(int) $v] ?? '';
                } elseif ($type === 'inlineStr') {
                    $v = (string) ($c->is->t ?? '');
                } elseif (is_numeric($v) && str_contains($v, 'E')) {
                    $v = (string) (int) round((float) $v);
                }
                $cells[$col] = $v;
            }
            if ($cells === []) {
                continue;
            }
            $max = max(array_keys($cells));
            $rows[] = array_map(fn ($i) => $cells[$i] ?? '', range(0, $max));
        }
        return $rows;
    }

    private function colIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split(strtoupper($letters)) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }
}
