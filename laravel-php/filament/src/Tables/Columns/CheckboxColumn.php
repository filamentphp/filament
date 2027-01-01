<?php

declare(strict_types=1);

namespace Filament\Tables\Columns;

use Filament\Forms\Components\Checkbox;

class CheckboxColumn extends EditableColumn
{
    public function getType(): string
    {
        return 'checkbox-column';
    }

    protected function getFieldClass(): string
    {
        return Checkbox::class;
    }
}
