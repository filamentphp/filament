<?php

namespace Filament\Actions;

use Closure;
use Filament\Auth\ModelAuthorization;
use Filament\Context;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Str;
use LogicException;

/** @internal */
class ActionRecords
{
    /**
     * @param  class-string<Model> | Model | null  $model
     * @param  (Closure(bool): Builder<Model>) | null  $query
     */
    public function __construct(
        private readonly string | Model | null $model,
        private readonly ?Closure $query = null,
        public readonly ?Resource $resource = null,
        public readonly ?ParentRelationship $parent = null,
    ) {}

    /** @return class-string<Model | Record> */
    public function getRecordType(): string
    {
        return $this->resource?->getSource() === null ? $this->getModel() : Record::class;
    }

    /** @return class-string<Model> */
    public function getModel(): string
    {
        $model = $this->model ?? throw new LogicException('This action requires a model.');

        return is_string($model) ? $model : $model::class;
    }

    public function getModelPrototype(): ?Model
    {
        return $this->model instanceof Model ? $this->model : null;
    }

    public function getModelLabel(): string
    {
        return $this->resource?->getModelLabel() ?? str_replace('-', ' ', Str::kebab(class_basename($this->getModel())));
    }

    public function getTitleCaseModelLabel(): string
    {
        return $this->resource?->getTitleCaseModelLabel() ?? Str::ucwords($this->getModelLabel());
    }

    public function getTitleCasePluralModelLabel(): string
    {
        return $this->resource?->getTitleCasePluralModelLabel() ?? Str::ucwords(Str::plural($this->getModelLabel()));
    }

    public function getRecordTitle(Model | Record $record): string
    {
        return $this->resource?->getRecordTitle($record) ?? $this->getTitleCaseModelLabel();
    }

    public function authorization(string $ability, Model | Record | null $record = null): Response
    {
        if ($this->resource === null) {
            return ModelAuthorization::inspect($ability, $record ?? $this->getModel(), callback: null);
        }

        return match ($ability) {
            'create' => $this->resource->getCreateAuthorizationResponse(),
            'viewAny' => $this->resource->getViewAnyAuthorizationResponse(),
            default => $record === null ? Response::denyAsNotFound() : match ($ability) {
                'update' => $this->resource->getEditAuthorizationResponse($record),
                'delete' => $this->resource->getDeleteAuthorizationResponse($record),
                'restore' => $record instanceof Model ? $this->resource->getRestoreAuthorizationResponse($record) : Response::deny(),
                'forceDelete' => $record instanceof Model ? $this->resource->getForceDeleteAuthorizationResponse($record) : Response::deny(),
                'replicate' => $record instanceof Model ? $this->resource->getReplicateAuthorizationResponse($record) : Response::deny(),
                'view' => $this->resource->getViewAuthorizationResponse($record),
                default => Response::deny(),
            },
        };
    }

    /** @return Builder<Model> */
    public function scopedQuery(bool $withTrashed = false): Builder
    {
        if ($this->resource !== null) {
            return $this->resource->scopedQuery(withTrashed: $withTrashed);
        }

        if ($this->query !== null) {
            return ($this->query)($withTrashed);
        }

        $query = app(Context::class, ['request' => request()])->newQuery($this->model instanceof Model ? $this->model : $this->getModel());

        if ($withTrashed) {
            // @phpstan-ignore filament.directQuery (Restore and force-delete retain the tenant and all other model scopes.)
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        return $query;
    }

    /** @param Builder<Model> | null $query */
    public function resolveActionRecord(int | string $key, ?Builder $query = null, bool $lock = false): Model
    {
        if ($this->resource !== null) {
            return $this->resource->resolveActionRecord($key, $query, $lock);
        }

        return self::find($query ?? $this->scopedQuery(), $key, $lock);
    }

    /** @param Builder<Model> $query */
    public static function find(Builder $query, int | string $key, bool $lock): Model
    {
        if ($lock) {
            // SQLite ignores `FOR UPDATE`. Reserve the writer before reading, even in a deferred transaction.
            if ($query->getQuery()->getGrammar() instanceof SQLiteGrammar) {
                (clone $query)->toBase()->whereRaw('0 = 1')->update([$query->getModel()->getKeyName() => null]);
            }

            $query->lockForUpdate();
        }

        return $query->whereKey($key)->firstOrFail([$query->qualifyColumn('*')]);
    }
}
