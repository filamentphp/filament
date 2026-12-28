<?php

namespace Filament\Actions;

use Filament\Inspection;
use Filament\Localization;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

class ForceDeleteAction extends DeleteOrRestoreAction
{
    protected const string TRANSLATION_KEY = 'filament-actions::force-delete.single';

    protected bool $requiresTrashedRecord = true;

    public static function getDefaultName(): string
    {
        return 'forceDelete';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key)
            ->color('danger')
            ->successNotificationTitle(static fn (): string => Localization::get('filament-actions::force-delete.single.notifications.deleted.title'))
            ->action(ForceDeleteRecord::class);
    }

    protected function inspectPolicy(Inspection $inspection): ?array
    {
        return $this->resource?->inspectAuthorization($inspection, 'forceDelete');
    }

    protected function recordAuthorizationResponse(Resource $resource, Model $record): Response
    {
        return $resource->getForceDeleteAuthorizationResponse($record);
    }
}
