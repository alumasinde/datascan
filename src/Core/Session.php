<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Session used by the admin area only. Public pages never start a session, so they stay
 * cacheable and set no cookies.
 */
final class Session
{
    private bool $started = false;
    /** @var array<string,mixed> used when running outside a web server (tests) */
    private array $memory = [];

    public function __construct(private readonly Config $config, private readonly bool $useNative = true)
    {
    }

    public function start(Request $req): void
    {
        if ($this->started) {
            return;
        }
        $this->started = true;
        if (!$this->useNative) {
            return;
        }
        session_name($this->config->get('SESSION_NAME', 'kve_admin'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/' . $this->config->adminPrefix(),
            'secure' => $this->config->bool('SESSION_SECURE_COOKIE', $req->isSecure()),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) ($this->config->int('SESSION_IDLE_MINUTES', 30) * 60));
        session_start();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->useNative ? ($_SESSION[$key] ?? $default) : ($this->memory[$key] ?? $default);
    }

    public function set(string $key, mixed $value): void
    {
        if ($this->useNative) {
            $_SESSION[$key] = $value;
        } else {
            $this->memory[$key] = $value;
        }
    }

    public function forget(string $key): void
    {
        if ($this->useNative) {
            unset($_SESSION[$key]);
        } else {
            unset($this->memory[$key]);
        }
    }

    /** New session id after login or privilege change (prevents session fixation). */
    public function regenerate(): void
    {
        if ($this->useNative && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public function destroy(): void
    {
        if ($this->useNative && session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Strict']);
            session_destroy();
        }
        $this->memory = [];
        $this->started = false;
    }

    public function flash(string $type, string $message): void
    {
        $f = $this->get('_flash', []);
        $f[] = ['type' => $type, 'message' => $message];
        $this->set('_flash', $f);
    }

    /** @return list<array{type:string,message:string}> */
    public function takeFlash(): array
    {
        $f = $this->get('_flash', []);
        $this->forget('_flash');
        return $f;
    }
}
