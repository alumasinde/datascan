<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Core\Request;
use App\Core\Response;

/**
 * Share & Export: social graphics and download links. A graphic's heading can be edited;
 * its figures always come from the published data and cannot be typed in.
 */
final class ShareController extends WebController
{
    public const FORMATS = [
        'instagram' => ['label' => 'Instagram post', 'size' => '1080 × 1080', 'w' => 1080, 'h' => 1080],
        'facebook' => ['label' => 'Facebook post', 'size' => '1200 × 630', 'w' => 1200, 'h' => 630],
        'x' => ['label' => 'X (Twitter)', 'size' => '1200 × 675', 'w' => 1200, 'h' => 675],
        'story' => ['label' => 'Stories (9:16)', 'size' => '1080 × 1920', 'w' => 1080, 'h' => 1920],
        'linkedin' => ['label' => 'LinkedIn', 'size' => '1200 × 627', 'w' => 1200, 'h' => 627],
    ];
    public const TEMPLATES = [
        'single_stat' => 'Single statistic',
        'county_comparison' => 'County comparison',
        'constituency_profile' => 'Constituency profile',
        'ward_stats' => 'Ward statistics',
        'top10' => 'Top 10 ranking',
        'growth' => 'Historical growth',
    ];
    private const METRICS = ['total' => 'Registered voters', 'youth' => 'Voters aged 18–35', 'youth_share' => 'Youth share (18–35)', 'female_share' => 'Female share'];

    public function index(Request $req): Response
    {
        $rs = $this->requireSnapshot($req);
        $form = $this->form($req, $rs);
        return $this->render($req, 'pages/share.html.twig', [
            'nav' => 'share', 'rs' => $rs, 'meta' => $this->stats->snapshotMeta($rs), 'f' => $form,
            'formats' => self::FORMATS, 'templates' => self::TEMPLATES, 'metrics' => self::METRICS,
            'card' => $this->card($rs, $form),
            'counties' => $this->byName($this->stats->list($rs, 'county', [], 'total', 'desc', 60, 0)['items']),
            'constituencies' => $this->byName($this->stats->list($rs, 'constituency', [], 'total', 'desc', 400, 0)['items']),
            'wards' => $form['county'] ? $this->byName($this->stats->list($rs, 'ward', ['county_id' => (int) $form['county']['id']], 'total', 'desc', 400, 0)['items']) : [],
            'published' => $this->stats->publishedSnapshots(),
        ]);
    }

    /** HTMX: the graphic for the current form values. */
    public function preview(Request $req): Response
    {
        $rs = $this->requireSnapshot($req);
        $form = $this->form($req, $rs);
        return $this->partial('partials/share-card.html.twig', ['card' => $this->card($rs, $form), 'f' => $form, 'formats' => self::FORMATS]);
    }

    private function form(Request $req, array $rs): array
    {
        $q = fn (string $k, string $d = '') => trim((string) ($req->query($k) ?? $d));
        $template = array_key_exists($q('template'), self::TEMPLATES) ? $q('template') : 'single_stat';
        $format = array_key_exists($q('format'), self::FORMATS) ? $q('format') : 'instagram';
        $metric = array_key_exists($q('metric'), self::METRICS) ? $q('metric') : 'total';
        $county = $q('county') !== '' ? $this->stats->countyFilter($q('county')) : null;
        $heading = mb_substr(preg_replace('/\s+/', ' ', strip_tags($q('heading'))) ?? '', 0, 80);
        return [
            'template' => $template, 'format' => $format, 'metric' => $metric, 'heading' => $heading,
            'level' => in_array($q('level'), ['national', 'county', 'constituency', 'ward'], true) ? $q('level') : 'county',
            'code' => preg_match('/^\d{1,4}$/', $q('code')) ? $q('code') : '',
            'code_b' => preg_match('/^\d{1,4}$/', $q('code_b')) ? $q('code_b') : '',
            'county' => $county,
            'from' => $q('from'), 'to' => $q('to'),
        ];
    }

    /** Everything the graphic shows. Figures come only from StatsService. */
    private function card(array $rs, array $f): array
    {
        $date = $rs['as_at_date'];
        $card = ['template' => $f['template'], 'format' => $f['format'], 'as_at' => $date, 'site' => preg_replace('#^https?://#', '', $this->config->appUrl())];
        $first = fn (string $level, array $filters = []) => $this->stats->list($rs, $level, $filters, 'total', 'desc', 1, 0)['items'][0]['area']['code'] ?? null;
        switch ($f['template']) {
            case 'county_comparison':
                $a = $f['code'] ?: $first('county');
                $b = $f['code_b'] ?: ($this->stats->list($rs, 'county', [], 'total', 'desc', 2, 0)['items'][1]['area']['code'] ?? $a);
                $ids = [(int) $this->stats->area('county', $a)['id'], (int) $this->stats->area('county', $b)['id']];
                $card['items'] = $this->stats->compare($rs, 'county', $ids)['items'];
                $card['title'] = $card['items'][0]['area']['name'] . ' vs ' . ($card['items'][1]['area']['name'] ?? '');
                break;
            case 'top10':
                $metric = in_array($f['metric'], ['total', 'youth', 'youth_share', 'female_share'], true) ? $f['metric'] : 'total';
                $card['metric'] = $metric;
                $card['metric_label'] = self::METRICS[$metric];
                $card['items'] = $this->stats->list($rs, 'county', ['require_metric' => $metric === 'total' ? null : $metric], $metric, 'desc', 10, 0)['items'];
                $card['title'] = 'Top 10 counties by ' . mb_strtolower(self::METRICS[$metric]);
                break;
            case 'growth':
                $pub = $this->stats->publishedSnapshots();
                if (count($pub) < 2) {
                    $card['unavailable'] = 'Growth needs two published snapshots.';
                    break;
                }
                $to = $this->stats->snapshot($f['to'] ?: (string) $pub[0]['id']);
                $from = $this->stats->snapshot($f['from'] ?: (string) $pub[1]['id']);
                if ($from['as_at_date'] >= $to['as_at_date']) {
                    [$from, $to] = [$to, $from];
                }
                $g = $this->stats->growth($from, $to, 'county', [], 'change_pct', 'desc', 5, 0);
                $card['growth'] = $g;
                $card['as_at'] = $to['as_at_date'];
                $card['title'] = 'Voter register growth, ' . date('M Y', strtotime($from['as_at_date'])) . ' to ' . date('M Y', strtotime($to['as_at_date']));
                break;
            default:
                $level = match ($f['template']) {
                    'constituency_profile' => 'constituency',
                    'ward_stats' => 'ward',
                    default => $f['level'],
                };
                if ($level === 'national') {
                    $card['p'] = $this->stats->overview($rs);
                    $card['metric'] = $f['metric'];
                    $card['metric_label'] = self::METRICS[$f['metric']];
                    $card['title'] = 'Kenya';
                    break;
                }
                $code = $f['code'];
                if ($code === '' || ($level === 'ward' && $f['county'] && (int) $this->stats->area('ward', $code)['county_id'] !== (int) $f['county']['id'])) {
                    $code = $first($level, $level === 'ward' && $f['county'] ? ['county_id' => (int) $f['county']['id']] : []);
                }
                $area = $this->stats->area($level, (string) $code);
                $p = $this->stats->profile($rs, $level, $area);
                unset($p['children']);
                $card['p'] = $p;
                $card['metric'] = $f['template'] === 'single_stat' ? $f['metric'] : 'total';
                $card['metric_label'] = self::METRICS[$card['metric']];
                $card['title'] = $p['area']['name'] . ($level === 'county' && $p['area']['kind'] === 'county' ? ' County' : '');
                if ($level !== 'county') {
                    $card['subtitle'] = $level === 'ward'
                        ? $p['area']['constituency']['name'] . ', ' . $p['area']['county']['name'] . ' County'
                        : $p['area']['county']['name'] . ' County';
                }
        }
        $card['heading'] = $f['heading'] !== '' ? $f['heading'] : ($card['title'] ?? '');
        return $card;
    }

    private function byName(array $items): array
    {
        usort($items, fn ($a, $b) => strcmp($a['area']['name'], $b['area']['name']));
        return $items;
    }
}
