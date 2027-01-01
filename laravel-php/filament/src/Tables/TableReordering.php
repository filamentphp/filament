<?php

namespace Filament\Tables;

use Filament\Attribute;
use Filament\Context;
use Filament\Resources\Filters\BaseFilter;
use Filament\Resources\Filters\TernaryFilter;
use Filament\Resources\ListSelection;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/** @internal The ordered window from a single read or locked save. */
class TableReordering
{
    public string $token;

    /** @var list<mixed> */
    private array $slots = [];

    private bool $partial;

    /**
     * @param  Builder<covariant Model> | \Filament\Resources\Resource | null  $source
     * @param  'asc' | 'desc'  $direction
     * @param  list<Attribute>  $attributes
     */
    public function __construct(
        public Builder | Resource | null $source,
        public string $column,
        public string $direction,
        public bool $paginated,
        public bool $saving,
        public array $attributes,
    ) {}

    /**
     * @param  array<array-key, Record>  $records
     * @param  array<array-key, Model>  $models
     */
    public function capture(Context $context, string $scope, ?string $tab, ?string $list, ListSelection $selection, int $page, array $records, array $models): void
    {
        $versions = [];
        $this->slots = [];

        foreach ($records as $key => $record) {
            $model = $models[$key] ?? null;
            $this->slots[] = $model ? $model->getRawOriginal($this->column) : ($record->attributes[$this->column] ?? null);
            $versions[] = ($model && $this->source instanceof Resource) ? $this->source->getReadIdentifier($model) : $record->readIdentifier;
        }

        $filters = $selection->values;
        ksort($filters);
        $model = reset($models);
        // A ternary filter's blank query hides records without a value.
        $hidesRecords = array_any($selection->filters, static fn (BaseFilter $filter, string $name): bool => $filter instanceof TernaryFilter && $filter->hasBlankQuery() && ! isset($filters[$name]));
        $this->partial = $this->paginated || $filters || $hidesRecords || $selection->appliedSearch() || $tab !== null || $list !== null;
        $this->token = hash_hmac('sha256', serialize([
            $scope, $context->request->path(), $context->getContainer(), $context->getResolvedComponent()?->key,
            $this->source instanceof Resource ? $this->source->getSlug() : null,
            $model ? [$model::class, $model->getConnection()->getName(), $model->getTable()] : null,
            $tab, $list, $this->column, $this->direction, $this->paginated, $page, $selection->perPage,
            $filters, $selection->appliedSearch(), array_keys($records), $this->slots, $versions,
        ]), Crypt::getKey());
    }

    /** @return list<int> */
    public function positions(): array
    {
        if (! $this->partial) {
            $positions = range(1, count($this->slots));

            return $this->direction === 'asc' ? $positions : array_reverse($positions);
        }

        $positions = array_map($this->position(...), $this->slots);
        abort_if(count(array_unique($positions)) !== count($positions), 422);

        return $positions;
    }

    public function position(mixed $slot): int
    {
        $position = filter_var($slot, FILTER_VALIDATE_INT);

        if ((! is_int($slot) && ! is_string($slot)) || $position === false || (string) $position !== (string) $slot) {
            abort(422);
        }

        return $position;
    }
}
