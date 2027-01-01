<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Http\ResourceController;
use Filament\Resources\Attribute;
use Filament\Resources\DataRequest;
use Filament\Resources\DataSource;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Resources\Record;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

trait HasDataSource
{
    private ?DataSource $dataSource = null;

    protected ?string $recordTitleAttribute = null;

    public function recordTitleAttribute(?string $attribute): static
    {
        $this->recordTitleAttribute = $attribute;

        return $this;
    }

    public function getRecordTitleAttribute(): ?string
    {
        return $this->recordTitleAttribute;
    }

    /** @param bool | DataSource | (Closure(DataSource): (DataSource | null | void)) $source */
    public function dataSource(bool | DataSource | Closure $source = true): static
    {
        if ($source instanceof DataSource) {
            $this->dataSource = clone $source;

            return $this;
        }

        $current = $this->resolveDataSource()->enabled($source !== false);

        if ($source instanceof Closure) {
            $result = $source($current);

            if (($result !== null) && (! $result instanceof DataSource)) {
                throw new LogicException('A data source callback must return a data source or nothing.');
            }

            $current = $result ?? $current;
        }

        $this->dataSource = clone $current;

        return $this;
    }

    public function getDataSource(): DataSource
    {
        if ($this->dataSource !== null) {
            return clone $this->dataSource;
        }

        return $this->configureDataSource(DataSource::make()->enabled(false));
    }

    public function configureDataSource(DataSource $source): DataSource
    {
        return $source;
    }

    /** @internal */
    final public function resolveDataSource(): DataSource
    {
        $source = clone ($this->dataSource ?? $this->getDataSource());

        if ($source->hasStandaloneSettings()) {
            throw new LogicException('Set the attribute cases, record title and lists on the resource. A resource names and reads its own data source.');
        }

        return $source;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidSelection
     *
     * @internal
     */
    public function readData(DataSource $source, DataRequest $request): array
    {
        $only = $request->key === null ? $source->getOnly() : $source->getRecordOnly();
        $declared = [];

        if (($provider = $this->source) !== null) {
            if ($request->key !== null) {
                abort_unless($source->hasRecord() && $provider->hasRecord(), 404);
                $attributes = $request->selectAttributes($this->declaredAttributes($only, forRecord: true));
                $record = $this->findSourceRecord($request->key) ?? abort(404);

                return ['record' => $this->dataRecord($this->sourceRecord($record, $attributes))];
            }

            abort_unless($request->list === null ? $source->hasDefaultList() : in_array($request->list, $source->getLists(), true), 404);
            $this->authorizeViewAny();
            $list = $source->applyToList($this->resolveList($request->list), $request->list);
            $attributes = $this->declaredAttributes(null, $declared);

            return $provider->readList($request, $list, $attributes, $declared, $only, $this->getRecordTitleAttribute(), $this->getSourceTenant(), $this->canView(...), $this->getSlug(), $this->getParentRecord());
        }

        $model = app($this->getModel());
        $offered = $this->dataSourceAttributes($model, $only, $declared);
        $title = $this->getRecordTitleAttribute();

        $title = isset($offered[(string) $title]) && (($only === null) || in_array($title, $only, true)) ? $title : null;

        if ($request->key !== null) {
            abort_unless($source->hasRecord(), 404);
            $attributes = $request->selectAttributes($only === null ? $offered : array_intersect_key($offered, array_flip($only)));
            $key = ResourceController::recordKey($this, $request->key);
            // Only the key a record reports finds it, so a response never names a different key.
            abort_unless((string) $key === $request->key, 404);
            $record = $this->findViewableRecord($key) ?? abort(404);
            $this->loadRelatedAttributes($record, $attributes, $record->getRelations());

            return ['record' => $this->dataRecord($this->toRecord($record, $attributes))];
        }

        abort_unless($request->list === null ? $source->hasDefaultList() : in_array($request->list, $source->getLists(), true), 404);

        if ($request->optionLabels !== null) {
            [$query, $selection] = $this->listQuery($request->list, [], reads: $source, attributes: $offered, declared: $declared, forOptions: true);
            // A list that leaves out the title labels its options by key.
            $title = isset($selection->attributes[(string) $title]) ? $title : null;
            $perPage = max($selection->pageOptions);

            if (count($request->optionLabels) > $perPage) {
                throw new InvalidSelection('optionLabels');
            }

            $keys = [];

            foreach ($request->optionLabels as $key) {
                try {
                    $resolved = ResourceController::recordKey($this, $key);

                    if ((string) $resolved === $key) {
                        $keys[] = $resolved;
                    }
                } catch (HttpException | ModelNotFoundException) {
                    continue;
                }
            }

            $query->whereKey($keys);
            $selection->perPage = $perPage;
            $selection->attributes = $title === null ? [] : [$title => $offered[$title]];
            $labels = [];

            foreach ($this->paginateQuery($query, $selection, 1, validateInput: true)->items() as $record) {
                $labels[(string) $record->key] = DataSource::label($record->attributes, $title, $record->key);
            }

            return ['optionLabels' => (object) $labels];
        }

        if ($request->hasOptions) {
            [$query, $selection] = $this->listQuery($request->list, [], page: $request->page, reads: $source, attributes: $offered, declared: $declared, forOptions: true);
            $title = isset($selection->attributes[(string) $title]) ? $title : null;

            if ($request->search !== null) {
                if ($title === null) {
                    return ['options' => [], 'hasMore' => false];
                }

                $query->whereLike($query->qualifyColumn($title), '%' . addcslashes($request->search, '\\%_') . '%');
            }

            if ($title !== null) {
                $query->orderBy($query->qualifyColumn($title));
            }

            $selection->attributes = $title === null ? [] : [$title => $offered[$title]];
            $page = $this->paginateQuery($query, $selection, $request->page, validateInput: true);

            return [
                'options' => array_map(static fn (Record $record): array => ['value' => (string) $record->key, 'label' => DataSource::label($record->attributes, $title, $record->key)], $page->items()),
                'hasMore' => $page->hasMorePages(),
            ];
        }

        [$query, $selection] = $this->listQuery(
            $request->list,
            $request->filters,
            $request->sort,
            $request->direction,
            $request->page,
            $request->perPage,
            $source,
            $offered,
            $declared,
            $request->search,
            $request->columnSearches,
            grouping: $request->grouping,
            groupingDirection: $request->groupingDirection,
        );
        $selection->attributes = $request->selectAttributes($selection->attributes);
        $page = $this->paginateQuery($query, $selection, $request->page, true, $request->cursor, ['data', $this->getSlug(), $request->list]);

        return [
            'records' => array_map($this->dataRecord(...), $page->items()),
            ...$selection->dataGrouping(),
            ...ListSelection::pagination($page),
        ];
    }

    /**
     * The attribute cases, plus any relationship values the source names.
     *
     * @param  list<string> | null  $only
     * @param  array<string, true>  $declared
     * @return array<string, Attribute>
     */
    private function dataSourceAttributes(Model $model, ?array $only, array &$declared = []): array
    {
        $readable = $this->hasDeclaredAttributes() ? $this->readableDisplayAttributes($model, null, $declared) : [];
        $attributes = array_filter($readable, static fn (Attribute $attribute): bool => ($attribute->getAttributeCase() !== null) && ! str_contains($attribute->getName(), '.'));
        $relationships = null;

        foreach ($only ?? [] as $path) {
            if (! str_contains($path, '.')) {
                continue;
            }

            $relationships ??= $this->getRelationships();

            if (! in_array(Str::before($path, '.'), $relationships, true) || (substr_count($path, '.') !== 1)) {
                throw new LogicException("Data source value [{$path}] needs a relationship listed in `relationships()`.");
            }

            // A manual declaration also restricts which relationship values are readable.
            if (isset($readable[$path])) {
                $attributes[$path] = $readable[$path];
            } elseif (! $this->hasManualAttributes()) {
                $attributes += $this->visibleAttributes($model, [$path => Attribute::make($path)]);
            }
        }

        $columns = $this->getTableDefinition()->getColumns() ?? [];

        return array_filter($attributes, static fn (string $name): bool => ! (isset($columns[$name]) && $columns[$name]->hasAggregate()), ARRAY_FILTER_USE_KEY);
    }

    /** @return array{key: string, attributes: object, group?: array{id: string, key: ?string, title: string, description?: string}} */
    private function dataRecord(Record $record): array
    {
        return [
            'key' => (string) $record->key,
            'attributes' => (object) $record->attributes,
            ...($record->group === null ? [] : ['group' => $record->group]),
        ];
    }
}
