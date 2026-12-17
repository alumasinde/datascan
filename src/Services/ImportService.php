<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Import\IebcParser;
use App\Import\Pdf\PdfException;
use App\Import\Importer;
use App\Import\MemoryBudget;
use App\Import\Report;
use App\Import\TabularReader;
use App\Repositories\LookupRepository;

/**
 * Upload -> check (preview) -> confirm. Nothing reaches the voter tables until an administrator
 * confirms a batch whose file passed every check, and each import is one transaction.
 * After an import the registration snapshot for that date is rebuilt and goes back to draft.
 */
final class ImportService
{
    public const MAX_BYTES = 30 * 1024 * 1024;
    private const EXT_FORMAT = ['pdf' => 'pdf', 'txt' => 'txt', 'csv' => 'csv', 'xlsx' => 'xlsx'];
    private const MIME_OK = [
        'pdf' => ['application/pdf'],
        'txt' => ['text/plain'],
        'csv' => ['text/plain', 'text/csv', 'application/csv'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
    ];

    /** The largest file this server will accept: the app's own cap or PHP's upload limits, whichever is lower. */
    public static function uploadLimit(): int
    {
        $limits = [self::MAX_BYTES];
        foreach (['upload_max_filesize', 'post_max_size'] as $k) {
            $b = MemoryBudget::bytes((string) ini_get($k));
            if ($b > 0) {
                $limits[] = $b;
            }
        }
        return min($limits);
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly LookupRepository $lookups,
        private readonly StatisticsBuilder $builder,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Store an uploaded or local file, parse and validate it, and record a previewed batch.
     * @return array<string,mixed> the batch row
     */
    public function preview(string $tmpPath, string $originalName, ?int $adminId, ?string $asAt = null, ?int $expectedTotal = null, bool $isUpload = true): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $format = self::EXT_FORMAT[$ext] ?? throw new \DomainException('Only PDF, TXT, CSV and XLSX files can be imported.');
        $size = (int) filesize($tmpPath);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw new \DomainException('The file is empty or larger than 30 MB.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmpPath) ?: '';
        if (!in_array($mime, self::MIME_OK[$format], true)) {
            throw new \DomainException("The file content ($mime) does not match its .$ext extension.");
        }
        if ($asAt !== null && $asAt !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $asAt)) {
            throw new \DomainException('The date must be YYYY-MM-DD.');
        }
        $asAt = $asAt ?: null;

        $sha = hash_file('sha256', $tmpPath);
        $dir = $this->config->storage('uploads');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        // Stored under its hash, outside the web root, never under the uploaded name.
        $stored = "$dir/$sha.$ext";
        if (!is_file($stored)) {
            $ok = $isUpload ? move_uploaded_file($tmpPath, $stored) : copy($tmpPath, $stored);
            if (!$ok) {
                throw new \RuntimeException('Could not store the uploaded file.');
            }
            @chmod($stored, 0640);
        }

        $report = $this->parse($stored, $format, $asAt, $expectedTotal);
        $summary = $this->summary($report);
        $summary['existing'] = $report->asAt ? $this->existingForDate($report->asAt) : [];

        $id = $this->db->insert('import_batches', [
            'admin_user_id' => $adminId,
            'original_filename' => mb_substr(basename($originalName), 0, 255),
            'stored_path' => basename($stored),
            'sha256' => $sha,
            'file_size' => $size,
            'file_format_id' => $this->lookups->id('file_formats', $format),
            'as_at_override' => $asAt,
            'expected_total' => $expectedTotal,
            'import_batch_status_id' => $this->lookups->id('import_batch_statuses', $report->ok() ? 'previewed' : 'rejected'),
            'detected_type' => $report->type,
            'detected_as_at' => $report->asAt && preg_match('/^\d{4}-\d{2}-\d{2}$/', $report->asAt) ? $report->asAt : null,
            'error_count' => count($report->errors),
            'warning_count' => count($report->warnings),
            'validation_report' => json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
        $this->audit->log($adminId, 'import.preview', 'import_batch', $id, ['file' => $originalName, 'ok' => $report->ok()]);
        return $this->batch($id);
    }

    /**
     * Import a previewed batch. $replace swaps a different file already loaded for the same
     * date and level; $acceptDifferences records disagreements with other files of that date.
     * @return array<string,mixed> the batch row
     */
    public function confirm(int $batchId, ?int $adminId, bool $replace = false, bool $acceptDifferences = false): array
    {
        $b = $this->batch($batchId) ?? throw new \DomainException('Import batch not found.');
        if (!in_array($b['status'], ['previewed', 'conflict', 'rejected'], true) || (int) $b['error_count'] > 0) {
            throw new \DomainException('Only a checked file with no errors can be imported.');
        }
        $path = $this->config->storage('uploads/' . $b['stored_path']);
        if (!is_file($path) || hash_file('sha256', $path) !== $b['sha256']) {
            throw new \DomainException('The stored file is missing or has changed; upload it again.');
        }
        $report = $this->parse($path, $b['format'], $b['as_at_override'], $b['expected_total'] === null ? null : (int) $b['expected_total']);
        if (!$report->ok()) {
            throw new \DomainException('The file no longer passes validation.');
        }

        try {
            $results = (new Importer($this->db->pdo()))->import($report, $b['original_filename'], $replace, $acceptDifferences);
        } catch (\Throwable $e) {
            $this->finishBatch($batchId, 'failed', ['error' => $e->getMessage()], null);
            $this->audit->log($adminId, 'import.failed', 'import_batch', $batchId, ['error' => $e->getMessage()]);
            throw new \DomainException('Import stopped, nothing was saved: ' . $e->getMessage());
        }
        $this->db->run('UPDATE import_runs r JOIN source_documents d ON d.id = r.source_document_id
            SET r.import_batch_id = ? WHERE d.sha256 = ? AND r.import_batch_id IS NULL', [$batchId, $report->sha256]);

        $outcomes = array_column($results, 'outcome');
        $status = match (true) {
            in_array('rejected', $outcomes, true) => 'rejected',
            in_array('conflict', $outcomes, true) => 'conflict',
            in_array('imported_with_differences', $outcomes, true) => 'imported_with_differences',
            in_array('imported', $outcomes, true) || in_array('replaced', $outcomes, true) => 'imported',
            default => 'unchanged',
        };
        $rsId = null;
        $build = null;
        if (in_array($status, ['imported', 'imported_with_differences'], true)) {
            $build = $this->builder->build($report->asAt);
            $rsId = $build['id'];
        }
        $this->finishBatch($batchId, $status, ['results' => $results, 'snapshot_validation' => $build['validation_status'] ?? null], $rsId);
        $this->audit->log($adminId, 'import.confirm', 'import_batch', $batchId,
            ['status' => $status, 'replace' => $replace, 'accept_differences' => $acceptDifferences, 'date' => $report->asAt]);
        return $this->batch($batchId);
    }

    public function discard(int $batchId, ?int $adminId): void
    {
        $b = $this->batch($batchId) ?? throw new \DomainException('Import batch not found.');
        if (!in_array($b['status'], ['previewed', 'conflict', 'rejected'], true)) {
            throw new \DomainException('This batch has already been processed.');
        }
        $this->finishBatch($batchId, 'discarded', null, null);
        $this->audit->log($adminId, 'import.discard', 'import_batch', $batchId);
    }

    public function batch(int $id): ?array
    {
        $b = $this->db->one('SELECT b.*, s.code AS status, s.name AS status_label, f.code AS format, u.name AS admin_name
            FROM import_batches b JOIN import_batch_statuses s ON s.id = b.import_batch_status_id
            JOIN file_formats f ON f.id = b.file_format_id LEFT JOIN admin_users u ON u.id = b.admin_user_id
            WHERE b.id = ?', [$id]);
        if ($b) {
            $b['report'] = $b['validation_report'] ? json_decode($b['validation_report'], true) : null;
            $b['result_data'] = $b['result'] ? json_decode($b['result'], true) : null;
        }
        return $b;
    }

    /** @return array{rows:list<array>,total:int} */
    public function recent(int $page = 1, int $perPage = 25): array
    {
        $total = (int) $this->db->value('SELECT COUNT(*) FROM import_batches');
        $rows = $this->db->all('SELECT b.id, b.original_filename, b.detected_type, b.detected_as_at, b.error_count, b.warning_count,
                b.created_at, b.processed_at, s.code AS status, s.name AS status_label, f.code AS format, u.name AS admin_name
            FROM import_batches b JOIN import_batch_statuses s ON s.id = b.import_batch_status_id
            JOIN file_formats f ON f.id = b.file_format_id LEFT JOIN admin_users u ON u.id = b.admin_user_id
            ORDER BY b.id DESC LIMIT ' . (int) $perPage . ' OFFSET ' . (int) (($page - 1) * $perPage));
        return ['rows' => $rows, 'total' => $total];
    }

    public function parse(string $path, string $format, ?string $asAt, ?int $expectedTotal): Report
    {
        MemoryBudget::ensure($format, (int) filesize($path));
        if ($format === 'csv' || $format === 'xlsx') {
            return (new TabularReader())->readFile($path, $asAt, $expectedTotal);
        }
        try {
            $r = (new IebcParser())->parseFile($path, $asAt);
        } catch (PdfException $e) {
            throw new \DomainException('This PDF could not be read: ' . $e->getMessage()
                . ' Import IEBC\'s CSV or text version of the same list instead.');
        }
        // The admin may type the national total from IEBC's notice; a national table must match it.
        if ($expectedTotal !== null && $r->tables !== []) {
            $printed = [];
            foreach ($r->tables as $t) {
                if ($t->scope === 'ALL' && $t->grandTotal) {
                    $printed[] = (int) $t->grandTotal[$r->totalIndex()];
                }
            }
            if ($printed !== [] && !in_array($expectedTotal, $printed, true)) {
                $r->errors[] = 'The file totals ' . implode(' / ', array_map('number_format', array_unique($printed)))
                    . ' voters, not the expected ' . number_format($expectedTotal) . '.';
            }
        }
        return $r;
    }

    /** What the admin sees before confirming: no row dump, just what matters. */
    private function summary(Report $r): array
    {
        $tables = [];
        foreach ($r->tables as $t) {
            $byLevel = array_count_values(array_column($t->rows, 'level'));
            $counties = [];
            foreach ($t->rows as $row) {
                $c = $row['county_code'];
                $counties[$c] ??= ['code' => $c, 'name' => $row['county_name'], 'rows' => 0, 'total' => 0];
                $counties[$c]['rows']++;
                $counties[$c]['total'] += end($row['values']) === false ? 0 : $row['values'][$r->totalIndex()];
            }
            ksort($counties);
            $tables[] = [
                'level' => $t->level,
                'scope' => $t->scope,
                'rows_by_level' => $byLevel,
                'grand_total' => $t->grandTotal ? $t->grandTotal[$r->totalIndex()] : null,
                'county_totals_checked' => count($t->countyTotals),
                'counties' => array_values($counties),
                'sample' => array_map(fn ($row) => array_intersect_key($row, array_flip(['level', 'county_code', 'county_name', 'const_code', 'const_name', 'ward_code', 'ward_name', 'centre_code', 'centre_name', 'values'])), array_slice($t->rows, 0, 8)),
            ];
        }
        return [
            'type' => $r->type, 'title' => $r->title, 'as_at' => $r->asAt, 'page_count' => $r->pageCount,
            'measures' => $r->measures, 'ok' => $r->ok(), 'errors' => array_slice($r->errors, 0, 200),
            'error_total' => count($r->errors), 'warnings' => $r->warnings, 'tables' => $tables,
        ];
    }

    private function existingForDate(string $date): array
    {
        return $this->db->all('SELECT l.code AS level, s.scope_key, s.grand_total, d.original_filename
            FROM snapshots s JOIN area_levels l ON l.id = s.area_level_id JOIN source_documents d ON d.id = s.source_document_id
            WHERE s.as_at_date = ? ORDER BY l.depth', [$date]);
    }

    private function finishBatch(int $id, string $status, ?array $result, ?int $rsId): void
    {
        $this->db->run('UPDATE import_batches SET import_batch_status_id = ?, result = ?, registration_snapshot_id = COALESCE(?, registration_snapshot_id), processed_at = ? WHERE id = ?', [
            $this->lookups->id('import_batch_statuses', $status),
            $result === null ? null : json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $rsId, gmdate('Y-m-d H:i:s'), $id,
        ]);
    }
}
