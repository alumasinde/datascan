<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Config;
use App\Core\Csrf;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\AuthService;

/** Sign-in at the path set by ADMIN_PATH, and sign-out. */
final class AuthController extends AdminController
{
    public function __construct(View $view, Config $config, Session $session,
        private readonly AuthService $auth, private readonly Csrf $csrf, private readonly RateLimiter $limiter)
    {
        parent::__construct($view, $config, $session);
    }

    public function show(Request $req): Response
    {
        if ($req->attributes['admin'] ?? $this->auth->user($req)) {
            return Response::redirect($this->url(), 303);
        }
        return $this->render('admin/login.html.twig', ['email' => '', 'error' => null]);
    }

    public function login(Request $req): Response
    {
        $email = $this->str($req, 'email', 190);
        // A cheap first gate before the database-backed lockout in AuthService.
        $rl = $this->limiter->hit('login:' . $req->ip(), 30, 300);
        if (!$rl['allowed']) {
            return $this->render('admin/login.html.twig', ['email' => $email, 'error' => 'Too many sign-in attempts. Wait a few minutes and try again.'], 429);
        }
        $res = $this->auth->attempt($email, (string) $req->input('password', ''), $req);
        if (!$res['ok']) {
            return $this->render('admin/login.html.twig', ['email' => $email, 'error' => $res['message']], 422);
        }
        $this->csrf->rotate();
        return Response::redirect($this->url(), 303);
    }

    public function logout(Request $req): Response
    {
        $this->auth->logout($req);
        return Response::redirect('/' . $this->config->adminLoginPath(), 303);
    }
}
