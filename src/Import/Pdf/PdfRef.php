<?php

declare(strict_types=1);

namespace App\Import\Pdf;

/** An indirect reference (12 0 R). */
final class PdfRef
{
    public function __construct(public readonly int $num, public readonly int $gen)
    {
    }
}
