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

/** Administrators and their roles. */
final class UserController extends AdminController
{
    public function __construct(View $view, Config $config, Session $session,
        private readonly AdminRepository $admins, private readonly AuthService $auth)
    {
        parent::__construct($view, $config, $session);
    }

    public function index(Request $req): Response
    {
        return $this->render('admin/users/index.html.twig', ['section' => 'users', 'rows' => $this->admins->users()]);
    }

    public function create(Request $req): Response
    {
        return $this->render('admin/users/form.html.twig', ['section' => 'users', 'u' => null, 'roles' => $this->admins->roles(), 'user_roles' => []]);
    }

    public function store(Request $req): Response
    {
        try {
            $id = $this->auth->createUser($this->str($req, 'name', 120), $this->str($req, 'email', 190), (string) $req->input('password', ''),
                array_map('strval', $this->ids($req, 'roles')), $this->adminId($req));
        } catch (\DomainException $e) {
            return $this->redirect('users/new', null, $e->getMessage());
        }
        return $this->redirect("users/$id", 'Administrator created. Share the password with them privately.');
    }

    public function edit(Request $req): Response
    {
        $u = $this->admins->user((int) $req->param('id')) ?? throw HttpException::notFound('Administrator not found.');
        unset($u['password_hash']);
        return $this->render('admin/users/form.html.twig', ['section' => 'users', 'u' => $u, 'roles' => $this->admins->roles(),
            'user_roles' => array_map('intval', array_column($this->admins->rolesFor((int) $u['id']), 'id'))]);
    }

    public function update(Request $req): Response
    {
        $id = (int) $req->param('id');
        try {
            $this->auth->updateUser($id, $this->str($req, 'name', 120), (bool) $req->input('is_active'), $this->ids($req, 'roles'),
                (string) $req->input('password', ''), $this->adminId($req));
        } catch (\DomainException $e) {
            return $this->redirect("users/$id", null, $e->getMessage());
        }
        return $this->redirect("users/$id", 'Saved.');
    }
}
