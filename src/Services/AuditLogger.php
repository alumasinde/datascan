<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Request;

/** Append-only audit trail of administrative actions. */
final class AuditLogger
{
    private ?Request $request = null;

    public function __construct(private readonly Database $db)
    {
    }

    public function setRequest(Request $req): void
    {
        $this->request = $req;
    }

    public function log(?int $adminId, string $action, ?string $entityType = null, string|int|null $entityId = null, array $details = []): void
    {
        $this->db->insert('audit_logs', [
            'admin_user_id' => $adminId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId === null ? null : (string) $entityId,
            'details' => $details === [] ? null : json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'ip_address' => $this->request?->ip() ?? (PHP_SAPI === 'cli' ? 'cli' : null),
            'user_agent' => $this->request?->userAgent(),
        ]);
    }

    /** @return array{rows:list<array>,total:int} */
    public function page(int $page, int $perPage, ?string $action = null, ?int $userId = null): array
    {
        $where = [];
        $args = [];
        if ($action) {
            $where[] = 'a.action LIKE ?';
            $args[] = $action . '%';
        }
        if ($userId) {
            $where[] = 'a.admin_user_id = ?';
            $args[] = $userId;
        }
        $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $total = (int) $this->db->value("SELECT COUNT(*) FROM audit_logs a $w", $args);
        $rows = $this->db->all("SELECT a.*, u.name AS user_name, u.email AS user_email FROM audit_logs a
            LEFT JOIN admin_users u ON u.id = a.admin_user_id $w ORDER BY a.id DESC LIMIT " . (int) $perPage . ' OFFSET ' . (int) (($page - 1) * $perPage), $args);
        return ['rows' => $rows, 'total' => $total];
    }
}
