<?php

namespace Filament\Tables\Concerns;

use Filament\QueryBuilder\Forms\Components\RuleBuilder;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\QueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

/**
 * @property-read Schema $tableFiltersForm
 */
trait HasFilters
{
    /**
     * @var array<string, mixed> | null
     */
    public ?array $tableFilters = null;

    /**
     * @var array<string, mixed> | null
     */
    public ?array $tableDeferredFilters = null;

    #[Unexposed]
    public function getTableFiltersForm(): Schema
    {
        if ((! $this->isCachingSchemas) && $this->hasCachedSchema('tableFiltersForm')) {
            return $this->getSchema('tableFiltersForm');
        }

        $table = $this->getTable();

        return $this->makeSchema()
            ->columns($table->getFiltersFormColumns())
            ->model($table->getModel())
            ->schema($table->getFiltersFormSchema())
            ->when(
                $table->hasDeferredFilters(),
                fn (Schema $schema) => $schema
                    ->statePath('tableDeferredFilters')
                    ->partiallyRender(),
                fn (Schema $schema) => $schema
                    ->statePath('tableFilters')
                    ->live(),
            );
    }

    #[Unexposed]
    public function updatedTableFilters(): void
    {
        if ($this->getTable()->hasDeferredFilters()) {
            $this->tableDeferredFilters = $this->tableFilters;
        }

        $this->handleTableFilterUpdates();
    }

    protected function handleTableFilterUpdates(): void
    {
        if ($this->getTable()->persistsFiltersInSession()) {
            $hasDeferredFilters = $this->getTable()->hasDeferredFilters();

            if (
                $this->hasInvalidTableFilterEncoding($this->tableFilters ?? []) ||
                ($hasDeferredFilters && $this->hasInvalidTableFilterEncoding($this->tableDeferredFilters ?? []))
            ) {
                $this->tableFilters = null;

                if ($hasDeferredFilters) {
                    $this->tableDeferredFilters = null;
                }
            }

            session()->put(
                $this->getTableFiltersSessionKey(),
                $this->tableFilters,
            );
        }

        if ($this->getTable()->shouldDeselectAllRecordsWhenFiltered()) {
            $this->deselectAllTableRecords();
        }

        $this->resetPage();
    }

    /**
     * @param  array<array-key, mixed>  $state
     */
    protected function hasInvalidTableFilterEncoding(array $state): bool
    {
        foreach ($state as $key => $value) {
            if (
                (is_string($key) && (! mb_check_encoding($key, 'UTF-8'))) ||
                (is_string($value) && (! mb_check_encoding($value, 'UTF-8'))) ||
                (is_array($value) && $this->hasInvalidTableFilterEncoding($value))
            ) {
                return true;
            }
        }

        return false;
    }

    #[Exposed]
    public function removeTableFilter(string $filterName, ?string $field = null, bool $isRemovingAllFilters = false): void
    {
        $filter = $this->getTable()->getFilter($filterName);
        $filterResetState = $filter->getResetState();
        $hasDeferredFilters = $this->getTable()->hasDeferredFilters();

        $filterFormGroup = $this->getTableFiltersForm()->getComponentByStatePath($filterName);

        if (($filter instanceof QueryBuilder) && blank($field)) {
            $filterFormGroup->getChildSchema()->fill();

            if ($hasDeferredFilters) {
                Arr::set($this->tableFilters, $filterName, $filter->getFormState());
            }
        } elseif ($filter instanceof QueryBuilder) {
            $ruleBuilder = $filterFormGroup?->getChildSchema()->getComponent(fn (Component $component): bool => $component instanceof RuleBuilder);

            $ruleBuilderRawState = $ruleBuilder?->getRawState() ?? [];
            unset($ruleBuilderRawState[$field]);
            $ruleBuilder?->rawState($ruleBuilderRawState);

            if ($hasDeferredFilters) {
                Arr::forget($this->tableFilters, "{$filterName}.rules.{$field}");
            }
        } else {
            $filterSchema = $filterFormGroup?->getChildSchema();

            // The indicator describes the applied state, so the field it targets may be hidden by the current form state.
            if (filled($field) && ($fieldToReset = $filterSchema?->getFlatFields(withHidden: true)[$field] ?? null)) {
                $filterFields = [$field => $fieldToReset];
            } else {
                $filterFields = $filterSchema?->getFlatFields() ?? [];
            }

            foreach ($filterFields as $fieldName => $field) {
                $state = $field->getState();

                $field->state($filterResetState[$fieldName] ?? match (true) {
                    is_array($state) => [],
                    is_bool($state) => $field->hasNullableBooleanState() ? null : false,
                    default => null,
                });

                if ($hasDeferredFilters) {
                    $statePath = (string) str($field->getStatePath())->after('tableDeferredFilters.');
                    Arr::set($this->tableFilters, $statePath, Arr::get($this->tableDeferredFilters, $statePath));
                }
            }
        }

        if ($isRemovingAllFilters) {
            return;
        }

        $this->handleTableFilterUpdates();
    }

    #[Exposed]
    public function removeTableFilters(): void
    {
        $filters = $this->getTable()->getFilters();

        foreach ($filters as $filterName => $filter) {
            if (collect($filter->getIndicators())->every(fn (Indicator $indicator): bool => $indicator->isRemovable())) {
                $this->removeTableFilter(
                    $filterName,
                    isRemovingAllFilters: true,
                );
            }
        }

        $this->resetTableSearch();
        $this->resetTableColumnSearches();

        $this->handleTableFilterUpdates();
    }

    #[Exposed]
    public function resetTableFiltersForm(): void
    {
        $action = $this->getTable()->getFiltersResetAction();

        if ($action->isDisabled()) {
            return;
        }

        if (! $action->isAuthorized()) {
            if ($action->hasAuthorizationNotification()) {
                $action->sendUnauthorizedNotification($action->getAuthorizationResponseWithMessage());
            }

            return;
        }

        $this->getTableFiltersForm()->fill();

        if ($this->getTable()->hasDeferredFilters()) {
            $this->applyTableFilters();

            return;
        }

        $this->handleTableFilterUpdates();
    }

    #[Exposed]
    public function applyTableFilters(): void
    {
        $this->tableFilters = $this->tableDeferredFilters;

        $this->handleTableFilterUpdates();
    }

    protected function applyFiltersToTableQuery(Builder $query, bool $isResolvingRecord = false): Builder
    {
        $table = $this->getTable();

        return $table->withAppliedFiltersFormState(function () use ($query, $table, $isResolvingRecord): Builder {
            foreach ($table->getFilters() as $filter) {
                $filter->applyToBaseQuery(
                    $query,
                    $this->getTableFilterState($filter->getName()) ?? [],
                );
            }

            return $query->where(function (Builder $query) use ($table, $isResolvingRecord): void {
                foreach ($table->getFilters() as $filter) {
                    if ($isResolvingRecord && $filter->shouldExcludeWhenResolvingRecord()) {
                        continue;
                    }

                    $filter->apply(
                        $query,
                        $this->getTableFilterState($filter->getName()) ?? [],
                    );
                }
            });
        });
    }

    protected function applyFilterBaseQueriesToTableQuery(Builder $query): Builder
    {
        $table = $this->getTable();

        // Records can stay selected after the filters have changed, but finding them
        // can still need the filters' base queries, like `TrashedFilter`'s.
        return $table->withAppliedFiltersFormState(function () use ($query, $table): Builder {
            foreach ($table->getFilters() as $filter) {
                $filter->applyToBaseQuery($query, $this->getTableFilterState($filter->getName()) ?? []);
            }

            return $query;
        });
    }

    #[Unexposed]
    public function getTableFilterState(string $name): ?array
    {
        return Arr::get($this->tableFilters, $this->parseTableFilterName($name));
    }

    #[Unexposed]
    public function getTableFilterFormState(string $name): ?array
    {
        return Arr::get($this->getTable()->hasDeferredFilters() ? $this->tableDeferredFilters : $this->tableFilters, $this->parseTableFilterName($name));
    }

    #[Unexposed]
    public function parseTableFilterName(string $name): string
    {
        if (! class_exists($name)) {
            return $name;
        }

        if (! is_subclass_of($name, BaseFilter::class)) {
            return $name;
        }

        return $name::getDefaultName();
    }

    #[Unexposed]
    public function getTableFiltersSessionKey(): string
    {
        return $this->getTableSessionKey('filters', isTenantScoped: true);
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     *
     * @return array<BaseFilter>
     */
    protected function getTableFilters(): array
    {
        return [];
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    protected function getTableFiltersFormWidth(): ?string
    {
        return null;
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    protected function getTableFiltersFormMaxHeight(): ?string
    {
        return null;
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    protected function shouldPersistTableFiltersInSession(): bool
    {
        return false;
    }
}
