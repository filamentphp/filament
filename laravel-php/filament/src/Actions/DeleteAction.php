<?php

namespace Filament\Actions;

use Filament\Context;
use Filament\Heroicon;
use Filament\Inspection;
use Filament\Localization;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Modal;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

class DeleteAction extends ResourceAction
{
    protected bool $requiresRecordLock = true;

    public static function getDefaultName(): string
    {
        return 'delete';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key ?? static::getDefaultName())
            ->label(static fn (): string => Localization::get('filament-actions::delete.single.label'))
            ->color('danger')
            ->keyBindings(['mod+d'])
            ->requiresConfirmation()
            ->successNotificationTitle(static fn (): string => Localization::get('filament-actions::delete.single.notifications.deleted.title'))
            ->action(DeleteRecord::class);
    }

    protected function configuredModal(bool $forConfiguration = false): Modal
    {
        $modal = isset($this->surfaces['modal']) ? parent::configuredModal() : Modal::make()->icon(Heroicon::OutlinedTrash);

        if ($forConfiguration) {
            return $modal;
        }

        if ($this->usesDefaultModal) {
            $modal = $modal->withDefaultSubmitActionLabel(Localization::get('filament-actions::delete.single.modal.actions.delete.label'));
        }

        return $modal->withDefaultHeading(Localization::get('filament-actions::delete.single.modal.heading', ['label' => $this->resource?->getModelLabel() ?? Localization::get('filament-tables::table.default_model_label')]));
    }

    protected function inspectPolicy(Inspection $inspection): ?array
    {
        return $this->resource?->inspectAuthorization($inspection, 'delete');
    }

    protected function resourceAuthorizationResponse(Resource $resource, ?Model $record): Response
    {
        if ($record === null || (method_exists($record, 'trashed') && $record->trashed())) {
            return Response::denyAsNotFound(Localization::get('filament-actions::action.errors.record_unavailable'));
        }

        return $resource->getDeleteAuthorizationResponse($record);
    }

    protected function process(Context $context, array $parameters, bool &$started = false, ?ActionReceipt $receipt = null): mixed
    {
        try {
            $result = parent::process($context, $parameters, $started, $receipt);
        } catch (QueryException $exception) {
            throw new ActionFailed(Localization::get('filament-actions::delete.single.failure'), previous: $exception);
        }

        if (! $result) {
            throw new ActionFailed($this->feedback?->outcome === 'failure' ? $this->feedback->getMessage() : Localization::get('filament-actions::delete.single.failure'));
        }

        return $result;
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        if ($this->isInMenu && $this->icon === null) {
            $props['icon'] = Heroicon::Trash->value;
        }

        if (! array_key_exists('successRedirectUrl', $props) && ($url = $this->getDefaultSuccessRedirectUrl($context)) !== null) {
            $props['successRedirectUrl'] = $url;
        }

        return $props;
    }

    protected function getDefaultSuccessRedirectUrl(Context $context): ?string
    {
        $record = $context->getSubject();
        $key = $record instanceof Model ? $record->getRouteKey() : null;

        if ((! is_string($key) && ! is_int($key)) || (string) $key !== $this->pageRecordKey($context)) {
            return null;
        }

        $resource = $this->resource();

        return $resource->hasPage('index') ? $resource->getUrl() : Panel::fromRequest($context->request)->getHomeUrl();
    }
}
