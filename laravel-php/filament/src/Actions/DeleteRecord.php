<?php

namespace Filament\Actions;

use Illuminate\Database\Eloquent\Model;

/** @internal */
class DeleteRecord
{
    public function __invoke(Model $record): ?bool
    {
        return $record->delete();
    }
}
