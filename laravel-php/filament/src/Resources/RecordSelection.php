<?php

namespace Filament\Resources;

use Closure;
use Filament\Auth\ModelAuthorization;
use Filament\Context;
use Filament\Schemas\ComponentOrigin;
use Filament\Tables\TableSelection;
use Generator;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RecordSelection
{
    /**
     * @param  list<mixed>  $owner
     * @param  array<string, mixed>  $input
     * @param  array<string, scalar | array<array-key, mixed>>  $filters
     * @param  array<string, string>  $attributes
     * @param  array<int|string, array{?string, int|string|null}>  $targets
     * @param  (Closure(): Builder<Model>)|null  $tableQuery
     * @param  (Closure(Model): bool)|null  $selectable
     */
    private function __construct(
        private readonly ?Resource $resource,
        private readonly ConnectionInterface $connection,
        private readonly array $owner,
        public readonly bool $all,
        public readonly ?string $list,
        private readonly array $input,
        public readonly array $filters,
        private readonly array $attributes,
        private readonly array $targets,
        private readonly ?Closure $tableQuery = null,
        private readonly ?Closure $selectable = null,
    ) {}

    /** @return list<mixed> */
    private static function owner(): array
    {
        $user = Context::currentUser() ?? throw new AuthenticationException;
        $tenant = request()->attributes->get('filament.tenant');

        return [
            $user::class,
            $user->getAuthIdentifier() ?? throw new AuthenticationException,
            request()->route('filamentPanel'),
            $tenant instanceof Model ? [$tenant::class, $tenant->getKey()] : null,
            ComponentOrigin::parentParameters(request()->route()),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<int | string>  $keys
     *
     * @internal
     */
    public static function capture(Resource $resource, ?string $list, array $filters, array $keys, bool $all): self
    {
        $owner = self::owner();
        [$query, $values, $attributes] = $resource->selectionQuery($list, $filters, validateInput: true);
        $targets = self::collectTargets($resource, $query, $keys, $all);

        return new self($resource, $query->getConnection(), $owner, $all, $list, $filters, $values, $attributes, $targets);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<int|string>  $keys
     * @param  (Closure(Model): bool)|null  $selectable
     * @return array<int|string, array{?string, int|string|null}>
     *
     * @internal
     */
    public static function collectTargets(?Resource $resource, Builder $query, array $keys, bool $all, ?Closure $selectable = null, ?int $maximum = null, bool $isPicker = false): array
    {
        $targets = [];

        foreach (self::matchingRecords($resource, $query, $keys, $all, $selectable, $isPicker) as $key => $record) {
            $targets[$key] = [$resource?->getReadIdentifier($record), $resource?->getGeneration($record)];

            if ($maximum !== null && count($targets) > $maximum) {
                break;
            }
        }

        ksort($targets, SORT_STRING);

        return $targets;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<int|string>  $keys
     * @param  (Closure(Model): bool)|null  $selectable
     * @param  positive-int  $chunkSize
     * @return Generator<int|string, Model>
     */
    private static function matchingRecords(?Resource $resource, Builder $query, array $keys, bool $all, ?Closure $selectable, bool $isPicker = false, int $chunkSize = 250): Generator
    {
        $requested = array_fill_keys($keys, true);
        $model = $query->getModel();

        // A dedicated picker supplies only keys already authorized by the select field.
        if ($resource === null && ! $isPicker) {
            ModelAuthorization::inspect('viewAny', $model::class, callback: null)->authorize();
        }

        foreach ($all ? [null] : array_chunk(array_keys($requested), $chunkSize) as $batch) {
            $matches = $batch === null ? $query : (clone $query)->whereKey($batch);

            foreach ($matches->lazyById($chunkSize, $model->getQualifiedKeyName(), $model->getKeyName()) as $record) {
                $key = $record->getKey();

                if (! is_string($key) && ! is_int($key)) {
                    throw new InvalidSelection('key');
                }

                if (isset($requested[$key]) === $all || ! ($resource?->canView($record) ?? ($isPicker || ModelAuthorization::inspect('view', $record, callback: null)->allowed())) || ($selectable && ! $selectable($record))) {
                    continue;
                }

                yield $key => $record;
            }
        }
    }

    /**
     * Loads the selected models that still match, in chunks of `$chunkSize` when set. Only restore and force delete
     * select deleted records.
     *
     * @param  positive-int | null  $chunkSize
     * @return iterable<int|string, Model>
     *
     * @internal
     */
    public function selectedModels(?Resource $resource, ?int $chunkSize = null, bool $trashed = false): iterable
    {
        $query = $this->query($resource);
        $records = (function () use ($resource, $query, $chunkSize, $trashed): Generator {
            foreach (self::matchingRecords($resource, $query, array_keys($this->targets), false, $this->selectable, chunkSize: $chunkSize ?? 250) as $key => $record) {
                if (Resource::isRecordTrashed($record) === $trashed && $this->targets[$key] === [$resource?->getReadIdentifier($record), $resource?->getGeneration($record)]) {
                    yield $key => $record;
                }
            }
        })();

        return $chunkSize === null ? iterator_to_array($records) : $records;
    }

    /**
     * @param  Closure(): Builder<Model>  $query
     * @param  Closure(Model): bool  $selectable
     *
     * @internal
     */
    public static function forTable(?Resource $resource, ConnectionInterface $connection, ?string $list, TableSelection $snapshot, Closure $query, Closure $selectable): self
    {
        ksort($snapshot->targets, SORT_STRING);

        return new self($resource, $connection, self::owner(), $snapshot->all, $list, $snapshot->filters, $snapshot->filters, $snapshot->attributes, $snapshot->targets, $query, $selectable);
    }

    /** @internal */
    public function ensureSelectable(Model $record): void
    {
        if ($this->selectable && ! ($this->selectable)($record)) {
            throw new InvalidSelection('key');
        }
    }

    /**
     * @return array<int|string, array{?string, int|string|null}>
     *
     * @internal
     */
    public function targets(?Resource $resource): array
    {
        if ($resource !== $this->resource || $this->owner !== self::owner()) {
            throw new InvalidSelection('scope');
        }

        return $this->targets;
    }

    /**
     * @param  array<string, mixed> | null  $filters
     * @return Builder<Model>
     *
     * @internal
     */
    public function query(?Resource $resource, ?array $filters = null): Builder
    {
        $this->targets($resource);

        if ($this->tableQuery !== null) {
            if ($filters !== null && $filters !== $this->filters) {
                throw new InvalidSelection('filters');
            }

            $query = ($this->tableQuery)();

            if ($query->getConnection() !== $this->connection) {
                throw new InvalidSelection('scope');
            }

            return $query;
        }

        if ($resource === null) {
            throw new InvalidSelection('scope');
        }

        [$query, $values, $attributes] = $resource->selectionQuery($this->list, $filters ?? $this->input);

        if ($query->getConnection() !== $this->connection) {
            throw new InvalidSelection('scope');
        }

        if ($values !== $this->filters || $attributes !== $this->attributes) {
            throw new InvalidSelection('filters');
        }

        return $query;
    }
}
