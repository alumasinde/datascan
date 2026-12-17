<?php

declare(strict_types=1);

namespace App\Core;

final class Request
{
    /** @var array<string,string> route parameters, filled by the router */
    public array $params = [];
    /** @var array<string,mixed> per-request values set by middleware (e.g. the admin user) */
    public array $attributes = [];

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $body = [],
        public readonly array $files = [],
        public readonly array $server = [],
        public readonly array $cookies = [],
        public readonly array $headers = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        if ($base !== '' && $base !== '/' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
            }
        }
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $body = $_POST;
        if ($method !== 'GET' && str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
        }
        return new self($method, self::normalisePath($path), $_GET, $body, $_FILES, $_SERVER, $_COOKIE, $headers);
    }

    public static function normalisePath(string $path): string
    {
        $path = '/' . trim(preg_replace('#/+#', '/', $path) ?? '/', '/');
        return $path;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        $v = $this->query[$key] ?? $default;
        return is_string($v) ? trim($v) : $v;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        $v = $this->body[$key] ?? $default;
        return is_string($v) ? trim($v) : $v;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function param(string $key): ?string
    {
        return $this->params[$key] ?? null;
    }

    public function ip(): string
    {
        // Only trust X-Forwarded-For when the app is told it sits behind a proxy.
        if (Env::bool('TRUST_PROXY') && ($fwd = $this->header('x-forwarded-for'))) {
            return trim(explode(',', $fwd)[0]);
        }
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function userAgent(): string
    {
        return mb_substr((string) ($this->header('user-agent') ?? ''), 0, 255);
    }

    public function isHtmx(): bool
    {
        return $this->header('hx-request') === 'true';
    }

    public function isApi(): bool
    {
        return str_starts_with($this->path, '/api/');
    }

    public function isSecure(): bool
    {
        return ($this->server['HTTPS'] ?? '') === 'on' || (Env::bool('TRUST_PROXY') && $this->header('x-forwarded-proto') === 'https');
    }
}
