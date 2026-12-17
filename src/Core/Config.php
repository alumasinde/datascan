<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Typed access to settings. Every configurable name lives in .env (see .env.example).
 */
final class Config
{
    public function __construct(public readonly string $rootDir)
    {
    }

    public function appName(): string
    {
        return Env::get('APP_NAME', 'Kenya Voter Explorer');
    }

    public function appTagline(): string
    {
        return Env::get('APP_TAGLINE', 'Explore. Compare. Share.');
    }

    public function appUrl(): string
    {
        return rtrim(Env::get('APP_URL', 'http://localhost:8000'), '/');
    }

    public function env(): string
    {
        return Env::get('APP_ENV', 'production');
    }

    public function debug(): bool
    {
        return Env::bool('APP_DEBUG', false);
    }

    /** Login page path for administrators, e.g. "platform/login". No leading slash. */
    public function adminLoginPath(): string
    {
        $p = trim((string) Env::get('ADMIN_PATH', ''), '/');
        if ($p === '' || strtolower($p) === 'admin' || str_starts_with(strtolower($p), 'admin/')) {
            // Never fall back to a guessable default.
            throw new \RuntimeException('ADMIN_PATH must be set in .env (e.g. ADMIN_PATH=platform/login) and must not start with "admin".');
        }
        if (!preg_match('#^[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-]+)*$#', $p)) {
            throw new \RuntimeException('ADMIN_PATH may only contain letters, digits, "-", "_" and "/".');
        }
        return $p;
    }

    /**
     * Prefix for every admin route. ADMIN_PREFIX if set, otherwise the part of ADMIN_PATH before
     * its last segment ("platform/login" -> "platform"), or ADMIN_PATH itself for one segment.
     */
    public function adminPrefix(): string
    {
        $explicit = trim((string) Env::get('ADMIN_PREFIX', ''), '/');
        if ($explicit !== '') {
            return $explicit;
        }
        $login = $this->adminLoginPath();
        $pos = strrpos($login, '/');
        return $pos === false ? $login : substr($login, 0, $pos);
    }

    public function storage(string $sub = ''): string
    {
        $base = Env::get('STORAGE_PATH') ?: $this->rootDir . '/storage';
        return rtrim($base, '/') . ($sub === '' ? '' : '/' . ltrim($sub, '/'));
    }

    public function get(string $key, ?string $default = null): ?string
    {
        return Env::get($key, $default);
    }

    public function int(string $key, int $default): int
    {
        return Env::int($key, $default);
    }

    public function bool(string $key, bool $default = false): bool
    {
        return Env::bool($key, $default);
    }
}
