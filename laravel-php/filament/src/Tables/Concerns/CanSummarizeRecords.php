<?php

namespace Filament\Tables\Concerns;

use Closure;
use Filament\Context;
use Filament\Localization;
use Filament\Resources\ListSelection;
use Filament\Resources\ListSummaries;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Summarizers\Range;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait CanSummarizeRecords
{
    protected bool | Closure $isGroupsOnly = false;

    /** Chooses whether the current page and all matching records have summaries, as on the list. */
    public function summaries(bool | Closure | null $pageCondition = null, bool | Closure | null $allTableCondition = null): static
    {
        ($this->defaults ??= RecordList::make())->summaries($pageCondition, $allTableCondition);

        return $this;
    }

    /** Hides the records of a grouped table and shows the summary of each group. */
    public function groupsOnly(bool | Closure $condition = true): static
    {
        $this->isGroupsOnly = $condition;

        return $this;
    }

    /** @internal */
    public function isGroupsOnly(Context $context): bool
    {
        return $context->evaluateBoolean($this->isGroupsOnly, $this, parameters: ['table' => $this]);
    }

    /**
     * Prepares the summaries of the visible columns over the filtered records.
     *
     * @param  Builder<Model>  $query
     * @param  array<string, Column>  $columns
     */
    private function prepareSummaries(RecordList $list, Builder $query, ListSelection $selection, ?Resource $resource, array $columns): ?ListSummaries
    {
        $summarizers = $this->displayedSummarizers($list->getSummarizers(), $columns);

        if ($summarizers === []) {
            return null;
        }

        $summaries = $this->listSummaries($query, $selection, $summarizers, null, $resource);

        return $summaries->getSummarizers() === [] ? null : $summaries;
    }

    /**
     * Calculates the summaries of a page of records.
     *
     * @param  list<Record>  $records
     * @param  array<string, mixed>  $pagination
     * @param  Builder<Model> | null  $lookahead  The filtered records, to find the group after the page.
     * @return array<string, mixed>
     */
    private function summarizeRecords(ListSummaries $summaries, RecordList $list, ListSelection $selection, array $records, array $pagination, ?Builder $lookahead): array
    {
        if ($records === []) {
            return [];
        }

        $ids = array_keys($summaries->getSummarizers());
        $page = is_int($pagination['page'] ?? null) ? $pagination['page'] : 1;
        $hasPages = $this->hasSummaryPages($pagination, $selection->perPage);
        $values = [];

        if ($list->hasAllTableSummary()) {
            $values['all'] = $summaries->all($ids);
        }

        if ($list->hasPageSummary() && ($hasPages || ! isset($values['all']))) {
            $values['page'] = $summaries->page($ids, array_map(static fn (Record $record): int | string => $record->key, $records));
        }

        $groups = null;
        $isInHeader = false;
        $grouping = $selection->grouping;

        if (($grouping !== null) && ($lookahead !== null) && $summaries->canSummarizeGroups()) {
            $isLastPage = (count($records) < $selection->perPage) || (($pagination['hasMore'] ?? true) === false) || (($pagination['total'] ?? PHP_INT_MAX) <= ($page * $selection->perPage));
            $nextKey = $isLastPage ? null : function () use ($lookahead, $selection, $page): string | false | null {
                $next = clone $selection;
                $next->perPage = 1;
                $next->paginationMode = PaginationMode::Simple;
                $record = $this->paginateFilteredQuery(clone $lookahead, $next, ($page * $selection->perPage) + 1, null)->items()[0] ?? null;

                return $record instanceof Record ? ($record->group['key'] ?? null) : false;
            };
            $groups = $this->pageGroupSummaries($summaries->groups($ids, array_map(static fn (Record $record): int | string => $record->key, $records)), $records, $nextKey);

            $isInHeader = $grouping->hasSummariesInHeader();

            if (! $isInHeader) {
                // A trailing summary follows the group's last record, so it waits for the page that has it.
                $groups = array_values(array_filter($groups, static fn (array $group): bool => ! ($group['continues'] ?? false)));
            }
        }

        return [
            ...$this->summaryProps($summaries->getSummarizers(), $values, $groups, $hasPages, false, $selection),
            ...$isInHeader ? ['summariesInHeader' => true] : [],
        ];
    }

    /**
     * Summarizes records a table's `records()` callback supplies. Only summaries with `using()` apply, as there is no query to calculate the others with.
     *
     * @param  list<Record>  $records
     * @param  array<string, mixed>  $pagination
     * @param  array<string, mixed>  $parameters  The arguments `records()` received.
     * @param  array<string, Column>  $columns
     * @return array<string, mixed>
     */
    private function summarizeCustomRecords(RecordList $list, ListSelection $selection, array $records, array $pagination, array $parameters, array $columns): array
    {
        $summarizers = array_filter(
            $this->displayedSummarizers($list->getSummarizers(), $columns),
            fn (array $summary): bool => $summary[1]->hasUsingCallback() && ! $summary[1]->isHidden() && $this->canSummarizeAttribute($selection, $summary[0]),
        );

        if (($summarizers === []) || ($records === [])) {
            return [];
        }

        $hasPages = $this->hasSummaryPages($pagination, $selection->perPage);
        $scopes = array_filter([
            'all' => $list->hasAllTableSummary(),
            'page' => $list->hasPageSummary() && ($hasPages || ! $list->hasAllTableSummary()),
        ]);
        $values = [];

        foreach (array_keys($scopes) as $scope) {
            foreach ($summarizers as $id => [$attribute, $summarizer]) {
                $values[$scope][$id] = $summarizer->evaluateUsing([
                    ...$parameters,
                    'attribute' => $attribute,
                    'scope' => $scope,
                    'records' => ($scope === 'page') ? $records : null,
                ]);
            }
        }

        return $this->summaryProps($summarizers, $values, null, $hasPages, false, $selection);
    }

    /** @param array<string, mixed> $pagination */
    private function hasSummaryPages(array $pagination, int $perPage): bool
    {
        return (($pagination['page'] ?? 1) > 1) || (($pagination['total'] ?? 0) > $perPage) || (($pagination['hasMore'] ?? false) === true)
            || (($pagination['previousCursor'] ?? null) !== null) || (($pagination['nextCursor'] ?? null) !== null);
    }

    /**
     * Summarizes a page of groups in place of the records, with the number of groups as the pagination total.
     *
     * @param  Builder<Model>  $records  The filtered records.
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function summarizeGroupsOnly(ListSummaries $summaries, RecordList $list, Builder $records, ListSelection $selection, int $page): array
    {
        $ids = array_keys($summaries->getSummarizers());
        $pagination = ['page' => $page, 'perPage' => $selection->perPage, 'total' => $summaries->countGroups()];

        if ($pagination['total'] === 0) {
            return [[], $pagination];
        }

        $groups = $summaries->groups($ids, direction: $selection->groupingDirection, window: [($page - 1) * $selection->perPage, $selection->perPage]);
        $titles = [];

        if ($groups !== []) {
            // Each group takes its title from one of its records, read as the table reads records.
            $representatives = clone $selection;
            $representatives->perPage = count($groups);
            $representatives->paginationMode = PaginationMode::Simple;
            $query = clone $records;
            $query->whereIn($summaries->getQualifiedRowKey(), array_column($groups, 'record'));

            foreach ($this->paginateFilteredQuery($query, $representatives, 1, null)->items() as $record) {
                $titles[(string) $record->key] = $record->group['title'] ?? '';
            }
        }

        $groups = array_map(static fn (array $group): array => ['key' => $group['key'], 'title' => $titles[(string) $group['record']] ?? '', 'values' => $group['values']], $groups);
        $values = $list->hasAllTableSummary() ? ['all' => $summaries->all($ids)] : [];

        return [$this->summaryProps($summaries->getSummarizers(), $values, $groups, $pagination['total'] > $selection->perPage, true, $selection), $pagination];
    }

    /**
     * The visible summaries under each visible column, keyed by summary ID.
     *
     * @param  array<string, array{string, Summarizer}>  $summarizers
     * @param  array<string, Column>  $columns
     * @return array<string, array{string, Summarizer}>
     */
    private function displayedSummarizers(array $summarizers, array $columns): array
    {
        return array_filter($summarizers, static fn (array $summary): bool => isset($columns[$summary[0]]));
    }

    /**
     * @param  array<string, array{string, Summarizer}>  $summarizers
     * @param  array{page?: array<string, mixed>, all?: array<string, mixed>}  $values
     * @param  list<array{key: ?string, title: string, values: array<string, mixed>, continues?: bool}> | null  $groups
     * @return array<string, mixed>
     */
    private function summaryProps(array $summarizers, array $values, ?array $groups, bool $hasPages, bool $isGroupsOnly, ListSelection $selection): array
    {
        $props = [];
        $hasPageRow = isset($values['page']) && ($hasPages || ! isset($values['all'])) && ! $isGroupsOnly;
        $label = $this->pluralModelLabel ?? Localization::get('filament-tables::table.default_plural_model_label');

        if ($hasPageRow) {
            $props['page'] = [
                'heading' => Localization::get($hasPages ? 'filament-tables::table.summary.subheadings.page' : 'filament-tables::table.summary.heading'),
                'columns' => $this->summaryColumns($summarizers, $values['page']),
            ];
        }

        if (isset($values['all'])) {
            $props['all'] = [
                'heading' => Localization::get($hasPageRow ? 'filament-tables::table.summary.subheadings.all' : 'filament-tables::table.summary.heading', ['label' => $label]),
                'columns' => $this->summaryColumns($summarizers, $values['all']),
            ];
        }

        $result = $props === [] ? [] : ['summaries' => $props];

        if ($groups !== null) {
            $result['groupSummaries'] = array_map(fn (array $group): array => [
                'id' => $selection->grouping?->getId() ?? '',
                'key' => $group['key'],
                'heading' => $isGroupsOnly ? $group['title'] : Localization::get('filament-tables::table.summary.subheadings.group', ['group' => $group['title'], 'label' => $label]),
                'columns' => $this->summaryColumns($summarizers, $group['values']),
            ], $groups);
        }

        if ($isGroupsOnly) {
            $result['groupsOnly'] = true;
        }

        return $result;
    }

    /**
     * @param  array<string, array{string, Summarizer}>  $summarizers
     * @param  array<string, mixed>  $values
     * @return object
     */
    private function summaryColumns(array $summarizers, array $values): object
    {
        $columns = [];

        foreach ($summarizers as $id => [$attribute, $summarizer]) {
            if (! array_key_exists($id, $values)) {
                continue;
            }

            $state = $values[$id];
            $label = $summarizer->getLabel();

            $columns[$attribute][] = [
                ...($label === null) ? [] : ['label' => $label],
                ...$summarizer->isLabelHidden() ? ['labelHidden' => true] : [],
                ...$summarizer instanceof Range
                    ? (($range = $summarizer->formatRange(is_array($state) ? [$state[0] ?? null, $state[1] ?? null] : [null, null])) === [] ? $summarizer->formatState(null) : ['range' => $range])
                    : $summarizer->formatState($state),
            ];
        }

        return (object) $columns;
    }

    /**
     * Gives each group summary the title its records show, and whether the group continues after this page.
     *
     * @param  list<array{key: ?string, record: int | string | null, values: array<string, mixed>}>  $summaries
     * @param  list<Record>  $records
     * @param  (Closure(): (string | false | null)) | null  $nextKey  The group key of the record after this page, or `false` without one.
     * @return list<array{key: ?string, title: string, values: array<string, mixed>, continues?: bool}>
     */
    private function pageGroupSummaries(array $summaries, array $records, ?Closure $nextKey): array
    {
        $titles = [];

        foreach ($records as $record) {
            if ($record->group !== null) {
                $titles[$record->group['key'] ?? ''] ??= $record->group['title'];
            }
        }

        $groups = [];

        foreach ($summaries as $summary) {
            if (isset($titles[$summary['key'] ?? ''])) {
                $groups[$summary['key'] ?? ''] = ['key' => $summary['key'], 'title' => $titles[$summary['key'] ?? ''], 'values' => $summary['values']];
            }
        }

        $last = end($records);

        if (($last instanceof Record) && ($last->group !== null) && ($nextKey !== null) && isset($groups[$last->group['key'] ?? ''])) {
            $next = $nextKey();
            $groups[$last->group['key'] ?? '']['continues'] = ($next !== false) && ($next === $last->group['key']);
        }

        // Keep the order in which the groups appear on the page.
        return array_values(array_filter(array_map(static fn (string $key): ?array => $groups[$key] ?? null, array_keys($titles))));
    }
}
