<?php

declare(strict_types=1);

namespace App\Core\Cache;

interface CacheInterface
{
    public function get(string $key): mixed;

    public function set(string $key, mixed $value, int $ttl): void;

    /** Return the cached value or compute, store and return it. */
    public function remember(string $key, int $ttl, callable $compute): mixed;

    /** Atomically add $by to a counter that expires after $ttl seconds; returns the new value. */
    public function increment(string $key, int $ttl, int $by = 1): int;

    public function delete(string $key): void;

    /** Drop every cached statistic (called after a snapshot is published or withdrawn). */
    public function flush(): void;
}
