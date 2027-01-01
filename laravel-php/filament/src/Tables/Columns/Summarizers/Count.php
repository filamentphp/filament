<?php

declare(strict_types=1);

namespace Filament\Tables\Columns\Summarizers;

use Filament\Localization;
use Illuminate\Database\Query\Grammars\Grammar;

class Count extends Summarizer
{
    protected function setUp(): void
    {
        $this->numeric();
    }

    public function getDefaultLabel(): ?string
    {
        return Localization::get('filament-tables::table.summary.summarizers.count.label');
    }

    /** @return array<string, string> */
    public function getSelectExpressions(Grammar $grammar, string $column): array
    {
        return ['count' => 'count(*)'];
    }

    /** @param array<mixed> $row */
    public function getStateFromSelected(array $row): int
    {
        return (int) (self::number($row['count'] ?? 0) ?? 0);
    }
}
