<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Cache\CacheInterface;
use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Repositories\SnapshotRepository;
use App\Services\AuditLogger;
use App\Services\ImportService;

final class DashboardController extends AdminController
{
    public function __construct(View $view, Config $config, Session $session,
        private readonly SnapshotRepository $snapshots, private readonly ImportService $imports,
        private readonly AuditLogger $audit, private readonly Database $db, private readonly CacheInterface $cache)
    {
        parent::__construct($view, $config, $session);
    }

    public function index(Request $req): Response
    {
        return $this->render('admin/dashboard.html.twig', [
            'section' => 'dashboard',
            'snapshots' => array_slice($this->snapshots->all(), 0, 6),
            'imports' => $this->imports->recent(1, 6)['rows'],
            'audit' => $this->audit->page(1, 8)['rows'],
            'counts' => $this->db->one('SELECT (SELECT COUNT(*) FROM counties) AS counties, (SELECT COUNT(*) FROM constituencies) AS constituencies,
                (SELECT COUNT(*) FROM wards) AS wards, (SELECT COUNT(*) FROM admin_users WHERE is_active = 1) AS admins,
                (SELECT COUNT(*) FROM api_clients WHERE is_active = 1) AS api_clients'),
        ]);
    }

    public function clearCache(Request $req): Response
    {
        $this->cache->flush();
        $this->audit->log($this->adminId($req), 'cache.clear');
        return $this->redirect('', 'The public statistics cache was cleared.');
    }
}
