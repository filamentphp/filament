<?php

namespace Filament\Tables\Concerns;

use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Filters\Indicator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use RecursiveArrayIterator;
use RecursiveIteratorIterator;

trait CanSearchRecords
{
    /**
     * @var array<string, string | array<string, string | null> | null>
     */
    public array $tableColumnSearches = [];

    /**
     * @var ?string
     */
    public $tableSearch = '';

    #[Unexposed]
    public function updatedTableSearch(): void
    {
        if ($this->getTable()->persistsSearchInSession()) {
            if (is_string($this->tableSearch) && (! mb_check_encoding($this->tableSearch, 'UTF-8'))) {
                $this->tableSearch = '';
            }

            session()->put(
                $this->getTableSearchSessionKey(),
                $this->tableSearch,
            );
        }

        if ($this->getTable()->shouldDeselectAllRecordsWhenFiltered()) {
            $this->deselectAllTableRecords();
        }

        $this->resetPage();
    }

    /**
     * @param  string | null  $value
     */
    #[Unexposed]
    public function updatedTableColumnSearches($value = null, ?string $key = null): void
    {
        if (blank($value) && filled($key)) {
            if (in_array($key, $this->getReservedTableColumnSearchKeys(), strict: true)) {
                Arr::set($this->tableColumnSearches, $key, '');
            } else {
                Arr::forget($this->tableColumnSearches, $key);
            }
        }

        if ($this->getTable()->persistsColumnSearchesInSession()) {
            if (! mb_check_encoding($this->tableColumnSearches, 'UTF-8')) {
                $this->tableColumnSearches = [];
                $this->fillReservedTableColumnSearchKeys();
            }

            session()->put(
                $this->getTableColumnSearchesSessionKey(),
                $this->tableColumnSearches,
            );
        }

        if ($this->getTable()->shouldDeselectAllRecordsWhenFiltered()) {
            $this->deselectAllTableRecords();
        }

        $this->resetPage();
    }

    protected function applySearchToTableQuery(Builder $query): Builder
    {
        $this->applyColumnSearchesToTableQuery($query);
        $this->applyGlobalSearchToTableQuery($query);

        return $query;
    }

    protected function applyColumnSearchesToTableQuery(Builder $query): Builder
    {
        $table = $this->getTable();
        $shouldSplitSearchTermsByDefault = $table->shouldSplitSearchTerms();

        foreach ($this->getTableColumnSearches() as $column => $search) {
            if (blank($search)) {
                continue;
            }

            $column = $table->getColumn($column);

            if (! $column) {
                continue;
            }

            if ($column->getCloneForRecord(null)->isHidden()) {
                continue;
            }

            if (! $column->isIndividuallySearchable()) {
                continue;
            }

            if (! ($column->shouldSplitIndividualSearchTerms() ?? $shouldSplitSearchTermsByDefault)) {
                $query->where(function (Builder $query) use ($column, $search): void {
                    $isFirst = true;

                    $column->applySearchConstraint(
                        $query,
                        $search,
                        $isFirst,
                    );
                });

                continue;
            }

            foreach ($this->extractTableSearchWords($search) as $searchWord) {
                $query->where(function (Builder $query) use ($column, $searchWord): void {
                    $isFirst = true;

                    $column->applySearchConstraint(
                        $query,
                        $searchWord,
                        $isFirst,
                    );
                });
            }
        }

        return $query;
    }

    /**
     * @return array<string>
     */
    protected function extractTableSearchWords(string $search): array
    {
        // Match the search input's `maxlength` before expanding words into query constraints.
        $search = mb_substr($search, 0, 1000, 'UTF-8');

        $searchWords = array_filter(
            str_getcsv(preg_replace('/(\s|\x{3164}|\x{1160})+/u', ' ', $search), separator: ' ', escape: '\\'),
            fn ($word): bool => filled($word),
        );

        return (count($searchWords) > 50) ? [$search] : $searchWords;
    }

    protected function applyGlobalSearchToTableQuery(Builder $query): Builder
    {
        $search = $this->getTableSearch();

        if (blank($search)) {
            return $query;
        }

        if ($this->getTable()->hasSearchUsingCallback()) {
            $this->getTable()->callSearchUsing($query, $search);

            return $query;
        }

        if (! $this->getTable()->shouldSplitSearchTerms()) {
            $query->where(function (Builder $query) use ($search): void {
                $isFirst = true;

                foreach ($this->getTable()->getColumns() as $column) {
                    if ($column->getCloneForRecord(null)->isHidden()) {
                        continue;
                    }

                    if (! $column->isGloballySearchable()) {
                        continue;
                    }

                    $column->applySearchConstraint(
                        $query,
                        $search,
                        $isFirst,
                    );
                }

                $this->getTable()->applyExtraSearchConstraints($query, $search, $isFirst);
            });

            return $query;
        }

        foreach ($this->extractTableSearchWords($search) as $searchWord) {
            $query->where(function (Builder $query) use ($searchWord): void {
                $isFirst = true;

                foreach ($this->getTable()->getColumns() as $column) {
                    if ($column->getCloneForRecord(null)->isHidden()) {
                        continue;
                    }

                    if (! $column->isGloballySearchable()) {
                        continue;
                    }

                    $column->applySearchConstraint(
                        $query,
                        $searchWord,
                        $isFirst,
                    );
                }

                $this->getTable()->applyExtraSearchConstraints($query, $searchWord, $isFirst);
            });
        }

        return $query;
    }

    #[Unexposed]
    public function getTableSearch(): ?string
    {
        return filled($this->tableSearch) ? Str::trim(strval($this->tableSearch)) : null;
    }

    #[Unexposed]
    public function hasTableSearch(): bool
    {
        return filled($this->tableSearch);
    }

    #[Exposed]
    public function resetTableSearch(): void
    {
        $this->tableSearch = '';
        $this->updatedTableSearch();
    }

    #[Exposed]
    public function resetTableColumnSearch(string $column): void
    {
        $this->updatedTableColumnSearches(null, $column);
    }

    #[Unexposed]
    public function resetTableColumnSearches(): void
    {
        $this->tableColumnSearches = [];
        $this->fillReservedTableColumnSearchKeys();
        $this->updatedTableColumnSearches();
    }

    /**
     * @return array<int, string>
     */
    protected function getReservedTableColumnSearchKeys(): array
    {
        return ['at', 'concat', 'constructor', 'entries', 'every', 'fill', 'filter', 'find', 'flat', 'includes', 'join', 'keys', 'length', 'map', 'pop', 'push', 'reduce', 'reverse', 'shift', 'slice', 'some', 'sort', 'splice', 'unshift', 'values', 'with'];
    }

    protected function fillReservedTableColumnSearchKeys(): void
    {
        $reservedKeys = $this->getReservedTableColumnSearchKeys();

        foreach ($this->getTable()->getColumns() as $column) {
            if (! $column->isIndividuallySearchable()) {
                continue;
            }

            $columnName = $column->getName();

            // Other names already read back as an empty search from a JSON array, so only reserved names need seeding.
            if (! in_array($columnName, $reservedKeys, strict: true)) {
                continue;
            }

            if (Arr::has($this->tableColumnSearches, $columnName)) {
                continue;
            }

            Arr::set($this->tableColumnSearches, $columnName, '');
        }
    }

    #[Unexposed]
    public function getTableSearchIndicator(): Indicator
    {
        return Indicator::make(__('filament-tables::table.fields.search.indicator') . ': ' . $this->getTableSearch())
            ->removeLivewireClickHandler('resetTableSearch');
    }

    /**
     * @return array<Indicator>
     */
    #[Unexposed]
    public function getTableColumnSearchIndicators(): array
    {
        $indicators = [];

        foreach ($this->getTable()->getColumns() as $column) {
            if ($column->getCloneForRecord(null)->isHidden()) {
                continue;
            }

            if (! $column->isIndividuallySearchable()) {
                continue;
            }

            $columnName = $column->getName();

            $search = Arr::get($this->tableColumnSearches, $columnName);

            if (blank($search)) {
                continue;
            }

            $indicators[] = Indicator::make("{$column->getLabel()}: {$search}")
                ->removeLivewireClickHandler("resetTableColumnSearch('{$columnName}')");
        }

        return $indicators;
    }

    /**
     * @param  array<string, string | array<string, string | null> | null>  $searches
     * @return array<string, string | array<string, string | null> | null>
     */
    protected function castTableColumnSearches(array $searches): array
    {
        return array_map(
            fn (string | array | null $search): array | string => is_array($search) ?
                $this->castTableColumnSearches($search) :
                strval($search),
            $searches,
        );
    }

    /**
     * @return array<string, string | null>
     */
    #[Unexposed]
    public function getTableColumnSearches(): array
    {
        // Example input of `$this->tableColumnSearches`:
        // [
        //     'number' => '12345 ',
        //     'customer' => [
        //         'name' => ' john Smith',
        //     ],
        // ]

        // The `$this->tableColumnSearches` array is potentially nested.
        // So, we iterate through it deeply:
        $iterator = new RecursiveIteratorIterator(
            new RecursiveArrayIterator($this->tableColumnSearches), /** @phpstan-ignore argument.type */
            RecursiveIteratorIterator::SELF_FIRST,
        );

        $searches = [];
        $path = [];

        foreach ($iterator as $key => $value) {
            $path[$iterator->getDepth()] = $key;

            if (is_array($value)) {
                continue;
            }

            // Nested array keys are flattened into `dot.syntax`.
            $searches[
                implode('.', array_slice($path, 0, $iterator->getDepth() + 1))
            ] = trim(strval($value));
        }

        return $searches;

        // Example output:
        // [
        //     'number' => '12345',
        //     'customer.name' => 'john smith',
        // ]
    }

    #[Unexposed]
    public function getTableSearchSessionKey(): string
    {
        return $this->getTableSessionKey('search', isTenantScoped: true);
    }

    #[Unexposed]
    public function getTableColumnSearchesSessionKey(): string
    {
        return $this->getTableSessionKey('column_search', isTenantScoped: true);
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    protected function shouldPersistTableSearchInSession(): bool
    {
        return false;
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    protected function shouldPersistTableColumnSearchInSession(): bool
    {
        return false;
    }
}
