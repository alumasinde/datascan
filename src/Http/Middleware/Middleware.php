<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Request;
use App\Core\Response;

/** A step around a route handler. $arg is the part after ":" in the route ("can:imports.upload"). */
interface Middleware
{
    public function handle(Request $req, \Closure $next, ?string $arg = null): Response;
}
