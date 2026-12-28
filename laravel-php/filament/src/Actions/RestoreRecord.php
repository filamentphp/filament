<?php

namespace Filament\Actions;

use Illuminate\Database\Eloquent\Model;

/** @internal */
class RestoreRecord
{
    public function __invoke(Model $record): bool
    {
        return method_exists($record, 'restore') && $record->restore();
    }
}
