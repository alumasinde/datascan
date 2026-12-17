<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Parser for IEBC voter registration statistics PDFs.
 *
 * Works on the text that `pdftotext -layout` produces. Supported report families:
 *
 *  - registration_disaggregated: "Voter Registration Statistics Disaggregated by ..." and the
 *    Dec 2026 press-release annexures. 9 numbers per row: 18-35 M/F/Others/Sub-total,
 *    36+ M/F/Others/Sub-total, Total. Levels: county, constituency, ward. One PDF may hold
 *    several tables (e.g. county annex + constituency annex); each ends with a GRAND TOTAL row.
 *  - registration_total: the 2022 "Registered Voters per County / Constituency / County Assembly
 *    Ward / Prison / Registration Centre" files and the "Register of Voters residing outside Kenya".
 *    One number per row (the registration centre file adds a polling-station count). Levels:
 *    county, constituency, ward, registration centre (13-digit code) and polling station
 *    (15-digit code). These files have no "as at" date, so the caller must supply one.
 *
 * Detected but not imported: ECVR activity reports (new registrations, transfers, changes of
 * particulars). Those are flows over a period, not the register, and need their own tables.
 */
final class IebcParser
{
    public const DISAGG_MEASURES = [
        'm_18_35', 'f_18_35', 'o_18_35', 'sub_18_35',
        'm_36_plus', 'f_36_plus', 'o_36_plus', 'sub_36_plus',
        'total',
    ];
    public const TOTAL_MEASURES = ['total'];
    public const CENTRE_MEASURES = ['total', 'polling_stations'];

    /** Diaspora and Prisons. The diaspora file has no county column, so the name comes from here. */
    public const SPECIAL_COUNTY_NAMES = ['048' => 'DIASPORA', '049' => 'PRISONS'];

    /** Slots where a blank cell is normal (Others). Used to break ties when cells are blank. */
    private const DISAGG_SOFT_BLANKS = [2, 6];

    private const MONTHS = [
        'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6,
        'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
    ];

    private const NUM = '(?:\d{1,3}(?:,\d{3})+|\d+|-)';
    private const NAME = '([^\d\s](?:[^\d]*?[^\d\s])?)';

    /** Words that only ever appear in table headers. A text-only line made of these is skipped. */
    private const HEADER_WORDS = [
        'COUNTY', 'CONSTITUENCY', 'CONST', 'CAW', 'WARD', 'WARDS', 'ASSEMBLY', 'CODE', 'NAME',
        'ELECTORAL', 'AREA', 'MALE', 'FEMALE', 'OTHERS', 'SUB-TOTAL', 'TOTAL', 'YEARS', 'AND',
        'ABOVE', 'REGISTERED', 'VOTERS', 'ANNEXURE', 'CONST.', 'CONST', 'REG.', 'REG', 'CENTRE',
        'POLLING', 'STATION', 'STATIONS',
    ];

    /** Extract text from a PDF with pdftotext -layout. No shell is involved. */
    public static function pdfToText(string $pdfPath): string
    {
        if (!is_file($pdfPath)) {
            throw new \RuntimeException("File not found: $pdfPath");
        }
        $proc = proc_open(
            ['pdftotext', '-layout', '-enc', 'UTF-8', $pdfPath, '-'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($proc)) {
            throw new \RuntimeException('Could not start pdftotext (is poppler-utils installed?)');
        }
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            throw new \RuntimeException('pdftotext failed: ' . trim((string) $err));
        }
        return (string) $out;
    }

    public function parseFile(string $path, ?string $asAtOverride = null): Report
    {
        $isPdf = strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf';
        $text = $isPdf ? self::pdfToText($path) : (string) file_get_contents($path);
        $report = $this->parse($text, $asAtOverride);
        $report->sourcePath = $path;
        $report->sha256 = hash_file('sha256', $path);
        return $report;
    }

    public function parse(string $text, ?string $asAtOverride = null): Report
    {
        $r = new Report();
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $pages = max(1, substr_count(rtrim($text, "\n"), "\f") + (str_ends_with(rtrim($text, "\n"), "\f") ? 0 : 1));
        $r->pageCount = $pages;

        // A PDF that is only page images gives almost no text: it needs OCR first.
        $letters = preg_match_all('/[A-Za-z0-9]/', $text);
        if ($letters < 150 * $pages) {
            $r->type = 'scanned';
            $r->errors[] = "Very little text on $pages page(s): this looks like a scanned PDF. Run OCR first or use the digital file.";
            return $r;
        }

        $r->title = $this->detectTitle($text);
        $r->type = $this->detectType($text);
        $r->asAt = $asAtOverride ?? $this->detectAsAt($text);

        if ($asAtOverride !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $asAtOverride)) {
            $r->errors[] = "--as-at must be YYYY-MM-DD, got '$asAtOverride'";
        }

        switch ($r->type) {
            case 'registration_disaggregated':
                $r->measures = self::DISAGG_MEASURES;
                $this->parseTables($text, $r, 9);
                break;
            case 'registration_total':
                // The registration centre listing has a second number: polling stations per centre.
                $r->measures = preg_match('/\bPOLLING\s+STATIONS\b/i', substr($text, 0, 5000))
                    ? self::CENTRE_MEASURES : self::TOTAL_MEASURES;
                $this->parseTables($text, $r, count($r->measures));
                break;
            case 'ecvr_activity':
                $r->errors[] = 'This is an ECVR activity report (new registrations / transfers / changes). '
                    . 'It counts activity over a period, not the register, so it is not imported into voter counts.';
                return $r;
            default:
                $r->errors[] = 'Not a recognised IEBC voter registration statistics report.';
                return $r;
        }

        if ($r->asAt === null) {
            $r->errors[] = 'No "as at" date found in the document. Give the date the figures are as at (on the command line, --as-at=YYYY-MM-DD).';
        }

        (new Validator())->validate($r);
        return $r;
    }

    // ------------------------------------------------------------------ detection

    private function detectTitle(string $text): ?string
    {
        foreach (explode("\n", substr($text, 0, 20000)) as $line) {
            $t = trim(preg_replace('/\s+/', ' ', $line));
            if (preg_match('/(voter registration statistics|registered voters per|register of voters|voter registration report|ECVR)/i', $t)) {
                return $t;
            }
        }
        return null;
    }

    private function detectType(string $text): string
    {
        $head = substr($text, 0, 60000);
        if (preg_match('/18\s*to\s*35/i', $head) && preg_match('/SUB-?\s?TOTAL/i', $head)) {
            return 'registration_disaggregated';
        }
        // Column headers wrap over several lines in -layout output, so match single words.
        if (preg_match('/\bTransfer(s|red)?\b|\bDeletions\b|\bEnrol+ments?\b|\bParticulars?\b|New\s+Registration/i', $head)) {
            return 'ecvr_activity';
        }
        if (preg_match('/REGISTERED\s+VOTERS\s+PER\s+(CONSTITUENCY|COUNTY|WARD|COUNTY\s+ASSEMBLY\s+WARD|PRISON|REGISTRATION\s+CENTRE|POLLING\s+STATION)/i', $head)
            || preg_match('/REGISTER\s+OF\s+VOTERS\s+(RESIDING|LIVING)\s+OUTSIDE\s+KENYA/i', $head)) {
            return 'registration_total';
        }
        return 'unknown';
    }

    private function detectAsAt(string $text): ?string
    {
        $re = '/as\s+(?:at|of)\s+(?:[A-Za-z]+day,?\s+)?(\d{1,2})(?:st|nd|rd|th)?\s+([A-Za-z]+),?\s+(\d{4})/i';
        if (preg_match($re, substr($text, 0, 20000), $m)) {
            $month = self::MONTHS[strtolower($m[2])] ?? null;
            if ($month !== null && checkdate($month, (int) $m[1], (int) $m[3])) {
                return sprintf('%04d-%02d-%02d', (int) $m[3], $month, (int) $m[1]);
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ tables

    private function parseTables(string $text, Report $r, int $width): void
    {
        $num = self::NUM;
        $name = self::NAME;
        $numsTail = '((?:\s+' . $num . ')+)\s*$';
        $reWard = '/^\s*(\d{1,3})\s+' . $name . '\s+(\d{3})\s+' . $name . '\s+(\d{4})\s+' . $name . $numsTail . '/u';
        $reConst = '/^\s*(\d{1,3})\s+' . $name . '\s+(\d{3})\s+' . $name . $numsTail . '/u';
        $reCounty = '/^\s*(\d{1,3})\s+' . $name . $numsTail . '/u';
        $reTotal = '/^\s*([^\d]*?)' . $numsTail . '/u';
        // Centre and station names can contain digits ("BOREHOLE 2"), so these rows take exactly
        // $width numbers at the end and anchor the names on the long codes. In the 2022
        // per-polling-station file a long centre name runs straight into the station code
        // ("...NURSERY SCHOOL003016007804701"), so no space is needed before that code.
        $exactTail = '((?:\s+' . $num . '){' . $width . '})\s*$';
        $reStation = '/^\s*(?:(\d{3})\s+' . $name . '\s+)?(\d{3})\s+' . $name . '\s+(\d{4})\s+' . $name
            . '\s+(\d{3})\s+(\S.*?)\s*(?<!\d)(\d{15})\s+(\S.*)' . $exactTail . '/u';
        $reCentre = '/^\s*(\d{3})\s+' . $name . '\s+(\d{3})\s+' . $name . '\s+(\d{4})\s+' . $name
            . '\s+(\d{13}|\d{3})\s+(\S.*)' . $exactTail . '/u';

        $shortCentreCodes = 0;
        $table = null;
        $lastRowIdx = null;      // index into $table->rows of the row fragments may belong to
        $lastFields = [];        // [field => char offset] of that row's name fields
        $pending = [];           // text fragments waiting to be assigned: [[offset, text], ...]

        $flushPending = function (bool $dropCountyColumn) use (&$pending, &$table, &$lastRowIdx, &$lastFields) {
            if ($table !== null && $lastRowIdx !== null) {
                foreach ($pending as [$off, $txt]) {
                    $field = $this->nearestField($off, $lastFields);
                    if ($field === null || ($dropCountyColumn && $field === 'county_name')) {
                        continue;
                    }
                    $table->rows[$lastRowIdx][$field] .= ' ' . $txt;
                }
            }
            $pending = [];
        };

        $lines = explode("\n", $text);
        foreach ($lines as $i => $rawLine) {
            $lineNo = $i + 1;
            $line = str_replace("\f", '', $rawLine);
            if (trim($line) === '') {
                continue;
            }

            $row = null;
            $blank = ['centre_code' => null, 'centre_name' => null, 'station_code' => null, 'station_name' => null];
            if (preg_match($reStation, $line, $m, PREG_OFFSET_CAPTURE)) {
                // Polling station rows (prisons, diaspora). The diaspora file has no county
                // columns: the county comes from the first 3 digits of the station code.
                $station = $m[9][0];
                $county = $m[1][0] !== '' && $m[1][1] >= 0 ? $m[1][0] : substr($station, 0, 3);
                $countyName = $m[1][0] !== '' && $m[1][1] >= 0 ? $m[2][0] : (self::SPECIAL_COUNTY_NAMES[$county] ?? $m[4][0]);
                $row = ['level' => 'station', 'county_code' => $county, 'county_name' => $countyName,
                    'const_code' => $m[3][0], 'const_name' => $m[4][0], 'ward_code' => $m[5][0],
                    'ward_name' => $m[6][0], 'centre_code' => $county . $m[3][0] . $m[5][0] . $m[7][0],
                    'centre_name' => $m[8][0], 'station_code' => $station, 'station_name' => $m[10][0],
                    'nums' => $m[11][0]];
                $fields = ['const_name' => $m[4][1], 'ward_name' => $m[6][1], 'centre_name' => $m[8][1], 'station_name' => $m[10][1]];
            } elseif (preg_match($reCentre, $line, $m, PREG_OFFSET_CAPTURE)) {
                // The 2022 centre file prints the full 13-digit code, except for 39 Kimilili rows
                // that print only the 3-digit centre number: build the full code for those.
                $centre = $m[7][0];
                if (strlen($centre) === 3) {
                    $centre = $m[1][0] . $m[3][0] . $m[5][0] . $centre;
                    $shortCentreCodes++;
                }
                $row = ['level' => 'centre', 'county_code' => $m[1][0], 'county_name' => $m[2][0],
                    'const_code' => $m[3][0], 'const_name' => $m[4][0], 'ward_code' => $m[5][0],
                    'ward_name' => $m[6][0], 'centre_code' => $centre, 'centre_name' => $m[8][0],
                    'station_code' => null, 'station_name' => null, 'nums' => $m[9][0]];
                $fields = ['county_name' => $m[2][1], 'const_name' => $m[4][1], 'ward_name' => $m[6][1], 'centre_name' => $m[8][1]];
            } elseif ($this->isHeaderOrFooter($line)) {
                continue;
            } elseif (preg_match($reWard, $line, $m, PREG_OFFSET_CAPTURE)) {
                $row = ['level' => 'ward', 'county_code' => $m[1][0], 'county_name' => $m[2][0],
                    'const_code' => $m[3][0], 'const_name' => $m[4][0], 'ward_code' => $m[5][0],
                    'ward_name' => $m[6][0], 'nums' => $m[7][0]] + $blank;
                $fields = ['county_name' => $m[2][1], 'const_name' => $m[4][1], 'ward_name' => $m[6][1]];
            } elseif (preg_match($reConst, $line, $m, PREG_OFFSET_CAPTURE)) {
                $row = ['level' => 'constituency', 'county_code' => $m[1][0], 'county_name' => $m[2][0],
                    'const_code' => $m[3][0], 'const_name' => $m[4][0], 'ward_code' => null,
                    'ward_name' => null, 'nums' => $m[5][0]] + $blank;
                $fields = ['county_name' => $m[2][1], 'const_name' => $m[4][1]];
            } elseif (preg_match($reCounty, $line, $m, PREG_OFFSET_CAPTURE)) {
                $row = ['level' => 'county', 'county_code' => $m[1][0], 'county_name' => $m[2][0],
                    'const_code' => null, 'const_name' => null, 'ward_code' => null,
                    'ward_name' => null, 'nums' => $m[3][0]] + $blank;
                $fields = ['county_name' => $m[2][1]];
            }

            if ($row !== null) {
                $tokens = $this->tokens($row['nums']);
                if (count($tokens) > $width) {
                    // e.g. a county row in a table with extra columns: not ours.
                    $r->warnings[] = "Line $lineNo: " . count($tokens) . " numbers, expected $width; skipped.";
                    continue;
                }
                $flushPending(false);
                if ($table === null) {
                    $table = new Table();
                }
                $values = $this->solve($tokens, $width, $lineNo, $r);
                if ($values === null) {
                    continue;
                }
                unset($row['nums']);
                $row['county_code'] = str_pad($row['county_code'], 3, '0', STR_PAD_LEFT);
                $row['values'] = $values;
                $row['line'] = $lineNo;
                $table->rows[] = $row;
                $lastRowIdx = array_key_last($table->rows);
                $lastFields = [];
                foreach ($fields as $f => $byteOff) {
                    $lastFields[$f] = mb_strlen(substr($line, 0, $byteOff));
                }
                continue;
            }

            // A totals row: numbers with no codes in front.
            if (preg_match($reTotal, $line, $m)) {
                $label = trim(preg_replace('/\s+/', ' ', $m[1]));
                $tokens = $this->tokens($m[2]);
                // A label ending in a dash ("THARAKA -") makes the dash look like a cell.
                if (count($tokens) > $width && preg_match('/^\s*-/', $m[2])) {
                    array_shift($tokens);
                    $label .= ' -';
                }
                if ($table === null || count($tokens) > $width || count($tokens) < min($width, 5)
                    || preg_match('/\bpage\b|\bof\b/i', $label)) {
                    continue; // narrative figures, page numbers, or not a table total
                }
                // Name fragments right above a totals row belong to that total, unless the
                // total carries its own name (then they belong to the last data row).
                $flushPending($label === '');
                $values = $this->solve($tokens, $width, $lineNo, $r);
                if ($values === null) {
                    continue;
                }
                $isGrand = (bool) preg_match('/^(grand|national)\s+total$/i', $label)
                    || ($table->deepestLevel() === 'county' && preg_match('/^(grand\s+|national\s+)?total$/i', $label))
                    || ($width === 1 && preg_match('/^total$/i', $label));
                if ($isGrand) {
                    $table->grandTotal = $values;
                    $table->grandTotalLine = $lineNo;
                    $this->finishTable($table, $r);
                    $table = null;
                    $lastRowIdx = null;
                } else {
                    $current = end($table->rows)['county_code'];
                    if (isset($table->countyTotals[$current])) {
                        $r->errors[] = "Line $lineNo: second totals row for county $current.";
                    }
                    $table->countyTotals[$current] = $values;
                    $lastRowIdx = null; // fragments after a total ("Total", "CITY Total") are its label
                }
                continue;
            }

            // Text-only line: wrapped parts of names.
            if (!preg_match('/\d/', $line) && preg_match('/\p{L}/u', $line)) {
                if ($this->isHeaderVocabulary($line)) {
                    continue;
                }
                preg_match_all('/\S+(?: \S+)*/u', $line, $chunks, PREG_OFFSET_CAPTURE);
                foreach ($chunks[0] as [$txt, $byteOff]) {
                    $pending[] = [mb_strlen(substr($line, 0, $byteOff)), $txt];
                }
            }
        }

        $flushPending(false);
        if ($table !== null) {
            $this->finishTable($table, $r);
        }
        if ($shortCentreCodes > 0) {
            $r->warnings[] = "$shortCentreCodes centre row(s) printed only the 3-digit centre number; the 13-digit code was built from county, constituency and ward.";
        }
    }

    private function finishTable(Table $t, Report $r): void
    {
        $t->level = $t->deepestLevel();
        // A file that only covers one county (the prisons or diaspora lists) is a partial
        // snapshot: it is stored and compared as that county only.
        $counties = array_unique(array_column($t->rows, 'county_code'));
        $t->scope = count($counties) === 1 ? 'K' . reset($counties) : 'ALL';
        foreach ($t->rows as &$row) {
            foreach (['county_name', 'const_name', 'ward_name', 'centre_name', 'station_name'] as $f) {
                if ($row[$f] !== null) {
                    $row[$f] = $this->cleanName($row[$f]);
                }
            }
        }
        unset($row);
        $r->tables[] = $t;
    }

    private function cleanName(string $s): string
    {
        $s = str_replace(['’', '‘', '`'], "'", $s);
        $s = preg_replace('/\s+/u', ' ', trim($s));
        $s = preg_replace('/\s*-\s*/u', '-', $s);     // "THARAKA - NITHI" -> "THARAKA-NITHI"
        $s = preg_replace('/\s*\/\s*/u', '/', $s);   // "MJI WA KALE/ MAKADARA", "EMBOBUT /EMBULOT"
        return mb_strtoupper($s);
    }

    private function nearestField(int $offset, array $fields): ?string
    {
        $best = null;
        $bestDist = PHP_INT_MAX;
        foreach ($fields as $f => $off) {
            $d = abs($off - $offset);
            if ($d < $bestDist) {
                $best = $f;
                $bestDist = $d;
            }
        }
        return $bestDist <= 6 ? $best : null;
    }

    private function isHeaderOrFooter(string $line): bool
    {
        return (bool) preg_match(
            '/IEBC|#\w|Independent\s+Electoral|Voter\s+Registration\s+Statistics|ELECTORAL\s+AREA|SUB-?\s?TOTAL|\bYEARS\b|\bCODE\b|^\s*Page\s+\d+(\s+of\s+\d+)?\s*$|Registered\s+Voters\s+Per|Register\s+of\s+Voters|GENERAL\s+ELECTION/i',
            $line
        );
    }

    private function isHeaderVocabulary(string $line): bool
    {
        $words = preg_split('/\s+/', trim(mb_strtoupper($line)));
        foreach ($words as $w) {
            if (!in_array($w, self::HEADER_WORDS, true)) {
                return false;
            }
        }
        return true;
    }

    /** @return list<?int> null means the cell printed "-" (explicit zero) */
    private function tokens(string $nums): array
    {
        preg_match_all('/' . self::NUM . '/', $nums, $m);
        return array_map(static fn ($t) => $t === '-' ? 0 : (int) str_replace(',', '', $t), $m[0]);
    }

    /**
     * Place the printed numbers into the expected columns. Blank cells mean zero and are simply
     * missing from the text, so we try every placement that keeps the order and pick the one
     * where the row adds up. Ties are broken by preferring blanks in the Others columns.
     *
     * @param list<int> $tokens
     * @return list<int>|null
     */
    private function solve(array $tokens, int $width, int $lineNo, Report $r): ?array
    {
        $k = count($tokens);
        if ($width !== 9) {
            // Total-only layouts have no blank cells to place.
            if ($k === $width) {
                return $tokens;
            }
            $r->errors[] = "Line $lineNo: expected $width number(s), found $k: " . implode(' ', $tokens);
            return null;
        }
        $best = [];
        $bestScore = PHP_INT_MAX;
        foreach ($this->combinations($width, $k) as $slots) {
            $v = array_fill(0, $width, 0);
            foreach ($slots as $j => $slot) {
                $v[$slot] = $tokens[$j];
            }
            if (!$this->rowAddsUp($v)) {
                continue;
            }
            $score = 0;
            for ($s = 0; $s < $width; $s++) {
                if (!in_array($s, $slots, true) && !in_array($s, self::DISAGG_SOFT_BLANKS, true)) {
                    $score++;
                }
            }
            if ($score < $bestScore) {
                $best = [$v];
                $bestScore = $score;
            } elseif ($score === $bestScore && !in_array($v, $best, true)) {
                $best[] = $v;
            }
        }
        if (count($best) === 1) {
            return $best[0];
        }
        $why = $best === [] ? 'numbers do not add up (M+F+O=Sub-total, both Sub-totals=Total)' : 'more than one way to place blank cells';
        $r->errors[] = "Line $lineNo: $why: " . implode(' ', $tokens);
        return null;
    }

    private function rowAddsUp(array $v): bool
    {
        return $v[0] + $v[1] + $v[2] === $v[3]
            && $v[4] + $v[5] + $v[6] === $v[7]
            && $v[3] + $v[7] === $v[8];
    }

    /** @return \Generator<list<int>> increasing k-subsets of 0..n-1 */
    private function combinations(int $n, int $k, int $start = 0, array $acc = []): \Generator
    {
        if (count($acc) === $k) {
            yield $acc;
            return;
        }
        for ($i = $start; $i <= $n - ($k - count($acc)); $i++) {
            yield from $this->combinations($n, $k, $i + 1, [...$acc, $i]);
        }
    }
}
