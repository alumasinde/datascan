<?php

declare(strict_types=1);

namespace App\Core\Cache;

/**
 * File cache. Values are serialised PHP with an expiry time. A "generation" number in the
 * key namespace makes flush() instant: bumping it orphans every old file (pruned lazily).
 */
final class FileCache implements CacheInterface
{
    public function __construct(private readonly string $dir, private readonly string $prefix = 'kve')
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
    }

    public function get(string $key): mixed
    {
        $file = $this->path($key);
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $data = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($data) || $data['e'] < time()) {
            @unlink($file);
            return null;
        }
        return $data['v'];
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        $file = $this->path($key);
        $tmp = $file . '.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, serialize(['e' => time() + $ttl, 'v' => $value]), LOCK_EX);
        rename($tmp, $file);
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
        $file = $this->dir . '/ctr_' . sha1($this->prefix . $key);
        $fh = fopen($file, 'c+');
        if ($fh === false) {
            return 0;
        }
        flock($fh, LOCK_EX);
        $raw = stream_get_contents($fh);
        [$count, $exp] = $raw ? array_map('intval', explode(':', $raw)) + [0, 0] : [0, 0];
        if ($exp < time()) {
            $count = 0;
            $exp = time() + $ttl;
        }
        $count += $by;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, $count . ':' . $exp);
        flock($fh, LOCK_UN);
        fclose($fh);
        return $count;
    }

    public function delete(string $key): void
    {
        @unlink($this->path($key));
    }

    public function flush(): void
    {
        $gen = $this->generation() + 1;
        file_put_contents($this->dir . '/generation', (string) $gen, LOCK_EX);
        foreach (glob($this->dir . '/c_*') ?: [] as $f) {
            @unlink($f);
        }
    }

    private function generation(): int
    {
        $f = $this->dir . '/generation';
        return is_file($f) ? (int) file_get_contents($f) : 0;
    }

    private function path(string $key): string
    {
        return $this->dir . '/c_' . sha1($this->prefix . ':' . $this->generation() . ':' . $key);
    }
}
