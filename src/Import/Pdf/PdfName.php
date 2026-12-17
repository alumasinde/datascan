<?php

declare(strict_types=1);

namespace App\Import\Pdf;

/** A PDF name object (/Type, /Font ...). */
final class PdfName
{
    public function __construct(public readonly string $v)
    {
    }
}
