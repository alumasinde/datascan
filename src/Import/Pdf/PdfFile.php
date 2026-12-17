<?php

declare(strict_types=1);

namespace App\Import\Pdf;

/**
 * A small, read-only PDF object reader written in plain PHP.
 *
 * It reads only what text extraction needs (the page tree, content streams, fonts and form
 * XObjects) and loads objects on demand, so a large tagged PDF does not pull its whole
 * structure tree into memory. Supports classic and stream cross-reference tables, object
 * streams, incremental updates and the Flate, LZW-free subset of filters PDF writers use for
 * text (FlateDecode with PNG/TIFF predictors, ASCIIHex, ASCII85, RunLength). Encrypted files are
 * refused with a clear message.
 */
final class PdfFile
{
    private string $s;
    private int $len;
    /** @var array<int,array{0:int,1:int,2:int}> obj => [type(1 offset, 2 in stream), a, b] */
    private array $xref = [];
    private ?PdfDict $trailer = null;
    /** @var array<int,mixed> */
    private array $cache = [];
    /** @var array<int,array{first:int,offsets:array<int,int>,data:string}> small cache of decoded object streams */
    private array $objStm = [];
    private bool $rebuilt = false;

    public function __construct(string $path)
    {
        $s = @file_get_contents($path);
        if ($s === false) {
            throw new PdfException("Could not read $path");
        }
        $start = strpos(substr($s, 0, 1024), '%PDF-');
        if ($start === false) {
            throw new PdfException('This is not a PDF file.');
        }
        $this->s = $s;
        $this->len = strlen($s);
        try {
            $this->readXref();
        } catch (PdfException) {
            $this->rebuildXref();
        }
        if ($this->trailer === null || !($this->trailer->get('Root') instanceof PdfRef)) {
            $this->rebuildXref();
        }
        if ($this->trailer?->get('Encrypt') !== null) {
            throw new PdfException('The PDF is password-protected or encrypted.');
        }
    }

    // ------------------------------------------------------------------ pages

    /**
     * Pages in order, each with its inherited resources, content and rotation.
     * @return list<array{dict:PdfDict,resources:?PdfDict,rotate:int,box:array}>
     */
    public function pages(): array
    {
        $root = $this->resolve($this->trailer?->get('Root'));
        if (!$root instanceof PdfDict) {
            throw new PdfException('The PDF has no document catalog.');
        }
        $out = [];
        $this->walkPages($this->resolve($root->get('Pages')), null, 0, null, $out, []);
        if ($out === [] && !$this->rebuilt) {
            // A damaged page tree: retry with a cross-reference rebuilt by scanning the file.
            $this->rebuildXref();
            return $this->pages();
        }
        return $out;
    }

    private function walkPages(mixed $node, ?PdfDict $res, int $rotate, ?array $box, array &$out, array $seen): void
    {
        if (!$node instanceof PdfDict || count($seen) > 64) {
            return;
        }
        $id = spl_object_id($node);
        if (isset($seen[$id])) {
            return;
        }
        $seen[$id] = true;
        $r = $this->resolve($node->get('Resources'));
        if ($r instanceof PdfDict) {
            $res = $r;
        }
        $rot = $this->resolve($node->get('Rotate'));
        if (is_int($rot) || is_float($rot)) {
            $rotate = (int) $rot;
        }
        $mb = $this->resolve($node->get('MediaBox'));
        if (is_array($mb) && count($mb) === 4) {
            $box = array_map(fn ($v) => (float) $this->resolve($v), $mb);
        }
        $kids = $this->resolve($node->get('Kids'));
        $type = $this->resolve($node->get('Type'));
        if (is_array($kids) && !($type instanceof PdfName && $type->v === 'Page')) {
            foreach ($kids as $k) {
                $this->walkPages($this->resolve($k), $res, $rotate, $box, $out, $seen);
            }
            return;
        }
        $out[] = ['dict' => $node, 'resources' => $res, 'rotate' => (($rotate % 360) + 360) % 360, 'box' => $box ?? [0, 0, 612, 792]];
    }

    /** The decoded content of a page (several content streams are joined). */
    public function pageContent(PdfDict $page): string
    {
        $c = $this->resolve($page->get('Contents'));
        if ($c instanceof PdfStream) {
            return $this->streamData($c);
        }
        $parts = [];
        if (is_array($c)) {
            foreach ($c as $part) {
                $p = $this->resolve($part);
                if ($p instanceof PdfStream) {
                    $parts[] = $this->streamData($p);
                }
            }
        }
        return implode("\n", $parts);
    }

    // ------------------------------------------------------------------ objects

    public function resolve(mixed $v, int $depth = 0): mixed
    {
        while ($v instanceof PdfRef && $depth++ < 32) {
            $v = $this->object($v->num);
        }
        return $v;
    }

    public function object(int $num): mixed
    {
        if (array_key_exists($num, $this->cache)) {
            return $this->cache[$num];
        }
        $this->cache[$num] = null; // guards against reference loops
        $e = $this->xref[$num] ?? null;
        $val = null;
        if ($e !== null) {
            try {
                $val = $e[0] === 1 ? $this->objectAt($e[1], $num) : $this->objectInStream($e[1], $e[2], $num);
            } catch (PdfException) {
                $val = null;
            }
        }
        // Content streams can be large: keep dictionaries, not stream bytes, in the cache.
        $this->cache[$num] = $val;
        return $val;
    }

    private function objectAt(int $off, int $num): mixed
    {
        if (!preg_match('/\G\s*(\d+)\s+(\d+)\s+obj\b/', $this->s, $m, 0, $off)) {
            // Offsets in some files are a few bytes out: look nearby.
            $near = strpos($this->s, "$num 0 obj", max(0, $off - 64));
            if ($near === false || $near > $off + 64) {
                throw new PdfException("Object $num not found");
            }
            $off = $near;
            preg_match('/\G\s*(\d+)\s+(\d+)\s+obj\b/', $this->s, $m, 0, $off);
        }
        $lx = new PdfLexer($this->s, $off + strlen($m[0]));
        $val = $lx->value();
        if ($val instanceof PdfDict && $lx->peekKeyword('stream')) {
            $p = $lx->pos;
            // "stream" is followed by CRLF or LF.
            if (($this->s[$p] ?? '') === "\r") {
                $p++;
            }
            if (($this->s[$p] ?? '') === "\n") {
                $p++;
            }
            $length = $this->resolve($val->get('Length'));
            $length = is_int($length) || is_float($length) ? (int) $length : -1;
            if ($length < 0 || $p + $length > $this->len || !$this->endstreamNear($p + $length)) {
                $end = strpos($this->s, 'endstream', $p);
                $length = $end === false ? $this->len - $p : $end - $p;
                $length = strlen(rtrim(substr($this->s, $p, $length), "\r\n"));
            }
            return new PdfStream($val, $p, $length);
        }
        return $val;
    }

    private function endstreamNear(int $p): bool
    {
        return preg_match('/\G\s*endstream/', $this->s, $m, 0, $p) === 1;
    }

    private function objectInStream(int $stmNum, int $index, int $num): mixed
    {
        if (!isset($this->objStm[$stmNum])) {
            $stm = $this->object($stmNum);
            if (!$stm instanceof PdfStream) {
                throw new PdfException("Object stream $stmNum missing");
            }
            $data = $this->streamData($stm);
            $n = (int) $this->resolve($stm->dict->get('N'));
            $first = (int) $this->resolve($stm->dict->get('First'));
            $lx = new PdfLexer($data, 0);
            $offsets = [];
            for ($i = 0; $i < $n; $i++) {
                $o = $lx->value();
                $at = $lx->value();
                if (!is_int($o) || !is_int($at)) {
                    break;
                }
                $offsets[$o] = $at;
            }
            if (count($this->objStm) >= 6) {
                array_shift($this->objStm);
            }
            $this->objStm[$stmNum] = ['first' => $first, 'offsets' => $offsets, 'data' => $data];
        }
        $os = $this->objStm[$stmNum];
        if (!isset($os['offsets'][$num])) {
            throw new PdfException("Object $num not in stream $stmNum");
        }
        return (new PdfLexer($os['data'], $os['first'] + $os['offsets'][$num]))->value();
    }

    // ------------------------------------------------------------------ streams

    public function streamData(PdfStream $st): string
    {
        $data = substr($this->s, $st->offset, $st->length);
        $filters = $this->resolve($st->dict->get('Filter'));
        $parms = $this->resolve($st->dict->get('DecodeParms'));
        if ($filters === null) {
            return $data;
        }
        $filters = is_array($filters) ? $filters : [$filters];
        $parms = is_array($parms) ? $parms : [$parms];
        foreach ($filters as $i => $f) {
            $f = $this->resolve($f);
            $name = $f instanceof PdfName ? $f->v : '';
            $p = $this->resolve($parms[$i] ?? null);
            $data = match ($name) {
                'FlateDecode', 'Fl' => $this->predict($this->inflate($data), $p),
                'ASCIIHexDecode', 'AHx' => (string) hex2bin(strlen($h = preg_replace('/[^0-9A-Fa-f]/', '', strstr($data . '>', '>', true))) % 2 ? $h . '0' : $h),
                'ASCII85Decode', 'A85' => self::ascii85($data),
                'RunLengthDecode', 'RL' => self::runLength($data),
                default => throw new PdfException("Unsupported PDF filter $name"),
            };
        }
        return $data;
    }

    private function inflate(string $data): string
    {
        $out = @gzuncompress($data);
        if ($out === false) {
            $out = @gzinflate(substr($data, 2));
        }
        if ($out === false) {
            // A truncated stream: take what inflates.
            $ctx = inflate_init(ZLIB_ENCODING_DEFLATE);
            $out = $ctx === false ? false : @inflate_add($ctx, substr($data, 2), ZLIB_SYNC_FLUSH);
        }
        if ($out === false) {
            throw new PdfException('A compressed stream in the PDF is damaged.');
        }
        return $out;
    }

    private function predict(string $data, mixed $p): string
    {
        if (!$p instanceof PdfDict) {
            return $data;
        }
        $pred = (int) ($this->resolve($p->get('Predictor')) ?? 1);
        if ($pred < 10) {
            return $data; // TIFF predictor 2 is not used for text or cross-reference streams
        }
        $cols = (int) ($this->resolve($p->get('Columns')) ?? 1);
        $colors = (int) ($this->resolve($p->get('Colors')) ?? 1);
        $bpc = (int) ($this->resolve($p->get('BitsPerComponent')) ?? 8);
        $bpp = max(1, intdiv($colors * $bpc, 8));
        $row = intdiv($cols * $colors * $bpc + 7, 8);
        $out = '';
        $prev = str_repeat("\0", $row);
        $n = strlen($data);
        for ($i = 0; $i + $row < $n + 1 && $i < $n; $i += $row + 1) {
            $type = ord($data[$i]);
            $cur = substr($data, $i + 1, $row);
            $cur = str_pad($cur, $row, "\0");
            $r = '';
            for ($j = 0; $j < $row; $j++) {
                $x = ord($cur[$j]);
                $a = $j >= $bpp ? ord($r[$j - $bpp]) : 0;
                $b = ord($prev[$j]);
                $c = $j >= $bpp ? ord($prev[$j - $bpp]) : 0;
                $v = match ($type) {
                    1 => $x + $a,
                    2 => $x + $b,
                    3 => $x + intdiv($a + $b, 2),
                    4 => $x + self::paeth($a, $b, $c),
                    default => $x,
                };
                $r .= chr($v & 0xFF);
            }
            $out .= $r;
            $prev = $r;
        }
        return $out;
    }

    private static function paeth(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);
        return $pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c);
    }

    private static function ascii85(string $d): string
    {
        $d = preg_replace('/\s+/', '', $d);
        if (str_starts_with($d, '<~')) {
            $d = substr($d, 2);
        }
        $end = strpos($d, '~>');
        if ($end !== false) {
            $d = substr($d, 0, $end);
        }
        $out = '';
        $tuple = [];
        $n = strlen($d);
        for ($i = 0; $i < $n; $i++) {
            if ($d[$i] === 'z' && $tuple === []) {
                $out .= "\0\0\0\0";
                continue;
            }
            $tuple[] = ord($d[$i]) - 33;
            if (count($tuple) === 5) {
                $v = (((($tuple[0] * 85 + $tuple[1]) * 85 + $tuple[2]) * 85 + $tuple[3]) * 85 + $tuple[4]);
                $out .= pack('N', $v & 0xFFFFFFFF);
                $tuple = [];
            }
        }
        if ($tuple !== []) {
            $k = count($tuple);
            $tuple = array_pad($tuple, 5, 84);
            $v = (((($tuple[0] * 85 + $tuple[1]) * 85 + $tuple[2]) * 85 + $tuple[3]) * 85 + $tuple[4]);
            $out .= substr(pack('N', $v & 0xFFFFFFFF), 0, $k - 1);
        }
        return $out;
    }

    private static function runLength(string $d): string
    {
        $out = '';
        $n = strlen($d);
        for ($i = 0; $i < $n;) {
            $l = ord($d[$i++]);
            if ($l === 128) {
                break;
            }
            if ($l < 128) {
                $out .= substr($d, $i, $l + 1);
                $i += $l + 1;
            } else {
                $out .= str_repeat($d[$i] ?? '', 257 - $l);
                $i++;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ cross-reference

    private function readXref(): void
    {
        $tail = substr($this->s, -2048);
        $p = strrpos($tail, 'startxref');
        if ($p === false || !preg_match('/startxref\s+(\d+)/', substr($tail, $p), $m)) {
            throw new PdfException('No startxref');
        }
        $off = (int) $m[1];
        $seen = [];
        while ($off > 0 && $off < $this->len && !isset($seen[$off]) && count($seen) < 64) {
            $seen[$off] = true;
            $dict = $this->readXrefSection($off);
            $this->trailer ??= $dict;
            $hybrid = $this->resolveDirect($dict->get('XRefStm'));
            if (is_int($hybrid) && !isset($seen[$hybrid])) {
                $seen[$hybrid] = true;
                $this->readXrefSection($hybrid);
            }
            $prev = $this->resolveDirect($dict->get('Prev'));
            $off = is_int($prev) ? $prev : 0;
        }
        if ($this->xref === []) {
            throw new PdfException('Empty cross-reference');
        }
    }

    private function resolveDirect(mixed $v): mixed
    {
        return $v instanceof PdfRef ? null : $v;
    }

    private function readXrefSection(int $off): PdfDict
    {
        if (preg_match('/\G\s*xref\b/', $this->s, $m, 0, $off)) {
            $p = $off + strlen($m[0]);
            while (preg_match('/\G\s*(\d+)\s+(\d+)[ \t]*\r?\n?/', $this->s, $mm, 0, $p)) {
                $p += strlen($mm[0]);
                $start = (int) $mm[1];
                $count = (int) $mm[2];
                for ($i = 0; $i < $count; $i++) {
                    if (!preg_match('/\G\s*(\d{1,10})\s+(\d{1,5})\s+([fn])/', $this->s, $e, 0, $p)) {
                        break 2;
                    }
                    $p += strlen($e[0]);
                    $num = $start + $i;
                    if ($e[3] === 'n' && !isset($this->xref[$num]) && (int) $e[1] > 0) {
                        $this->xref[$num] = [1, (int) $e[1], 0];
                    }
                }
            }
            if (!preg_match('/\G\s*trailer\b/', $this->s, $t, 0, $p)) {
                throw new PdfException('No trailer');
            }
            $d = (new PdfLexer($this->s, $p + strlen($t[0])))->value();
            if (!$d instanceof PdfDict) {
                throw new PdfException('Bad trailer');
            }
            return $d;
        }
        // A cross-reference stream.
        $obj = $this->objectAt($off, 0);
        if (!$obj instanceof PdfStream) {
            throw new PdfException('Bad cross-reference stream');
        }
        $d = $obj->dict;
        $w = $d->get('W');
        if (!is_array($w) || count($w) !== 3) {
            throw new PdfException('Bad cross-reference stream widths');
        }
        $w = array_map('intval', $w);
        $index = $d->get('Index');
        $size = (int) $d->get('Size');
        $index = is_array($index) ? array_map('intval', $index) : [0, $size];
        $data = $this->streamData($obj);
        $rowLen = $w[0] + $w[1] + $w[2];
        $p = 0;
        $n = strlen($data);
        for ($k = 0; $k + 1 < count($index); $k += 2) {
            for ($i = 0; $i < $index[$k + 1] && $p + $rowLen <= $n; $i++, $p += $rowLen) {
                $f = [0, 0, 0];
                $q = $p;
                foreach ($w as $j => $wl) {
                    $v = 0;
                    for ($b = 0; $b < $wl; $b++) {
                        $v = ($v << 8) | ord($data[$q++]);
                    }
                    $f[$j] = $v;
                }
                $type = $w[0] === 0 ? 1 : $f[0];
                $num = $index[$k] + $i;
                if (($type === 1 || $type === 2) && !isset($this->xref[$num])) {
                    $this->xref[$num] = [$type, $f[1], $f[2]];
                }
            }
        }
        return $d;
    }

    /** For damaged files: find every "n g obj" and the last trailer or catalog. */
    private function rebuildXref(): void
    {
        $this->rebuilt = true;
        $this->xref = [];
        $this->cache = [];
        $this->objStm = [];
        preg_match_all('/(?<![0-9])(\d+)\s+(\d+)\s+obj\b/', $this->s, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[1] as $i => [$num]) {
            $this->xref[(int) $num] = [1, $m[0][$i][1], 0];
        }
        // Objects inside object streams.
        foreach ($this->xref as $num => [$t, $off]) {
            if (!preg_match('/\G\s*\d+\s+\d+\s+obj\s*<<[^>]{0,200}\/Type\s*\/ObjStm/', $this->s, $x, 0, $off)) {
                continue;
            }
            try {
                $st = $this->objectAt($off, $num);
                if ($st instanceof PdfStream) {
                    $data = $this->streamData($st);
                    $lx = new PdfLexer($data, 0);
                    $n = (int) $st->dict->get('N');
                    for ($i = 0; $i < $n; $i++) {
                        $o = $lx->value();
                        $lx->value();
                        if (is_int($o) && !isset($this->xref[$o])) {
                            $this->xref[$o] = [2, $num, $i];
                        }
                    }
                }
            } catch (PdfException) {
            }
        }
        $trailer = null;
        if (preg_match_all('/trailer\s*<</', $this->s, $t, PREG_OFFSET_CAPTURE)) {
            $last = end($t[0]);
            $trailer = (new PdfLexer($this->s, $last[1] + 7))->value();
        }
        if (!$trailer instanceof PdfDict || !$trailer->get('Root')) {
            foreach (array_keys($this->xref) as $num) {
                $o = $this->object($num);
                $d = $o instanceof PdfStream ? $o->dict : $o;
                if ($d instanceof PdfDict && $d->get('Root') instanceof PdfRef) {
                    $trailer = $d;
                }
                $type = $d instanceof PdfDict ? $d->get('Type') : null;
                if ($type instanceof PdfName && $type->v === 'Catalog') {
                    $trailer = new PdfDict(['Root' => new PdfRef($num, 0)]);
                    break;
                }
            }
            $this->cache = [];
        }
        $this->trailer = $trailer instanceof PdfDict ? $trailer : null;
        if ($this->trailer === null) {
            throw new PdfException('The PDF is damaged: its document catalog could not be found.');
        }
    }
}
