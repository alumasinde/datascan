<?php

declare(strict_types=1);

namespace App\Import\Pdf;

/** A stream object: its dictionary and where its raw bytes sit in the file. */
final class PdfStream
{
    public function __construct(public readonly PdfDict $dict, public readonly int $offset, public readonly int $length)
    {
    }
}
