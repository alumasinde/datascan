<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\AuthService;

/** "can:permission.code" — the signed-in administrator must hold that permission. */
final class CanMiddleware implements Middleware
{
    public function handle(Request $req, \Closure $next, ?string $arg = null): Response
    {
        if ($arg === null || !AuthService::can($req->attributes['admin'] ?? null, $arg)) {
            throw HttpException::forbidden();
        }
        return $next($req);
    }
}
