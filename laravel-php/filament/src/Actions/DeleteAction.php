<?php

namespace Filament\Actions;

use Filament\Inspection;
use Filament\Localization;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

class DeleteAction extends DeleteOrRestoreAction
{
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

    protected function recordAuthorizationResponse(Resource $resource, Model $record): Response
    {
        return $resource->getDeleteAuthorizationResponse($record);
    }
}
