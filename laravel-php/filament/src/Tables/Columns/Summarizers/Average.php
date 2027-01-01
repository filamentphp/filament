<?php

declare(strict_types=1);

namespace Filament\Tables\Columns\Summarizers;

use Filament\Localization;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;

class Average extends Summarizer
{
    protected function setUp(): void
    {
        $this->numeric();
    }

    public function getDefaultLabel(): ?string
    {
        return Localization::get('filament-tables::table.summary.summarizers.average.label');
    }

    /** @return array<string, string> */
    public function getSelectExpressions(Grammar $grammar, string $column): array
    {
        // SQL Server averages integers as integers.
        return ['average' => ($grammar instanceof SqlServerGrammar) ? "avg(cast({$column} as float))" : "avg({$column})"];
    }

    /** @param array<mixed> $row */
    public function getStateFromSelected(array $row): int | float | null
    {
        $average = self::number($row['average'] ?? null);

        return is_int($average) ? (float) $average : $average;
    }
}
