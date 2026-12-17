<?php

declare(strict_types=1);

namespace App\Import\Pdf;

/**
 * Optional fast path: poppler's pdftotext, when PDFTOTEXT_BIN points at it and this server lets
 * PHP start programs. Off by default; most shared hosts disable proc_open, and the built-in
 * reader gives the same result.
 */
final class PdftotextExtractor implements TextExtractor
{
    public function __construct(private readonly string $bin)
    {
    }

    public function name(): string
    {
        return 'pdftotext';
    }

    public function available(): bool
    {
        // Disabled functions are not defined at all in PHP 8.
        return $this->bin !== '' && function_exists('proc_open') && function_exists('proc_close')
            && (is_executable($this->bin) || (!str_contains($this->bin, '/') && !str_contains($this->bin, '\\')));
    }

    public function extract(string $path, ?callable $progress = null): string
    {
        $proc = @proc_open(
            [$this->bin, '-layout', '-enc', 'UTF-8', $path, '-'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($proc)) {
            throw new PdfException("Could not start {$this->bin}");
        }
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($proc) !== 0 || $out === false || $out === '') {
            throw new PdfException('pdftotext failed: ' . trim((string) $err));
        }
        return $out;
    }
}
