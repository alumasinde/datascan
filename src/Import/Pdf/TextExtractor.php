<?php

declare(strict_types=1);

namespace App\Import\Pdf;

/** Turns a PDF into layout text: one line per table row, pages separated by form feeds. */
interface TextExtractor
{
    public function name(): string;

    /** Whether this extractor can run on this server. */
    public function available(): bool;

    /** @param null|callable(int $page, int $pages):void $progress */
    public function extract(string $path, ?callable $progress = null): string;
}
