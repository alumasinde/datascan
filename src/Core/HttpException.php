<?php

declare(strict_types=1);

namespace App\Core;

final class HttpException extends \RuntimeException
{
    /** @param array<string,mixed> $details */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly string $errorCode = 'error',
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function notFound(string $what = 'Not found'): self
    {
        return new self(404, $what, 'not_found');
    }

    public static function badRequest(string $message, array $details = []): self
    {
        return new self(422, $message, 'invalid_request', $details);
    }

    public static function forbidden(string $message = 'You do not have permission to do that.'): self
    {
        return new self(403, $message, 'forbidden');
    }
}
