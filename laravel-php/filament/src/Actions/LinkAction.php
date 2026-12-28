<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Localization;
use Filament\Schemas\Components\Modal;

/** @internal */
abstract class LinkAction extends RelationshipAction
{
    protected const bool LINKING = true;

    protected bool | Closure $canLinkAnother = true;

    public function multiple(bool | Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this->refreshRecordSelect();
    }

    public function preloadRecordSelect(bool | Closure $condition = true): static
    {
        $this->isRecordSelectPreloaded = $condition;

        return $this->refreshRecordSelect();
    }

    public function recordSelect(?Closure $callback): static
    {
        $this->modifyRecordSelectUsing = $callback;

        return $this->refreshRecordSelect();
    }

    public function recordSelectOptionsQuery(?Closure $callback): static
    {
        $this->modifyRecordSelectOptionsQueryUsing = $callback;

        return $this->refreshRecordSelect();
    }

    /** @param list<string> | Closure | null $columns */
    public function recordSelectSearchColumns(array | Closure | null $columns): static
    {
        $this->recordSelectSearchColumns = $columns;

        return $this->refreshRecordSelect();
    }

    public function forceSearchCaseInsensitive(bool | Closure | null $condition = true): static
    {
        $this->isSearchForcedCaseInsensitive = $condition;

        return $this->refreshRecordSelect();
    }

    protected function resolveSurfaces(): array
    {
        $surfaces = parent::resolveSurfaces();
        $modal = $surfaces['modal'] ?? null;

        if ($this->canLinkAnother === false || ! $modal instanceof Modal) {
            return $surfaces;
        }

        $verb = static::getDefaultName();
        $surfaces['modal'] = $modal->withExtraFooterAction(
            Action::make($verb . 'Another')
                ->label(static fn (): string => Localization::get("filament-actions::{$verb}.single.modal.actions.{$verb}_another.label"))
                ->visible(fn (Context $context): bool => $this->evaluateBoolean($this->canLinkAnother, $context))
                ->color('gray')
                ->submit()->arguments(['another' => true])
                ->resetFormAfterSubmit(),
        );

        return $surfaces;
    }

    protected function execute(Context $context, array $arguments, array $data = []): mixed
    {
        abort_if(($arguments['another'] ?? false) && ! $this->evaluateBoolean($this->canLinkAnother, $context), 403);

        return parent::execute($context, $arguments, $data);
    }
}
