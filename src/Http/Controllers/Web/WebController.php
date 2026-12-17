<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\StatsService;

/** Shared plumbing for public pages: which snapshot is shown, the snapshot picker, rendering. */
abstract class WebController
{
    public function __construct(
        protected readonly View $view,
        protected readonly StatsService $stats,
        protected readonly Config $config,
    ) {
    }

    /** The snapshot chosen with ?snapshot=, else the latest. Null when nothing is published yet. */
    protected function snapshot(Request $req): ?array
    {
        $want = (string) ($req->query('snapshot') ?? '');
        try {
            return $this->stats->snapshot($want === '' ? null : $want);
        } catch (HttpException $e) {
            if ($want !== '') {
                throw $e;
            }
            return null;
        }
    }

    protected function requireSnapshot(Request $req): array
    {
        return $this->snapshot($req) ?? throw new HttpException(404, 'No voter registration data has been published yet.', 'no_published_snapshot');
    }

    /** Query suffix that keeps a non-latest snapshot selected in links. */
    protected function snapshotQuery(?array $rs): string
    {
        $latest = $this->stats->publishedSnapshots()[0]['id'] ?? null;
        return $rs && (int) $rs['id'] !== $latest ? 'snapshot=' . $rs['as_at_date'] : '';
    }

    protected function render(Request $req, string $template, array $data = [], int $status = 200): Response
    {
        $rs = $data['rs'] ?? null;
        $data += [
            'nav' => $data['nav'] ?? '',
            'snapshots' => $this->stats->publishedSnapshots(),
            'snapshot_query' => $this->snapshotQuery($rs),
            'current_path' => $req->path,
            'canonical' => $this->config->appUrl() . ($req->path === '/' ? '/' : $req->path),
            'robots' => 'index, follow',
            'is_htmx' => $req->isHtmx(),
        ];
        if ($req->query('snapshot')) {
            // Older snapshots are views of the same page; the canonical URL is the latest.
            $data['robots'] = 'noindex, follow';
        }
        $res = Response::html($this->view->render($template, $data), $status);
        $res->headers['Cache-Control'] = 'public, max-age=300';
        $res->headers['Vary'] = 'HX-Request';
        return $res;
    }

    protected function partial(string $template, array $data): Response
    {
        $res = Response::html($this->view->render($template, $data));
        $res->headers['Cache-Control'] = 'public, max-age=300';
        $res->headers['X-Robots-Tag'] = 'noindex';
        return $res;
    }
}
