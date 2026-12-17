<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Http\Controllers\Admin\ImportController;
use App\Services\AuditLogger;
use App\Services\AuthService;
use App\Services\ImportService;

/**
 * Every admin route: starts the admin session, checks CSRF on writes, and (unless $arg is
 * "guest") requires a signed-in administrator. Admin pages are never cached or indexed.
 */
final class AdminMiddleware implements Middleware
{
    public function __construct(
        private readonly Config $config,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly AuthService $auth,
        private readonly AuditLogger $audit,
        private readonly View $view,
    ) {
    }

    public function handle(Request $req, \Closure $next, ?string $arg = null): Response
    {
        $req->attributes['admin_area'] = true;
        $this->session->start($req);
        $this->audit->setRequest($req);
        // A post bigger than post_max_size arrives empty, token and all. Say what really happened.
        if ($req->method === 'POST' && $_POST === [] && $_FILES === []
            && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > ImportService::uploadLimit()) {
            return $this->noStore(Response::html($this->view->render('admin/error.html.twig', [
                'status' => 413, 'message' => ImportController::tooBig(),
            ]), 413));
        }
        if (!in_array($req->method, ['GET', 'HEAD'], true) && !$this->csrf->check($req)) {
            if ($arg !== 'guest' && $this->auth->user($req) === null) {
                // The session ended (timeout, sign-out elsewhere): send them to sign in again.
                return $this->noStore(Response::redirect('/' . $this->config->adminLoginPath(), 303));
            }
            $res = Response::html($this->view->render('admin/error.html.twig', [
                'status' => 419, 'message' => 'This form expired. Go back, reload the page and try again.',
            ]), 419);
            return $this->noStore($res);
        }
        $user = $this->auth->user($req);
        $this->view->addGlobal('csrf_token', $this->csrf->token());
        $this->view->addGlobal('admin', $user);
        $this->view->addGlobal('flash', $this->session->takeFlash());
        if ($arg !== 'guest' && $user === null) {
            if ($req->isHtmx()) {
                return $this->noStore((new Response('', 401))->withHeader('HX-Redirect', '/' . $this->config->adminLoginPath()));
            }
            return $this->noStore(Response::redirect('/' . $this->config->adminLoginPath()));
        }
        $req->attributes['admin'] = $user;
        return $this->noStore($next($req));
    }

    private function noStore(Response $res): Response
    {
        return $res->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
