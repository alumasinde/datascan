<?php

declare(strict_types=1);

namespace App\Import\Pdf;

/** A PDF operator in a content stream (Tj, Tf, BT ...). */
final class PdfOp
{
    public function __construct(public readonly string $v)
    {
    }
}
