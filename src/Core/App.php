<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Cache\CacheInterface;
use App\Core\Cache\FileCache;
use App\Core\Cache\NullCache;
use App\Core\Cache\RedisCache;

/**
 * Service container: every shared object is built once, on first use.
 * Controllers receive the App and ask it for what they need.
 */
final class App
{
    /** @var array<string,object> */
    private array $instances = [];
    /** @var array<string,callable> */
    private array $factories = [];

    public function __construct(public readonly Config $config)
    {
        $this->instances[Config::class] = $config;
        $this->instances[self::class] = $this;
    }

    public static function boot(string $root, ?string $envFile = null): self
    {
        Env::load($envFile ?? $root . '/.env');
        date_default_timezone_set(Env::get('APP_TIMEZONE', 'Africa/Nairobi'));
        $app = new self(new Config($root));
        $app->registerDefaults();
        return $app;
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    public function get(string $id): object
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }
        $obj = isset($this->factories[$id]) ? ($this->factories[$id])($this) : $this->autowire($id);
        return $this->instances[$id] = $obj;
    }

    public function set(string $id, object $instance): void
    {
        $this->instances[$id] = $instance;
    }

    public function factory(string $id, callable $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    /** Builds classes whose constructor only needs other services (repositories, services). */
    private function autowire(string $class): object
    {
        if (!class_exists($class)) {
            throw new \RuntimeException("Unknown service $class");
        }
        $ref = new \ReflectionClass($class);
        $ctor = $ref->getConstructor();
        if ($ctor === null) {
            return new $class();
        }
        $args = [];
        foreach ($ctor->getParameters() as $p) {
            $t = $p->getType();
            if ($t instanceof \ReflectionNamedType && !$t->isBuiltin()) {
                $args[] = $this->get($t->getName());
            } elseif ($p->isDefaultValueAvailable()) {
                $args[] = $p->getDefaultValue();
            } else {
                throw new \RuntimeException("Cannot autowire \${$p->getName()} of $class");
            }
        }
        return $ref->newInstanceArgs($args);
    }

    private function registerDefaults(): void
    {
        $this->factory(Database::class, fn () => Database::fromEnv());
        $this->factory(CacheInterface::class, function (self $app) {
            $driver = strtolower($app->config->get('CACHE_DRIVER', 'file'));
            $prefix = $app->config->get('CACHE_PREFIX', 'kve');
            if ($driver === 'redis' && class_exists(\Redis::class)) {
                try {
                    return RedisCache::connect(
                        $app->config->get('REDIS_HOST', '127.0.0.1'), $app->config->int('REDIS_PORT', 6379),
                        $app->config->get('REDIS_PASSWORD') ?: null, $app->config->int('REDIS_DB', 0), $prefix);
                } catch (\Throwable) {
                    // Redis down: fall back to files rather than take the site down.
                }
            }
            return $driver === 'none' ? new NullCache() : new FileCache($app->config->storage('cache/data'), $prefix);
        });
        $this->factory(View::class, fn (self $app) => new View($app->config, $app->config->rootDir . '/templates',
            $app->config->storage('cache/twig')));
        $this->factory(Session::class, fn (self $app) => new Session($app->config, PHP_SAPI !== 'cli'));
    }
}
