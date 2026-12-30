<?php

namespace Filament\Actions\Imports;

use Filament\Context;
use Filament\Persistence\ModelPersistence;
use Illuminate\Database\Eloquent\Model;

/** @internal */
class ImportPersistence extends ModelPersistence
{
    /** The file job owns the transaction. Importers fill the model directly, without a form tree. */
    public function writeRow(Context $context, Model $record): Model
    {
        $this->checkedRecord($record, mustExist: false);

        return $this->write($context, $record->exists ? $record : null, [], $record->getConnection(), null);
    }
}
