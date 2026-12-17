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
use App\Repositories\AreaRepository;
use App\Services\AuditLogger;

/**
 * Display names for areas. IEBC names are kept as imported; the display name is how the site
 * writes them (for example "Nairobi City" for "NAIROBI CITY"). URL slugs never change.
 */
final class AreaController extends AdminController
{
    private const TABLES = ['county' => 'counties', 'constituency' => 'constituencies', 'ward' => 'wards'];

    public function __construct(View $view, Config $config, Session $session, private readonly AreaRepository $areas,
        private readonly Database $db, private readonly AuditLogger $audit, private readonly CacheInterface $cache)
    {
        parent::__construct($view, $config, $session);
    }

    public function index(Request $req): Response
    {
        $q = mb_substr(trim((string) $req->query('q', '')), 0, 60);
        $rows = [];
        if (mb_strlen($q) >= 2) {
            foreach ($this->areas->search($q, 50) as $r) {
                $t = self::TABLES[$r['level']];
                $digits = $r['level'] === 'ward' ? 4 : 3;
                $rows[] = $r + ['official' => $this->db->value("SELECT name FROM $t WHERE iebc_code = ?", [str_pad((string) $r['id'], $digits, '0', STR_PAD_LEFT)])];
            }
        }
        return $this->render('admin/areas.html.twig', ['section' => 'areas', 'q' => $q, 'rows' => $rows]);
    }

    public function update(Request $req): Response
    {
        $level = (string) $req->param('level');
        $code = (string) $req->param('code');
        $name = preg_replace('/\s+/', ' ', $this->str($req, 'display_name', 120));
        $back = 'areas?q=' . rawurlencode((string) $req->input('q', ''));
        if (!isset(self::TABLES[$level]) || $name === '' || preg_match('/[<>]/', $name)) {
            return $this->redirect($back, null, 'Enter a display name without < or >.');
        }
        $t = self::TABLES[$level];
        $old = $this->db->value("SELECT display_name FROM $t WHERE iebc_code = ?", [$code]);
        if ($old === null) {
            return $this->redirect($back, null, 'Area not found.');
        }
        $this->db->run("UPDATE $t SET display_name = ? WHERE iebc_code = ?", [$name, $code]);
        $this->cache->flush();
        $this->audit->log($this->adminId($req), 'area.rename', $level, $code, ['from' => $old, 'to' => $name]);
        return $this->redirect($back, "Saved. The address of the page stays the same.");
    }
}
