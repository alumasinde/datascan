<?php

declare(strict_types=1);

use App\Core\App;
use App\Core\Router;
use App\Http\Controllers\Admin\ApiClientController;
use App\Http\Controllers\Admin\AreaController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ImportController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SnapshotController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Controllers\Web\EmbedController;
use App\Http\Controllers\Web\PageController;
use App\Http\Controllers\Web\SeoController;
use App\Http\Controllers\Web\ShareController;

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
        $r->get('wards/{id:[a-z0-9-]+}/polling-stations', [ApiController::class, 'wardStations']);
        $r->get('rankings', [ApiController::class, 'rankings']);
        $r->get('comparisons', [ApiController::class, 'comparisons']);
        $r->get('trends', [ApiController::class, 'trends']);
        $r->get('trends/growth', [ApiController::class, 'growth']);
        $r->get('map', [ApiController::class, 'map']);
        $r->get('search', [ApiController::class, 'search']);
        $r->get('exports/csv', [ApiController::class, 'csv']);
    });

    // ---- public site ----
    $slug = '[a-z0-9-]+';
    $r->get('/', [PageController::class, 'home']);
    $r->get('explore', [PageController::class, 'explore']);
    $r->get('counties', [PageController::class, 'counties']);
    $r->get("counties/{county:$slug}", [PageController::class, 'county']);
    $r->get("counties/{county:$slug}/constituencies/{constituency:$slug}", [PageController::class, 'constituency']);
    $r->get("counties/{county:$slug}/wards/{ward:$slug}", [PageController::class, 'ward']);
    $r->get('rankings', [PageController::class, 'rankings']);
    $r->get('compare', [PageController::class, 'compare']);
    $r->get('trends', [PageController::class, 'trends']);
    $r->get('search', [PageController::class, 'search']);
    $r->get('share', [ShareController::class, 'index']);
    $r->get('share/preview', [ShareController::class, 'preview']);
    $r->get('developers', [PageController::class, 'developers']);
    $r->get('about', [PageController::class, 'about']);
    $r->get('help', [PageController::class, 'help']);
    $r->get('partials/area-panel', [PageController::class, 'areaPanel']);
    $r->get('embed/{level:national|county|constituency|ward}/{code:[0-9A-Za-z]+}', [EmbedController::class, 'area']);
    $r->get('sitemap.xml', [SeoController::class, 'sitemap']);
    $r->get('robots.txt', [SeoController::class, 'robots']);

    // ---- administration: only under the path configured in .env ----
    $login = $app->config->adminLoginPath();
    $r->get($login, [AuthController::class, 'show'], ['admin:guest']);
    $r->post($login, [AuthController::class, 'login'], ['admin:guest']);
    $r->group($app->config->adminPrefix(), ['admin'], function (Router $r) {
        $r->get('', [DashboardController::class, 'index'], ['can:dashboard.view']);
        $r->post('logout', [AuthController::class, 'logout']);
        $r->post('cache/clear', [DashboardController::class, 'clearCache'], ['can:cache.clear']);

        $r->get('imports', [ImportController::class, 'index'], ['can:imports.view']);
        $r->post('imports', [ImportController::class, 'upload'], ['can:imports.upload']);
        $r->get('imports/{id:[0-9]+}', [ImportController::class, 'show'], ['can:imports.view']);
        $r->post('imports/{id:[0-9]+}/confirm', [ImportController::class, 'confirm'], ['can:imports.confirm']);
        $r->post('imports/{id:[0-9]+}/discard', [ImportController::class, 'discard'], ['can:imports.upload']);

        $r->get('snapshots', [SnapshotController::class, 'index'], ['can:snapshots.view']);
        $r->get('snapshots/{id:[0-9]+}', [SnapshotController::class, 'show'], ['can:snapshots.view']);
        $r->post('snapshots/{id:[0-9]+}/rebuild', [SnapshotController::class, 'rebuild'], ['can:snapshots.rebuild']);
        $r->post('snapshots/{id:[0-9]+}/resolve', [SnapshotController::class, 'resolve'], ['can:snapshots.resolve_exceptions']);
        $r->post('snapshots/{id:[0-9]+}/publish', [SnapshotController::class, 'publish'], ['can:snapshots.publish']);
        $r->post('snapshots/{id:[0-9]+}/withdraw', [SnapshotController::class, 'withdraw'], ['can:snapshots.withdraw']);
        $r->post('snapshots/{id:[0-9]+}/delete', [SnapshotController::class, 'deleteDraft'], ['can:snapshots.delete_draft']);

        $r->get('areas', [AreaController::class, 'index'], ['can:areas.edit']);
        $r->post('areas/{level:county|constituency|ward}/{code:[0-9]+}', [AreaController::class, 'update'], ['can:areas.edit']);

        $r->get('users', [UserController::class, 'index'], ['can:users.view']);
        $r->get('users/new', [UserController::class, 'create'], ['can:users.manage']);
        $r->post('users', [UserController::class, 'store'], ['can:users.manage']);
        $r->get('users/{id:[0-9]+}', [UserController::class, 'edit'], ['can:users.view']);
        $r->post('users/{id:[0-9]+}', [UserController::class, 'update'], ['can:users.manage']);

        $r->get('roles', [RoleController::class, 'index'], ['can:roles.manage']);
        $r->get('roles/new', [RoleController::class, 'create'], ['can:roles.manage']);
        $r->post('roles', [RoleController::class, 'save'], ['can:roles.manage']);
        $r->get('roles/{id:[0-9]+}', [RoleController::class, 'edit'], ['can:roles.manage']);
        $r->post('roles/{id:[0-9]+}', [RoleController::class, 'save'], ['can:roles.manage']);
        $r->post('roles/{id:[0-9]+}/delete', [RoleController::class, 'delete'], ['can:roles.manage']);

        $r->get('audit', [AuditController::class, 'index'], ['can:audit.view']);
        $r->get('api-clients', [ApiClientController::class, 'index'], ['can:api_clients.manage']);
        $r->post('api-clients', [ApiClientController::class, 'store'], ['can:api_clients.manage']);
        $r->post('api-clients/{id:[0-9]+}/toggle', [ApiClientController::class, 'toggle'], ['can:api_clients.manage']);
    });

    return $r;
};
