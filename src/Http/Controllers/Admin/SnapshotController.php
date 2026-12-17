<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Repositories\SnapshotRepository;
use App\Services\SnapshotService;
use App\Services\StatsService;

/** Review, rebuild, accept exceptions on, publish and withdraw registration snapshots. */
final class SnapshotController extends AdminController
{
    public function __construct(View $view, Config $config, Session $session,
        private readonly SnapshotRepository $snapshots, private readonly SnapshotService $service, private readonly StatsService $stats)
    {
        parent::__construct($view, $config, $session);
    }

    public function index(Request $req): Response
    {
        return $this->render('admin/snapshots/index.html.twig', ['section' => 'snapshots', 'rows' => $this->snapshots->all()]);
    }

    public function show(Request $req): Response
    {
        $s = $this->snapshots->find((int) $req->param('id')) ?? throw HttpException::notFound('Snapshot not found.');
        return $this->render('admin/snapshots/show.html.twig', [
            'section' => 'snapshots', 's' => $s, 'meta' => $this->stats->snapshotMeta($s, true),
            'discrepancies' => $this->snapshots->discrepancies($s['as_at_date']),
        ]);
    }

    public function rebuild(Request $req): Response
    {
        return $this->act($req, fn (int $id, int $by) => $this->service->rebuild($id, $by), 'Statistics rebuilt and checks run again.');
    }

    public function resolve(Request $req): Response
    {
        $note = $this->str($req, 'note', 2000);
        return $this->act($req, fn (int $id, int $by) => $this->service->resolveExceptions($id, $by, $note), 'Exceptions accepted with your note. The snapshot can now be published.');
    }

    public function publish(Request $req): Response
    {
        if (!$req->input('confirm')) {
            return $this->redirect('snapshots/' . (int) $req->param('id'), null, 'Tick the box to confirm you have checked the figures.');
        }
        $title = $this->str($req, 'title', 200);
        return $this->act($req, fn (int $id, int $by) => $this->service->publish($id, $by, $title !== '' ? $title : null), 'Published. The public site now shows this snapshot.');
    }

    public function withdraw(Request $req): Response
    {
        $reason = $this->str($req, 'reason', 500);
        if (mb_strlen($reason) < 5) {
            return $this->redirect('snapshots/' . (int) $req->param('id'), null, 'Give a reason for withdrawing this snapshot.');
        }
        return $this->act($req, fn (int $id, int $by) => $this->service->withdraw($id, $by, $reason), 'Withdrawn. It no longer appears on the public site.');
    }

    /** Delete a draft that was never published, for example one imported with the wrong date. The date must be typed to confirm. */
    public function deleteDraft(Request $req): Response
    {
        $id = (int) $req->param('id');
        $s = $this->snapshots->find($id) ?? throw HttpException::notFound('Snapshot not found.');
        if (trim((string) $req->input('confirm_date')) !== $s['as_at_date']) {
            return $this->redirect("snapshots/$id", null, 'Type the snapshot date (' . $s['as_at_date'] . ') to confirm the delete.');
        }
        try {
            $this->service->deleteDraft($id, $this->adminId($req));
        } catch (\DomainException $e) {
            return $this->redirect("snapshots/$id", null, $e->getMessage());
        }
        return $this->redirect('snapshots', 'Draft for ' . $s['as_at_date'] . ' deleted, with all of its imported figures.');
    }

    private function act(Request $req, callable $fn, string $ok): Response
    {
        $id = (int) $req->param('id');
        try {
            $fn($id, $this->adminId($req));
        } catch (\DomainException $e) {
            return $this->redirect("snapshots/$id", null, $e->getMessage());
        }
        return $this->redirect("snapshots/$id", $ok);
    }
}
