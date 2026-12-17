<?php

declare(strict_types=1);

namespace App\Import\Pdf;

/** A PDF dictionary. */
final class PdfDict
{
    /** @param array<string,mixed> $e */
    public function __construct(public array $e = [])
    {
    }

    public function get(string $key): mixed
    {
        return $this->e[$key] ?? null;
    }
}
