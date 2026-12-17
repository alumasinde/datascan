<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Small router: "/counties/{county}" patterns, optional per-route middleware.
 * A handler is [ControllerClass::class, 'method'] or a callable taking (Request).
 */
final class Router
{
    /** @var list<array{method:string,regex:string,keys:list<string>,handler:mixed,middleware:list<string>,pattern:string}> */
    private array $routes = [];
    /** @var list<string> */
    private array $groupMiddleware = [];
    private string $groupPrefix = '';

    public function get(string $pattern, mixed $handler, array $middleware = []): void
    {
        $this->add('GET', $pattern, $handler, $middleware);
    }

    public function post(string $pattern, mixed $handler, array $middleware = []): void
    {
        $this->add('POST', $pattern, $handler, $middleware);
    }

    public function group(string $prefix, array $middleware, callable $define): void
    {
        [$p, $m] = [$this->groupPrefix, $this->groupMiddleware];
        $this->groupPrefix = $p . '/' . trim($prefix, '/');
        $this->groupMiddleware = [...$m, ...$middleware];
        $define($this);
        [$this->groupPrefix, $this->groupMiddleware] = [$p, $m];
    }

    public function add(string $method, string $pattern, mixed $handler, array $middleware = []): void
    {
        $full = Request::normalisePath($this->groupPrefix . '/' . trim($pattern, '/'));
        $keys = [];
        $regex = preg_replace_callback('#\{(\w+)(?::([^}]+))?\}#', function ($m) use (&$keys) {
            $keys[] = $m[1];
            return '(' . ($m[2] ?? '[^/]+') . ')';
        }, $full);
        $this->routes[] = [
            'method' => $method, 'regex' => '#^' . $regex . '$#', 'keys' => $keys,
            'handler' => $handler, 'middleware' => [...$this->groupMiddleware, ...$middleware], 'pattern' => $full,
        ];
    }

    /** @return array{0:array,1:array<string,string>}|null route and params; throws 405 on method mismatch */
    public function match(Request $req): ?array
    {
        $allowed = [];
        foreach ($this->routes as $r) {
            if (!preg_match($r['regex'], $req->path, $m)) {
                continue;
            }
            $method = $req->method === 'HEAD' ? 'GET' : $req->method;
            if ($r['method'] !== $method) {
                $allowed[] = $r['method'];
                continue;
            }
            $params = [];
            foreach ($r['keys'] as $i => $k) {
                $params[$k] = $m[$i + 1];
            }
            return [$r, $params];
        }
        if ($allowed !== []) {
            throw new HttpException(405, 'Method not allowed.', 'method_not_allowed', [], ['Allow' => implode(', ', array_unique($allowed))]);
        }
        return null;
    }

    /** @return list<string> */
    public function patterns(): array
    {
        return array_map(fn ($r) => $r['method'] . ' ' . $r['pattern'], $this->routes);
    }
}
