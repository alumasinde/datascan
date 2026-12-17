<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\AuditLogger;

/**
 * API keys for partners who need a higher rate limit. The API works without a key; a key only
 * raises the limit. The full key is shown once and only its SHA-256 hash is stored.
 */
final class ApiClientController extends AdminController
{
    public function __construct(View $view, Config $config, Session $session, private readonly Database $db, private readonly AuditLogger $audit)
    {
        parent::__construct($view, $config, $session);
    }

    public function index(Request $req): Response
    {
        $new = $this->session->get('new_api_key');
        $this->session->forget('new_api_key');
        return $this->render('admin/api-clients.html.twig', ['section' => 'api', 'new_key' => $new,
            'rows' => $this->db->all('SELECT c.*, u.name AS creator FROM api_clients c LEFT JOIN admin_users u ON u.id = c.created_by ORDER BY c.is_active DESC, c.name'),
            'default_limit' => $this->config->int('API_RATE_LIMIT_PER_MINUTE', 60)]);
    }

    public function store(Request $req): Response
    {
        $name = $this->str($req, 'name', 120);
        $rpm = (int) $req->input('requests_per_minute', 300);
        if ($name === '' || $rpm < 1 || $rpm > 10000) {
            return $this->redirect('api-clients', null, 'Give the client a name and a limit between 1 and 10,000 requests a minute.');
        }
        $key = 'kve_' . bin2hex(random_bytes(24));
        $id = $this->db->insert('api_clients', ['name' => $name, 'key_prefix' => substr($key, 0, 8), 'key_hash' => hash('sha256', $key),
            'requests_per_minute' => $rpm, 'created_by' => $this->adminId($req)]);
        $this->audit->log($this->adminId($req), 'api_client.create', 'api_client', $id, ['name' => $name, 'rpm' => $rpm]);
        $this->session->set('new_api_key', ['name' => $name, 'key' => $key]);
        return $this->redirect('api-clients', 'Key created. Copy it now; it will not be shown again.');
    }

    public function toggle(Request $req): Response
    {
        $id = (int) $req->param('id');
        $row = $this->db->one('SELECT id, name, is_active FROM api_clients WHERE id = ?', [$id]);
        if (!$row) {
            return $this->redirect('api-clients', null, 'API client not found.');
        }
        $active = (int) $row['is_active'] ? 0 : 1;
        $this->db->run('UPDATE api_clients SET is_active = ? WHERE id = ?', [$active, $id]);
        $this->audit->log($this->adminId($req), $active ? 'api_client.enable' : 'api_client.revoke', 'api_client', $id, ['name' => $row['name']]);
        return $this->redirect('api-clients', $active ? 'Key turned back on.' : 'Key revoked.');
    }
}
