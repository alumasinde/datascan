<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;

/**
 * Public API: CORS, optional API key, per-client rate limit, and the rate-limit headers.
 * Anonymous callers are limited per IP; a key (X-API-Key header) gets that client's own limit.
 */
final class ApiMiddleware implements Middleware
{
    public function __construct(
        private readonly Config $config,
        private readonly RateLimiter $limiter,
        private readonly Database $db,
    ) {
    }

    public function handle(Request $req, \Closure $next, ?string $arg = null): Response
    {
        $cors = $this->corsHeaders($req);
        if ($req->method === 'OPTIONS') {
            return (new Response('', 204, $cors + ['Access-Control-Allow-Methods' => 'GET, OPTIONS',
                'Access-Control-Allow-Headers' => 'X-API-Key, Content-Type', 'Access-Control-Max-Age' => '86400']));
        }
        if (!in_array($req->method, ['GET', 'HEAD'], true)) {
            throw new HttpException(405, 'The API is read-only.', 'method_not_allowed', [], ['Allow' => 'GET, OPTIONS']);
        }

        $limit = $this->config->int('API_RATE_LIMIT_PER_MINUTE', 60);
        $bucket = 'ip:' . $req->ip();
        $key = $req->header('x-api-key');
        if ($key !== null && $key !== '') {
            $client = $this->db->one('SELECT id, requests_per_minute FROM api_clients WHERE key_hash = ? AND is_active = 1', [hash('sha256', $key)]);
            if ($client === null) {
                throw new HttpException(401, 'The API key is not valid.', 'invalid_api_key');
            }
            $limit = (int) $client['requests_per_minute'];
            $bucket = 'key:' . $client['id'];
            $this->db->run('UPDATE api_clients SET last_used_at = CURRENT_TIMESTAMP WHERE id = ? AND (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL 1 MINUTE)', [$client['id']]);
        }
        $rl = $this->limiter->hit('api:' . $bucket, $limit);
        $rlHeaders = [
            'X-RateLimit-Limit' => (string) $rl['limit'],
            'X-RateLimit-Remaining' => (string) $rl['remaining'],
            'X-RateLimit-Reset' => (string) $rl['reset'],
        ];
        if (!$rl['allowed']) {
            throw new HttpException(429, 'Too many requests. Slow down and try again shortly.', 'rate_limited', [],
                $cors + $rlHeaders + ['Retry-After' => (string) max(1, $rl['reset'] - time())]);
        }
        try {
            $res = $next($req);
        } catch (HttpException $e) {
            $e->headers += $cors + $rlHeaders;
            throw $e;
        }
        foreach ($cors + $rlHeaders as $k => $v) {
            $res->headers[$k] = $v;
        }
        return $res;
    }

    /** @return array<string,string> */
    private function corsHeaders(Request $req): array
    {
        $allowed = trim($this->config->get('API_CORS_ORIGINS', '*'));
        if ($allowed === '') {
            return [];
        }
        if ($allowed === '*') {
            return ['Access-Control-Allow-Origin' => '*', 'Access-Control-Expose-Headers' => 'X-RateLimit-Limit, X-RateLimit-Remaining, X-RateLimit-Reset, Retry-After'];
        }
        $origin = (string) $req->header('origin');
        $list = array_map('trim', explode(',', $allowed));
        return in_array($origin, $list, true)
            ? ['Access-Control-Allow-Origin' => $origin, 'Vary' => 'Origin', 'Access-Control-Expose-Headers' => 'X-RateLimit-Limit, X-RateLimit-Remaining, X-RateLimit-Reset, Retry-After']
            : ['Vary' => 'Origin'];
    }
}
