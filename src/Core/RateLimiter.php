<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Cache\CacheInterface;

/** Fixed-window limiter on top of the cache's atomic counters. */
final class RateLimiter
{
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    /** @return array{allowed:bool,limit:int,remaining:int,reset:int} */
    public function hit(string $bucket, int $limit, int $windowSeconds = 60): array
    {
        $window = intdiv(time(), $windowSeconds);
        $count = $this->cache->increment("rl:$bucket:$window", $windowSeconds + 5);
        $reset = ($window + 1) * $windowSeconds;
        return ['allowed' => $count <= $limit, 'limit' => $limit, 'remaining' => max(0, $limit - $count), 'reset' => $reset];
    }
}
