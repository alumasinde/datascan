<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/** Administrators, roles and permissions (dynamic roles, granular permissions). */
final class AdminRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function userByEmail(string $email): ?array
    {
        return $this->db->one('SELECT * FROM admin_users WHERE email = ?', [mb_strtolower(trim($email))]);
    }

    public function user(int $id): ?array
    {
        return $this->db->one('SELECT * FROM admin_users WHERE id = ?', [$id]);
    }

    /** @return list<string> permission codes */
    public function permissionsFor(int $userId): array
    {
        return array_column($this->db->all('SELECT DISTINCT p.code FROM admin_user_roles ur
            JOIN role_permissions rp ON rp.role_id = ur.role_id JOIN permissions p ON p.id = rp.permission_id
            WHERE ur.admin_user_id = ? ORDER BY p.code', [$userId]), 'code');
    }

    /** @return list<array> */
    public function rolesFor(int $userId): array
    {
        return $this->db->all('SELECT r.id, r.name, r.slug FROM admin_user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.admin_user_id = ? ORDER BY r.name', [$userId]);
    }

    /** @return list<array> */
    public function users(): array
    {
        return $this->db->all("SELECT u.id, u.name, u.email, u.is_active, u.last_login_at, u.locked_until, u.created_at,
                GROUP_CONCAT(r.name ORDER BY r.name SEPARATOR ', ') AS roles
            FROM admin_users u LEFT JOIN admin_user_roles ur ON ur.admin_user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id
            GROUP BY u.id ORDER BY u.name");
    }

    /** @return list<array> */
    public function roles(): array
    {
        return $this->db->all('SELECT r.*, (SELECT COUNT(*) FROM admin_user_roles ur WHERE ur.role_id = r.id) AS user_count,
                (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) AS permission_count
            FROM roles r ORDER BY r.is_system DESC, r.name');
    }

    public function role(int $id): ?array
    {
        return $this->db->one('SELECT * FROM roles WHERE id = ?', [$id]);
    }

    /** @return list<int> */
    public function rolePermissionIds(int $roleId): array
    {
        return array_map('intval', array_column($this->db->all('SELECT permission_id FROM role_permissions WHERE role_id = ?', [$roleId]), 'permission_id'));
    }

    /** @return list<array> */
    public function permissions(): array
    {
        return $this->db->all('SELECT * FROM permissions ORDER BY group_name, code');
    }

    /** @param list<string> $slugsOrIds */
    public function roleIds(array $slugsOrIds): array
    {
        $ids = [];
        foreach ($slugsOrIds as $r) {
            $id = ctype_digit((string) $r) ? $this->db->value('SELECT id FROM roles WHERE id = ?', [(int) $r])
                : $this->db->value('SELECT id FROM roles WHERE slug = ?', [$r]);
            if ($id === null) {
                throw new \DomainException("Unknown role '$r'.");
            }
            $ids[] = (int) $id;
        }
        return array_values(array_unique($ids));
    }

    public function setUserRoles(int $userId, array $roleIds): void
    {
        $this->db->run('DELETE FROM admin_user_roles WHERE admin_user_id = ?', [$userId]);
        foreach ($roleIds as $rid) {
            $this->db->run('INSERT INTO admin_user_roles (admin_user_id, role_id) VALUES (?, ?)', [$userId, (int) $rid]);
        }
    }

    public function setRolePermissions(int $roleId, array $permissionIds): void
    {
        $this->db->run('DELETE FROM role_permissions WHERE role_id = ?', [$roleId]);
        foreach (array_unique(array_map('intval', $permissionIds)) as $pid) {
            $this->db->run('INSERT INTO role_permissions (role_id, permission_id) SELECT ?, id FROM permissions WHERE id = ?', [$roleId, $pid]);
        }
    }

    /** Number of active users that would still hold a permission if $exceptUserId lost it. */
    public function activeHoldersOf(string $permission, ?int $exceptUserId = null): int
    {
        return (int) $this->db->value('SELECT COUNT(DISTINCT u.id) FROM admin_users u
            JOIN admin_user_roles ur ON ur.admin_user_id = u.id JOIN role_permissions rp ON rp.role_id = ur.role_id
            JOIN permissions p ON p.id = rp.permission_id
            WHERE p.code = ? AND u.is_active = 1 AND u.id <> ?', [$permission, $exceptUserId ?? 0]);
    }
}
