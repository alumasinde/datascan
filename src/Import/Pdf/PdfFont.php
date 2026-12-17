<?php

declare(strict_types=1);

namespace App\Import\Pdf;

/**
 * What text extraction needs from a font: how to split a string into character codes, the
 * Unicode text of each code and its advance width.
 */
final class PdfFont
{
    public bool $twoByte = false;
    /** @var array<int,string> code => UTF-8 text */
    public array $unicode = [];
    /** @var array<int,float> code => width in glyph units (1/1000 em) */
    public array $widths = [];
    public float $defaultWidth = 500.0;
    /** Glyph units to text space (0.001, or a Type 3 font's FontMatrix). */
    public float $unit = 0.001;
    private bool $hasToUnicode = false;
    /** @var array<int,string> single-byte fallback when there is no ToUnicode map */
    private array $encoding = [];

    private const GLYPHS = [
        'space' => ' ', 'exclam' => '!', 'quotedbl' => '"', 'numbersign' => '#', 'dollar' => '$', 'percent' => '%',
        'ampersand' => '&', 'quotesingle' => "'", 'quoteright' => '’', 'quoteleft' => '‘', 'parenleft' => '(',
        'parenright' => ')', 'asterisk' => '*', 'plus' => '+', 'comma' => ',', 'hyphen' => '-', 'minus' => '-',
        'period' => '.', 'slash' => '/', 'zero' => '0', 'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4',
        'five' => '5', 'six' => '6', 'seven' => '7', 'eight' => '8', 'nine' => '9', 'colon' => ':',
        'semicolon' => ';', 'less' => '<', 'equal' => '=', 'greater' => '>', 'question' => '?', 'at' => '@',
        'bracketleft' => '[', 'backslash' => '\\', 'bracketright' => ']', 'underscore' => '_', 'braceleft' => '{',
        'bar' => '|', 'braceright' => '}', 'endash' => '–', 'emdash' => '—', 'nbspace' => ' ', 'bullet' => '•',
        'quotedblleft' => '“', 'quotedblright' => '”', 'ellipsis' => '…', 'periodcentered' => '·',
    ];

    public static function load(PdfFile $pdf, mixed $ref): self
    {
        $f = new self();
        $d = $pdf->resolve($ref);
        if (!$d instanceof PdfDict) {
            return $f;
        }
        $subtype = self::name($pdf->resolve($d->get('Subtype')));
        $desc = null;
        if ($subtype === 'Type0') {
            $f->twoByte = true;
            $kids = $pdf->resolve($d->get('DescendantFonts'));
            $desc = is_array($kids) ? $pdf->resolve($kids[0] ?? null) : null;
            $enc = $pdf->resolve($d->get('Encoding'));
            if ($enc instanceof PdfName && !str_starts_with($enc->v, 'Identity') && preg_match('/^(?:.*-)?(?:H|V)$/', $enc->v) !== 1) {
                $f->twoByte = false;
            }
            if ($desc instanceof PdfDict) {
                $dw = $pdf->resolve($desc->get('DW'));
                $f->defaultWidth = is_int($dw) || is_float($dw) ? (float) $dw : 1000.0;
                $w = $pdf->resolve($desc->get('W'));
                if (is_array($w)) {
                    $f->cidWidths($pdf, $w);
                }
            }
        } else {
            $first = (int) ($pdf->resolve($d->get('FirstChar')) ?? 0);
            $w = $pdf->resolve($d->get('Widths'));
            if (is_array($w)) {
                foreach ($w as $i => $v) {
                    $f->widths[$first + $i] = (float) $pdf->resolve($v);
                }
            }
            $fd = $pdf->resolve($d->get('FontDescriptor'));
            if ($fd instanceof PdfDict) {
                $mw = $pdf->resolve($fd->get('MissingWidth'));
                if (is_int($mw) || is_float($mw)) {
                    $f->defaultWidth = (float) $mw;
                }
            }
            if ($subtype === 'Type3') {
                $fm = $pdf->resolve($d->get('FontMatrix'));
                if (is_array($fm) && isset($fm[0])) {
                    $f->unit = (float) $pdf->resolve($fm[0]);
                }
            }
            $f->simpleEncoding($pdf, $pdf->resolve($d->get('Encoding')));
        }
        $tu = $pdf->resolve($d->get('ToUnicode'));
        if ($tu instanceof PdfStream) {
            try {
                $f->toUnicode($pdf->streamData($tu));
            } catch (PdfException) {
            }
        }
        return $f;
    }

    private static function name(mixed $v): string
    {
        return $v instanceof PdfName ? $v->v : '';
    }

    private function cidWidths(PdfFile $pdf, array $w): void
    {
        $n = count($w);
        for ($i = 0; $i < $n;) {
            $a = $pdf->resolve($w[$i]);
            $b = $pdf->resolve($w[$i + 1] ?? null);
            if (is_array($b)) {
                foreach ($b as $k => $v) {
                    $this->widths[(int) $a + $k] = (float) $pdf->resolve($v);
                }
                $i += 2;
            } else {
                $c = (float) $pdf->resolve($w[$i + 2] ?? 0);
                for ($code = (int) $a; $code <= (int) $b && $code - (int) $a < 65536; $code++) {
                    $this->widths[$code] = $c;
                }
                $i += 3;
            }
        }
    }

    private function simpleEncoding(PdfFile $pdf, mixed $enc): void
    {
        $base = 'WinAnsiEncoding';
        $diff = null;
        if ($enc instanceof PdfName) {
            $base = $enc->v;
        } elseif ($enc instanceof PdfDict) {
            $b = $pdf->resolve($enc->get('BaseEncoding'));
            if ($b instanceof PdfName) {
                $base = $b->v;
            }
            $diff = $pdf->resolve($enc->get('Differences'));
        }
        for ($c = 32; $c < 256; $c++) {
            $this->encoding[$c] = $c < 128 || $base === 'StandardEncoding'
                ? chr($c)
                : (string) @mb_convert_encoding(chr($c), 'UTF-8', $base === 'MacRomanEncoding' ? 'MacRoman' : 'Windows-1252');
        }
        if ($base === 'StandardEncoding') {
            $this->encoding[39] = '’';
            $this->encoding[96] = '‘';
        }
        if (is_array($diff)) {
            $code = 0;
            foreach ($diff as $v) {
                $v = $pdf->resolve($v);
                if (is_int($v)) {
                    $code = $v;
                } elseif ($v instanceof PdfName) {
                    $this->encoding[$code++] = self::glyph($v->v);
                }
            }
        }
    }

    private static function glyph(string $g): string
    {
        if (isset(self::GLYPHS[$g])) {
            return self::GLYPHS[$g];
        }
        if (strlen($g) === 1) {
            return $g;
        }
        if (preg_match('/^uni([0-9A-Fa-f]{4})/', $g, $m) || preg_match('/^u([0-9A-Fa-f]{4,6})$/', $g, $m)) {
            return (string) mb_chr((int) hexdec($m[1]), 'UTF-8');
        }
        $base = explode('.', $g)[0];
        if ($base !== $g) {
            return self::glyph($base);
        }
        return '';
    }

    private function toUnicode(string $cmap): void
    {
        $lx = new PdfLexer($cmap);
        $ops = [];
        $twoByteSpace = null;
        while (!$lx->eof()) {
            $v = $lx->value(false);
            if (!$v instanceof PdfOp) {
                $ops[] = $v;
                if (count($ops) > 4096) {
                    $ops = array_slice($ops, -4);
                }
                continue;
            }
            switch ($v->v) {
                case 'endcodespacerange':
                    if (isset($ops[0]) && is_string($ops[0])) {
                        $twoByteSpace = strlen($ops[0]) >= 2;
                    }
                    break;
                case 'endbfchar':
                    for ($i = 0; $i + 1 < count($ops); $i += 2) {
                        if (is_string($ops[$i]) && is_string($ops[$i + 1])) {
                            $this->unicode[self::code($ops[$i])] = self::utf16($ops[$i + 1]);
                        }
                    }
                    break;
                case 'endbfrange':
                    for ($i = 0; $i + 2 < count($ops); $i += 3) {
                        [$lo, $hi, $dst] = [$ops[$i], $ops[$i + 1], $ops[$i + 2]];
                        if (!is_string($lo) || !is_string($hi)) {
                            continue;
                        }
                        $a = self::code($lo);
                        $b = min(self::code($hi), $a + 65535);
                        if (is_array($dst)) {
                            foreach ($dst as $k => $u) {
                                if (is_string($u) && $a + $k <= $b) {
                                    $this->unicode[$a + $k] = self::utf16($u);
                                }
                            }
                        } elseif (is_string($dst) && $dst !== '') {
                            $last = ord($dst[strlen($dst) - 1]);
                            $prefix = substr($dst, 0, -1);
                            for ($c = $a; $c <= $b; $c++) {
                                $this->unicode[$c] = self::utf16($prefix . chr(($last + $c - $a) & 0xFF));
                            }
                        }
                    }
                    break;
            }
            $ops = [];
        }
        $this->hasToUnicode = $this->unicode !== [];
        if ($twoByteSpace !== null && !$this->twoByte && $twoByteSpace && $this->widths === []) {
            $this->twoByte = true;
        }
    }

    private static function code(string $bytes): int
    {
        $c = 0;
        $n = strlen($bytes);
        for ($i = 0; $i < $n && $i < 4; $i++) {
            $c = ($c << 8) | ord($bytes[$i]);
        }
        return $c;
    }

    private static function utf16(string $b): string
    {
        if ($b === '') {
            return '';
        }
        if (strlen($b) % 2) {
            $b = "\0" . $b;
        }
        $s = (string) @mb_convert_encoding($b, 'UTF-8', 'UTF-16BE');
        return str_replace("\0", '', $s);
    }

    /**
     * Split a shown string into [text, width in glyph units, isSingleByteSpace] per code.
     * @return list<array{0:string,1:float,2:bool}>
     */
    public function decode(string $bytes): array
    {
        $out = [];
        $n = strlen($bytes);
        $step = $this->twoByte ? 2 : 1;
        for ($i = 0; $i < $n; $i += $step) {
            $code = $this->twoByte ? (ord($bytes[$i]) << 8) | ord($bytes[$i + 1] ?? "\0") : ord($bytes[$i]);
            if ($this->hasToUnicode && isset($this->unicode[$code])) {
                $t = $this->unicode[$code];
            } elseif (!$this->twoByte) {
                $t = $this->encoding[$code] ?? ($code >= 32 && $code < 127 ? chr($code) : '');
            } else {
                $t = '';
            }
            $out[] = [$t, $this->widths[$code] ?? $this->defaultWidth, !$this->twoByte && $code === 32];
        }
        return $out;
    }
}
