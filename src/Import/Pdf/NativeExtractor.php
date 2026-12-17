<?php

declare(strict_types=1);

namespace App\Import\Pdf;

/**
 * Pure-PHP text extraction that keeps a table's layout.
 *
 * Each page's content stream is interpreted (text, graphics-state and form XObject operators) to
 * place every piece of text at its position on the page. Pieces are then grouped into lines by
 * baseline and laid out left to right, with spaces standing for the horizontal gaps, the same way
 * `pdftotext -layout` does. Pages are separated by form feeds. No external program is used, so
 * it works where proc_open and exec are disabled, such as shared cPanel hosting.
 */
final class NativeExtractor implements TextExtractor
{
    private PdfFile $pdf;
    /** @var array<string,PdfFont> */
    private array $fonts = [];
    /**
     * Runs of the current page by text direction (0, 90, 180, 270 degrees), each already turned
     * so that it reads left to right: x0, x1, y, size, text.
     * @var array<int,list<array{0:float,1:float,2:float,3:float,4:string}>>
     */
    private array $runs = [];
    private int $formDepth = 0;

    public function name(): string
    {
        return 'built-in PHP reader';
    }

    public function available(): bool
    {
        return function_exists('gzuncompress') && function_exists('mb_convert_encoding');
    }

    public function extract(string $path, ?callable $progress = null): string
    {
        $this->pdf = new PdfFile($path);
        $pages = $this->pdf->pages();
        $out = [];
        foreach ($pages as $i => $page) {
            $this->runs = [];
            $this->fonts = [];
            // Page /Rotate only turns the display. Text direction is judged from the text itself.
            $ctm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
            try {
                $content = $this->pdf->pageContent($page['dict']);
            } catch (PdfException) {
                $content = '';
            }
            $this->run($content, $page['resources'], $ctm);
            unset($content);
            $out[] = self::layout($this->dominantRuns());
            if ($progress) {
                $progress($i + 1, count($pages));
            }
        }
        $this->runs = [];
        $this->fonts = [];
        return implode("\f", $out) . "\f";
    }

    // ------------------------------------------------------------------ content interpreter

    private function run(string $content, ?PdfDict $res, array $ctm): void
    {
        $lx = new PdfLexer($content);
        $ops = [];
        $stack = [];
        $gs = ['ctm' => $ctm, 'font' => null, 'fs' => 0.0, 'tc' => 0.0, 'tw' => 0.0, 'th' => 1.0, 'tl' => 0.0, 'rise' => 0.0];
        $tm = $tlm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        while (true) {
            $v = $lx->value(false);
            if (!$v instanceof PdfOp) {
                $ops[] = $v;
                if (count($ops) > 64) {
                    array_shift($ops);
                }
                continue;
            }
            $op = $v->v;
            if ($op === '') {
                break;
            }
            switch ($op) {
                case 'q':
                    if (count($stack) < 256) {
                        $stack[] = $gs;
                    }
                    break;
                case 'Q':
                    if ($stack !== []) {
                        $gs = array_pop($stack);
                    }
                    break;
                case 'cm':
                    if (count($ops) >= 6) {
                        $gs['ctm'] = self::mul(self::nums(array_slice($ops, -6)), $gs['ctm']);
                    }
                    break;
                case 'BT':
                    $tm = $tlm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
                    break;
                case 'Tf':
                    if (count($ops) >= 2) {
                        $name = $ops[count($ops) - 2];
                        $gs['font'] = $name instanceof PdfName ? $this->font($res, $name->v) : null;
                        $gs['fs'] = (float) $ops[count($ops) - 1];
                    }
                    break;
                case 'Tc':
                    $gs['tc'] = (float) (end($ops) ?: 0);
                    break;
                case 'Tw':
                    $gs['tw'] = (float) (end($ops) ?: 0);
                    break;
                case 'Tz':
                    $gs['th'] = (float) (end($ops) ?: 100) / 100;
                    break;
                case 'TL':
                    $gs['tl'] = (float) (end($ops) ?: 0);
                    break;
                case 'Ts':
                    $gs['rise'] = (float) (end($ops) ?: 0);
                    break;
                case 'Td':
                case 'TD':
                    if (count($ops) >= 2) {
                        [$tx, $ty] = self::nums(array_slice($ops, -2));
                        if ($op === 'TD') {
                            $gs['tl'] = -$ty;
                        }
                        $tlm = self::mul([1.0, 0.0, 0.0, 1.0, $tx, $ty], $tlm);
                        $tm = $tlm;
                    }
                    break;
                case 'Tm':
                    if (count($ops) >= 6) {
                        $tm = $tlm = self::nums(array_slice($ops, -6));
                    }
                    break;
                case 'T*':
                    $tlm = self::mul([1.0, 0.0, 0.0, 1.0, 0.0, -$gs['tl']], $tlm);
                    $tm = $tlm;
                    break;
                case 'Tj':
                    if (is_string(end($ops))) {
                        $this->show(end($ops), $gs, $tm);
                    }
                    break;
                case "'":
                case '"':
                    if ($op === '"' && count($ops) >= 3) {
                        $gs['tw'] = (float) $ops[count($ops) - 3];
                        $gs['tc'] = (float) $ops[count($ops) - 2];
                    }
                    $tlm = self::mul([1.0, 0.0, 0.0, 1.0, 0.0, -$gs['tl']], $tlm);
                    $tm = $tlm;
                    if (is_string(end($ops))) {
                        $this->show(end($ops), $gs, $tm);
                    }
                    break;
                case 'TJ':
                    $arr = end($ops);
                    if (is_array($arr)) {
                        foreach ($arr as $el) {
                            if (is_string($el)) {
                                $this->show($el, $gs, $tm);
                            } elseif (is_int($el) || is_float($el)) {
                                $tx = -$el / 1000 * $gs['fs'] * $gs['th'];
                                $tm = self::mul([1.0, 0.0, 0.0, 1.0, $tx, 0.0], $tm);
                            }
                        }
                    }
                    break;
                case 'Do':
                    $name = end($ops);
                    if ($name instanceof PdfName) {
                        $this->form($res, $name->v, $gs['ctm']);
                    }
                    break;
                case 'BI':
                    $lx->skipInlineImage();
                    break;
            }
            $ops = [];
        }
    }

    private function font(?PdfDict $res, string $name): ?PdfFont
    {
        $fonts = $res ? $this->pdf->resolve($res->get('Font')) : null;
        $ref = $fonts instanceof PdfDict ? $fonts->get($name) : null;
        if ($ref === null) {
            return null;
        }
        $key = $ref instanceof PdfRef ? 'r' . $ref->num : 'd' . spl_object_id($fonts) . $name;
        return $this->fonts[$key] ??= PdfFont::load($this->pdf, $ref);
    }

    private function form(?PdfDict $res, string $name, array $ctm): void
    {
        if ($this->formDepth >= 8 || !$res) {
            return;
        }
        $xo = $this->pdf->resolve($res->get('XObject'));
        $st = $xo instanceof PdfDict ? $this->pdf->resolve($xo->get($name)) : null;
        if (!$st instanceof PdfStream) {
            return;
        }
        $sub = $this->pdf->resolve($st->dict->get('Subtype'));
        if (!$sub instanceof PdfName || $sub->v !== 'Form') {
            return;
        }
        $m = $this->pdf->resolve($st->dict->get('Matrix'));
        if (is_array($m) && count($m) === 6) {
            $ctm = self::mul(self::nums(array_map(fn ($v) => $this->pdf->resolve($v), $m)), $ctm);
        }
        $r = $this->pdf->resolve($st->dict->get('Resources'));
        try {
            $data = $this->pdf->streamData($st);
        } catch (PdfException) {
            return;
        }
        $this->formDepth++;
        $this->run($data, $r instanceof PdfDict ? $r : $res, $ctm);
        $this->formDepth--;
    }

    /** Record one shown string and move the text matrix past it. */
    private function show(string $bytes, array $gs, array &$tm): void
    {
        $font = $gs['font'];
        if (!$font instanceof PdfFont || $bytes === '') {
            return;
        }
        $fs = $gs['fs'];
        $trm = self::mul([$fs * $gs['th'], 0.0, 0.0, $fs, 0.0, $gs['rise']], self::mul($tm, $gs['ctm']));
        $text = '';
        $adv = 0.0;
        foreach ($font->decode($bytes) as [$t, $w, $isSpace]) {
            $text .= $t;
            $adv += ($w * $font->unit * $fs + $gs['tc'] + ($isSpace ? $gs['tw'] : 0.0)) * $gs['th'];
        }
        $tm = self::mul([1.0, 0.0, 0.0, 1.0, $adv, 0.0], $tm);
        $size = hypot($trm[2], $trm[3]);
        $text = str_replace(["\t", "\r", "\n", "\xC2\xA0"], ' ', $text);
        if ($size < 0.5 || $text === '') {
            return;
        }
        // Which way the baseline runs. Sideways pages (and text turned on a page) are read in
        // their own direction; the page keeps whichever direction holds most of its text.
        $len = hypot($trm[0], $trm[1]);
        if ($len <= 0) {
            return;
        }
        [$dx, $dy] = [$trm[0] / $len, $trm[1] / $len];
        if (abs($dx) >= 0.95) {
            $dir = $dx > 0 ? 0 : 180;
        } elseif (abs($dy) >= 0.95) {
            $dir = $dy > 0 ? 90 : 270;
        } else {
            return; // slanted text is never part of a table row
        }
        $end = self::mul($tm, $gs['ctm']);
        [$x0, $y0] = self::turn($dir, $trm[4], $trm[5]);
        [$x1] = self::turn($dir, $end[4], $end[5]);
        $this->runs[$dir][] = [$x0, max($x0, $x1), $y0, $size, $text];
    }

    /** Turn a point so that text running in direction $dir reads left to right. */
    private static function turn(int $dir, float $x, float $y): array
    {
        return match ($dir) {
            90 => [$y, -$x],
            180 => [-$x, -$y],
            270 => [-$y, $x],
            default => [$x, $y],
        };
    }

    /** @return list<array{0:float,1:float,2:float,3:float,4:string}> */
    private function dominantRuns(): array
    {
        $best = [];
        $bestChars = -1;
        foreach ($this->runs as $runs) {
            $chars = 0;
            foreach ($runs as $r) {
                $chars += strlen($r[4]);
            }
            if ($chars > $bestChars) {
                [$best, $bestChars] = [$runs, $chars];
            }
        }
        return $best;
    }

    private static function nums(array $a): array
    {
        return array_map(fn ($v) => is_int($v) || is_float($v) ? (float) $v : 0.0, array_values($a));
    }

    /** Multiply two PDF matrices [a b c d e f]: m1 x m2. */
    private static function mul(array $m1, array $m2): array
    {
        return [
            $m1[0] * $m2[0] + $m1[1] * $m2[2],
            $m1[0] * $m2[1] + $m1[1] * $m2[3],
            $m1[2] * $m2[0] + $m1[3] * $m2[2],
            $m1[2] * $m2[1] + $m1[3] * $m2[3],
            $m1[4] * $m2[0] + $m1[5] * $m2[2] + $m2[4],
            $m1[4] * $m2[1] + $m1[5] * $m2[3] + $m2[5],
        ];
    }

    // ------------------------------------------------------------------ layout

    /**
     * Turn positioned runs into lines of text. Runs whose baselines are close share a line;
     * within a line, text keeps its horizontal position in character columns.
     * @param list<array{0:float,1:float,2:float,3:float,4:string}> $runs
     */
    public static function layout(array $runs): string
    {
        if ($runs === []) {
            return '';
        }
        // Character width: the typical advance per character on this page.
        $per = [];
        foreach ($runs as $r) {
            $n = mb_strlen(trim($r[4]));
            if ($n >= 2 && $r[1] > $r[0]) {
                $per[] = ($r[1] - $r[0]) / mb_strlen($r[4]);
            }
        }
        sort($per);
        $cw = $per !== [] ? $per[intdiv(count($per), 2)] : 5.0;
        $cw = max($cw, 0.5);

        usort($runs, fn ($a, $b) => $b[2] <=> $a[2] ?: $a[0] <=> $b[0]);
        $lines = [];
        $cur = [];
        $anchorY = $anchorSize = 0.0;
        foreach ($runs as $r) {
            if ($cur !== [] && $anchorY - $r[2] > 0.5 * max($anchorSize, $r[3])) {
                $lines[] = $cur;
                $cur = [];
            }
            if ($cur === []) {
                [$anchorY, $anchorSize] = [$r[2], $r[3]];
            }
            $cur[] = $r;
        }
        $lines[] = $cur;

        $minX = min(array_column($runs, 0));
        $out = [];
        $prevY = null;
        foreach ($lines as $line) {
            usort($line, fn ($a, $b) => $a[0] <=> $b[0]);
            // Join pieces that touch (a word split by kerning) before placing them.
            $merged = [];
            foreach ($line as $r) {
                $last = count($merged) - 1;
                if ($last >= 0 && $r[0] - $merged[$last][1] < 0.25 * $cw && $r[0] >= $merged[$last][0]) {
                    $merged[$last][1] = max($merged[$last][1], $r[1]);
                    $merged[$last][4] .= $r[4];
                    continue;
                }
                $merged[] = $r;
            }
            $s = '';
            $len = 0;
            foreach ($merged as $r) {
                $col = (int) round(($r[0] - $minX) / $cw);
                $text = rtrim($r[4]);
                $lead = strlen($text) - strlen(ltrim($text));
                $text = ltrim($text);
                if ($text === '') {
                    continue;
                }
                $col += $lead;
                if ($len > 0) {
                    $col = max($col, $len + 1);
                }
                $s .= str_repeat(' ', max(0, $col - $len)) . $text;
                $len = max($col, $len) + mb_strlen($text);
            }
            $y = $line[0][2];
            // Keep large vertical gaps as blank lines, as pdftotext does.
            if ($prevY !== null && $prevY - $y > 2.2 * $line[0][3]) {
                $out[] = '';
            }
            $prevY = $y;
            $out[] = $s;
        }
        return implode("\n", $out) . "\n";
    }
}
