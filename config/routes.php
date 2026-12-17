<?php

declare(strict_types=1);

use App\Core\App;
use App\Core\Router;
use App\Http\Controllers\Api\V1\ApiController;

/**
 * All routes. Admin routes live only under the prefix derived from ADMIN_PATH in .env;
 * nothing is registered at /admin.
 */
return function (App $app): Router {
    $r = new Router();

    // ---- public JSON API, version 1 ----
    $r->group('api/v1', ['api'], function (Router $r) {
        $r->get('', [ApiController::class, 'index']);
        $r->get('overview', [ApiController::class, 'overview']);
        $r->get('snapshots', [ApiController::class, 'snapshots']);
        $r->get('snapshots/{id:[0-9-]+}', [ApiController::class, 'snapshot']);
        $r->get('counties', [ApiController::class, 'counties']);
        $r->get('counties/{id:[a-z0-9-]+}', [ApiController::class, 'county']);
        $r->get('constituencies', [ApiController::class, 'constituencies']);
        $r->get('constituencies/{id:[a-z0-9-]+}', [ApiController::class, 'constituency']);
        $r->get('wards', [ApiController::class, 'wards']);
        $r->get('wards/{id:[a-z0-9-]+}', [ApiController::class, 'ward']);
        $r->get('rankings', [ApiController::class, 'rankings']);
        $r->get('comparisons', [ApiController::class, 'comparisons']);
        $r->get('trends', [ApiController::class, 'trends']);
        $r->get('trends/growth', [ApiController::class, 'growth']);
        $r->get('map', [ApiController::class, 'map']);
        $r->get('search', [ApiController::class, 'search']);
        $r->get('exports/csv', [ApiController::class, 'csv']);
    });

    return $r;
};
