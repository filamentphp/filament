<?php

namespace Filament\Actions\Files;

use Filament\Actions\Action;
use Filament\Actions\ActionReceipt;

/** @internal */
class StartFile
{
    /** @param array<string, mixed> $data */
    public function __invoke(Action $action, array $data): ActionReceipt
    {
        $receipt = $action->accept();
        ProcessFile::dispatch($receipt->id, $data)->afterCommit();

        return $receipt;
    }
}
