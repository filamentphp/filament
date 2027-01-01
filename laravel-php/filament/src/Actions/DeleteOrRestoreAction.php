<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Heroicon;
use Filament\Localization;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Modal;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

/** @internal */
abstract class DeleteOrRestoreAction extends RecordAction
{
    protected const string TRANSLATION_KEY = 'filament-actions::delete.single';

    protected const Heroicon ICON = Heroicon::Trash;

    protected const Heroicon MODAL_ICON = Heroicon::OutlinedTrash;

    protected const string SUBMIT_ACTION = 'delete';

    protected bool $requiresRecordLock = true;

    /** @var (Closure(Model): Response) | null */
    private ?Closure $authorizeRecordUsing = null;

    abstract public static function getDefaultName(): string;

    public static function make(?string $key = null): static
    {
        return parent::make($key ?? static::getDefaultName())
            ->label(static fn (): string => Localization::get(static::TRANSLATION_KEY . '.label'))
            ->requiresConfirmation();
    }

    protected function configuredModal(bool $forConfiguration = false): Modal
    {
        $modal = isset($this->surfaces['modal']) ? parent::configuredModal() : Modal::make()->icon(static::MODAL_ICON);

        if ($forConfiguration) {
            return $modal;
        }

        if ($this->usesDefaultModal) {
            $modal = $modal->withDefaultSubmitActionLabel(Localization::get(static::TRANSLATION_KEY . '.modal.actions.' . static::SUBMIT_ACTION . '.label'));
        }

        return $modal->withDefaultHeading(Localization::get(static::TRANSLATION_KEY . '.modal.heading', ['label' => $this->resource?->getModelLabel() ?? Localization::get('filament-tables::table.default_model_label')]));
    }

    protected function recordAccess(Model | Record | null $record): Response
    {
        if ($record === null || ($record instanceof Model && Resource::isRecordTrashed($record) !== $this->requiresTrashedRecord)) {
            return Response::denyAsNotFound(Localization::get('filament-actions::action.errors.record_unavailable'));
        }

        if ($this->authorizeRecordUsing !== null && $record instanceof Model) {
            return ($this->authorizeRecordUsing)($record);
        }

        return $this->records()->authorization(static::getDefaultName(), $record);
    }

    /** @internal */
    public function getRecordAccess(Model $record): Response
    {
        return $this->recordAccess($record);
    }

    /**
     * Replaces the record's delete, restore or force delete access for a bulk action.
     *
     * @param  (Closure(Model): Response) | null  $authorization
     *
     * @internal
     */
    public function authorizeRecordUsing(?Closure $authorization): static
    {
        $this->authorizeRecordUsing = $authorization;

        return $this;
    }

    protected function process(Context $context, array $parameters, bool &$started = false, ?ActionReceipt $receipt = null): mixed
    {
        try {
            $result = parent::process($context, $parameters, $started, $receipt);
        } catch (QueryException $exception) {
            if ($this->apiWriteContext !== null) {
                throw $exception;
            }

            throw new ActionFailed(Localization::get(static::TRANSLATION_KEY . '.failure'), previous: $exception);
        }

        if (! $result) {
            throw new ActionFailed($this->feedback?->outcome === 'failure' ? $this->feedback->getMessage() : Localization::get(static::TRANSLATION_KEY . '.failure'));
        }

        return $result;
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        if ($this->isInMenu && $this->icon === null) {
            $props['icon'] = static::ICON->value;
        }

        return $props;
    }
}
