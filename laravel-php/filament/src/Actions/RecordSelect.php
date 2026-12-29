<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Select;
use Filament\Localization;
use Filament\Persistence\Association;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use LogicException;

/** @internal A relationship picker changes only the chosen links, never the whole selection. */
class RecordSelect extends Select
{
    public bool $linking;

    public bool $manyToMany;

    public bool | Closure $allowsDuplicates = false;

    /** @var Closure(mixed ...): list<string> | null */
    public ?Closure $searchColumnsUsing = null;

    public function getAssociation(): ?Association
    {
        return null;
    }

    public function getSearchColumns(?Context $context = null): ?array
    {
        return $context && $this->searchColumnsUsing ? $this->evaluate($this->searchColumnsUsing, $context) : parent::getSearchColumns();
    }

    public function getOptionLabelFromRecord(Context $context, Model $record): string | Htmlable
    {
        $label = parent::getOptionLabelFromRecord($context, $record);
        $id = $record->getRawOriginal('filament_pivot_key');

        if ((! is_int($id) && ! is_string($id)) || ! $this->evaluateBoolean($this->allowsDuplicates, $context)) {
            return $label;
        }

        return $label instanceof Htmlable ? new HtmlString($label->toHtml() . ' #' . e($id)) : "{$label} #{$id}";
    }

    /** @return HasMany<Model, Model> | BelongsToMany<Model, Model> */
    public function relation(Context $context): HasMany | BelongsToMany
    {
        $parent = $this->optionParent($context);
        $expected = $this->manyToMany ? BelongsToMany::class : HasMany::class;
        $name = $this->checkedRelationshipName($context, $parent, $expected);
        $relation = $parent->{$name}();

        if (! $parent->exists || ! $relation instanceof $expected || $relation instanceof MorphToMany || $relation->getRelated()->getConnection() !== $parent->getConnection()) {
            throw new LogicException('Relationship actions require a non-polymorphic relationship on a saved parent on the same connection.');
        }

        return $relation;
    }

    protected function optionSource(Context $context, ?string $search, bool $forLookup, BelongsTo | BelongsToMany | null $relationship = null): array
    {
        $relation = $this->relation($context);
        $related = $relation->getRelated();
        $key = $relation instanceof HasMany ? $related->getKeyName() : $relation->getRelatedKeyName();
        $qualified = $related->qualifyColumn($key);
        $duplicates = $relation instanceof BelongsToMany && $this->evaluateBoolean($this->allowsDuplicates, $context);

        if ($duplicates && ! $relation->hasPivotColumn('id')) {
            throw new LogicException('Duplicate links require `withPivot(\'id\')` on the relationship.');
        }

        $linked = $context->scopeToTenant(clone $relation->getQuery());
        $foreign = $relation instanceof HasMany ? $relation->getQualifiedForeignKeyName() : $relation->getQualifiedForeignPivotKeyName();
        $parentKey = $relation instanceof HasMany ? $relation->getParentKey() : $relation->getParent()->getAttribute($relation->getParentKeyName());

        if ($parentKey === null) {
            throw new LogicException('The relationship needs a non-null parent key.');
        }
        $linked->withGlobalScope('filament_parent', static fn (Builder $query) => $query->where($foreign, $parentKey));

        if ($this->linking) {
            $query = $this->getRelationshipOptionsQuery($context, $relation, $search, $forLookup, $duplicates ? null : $linked);

            if ($forLookup && $this->modifyRelationshipQueryUsing !== null) {
                // Lock the model rows, not the modifier's potentially distinct or outer-joined results.
                $keys = $query->reorder()->select($query->qualifyColumn($related->getKeyName()));
                $query = $context->newQuery($related);
                $query->whereIn($related->getQualifiedKeyName(), $keys);
            }

            // A join in the modifier must never substitute another model's attributes for authorization.
            $query->select($query->qualifyColumn('*'));

            return [$query, $key, $query->qualifyColumn($key)];
        }

        $linked->select($related->qualifyColumn('*'));

        // `detach()` only reapplies pivot-specific filters. Keep the chosen row even for a plain `where()`.
        if ($relation instanceof BelongsToMany && $relation->hasPivotColumn('id') && ($duplicates || $forLookup)) {
            $linked->addSelect($relation->getTable() . '.id as filament_pivot_key');
        }

        if ($duplicates) {
            $qualified = $relation->getTable() . '.id';
            $key = 'filament_pivot_key';

            if ($forLookup) {
                return [$linked, $key, $qualified, 'integerKey' => $relation->newPivot()->getKeyType() === 'int'];
            }
        }

        if (! $forLookup) {
            if ($linked->getQuery()->orders === null && ($title = $this->getRelationshipTitleAttribute($context)) !== null) {
                $linked->orderBy($related->qualifyColumn($title));
            }
            $linked->orderBy($qualified);
        }

        return [$linked, $key, $qualified];
    }

    /** @return non-empty-list<array{int | string, Model}> */
    public function selectedRecords(Context $context, mixed $value): array
    {
        try {
            return $this->authorizedOptions($context, $value, 'recordId', lock: true)
                ?: throw ValidationException::withMessages(['recordId' => Localization::get('filament-forms::validation.select.invalid_option')]);
        } catch (ValidationException $exception) {
            if (! $this->linking && (is_int($value) || is_string($value))) {
                $verb = $this->manyToMany ? 'detach' : 'dissociate';

                throw ValidationException::withMessages(['recordId' => Localization::get("filament-actions::{$verb}.single.notifications.not_related.title")]);
            }

            throw $exception;
        }
    }
}
