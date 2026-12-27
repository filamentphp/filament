<?php

namespace Filament\Tables\Columns;

use DateTimeInterface;

class TextColumn extends Column
{
    public function getType(): string
    {
        return 'text-column';
    }

    protected function normalizeState(mixed $state): string | int | float | bool | null
    {
        return $state instanceof DateTimeInterface ? $state->format('Y-m-d H:i:s') : parent::normalizeState($state);
    }
}
