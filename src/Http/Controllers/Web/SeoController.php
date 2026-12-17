<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;

/** sitemap.xml and robots.txt, built from the areas in the latest published snapshot. */
final class SeoController
{
    public function __construct(private readonly Database $db, private readonly \App\Core\Config $config)
    {
    }

    public function robots(Request $req): Response
    {
        $base = $this->config->appUrl();
        $admin = '/' . $this->config->adminPrefix() . '/';
        $body = "User-agent: *\nAllow: /\nDisallow: /partials/\nDisallow: /search\nDisallow: /embed/\nDisallow: /share/preview\nDisallow: $admin\n\nSitemap: $base/sitemap.xml\n";
        return Response::text($body)->withHeader('Cache-Control', 'public, max-age=3600');
    }

    public function sitemap(Request $req): Response
    {
        $base = $this->config->appUrl();
        $rs = $this->db->one('SELECT rs.id, rs.as_at_date, rs.published_at FROM registration_snapshots rs JOIN snapshot_statuses s ON s.id = rs.snapshot_status_id
            WHERE s.is_public = 1 ORDER BY rs.as_at_date DESC LIMIT 1');
        $urls = [];
        $lastmod = $rs ? substr((string) $rs['published_at'], 0, 10) : null;
        foreach (['/', '/explore', '/counties', '/rankings', '/compare', '/trends', '/share', '/developers', '/about', '/help'] as $p) {
            $urls[] = [$p, $lastmod];
        }
        if ($rs) {
            foreach ($this->db->all('SELECT c.slug FROM area_statistics a JOIN counties c ON c.id = a.area_id
                    WHERE a.registration_snapshot_id = ? AND a.area_level_id = 1 ORDER BY c.iebc_code', [$rs['id']]) as $r) {
                $urls[] = ['/counties/' . $r['slug'], $lastmod];
            }
            foreach ($this->db->all('SELECT c.slug AS cs, cn.slug FROM area_statistics a JOIN constituencies cn ON cn.id = a.area_id
                    JOIN counties c ON c.id = cn.county_id WHERE a.registration_snapshot_id = ? AND a.area_level_id = 2 ORDER BY cn.iebc_code', [$rs['id']]) as $r) {
                $urls[] = ['/counties/' . $r['cs'] . '/constituencies/' . $r['slug'], $lastmod];
            }
            if ($this->config->bool('SEO_INDEX_WARDS', false)) {
                foreach ($this->db->all('SELECT c.slug AS cs, w.slug FROM area_statistics a JOIN wards w ON w.id = a.area_id
                        JOIN constituencies cn ON cn.id = w.constituency_id JOIN counties c ON c.id = cn.county_id
                        WHERE a.registration_snapshot_id = ? AND a.area_level_id = 3 ORDER BY w.iebc_code', [$rs['id']]) as $r) {
                    $urls[] = ['/counties/' . $r['cs'] . '/wards/' . $r['slug'], $lastmod];
                }
            }
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as [$p, $mod]) {
            $xml .= '  <url><loc>' . htmlspecialchars($base . $p, ENT_XML1) . '</loc>' . ($mod ? "<lastmod>$mod</lastmod>" : '') . "</url>\n";
        }
        $xml .= "</urlset>\n";
        return Response::text($xml, 'application/xml')->withHeader('Cache-Control', 'public, max-age=3600');
    }
}
