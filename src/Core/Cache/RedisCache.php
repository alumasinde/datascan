<?php

declare(strict_types=1);

namespace App\Core\Cache;

/**
 * Redis cache (ext-redis). Statistics keys carry a generation number so flush() only
 * invalidates this application's keys, never the whole Redis database.
 */
final class RedisCache implements CacheInterface
{
    public function __construct(private readonly \Redis $redis, private readonly string $prefix = 'kve')
    {
    }

    public static function connect(string $host, int $port, ?string $password, int $db, string $prefix): self
    {
        $r = new \Redis();
        $r->connect($host, $port, 1.5);
        if ($password) {
            $r->auth($password);
        }
        $r->select($db);
        return new self($r, $prefix);
    }

    public function get(string $key): mixed
    {
        $raw = $this->redis->get($this->key($key));
        return $raw === false ? null : unserialize($raw, ['allowed_classes' => false]);
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        $this->redis->setex($this->key($key), max(1, $ttl), serialize($value));
    }

    public function remember(string $key, int $ttl, callable $compute): mixed
    {
        $v = $this->get($key);
        if ($v !== null) {
            return $v;
        }
        $v = $compute();
        if ($v !== null) {
            $this->set($key, $v, $ttl);
        }
        return $v;
    }

    public function increment(string $key, int $ttl, int $by = 1): int
    {
        $k = $this->prefix . ':ctr:' . $key;
        $n = (int) $this->redis->incrBy($k, $by);
        if ($n === $by) {
            $this->redis->expire($k, $ttl);
        }
        return $n;
    }

    public function delete(string $key): void
    {
        $this->redis->del($this->key($key));
    }

    public function flush(): void
    {
        $this->redis->incr($this->prefix . ':generation');
    }

    private function key(string $key): string
    {
        $gen = (int) $this->redis->get($this->prefix . ':generation');
        return $this->prefix . ':' . $gen . ':' . $key;
    }
}
