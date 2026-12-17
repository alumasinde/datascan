<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\AuditLogger;

final class AuditController extends AdminController
{
    public function __construct(View $view, Config $config, Session $session, private readonly AuditLogger $audit)
    {
        parent::__construct($view, $config, $session);
    }

    public function index(Request $req): Response
    {
        $page = max(1, (int) $req->query('page', 1));
        $action = preg_replace('/[^a-z_.]/', '', (string) $req->query('action', '')) ?: null;
        $res = $this->audit->page($page, 50, $action);
        return $this->render('admin/audit.html.twig', ['section' => 'audit', 'rows' => $res['rows'], 'total' => $res['total'],
            'page' => $page, 'pages' => max(1, (int) ceil($res['total'] / 50)), 'action' => $action]);
    }
}
