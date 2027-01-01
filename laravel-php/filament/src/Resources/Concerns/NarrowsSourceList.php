<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\BaseFilter;
use Filament\Resources\Filters\QueryFilter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TernaryFilter;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\Filters\TrashedFilter;
use Filament\Resources\RecordList;
use Filament\Tables\Columns\Column;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use LogicException;

trait NarrowsSourceList
{
    private bool $isSourceList = false;

    private bool $isProviderOverride = false;

    /** @internal */
    public function forSource(RecordList $source): static
    {
        $list = $this->withDefaults($source);
        $list->isSourceList = true;

        return $list;
    }

    /** @return non-empty-list<RecordList> */
    private function sourceLists(): array
    {
        $lists = [$this];
        $list = $this;

        while ($list->isSourceList && ($list->defaults !== null)) {
            $lists[] = $list = $list->defaults;
        }

        return array_reverse($lists);
    }

    /** @return non-empty-list<positive-int> */
    private function sourcePageOptions(): array
    {
        $lists = $this->sourceLists();
        $allowed = $this->validatePageOptions(array_shift($lists)->getPaginationPageOptions());

        foreach ($lists as $list) {
            $options = $list->overrides('getPaginationPageOptions')
                ? $this->validatePageOptions($list->getPaginationPageOptions())
                : $list->configuredPageOptions();

            if (($options !== null) && array_diff($options, $allowed)) {
                throw new LogicException('Use only page sizes supported by the data source list.');
            }

            $allowed = $options ?? $allowed;
        }

        return $allowed;
    }

    private function sourcePaginationMode(): PaginationMode
    {
        $lists = $this->sourceLists();
        $mode = array_shift($lists)->getPaginationMode();

        foreach ($lists as $list) {
            $requested = $list->overrides('getPaginationMode') ? $list->getPaginationMode() : $list->configuredPaginationMode();

            if (($requested !== null) && ($requested !== $mode)) {
                throw new LogicException('Use the pagination mode supported by the data source.');
            }
        }

        return $mode;
    }

    /**
     * Check each consumer against its immediate parent, not just the provider.
     * An attribute denied to the current caller isn't an unknown attribute.
     *
     * @param  array<string, Attribute>  $attributes
     * @param  array<string, true>  $declared
     * @param  array<string, array<string> | Closure | null>  $queries
     * @param  array<string, Column>  $columns
     * @return array<string, bool>
     */
    private function validateSourceCapabilities(array $attributes, array $declared, array $queries, ?string $defaultSort, PaginationMode $mode, array $columns, ?Table $table): array
    {
        if ($this->resolveQueryModifiers() || ($this->getSearchUsing() !== null) || array_filter($queries)) {
            throw new LogicException('A data source applies its own filtering, search and sorting. Remove the Eloquent query callbacks.');
        }

        if ($this->getSummarizers() !== []) {
            throw new LogicException('A data source does not support summaries.');
        }

        if ($queries && ($mode === PaginationMode::Cursor)) {
            throw new LogicException('Cursor pagination does not support named sorts.');
        }

        $lists = $this->sourceLists();
        $named = $lists[0]->getSortQueries();
        $requestedSorts = [];
        $only = array_keys($declared);
        $sorts = [...$only, ...array_keys($named)];
        $searchable = array_values(array_filter($only, static fn (string $name): bool => ! str_contains($name, '.')));
        $individual = $searchable;
        $inferSearch = $lists[0]->getSearchableAttributes() === null;

        foreach ($lists as $list) {
            $queries = $list->getSortQueries();

            if (array_filter($queries) || array_diff_key($queries, $named)) {
                throw new LogicException('Define named sorts on the data source. Use `sorts()` to limit them.');
            }

            $only = $this->narrowChoices('attribute', $list->getOnly(), $only);

            // Inherited choices disappear with their attribute. Explicitly asking for it is an error.
            foreach ([...($list->sorts ?? []), ...($list->searchable ?? []), ...($list->individuallySearchable ?? [])] as $name) {
                if (isset($declared[$name]) && ! in_array($name, $only, true)) {
                    throw new LogicException("Attribute [{$name}] is excluded by `only()`.");
                }
            }

            $choices = $list->getSorts();
            $sorts = $this->narrowChoices('sort', $choices, $sorts);

            // The provider's allowlist can include sorts disabled for this caller.
            if ($list === $lists[0] || $list->isProviderOverride) {
                foreach ($choices ?? [] as $name) {
                    if (isset($attributes[$name]) && ! array_key_exists($name, $named) && ! $attributes[$name]->supportsSourceSort()) {
                        throw new LogicException("The data source does not support sorting by [{$name}].");
                    }
                }
            } else {
                $requestedSorts += array_fill_keys($list->sorts ?? [], true);
            }

            $individual = $this->narrowChoices('individual search', $list->getIndividuallySearchableAttributes(), $individual);
            $requested = $list->getSearchableAttributes();

            if ($inferSearch && ($requested !== null)) {
                foreach ($requested as $name) {
                    if (isset($attributes[$name]) && ! $attributes[$name]->isSourceSearchable()) {
                        throw new LogicException("The data source does not support searching [{$name}].");
                    }
                }

                $inferSearch = false;
            }

            $searchable = $this->narrowChoices('search', $requested, $searchable);
        }

        if ($defaultSort !== null) {
            $this->narrowChoices('default sort', [$defaultSort], $sorts);
            $requestedSorts[$defaultSort] = true;

            if (isset($declared[$defaultSort]) && ! in_array($defaultSort, $only, true)) {
                throw new LogicException("The default sort [{$defaultSort}] is excluded by `only()`.");
            }
        }

        foreach (array_diff_key(array_intersect_key($attributes, $requestedSorts), $named) as $name => $attribute) {
            if (! $attribute->isSortable($columns[$name] ?? null, $table)) {
                throw new LogicException("The data source does not support sorting by [{$name}].");
            }
        }

        return $requestedSorts;
    }

    /**
     * @param  list<string> | null  $requested
     * @param  list<string>  $allowed
     * @return list<string>
     */
    private function narrowChoices(string $capability, ?array $requested, array $allowed): array
    {
        foreach ($requested ?? [] as $name) {
            if (! in_array($name, $allowed, true)) {
                throw new LogicException("The data source list does not support {$capability} [{$name}].");
            }
        }

        return $requested ?? $allowed;
    }

    /** @return list<BaseFilter> */
    private function sourceFilters(): array
    {
        $allowed = [];

        foreach ($this->sourceLists() as $list) {
            $filters = $list->isSourceList && ! $list->overrides('getFilters')
                ? $list->resolveFilters(array_values($allowed))
                : $list->getFilters();
            $restricted = [];

            foreach ($filters as $filter) {
                $name = $filter->getName();

                if ($filter instanceof TrashedFilter || ($filter instanceof TernaryFilter && ($filter->hasCustomQueries() || $filter->hasBaseQueryModificationCallback())) || ($filter instanceof QueryFilter && ($filter->hasBaseQueryModificationCallback() || $filter != (clone $filter)->query(null)))) {
                    throw new LogicException("Filter [{$name}] requires an Eloquent query.");
                }

                $source = $allowed[$name] ?? null;

                if ($list->isSourceList && ($source != $filter)) {
                    if (! $source instanceof TextFilter || ! $filter instanceof TextFilter || ($filter->getAttribute() !== $source->getAttribute()) || ($filter->getAttributeCase() !== $source->getAttributeCase())) {
                        throw new LogicException("The data source list does not support filter [{$name}].");
                    }

                    // The records callback reads a ternary value as filled or as a stored boolean.
                    if ((($source instanceof TernaryFilter) !== ($filter instanceof TernaryFilter)) || ($source instanceof TernaryFilter && $filter instanceof TernaryFilter && ($source->isNullable() !== $filter->isNullable()))) {
                        throw new LogicException("The data source list does not support filter [{$name}].");
                    }

                    if ($source instanceof SelectFilter) {
                        if (! $filter instanceof SelectFilter) {
                            throw new LogicException("Filter [{$name}] must limit the data source's options.");
                        }

                        [$source, $filter] = $source->shareOptionsWith($filter);
                        $filter = $filter->forSelection(null, resolveOptions: true);

                        if (array_diff_key($filter->getOptions(), $source->getOptions())) {
                            throw new LogicException("Filter [{$name}] offers unsupported options.");
                        }
                    }
                }

                $restricted[$name] = $filter;
            }

            $allowed = $restricted;
        }

        return array_values($allowed);
    }
}
