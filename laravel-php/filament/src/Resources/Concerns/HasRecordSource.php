<?php

namespace Filament\Resources\Concerns;

use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\DataRequest;
use Filament\Resources\DataSource;
use Filament\Resources\ListSelection;
use Filament\Resources\Record;
use Filament\Resources\SourceCursorPaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use LogicException;

trait HasRecordSource
{
    private ?DataSource $source = null;

    public static function fromSource(DataSource $source): static
    {
        if (! preg_match('/\A[\w-]+\z/', (string) $source->getName())) {
            throw new LogicException('A resource data source needs a name containing only letters, numbers, underscores and hyphens.');
        }

        $resource = static::make();
        $resource->source = $source;

        return $resource->attributes($source->getAttributes())->recordTitleAttribute($source->getRecordTitleAttribute());
    }

    public function getSource(): ?DataSource
    {
        return $this->source;
    }

    /** @internal */
    final public function getSourceTenant(): ?Model
    {
        if ($this->queryModifiers || $this->relationships || $this->tenantOwnershipRelationshipName !== null) {
            throw new LogicException('Model query modifiers and relationships cannot be applied to a data source.');
        }

        if (! $this->isScopedToTenant()) {
            return null;
        }

        $id = request()->route('filamentPanel');
        $panel = is_string($id) ? ($this->panels[$id] ?? null) : null;

        if ($panel === null) {
            foreach ($this->panels as $registered) {
                abort_if($registered->hasTenancy(), 403);
            }

            return null;
        }

        if (! $panel->hasTenancy()) {
            return null;
        }

        $tenant = request()->attributes->get('filament.tenant');

        if (! $tenant instanceof Model || $tenant::class !== $panel->getTenantModel()) {
            abort(403);
        }

        return $tenant;
    }

    /** @internal */
    public function findSourceRecord(int | string $key, bool $requireView = true): ?Record
    {
        if (! $this->canViewAny()) {
            return null;
        }

        $source = $this->source ?? throw new LogicException('Expected a source-backed resource.');
        $record = $source->find($key, $this->getSourceTenant(), $this->getParentRecord());

        return $record !== null && (! $requireView || $this->canView($record)) ? $record : null;
    }

    /** @internal */
    public function projectSourceRecord(Record $record, ?Api $api = null): ?Record
    {
        if (! $this->canViewAny() || ! $this->canView($record)) {
            return null;
        }

        return $this->sourceRecord($record, $api === null ? $this->declaredAttributes(forRecord: true) : $this->apiRecordAttributes(null, $api));
    }

    /** @param array<string, Attribute> $attributes */
    private function sourceRecord(Record $record, array $attributes, ?ListSelection $selection = null): Record
    {
        $visible = array_filter($attributes + ($selection->groupingInputs ?? []), static fn (Attribute $attribute): bool => $attribute->canViewAttribute($record->attributes));
        $values = array_intersect_key($record->attributes, $visible);

        return app(Record::class, [
            'key' => $record->key,
            'attributes' => array_intersect_key($values, $attributes),
            'readIdentifier' => $this->getReadIdentifier($record),
            'group' => $selection?->describeGroup($record->key, $values),
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, string>  $columnSearches
     * @return LengthAwarePaginator<int, Record> | Paginator<int, Record> | CursorPaginator<int, Record>
     */
    private function sourcePage(?string $list, array $filters, ?string $sort, string $direction, int $page, ?int $perPage, ?string $cursor, ?string $search, array $columnSearches, ?string $grouping, ?string $groupingDirection, ?Api $api = null): LengthAwarePaginator | Paginator | CursorPaginator
    {
        $this->authorizeViewAny();
        $resolved = $this->resolveList($list);
        $definition = $api?->applyToList($resolved, $list) ?? $resolved;
        $declared = [];
        $attributes = $this->declaredAttributes($definition->getSourceOnly(), $declared);
        $selection = $definition->select(
            $attributes,
            $filters,
            $sort,
            $direction,
            $page,
            $perPage,
            $api?->getOnly(),
            fromApi: $api !== null,
            declared: $declared,
            search: $search,
            columnSearches: $columnSearches,
            grouping: $grouping,
            groupingDirection: $groupingDirection,
        );

        return $this->paginateSource($selection, $list, $page, $cursor, [$api === null ? 'resource' : 'api']);
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $scope
     * @param  array<int | string, Record>  $subjects
     * @return LengthAwarePaginator<int, Record> | Paginator<int, Record> | CursorPaginator<int, Record>
     */
    public function paginateSource(ListSelection $selection, ?string $list, int $page, ?string $cursor, array $scope, array &$subjects = [], ?string $key = null): LengthAwarePaginator | Paginator | CursorPaginator
    {
        $source = $this->source ?? throw new LogicException('Expected a source-backed resource.');
        [$rows, $pagination] = $source->load(
            new DataRequest(key: $key, list: $list, page: $page, cursor: $cursor),
            $selection->perPage,
            $selection,
            $this->getSourceTenant(),
            [$this->getSlug(), $list, ...$scope],
            $this->canView(...),
            parentRecord: $this->getParentRecord(),
        );
        $records = [];

        foreach ($rows as $key => $values) {
            $subjects[$key] = app(Record::class, ['key' => $key, 'attributes' => $values]);
            $records[] = $this->sourceRecord($subjects[$key], $selection->attributes, $selection);
        }

        return match (true) {
            isset($pagination['total']) => new LengthAwarePaginator($records, $pagination['total'], $pagination['perPage'], $pagination['page']),
            isset($pagination['hasMore']) => new Paginator($records, $pagination['perPage'], $pagination['page'])->hasMorePagesWhen($pagination['hasMore']),
            default => new SourceCursorPaginator($records, $pagination),
        };
    }
}
