<?php

namespace Filament\Tables\Concerns;

use Closure;
use Filament\Context;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Tables\Columns\Column;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use LogicException;

trait HasRelationship
{
    /** @var Relation<covariant Model, covariant Model, mixed> | null */
    private ?Relation $tableRelationship = null;

    private ?Model $ownerRecord = null;

    private bool $isRelationshipReadOnly = false;

    protected bool | Closure $allowsDuplicates = false;

    /** @var list<Closure> */
    protected array $modifyQueryUsing = [];

    public function modifyQueryUsing(Closure $callback): static
    {
        $this->modifyQueryUsing[] = $callback;

        return $this;
    }

    public function allowDuplicates(bool | Closure $condition = true): static
    {
        $this->allowsDuplicates = $condition;

        return $this;
    }

    public function allowsDuplicates(Context $context): bool
    {
        return $this->tableRelationship instanceof BelongsToMany && $context->evaluateBoolean($this->allowsDuplicates, $this, parameters: ['ownerRecord' => $this->getOwnerRecord()]);
    }

    public function getOwnerRecord(): ?Model
    {
        return $this->ownerRecord;
    }

    /** @return Relation<covariant Model, covariant Model, mixed> | null */
    public function getTableRelationship(): ?Relation
    {
        return $this->tableRelationship;
    }

    /** @internal */
    public function isRelationshipReadOnly(): bool
    {
        return $this->isRelationshipReadOnly;
    }

    /**
     * @internal
     *
     * @param  Relation<covariant Model, covariant Model, mixed>  $relationship
     */
    final public function forRelationship(Model $owner, Relation $relationship, ?Resource $resource, string $title, bool $readOnly): static
    {
        $this->ownerRecord = $owner;
        $this->tableRelationship = $relationship;
        $this->isRelationshipReadOnly = $readOnly;
        // A header action has no row, even when the related model is the owner's model.
        $this->subject(null);
        $this->resourceSlug = $resource?->getSlug();
        $this->records = null;
        $this->query = static fn (Context $context) => $resource ?? $context->newQuery($relationship->getRelated());
        $this->heading ??= $title;
        $this->pluralModelLabel ??= $resource?->getPluralModelLabel() ?? $title;

        $this->allowsDuplicates = $this->allowsDuplicates(app(Context::class));

        if ($readOnly || $this->allowsDuplicates) {
            $this->reorderColumn = null;
        }

        return $this;
    }

    /** @internal Whether the caller may view a pivot column, which depends only on the owner. */
    public function canViewPivotColumn(Column $column): bool
    {
        $relationship = $this->tableRelationship;
        $name = Str::after($column->getName(), 'pivot.');

        if (! $relationship instanceof BelongsToMany) {
            return false;
        }

        if (! $relationship->hasPivotColumn($name)) {
            throw new LogicException("Declare pivot column [{$name}] using `withPivot()`.");
        }

        return $column->getAttributeCase()?->getAttribute()->getViewAuthorizationResponse($relationship->getParent())->allowed() ?? false;
    }

    /**
     * Reads a pivot value from the row's link. A row that stands for several links shows the first.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private function pivotValueQuery(Context $context, Builder $query, string $column): Builder
    {
        $relationship = $this->tableRelationship;

        if (! $relationship instanceof BelongsToMany) {
            throw new LogicException('A pivot column needs a many-to-many relationship.');
        }

        $pivotKey = $relationship->newPivot()->getKeyName();
        $key = $relationship->qualifyPivotColumn($pivotKey);
        $model = (clone $query->getModel())->setTable($relationship->getTable());
        // @phpstan-ignore filament.directQuery (The pivot query keeps the owner's links and the relationship's pivot constraints. The outer table query scopes the related records.)
        $links = $model->newModelQuery();
        $links->setQuery($relationship->newPivotQuery());
        $links->select($relationship->qualifyPivotColumn($column));
        $links->whereColumn($relationship->getQualifiedRelatedPivotKeyName(), $query->qualifyColumn($relationship->getRelatedKeyName()));

        if ($this->allowsDuplicates($context)) {
            $links->whereColumn($key, 'filament_links.filament_link_key');
        } elseif ($relationship->hasPivotColumn($pivotKey)) {
            $links->orderBy($key);
        }

        $links->limit(1);

        return $links;
    }

    /** @param Builder<Model> $query */
    private function restrictTableQuery(Builder $query, Context $context, ?Resource $resource, PaginationMode $mode, bool $duplicates): void
    {
        $relationship = $this->tableRelationship;
        $key = $query->getModel()->getQualifiedKeyName();

        if ($relationship !== null) {
            $links = clone $relationship->getQuery();

            if ($resource !== null && $context->getTenantIdentity() !== null) {
                // @phpstan-ignore filament.directQuery (The outer resource query already applies its own ownership rule instead of the model default.)
                $links->withoutGlobalScope(Panel::fromRequest($context->request)->getTenancyScopeName());
            }

            $related = $links->toBase()->reorder();
            $query->whereIn($key, (clone $related)->select($key));
        }

        foreach ($this->modifyQueryUsing as $modify) {
            $scope = clone $query;
            $result = $context->evaluate($modify, $this, ['query' => $scope, 'ownerRecord' => $this->getOwnerRecord(), 'relationship' => $relationship]);

            if ($result !== null && $result !== $scope) {
                throw new LogicException('Modify the supplied table query instead of replacing it.');
            }

            $this->restrictQuery($query, $scope, $mode);
        }

        if ($duplicates && $relationship instanceof BelongsToMany && isset($related)) {
            $pivotKey = $relationship->getTable() . '.' . $relationship->newPivot()->getKeyName();
            $links = $related->select([$key . ' as related_key', $pivotKey . ' as filament_link_key'])->distinct();
            $query->joinSub($links, 'filament_links', 'filament_links.related_key', '=', $key);

            if ($query->getQuery()->columns === null) {
                $query->select($query->qualifyColumn('*'));
            }

            $query->addSelect('filament_links.filament_link_key');
        }
    }
}
