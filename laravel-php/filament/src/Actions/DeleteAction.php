<?php

namespace Filament\Actions;

use Filament\Actions\Concerns\HasSource;
use Filament\Inspection;
use Filament\Localization;
use Filament\Resources\DataSource;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

class DeleteAction extends DeleteOrRestoreAction
{
    use HasSource;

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

    protected function writeSource(DataSource $source, ?Record $record, mixed $data, ?Model $tenant): bool
    {
        $source->delete($record ?? abort(404), $tenant);

        return true;
    }

    protected function resourceAuthorizationResponse(Resource $resource, Model | Record | null $record): Response
    {
        return $record instanceof Record ? $this->recordAuthorizationResponse($resource, $record) : parent::resourceAuthorizationResponse($resource, $record);
    }

    protected function recordAuthorizationResponse(Resource $resource, Model | Record $record): Response
    {
        return $resource->getDeleteAuthorizationResponse($record);
    }
}
