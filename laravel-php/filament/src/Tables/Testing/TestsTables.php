<?php

namespace Filament\Tables\Testing;

use BackedEnum;
use Closure;
use Filament\Actions\Testing\TestAction;
use Filament\Resources\Record;
use Filament\Testing\TestPage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Lang;
use Illuminate\Testing\Assert;

/**
 * @phpstan-import-type Node from TestPage
 * @phpstan-import-type TableAction from TestPage
 *
 * @phpstan-type TableProps array{
 *     records:list<array{key:string, cells:list<Node>, recordActions?:list<Node>}>,
 *     emptyState?:list<Node>, layoutSlots?:list<Node>,
 *     recordSelection?:array{token:string},
 *     columns:list<array{name:string, label:string, sortable:bool, individuallySearchable?:bool}>,
 *     searchable?:bool, search?:string, columnSearches?:array<string,string>,
 *     filters:list<Node>, filterForms?:array<string,list<Node>>, appliedFilters?:array<string,mixed>, filterDrafts?:array<string,mixed>,
 *     filterIndicators?:list<array{filter:string, removable:bool, removeField:?string}>,
 *     activeTab?:string, sorts?:list<array{name:string}>, sort:?string, direction:string,
 *     paginationPageOptions:list<int>, page?:int, perPage:int, total?:int, hasMore?:bool,
 *     cursor?:string, nextCursor?:?string, previousCursor?:?string
 * }
 * @phpstan-type RenderedTable array{key:string, form:?string, props:TableProps, node:Node}
 */
trait TestsTables
{
    protected ?string $tableKey = null;

    /** @var array<string, array<string, array<string, mixed>>> */
    protected array $tableSelections = [];

    public function table(string $key): static
    {
        $this->tableKey = $key;

        return $this;
    }

    /** @return RenderedTable */
    protected function currentTable(): array
    {
        if ($this->failedStatus !== null) {
            Assert::fail("The last request failed with HTTP {$this->failedStatus}.");
        }

        return $this->findTable($this->tableKey) ?? Assert::fail('No visible table found.');
    }

    /** @return RenderedTable|null */
    protected function findTable(?string $key): ?array
    {
        $table = null;

        foreach ([null, ...array_keys($this->forms)] as $form) {
            foreach ($form === null ? $this->components($this->schema, []) : $this->nodes($form) as $node) {
                if (($node['type'] !== 'table') || ($node['hidden'] ?? false) || ! isset($node['key'], $node['props']['records'])) {
                    continue;
                }

                if (($key !== null) && ($node['key'] !== $key)) {
                    continue;
                }

                if ($table !== null) {
                    Assert::fail('Expected a single visible table. Specify its key using table().');
                }

                /** @var TableProps $props */
                $props = $node['props'];
                $table = ['key' => $node['key'], 'form' => $form, 'props' => $props, 'node' => $node];
            }
        }

        return $table;
    }

    protected function tableRecordKey(Model | Record | int | string $record): string
    {
        $key = match (true) {
            $record instanceof Model => $record->getKey(),
            $record instanceof Record => $record->key,
            default => $record,
        };

        if (! is_string($key) && ! is_int($key)) {
            Assert::fail('Expected a table record with a string or integer key.');
        }

        return (string) $key;
    }

    /** @param iterable<Model | Record | int | string> $records */
    public function assertCanSeeTableRecords(iterable $records, bool $inOrder = false): static
    {
        $positions = array_flip(array_column($this->currentTable()['props']['records'], 'key'));
        $previous = -1;

        foreach ($records as $record) {
            $key = $this->tableRecordKey($record);
            Assert::assertArrayHasKey($key, $positions, "Record [{$key}] not found on the current table page.");

            if ($inOrder) {
                Assert::assertGreaterThan($previous, $positions[$key], "Record [{$key}] is out of order.");
                $previous = $positions[$key];
            }
        }

        return $this;
    }

    /** @param iterable<Model | Record | int | string> $records */
    public function assertCanNotSeeTableRecords(iterable $records): static
    {
        $positions = array_flip(array_column($this->currentTable()['props']['records'], 'key'));

        foreach ($records as $record) {
            $key = $this->tableRecordKey($record);
            Assert::assertArrayNotHasKey($key, $positions, "Unexpected record [{$key}] on the current table page.");
        }

        return $this;
    }

    public function assertCountTableRecords(int $count): static
    {
        $props = $this->currentTable()['props'];
        $total = $props['total'] ?? Assert::fail('This table does not count its records.');
        Assert::assertSame($count, $total, 'Unexpected total number of table records.');

        return $this;
    }

    /** @param iterable<Model | Record | int | string> $records */
    public function selectTableRecords(iterable $records): static
    {
        $table = $this->currentTable();
        $selection = $this->tableSelection($table['props']);
        $keys = [];

        foreach ($records as $record) {
            $keys[] = $this->tableRecordKey($record);
        }

        if ($keys === []) {
            $selection['selection'] = null;
        } else {
            $toolbar = $this->components($this->tableActionSlots($table), $table['form'] === null ? [] : $this->shown($table['form']), stopAtTables: true);
            Assert::assertTrue(array_any(iterator_to_array($toolbar, false), static fn (array $node): bool => ($node['props']['bulk'] ?? false)
                && ! ($node['hidden'] ?? false) && ! ($node['props']['hiddenTrigger'] ?? false)), 'This table has no visible bulk actions.');
            $selection['select'] = $keys;
        }

        return $this->requestTableRecords($table, $selection);
    }

    /**
     * @param  RenderedTable  $table
     * @return list<Node>
     */
    protected function tableActionSlots(array $table): array
    {
        /** @var list<Node> $slots */
        $slots = $table['node']['schema'] ?? [];
        $areas = array_filter($slots, static fn (array $slot): bool => in_array($slot['props']['slot'] ?? null, ['header', 'footer'], true));
        $custom = array_any($areas, static fn (array $slot): bool => $slot['props']['slot'] === 'header');
        $placed = [];

        if ($custom) {
            foreach ($this->components(array_values($areas), $table['form'] === null ? [] : $this->shown($table['form']), stopAtTables: true) as $node) {
                if (! ($node['hidden'] ?? false)) {
                    $placed[$node['type']] = true;
                }
            }
        }

        return array_values(array_filter($slots, static fn (array $slot): bool => match ($slot['props']['slot'] ?? null) {
            'header', 'footer' => true,
            'headerActions' => ! $custom || isset($placed['table-header-actions']),
            'toolbarActions' => ! $custom || isset($placed['table-toolbar-actions']),
            default => false,
        }));
    }

    /** @return array{list<Node>, TableAction|null, ?string} */
    protected function tableActionSource(TestAction $target): array
    {
        $table = $this->currentTable();
        $record = $target->getTable();
        $context = [...$this->tableSelection($table['props']), 'component' => $table['key']];
        $context['filters'] = (object) $context['filters'];

        if (! $target->isBulk()) {
            unset($context['selection']);
        }

        if (is_bool($record) || $record === null) {
            return [$this->tableActionSlots($table), $context, $table['form']];
        }

        Assert::assertFalse($target->isBulk(), 'A bulk action cannot target one record.');
        $context['key'] = $this->tableRecordKey($record);

        foreach ($table['props']['records'] as $row) {
            if ($row['key'] === $context['key']) {
                return [$row['recordActions'] ?? [], $context, $table['form']];
            }
        }

        Assert::fail("Record [{$context['key']}] not found on the current table page.");
    }

    /**
     * @param  TableAction  $selection
     * @param  array<string,mixed>  $result
     * @return array<string,mixed>
     */
    protected function finishBulkAction(array $selection, array $result): array
    {
        $bulk = $result['result'] ?? null;

        if (! is_array($bulk) || ! is_array($bulk['bulkResults'] ?? null)) {
            return $result;
        }

        $statuses = array_column($bulk['bulkResults'], 'status');
        $total = count($statuses);
        $completed = count(array_keys($statuses, 'completed', true));

        if (! isset($result['outcome']) && (! $total || $completed !== $total)) {
            $result['message'] ??= is_string($bulk['message'] ?? null) ? $bulk['message'] : null;
            $unknown = in_array('unknown', $statuses, true);
            $result['outcome'] = $unknown ? 'unknown' : ($completed ? 'partialSuccess' : 'failure');

            if ($unknown) {
                $result['message'] ??= $this->translations['filament-tables::table.bulk_actions.feedback.unknown'];
            } elseif (! isset($result['message'])) {
                $key = 'filament-tables::table.bulk_actions.feedback.incomplete';
                $locale = $this->pluralLocales[$key] ?? 'en';
                $language = explode('-', str_replace('_', '-', $locale))[0];
                $line = Lang::getSelector()->choose($this->translations[$key], $total, $language);
                Assert::assertIsString($line);
                $result['message'] = preg_replace(
                    ['/:(?:completed|Completed|COMPLETED)\b/', '/:(?:count|Count|COUNT)\b/'],
                    [(string) $completed, (string) $total],
                    $line,
                );
            }
        }

        if ($bulk['deselectRecordsAfterCompletion'] ?? true) {
            $selection['selection'] = null;
        }

        $this->refreshTableRecords($selection);

        return $result;
    }

    /** @param TableAction $selection */
    protected function refreshTableRecords(array $selection): void
    {
        $table = $this->findTable($selection['component']);

        if ($table === null) {
            return;
        }

        unset($selection['component'], $selection['key']);
        $response = $this->response;
        $this->requestTableRecords($table, $selection);
        $this->response->assertOk();
        $this->response = $response;
    }

    public function assertTableColumnExists(string $name, ?Closure $checkColumnUsing = null): static
    {
        $columns = array_column($this->currentTable()['props']['columns'], column_key: null, index_key: 'name');
        Assert::assertArrayHasKey($name, $columns, "Table column [{$name}] not found.");

        if ($checkColumnUsing !== null) {
            Assert::assertTrue($checkColumnUsing($columns[$name]), "Table column [{$name}] failed the check.");
        }

        return $this;
    }

    public function assertTableColumnDoesNotExist(string $name): static
    {
        Assert::assertNotContains($name, array_column($this->currentTable()['props']['columns'], 'name'), "Unexpected table column [{$name}].");

        return $this;
    }

    public function assertTableColumnVisible(string $name): static
    {
        return $this->assertTableColumnExists($name);
    }

    protected function tableColumnState(string $name, Model | Record | int | string $record): mixed
    {
        $props = $this->currentTable()['props'];
        $index = array_search($name, array_column($props['columns'], 'name'), true);
        Assert::assertNotFalse($index, "Table column [{$name}] not found.");
        $key = $this->tableRecordKey($record);

        foreach ($props['records'] as $row) {
            if ($row['key'] === $key) {
                $cell = $row['cells'][$index];

                // A color list keeps its blank swatches in place.
                if (($cell['type'] === 'color-column') && is_array($cell['props']['items'] ?? null)) {
                    return array_column($cell['props']['items'], 'state');
                }

                if (($cell['type'] === 'text-column') && is_array($cell['props']['items'] ?? null)) {
                    return array_values(array_filter(array_column($cell['props']['items'], 'state'), static fn (mixed $value): bool => ($value !== null) && ($value !== '')));
                }

                Assert::assertArrayHasKey('state', $cell['props'], "Table column [{$name}] has no displayed state for record [{$key}].");

                return $cell['props']['state'];
            }
        }

        Assert::fail("Record [{$key}] not found on the current table page.");
    }

    public function assertTableColumnStateSet(string $name, mixed $state, Model | Record | int | string $record): static
    {
        Assert::assertSame($state, $this->tableColumnState($name, $record), "Unexpected state for table column [{$name}].");

        return $this;
    }

    public function assertTableColumnStateNotSet(string $name, mixed $state, Model | Record | int | string $record): static
    {
        Assert::assertNotSame($state, $this->tableColumnState($name, $record), "Unexpected state for table column [{$name}].");

        return $this;
    }

    public function goToTablePage(int $page): static
    {
        $table = $this->currentTable();
        $props = $table['props'];
        $total = $props['total'] ?? Assert::fail('Use nextTablePage() or previousTablePage() on this table.');
        Assert::assertNotEmpty($props['paginationPageOptions'], 'This table is not paginated.');
        Assert::assertGreaterThanOrEqual(1, $page);
        Assert::assertLessThanOrEqual(max(1, ceil($total / $props['perPage'])), $page);

        return $this->requestTableRecords($table, ['page' => $page]);
    }

    public function nextTablePage(): static
    {
        return $this->moveTablePage(true);
    }

    public function previousTablePage(): static
    {
        return $this->moveTablePage(false);
    }

    protected function moveTablePage(bool $forward): static
    {
        $table = $this->currentTable();
        $props = $table['props'];
        Assert::assertNotEmpty($props['paginationPageOptions'], 'This table is not paginated.');

        if (isset($props['page'])) {
            $page = $props['page'] + ($forward ? 1 : -1);
            $hasMore = $props['hasMore'] ?? (isset($props['total']) && ($props['total'] > $props['page'] * $props['perPage']));
            Assert::assertTrue($forward ? $hasMore : ($page >= 1), 'No further table page.');

            return $this->requestTableRecords($table, ['page' => $page]);
        }

        $cursor = $props[$forward ? 'nextCursor' : 'previousCursor'] ?? Assert::fail('No further table page.');

        return $this->requestTableRecords($table, ['cursor' => $cursor]);
    }

    /**
     * @param  TableProps  $props
     * @return array{sort:?string, direction:string, perPage:int, selection?:string, tab?:string, page?:int, cursor?:string, filters:array<string, mixed>, search?:string, columnSearches?:object}
     */
    protected function tableSelection(array $props): array
    {
        return [
            'sort' => $props['sort'],
            'direction' => $props['direction'],
            'perPage' => $props['perPage'],
            ...isset($props['recordSelection']) ? ['selection' => $props['recordSelection']['token']] : [],
            ...isset($props['search']) ? ['search' => $props['search']] : [],
            ...isset($props['columnSearches']) ? ['columnSearches' => (object) $props['columnSearches']] : [],
            ...isset($props['activeTab']) ? ['tab' => $props['activeTab']] : [],
            ...isset($props['page']) ? ['page' => $props['page']] : [],
            ...isset($props['cursor']) ? ['cursor' => $props['cursor']] : [],
            'filters' => $props['appliedFilters'] ?? [],
        ];
    }

    /** @param  array<string, Node>|null  $nodes */
    protected function refreshFormTables(string $form, ?array $nodes = null): void
    {
        $selections = $this->tableSelections[$form] ?? [];

        if (! $selections) {
            return;
        }

        unset($this->tableSelections[$form]);

        if ($nodes !== null) {
            $replaced = $this->components(array_values($nodes), $this->shown($form));
            $keys = array_column(iterator_to_array($replaced, false), 'key');
        }

        $response = $this->response;

        foreach ($this->nodes($form) as $node) {
            if (($node['type'] !== 'table') || ($node['hidden'] ?? false) || ! isset($node['key'], $selections[$node['key']], $node['props']['records'])) {
                continue;
            }

            if (isset($keys) && ! in_array($node['key'], $keys, true)) {
                $this->tableSelections[$form][$node['key']] = $selections[$node['key']];

                continue;
            }

            /** @var TableProps $props */
            $props = $node['props'];
            $this->requestTableRecords(['key' => $node['key'], 'form' => $form, 'props' => $props, 'node' => $node], $selections[$node['key']]);

            if ($this->failedStatus !== null) {
                return;
            }
        }

        $this->response = $response;
    }

    /**
     * @param  RenderedTable  $table
     * @param  array<string, mixed>  $changes
     */
    protected function requestTableRecords(array $table, array $changes, bool $keepDrafts = true): static
    {
        $arguments = $this->tableSelection($table['props']);
        unset($arguments['cursor']);

        if (isset($arguments['page'])) {
            $arguments['page'] = 1;
        }

        $arguments = array_replace($arguments, $changes);

        foreach (['selection', 'search', 'columnSearches'] as $key) {
            if (! isset($arguments[$key])) {
                unset($arguments[$key]);
            }
        }

        // Omitting filters restores defaults. An empty object clears them.
        if (isset($arguments['filters'])) {
            $arguments['filters'] = (object) $arguments['filters'];
        } else {
            unset($arguments['filters']);
        }

        $form = $table['form'];
        $response = $this->call($form, $table['key'], 'getRecords', $arguments, 'read');

        if ($response === null) {
            return $this;
        }

        Assert::assertIsArray($response['result'], 'The table request did not return records.');
        Assert::assertArrayHasKey('records', $response['result']);

        /** @var TableProps $result */
        $result = $response['result'];

        if ($keepDrafts && isset($table['props']['filterDrafts'])) {
            $result['filterDrafts'] = $table['props']['filterDrafts'];
        }

        foreach ($result['filters'] as $filter) {
            // Associative decoding turns empty rule settings from `{}` into `[]`. Keep the applied rule tree intact.
            $name = $filter['props']['name'] ?? null;

            if (($filter['type'] === 'rule-builder') && is_string($name) && isset($result['appliedFilters'][$name], $arguments['filters']->{$name})) {
                $result['appliedFilters'][$name] = $arguments['filters']->{$name};
            }
        }

        $updated = [$table['key'] => [
            ...$table['node'],
            'props' => $result,
            'schema' => [...($result['emptyState'] ?? []), ...($result['layoutSlots'] ?? [])],
        ]];

        if ($form === null) {
            $this->schema = $this->replaceNodes($this->schema, $updated);
        } else {
            /** @var list<Node> $children */
            $children = $this->forms[$form]['schema'] ?? [];
            $this->forms[$form]['schema'] = $this->replaceNodes($children, $updated);
            $this->tableSelections[$form][$table['key']] = $this->tableSelection($result);
        }

        return $this;
    }

    public function searchTable(?string $search = null): static
    {
        $table = $this->currentTable();
        Assert::assertTrue($table['props']['searchable'] ?? false, 'This table is not searchable.');

        return $this->requestTableRecords($table, ['search' => $search === '' ? null : $search]);
    }

    /** @param array<string, string|null> $searches */
    public function searchTableColumns(array $searches): static
    {
        $table = $this->currentTable();
        $columns = array_column($table['props']['columns'], column_key: null, index_key: 'name');
        $terms = [];

        foreach ($searches as $name => $search) {
            Assert::assertTrue($columns[$name]['individuallySearchable'] ?? false, "Cannot search table column [{$name}].");

            if (($search !== null) && ($search !== '')) {
                $terms[$name] = $search;
            }
        }

        return $this->requestTableRecords($table, ['columnSearches' => $terms !== [] ? (object) $terms : null]);
    }

    public function sortTable(?string $name = null, ?string $direction = null): static
    {
        $table = $this->currentTable();
        $props = $table['props'];

        if ($name !== null) {
            $sortable = array_column($props['columns'], 'sortable', 'name');
            Assert::assertTrue(($sortable[$name] ?? false) || in_array($name, array_column($props['sorts'] ?? [], 'name'), true), "Cannot sort the table by [{$name}].");
        }

        if (($direction === null) && ($name !== null) && ($name === $props['sort'])) {
            if ($props['direction'] === 'asc') {
                $direction = 'desc';
            } else {
                $name = null;
            }
        }

        return $this->requestTableRecords($table, ['sort' => $name, 'direction' => $direction ?? 'asc']);
    }

    /**
     * @param  TableProps  $props
     * @return Node
     */
    protected function tableFilter(array $props, string $name): array
    {
        $filter = isset($props['filterForms'][$name]) ? ['type' => 'form', 'props' => ['name' => $name, 'schema' => $props['filterForms'][$name]]] : null;
        $shown = $this->shownValues($props['filters'], $props['appliedFilters'] ?? []);

        foreach ($this->components($props['filters'], $shown) as $field) {
            if ((($field['props']['name'] ?? null) === $name) || (($field['hidden'] ?? false) && ! isset($field['props']['name']) && (($field['key'] ?? null) === "filters.{$name}"))) {
                $filter = $field;

                break;
            }
        }

        Assert::assertNotNull($filter, "Table filter [{$name}] not found.");

        return $filter;
    }

    public function assertTableFilterExists(string $name, ?Closure $checkFilterUsing = null): static
    {
        $filter = $this->tableFilter($this->currentTable()['props'], $name);

        if ($checkFilterUsing !== null) {
            Assert::assertTrue($checkFilterUsing($filter['props']), "Table filter [{$name}] failed the check.");
        }

        return $this;
    }

    public function assertTableFilterVisible(string $name): static
    {
        $filter = $this->tableFilter($this->currentTable()['props'], $name);
        Assert::assertFalse($filter['hidden'] ?? false, "Table filter [{$name}] is hidden.");

        return $this;
    }

    public function assertTableFilterHidden(string $name): static
    {
        $filter = $this->tableFilter($this->currentTable()['props'], $name);
        Assert::assertTrue($filter['hidden'] ?? false, "Table filter [{$name}] is visible.");

        return $this;
    }

    public function filterTable(string $name, mixed $data = null): static
    {
        $table = $this->currentTable();
        $filter = $this->tableFilter($table['props'], $name);
        Assert::assertFalse($filter['hidden'] ?? false, "Table filter [{$name}] is hidden.");
        Assert::assertFalse($filter['props']['disabled'] ?? false, "Table filter [{$name}] is disabled.");
        Assert::assertFalse($filter['props']['readOnly'] ?? false, "Table filter [{$name}] is read-only.");
        $props = $table['props'];
        $filters = ($props['appliedFilters'] ?? []) + ($props['filterDrafts'] ?? []);
        $filters[$name] = match (true) {
            $data instanceof Model => $this->tableRecordKey($data),
            $data instanceof BackedEnum => $data->value,
            in_array($filter['type'], ['toggle', 'checkbox'], true) => $data ?? true,
            default => $data,
        };

        $shown = $this->shownValues($props['filters'], $filters);

        foreach ($props['filterForms'] ?? [] as $key => $schema) {
            $values = $filters[$key] ?? [];
            Assert::assertIsArray($values, "Expected fields for table filter [{$key}].");
            $values = $this->shownValues($schema, $values);

            if (array_filter($values, static fn (mixed $value): bool => ! in_array($value, [null, '', false], true))) {
                $shown[$key] = $values;
            }
        }

        return $this->requestTableRecords($table, ['filters' => array_filter($shown, static fn (mixed $value): bool => ($value !== null) && ($value !== ''))], keepDrafts: false);
    }

    public function resetTableFilters(): static
    {
        return $this->requestTableRecords($this->currentTable(), ['filters' => null], keepDrafts: false);
    }

    public function removeTableFilter(string $filter, ?string $field = null): static
    {
        $table = $this->currentTable();
        $props = $table['props'];
        $filters = $props['appliedFilters'] ?? [];
        Assert::assertArrayHasKey($filter, $filters, "Table filter [{$filter}] is not applied.");

        foreach ($props['filterIndicators'] ?? [] as $indicator) {
            if (($indicator['filter'] === $filter) && (($field === null) || ($field === $indicator['removeField']))) {
                Assert::assertTrue($indicator['removable'], "Table filter [{$filter}] cannot be removed.");
            }
        }

        if ($field === null) {
            unset($filters[$filter]);
        } else {
            $data = $filters[$filter] ?? null;
            Assert::assertArrayHasKey($filter, $props['filterForms'] ?? []);
            Assert::assertIsArray($data);
            Assert::assertArrayHasKey($field, $data, "Field [{$field}] not found in table filter [{$filter}].");
            unset($data[$field]);

            if ($data === []) {
                unset($filters[$filter]);
            } else {
                $filters[$filter] = $data;
            }
        }

        return $this->requestTableRecords($table, ['filters' => $filters]);
    }

    public function removeTableFilters(): static
    {
        $table = $this->currentTable();
        $props = $table['props'];
        $locked = [];

        foreach ($props['filterIndicators'] ?? [] as $indicator) {
            if (! $indicator['removable']) {
                $locked[$indicator['filter']] = true;
            }
        }

        return $this->requestTableRecords($table, [
            'filters' => array_intersect_key($props['appliedFilters'] ?? [], $locked),
            'search' => null,
            'columnSearches' => null,
        ], keepDrafts: false);
    }
}
