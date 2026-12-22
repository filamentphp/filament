<?php

namespace Filament\Resources;

use Filament\Resources\Filters\Filter;

/** @internal */
class ListSelection
{
    /** @var array<string, array<string, true>> */
    public array $columnInputs = [];

    /** @var array<string, array{string, string, string}> */
    public array $aggregates = [];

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

    public function recordFor(Record $record, ?string $column = null): Record
    {
        if (! $this->columnInputs) {
            return $record;
        }

        $inputs = $column === null ? [] : ($this->columnInputs[$column] ?? []);

        return app(Record::class, [
            'key' => $record->key,
            'attributes' => array_intersect_key($record->attributes, $this->attributes + $inputs),
        ]);
    }
}
