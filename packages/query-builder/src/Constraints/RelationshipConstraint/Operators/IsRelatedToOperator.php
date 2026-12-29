<?php

namespace Filament\QueryBuilder\Constraints\RelationshipConstraint\Operators;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\QueryBuilder\Constraints\Constraint;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Filament\QueryBuilder\Constraints\RelationshipConstraint;
use Filament\Schemas\Components\Component;
use Filament\Support\Services\RelationshipJoiner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use LogicException;
use Znck\Eloquent\Relations\BelongsToThrough;

use function Filament\Support\get_query_orders;

class IsRelatedToOperator extends Operator
{
    protected string | Closure | null $titleAttribute = null;

    protected ?Closure $modifyRelationshipQueryUsing = null;

    protected bool | Closure $isPreloaded = false;

    protected bool | Closure $isMultiple = false;

    protected bool | Closure $isNative = true;

    protected bool | Closure $isStatic = false;

    protected bool | Closure $isSearchable = false;

    protected int | Closure $optionsLimit = 50;

    protected bool | Closure | null $isSearchForcedCaseInsensitive = null;

    protected ?Closure $getOptionLabelUsing = null;

    protected ?Closure $getOptionLabelsUsing = null;

    protected ?Closure $getSearchResultsUsing = null;

    protected ?Closure $getOptionLabelFromRecordUsing = null;

    public function getName(): string
    {
        return 'isRelatedTo';
    }

    public function getLabel(): string
    {
        return __(
            $this->getConstraint()->isMultiple() ?
                (
                    $this->isInverse() ?
                        'filament-query-builder::query-builder.operators.relationship.is_related_to.label.multiple.inverse' :
                        'filament-query-builder::query-builder.operators.relationship.is_related_to.label.multiple.direct'
                ) :
                (
                    $this->isInverse() ?
                        'filament-query-builder::query-builder.operators.relationship.is_related_to.label.single.inverse' :
                        'filament-query-builder::query-builder.operators.relationship.is_related_to.label.single.direct'
                ),
        );
    }

    public function getSummary(): string
    {
        $constraint = $this->getConstraint();

        $values = $this->getValueSetting();

        $relationshipQuery = $this->getRelationshipQuery();

        $values = $this->whereRelatedKey($relationshipQuery, $values)
            ->when(
                $this->getRelationship() instanceof BelongsToThrough,
                fn (Builder $query) => $query->distinct(),
            )
            ->pluck($relationshipQuery->qualifyColumn($this->getTitleAttribute()))
            ->join(glue: __('filament-query-builder::query-builder.operators.relationship.is_related_to.summary.values_glue.0'), finalGlue: __('filament-query-builder::query-builder.operators.relationship.is_related_to.summary.values_glue.final'));

        return __(
            $this->getConstraint()->isMultiple() ?
                (
                    $this->isInverse() ?
                        'filament-query-builder::query-builder.operators.relationship.is_related_to.summary.multiple.inverse' :
                        'filament-query-builder::query-builder.operators.relationship.is_related_to.summary.multiple.direct'
                ) :
                (
                    $this->isInverse() ?
                        'filament-query-builder::query-builder.operators.relationship.is_related_to.summary.single.inverse' :
                        'filament-query-builder::query-builder.operators.relationship.is_related_to.summary.single.direct'
                ),
            [
                'relationship' => $constraint->getAttributeLabel(),
                'values' => $values,
            ],
        );
    }

    /**
     * @return array<Component | Action | ActionGroup>
     */
    public function getFormSchema(): array
    {
        $constraint = $this->getConstraint();
        $modifyConstraintRelationshipQueryUsing = $constraint->getModifyRelationshipQueryUsing();
        $modifyOperatorRelationshipQueryUsing = $this->modifyRelationshipQueryUsing;

        $field = Select::make($constraint->isMultiple() ? 'values' : 'value')
            ->label(__($constraint->isMultiple() ? 'filament-query-builder::query-builder.operators.relationship.is_related_to.form.values.label' : 'filament-query-builder::query-builder.operators.relationship.is_related_to.form.value.label'))
            ->multiple($this->isMultiple())
            ->searchable($this->isSearchable())
            ->preload($this->isPreloaded())
            ->native($this->isNative())
            ->optionsLimit($this->getOptionsLimit())
            ->required()
            ->model($constraint->getModel())
            ->relationship(
                $constraint->getRelationshipName(),
                $this->getTitleAttribute(),
                ($modifyConstraintRelationshipQueryUsing instanceof Closure || $modifyOperatorRelationshipQueryUsing instanceof Closure)
                    ? function (Builder $query, Select $component, ?string $search) use ($constraint, $modifyConstraintRelationshipQueryUsing, $modifyOperatorRelationshipQueryUsing): Builder {
                        if ($modifyConstraintRelationshipQueryUsing instanceof Closure) {
                            $query = $this->evaluate($modifyConstraintRelationshipQueryUsing, ['query' => $query, 'constraint' => $constraint]) ?? $query;
                        }

                        if ($modifyOperatorRelationshipQueryUsing instanceof Closure) {
                            $query = $component->evaluate($modifyOperatorRelationshipQueryUsing, ['query' => $query, 'search' => $search]) ?? $query;
                        }

                        return $query;
                    }
                : null,
            )
            ->forceSearchCaseInsensitive($this->isSearchForcedCaseInsensitive())
            ->dehydrated()
            ->columnSpanFull();

        if ($this->getOptionLabelUsing instanceof Closure) {
            $field->getOptionLabelUsing($this->getOptionLabelUsing);
        }

        if ($this->getOptionLabelsUsing instanceof Closure) {
            $field->getOptionLabelsUsing($this->getOptionLabelsUsing);
        }

        if ($this->getOptionLabelFromRecordUsing instanceof Closure) {
            $field->getOptionLabelFromRecordUsing($this->getOptionLabelFromRecordUsing);
        }

        if ($this->getSearchResultsUsing instanceof Closure) {
            $field->getSearchResultsUsing($this->getSearchResultsUsing);
        }

        return [$field];
    }

    public function titleAttribute(string | Closure | null $attribute): static
    {
        $this->titleAttribute = $attribute;

        return $this;
    }

    public function modifyRelationshipQueryUsing(?Closure $modifyQueryUsing = null): static
    {
        $this->modifyRelationshipQueryUsing = $modifyQueryUsing;

        return $this;
    }

    public function getOptionLabelUsing(?Closure $callback): static
    {
        $this->getOptionLabelUsing = $callback;

        return $this;
    }

    public function getOptionLabelsUsing(?Closure $callback): static
    {
        $this->getOptionLabelsUsing = $callback;

        return $this;
    }

    public function getSearchResultsUsing(?Closure $callback): static
    {
        $this->getSearchResultsUsing = $callback;

        return $this;
    }

    public function apply(Builder $query, string $qualifiedColumn): Builder
    {
        $constraint = $this->getConstraint();

        $value = $this->getValueSetting();

        // Security: nothing valid remains to filter by after discarding tampered values.
        if (($value === null) || ($value === [])) {
            return $query;
        }

        return $query->{$this->isInverse() ? 'whereDoesntHave' : 'whereHas'}(
            $constraint->getRelationshipName(),
            function (Builder $query) use ($value): Builder {
                foreach ([$this->getConstraint()->getModifyRelationshipQueryUsing(), $this->modifyRelationshipQueryUsing] as $callback) {
                    if ($callback instanceof Closure) {
                        $query = $this->evaluate($callback, ['query' => $query]) ?? $query;
                    }
                }

                return $this->whereRelatedKey($query, $value);
            },
        );
    }

    protected function whereRelatedKey(Builder $query, mixed $value): Builder
    {
        // The value holds the keys of the `Select` field's options, which match
        // `Select::getQualifiedRelatedKeyNameForRelationship()` and are not always primary keys.
        $relationship = filled($this->getConstraint()->getModel()) ? $this->getRelationship() : null;

        $relatedKeyName = match (true) {
            $relationship instanceof BelongsToMany => $relationship->getRelatedKeyName(),
            $relationship instanceof HasOneOrManyThrough => $relationship->getForeignKeyName(),
            $relationship instanceof BelongsTo => $relationship->getOwnerKeyName(),
            default => null,
        };

        if (blank($relatedKeyName) || ($relatedKeyName === $query->getModel()->getKeyName())) {
            return $query->whereKey($value);
        }

        return $query->whereIn($query->qualifyColumn($relatedKeyName), Arr::wrap($value));
    }

    protected function getValueSetting(): mixed
    {
        $value = $this->getSettings()[$this->getConstraint()->isMultiple() ? 'values' : 'value'] ?? null;

        // Security: settings arrive from the request payload and can be tampered with. The value
        // may be a scalar key or a list of scalar keys, depending on whether the operator is
        // `multiple()`, but any other shape (e.g. a nested array) would reach `whereKey()`
        // binding and crash the request. Fail closed by discarding non-scalar values.
        if (is_array($value)) {
            return array_values(array_filter($value, is_scalar(...)));
        }

        return is_scalar($value) ? $value : null;
    }

    public function getConstraint(): ?RelationshipConstraint
    {
        $constraint = parent::getConstraint();

        if (! $constraint instanceof Constraint) {
            return null;
        }

        if (! ($constraint instanceof RelationshipConstraint)) {
            throw new LogicException('Is operator can only be used with relationship constraints.');
        }

        return $constraint;
    }

    public function forceSearchCaseInsensitive(bool | Closure | null $condition = true): static
    {
        $this->isSearchForcedCaseInsensitive = $condition;

        return $this;
    }

    public function isSearchForcedCaseInsensitive(): ?bool
    {
        return $this->evaluate($this->isSearchForcedCaseInsensitive);
    }

    public function getModifyRelationshipQueryUsing(): ?Closure
    {
        return $this->modifyRelationshipQueryUsing;
    }

    public function getRelationship(): Relation | Builder
    {
        $constraint = $this->getConstraint();

        $record = app($constraint->getModel());

        $relationship = null;

        foreach (explode('.', $constraint->getRelationshipName()) as $nestedRelationshipName) {
            if ($record->hasAttribute($nestedRelationshipName)) {
                $relationship = null;

                break;
            }

            if (! $record->isRelation($nestedRelationshipName)) {
                $relationship = null;

                break;
            }

            $relationship = $record->{$nestedRelationshipName}();
            $record = $relationship->getRelated();
        }

        return $relationship;
    }

    public function getRelationshipQuery(): ?Builder
    {
        $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn (): Relation | Builder => $this->getRelationship());

        $relationshipQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);

        foreach ([$this->getConstraint()->getModifyRelationshipQueryUsing(), $this->modifyRelationshipQueryUsing] as $callback) {
            if ($callback instanceof Closure) {
                $relationshipQuery = $this->evaluate($callback, ['query' => $relationshipQuery]) ?? $relationshipQuery;
            }
        }

        if (blank(get_query_orders($relationshipQuery))) {
            $relationshipQuery->orderBy($relationshipQuery->qualifyColumn($this->getTitleAttribute()));
        }

        return $relationshipQuery;
    }

    public function getTitleAttribute(): ?string
    {
        return $this->evaluate($this->titleAttribute);
    }

    public function multiple(bool | Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function isMultiple(): bool
    {
        return (bool) $this->evaluate($this->isMultiple);
    }

    public function searchable(bool | Closure $condition = true): static
    {
        $this->isSearchable = $condition;

        return $this;
    }

    public function isSearchable(): bool
    {
        return (bool) $this->evaluate($this->isSearchable);
    }

    public function optionsLimit(int | Closure $limit): static
    {
        $this->optionsLimit = $limit;

        return $this;
    }

    public function getOptionsLimit(): int
    {
        return $this->evaluate($this->optionsLimit);
    }

    public function native(bool | Closure $condition = true): static
    {
        $this->isNative = $condition;

        return $this;
    }

    public function isNative(): bool
    {
        return (bool) $this->evaluate($this->isNative);
    }

    public function getOptionLabelFromRecordUsing(?Closure $callback): static
    {
        $this->getOptionLabelFromRecordUsing = $callback;

        return $this;
    }

    public function preload(bool | Closure $condition = true): static
    {
        $this->isPreloaded = $condition;

        return $this;
    }

    public function isPreloaded(): bool
    {
        return (bool) $this->evaluate($this->isPreloaded);
    }
}
