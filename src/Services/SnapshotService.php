<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Cache\CacheInterface;
use App\Repositories\LookupRepository;
use App\Repositories\SnapshotRepository;

/**
 * Publication workflow. A snapshot reaches the public only when its validation passed, or when
 * an administrator with the right permission has accepted its documented exceptions with a note.
 * A snapshot that failed validation can never be published.
 */
final class SnapshotService
{
    public function __construct(
        private readonly SnapshotRepository $snapshots,
        private readonly LookupRepository $lookups,
        private readonly StatisticsBuilder $builder,
        private readonly CacheInterface $cache,
        private readonly AuditLogger $audit,
    ) {
    }

    public function rebuild(int $id, ?int $adminId): array
    {
        $s = $this->snapshots->find($id) ?? throw new \DomainException('Snapshot not found.');
        $result = $this->builder->build($s['as_at_date'], false);
        $this->audit->log($adminId, 'snapshot.rebuild', 'registration_snapshot', $id, ['validation' => $result['validation_status']]);
        if ($s['status'] === 'published') {
            $this->cache->flush();
        }
        return $result;
    }

    public function resolveExceptions(int $id, ?int $adminId, string $note): void
    {
        $s = $this->snapshots->find($id) ?? throw new \DomainException('Snapshot not found.');
        if ($s['validation_status'] !== 'exceptions') {
            throw new \DomainException('This snapshot has no open exceptions to accept.');
        }
        if (mb_strlen(trim($note)) < 10) {
            throw new \DomainException('Write a short note (at least 10 characters) explaining why the exceptions are acceptable.');
        }
        $this->snapshots->update($id, [
            'exception_note' => trim($note),
            'exceptions_resolved_by' => $adminId,
            'exceptions_resolved_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->audit->log($adminId, 'snapshot.exceptions_accepted', 'registration_snapshot', $id, ['note' => trim($note)]);
    }

    public function publish(int $id, ?int $adminId, ?string $title = null): void
    {
        $s = $this->snapshots->find($id) ?? throw new \DomainException('Snapshot not found.');
        $ok = match ($s['validation_status']) {
            'passed' => true,
            'exceptions' => $s['exceptions_resolved_at'] !== null,
            default => false,
        };
        if (!$ok) {
            throw new \DomainException($s['validation_status'] === 'exceptions'
                ? 'This snapshot has documented exceptions. An administrator must accept them with a note before it can be published.'
                : 'This snapshot did not pass validation and cannot be published.');
        }
        if ($s['stats_built_at'] === null) {
            throw new \DomainException('Statistics have not been built for this snapshot.');
        }
        $this->snapshots->update($id, [
            'snapshot_status_id' => $this->lookups->id('snapshot_statuses', 'published'),
            'published_at' => gmdate('Y-m-d H:i:s'),
            'published_by' => $adminId,
            'title' => $title !== null && $title !== '' ? $title : ($s['title'] ?? null),
        ]);
        $this->cache->flush();
        $this->audit->log($adminId, 'snapshot.publish', 'registration_snapshot', $id, ['date' => $s['as_at_date'], 'total' => $s['total_registered']]);
    }

    public function withdraw(int $id, ?int $adminId, string $reason): void
    {
        $s = $this->snapshots->find($id) ?? throw new \DomainException('Snapshot not found.');
        if ($s['status'] !== 'published') {
            throw new \DomainException('Only a published snapshot can be withdrawn.');
        }
        $this->snapshots->update($id, ['snapshot_status_id' => $this->lookups->id('snapshot_statuses', 'withdrawn')]);
        $this->cache->flush();
        $this->audit->log($adminId, 'snapshot.withdraw', 'registration_snapshot', $id, ['reason' => $reason]);
    }

    /**
     * Delete a draft that was never published, with the files loaded for its date. Use it when a
     * file went in under the wrong date. Published and withdrawn snapshots stay: history is kept.
     */
    public function deleteDraft(int $id, ?int $adminId): void
    {
        $s = $this->snapshots->find($id) ?? throw new \DomainException('Snapshot not found.');
        if ($s['status'] !== 'draft' || $s['published_at'] !== null) {
            throw new \DomainException('Only a draft that was never published can be deleted.');
        }
        $files = $this->snapshots->deleteDraft($id, $s['as_at_date']);
        $this->audit->log($adminId, 'snapshot.delete_draft', 'registration_snapshot', $id,
            ['date' => $s['as_at_date'], 'total' => $s['total_registered'], 'files' => $files]);
    }
}
