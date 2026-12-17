<?php

declare(strict_types=1);

namespace App\Core;

/** Display formatting only. Never used to calculate a statistic. */
final class Format
{
    public static function number(int|float|string|null $n, int $decimals = 0): string
    {
        return $n === null || $n === '' ? '–' : number_format((float) $n, $decimals);
    }

    /** $ratio is a fraction (0.309 => "30.9%"). */
    public static function percent(int|float|string|null $ratio, int $decimals = 1): string
    {
        return $ratio === null || $ratio === '' ? '–' : number_format((float) $ratio * 100, $decimals) . '%';
    }

    public static function signedPercent(int|float|string|null $ratio, int $decimals = 1): string
    {
        if ($ratio === null || $ratio === '') {
            return '–';
        }
        $v = (float) $ratio * 100;
        return ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . number_format(abs($v), $decimals) . '%';
    }

    public static function compact(int|float|string|null $n): string
    {
        if ($n === null || $n === '') {
            return '–';
        }
        $n = (float) $n;
        return match (true) {
            $n >= 1e6 => rtrim(rtrim(number_format($n / 1e6, 1), '0'), '.') . 'M',
            $n >= 1e3 => rtrim(rtrim(number_format($n / 1e3, 1), '0'), '.') . 'K',
            default => number_format($n),
        };
    }

    public static function longDate(?string $date): string
    {
        return $date ? date('j F Y', strtotime($date)) : '–';
    }

    public static function monthYear(?string $date): string
    {
        return $date ? date('M Y', strtotime($date)) : '–';
    }
}
