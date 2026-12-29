<?php

namespace Filament\Actions;

use Illuminate\Database\Eloquent\Model;

/** @internal */
class ForceDeleteRecord
{
    public function __invoke(Model $record): ?bool
    {
        return $record->forceDelete();
    }
}
