<?php

declare(strict_types=1);

namespace Filament\Actions;

use Filament\Actions\Concerns\CanExportRecords;

class ExportBulkAction extends BulkAction
{
    use CanExportRecords {
        setUp as baseSetUp;
    }

    protected function setUp(): void
    {
        $this->baseSetUp();

        // Only the keys of the selected records are exported, so the models are
        // not needed unless each of them has to be authorized individually.
        $this->fetchSelectedRecords(static fn (ExportBulkAction $action): bool => $action->shouldAuthorizeIndividualRecords());
    }
}
