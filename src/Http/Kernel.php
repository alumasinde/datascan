<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\View;
use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\ApiMiddleware;
use App\Http\Middleware\CanMiddleware;
use App\Http\Middleware\Middleware;

/**
 * Request -> route -> middleware -> controller -> response, with one place for errors and
 * security headers. Controllers are thin: they read the request, call a service, render.
 */
final class Kernel
{
    private const MIDDLEWARE = [
        'api' => ApiMiddleware::class,
        'admin' => AdminMiddleware::class,
        'can' => CanMiddleware::class,
    ];

    private ?Router $router = null;

    public function __construct(private readonly App $app)
    {
    }

    public function router(): Router
    {
        if ($this->router === null) {
            $factory = require $this->app->config->rootDir . '/config/routes.php';
            $this->router = $factory($this->app);
        }
        return $this->router;
    }

    public function handle(Request $req): Response
    {
        try {
            $match = $this->router()->match($req);
            if ($match === null) {
                throw HttpException::notFound('Page not found.');
            }
            [$route, $params] = $match;
            $req->params = $params;
            $res = $this->pipeline($route['middleware'], fn (Request $r) => $this->dispatch($route['handler'], $r))($req);
        } catch (HttpException $e) {
            $res = $this->error($req, $e->status, $e->getMessage(), $e->errorCode, $e->details);
            foreach ($e->headers as $k => $v) {
                $res->headers[$k] = $v;
            }
        } catch (\Throwable $e) {
            $this->log($e);
            $msg = $this->app->config->debug() ? $e::class . ': ' . $e->getMessage() : 'Something went wrong on our side.';
            $res = $this->error($req, 500, $msg, 'server_error');
        }
        if ($req->method === 'HEAD') {
            $res->body = '';
        }
        return $this->secure($req, $res);
    }

    /** @param list<string> $names */
    private function pipeline(array $names, \Closure $core): \Closure
    {
        $next = $core;
        foreach (array_reverse($names) as $name) {
            [$key, $arg] = array_pad(explode(':', $name, 2), 2, null);
            $class = self::MIDDLEWARE[$key] ?? throw new \LogicException("Unknown middleware $key");
            $next = function (Request $r) use ($class, $arg, $next): Response {
                /** @var Middleware $mw */
                $mw = $this->app->get($class);
                return $mw->handle($r, $next, $arg);
            };
        }
        return $next;
    }

    private function dispatch(mixed $handler, Request $req): Response
    {
        if (is_array($handler)) {
            [$class, $method] = $handler;
            return $this->app->get($class)->$method($req);
        }
        return $handler($req);
    }

    private function error(Request $req, int $status, string $message, string $code, array $details = []): Response
    {
        if ($req->isApi()) {
            $err = ['code' => $code, 'message' => $message];
            if ($details !== []) {
                $err['details'] = $details;
            }
            return Response::json(['error' => $err], $status);
        }
        try {
            // Only pages that went through AdminMiddleware get the admin error page; an unknown
            // address under the admin prefix looks like any other missing public page.
            $admin = ($req->attributes['admin_area'] ?? false) === true;
            $tpl = $admin ? 'admin/error.html.twig' : 'pages/error.html.twig';
            $html = $this->app->get(View::class)->render($tpl, ['status' => $status, 'message' => $message,
                'nav' => '', 'rs' => null, 'snapshots' => [], 'snapshot_query' => '', 'current_path' => $req->path,
                'canonical' => $this->app->config->appUrl() . $req->path, 'robots' => 'noindex, follow', 'is_htmx' => $req->isHtmx()]);
        } catch (\Throwable $e) {
            $this->log($e);
            $html = '<!doctype html><title>Error</title><p>' . htmlspecialchars($message) . '</p>';
        }
        $res = Response::html($html, $status);
        if ($status >= 400) {
            $res->headers['X-Robots-Tag'] = 'noindex';
        }
        return $res;
    }

    private function secure(Request $req, Response $res): Response
    {
        $embed = str_starts_with($req->path, '/embed/');
        $h = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
                . "img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; "
                . "form-action 'self'; frame-ancestors " . ($embed ? '*' : "'self'"),
        ];
        if (!$embed) {
            $h['X-Frame-Options'] = 'SAMEORIGIN';
        }
        if ($req->isSecure()) {
            $h['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        foreach ($h as $k => $v) {
            $res->headers[$k] ??= $v;
        }
        return $res;
    }

    private function log(\Throwable $e): void
    {
        $line = sprintf("[%s] %s: %s in %s:%d\n%s\n", date('c'), $e::class, $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString());
        @file_put_contents($this->app->config->storage('logs') . '/app-' . date('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
    }
}
