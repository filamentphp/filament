<?php

namespace Filament\Actions;

use Filament\Context;
use Filament\Heroicon;
use Filament\Inspection;
use Filament\Localization;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

class RestoreAction extends DeleteOrRestoreAction
{
    protected const string TRANSLATION_KEY = 'filament-actions::restore.single';

    protected const Heroicon ICON = Heroicon::ArrowUturnLeft;

    protected const Heroicon MODAL_ICON = Heroicon::OutlinedArrowUturnLeft;

    protected const string SUBMIT_ACTION = 'restore';

    protected bool $requiresTrashedRecord = true;

    public static function getDefaultName(): string
    {
        return 'restore';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key)
            ->color('gray')
            ->successNotificationTitle(static fn (): string => Localization::get('filament-actions::restore.single.notifications.restored.title'))
            ->action(RestoreRecord::class);
    }

    protected function inspectPolicy(Inspection $inspection): ?array
    {
        return $this->resource?->inspectAuthorization($inspection, 'restore');
    }

    protected function recordAuthorizationResponse(Resource $resource, Model $record): Response
    {
        return $resource->getRestoreAuthorizationResponse($record);
    }

    protected function getDefaultSuccessRedirectUrl(Context $context): ?string
    {
        return $this->isPageRecord($context) ? $context->request->fullUrl() : null;
    }
}
