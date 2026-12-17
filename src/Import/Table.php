<?php

declare(strict_types=1);

namespace App\Import;

final class Table
{
    public ?string $level = null;
    /** 'ALL' for a national file, 'K049' for a file that only covers one county (prisons list). */
    public string $scope = 'ALL';
    /** @var list<array<string,mixed>> */
    public array $rows = [];
    /** @var array<string,list<int>> county code => totals row */
    public array $countyTotals = [];
    /** @var list<int>|null */
    public ?array $grandTotal = null;
    public ?int $grandTotalLine = null;

    public function deepestLevel(): string
    {
        $levels = array_column($this->rows, 'level');
        foreach (['station', 'centre', 'ward', 'constituency', 'county'] as $l) {
            if (in_array($l, $levels, true)) {
                return $l;
            }
        }
        return 'county';
    }
}
