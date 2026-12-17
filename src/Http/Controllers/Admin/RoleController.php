<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Repositories\AdminRepository;
use App\Services\AuthService;

/** Roles are made by administrators from the list of permissions; nothing is hard-coded per role. */
final class RoleController extends AdminController
{
    public function __construct(View $view, Config $config, Session $session,
        private readonly AdminRepository $admins, private readonly AuthService $auth)
    {
        parent::__construct($view, $config, $session);
    }

    public function index(Request $req): Response
    {
        return $this->render('admin/roles/index.html.twig', ['section' => 'roles', 'rows' => $this->admins->roles()]);
    }

    public function create(Request $req): Response
    {
        return $this->form(null);
    }

    public function edit(Request $req): Response
    {
        return $this->form($this->admins->role((int) $req->param('id')) ?? throw HttpException::notFound('Role not found.'));
    }

    public function save(Request $req): Response
    {
        $id = $req->param('id') !== null ? (int) $req->param('id') : null;
        try {
            $id = $this->auth->saveRole($id, $this->str($req, 'name', 80), $this->str($req, 'description', 255) ?: null, $this->ids($req, 'permissions'), $this->adminId($req));
        } catch (\DomainException $e) {
            return $this->redirect($id ? "roles/$id" : 'roles/new', null, $e->getMessage());
        }
        return $this->redirect("roles/$id", 'Role saved.');
    }

    public function delete(Request $req): Response
    {
        $id = (int) $req->param('id');
        try {
            $this->auth->deleteRole($id, $this->adminId($req));
        } catch (\DomainException $e) {
            return $this->redirect("roles/$id", null, $e->getMessage());
        }
        return $this->redirect('roles', 'Role deleted.');
    }

    private function form(?array $role): Response
    {
        $groups = [];
        foreach ($this->admins->permissions() as $p) {
            $groups[$p['group_name']][] = $p;
        }
        return $this->render('admin/roles/form.html.twig', ['section' => 'roles', 'role' => $role, 'groups' => $groups,
            'granted' => $role ? $this->admins->rolePermissionIds((int) $role['id']) : []]);
    }
}
