<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Registration snapshots: everything IEBC published for one date. Public reads only ever see
 * snapshots whose status is public (published).
 */
final class SnapshotRepository
{
    private const SELECT = 'SELECT rs.*, ss.code AS status, vs.code AS validation_status, vs.name AS validation_label,
            l.code AS deepest_level
        FROM registration_snapshots rs
        JOIN snapshot_statuses ss ON ss.id = rs.snapshot_status_id
        JOIN validation_statuses vs ON vs.id = rs.validation_status_id
        LEFT JOIN area_levels l ON l.id = rs.deepest_area_level_id';

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array<string,mixed>> newest first */
    public function published(): array
    {
        return $this->db->all(self::SELECT . ' WHERE ss.is_public = 1 ORDER BY rs.as_at_date DESC');
    }

    /** @return list<array<string,mixed>> newest first, drafts included (admin) */
    public function all(): array
    {
        return $this->db->all(self::SELECT . ' ORDER BY rs.as_at_date DESC');
    }

    public function latestPublished(): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE ss.is_public = 1 ORDER BY rs.as_at_date DESC LIMIT 1');
    }

    /** By id or YYYY-MM-DD date, published only. */
    public function findPublished(string $idOrDate): ?array
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $idOrDate)) {
            return $this->db->one(self::SELECT . ' WHERE ss.is_public = 1 AND rs.as_at_date = ?', [$idOrDate]);
        }
        if (ctype_digit($idOrDate)) {
            return $this->db->one(self::SELECT . ' WHERE ss.is_public = 1 AND rs.id = ?', [(int) $idOrDate]);
        }
        return null;
    }

    public function find(int $id): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE rs.id = ?', [$id]);
    }

    public function findByDate(string $date): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE rs.as_at_date = ?', [$date]);
    }

    /** The published snapshot just before this one, for "vs previous snapshot". */
    public function previousPublished(string $date): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE ss.is_public = 1 AND rs.as_at_date < ? ORDER BY rs.as_at_date DESC LIMIT 1', [$date]);
    }

    public function ensureForDate(string $date): int
    {
        $id = $this->db->value('SELECT id FROM registration_snapshots WHERE as_at_date = ?', [$date]);
        if ($id) {
            return (int) $id;
        }
        return $this->db->insert('registration_snapshots', ['as_at_date' => $date, 'snapshot_status_id' => 1, 'validation_status_id' => 1]);
    }

    /**
     * Source files behind a registration snapshot.
     * @return list<array<string,mixed>>
     */
    public function sources(string $date): array
    {
        return $this->db->all('SELECT s.id, l.code AS level, s.scope_key, rt.code AS report_type, rt.name AS report_type_name,
                s.grand_total, s.area_count, d.original_filename, d.title, d.sha256, d.page_count, d.uploaded_at
            FROM snapshots s
            JOIN area_levels l ON l.id = s.area_level_id
            JOIN report_types rt ON rt.id = s.report_type_id
            JOIN source_documents d ON d.id = s.source_document_id
            WHERE s.as_at_date = ? ORDER BY l.depth, s.scope_key', [$date]);
    }

    /** @return list<array<string,mixed>> */
    public function discrepancies(string $date): array
    {
        return $this->db->all('SELECT sd.area_key, sd.detail, la.code AS level, lb.code AS other_level
            FROM snapshot_discrepancies sd
            JOIN snapshots a ON a.id = sd.snapshot_id JOIN area_levels la ON la.id = a.area_level_id
            JOIN snapshots b ON b.id = sd.other_snapshot_id JOIN area_levels lb ON lb.id = b.area_level_id
            WHERE a.as_at_date = ? ORDER BY sd.area_key', [$date]);
    }

    public function update(int $id, array $data): void
    {
        $sets = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($data)));
        $this->db->run("UPDATE registration_snapshots SET $sets WHERE id = ?", [...array_values($data), $id]);
    }

    /**
     * Remove a draft registration snapshot and the source tables loaded for its date. Counts,
     * statistics and discrepancies go with them (ON DELETE CASCADE).
     *
     * @return list<string> the source file names that were loaded for that date
     */
    public function deleteDraft(int $id, string $date): array
    {
        return $this->db->transaction(function () use ($id, $date): array {
            $files = array_column($this->db->all('SELECT DISTINCT d.original_filename FROM snapshots s
                JOIN source_documents d ON d.id = s.source_document_id WHERE s.as_at_date = ?', [$date]), 'original_filename');
            $this->db->run("UPDATE import_batches SET import_batch_status_id = (SELECT id FROM import_batch_statuses WHERE code = 'draft_deleted')
                WHERE registration_snapshot_id = ? AND import_batch_status_id IN (SELECT id FROM import_batch_statuses WHERE code IN ('imported', 'imported_with_differences', 'unchanged'))", [$id]);
            $this->db->run('DELETE FROM registration_snapshots WHERE id = ?', [$id]);
            $this->db->run('DELETE FROM snapshots WHERE as_at_date = ?', [$date]);
            return $files;
        });
    }
}
