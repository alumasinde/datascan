<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Core\Cache\CacheInterface;
use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\AreaRepository;
use App\Repositories\StatisticsRepository;
use App\Services\StatsService;

/**
 * /api/v1. Read-only, published snapshots only, no personal data (the source has none).
 * Shape: {"data": ..., "meta": {...}, "links": {...}}; errors: {"error": {"code","message","details"}}.
 * v1 owns its routes and this controller; a v2 would get its own, so v1 output never changes underneath clients.
 */
final class ApiController
{
    private const SORTS = ['total', 'male', 'female', 'youth', 'age_36_plus', 'youth_share', 'female_share', 'male_share', 'name'];
    private const LEVEL_PATHS = ['county' => 'counties', 'constituency' => 'constituencies', 'ward' => 'wards'];

    public function __construct(
        private readonly StatsService $stats,
        private readonly AreaRepository $areas,
        private readonly CacheInterface $cache,
        private readonly Config $config,
    ) {
    }

    public function index(Request $req): Response
    {
        $base = $this->config->appUrl() . '/api/v1';
        $endpoints = [];
        foreach (['overview', 'snapshots', 'snapshots/{id}', 'counties', 'counties/{id}', 'constituencies', 'constituencies/{id}',
                     'wards', 'wards/{id}', 'wards/{id}/polling-stations', 'rankings', 'comparisons', 'trends', 'trends/growth', 'map', 'search', 'exports/csv'] as $e) {
            $endpoints[$e] = $base . '/' . $e;
        }
        return $this->json(['data' => ['name' => $this->config->appName() . ' API', 'version' => 'v1',
            'documentation' => $this->config->appUrl() . '/developers', 'endpoints' => $endpoints]]);
    }

    public function overview(Request $req): Response
    {
        return $this->cached($req, function () use ($req) {
            $rs = $this->stats->snapshot($req->query('snapshot'));
            return $this->envelope($this->stats->overview($rs), $rs);
        });
    }

    public function snapshots(Request $req): Response
    {
        return $this->cached($req, fn () => ['data' => $this->stats->publishedSnapshots(), 'meta' => $this->baseMeta()]);
    }

    public function snapshot(Request $req): Response
    {
        return $this->cached($req, function () use ($req) {
            $rs = $this->stats->snapshot((string) $req->param('id'));
            return ['data' => $this->stats->snapshotMeta($rs, true), 'meta' => $this->baseMeta()];
        });
    }

    public function counties(Request $req): Response
    {
        return $this->listing($req, 'county');
    }

    public function constituencies(Request $req): Response
    {
        return $this->listing($req, 'constituency');
    }

    public function wards(Request $req): Response
    {
        return $this->listing($req, 'ward');
    }

    public function county(Request $req): Response
    {
        return $this->detail($req, 'county');
    }

    public function constituency(Request $req): Response
    {
        return $this->detail($req, 'constituency');
    }

    public function ward(Request $req): Response
    {
        return $this->detail($req, 'ward');
    }

    /** GET /rankings?level=ward&metric=youth_share&order=desc&county_id=47&page=1&limit=20 */
    public function rankings(Request $req): Response
    {
        return $this->cached($req, function () use ($req) {
            $level = $this->level($req, 'level', 'county');
            $metric = $this->choice($req, 'metric', array_diff(self::SORTS, ['name']), 'total');
            $req2 = $req->query;
            $req2['sort'] = $metric;
            $data = $this->listData(new Request('GET', $req->path, $req2), $level);
            $offset = ($data['page'] - 1) * $data['limit'];
            foreach ($data['items'] as $i => &$it) {
                $it = ['position' => $offset + $i + 1] + $it;
            }
            unset($it);
            return $this->paged($req, $data, ['level' => $level, 'metric' => $metric, 'order' => $data['order']]);
        });
    }

    /** GET /comparisons?level=county&ids=47,22,32 (2 to 6 areas) */
    public function comparisons(Request $req): Response
    {
        return $this->cached($req, function () use ($req) {
            $rs = $this->stats->snapshot($req->query('snapshot'));
            $level = $this->level($req, 'level', 'county');
            $raw = array_values(array_filter(array_map('trim', explode(',', (string) $req->query('ids', '')))));
            if (count($raw) < 2 || count($raw) > 6) {
                throw HttpException::badRequest('Give between 2 and 6 areas to compare.', ['ids' => 'Comma-separated IEBC codes, 2 to 6.']);
            }
            $ids = [];
            foreach ($raw as $code) {
                if (!ctype_digit($code)) {
                    throw HttpException::badRequest('Areas are compared by IEBC code.', ['ids' => "\"$code\" is not a code."]);
                }
                $ids[] = (int) $this->stats->area($level, $code)['id'];
            }
            return $this->envelope($this->stats->compare($rs, $level, array_values(array_unique($ids))), $rs);
        });
    }

    /** GET /trends?level=national|county|constituency|ward&id=047 — one area across all published snapshots. */
    public function trends(Request $req): Response
    {
        return $this->cached($req, function () use ($req) {
            $level = $this->choice($req, 'level', ['national', 'county', 'constituency', 'ward'], 'national');
            $area = null;
            if ($level !== 'national') {
                $id = (string) $req->query('id', '');
                if ($id === '') {
                    throw HttpException::badRequest('Say which area.', ['id' => 'IEBC code of the area.']);
                }
                $area = $this->stats->area($level, $id);
            }
            return ['data' => $this->stats->series($level, $area), 'meta' => $this->baseMeta()];
        });
    }

    /** GET /trends/growth?from=2022-06-21&to=2026-12-08&level=county&sort=change_pct&order=desc */
    public function growth(Request $req): Response
    {
        return $this->cached($req, function () use ($req) {
            $published = $this->stats->publishedSnapshots();
            if (count($published) < 2) {
                throw new HttpException(404, 'Growth needs at least two published snapshots.', 'not_enough_snapshots');
            }
            $to = $this->stats->snapshot($req->query('to') ?: (string) $published[0]['id']);
            $from = $this->stats->snapshot($req->query('from') ?: (string) $published[1]['id']);
            $level = $this->level($req, 'level', 'county');
            $sort = $this->choice($req, 'sort', ['change_pct', 'change', 'total', 'name'], 'change_pct');
            [$page, $limit] = $this->paging($req);
            $order = $this->choice($req, 'order', ['asc', 'desc'], 'desc');
            $data = $this->stats->growth($from, $to, $level, $this->filters($req, $level), $sort, $order, $limit, ($page - 1) * $limit);
            $items = $data['items'];
            unset($data['items'], $data['total']);
            return ['data' => ['summary' => $data, 'items' => $items],
                'meta' => $this->baseMeta() + ['level' => $level, 'sort' => $sort, 'order' => $order,
                    'pagination' => $this->pagination($page, $limit, $this->countFromGrowth($from, $to, $level, $req))]];
        });
    }

    /** GET /map?level=county&metric=youth_share[&county_id=47] — values keyed by IEBC code for the choropleth. */
    public function map(Request $req): Response
    {
        return $this->cached($req, function () use ($req) {
            $rs = $this->stats->snapshot($req->query('snapshot'));
            $level = $this->level($req, 'level', 'county');
            $metric = $this->choice($req, 'metric', ['total', 'youth', 'youth_share', 'female_share'], 'total');
            $county = $this->stats->countyFilter($req->query('county_id'));
            if ($level === 'ward' && $county === null) {
                throw HttpException::badRequest('Ward maps are drawn one county at a time.', ['county_id' => 'Required for level=ward.']);
            }
            return $this->envelope($this->stats->mapValues($rs, $level, $metric, $county ? (int) $county['id'] : null), $rs);
        });
    }

    /** GET /search?q=kibra */
    public function search(Request $req): Response
    {
        $q = (string) $req->query('q', '');
        if (mb_strlen($q) < 2 || mb_strlen($q) > 60) {
            throw HttpException::badRequest('Type at least 2 characters.', ['q' => '2 to 60 characters.']);
        }
        return $this->cached($req, function () use ($q) {
            $items = array_map(fn ($r) => [
                'level' => $r['level'],
                'code' => $r['id'],
                'name' => $r['name'],
                'within' => $r['parent_name'],
                'path' => $r['path'],
            ], $this->areas->search($q, 15));
            return ['data' => $items, 'meta' => $this->baseMeta()];
        });
    }

    /** GET /exports/csv?level=ward&county_id=47 — the same rows as the listing, as CSV. */
    public function csv(Request $req): Response
    {
        $rs = $this->stats->snapshot($req->query('snapshot'));
        $level = $this->level($req, 'level', 'county');
        $filters = $this->filters($req, $level);
        $filters['include_special'] = true;
        $sort = $this->choice($req, 'sort', self::SORTS, 'total');
        $order = $this->choice($req, 'order', ['asc', 'desc'], 'desc');
        $rows = $this->stats->list($rs, $level, $filters, $sort, $order, 5000, 0)['items'];
        $fh = fopen('php://temp', 'w+');
        fwrite($fh, "\xEF\xBB\xBF");
        $head = ['level', 'iebc_code', 'name', 'county_code', 'county', 'constituency_code', 'constituency',
            'registered_voters', 'male', 'female', 'others', 'age_18_35', 'age_36_plus',
            'calc_youth_share_pct', 'calc_female_share_pct', 'calc_share_of_national_pct', 'snapshot_as_at', 'source'];
        fputcsv($fh, $head, ',', '"', '');
        $source = $this->config->get('DATA_SOURCE_LABEL', 'IEBC');
        foreach ($rows as $r) {
            $a = $r['area'];
            $o = $r['official'];
            $c = $r['calculated'];
            $pct = fn ($v) => $v === null ? '' : number_format($v * 100, 2, '.', '');
            fputcsv($fh, [$level, $a['code'], $a['name'], $a['county']['code'] ?? $a['code'], $a['county']['name'] ?? $a['name'],
                $a['constituency']['code'] ?? ($level === 'constituency' ? $a['code'] : ''), $a['constituency']['name'] ?? ($level === 'constituency' ? $a['name'] : ''),
                $o['registered_voters'], $o['male'] ?? '', $o['female'] ?? '', $o['others'] ?? '', $o['age_18_35'] ?? '', $o['age_36_plus'] ?? '',
                $pct($c['youth_share']), $pct($c['female_share']), $pct($c['share_of_national'] ?? null), $rs['as_at_date'], $source], ',', '"', '');
        }
        rewind($fh);
        $body = stream_get_contents($fh);
        $name = sprintf('voters-%s-%s%s.csv', self::LEVEL_PATHS[$level], $rs['as_at_date'],
            isset($filters['county_id']) ? '-county-' . $req->query('county_id') : '');
        return (new Response((string) $body, 200, ['Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . preg_replace('/[^a-z0-9.\-]/i', '-', $name) . '"',
            'Cache-Control' => 'public, max-age=300']));
    }

    // ---- shared ----------------------------------------------------------------------------

    private function listing(Request $req, string $level): Response
    {
        return $this->cached($req, function () use ($req, $level) {
            $data = $this->listData($req, $level);
            return $this->paged($req, $data, ['level' => $level, 'sort' => $data['sort'], 'order' => $data['order']]);
        });
    }

    private function listData(Request $req, string $level): array
    {
        $rs = $this->stats->snapshot($req->query('snapshot'));
        $sort = $this->choice($req, 'sort', self::SORTS, 'total');
        $order = $this->choice($req, 'order', ['asc', 'desc'], $sort === 'name' ? 'asc' : 'desc');
        [$page, $limit] = $this->paging($req);
        $filters = $this->filters($req, $level);
        $res = $this->stats->list($rs, $level, $filters, $sort, $order, $limit, ($page - 1) * $limit);
        return ['rs' => $rs, 'items' => $res['items'], 'total' => $res['total'], 'page' => $page, 'limit' => $limit, 'sort' => $sort, 'order' => $order];
    }

    private function detail(Request $req, string $level): Response
    {
        return $this->cached($req, function () use ($req, $level) {
            $rs = $this->stats->snapshot($req->query('snapshot'));
            $id = (string) $req->param('id');
            $countyId = null;
            if (!ctype_digit($id) && $level !== 'county') {
                $c = $this->stats->countyFilter($req->query('county_id'));
                if ($c === null) {
                    throw HttpException::badRequest('Look up by IEBC code, or give county_id with a slug.', ['county_id' => 'Needed with a slug.']);
                }
                $countyId = (int) $c['id'];
            }
            $area = $this->stats->area($level, $id, $countyId);
            $profile = $this->stats->profile($rs, $level, $area);
            $profile['polling_stations'] = $this->stationSummary($this->stats->pollingStations($rs, $level, $area));
            return $this->envelope($profile, $rs);
        });
    }

    /** GET /wards/{id}/polling-stations: registration centres and polling stations in a ward. */
    public function wardStations(Request $req): Response
    {
        return $this->cached($req, function () use ($req) {
            $rs = $this->stats->snapshot($req->query('snapshot'));
            $id = (string) $req->param('id');
            $countyId = null;
            if (!ctype_digit($id)) {
                $c = $this->stats->countyFilter($req->query('county_id'));
                if ($c === null) {
                    throw HttpException::badRequest('Look up by IEBC code, or give county_id with a slug.', ['county_id' => 'Needed with a slug.']);
                }
                $countyId = (int) $c['id'];
            }
            $area = $this->stats->area('ward', $id, $countyId);
            $ps = $this->stats->pollingStations($rs, 'ward', $area, true);
            if ($ps === null) {
                throw new HttpException(404, 'No registration centre or polling station list has been published up to this snapshot.', 'no_station_list');
            }
            return $this->envelope([
                'ward' => $this->stats->areaRef($area, 'ward'),
                'summary' => $this->stationSummary($ps),
                'centres' => array_map(fn ($c) => [
                    'code' => $c['code'], 'name' => $c['display_name'], 'official_name' => $c['name'],
                    'official' => ['registered_voters' => $c['voters'], 'polling_stations' => $c['station_count']],
                    'polling_stations' => array_map(fn ($s) => ['code' => $s['code'], 'name' => $s['display_name'], 'official_name' => $s['name'],
                        'official' => ['registered_voters' => $s['voters']]], $c['stations']),
                ], $ps['list']),
            ], $rs);
        });
    }

    /** Centre and station counts, with the date of the list they come from. */
    private function stationSummary(?array $ps): ?array
    {
        if ($ps === null) {
            return null;
        }
        return ['official' => ['registration_centres' => $ps['centres'], 'polling_stations' => $ps['stations']],
            'list_as_at_date' => $ps['as_at_date'], 'same_date_as_snapshot' => $ps['same_date']];
    }

    /** @return array{county_id?:int,constituency_id?:int,include_special?:bool} */
    private function filters(Request $req, string $level): array
    {
        $f = [];
        $county = $this->stats->countyFilter($req->query('county_id'));
        if ($county) {
            $f['county_id'] = (int) $county['id'];
        }
        if ($level === 'ward') {
            $cn = $this->stats->constituencyFilter($req->query('constituency_id'), $f['county_id'] ?? null);
            if ($cn) {
                $f['constituency_id'] = (int) $cn['id'];
            }
        }
        $f['include_special'] = in_array((string) $req->query('include_special', ''), ['1', 'true'], true);
        return $f;
    }

    private function countFromGrowth(array $from, array $to, string $level, Request $req): int
    {
        return $this->stats->growth($from, $to, $level, $this->filters($req, $level), 'total', 'desc', 1, 0)['total'];
    }

    /** @return array{0:int,1:int} */
    private function paging(Request $req): array
    {
        $max = $this->config->int('API_MAX_PAGE_SIZE', 100);
        $page = $req->query('page', '1');
        $limit = $req->query('limit', '20');
        if (!ctype_digit((string) $page) || (int) $page < 1) {
            throw HttpException::badRequest('page must be a whole number from 1.', ['page' => 'Invalid.']);
        }
        if (!ctype_digit((string) $limit) || (int) $limit < 1 || (int) $limit > $max) {
            throw HttpException::badRequest("limit must be between 1 and $max.", ['limit' => 'Invalid.']);
        }
        return [(int) $page, (int) $limit];
    }

    private function level(Request $req, string $key, string $default): string
    {
        return $this->choice($req, $key, ['county', 'constituency', 'ward'], $default);
    }

    /** @param list<string> $allowed */
    private function choice(Request $req, string $key, array $allowed, string $default): string
    {
        $v = (string) ($req->query($key) ?? '');
        if ($v === '') {
            return $default;
        }
        if (!in_array($v, $allowed, true)) {
            throw HttpException::badRequest("Invalid $key.", [$key => 'One of: ' . implode(', ', $allowed)]);
        }
        return $v;
    }

    private function paged(Request $req, array $data, array $meta): array
    {
        $pagination = $this->pagination($data['page'], $data['limit'], $data['total']);
        $links = ['self' => $this->url($req, [])];
        if ($data['page'] < $pagination['pages']) {
            $links['next'] = $this->url($req, ['page' => $data['page'] + 1]);
        }
        if ($data['page'] > 1) {
            $links['prev'] = $this->url($req, ['page' => $data['page'] - 1]);
        }
        return ['data' => $data['items'], 'meta' => $this->baseMeta($data['rs']) + $meta + ['pagination' => $pagination], 'links' => $links];
    }

    private function pagination(int $page, int $limit, int $total): array
    {
        return ['page' => $page, 'limit' => $limit, 'total' => $total, 'pages' => max(1, (int) ceil($total / $limit))];
    }

    private function envelope(array $data, array $rs): array
    {
        return ['data' => $data, 'meta' => $this->baseMeta($rs)];
    }

    private function baseMeta(?array $rs = null): array
    {
        $m = [];
        if ($rs) {
            $m['snapshot'] = ['id' => (int) $rs['id'], 'as_at_date' => $rs['as_at_date']];
        }
        $m['source'] = $this->config->get('DATA_SOURCE_LABEL', 'IEBC');
        $m['notes'] = '"official" values are as published by the source; "calculated" values are computed by this service. Null means the source does not contain that figure.';
        return $m;
    }

    private function url(Request $req, array $override): string
    {
        $q = array_merge($req->query, $override);
        ksort($q);
        return $this->config->appUrl() . $req->path . ($q ? '?' . http_build_query($q) : '');
    }

    /** Cache the body by path + sorted query; send ETag and honour If-None-Match. */
    private function cached(Request $req, \Closure $build): Response
    {
        $q = $req->query;
        ksort($q);
        $key = 'api:v1:' . $req->path . '?' . http_build_query($q);
        $body = $this->cache->remember($key, $this->config->int('CACHE_TTL', 600), fn () => json_encode($build(),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
        $etag = '"' . substr(sha1((string) $body), 0, 20) . '"';
        $headers = ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'public, max-age=300', 'ETag' => $etag];
        if ($req->header('if-none-match') === $etag) {
            return new Response('', 304, $headers);
        }
        return new Response((string) $body, 200, $headers);
    }

    private function json(array $data): Response
    {
        return Response::json($data);
    }
}
