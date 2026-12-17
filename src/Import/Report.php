<?php

declare(strict_types=1);

namespace App\Import;

final class Report
{
    public string $type = 'unknown';
    public ?string $title = null;
    public ?string $asAt = null;
    public int $pageCount = 0;
    public ?string $sourcePath = null;
    public ?string $sha256 = null;
    /** @var list<string> */
    public array $measures = [];
    /** @var list<Table> */
    public array $tables = [];
    /** @var list<string> */
    public array $errors = [];
    /** @var list<string> */
    public array $warnings = [];

    /** Index of the overall voter total in a row's values. */
    public function totalIndex(): int
    {
        return (int) array_search('total', $this->measures, true);
    }

    public function ok(): bool
    {
        return $this->errors === [] && $this->tables !== [];
    }

    public function toArray(): array
    {
        $tables = [];
        foreach ($this->tables as $t) {
            $tables[] = [
                'level' => $t->level,
                'scope' => $t->scope,
                'row_count' => count($t->rows),
                'grand_total' => $t->grandTotal ? array_combine($this->measures, $t->grandTotal) : null,
                'county_totals' => array_map(fn ($v) => array_combine($this->measures, $v), $t->countyTotals),
                'rows' => array_map(function ($row) {
                    $row['values'] = array_combine($this->measures, $row['values']);
                    return $row;
                }, $t->rows),
            ];
        }
        return [
            'type' => $this->type, 'title' => $this->title, 'as_at' => $this->asAt,
            'page_count' => $this->pageCount, 'sha256' => $this->sha256,
            'ok' => $this->ok(), 'errors' => $this->errors, 'warnings' => $this->warnings,
            'tables' => $tables,
        ];
    }
}
