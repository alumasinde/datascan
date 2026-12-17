<?php

declare(strict_types=1);

namespace App\Core;

/** Per-session CSRF token, checked on every admin POST (form field _token or X-CSRF-Token header). */
final class Csrf
{
    public function __construct(private readonly Session $session)
    {
    }

    public function token(): string
    {
        $t = $this->session->get('_csrf');
        if (!is_string($t) || strlen($t) !== 64) {
            $t = bin2hex(random_bytes(32));
            $this->session->set('_csrf', $t);
        }
        return $t;
    }

    public function check(Request $req): bool
    {
        $sent = (string) ($req->input('_token') ?? $req->header('x-csrf-token') ?? '');
        $known = $this->session->get('_csrf');
        return is_string($known) && $sent !== '' && hash_equals($known, $sent);
    }

    public function rotate(): void
    {
        $this->session->forget('_csrf');
    }
}
