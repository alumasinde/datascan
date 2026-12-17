<?php

declare(strict_types=1);

namespace App\Import\Pdf;

/**
 * Tokeniser for PDF object syntax and content streams. Works in place on one string with a
 * moving offset, so nothing is copied.
 */
final class PdfLexer
{
    private const WS = "\x00\t\n\x0C\r ";
    private const DELIM = "\x00\t\n\x0C\r ()<>[]{}/%";

    public int $pos;
    private int $len;

    public function __construct(private readonly string $s, int $pos = 0)
    {
        $this->pos = $pos;
        $this->len = strlen($s);
    }

    public function eof(): bool
    {
        $this->skip();
        return $this->pos >= $this->len;
    }

    private function skip(): void
    {
        while ($this->pos < $this->len) {
            $this->pos += strspn($this->s, self::WS, $this->pos);
            if ($this->pos < $this->len && $this->s[$this->pos] === '%') {
                $this->pos += strcspn($this->s, "\r\n", $this->pos);
                continue;
            }
            break;
        }
    }

    public function peekKeyword(string $kw): bool
    {
        $this->skip();
        if (substr_compare($this->s, $kw, $this->pos, strlen($kw)) === 0) {
            $this->pos += strlen($kw);
            return true;
        }
        return false;
    }

    /**
     * The next value. Content-stream operators and bare keywords come back as PdfOp.
     * Returns PdfOp('') at the end of the input.
     */
    public function value(bool $refs = true): mixed
    {
        $this->skip();
        if ($this->pos >= $this->len) {
            return new PdfOp('');
        }
        $s = $this->s;
        $c = $s[$this->pos];
        if ($c === '/') {
            $n = strcspn($s, self::DELIM, $this->pos + 1);
            $name = substr($s, $this->pos + 1, $n);
            $this->pos += $n + 1;
            if (str_contains($name, '#')) {
                $name = (string) preg_replace_callback('/#([0-9A-Fa-f]{2})/', fn ($m) => chr(hexdec($m[1])), $name);
            }
            return new PdfName($name);
        }
        if ($c === '(') {
            return $this->literal();
        }
        if ($c === '<') {
            if (($s[$this->pos + 1] ?? '') === '<') {
                $this->pos += 2;
                $d = [];
                while (true) {
                    $this->skip();
                    if ($this->pos >= $this->len) {
                        break;
                    }
                    if ($s[$this->pos] === '>' && ($s[$this->pos + 1] ?? '') === '>') {
                        $this->pos += 2;
                        break;
                    }
                    $k = $this->value($refs);
                    if (!$k instanceof PdfName) {
                        if ($k instanceof PdfOp && $k->v === '') {
                            break;
                        }
                        continue; // junk inside a dictionary: skip it
                    }
                    $d[$k->v] = $this->value($refs);
                }
                return new PdfDict($d);
            }
            $end = strpos($s, '>', $this->pos);
            $end = $end === false ? $this->len : $end;
            $hex = preg_replace('/[^0-9A-Fa-f]/', '', substr($s, $this->pos + 1, $end - $this->pos - 1));
            $this->pos = $end + 1;
            if (strlen($hex) % 2) {
                $hex .= '0';
            }
            return (string) hex2bin($hex);
        }
        if ($c === '[') {
            $this->pos++;
            $a = [];
            while (true) {
                $this->skip();
                if ($this->pos >= $this->len) {
                    break;
                }
                if ($s[$this->pos] === ']') {
                    $this->pos++;
                    break;
                }
                $v = $this->value($refs);
                if ($v instanceof PdfOp && $v->v === '') {
                    break;
                }
                $a[] = $v;
            }
            return $a;
        }
        if ($c === ']' || $c === '>' || $c === ')' || $c === '{' || $c === '}') {
            $this->pos++;
            return new PdfOp($c);
        }
        if (preg_match('/\G[+-]?(?:\d+\.?\d*|\.\d+)/', $s, $m, 0, $this->pos)) {
            $this->pos += strlen($m[0]);
            $isInt = !str_contains($m[0], '.');
            if ($isInt && $refs && preg_match('/\G\s+(\d+)\s+R(?![A-Za-z0-9])/', $s, $r, 0, $this->pos)) {
                $this->pos += strlen($r[0]);
                return new PdfRef((int) $m[0], (int) $r[1]);
            }
            return $isInt ? (int) $m[0] : (float) $m[0];
        }
        $n = strcspn($s, self::DELIM, $this->pos);
        if ($n === 0) {
            $this->pos++;
            return new PdfOp($c);
        }
        $kw = substr($s, $this->pos, $n);
        $this->pos += $n;
        return match ($kw) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => new PdfOp($kw),
        };
    }

    private function literal(): string
    {
        $s = $this->s;
        $p = $this->pos + 1;
        $depth = 1;
        $out = '';
        while ($p < $this->len) {
            $n = strcspn($s, '()\\', $p);
            $out .= substr($s, $p, $n);
            $p += $n;
            if ($p >= $this->len) {
                break;
            }
            $c = $s[$p++];
            if ($c === '(') {
                $depth++;
                $out .= '(';
            } elseif ($c === ')') {
                if (--$depth === 0) {
                    break;
                }
                $out .= ')';
            } else {
                $e = $s[$p++] ?? '';
                switch ($e) {
                    case 'n': $out .= "\n"; break;
                    case 'r': $out .= "\r"; break;
                    case 't': $out .= "\t"; break;
                    case 'b': $out .= "\x08"; break;
                    case 'f': $out .= "\x0C"; break;
                    case "\r":
                        if (($s[$p] ?? '') === "\n") {
                            $p++;
                        }
                        break;
                    case "\n":
                        break;
                    default:
                        if ($e >= '0' && $e <= '7') {
                            $oct = $e;
                            for ($k = 0; $k < 2 && ($s[$p] ?? '') >= '0' && ($s[$p] ?? '') <= '7'; $k++) {
                                $oct .= $s[$p++];
                            }
                            $out .= chr(octdec($oct) & 0xFF);
                        } else {
                            $out .= $e;
                        }
                }
            }
        }
        $this->pos = $p;
        return $out;
    }

    /** Skip an inline image: called just after the BI operator. */
    public function skipInlineImage(): void
    {
        $id = strpos($this->s, 'ID', $this->pos);
        if ($id === false) {
            $this->pos = $this->len;
            return;
        }
        if (preg_match('/[\x00\t\n\x0C\r ]EI(?=[\x00\t\n\x0C\r ]|$)/', $this->s, $m, PREG_OFFSET_CAPTURE, $id + 3)) {
            $this->pos = $m[0][1] + 3;
        } else {
            $this->pos = $this->len;
        }
    }
}
