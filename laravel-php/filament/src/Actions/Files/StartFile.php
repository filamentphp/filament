<?php

namespace Filament\Actions\Files;

use Filament\Actions\Action;
use Filament\Actions\ActionReceipt;
use Filament\Actions\ImportAction;
use Illuminate\Support\Facades\DB;

/** @internal */
class StartFile
{
    /** @param array<string, mixed> $data */
    public function __invoke(Action $action, array $data): ActionReceipt
    {
        $receipt = $action->accept();

        if ($action instanceof ImportAction) {
            $data['importer'] = $action->getImporter();

            if (DB::transactionLevel() > 0) {
                DB::afterRollBack(static fn () => ProcessFile::deleteInput($data));
            }
        }

        ProcessFile::dispatch($receipt->id, $data)->afterCommit();

        return $receipt;
    }
}
