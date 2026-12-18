<?php

namespace Filament\Resources;

use Filament\Resources\Filters\Filter;

/** @internal */
class ListSelection
{
    /**
     * @param  array<string, Attribute>  $attributes
     * @param  array<string, Filter>  $filters
     * @param  array<string, scalar>  $values
     * @param  list<string>  $sorts
     * @param  'asc' | 'desc'  $direction
     * @param  non-empty-list<positive-int>  $pageOptions
     * @param  array<string, Filter>  $sourceFilters
     */
    public function __construct(
        public array $attributes,
        public array $filters,
        public array $values,
        public array $sorts,
        public ?string $sort,
        public string $direction,
        public array $pageOptions,
        public int $perPage,
        public array $sourceFilters,
    ) {}
}
