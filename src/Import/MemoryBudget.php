<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Imports read a whole file at once. Before that, raise PHP's memory and time limits where the
 * host allows it, and refuse a file that still will not fit with a message the admin can act on,
 * instead of a blank 500 page half way through.
 */
final class MemoryBudget
{
    /** Bytes of memory a file of this size and kind needs, measured on IEBC's files with room to spare. */
    public static function estimate(string $format, int $fileBytes): int
    {
        // PDF: the built-in reader peaks near 4x the file. Text and CSV: one array entry per row.
        $factor = $format === 'pdf' ? 5 : 20;
        return $factor * $fileBytes + 32 * 1048576;
    }

    /** @throws \DomainException when the server's memory limit is too low and cannot be raised */
    public static function ensure(string $format, int $fileBytes): void
    {
        @set_time_limit(300);
        $need = self::estimate($format, $fileBytes);
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit < $need) {
            @ini_set('memory_limit', (string) max($need, 256 * 1048576));
            $limit = self::bytes((string) ini_get('memory_limit'));
        }
        if ($limit > 0 && $limit < $need) {
            throw new \DomainException(sprintf(
                'This file needs about %d MB of memory to read and this server allows %d MB. %s',
                (int) ceil($need / 1048576),
                (int) floor($limit / 1048576),
                $format === 'pdf'
                    ? 'Import IEBC\'s text or CSV version of the same list, or ask your host to raise memory_limit.'
                    : 'Split the file by county, or ask your host to raise memory_limit.'
            ));
        }
    }

    /** php.ini size ("128M", "1G") in bytes; -1 or empty (no limit) gives 0. */
    public static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return 0;
        }
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
