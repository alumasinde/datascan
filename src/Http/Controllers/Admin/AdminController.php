<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;

/** Shared plumbing for admin pages. AdminMiddleware has already checked the session and CSRF. */
abstract class AdminController
{
    public function __construct(
        protected readonly View $view,
        protected readonly Config $config,
        protected readonly Session $session,
    ) {
    }

    protected function render(string $template, array $data = [], int $status = 200): Response
    {
        return Response::html($this->view->render($template, $data + ['section' => '']), $status);
    }

    /** Admin URL from a path relative to the admin prefix. */
    protected function url(string $path = ''): string
    {
        return '/' . $this->config->adminPrefix() . ($path === '' ? '' : '/' . ltrim($path, '/'));
    }

    protected function redirect(string $path, ?string $ok = null, ?string $error = null): Response
    {
        if ($ok !== null) {
            $this->session->flash('ok', $ok);
        }
        if ($error !== null) {
            $this->session->flash('error', $error);
        }
        return Response::redirect($this->url($path), 303);
    }

    protected function adminId(Request $req): int
    {
        return (int) $req->attributes['admin']['id'];
    }

    protected function str(Request $req, string $key, int $max = 500): string
    {
        return mb_substr(trim((string) $req->input($key, '')), 0, $max);
    }

    /** @return list<int> */
    protected function ids(Request $req, string $key): array
    {
        $v = $req->input($key, []);
        return array_values(array_unique(array_map('intval', array_filter(is_array($v) ? $v : [], fn ($x) => is_scalar($x) && ctype_digit((string) $x)))));
    }
}
