<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Repositories\AreaRepository;
use App\Services\StatsService;

/** Public pages. Each method reads the request, asks StatsService, renders a template. */
final class PageController extends WebController
{
    private const METRICS = [
        'total' => 'Registered voters',
        'youth' => 'Voters aged 18–35',
        'youth_share' => 'Youth share (18–35)',
        'female_share' => 'Female share',
        'female' => 'Female voters',
        'male' => 'Male voters',
    ];

    public function __construct(View $view, StatsService $stats, Config $config, private readonly AreaRepository $areas)
    {
        parent::__construct($view, $stats, $config);
    }

    public function home(Request $req): Response
    {
        $rs = $this->snapshot($req);
        if ($rs === null) {
            return $this->render($req, 'pages/empty.html.twig', ['nav' => 'overview', 'title' => 'Overview']);
        }
        $overview = $this->stats->overview($rs);
        $counties = $this->stats->list($rs, 'county', [], 'total', 'desc', 60, 0)['items'];
        $compare = array_slice($counties, 0, 2);
        return $this->render($req, 'pages/home.html.twig', [
            'nav' => 'overview',
            'rs' => $rs,
            'meta' => $this->stats->snapshotMeta($rs),
            'o' => $overview,
            'top10' => array_slice($counties, 0, 10),
            'counties' => $this->sortByName($counties),
            'selected' => $this->panelProfile($rs, $counties[0]['area']['code'] ?? null),
            'compare' => $compare,
            'series' => $this->stats->series('national', null),
            'stations' => $this->stats->pollingStations($rs),
        ]);
    }

    public function explore(Request $req): Response
    {
        $rs = $this->requireSnapshot($req);
        $level = in_array($req->query('level'), ['county', 'constituency', 'ward'], true) ? $req->query('level') : 'county';
        $metric = in_array($req->query('metric'), ['total', 'youth', 'youth_share', 'female_share'], true) ? $req->query('metric') : 'total';
        $counties = $this->stats->list($rs, 'county', [], 'total', 'desc', 60, 0)['items'];
        $county = $req->query('county') ? $this->stats->countyFilter((string) $req->query('county')) : null;
        $selected = $this->panelProfile($rs, $county ? $county['iebc_code'] : ($counties[0]['area']['code'] ?? null));
        $children = [];
        if ($county) {
            $children = $this->stats->list($rs, 'constituency', ['county_id' => (int) $county['id']], 'total', 'desc', 100, 0)['items'];
        }
        return $this->render($req, 'pages/explore.html.twig', [
            'nav' => 'explore', 'rs' => $rs, 'meta' => $this->stats->snapshotMeta($rs),
            'level' => $level, 'metric' => $metric, 'metrics' => array_intersect_key(self::METRICS, array_flip(['total', 'youth', 'youth_share', 'female_share'])),
            'counties' => $this->sortByName($counties), 'all_counties' => $counties, 'county' => $county,
            'selected' => $selected, 'children' => $children,
        ]);
    }

    /** HTMX: the "selected area" panel beside the map. */
    public function areaPanel(Request $req): Response
    {
        $rs = $this->requireSnapshot($req);
        $level = in_array($req->query('level'), ['county', 'constituency', 'ward'], true) ? $req->query('level') : 'county';
        $area = $this->stats->area($level, (string) $req->query('code', ''));
        $profile = $this->stats->profile($rs, $level, $area);
        unset($profile['children']);
        $counties = $this->stats->list($rs, 'county', [], 'name', 'asc', 60, 0)['items'];
        return $this->partial('partials/area-panel.html.twig', [
            'rs' => $rs, 'p' => $profile, 'counties' => $counties, 'snapshot_query' => $this->snapshotQuery($rs),
            'variant' => $req->query('variant') === 'share' ? 'share' : 'panel',
        ]);
    }

    public function counties(Request $req): Response
    {
        $rs = $this->requireSnapshot($req);
        $items = $this->stats->list($rs, 'county', ['include_special' => true], 'name', 'asc', 60, 0)['items'];
        return $this->render($req, 'pages/counties.html.twig', [
            'nav' => 'explore', 'rs' => $rs, 'meta' => $this->stats->snapshotMeta($rs), 'items' => $items,
            'title' => 'Registered voters by county',
        ]);
    }

    public function county(Request $req): Response
    {
        $area = $this->stats->area('county', (string) $req->param('county'));
        if (ctype_digit((string) $req->param('county'))) {
            return Response::redirect('/counties/' . $area['slug'], 301);
        }
        return $this->areaPage($req, 'county', $area);
    }

    public function constituency(Request $req): Response
    {
        $county = $this->stats->area('county', (string) $req->param('county'));
        $area = $this->stats->area('constituency', (string) $req->param('constituency'), (int) $county['id']);
        return $this->areaPage($req, 'constituency', $area);
    }

    public function ward(Request $req): Response
    {
        $county = $this->stats->area('county', (string) $req->param('county'));
        $area = $this->stats->area('ward', (string) $req->param('ward'), (int) $county['id']);
        return $this->areaPage($req, 'ward', $area);
    }

    private function areaPage(Request $req, string $level, array $area): Response
    {
        $rs = $this->requireSnapshot($req);
        $p = $this->stats->profile($rs, $level, $area);
        $series = $this->stats->series($level, $area);
        $data = [
            'nav' => 'explore', 'rs' => $rs, 'meta' => $this->stats->snapshotMeta($rs), 'level' => $level, 'p' => $p,
            'facts' => $this->stats->describe($p, $rs), 'series' => $series,
            'stations' => $this->stats->pollingStations($rs, $level, $area, true),
        ];
        if ($level === 'ward' && !$this->config->bool('SEO_INDEX_WARDS', false)) {
            $data['robots'] = 'noindex, follow';
        }
        return $this->render($req, 'pages/area.html.twig', $data);
    }

    public function rankings(Request $req): Response
    {
        $rs = $this->requireSnapshot($req);
        $level = in_array($req->query('level'), ['county', 'constituency', 'ward'], true) ? $req->query('level') : 'county';
        $metric = array_key_exists((string) $req->query('metric'), self::METRICS) ? (string) $req->query('metric') : 'total';
        $order = $req->query('order') === 'asc' ? 'asc' : 'desc';
        $county = ($level !== 'county' && $req->query('county')) ? $this->stats->countyFilter((string) $req->query('county')) : null;
        $page = max(1, (int) $req->query('page', 1));
        $per = 25;
        $filters = $county ? ['county_id' => (int) $county['id']] : [];
        $res = $this->stats->list($rs, $level, $filters, $metric, $order, $per, ($page - 1) * $per);
        $data = [
            'nav' => 'rankings', 'rs' => $rs, 'meta' => $this->stats->snapshotMeta($rs),
            'level' => $level, 'metric' => $metric, 'metrics' => self::METRICS, 'order' => $order, 'county' => $county,
            'items' => $res['items'], 'total' => $res['total'], 'page' => $page, 'pages' => max(1, (int) ceil($res['total'] / $per)), 'per' => $per,
            'counties' => $this->sortByName($this->stats->list($rs, 'county', [], 'total', 'desc', 60, 0)['items']),
        ];
        if ($req->isHtmx() && $req->header('hx-target') === 'rankings-results') {
            return $this->partial('partials/rankings-table.html.twig', $data + ['snapshot_query' => $this->snapshotQuery($rs)]);
        }
        return $this->render($req, 'pages/rankings.html.twig', $data);
    }

    public function compare(Request $req): Response
    {
        $rs = $this->requireSnapshot($req);
        $level = in_array($req->query('level'), ['county', 'constituency', 'ward'], true) ? $req->query('level') : 'county';
        $county = ($level === 'ward' && $req->query('county')) ? $this->stats->countyFilter((string) $req->query('county')) : null;
        $codes = array_values(array_filter(array_map('trim', (array) ($req->query['a'] ?? [])), fn ($c) => $c !== '' && ctype_digit($c)));
        $codes = array_slice(array_values(array_unique($codes)), 0, 4);
        $options = $this->options($rs, $level, $county);
        if ($codes === [] && count($options) >= 2) {
            $codes = [$options[0]['area']['code'], $options[1]['area']['code']];
        }
        $result = null;
        if (count($codes) >= 2) {
            $ids = array_map(fn ($c) => (int) $this->stats->area($level, $c)['id'], $codes);
            $result = $this->stats->compare($rs, $level, $ids);
        }
        $data = [
            'nav' => 'compare', 'rs' => $rs, 'meta' => $this->stats->snapshotMeta($rs), 'level' => $level, 'county' => $county,
            'codes' => $codes, 'options' => $this->sortByName($options), 'result' => $result,
            'counties' => $this->sortByName($this->stats->list($rs, 'county', [], 'total', 'desc', 60, 0)['items']),
            'snapshot_query' => $this->snapshotQuery($rs),
        ];
        if ($req->isHtmx() && $req->header('hx-target') === 'compare-result') {
            return $this->partial('partials/compare-result.html.twig', $data);
        }
        return $this->render($req, 'pages/compare.html.twig', $data);
    }

    public function trends(Request $req): Response
    {
        $rs = $this->requireSnapshot($req);
        $published = $this->stats->publishedSnapshots();
        $data = ['nav' => 'trends', 'rs' => $rs, 'meta' => $this->stats->snapshotMeta($rs), 'series' => $this->stats->series('national', null),
            'published' => $published, 'growth' => null, 'snapshot_query' => $this->snapshotQuery($rs)];
        if (count($published) >= 2) {
            $to = $this->stats->snapshot($req->query('to') ?: (string) $published[0]['id']);
            $from = $this->stats->snapshot($req->query('from') ?: (string) $published[1]['id']);
            if ($from['as_at_date'] >= $to['as_at_date']) {
                [$from, $to] = [$to, $from];
            }
            $level = in_array($req->query('level'), ['county', 'constituency', 'ward'], true) ? $req->query('level') : 'county';
            $data += ['level' => $level, 'from' => $from, 'to' => $to];
            $data['growth'] = $this->stats->growth($from, $to, $level, [], 'change_pct', 'desc', 10, 0);
            $data['lowest'] = $this->stats->growth($from, $to, $level, [], 'change_pct', 'asc', 10, 0)['items'];
            $data['biggest'] = $this->stats->growth($from, $to, $level, [], 'change', 'desc', 10, 0)['items'];
            if ($req->isHtmx() && $req->header('hx-target') === 'growth-result') {
                return $this->partial('partials/growth-result.html.twig', $data);
            }
        }
        return $this->render($req, 'pages/trends.html.twig', $data);
    }

    public function search(Request $req): Response
    {
        $q = trim((string) $req->query('q', ''));
        $items = [];
        if (mb_strlen($q) >= 2 && mb_strlen($q) <= 60) {
            $items = $this->areas->search($q, $req->isHtmx() ? 8 : 40);
        }
        if ($req->isHtmx() && $req->header('hx-target') === 'search-results') {
            return $this->partial('partials/search-results.html.twig', ['items' => $items, 'q' => $q]);
        }
        return $this->render($req, 'pages/search.html.twig', ['nav' => '', 'q' => $q, 'items' => $items, 'robots' => 'noindex, follow']);
    }

    public function about(Request $req): Response
    {
        $rs = $this->snapshot($req);
        $published = array_map(fn ($s) => $this->stats->snapshotMeta($this->stats->snapshot((string) $s['id']), true), $this->stats->publishedSnapshots());
        return $this->render($req, 'pages/about.html.twig', ['nav' => 'about', 'rs' => $rs, 'published' => $published]);
    }

    public function help(Request $req): Response
    {
        return $this->render($req, 'pages/help.html.twig', ['nav' => 'help', 'rs' => $this->snapshot($req)]);
    }

    public function developers(Request $req): Response
    {
        $rs = $this->snapshot($req);
        return $this->render($req, 'pages/developers.html.twig', ['nav' => 'developers', 'rs' => $rs,
            'rate_limit' => $this->config->int('API_RATE_LIMIT_PER_MINUTE', 60), 'max_page' => $this->config->int('API_MAX_PAGE_SIZE', 100)]);
    }

    // ---- helpers ---------------------------------------------------------------------------

    /** @return list<array> presented rows usable in a picker */
    private function options(array $rs, string $level, ?array $county): array
    {
        if ($level === 'ward' && $county === null) {
            return [];
        }
        $filters = $county ? ['county_id' => (int) $county['id']] : [];
        return $this->stats->list($rs, $level, $filters, 'total', 'desc', 400, 0)['items'];
    }

    private function panelProfile(array $rs, ?string $countyCode): ?array
    {
        if ($countyCode === null) {
            return null;
        }
        $p = $this->stats->profile($rs, 'county', $this->stats->area('county', $countyCode));
        unset($p['children']);
        return $p;
    }

    private function sortByName(array $items): array
    {
        usort($items, fn ($a, $b) => strcmp($a['area']['name'], $b['area']['name']));
        return $items;
    }
}
