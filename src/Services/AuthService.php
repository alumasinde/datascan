<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Session;
use App\Repositories\AdminRepository;
use App\Support\Str;

/**
 * Administrator authentication. Public visitors never log in.
 *  - password_hash()/password_verify(), rehash when the algorithm changes
 *  - per-account lockout after LOGIN_MAX_ATTEMPTS failures, per-IP throttle on top
 *  - same response and similar timing whether or not the email exists
 *  - session id regenerated on login, idle and absolute timeouts, bound to the user agent
 */
final class AuthService
{
    private ?array $current = null;
    private bool $resolved = false;

    public function __construct(
        private readonly Database $db,
        private readonly AdminRepository $admins,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AuditLogger $audit,
    ) {
    }

    /** @return array{ok:bool,message:string} */
    public function attempt(string $email, string $password, Request $req): array
    {
        $email = mb_strtolower(trim($email));
        $ip = $req->ip();
        $generic = 'Email or password is incorrect.';
        $window = $this->config->int('LOGIN_LOCKOUT_MINUTES', 15);

        $ipFailures = (int) $this->db->value('SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND succeeded = 0 AND created_at > (UTC_TIMESTAMP() - INTERVAL ? MINUTE)', [$ip, $window]);
        if ($ipFailures >= $this->config->int('LOGIN_MAX_ATTEMPTS_PER_IP', 20)) {
            $this->recordAttempt($email, $ip, false);
            return ['ok' => false, 'message' => "Too many failed sign-ins from this network. Try again in $window minutes."];
        }

        $user = $this->admins->userByEmail($email);
        // Verify against a dummy hash when the user does not exist, so timing does not reveal it.
        $hash = $user['password_hash'] ?? '$2y$10$5/U5ah2yyOShgHMD9lIzOOGnEgWeL9aTiaKxlDPp802GbnCBJ7ozu';
        $valid = password_verify($password, $hash);

        if ($user && $user['locked_until'] !== null && strtotime($user['locked_until'] . ' UTC') > time()) {
            $this->recordAttempt($email, $ip, false);
            return ['ok' => false, 'message' => 'This account is temporarily locked after repeated failed sign-ins. Try again later.'];
        }
        if (!$user || !$valid || !(int) $user['is_active']) {
            $this->recordAttempt($email, $ip, false);
            if ($user) {
                $fails = (int) $user['failed_login_count'] + 1;
                $lock = $fails >= $this->config->int('LOGIN_MAX_ATTEMPTS', 5) ? gmdate('Y-m-d H:i:s', time() + $window * 60) : null;
                $this->db->run('UPDATE admin_users SET failed_login_count = ?, locked_until = ? WHERE id = ?', [$lock ? 0 : $fails, $lock, $user['id']]);
                if ($lock) {
                    $this->audit->log((int) $user['id'], 'auth.locked', 'admin_user', $user['id'], ['ip' => $ip]);
                }
            }
            return ['ok' => false, 'message' => $generic];
        }

        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->db->run('UPDATE admin_users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        $this->db->run('UPDATE admin_users SET failed_login_count = 0, locked_until = NULL, last_login_at = UTC_TIMESTAMP(), last_login_ip = ? WHERE id = ?', [$ip, $user['id']]);
        $this->recordAttempt($email, $ip, true);

        $this->session->regenerate();
        $this->session->set('admin_id', (int) $user['id']);
        $this->session->set('admin_login_at', time());
        $this->session->set('admin_seen_at', time());
        $this->session->set('admin_ua', hash('sha256', $req->userAgent()));
        $this->session->forget('_csrf');
        $this->current = null;
        $this->resolved = false;
        $this->audit->log((int) $user['id'], 'auth.login', 'admin_user', $user['id']);
        return ['ok' => true, 'message' => 'Signed in.'];
    }

    /** The signed-in administrator with roles and permissions, or null. */
    public function user(Request $req): ?array
    {
        if ($this->resolved) {
            return $this->current;
        }
        $this->resolved = true;
        $id = $this->session->get('admin_id');
        if (!$id) {
            return null;
        }
        $idle = $this->config->int('SESSION_IDLE_MINUTES', 30) * 60;
        $absolute = $this->config->int('SESSION_MAX_HOURS', 8) * 3600;
        $now = time();
        if ($now - (int) $this->session->get('admin_seen_at', 0) > $idle
            || $now - (int) $this->session->get('admin_login_at', 0) > $absolute
            || !hash_equals((string) $this->session->get('admin_ua', ''), hash('sha256', $req->userAgent()))) {
            $this->session->destroy();
            return null;
        }
        $u = $this->admins->user((int) $id);
        if (!$u || !(int) $u['is_active']) {
            $this->session->destroy();
            return null;
        }
        $this->session->set('admin_seen_at', $now);
        unset($u['password_hash']);
        $u['permissions'] = $this->admins->permissionsFor((int) $u['id']);
        $u['roles'] = $this->admins->rolesFor((int) $u['id']);
        return $this->current = $u;
    }

    public static function can(?array $user, string $permission): bool
    {
        return $user !== null && in_array($permission, $user['permissions'] ?? [], true);
    }

    public function logout(Request $req): void
    {
        $u = $this->user($req);
        if ($u) {
            $this->audit->log((int) $u['id'], 'auth.logout', 'admin_user', $u['id']);
        }
        $this->session->destroy();
        $this->current = null;
        $this->resolved = false;
    }

    public function createUser(string $name, string $email, string $password, array $roles, ?int $byAdmin): int
    {
        $email = mb_strtolower(trim($email));
        $name = trim($name);
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('Enter a name and a valid email address.');
        }
        self::checkPassword($password);
        if ($this->admins->userByEmail($email)) {
            throw new \DomainException('An administrator with that email already exists.');
        }
        $roleIds = $this->admins->roleIds($roles);
        return $this->db->transaction(function () use ($name, $email, $password, $roleIds, $byAdmin) {
            $id = $this->db->insert('admin_users', [
                'name' => mb_substr($name, 0, 120), 'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'password_changed_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->admins->setUserRoles($id, $roleIds);
            $this->audit->log($byAdmin, 'user.create', 'admin_user', $id, ['email' => $email, 'roles' => $roleIds]);
            return $id;
        });
    }

    public function updateUser(int $id, string $name, bool $active, array $roleIds, ?string $newPassword, int $byAdmin): void
    {
        $u = $this->admins->user($id) ?? throw new \DomainException('Administrator not found.');
        $roleIds = $this->admins->roleIds(array_map('strval', $roleIds));
        if ($id === $byAdmin && !$active) {
            throw new \DomainException('You cannot deactivate your own account.');
        }
        $this->db->transaction(function () use ($id, $name, $active, $roleIds, $newPassword, $byAdmin, $u) {
            $this->db->run('UPDATE admin_users SET name = ?, is_active = ? WHERE id = ?', [mb_substr(trim($name), 0, 120), (int) $active, $id]);
            $this->admins->setUserRoles($id, $roleIds);
            if ($newPassword !== null && $newPassword !== '') {
                self::checkPassword($newPassword);
                $this->db->run('UPDATE admin_users SET password_hash = ?, password_changed_at = UTC_TIMESTAMP(), failed_login_count = 0, locked_until = NULL WHERE id = ?',
                    [password_hash($newPassword, PASSWORD_DEFAULT), $id]);
            }
            // Someone must always be able to manage roles and administrators.
            if ($this->admins->activeHoldersOf('roles.manage') === 0 || $this->admins->activeHoldersOf('users.manage') === 0) {
                throw new \DomainException('At least one active administrator must keep the permissions to manage roles and administrators.');
            }
            $this->audit->log($byAdmin, 'user.update', 'admin_user', $id, ['active' => $active, 'roles' => $roleIds,
                'password_changed' => $newPassword !== null && $newPassword !== '', 'email' => $u['email']]);
        });
    }

    public function saveRole(?int $id, string $name, ?string $description, array $permissionIds, int $byAdmin): int
    {
        $name = trim($name);
        if ($name === '') {
            throw new \DomainException('Give the role a name.');
        }
        return $this->db->transaction(function () use ($id, $name, $description, $permissionIds, $byAdmin) {
            if ($id === null) {
                $slug = Str::slug($name);
                if ($this->db->value('SELECT 1 FROM roles WHERE slug = ?', [$slug])) {
                    throw new \DomainException('A role with that name already exists.');
                }
                $id = $this->db->insert('roles', ['name' => mb_substr($name, 0, 80), 'slug' => $slug, 'description' => $description]);
                $action = 'role.create';
            } else {
                $role = $this->admins->role($id) ?? throw new \DomainException('Role not found.');
                if ((int) $role['is_system'] === 1) {
                    // The super administrator role always keeps every permission.
                    $permissionIds = array_column($this->admins->permissions(), 'id');
                }
                $this->db->run('UPDATE roles SET name = ?, description = ? WHERE id = ?', [mb_substr($name, 0, 80), $description, $id]);
                $action = 'role.update';
            }
            $this->admins->setRolePermissions($id, $permissionIds);
            if ($this->admins->activeHoldersOf('roles.manage') === 0) {
                throw new \DomainException('At least one active administrator must keep the permission to manage roles.');
            }
            $this->audit->log($byAdmin, $action, 'role', $id, ['name' => $name, 'permissions' => array_map('intval', $permissionIds)]);
            return $id;
        });
    }

    public function deleteRole(int $id, int $byAdmin): void
    {
        $role = $this->admins->role($id) ?? throw new \DomainException('Role not found.');
        if ((int) $role['is_system'] === 1) {
            throw new \DomainException('System roles cannot be deleted.');
        }
        if ((int) $this->db->value('SELECT COUNT(*) FROM admin_user_roles WHERE role_id = ?', [$id]) > 0) {
            throw new \DomainException('Remove this role from every administrator before deleting it.');
        }
        $this->db->run('DELETE FROM roles WHERE id = ?', [$id]);
        $this->audit->log($byAdmin, 'role.delete', 'role', $id, ['name' => $role['name']]);
    }

    public static function checkPassword(string $password): void
    {
        if (mb_strlen($password) < 12) {
            throw new \DomainException('Passwords must be at least 12 characters.');
        }
        if (strlen($password) > 4096) {
            throw new \DomainException('That password is too long.');
        }
    }

    private function recordAttempt(string $email, string $ip, bool $ok): void
    {
        $this->db->insert('login_attempts', ['email' => mb_substr($email, 0, 190), 'ip_address' => mb_substr($ip, 0, 45), 'succeeded' => (int) $ok]);
    }
}
