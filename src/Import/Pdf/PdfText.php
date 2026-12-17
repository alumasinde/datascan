<?php

declare(strict_types=1);

namespace App\Import\Pdf;

use App\Core\Env;
use App\Import\MemoryBudget;

/**
 * Text from a PDF for the IEBC parser. Uses pdftotext only when PDFTOTEXT_BIN is set and the
 * server allows it, and otherwise (or if it fails) the built-in PHP reader, which needs no
 * external program and works on shared cPanel hosting.
 */
final class PdfText
{
    /** Which extractor produced the last text, for the import report. */
    public static string $lastEngine = '';

    public static function extract(string $path): string
    {
        if (!is_file($path)) {
            throw new PdfException("File not found: $path");
        }
        $bin = trim((string) Env::get('PDFTOTEXT_BIN', ''));
        $fast = new PdftotextExtractor($bin);
        if ($fast->available()) {
            try {
                $text = $fast->extract($path);
                self::$lastEngine = $fast->name();
                return $text;
            } catch (PdfException) {
                // fall through to the built-in reader
            }
        }
        MemoryBudget::ensure('pdf', (int) filesize($path));
        $native = new NativeExtractor();
        $text = $native->extract($path);
        self::$lastEngine = $native->name();
        return $text;
    }
}
