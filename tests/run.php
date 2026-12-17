<?php

declare(strict_types=1);

/*
 * php tests/run.php            parser checks, then the full integration run
 * php tests/run.php --unit     parser checks only (no database needed)
 *
 * The integration run uses its own database (TEST_DB_DATABASE, default voter_explorer_test,
 * with the DB_* user from .env), which it empties first. It imports the real IEBC files in
 * data/iebc, builds and publishes the snapshots through the same services the admin uses, then
 * starts PHP's built-in server against that database and checks the public site, the API and
 * the admin area over HTTP.
 */

use App\Core\App;
use App\Core\Database;
use App\Core\Migrator;
use App\Import\IebcParser;
use App\Import\MemoryBudget;
use App\Import\Pdf\NativeExtractor;
use App\Import\Pdf\PdfException;
use App\Import\Pdf\PdfText;
use App\Import\Pdf\PdftotextExtractor;
use App\Import\Validator;
use App\Repositories\SnapshotRepository;
use App\Services\AuthService;
use App\Services\ImportService;
use App\Services\SnapshotService;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$failures = 0;
$tests = 0;

function check(bool $cond, string $label): void
{
    global $failures, $tests;
    $tests++;
    echo ($cond ? '  ok   ' : '  FAIL ') . $label . "\n";
    if (!$cond) {
        $failures++;
    }
}

function section(string $title): void
{
    echo "\n$title\n";
}

/**
 * A PDF written by hand with a two-byte (Type0, Identity-H) font, a ToUnicode map and the table
 * drawn inside a form XObject: the font setup Word and many other writers use.
 * @param list<array{0:string,1:string,2:int}> $rows
 */
function type0Pdf(array $rows, string $path): void
{
    $enc = fn (string $t) => '<' . implode('', array_map(fn ($c) => sprintf('%04X', ord($c) + 100), str_split($t))) . '>';
    $ops = ["BT /F1 10 Tf 60 740 Td " . $enc('REGISTERED VOTERS PER COUNTY FOR THE 2022 GENERAL ELECTION') . " Tj ET"];
    $ops[] = "BT /F1 10 Tf 60 720 Td " . $enc('County Code') . " Tj 80 0 Td [" . $enc('County') . " -500 " . $enc('Name') . "] TJ 300 0 Td " . $enc('Registered Voters') . " Tj ET";
    $y = 700;
    $total = 0;
    foreach ($rows as [$code, $name, $v]) {
        $num = number_format($v);
        $ops[] = sprintf('BT /F1 10 Tf 70 %d Td %s Tj 70 0 Td %s Tj %d 0 Td %s Tj ET', $y, $enc($code), $enc($name), 330 - 5 * strlen($num), $enc($num));
        $y -= 14;
        $total += $v;
    }
    $num = number_format($total);
    $ops[] = sprintf('BT /F1 10 Tf 140 %d Td %s Tj %d 0 Td %s Tj ET', $y, $enc('Total'), 330 - 5 * strlen($num), $enc($num));
    $form = gzcompress(implode("\n", $ops));
    $page = "q 1 0 0 1 0 0 cm /X1 Do Q";
    $cmap = "/CIDInit /ProcSet findresource begin 12 dict begin begincmap\n1 begincodespacerange <0000> <FFFF> endcodespacerange\n"
        . "1 beginbfrange <0084> <00E2> <0020> endbfrange\n1 beginbfchar <0091> <0029> endbfchar\nendcmap end end";
    $objs = [
        1 => '<</Type/Catalog/Pages 2 0 R>>',
        2 => '<</Type/Pages/Kids[3 0 R]/Count 1/MediaBox[0 0 612 792]>>',
        3 => '<</Type/Page/Parent 2 0 R/Resources<</XObject<</X1 5 0 R>>>>/Contents 4 0 R>>',
        4 => "<</Length " . strlen($page) . ">>stream\n$page\nendstream",
        5 => "<</Type/XObject/Subtype/Form/BBox[0 0 612 792]/Resources<</Font<</F1 6 0 R>>>>/Filter/FlateDecode/Length " . strlen($form) . ">>stream\n$form\nendstream",
        6 => '<</Type/Font/Subtype/Type0/BaseFont/Test/Encoding/Identity-H/DescendantFonts[7 0 R]/ToUnicode 8 0 R>>',
        7 => '<</Type/Font/Subtype/CIDFontType2/BaseFont/Test/CIDSystemInfo<</Registry(Adobe)/Ordering(Identity)/Supplement 0>>/DW 500/W[132 226 500]>>',
        8 => "<</Length " . strlen($cmap) . ">>stream\n$cmap\nendstream",
    ];
    $pdf = "%PDF-1.4\n";
    $off = [];
    foreach ($objs as $n => $o) {
        $off[$n] = strlen($pdf);
        $pdf .= "$n 0 obj\n$o\nendobj\n";
    }
    $x = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    foreach ($off as $o) {
        $pdf .= sprintf("%010d 00000 n \n", $o);
    }
    $pdf .= "trailer\n<</Size " . (count($objs) + 1) . "/Root 1 0 R>>\nstartxref\n$x\n%%EOF\n";
    file_put_contents($path, $pdf);
}

$data = $root . '/data/iebc';
$fx = __DIR__ . '/fixtures';
$wardPdf = "$data/2026-12-08-ward-registration.pdf";
$real2022 = "$data/2022";
$files2022 = [
    'county' => 'rov_per_county.pdf', 'constituency' => 'rov_per_constituency.pdf', 'ward' => 'rov_per_caw.pdf',
    'prisons' => 'rov_per_prison.pdf', 'diaspora' => 'rov_for_citizens_residing_outside_Kenya.pdf',
    'centre' => 'rov_per_Reg_Centre.txt',
];

// =============================================================================== parser
$parser = new IebcParser();

section('PDF reading in plain PHP: no pdftotext, no proc_open (shared cPanel hosting)');
echo '  (process functions ' . (function_exists('proc_open') ? 'enabled' : 'disabled') . ' in this run)' . "\n";
$pdfs = ["$wardPdf"];
foreach ($files2022 as $f) {
    if (str_ends_with($f, '.pdf')) {
        $pdfs[] = "$real2022/$f";
    }
}
$nativeText = [];
foreach ($pdfs as $f) {
    gc_collect_cycles();
    memory_reset_peak_usage();
    $base = memory_get_usage();
    $t0 = microtime(true);
    $nativeText[$f] = (new NativeExtractor())->extract($f);
    $peak = (memory_get_peak_usage() - $base) / 1048576;
    check($nativeText[$f] !== '' && $peak < 64, sprintf('%s read in %.2fs using %.1f MB', basename($f), microtime(true) - $t0, $peak));
}
check(IebcParser::pdfToText($wardPdf) !== '' && PdfText::$lastEngine === 'built-in PHP reader', 'with PDFTOTEXT_BIN unset, imports use the built-in reader');
$fast = new PdftotextExtractor('pdftotext');
if ($fast->available() && @$fast->extract("$real2022/rov_per_county.pdf") !== '') {
    foreach ($pdfs as $f) {
        $date = str_contains($f, '2026-12') ? null : '2022-06-21';
        $a = $parser->parse($nativeText[$f], $date);
        $b = $parser->parse($fast->extract($f), $date);
        $strip = fn ($r) => array_map(fn ($t) => [$t->level, $t->scope, $t->grandTotal, array_map(fn ($row) => array_diff_key($row, ['line' => 1]), $t->rows)], $r->tables);
        check($a->ok() && $strip($a) === $strip($b), basename($f) . ': every row identical to pdftotext');
    }
} else {
    echo "  (pdftotext not available here: the comparison with it is skipped)\n";
}
$fxPdf = "$fx/pdf";
foreach (['rotated' => 'a page turned 90 degrees', 'bad-xref' => 'a damaged cross-reference table', 'helvetica' => 'a standard font with no widths in the file', 'ttf' => 'an embedded TrueType subset'] as $k => $what) {
    $rp = $parser->parseFile("$fxPdf/county-$k.pdf", '2022-06-21');
    check($rp->ok() && count($rp->tables[0]->rows) === 47 && $rp->tables[0]->grandTotal === [22102532], "county list with $what: 47 rows, 22,102,532");
}
$t0Path = sys_get_temp_dir() . '/kve-type0-' . getmypid() . '.pdf';
$countyRows = array_map(fn ($r) => [$r['county_code'], $r['county_name'], $r['values'][0]], $parser->parseFile("$real2022/rov_per_county.pdf", '2022-06-21')->tables[0]->rows);
type0Pdf($countyRows, $t0Path);
$rp = $parser->parseFile($t0Path, '2022-06-21');
@unlink($t0Path);
check($rp->ok() && count($rp->tables[0]->rows) === 47 && $rp->tables[0]->grandTotal === [22102532], 'two-byte font with a ToUnicode map, drawn in a form XObject: 47 rows, 22,102,532');
try {
    (new NativeExtractor())->extract("$fxPdf/county-encrypted.pdf");
    check(false, 'an encrypted PDF is refused');
} catch (PdfException $e) {
    check(str_contains($e->getMessage(), 'password'), 'an encrypted PDF is refused with a plain message');
}
try {
    (new NativeExtractor())->extract("$fx/scanned.txt");
    check(false, 'a file that is not a PDF is refused');
} catch (PdfException $e) {
    check(str_contains($e->getMessage(), 'not a PDF'), 'a file that is not a PDF is refused');
}
check(MemoryBudget::bytes('128M') === 134217728 && MemoryBudget::bytes('1G') === 1073741824 && MemoryBudget::bytes('-1') === 0, 'php.ini sizes read correctly');
check(MemoryBudget::estimate('pdf', (int) filesize($wardPdf)) < 128 * 1048576, 'the largest IEBC PDF fits in a 128 MB memory limit');
check(ImportService::uploadLimit() > 0 && ImportService::uploadLimit() <= ImportService::MAX_BYTES, 'upload limit is the lower of PHP\'s and the app\'s');

section('Parser: IEBC ward file, 8 Dec 2026');
$wardText = IebcParser::pdfToText($wardPdf);
$r = $parser->parseFile($wardPdf);
$t = $r->tables[0] ?? null;
check($r->ok(), 'parses with no errors: ' . implode(' | ', $r->errors));
check($r->warnings === [], 'no warnings: ' . implode(' | ', $r->warnings));
check($r->type === 'registration_disaggregated' && $r->asAt === '2026-12-08', 'type and as-at date detected');
check($r->pageCount === 63, "63 pages ({$r->pageCount})");
check(count($r->tables) === 1 && $t->level === 'ward', 'one ward-level table');
$wards = array_filter($t->rows, fn ($x) => $x['level'] === 'ward');
check(count($wards) === 1450, '1450 wards (' . count($wards) . ')');
check(count(array_unique(array_column($wards, 'const_code'))) === 290, '290 constituencies');
check(count(array_unique(array_column($t->rows, 'county_code'))) === 49, '47 counties + Diaspora + Prisons');
check(count($t->countyTotals) === 47, '47 county total rows found and matched (' . count($t->countyTotals) . ')');
check(end($t->grandTotal) === 25442749, 'grand total 25,442,749 as printed');
$byWard = array_column($wards, null, 'ward_code');
check($byWard['0012']['values'] === [1748, 1724, 0, 3472, 1971, 2250, 0, 4221, 7693], 'blank Others cells read as 0 (Mwakirunge)');
check($byWard['0026']['ward_name'] === 'MJI WA KALE/MAKADARA', 'wrapped ward name joined');
check($byWard['1450']['county_name'] === 'NAIROBI CITY', 'wrapped county name joined on the last row of a county');
check($byWard['0296']['county_name'] === 'THARAKA-NITHI', 'THARAKA - NITHI read as one county');
$special = array_column(array_filter($t->rows, fn ($x) => $x['level'] === 'county'), 'values', 'county_code');
check(($special['048'][8] ?? 0) === 9943 && ($special['049'][8] ?? 0) === 6831, 'Diaspora 9,943 and Prisons 6,831 kept as county-level rows');

// Rows IEBC printed in the 8 Dec 2026 press release annexes.
$roll = [];
foreach ($t->rows as $row) {
    foreach (['K' . $row['county_code'], 'C' . ($row['const_code'] ?? 'x')] as $k) {
        foreach ($row['values'] as $i => $v) {
            $roll[$k][$i] = ($roll[$k][$i] ?? 0) + $v;
        }
    }
}
$published = [
    'K001' => [146510, 136686, 78, 283274, 244312, 197766, 9, 442087, 725361],
    'K002' => [67046, 66213, 31, 133290, 115190, 126342, 8, 241540, 374830],
    'K005' => [20667, 18157, 23, 38847, 29951, 26285, 4, 56240, 95087],
    'C001' => [22283, 22117, 5, 44405, 36573, 27699, 0, 64272, 108677],
    'C003' => [30063, 30630, 20, 60713, 47052, 44833, 2, 91887, 152600],
    'C005' => [22421, 21627, 11, 44059, 34883, 30979, 2, 65864, 109923],
];
foreach ($published as $k => $v) {
    check($roll[$k] === $v, "ward rows roll up to IEBC's published $k row");
}

section('Parser: a tampered copy is rejected');
$bad = preg_replace('/(0012\s+MWAKIRUNGE\s+)1,748(\s+)1,724(\s+)3,472/', '${1}1,749${2}1,724${3}3,473', $wardText, 1);
$bad = preg_replace('/4,221(\s+)7,693/', '4,221${1}7,694', (string) $bad, 1);
$rb = $parser->parse((string) $bad);
check(!$rb->ok() && str_contains(implode(' ', $rb->errors), 'county 001'), 'one ward changed by 1 voter is caught by the Mombasa total');

section('Parser: other IEBC layouts');
$r22 = $parser->parseFile("$fx/rov-2022-constituency-partial.txt");
check(!$r22->ok() && str_contains(implode(' ', $r22->errors), 'as at'), '2022 per-constituency file has no date, so it asks for one');
$r22 = $parser->parseFile("$fx/rov-2022-constituency-partial.txt", '2022-06-21');
check($r22->ok() && $r22->type === 'registration_total', '2022 per-constituency file parses once given the date');
check(end($r22->tables[0]->grandTotal) === 789028, 'its total row checks out');
check(str_contains(implode(' ', $r22->warnings), 'a full national table has 290'), 'a partial file gives a warning, not an error');
$re = $parser->parseFile("$fx/ecvr-2021-constituency-partial.txt");
check(!$re->ok() && $re->type === 'ecvr_activity', 'ECVR activity report is recognised and not imported');
$rs = $parser->parseFile("$fx/scanned.txt");
check(!$rs->ok() && $rs->type === 'scanned', 'a file with no text layer is rejected as scanned');

section('Parser: real IEBC 2022 files');
$rep = [];
foreach ($files2022 as $k => $f) {
    $rep[$k] = $parser->parseFile("$real2022/$f", '2022-06-21');
    check($rep[$k]->ok(), "$f parses and adds up to its printed total: " . implode(' | ', $rep[$k]->errors));
}
$total = fn ($k) => $rep[$k]->tables[0]->grandTotal[$rep[$k]->totalIndex()];
$rows = fn ($k) => count($rep[$k]->tables[0]->rows);
check($rows('county') === 47 && $rows('constituency') === 290 && $rows('ward') === 1450, '47 counties, 290 constituencies, 1450 wards');
check($total('county') === 22102532 && $total('constituency') === 22102532 && $total('ward') === 22102532, 'county, constituency and ward files all total 22,102,532');
check($rows('prisons') === 106 && $total('prisons') === 7483 && $rep['prisons']->tables[0]->scope === 'K049', 'prisons: 106 stations, 7,483 voters, county 049 only');
check($rows('diaspora') === 27 && $total('diaspora') === 10443 && $rep['diaspora']->tables[0]->scope === 'K048', 'diaspora: 27 stations, 10,443 voters, county 048 only');
check($rows('centre') === 27396 && $rep['centre']->tables[0]->grandTotal === [22120458, 46229], 'centres: 27,396 rows, 22,120,458 voters, 46,229 polling stations');
check($total('ward') + $total('prisons') + $total('diaspora') === $total('centre'), '22,102,532 + 7,483 + 10,443 = 22,120,458');
check(str_contains(implode(' ', $rep['centre']->warnings), '39 centre row(s) printed only the 3-digit'), '39 Kimilili rows with short centre codes are read and flagged');
$byCentre = array_column($rep['centre']->tables[0]->rows, null, 'centre_code');
check(($byCentre['0010010001001']['values'] ?? null) === [9411, 14], 'Bomu Primary: 9,411 voters, 14 stations');
check(($byCentre['0392231111003']['values'] ?? null) === [1055, 2], 'short-code Kimilili row gets its full code');
$tot = fn ($k) => array_map(fn ($row) => ['values' => [$row['values'][0]]] + $row, $rep[$k]->tables[0]->rows);
$cmp = fn ($a, $b) => Validator::compareTables($tot($a), $rep[$a]->tables[0]->level, $tot($b), $rep[$b]->tables[0]->level)[0];
check($cmp('constituency', 'county') === [] && $cmp('ward', 'constituency') === [], 'wards roll up to constituencies, constituencies to counties');
check($cmp('centre', 'county') === [] && $cmp('centre', 'prisons') === [] && $cmp('centre', 'diaspora') === [], 'centres roll up to counties, prisons and diaspora');
check($cmp('centre', 'ward') === ['W1111 differs: 15751 vs 15664.', 'W1112 differs: 18975 vs 19062.'], "IEBC's centre and ward files disagree on 2 Kimilili wards by 87 voters");

section('Parser: 2022 per-polling-station list');
$stFile = "$real2022/rov_per_polling_station.txt";
$sp = $parser->parseFile($stFile, '2022-06-21');
$stRows = $sp->tables[0]->rows ?? [];
check($sp->ok() && $sp->errors === [] && $sp->tables[0]->level === 'station', 'polling-station file parses with no errors: ' . implode(' | ', array_slice($sp->errors, 0, 3)));
check(count($stRows) === 46229 && $sp->tables[0]->grandTotal === [22120458], '46,229 polling stations adding up to the printed 22,120,458');
$perCentre = [];
foreach ($stRows as $row) {
    $perCentre[$row['centre_code']] ??= [0, 0];
    $perCentre[$row['centre_code']][0] += $row['values'][0];
    $perCentre[$row['centre_code']][1]++;
}
$fromCentreFile = array_map(fn ($row) => $row['values'], $byCentre);
ksort($perCentre);
ksort($fromCentreFile);
check($perCentre === $fromCentreFile, 'every one of the 27,396 centres has the same voters and station count in both IEBC lists');
$glued = array_values(array_filter($stRows, fn ($row) => $row['station_code'] === '003016007804701'))[0] ?? null;
check($glued !== null && $glued['centre_code'] === '0030160078047' && $glued['centre_name'] === 'MALINDI MUNICIPAL STADIUM NURSERY SCHOOL', 'a long centre name printed against the station code is split correctly');
check(Validator::compareTables(array_map(fn ($row) => ['values' => [$row['values'][0]]] + $row, $stRows), 'station', $tot('ward'), 'ward')[0]
    === ['W1111 differs: 15751 vs 15664.', 'W1112 differs: 18975 vs 19062.'], 'stations roll up to the ward file except the same 2 Kimilili wards');
$lay = $parser->parseFile("$fx/rov-2022-polling-station-layout.txt", '2022-06-21');
check($lay->ok() && count($lay->tables[0]->rows) === 4 && $lay->tables[0]->rows[2]['centre_code'] === '0030160078047', 'the same list as laid out by pdftotext -layout (wide columns, glued name) parses');
$tmp = tempnam(sys_get_temp_dir(), 'kve') . '.txt';
file_put_contents($tmp, str_replace('2,620', '2,621', (string) file_get_contents("$fx/rov-2022-polling-station-layout.txt")));
check(!$parser->parseFile($tmp, '2022-06-21')->ok(), 'and a station list whose rows do not add up to its total is rejected');
@unlink($tmp);

if (in_array('--unit', $argv, true)) {
    echo "\n$tests checks, $failures failed\n";
    exit($failures === 0 ? 0 : 1);
}

// =============================================================================== integration
$testDb = getenv('TEST_DB_DATABASE') ?: 'voter_explorer_test';
$adminPath = 'door/sign-in';
$env = ['DB_DATABASE' => $testDb, 'CACHE_DRIVER' => 'none', 'ADMIN_PATH' => $adminPath, 'ADMIN_PREFIX' => '', 'APP_DEBUG' => 'false',
    'API_RATE_LIMIT_PER_MINUTE' => '1000', 'LOGIN_MAX_ATTEMPTS' => '3', 'APP_URL' => 'http://127.0.0.1'];
foreach ($env as $k => $v) {
    putenv("$k=$v");
}
$app = App::boot($root);
try {
    $db = $app->get(Database::class);
} catch (\Throwable $e) {
    echo "\nIntegration skipped: cannot open database $testDb ({$e->getMessage()})\n\n$tests checks, $failures failed\n";
    exit($failures === 0 ? 0 : 1);
}
if (!str_contains($db->value('SELECT DATABASE()'), 'test')) {
    echo "\nRefusing to empty database '{$db->value('SELECT DATABASE()')}': its name must contain 'test'.\n";
    exit(1);
}

section("Integration: fresh database $testDb");
$db->run('SET FOREIGN_KEY_CHECKS = 0');
foreach ($db->all('SHOW FULL TABLES') as $tb) {
    [$name, $type] = array_values($tb);
    $db->run(($type === 'VIEW' ? 'DROP VIEW ' : 'DROP TABLE ') . "`$name`");
}
$db->run('SET FOREIGN_KEY_CHECKS = 1');
$applied = (new Migrator($db, $root . '/database/migrations'))->migrate();
check(count($applied) >= 3, 'migrations applied: ' . count($applied));
check((int) $db->value('SELECT COUNT(*) FROM counties') === 0, 'no area or statistic is seeded: everything comes from imports');

$imports = $app->get(ImportService::class);
$snaps = $app->get(SnapshotRepository::class);
$snapSvc = $app->get(SnapshotService::class);
$load = function (string $path, ?string $asAt = null, ?int $expected = null, bool $accept = false) use ($imports): array {
    $b = $imports->preview($path, basename($path), null, $asAt, $expected, false);
    return $b['error_count'] > 0 ? $b : $imports->confirm((int) $b['id'], null, false, $accept);
};

section('Integration: import, check and publish 8 Dec 2026');
$b = $load($wardPdf, null, 25442749);
check($b['status'] === 'imported', 'ward file imported: ' . ($b['result_data']['results'][0]['message'] ?? $b['status']));
$s26 = $snaps->findByDate('2026-12-08');
check((int) $s26['total_registered'] === 25442749 && (int) $s26['expected_total'] === 25442749, 'snapshot total 25,442,749 equals the expected total given at upload');
check($s26['validation_status'] === 'passed' && $s26['status'] === 'draft', 'checks passed, still a draft');
check((int) $db->value('SELECT COUNT(*) FROM counties') === 49 && (int) $db->value('SELECT COUNT(*) FROM wards') === 1450, 'areas created from the file: 49 county areas, 1450 wards');
$snapSvc->publish((int) $s26['id'], null);
check($snaps->findByDate('2026-12-08')['status'] === 'published', 'published');
$b = $load($wardPdf);
check($b['status'] === 'unchanged', 'the same file again changes nothing');

$wrong = $imports->preview($wardPdf, 'again.pdf', null, null, 25442750, false);
check($wrong['error_count'] > 0, 'an expected total that does not match the file is an error (' . ($wrong['report']['errors'][0] ?? '') . ')');

section('Integration: the six 2022 files');
foreach (['county', 'constituency', 'ward', 'prisons', 'diaspora'] as $k) {
    $b = $load("$real2022/{$files2022[$k]}", '2022-06-21');
    check($b['status'] === 'imported', "{$files2022[$k]} imported");
}
$b = $load("$real2022/{$files2022['centre']}", '2022-06-21');
check($b['status'] === 'rejected', 'centre file refused at first because of the Kimilili difference');
$b = $load("$real2022/{$files2022['centre']}", '2022-06-21', null, true);
check($b['status'] === 'imported_with_differences', 'centre file loads once differences are accepted, and they are recorded');
$s22 = $snaps->findByDate('2022-06-21');
check($s22['validation_status'] === 'exceptions', '2022 snapshot needs a decision on its exceptions');
$b = $load($stFile, '2022-06-21', null, true);
check($b['status'] === 'imported_with_differences', 'polling-station list loads alongside, with the same Kimilili difference accepted');
check((int) $db->value("SELECT sn.area_count FROM snapshots sn JOIN area_levels l ON l.id = sn.area_level_id WHERE sn.as_at_date = '2022-06-21' AND l.code = 'station' AND sn.scope_key = 'ALL'") === 46229, '46,229 polling stations stored for 2022');
check(count($snaps->discrepancies('2022-06-21')) === 4, 'the 2 Kimilili differences are recorded once for each of the two lists');
$threw = fn (callable $f) => (function () use ($f) {
    try {
        $f();
        return false;
    } catch (\DomainException) {
        return true;
    }
})();
check($threw(fn () => $snapSvc->publish((int) $s22['id'], null)), 'cannot publish before an administrator accepts the exceptions');
check($threw(fn () => $snapSvc->resolveExceptions((int) $s22['id'], null, 'ok')), 'a note under 10 characters is refused');
$snapSvc->resolveExceptions((int) $s22['id'], null, "IEBC's centre and ward files differ by 87 voters in Kimilili wards 1111 and 1112. Ward figures are used.");
$snapSvc->publish((int) $s22['id'], null);
check($snaps->findByDate('2022-06-21')['status'] === 'published', '2022 snapshot published with its note');
check($snaps->findByDate('2026-12-08')['total_registered'] == 25442749, '2026 snapshot untouched by the 2022 imports');
$snapSvc->rebuild((int) $s22['id'], null);
check($snaps->findByDate('2022-06-21')['status'] === 'published', 'a plain rebuild keeps a published snapshot on the site');
check($threw(fn () => $snapSvc->deleteDraft((int) $s22['id'], null)), 'a published snapshot cannot be deleted');
$b = $load("$real2022/{$files2022['prisons']}", '2022-06-30');
$wrongDate = $snaps->findByDate('2022-06-30');
check($b['status'] === 'imported' && $wrongDate['status'] === 'draft', 'a file imported with the wrong date makes a draft');
$snapSvc->deleteDraft((int) $wrongDate['id'], null);
check($snaps->findByDate('2022-06-30') === null && (int) $db->value("SELECT COUNT(*) FROM snapshots WHERE as_at_date = '2022-06-30'") === 0, 'that draft and its figures can be deleted');
check($db->value('SELECT s.code FROM import_batches b JOIN import_batch_statuses s ON s.id = b.import_batch_status_id WHERE b.id = ?', [(int) $b['id']]) === 'draft_deleted', 'its import is marked as a deleted draft');
check($snaps->findByDate('2022-06-21')['status'] === 'published', 'the real 2022 snapshot is left alone');
$load("$real2022/{$files2022['prisons']}", '2022-06-29');
$draftId = (int) $snaps->findByDate('2022-06-29')['id'];

// =============================================================================== over HTTP
$auth = $app->get(AuthService::class);
$auth->createUser('Test Owner', 'owner@example.test', 'owner-password-123', ['super-admin'], null);
$auth->createUser('Test Viewer', 'viewer@example.test', 'viewer-password-123', ['viewer'], null);

$port = (int) (getenv('TEST_PORT') ?: 8765);
// The site runs as on shared cPanel hosting: no way to start programs, 128 MB of memory and a
// 4 MB upload limit.
$hosting = ' -d disable_functions=proc_open,popen,exec,shell_exec,system,passthru -d memory_limit=128M -d upload_max_filesize=4M -d post_max_size=4M';
$cmd = 'exec ' . escapeshellarg(PHP_BINARY) . $hosting . " -S 127.0.0.1:$port -t " . escapeshellarg("$root/public") . ' ' . escapeshellarg("$root/public/index.php");
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root, $env + getenv());
register_shutdown_function(fn () => is_resource($proc) && proc_terminate($proc));
$base = "http://127.0.0.1:$port";
for ($i = 0; $i < 50 && @file_get_contents("$base/robots.txt") === false; $i++) {
    usleep(100000);
}

/** @return array{0:int,1:string,2:array<string,string>} status, body, headers */
function http(string $method, string $url, array $form = [], ?string $jar = null, array $headers = []): array
{
    $h = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'kve-tests', CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$h) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $h[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    if ($form !== []) {
        $files = array_filter($form, fn ($v) => $v instanceof CURLFile);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $files !== [] ? $form : http_build_query($form));
    }
    if ($jar !== null) {
        curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
    }
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, $body, $h];
}
$get = fn (string $p, ?string $jar = null, array $hd = []) => http('GET', $base . $p, [], $jar, $hd);
$json = fn (string $p) => json_decode($get($p)[1], true);
$token = fn (string $html) => preg_match('/name="_token" value="([0-9a-f]{64})"/', $html, $m) ? $m[1] : '';

section('HTTP: public pages');
foreach (['/', '/explore', '/counties', '/counties/nairobi-city', '/counties/nairobi-city/constituencies/westlands',
    '/counties/nairobi-city/wards/parklands-highridge', '/rankings', '/rankings?level=ward&county=047&metric=youth_share',
    '/compare', '/trends', '/share', '/share?template=top10&format=instagram', '/developers', '/about', '/help',
    '/search?q=kimi', '/embed/county/047', '/?snapshot=2022-06-21'] as $p) {
    check($get($p)[0] === 200, "GET $p");
}
check($get('/counties/47')[0] === 301, '/counties/47 redirects to its named address');
check($get('/no-such-page')[0] === 404, 'unknown page is 404');
[$st, $html] = $get('/counties/nairobi-city');
check(str_contains($html, '<link rel="canonical"') && str_contains($html, 'application/ld+json'), 'area page has a canonical link and structured data');
[$st, $xml] = $get('/sitemap.xml');
check($st === 200 && substr_count($xml, '<loc>') >= 47 + 290, 'sitemap lists every county and constituency (' . substr_count($xml, '<loc>') . ' addresses)');
[$st, $html, $hd] = $get('/');
check(str_contains($hd['content-security-policy'] ?? '', "script-src 'self'") && !preg_match('/<script(?![^>]*(src=|application\/ld\+json))/', $html), 'no inline scripts, CSP allows only own scripts');
check(str_contains($html, '25,442,749'), 'home page shows the 25,442,749 total from the database');
[$st, $html] = $get('/counties/mombasa/wards/port-reitz');
check($st === 200 && str_contains($html, 'id="centre-list"') && str_contains($html, 'Bomu Primary School') && str_contains($html, '001001000100114'), 'ward page lists its registration centres and their polling stations');
[, $html] = $get('/?snapshot=2022-06-21');
check(str_contains($html, '46,229') && str_contains($html, 'Polling stations'), '2022 home page shows 46,229 polling stations in place of the missing sex and age split');
check(!str_contains($get('/counties/muranga')[1], "Murang'A"), "names keep a lower-case letter after an apostrophe (Murang'a)");

section('HTTP: API v1');
$o = $json('/api/v1/overview');
check(($o['data']['official']['registered_voters'] ?? 0) === 25442749, 'overview: 25,442,749 registered');
check(($o['data']['calculated']['change_since_previous']['registered_voters'] ?? 0) === 3322291, 'overview: +3,322,291 since the 2022 snapshot (IEBC printed the same figure)');
check(($o['meta']['snapshot']['as_at_date'] ?? '') === '2026-12-08', 'latest published snapshot is used by default');
$o22 = $json('/api/v1/overview?snapshot=2022-06-21');
check(($o22['data']['official']['registered_voters'] ?? 0) === 22120458 && array_key_exists('male', $o22['data']['official']) && $o22['data']['official']['male'] === null, '2022: 22,120,458 with no sex breakdown, given as null not invented');
$w = $json('/api/v1/wards?county_id=47&sort=youth_share&order=desc&page=1&limit=20');
check(count($w['data'] ?? []) === 20 && ($w['meta']['pagination']['total'] ?? 0) === 85, 'Nairobi wards by youth share: 20 of 85');
$shares = array_column(array_column($w['data'], 'calculated'), 'youth_share');
$sorted = $shares;
rsort($sorted);
check($shares === $sorted, 'sorted by youth share, highest first');
$rk = $json('/api/v1/rankings?level=county&metric=total&limit=60');
check(count($rk['data'] ?? []) === 47, 'county rankings have 47 counties (diaspora and prisons left out)');
check($get('/api/v1/wards?sort=bogus')[0] === 422, 'invalid sort is 422');
check($get('/api/v1/counties/999')[0] === 404, 'unknown county is 404');
[$st, $csv, $hd] = $get('/api/v1/exports/csv?level=constituency&county_id=47');
check($st === 200 && str_contains($hd['content-type'] ?? '', 'text/csv') && substr_count(trim($csv), "\n") >= 17, 'CSV export of Nairobi constituencies');
[$st, , $hd] = $get('/api/v1/overview');
check(isset($hd['x-ratelimit-limit']) && isset($hd['etag']), 'rate limit and cache headers present');

$ps = $json('/api/v1/wards/0001/polling-stations');
check(($ps['data']['summary']['official']['registration_centres'] ?? 0) === 6 && ($ps['data']['summary']['official']['polling_stations'] ?? 0) === 29, 'API: Port Reitz has 6 centres and 29 polling stations');
check(($ps['data']['centres'][0]['official']['registered_voters'] ?? 0) === 9411 && count($ps['data']['centres'][0]['polling_stations'] ?? []) === 14, 'API: Bomu Primary School, 9,411 voters across 14 stations');
check(($json('/api/v1/counties/047')['data']['polling_stations']['official']['polling_stations'] ?? 0) === 3643, 'API: Nairobi has 3,643 polling stations');

section('HTTP: admin area');
check($get('/admin')[0] === 404 && $get('/admin/login')[0] === 404, 'nothing answers at /admin');
check($get('/platform/login')[0] === 404, 'the default path answers nothing when ADMIN_PATH is changed');
[$st, , $hd] = $get('/door');
check($st === 302 && str_ends_with($hd['location'] ?? '', "/$adminPath"), 'admin pages send signed-out visitors to the sign-in path');
check($get("/$adminPath")[0] === 200, "sign-in page at /$adminPath");
$jar = tempnam(sys_get_temp_dir(), 'kve');
[$st, $html, $hd] = $get("/$adminPath", $jar);
check(str_contains($hd['set-cookie'] ?? '', 'HttpOnly') && str_contains($hd['set-cookie'] ?? '', 'SameSite=Strict') && str_contains($hd['set-cookie'] ?? '', 'path=/door'), 'session cookie is HttpOnly, SameSite=Strict and limited to the admin prefix');
check(http('POST', "$base/$adminPath", ['email' => 'owner@example.test', 'password' => 'owner-password-123'], $jar)[0] === 419, 'sign-in without the CSRF token is refused');
check(http('POST', "$base/$adminPath", ['_token' => $token($html), 'email' => 'owner@example.test', 'password' => 'wrong-password-x'], $jar)[0] === 422, 'wrong password is refused');
[, $html] = $get("/$adminPath", $jar);
[$st, , $hd] = http('POST', "$base/$adminPath", ['_token' => $token($html), 'email' => 'owner@example.test', 'password' => 'owner-password-123'], $jar);
check($st === 303 && str_ends_with($hd['location'] ?? '', '/door'), 'right password signs in');
foreach (['', '/imports', '/snapshots', '/snapshots/1', '/snapshots/2', '/areas?q=kimi', '/users', '/users/new', '/roles', '/roles/1', '/audit', '/api-clients'] as $p) {
    [$st, , $hd] = $get("/door$p", $jar);
    check($st === 200 && ($hd['cache-control'] ?? '') === 'no-store' && str_contains($hd['x-robots-tag'] ?? '', 'noindex'), "GET /door$p (not cached, not indexed)");
}
[, $html] = $get('/door/imports', $jar);
check(str_contains($html, 'Up to 4.0 MB on this server') && str_contains($html, 'data-max-bytes="4194304"'), 'upload form shows the server\'s 4 MB limit');
[$st, , $hd] = http('POST', "$base/door/imports", ['_token' => $token($html), 'as_at' => '2022-06-21', 'file' => new CURLFile("$real2022/rov_per_county.pdf", 'application/pdf', 'rov_per_county.pdf')], $jar);
check($st === 303 && preg_match('~/door/imports/(\d+)$~', $hd['location'] ?? '', $um) === 1, 'a PDF uploaded through the admin is read with process functions disabled');
[, $html] = $get('/door/imports/' . ($um[1] ?? 0), $jar);
check(str_contains($html, '22,102,532') && !str_contains($html, 'could not be read'), 'its check report shows the 22,102,532 total');
[, $html] = $get('/door/imports', $jar);
[$st, $html] = http('POST', "$base/door/imports", ['_token' => $token($html), 'file' => new CURLFile($wardPdf, 'application/pdf', 'ward.pdf')], $jar);
check($st === 413 && str_contains($html, 'larger than this server accepts (4.0 MB)') && str_contains($html, 'CSV or text version'), 'a file over the server\'s upload limit gets a clear message, not "form expired"');
[, $html] = $get('/door/api-clients', $jar);
http('POST', "$base/door/api-clients", ['_token' => $token($html), 'name' => 'Partner', 'requests_per_minute' => '5000'], $jar);
[, $html] = $get('/door/api-clients', $jar);
preg_match('/kve_[0-9a-f]{48}/', $html, $km);
check(isset($km[0]), 'new API key shown once');
check(!preg_match('/kve_[0-9a-f]{48}/', $get('/door/api-clients', $jar)[1]), 'and not again');
[, , $hd] = $get('/api/v1/overview', null, ['X-API-Key: ' . ($km[0] ?? '')]);
check(($hd['x-ratelimit-limit'] ?? '') === '5000', 'the key raises the API limit to 5000 a minute');
check(http('POST', "$base/door/cache/clear", ['_token' => 'nope'], $jar)[0] === 419, 'admin action with a wrong CSRF token is refused');
[, $html] = $get("/door/snapshots/$draftId", $jar);
check(str_contains($html, 'Delete this draft'), 'a draft that was never published offers Delete');
check(http('POST', "$base/door/snapshots/$draftId/delete", ['_token' => $token($html), 'confirm_date' => '2022-06-21'], $jar)[0] === 303 && $snaps->findByDate('2022-06-29') !== null, 'the delete needs the right date typed');
[$st, , $hd] = http('POST', "$base/door/snapshots/$draftId/delete", ['_token' => $token($html), 'confirm_date' => '2022-06-29'], $jar);
check($st === 303 && str_ends_with($hd['location'] ?? '', '/door/snapshots') && $snaps->findByDate('2022-06-29') === null, 'with it, the draft is deleted');
check(!str_contains($get('/door/snapshots/2', $jar)[1], 'Delete this draft'), 'a published snapshot does not offer Delete');
[, $html] = $get('/door', $jar);
check(http('POST', "$base/door/logout", ['_token' => $token($html)], $jar)[0] === 303 && $get('/door', $jar)[0] === 302, 'sign out ends the session');

$vjar = tempnam(sys_get_temp_dir(), 'kve');
[, $html] = $get("/$adminPath", $vjar);
http('POST', "$base/$adminPath", ['_token' => $token($html), 'email' => 'viewer@example.test', 'password' => 'viewer-password-123'], $vjar);
check($get('/door/snapshots', $vjar)[0] === 200 && $get('/door/users', $vjar)[0] === 403 && $get('/door/api-clients', $vjar)[0] === 403, 'viewer role can read snapshots but not manage users or keys');
check(!str_contains($get('/door', $vjar)[1], '/door/users'), "viewer's menu does not offer pages they cannot open");

$ljar = tempnam(sys_get_temp_dir(), 'kve');
$last = '';
for ($i = 0; $i < 4; $i++) {
    [, $html] = $get("/$adminPath", $ljar);
    $last = http('POST', "$base/$adminPath", ['_token' => $token($html), 'email' => 'viewer@example.test', 'password' => 'not-the-password'], $ljar)[1];
}
check(str_contains($last, 'temporarily locked'), 'account locks after repeated wrong passwords');
[, $html] = $get("/$adminPath", $ljar);
check(str_contains(http('POST', "$base/$adminPath", ['_token' => $token($html), 'email' => 'viewer@example.test', 'password' => 'viewer-password-123'], $ljar)[1], 'temporarily locked'), 'and stays locked even with the right password');
check((int) $db->value("SELECT COUNT(*) FROM audit_logs WHERE action IN ('auth.login', 'auth.failed', 'auth.locked', 'auth.logout', 'snapshot.publish')") >= 5, 'sign-ins, failures, lockouts and publishing are in the audit log');

foreach ([$jar, $vjar, $ljar] as $f) {
    @unlink($f);
}
proc_terminate($proc);

echo "\n$tests checks, $failures failed\n";
exit($failures === 0 ? 0 : 1);
