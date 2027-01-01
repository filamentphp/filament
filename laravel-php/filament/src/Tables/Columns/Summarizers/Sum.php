<?php

declare(strict_types=1);

namespace Filament\Tables\Columns\Summarizers;

use Filament\Localization;
use Illuminate\Database\Query\Grammars\Grammar;

class Sum extends Summarizer
{
    protected function setUp(): void
    {
        $this->numeric();
    }

    public function getDefaultLabel(): ?string
    {
        return Localization::get('filament-tables::table.summary.summarizers.sum.label');
    }

    /** @return array<string, string> */
    public function getSelectExpressions(Grammar $grammar, string $column): array
    {
        return ['sum' => "sum({$column})"];
    }

    /** @param array<mixed> $row */
    public function getStateFromSelected(array $row): int | float | null
    {
        // The sum of no values is `null`, not zero.
        return self::number($row['sum'] ?? null);
    }
}
