<?php

declare(strict_types=1);

namespace App\Core\Cache;

/** CACHE_DRIVER=none: nothing is cached (useful while developing). Counters still work. */
final class NullCache implements CacheInterface
{
    private array $counters = [];

    public function get(string $key): mixed
    {
        return null;
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
    }

    public function remember(string $key, int $ttl, callable $compute): mixed
    {
        return $compute();
    }

    public function increment(string $key, int $ttl, int $by = 1): int
    {
        return $this->counters[$key] = ($this->counters[$key] ?? 0) + $by;
    }

    public function delete(string $key): void
    {
    }

    public function flush(): void
    {
    }
}
