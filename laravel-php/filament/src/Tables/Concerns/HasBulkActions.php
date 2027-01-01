<?php

namespace Filament\Tables\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\ExportBulkAction;
use Filament\Context;
use Filament\Localization;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Resources\Record;
use Filament\Resources\RecordSelection;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\ResolvedComponent;
use Filament\Schemas\Slot;
use Filament\Tables\TableSelection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LogicException;

trait HasBulkActions
{
    protected ?Closure $checkIfRecordIsSelectableUsing = null;

    protected int | Closure | null $maxSelectableRecords = null;

    protected bool | Closure $selectsCurrentPageOnly = false;

    protected bool | Closure $shouldDeselectAllRecordsWhenFiltered = true;

    /** @param list<Component | ResolvedComponent> $nodes */
    private function hasBulkActions(array $nodes, ?Context $context = null): bool
    {
        foreach ($nodes as $node) {
            $component = $node instanceof ResolvedComponent ? $node->component : $node;

            if ($component instanceof BulkAction || $component instanceof ExportBulkAction) {
                return true;
            }

            if (($component instanceof Slot && $component->getKey() === 'emptyState') || $component instanceof self || $component instanceof Action) {
                continue;
            }

            // At registration only fixed children are known. At runtime reuse the resolved groups.
            $children = $node instanceof ResolvedComponent && $context !== null
                ? $context->withResolvedComponent($node)->getChildComponents()
                : $component->getSchema()->getComponents();

            if ($this->hasBulkActions($children, $context)) {
                return true;
            }
        }

        return false;
    }

    public function checkIfRecordIsSelectableUsing(?Closure $callback): static
    {
        $this->checkIfRecordIsSelectableUsing = $callback;

        return $this;
    }

    public function maxSelectableRecords(int | Closure | null $count): static
    {
        $this->maxSelectableRecords = $count;

        return $this;
    }

    private function getMaxSelectableRecords(Context $context): ?int
    {
        $count = $context->evaluate($this->maxSelectableRecords, $this);

        if ($count !== null && (! is_int($count) || $count < 1)) {
            throw new LogicException('The maximum number of selectable records must be a positive integer.');
        }

        return $count;
    }

    public function selectCurrentPageOnly(bool | Closure $condition = true): static
    {
        $this->selectsCurrentPageOnly = $condition;

        return $this;
    }

    public function deselectAllRecordsWhenFiltered(bool | Closure $condition = true): static
    {
        $this->shouldDeselectAllRecordsWhenFiltered = $condition;

        return $this;
    }

    /** @return Closure(Model): bool */
    private function selectableRecord(Context $context, ListSelection $list): Closure
    {
        return fn (Model $record): bool => $this->checkIfRecordIsSelectableUsing === null || (bool) $context->evaluate($this->checkIfRecordIsSelectableUsing, $this, ['record' => $this->toRecord($record, $list->attributes)]);
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @param  array<int|string, Record>  $records
     * @param  array<string, mixed>  $pagination
     * @param  Builder<Model>|null  $query
     * @return array{array<string, mixed>, array<int|string, array<string, bool>>}
     */
    private function selectionControls(Context $context, array $arguments, array $records, array $pagination, ListSelection $list, ?Resource $resource, ?Builder $query, ?string $activeTab): array
    {
        $picker = $this->pickerLabels;

        if ($picker === null && ($query === null || ($resource === null && $this->reorderColumn !== null && ! $this->hasBulkActions($context->getChildComponents(), $context)))) {
            return [[], []];
        }

        $maximum = $this->getMaxSelectableRecords($context);
        $pageOnly = $context->evaluateBoolean($this->selectsCurrentPageOnly, $this);
        $clear = $context->evaluateBoolean($this->shouldDeselectAllRecordsWhenFiltered, $this);
        $listName = $activeTab === null ? $this->listName : $this->tabs[$activeTab]->getList();
        $scope = TableSelection::scope($context, $resource, $listName, $activeTab, $query?->getModel());
        $snapshot = TableSelection::restore($scope, $arguments['selection'] ?? null, $list, $pagination, $pageOnly, $clear);
        $selectable = $this->selectableRecord($context, $list);
        $changes = array_intersect_key($arguments, array_flip(['select', 'deselect', 'selectAll']));

        if (count($changes) > 1 || (($changes || $picker) && isset($arguments['selection']) && ! $snapshot)) {
            throw ValidationException::withMessages(['arguments.selection' => Localization::get('filament-tables::validation.select_again')]);
        }

        $controls = [];

        if ($picker !== null) {
            $chosen = $snapshot->targets ?? array_fill_keys($this->initialSelection, [null, null]);
            $labels = $picker(array_map(strval(...), array_keys($chosen + $records)));
            $targets = $query === null
                ? array_fill_keys(array_keys($labels), [null, null])
                : RecordSelection::collectTargets($resource, $query, array_keys($labels), false, $selectable, isPicker: true);

            if ($query === null && $chosen && ($snapshot === null || ($arguments['confirm'] ?? false) === true)) {
                $pending = $chosen;

                foreach ($this->customPickerBatches($context, $list, unfiltered: true) as $batch) {
                    foreach (array_intersect_key($batch, $pending) as $key => $attributes) {
                        if ($this->isCustomRecordSelectable($context, $key, $attributes)) {
                            unset($pending[$key]);
                        }
                    }

                    if (! $pending) {
                        break;
                    }
                }

                $targets = array_diff_key($targets, $pending);
            }

            foreach ($chosen as $key => $identity) {
                if (! isset($targets[$key]) || ($snapshot !== null && $identity !== $targets[$key])) {
                    throw ValidationException::withMessages(['arguments.selection' => Localization::get('filament-tables::validation.select_again')]);
                }
                $chosen[$key] = $targets[$key];
            }

            $snapshot ??= TableSelection::capture($list, $pagination, $chosen, false);
            $records = array_intersect_key($records, $targets);
        }

        if (isset($changes['selectAll'])) {
            if ($picker !== null || $pageOnly || $changes['selectAll'] !== true) {
                throw ValidationException::withMessages(['arguments.selection' => Localization::get('filament-tables::validation.select_on_page')]);
            }

            $targets = RecordSelection::collectTargets($resource, $query, [], true, $selectable, $maximum);
            $available = array_intersect_key($targets, $records);
            $snapshot = TableSelection::capture($list, $pagination, $targets, true);
        } else {
            $available = $picker !== null ? array_intersect_key($targets, $records) : RecordSelection::collectTargets($resource, $query, array_keys($records), false, $selectable);

            if ($changes !== []) {
                if (! $snapshot || ($maximum === 1 && isset($changes['select']))) {
                    $snapshot = TableSelection::capture($list, $pagination, [], false);
                }

                $snapshot->change(reset($changes), isset($changes['select']), $available);
            }
        }

        if ($picker !== null) {
            $controls['selectedOptions'] = array_map(static fn (int | string $key): array => ['value' => (string) $key, 'label' => $labels[$key]], array_keys($snapshot->targets));
        }

        if ($maximum !== null) {
            $controls['maxSelectableRecords'] = $maximum;
        }

        if ($pageOnly) {
            $controls['selectsCurrentPageOnly'] = true;
            $snapshot?->restrictToPage($records);
        }

        if ($snapshot && $snapshot->targets !== []) {
            $snapshot->checkLimit($maximum);
            $controls['recordSelection'] = $snapshot->store($scope, $changes !== []);
        }

        $checkboxes = [];

        foreach ($records as $key => $record) {
            $checkboxes[$key] = ['selectable' => array_key_exists($key, $available)];

            if ($snapshot && array_key_exists($key, $snapshot->targets)) {
                $checkboxes[$key]['selected'] = true;
            }
        }

        return [$controls, $checkboxes];
    }

    /**
     * @return array{?\Filament\Resources\Resource, RecordSelection, TableSelection}
     *
     * @internal
     */
    public function resolveSelection(Context $context): array
    {
        $wire = $context->wireRequest->table ?? null;
        $table = json_decode(json_encode($wire, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($table) || array_key_exists('key', $table)) {
            abort(404);
        }

        $context = $this->tableActionContext($context->forComponent($this), $table);
        [$records, $pagination, $list, , $resource, $query, $activeTab] = $this->selectedRecords($context, $table);

        if (! $query) {
            abort(404);
        }

        $pageOnly = $context->evaluateBoolean($this->selectsCurrentPageOnly, $this);
        $clear = $context->evaluateBoolean($this->shouldDeselectAllRecordsWhenFiltered, $this);
        $tab = $this->tabs[$activeTab] ?? null;
        $listName = $tab === null ? $this->listName : $tab->getList();
        $scope = TableSelection::scope($context, $resource, $listName, $activeTab, $query->getModel());
        $snapshot = TableSelection::restore($scope, $table['selection'] ?? null, $list, $pagination, $pageOnly, $clear);

        if (! $snapshot || ! $snapshot->targets || ($pageOnly && array_diff_key($snapshot->targets, $records))) {
            abort(409);
        }
        $snapshot->checkLimit($this->getMaxSelectableRecords($context));

        $filters = $list->appliedFilters;

        if (is_array($table['filters'] ?? null)) {
            foreach ($filters as $name => $value) {
                $filters[$name] = $table['filters'][$name] ?? $value;
            }
        }

        $resolveQuery = function () use ($context, $resource, $list, $filters, $snapshot, $clear, $pageOnly, $tab, $listName, $activeTab, $scope): Builder {
            $source = $context->evaluate($this->query, $this);
            [$currentResource, $defaults, $registeredTable, $definition, $getQuery] = $this->prepareTableQuery($context, $source, $tab, $list->paginationMode);

            if ($getQuery === null || $currentResource !== $resource) {
                throw new InvalidSelection('scope');
            }

            // A preceding write can change which filters and searches are still permitted.
            $current = $list;
            $search = $list->appliedSearch();

            if ($snapshot->attributes !== [] || $snapshot->searchTargets) {
                $defaults->defaultSort(null);
                $prepared = $defaults->prepareFilters($filters, $context);
                $query = $getQuery($prepared->withTrashed);
                $bound = $this->getBoundAttributes();
                // Search and query builder rules compare the related values the table resolves.
                $queriesRelated = $snapshot->searchTargets || array_any($prepared->definitions, static fn (mixed $filter): bool => $filter instanceof QueryBuilder);
                [$readable, $related] = $queriesRelated ? $this->queryColumns($context, $query, $this->withQueryColumns($bound, [], $prepared->definitions), $resource, $registeredTable, $definition) : [[], []];

                // The page already resolved its order. Its default sort column may be hidden from the selection.
                $current = $defaults->select(
                    $list->attributes,
                    $prepared,
                    null,
                    'asc',
                    1,
                    null,
                    table: $this,
                    tableContext: $context,
                    model: $query->getModel(),
                    related: $related,
                );

                if ($current->values !== $list->values || array_diff_assoc($snapshot->attributes, $current->filterAttributes())) {
                    throw new InvalidSelection('filters');
                }

                if ($snapshot->searchTargets) {
                    $searchable = array_diff_key($readable, array_diff_key($bound, $current->attributes));
                    $current->search = $this->resolveSearch($context, $current, $searchable, $search);
                    $current->search->related = $related;

                    if (! TableSelection::allowsSearch($current, $snapshot->searchTargets)) {
                        throw new InvalidSelection('search');
                    }
                }
            } else {
                $query = $getQuery(false);
            }

            if ($scope !== TableSelection::scope($context, $resource, $listName, $activeTab, $query->getModel())) {
                throw new InvalidSelection('scope');
            }

            $this->restrictTableQuery($query, $context, $resource, $list->paginationMode, false);

            if ($clear || $pageOnly) {
                $this->applyListFilters($query, $current, true);
            }

            return $query;
        };

        return [$resource, RecordSelection::forTable($resource, $query->getConnection(), $listName, $snapshot, $resolveQuery, $this->selectableRecord($context, $list)), $snapshot];
    }
}
