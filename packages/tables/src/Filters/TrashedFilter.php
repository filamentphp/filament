<?php

namespace Filament\Tables\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class TrashedFilter extends TernaryFilter
{
    public static function getDefaultName(): ?string
    {
        return 'trashed';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('filament-tables::table.filters.trashed.label'));

        $this->placeholder(__('filament-tables::table.filters.trashed.without_trashed'));

        $this->trueLabel(__('filament-tables::table.filters.trashed.with_trashed'));

        $this->falseLabel(__('filament-tables::table.filters.trashed.only_trashed'));

        $this->queries(
            true: static fn ($query) => $query->withTrashed(),
            false: static fn ($query) => $query->onlyTrashed(),
            blank: static fn ($query) => $query->withoutTrashed(),
        );

        $this->baseQuery(static fn (Builder $query) => $query->withoutGlobalScopes([
            SoftDeletingScope::class,
        ]));

        $this->excludeWhenResolvingRecord();

        $this->indicateUsing(static function (TrashedFilter $filter, array $state): array {
            if ($state['value'] ?? null) {
                return [Indicator::make($filter->getTrueLabel())];
            }

            if (blank($state['value'] ?? null)) {
                return [];
            }

            return [Indicator::make($filter->getFalseLabel())];
        });
    }
}
