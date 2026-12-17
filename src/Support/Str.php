<?php

declare(strict_types=1);

namespace App\Support;

final class Str
{
    public static function slug(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = str_replace(["'", '’', '`'], '', $s);
        $s = preg_replace('/[^a-z0-9]+/u', '-', $s) ?? '';
        return trim($s, '-') ?: 'area';
    }

    /**
     * IEBC prints names in capitals ("NAIROBI CITY", "MJI WA KALE/MAKADARA"). This gives a
     * readable form for display; the official name stays stored as printed.
     */
    public static function displayName(string $s): string
    {
        $s = preg_replace('/\s+/', ' ', trim($s)) ?? $s;
        $s = preg_replace('#\s*/\s*#', '/', $s) ?? $s;
        $s = preg_replace('/\s*-\s*/', '-', $s) ?? $s;
        $lower = mb_strtolower($s);
        // An apostrophe is part of the word, so "MURANG'A" becomes "Murang'a", not "Murang'A".
        $out = preg_replace_callback("/(^|[\\s\\/\\-(.])(\\p{L})/u", fn ($m) => $m[1] . mb_strtoupper($m[2]), $lower) ?? $lower;
        // Roman numerals and single letters ("Nyalenda A", "Umoja II") stay in capitals.
        $out = preg_replace_callback('/\b(i{1,3}|iv|vi{0,3}|ix|x)\b/i', fn ($m) => strtoupper($m[1]), $out) ?? $out;
        $out = preg_replace_callback("/(?<![\\p{L}.'])(\\p{L})(?![\\p{L}.'])/u", fn ($m) => mb_strtoupper($m[1]), $out) ?? $out;
        // Joining words stay lower case inside a name ("Mji wa Kale", "United States of America").
        return preg_replace_callback('/(?<=\s)(Of|And|The|Wa|Ya|La|Na)(?=\s)/u', fn ($m) => mb_strtolower($m[1]), $out) ?? $out;
    }

    public static function normaliseForMatch(string $s): string
    {
        $s = mb_strtolower($s);
        $s = str_replace(['&', ' and '], ' ', $s);
        return preg_replace('/[^a-z0-9]/', '', $s) ?? '';
    }
}
