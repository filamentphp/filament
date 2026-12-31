<?php

namespace Filament\Actions;

use Filament\Inspection;
use Filament\Localization;
use Filament\Resources\DataSource;
use Filament\Resources\Record;
use Illuminate\Database\Eloquent\Model;

class DeleteAction extends DeleteOrRestoreAction
{
    use Concerns\BelongsToParentRecord;
    use Concerns\HasSource;

    protected const string SOURCE_OPERATION = 'delete';

    public static function getDefaultName(): string
    {
        return 'delete';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key)
            ->color('danger')
            ->keyBindings(['mod+d'])
            ->successNotificationTitle(static fn (): string => Localization::get('filament-actions::delete.single.notifications.deleted.title'))
            ->action(DeleteRecord::class);
    }

    protected function inspectPolicy(Inspection $inspection): ?array
    {
        return $this->resource?->inspectAuthorization($inspection, 'delete');
    }

    protected function writeSource(DataSource $source, ?Record $record, mixed $data, ?Model $tenant, ?Model $parentRecord): bool
    {
        $source->delete($record ?? abort(404), $tenant, $parentRecord);

        return true;
    }
}
