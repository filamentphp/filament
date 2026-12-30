<?php

namespace Filament\Forms\Components\Concerns;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\SelectOption;
use Filament\Forms\SelectOptionPage;
use Filament\Localization;
use Filament\Persistence\Association;
use Filament\Persistence\ModelPersistence;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use LogicException;
use ReflectionMethod;
use ReflectionNamedType;
use WeakMap;

trait HasRelationshipOptions
{
    /** @var WeakMap<Request, WeakMap<Model, array{keys: list<int|string>|null}>> | null */
    private ?WeakMap $linkedOptions = null;

    /** @var string | Closure(mixed ...): string | null */
    protected string | Closure | null $relationshipName = null;

    /** @var string | Closure(mixed ...): string | null */
    protected string | Closure | null $relationshipTitleAttribute = null;

    protected ?Closure $modifyRelationshipQueryUsing = null;

    protected ?Closure $authorizeOptionUsing = null;

    protected ?Closure $relationshipOptionLabels = null;

    /** @var Closure(mixed ...): (string | Htmlable) | null */
    protected ?Closure $getOptionLabelFromRecordUsing = null;

    protected bool $shouldIgnoreRelationshipRecord = false;

    protected bool | Closure $isPreloaded = false;

    /** @var bool | Closure(mixed ...): bool | null */
    protected bool | Closure | null $isSearchForcedCaseInsensitive = null;

    /** @var list<string> | null */
    protected ?array $searchColumns = null;

    /** @var array<string, mixed> | Closure(mixed ...): array<string, mixed> */
    protected array | Closure $pivotData = [];

    /**
     * @param  string | bool | Expression<bool> | Closure | null  $titleAttribute
     * @param  ModelPersistence | Closure | null  $modifyQueryUsing  A callback receiving the related query and optional search text.
     */
    public function relationship(string | Closure | null $name = null, string | bool | Expression | Closure | null $titleAttribute = null, ModelPersistence | Closure | null $modifyQueryUsing = null, bool | string | Closure | null $ignoreRecord = false): static
    {
        if (! is_bool($ignoreRecord)) {
            throw new LogicException('The `ignoreRecord` argument of a select relationship must be a boolean.');
        }

        if (is_bool($titleAttribute) || $titleAttribute instanceof Expression || $modifyQueryUsing instanceof ModelPersistence) {
            throw new LogicException('A select changes associations, not owned records.');
        }

        $this->relationshipName = $name ?? $this->getName();
        $this->relationshipTitleAttribute = $titleAttribute;
        $this->modifyRelationshipQueryUsing = $modifyQueryUsing;
        $this->shouldIgnoreRelationshipRecord = $ignoreRecord;
        $this->relationshipOptionLabels = static fn (self $component, Context $context, array $values): array => $component->relationshipOptions($context, $values);

        return $this
            ->options(static fn (self $component, Context $context, ?string $search, int $page, int $perPage): SelectOptionPage => $component->getOptionsPageFromRelationship($context, $search, $page, $perPage))
            ->getOptionLabelsUsing($this->relationshipOptionLabels);
    }

    public function hasRelationship(): bool
    {
        return $this->relationshipName !== null;
    }

    public function getAssociation(): ?Association
    {
        return $this->hasRelationship() ? $this : null;
    }

    public function getRelationshipName(Context $context): ?string
    {
        return $this->evaluate($this->relationshipName, $context);
    }

    public function getLabel(Context $context): string
    {
        return $this->label === null && $this->hasRelationship()
            ? static::generateDefaultLabel($this->getRelationshipName($context) ?? $this->getName())
            : parent::getLabel($context);
    }

    /** @internal Without a label, the default label comes from the relationship name, which must be fixed too. */
    public function hasFixedTableColumn(): bool
    {
        return parent::hasFixedTableColumn() && ($this->label !== null || ! $this->relationshipName instanceof Closure);
    }

    public function getRelationshipTitleAttribute(Context $context): ?string
    {
        return $this->evaluate($this->relationshipTitleAttribute, $context);
    }

    public function authorizeOptionUsing(?Closure $callback): static
    {
        $this->authorizeOptionUsing = $callback;

        return $this;
    }

    public function canUseOption(Context $context, Model $record): bool
    {
        $decision = $this->evaluate($this->authorizeOptionUsing ?? throw new LogicException('A relationship select requires authorizeOptionUsing().'), $context, [
            'ownerRecord' => $context->getSubject(),
            'record' => $record,
        ]);

        return $decision instanceof Response ? $decision->allowed() : $decision === true;
    }

    public function getOptionLabelFromRecordUsing(?Closure $callback): static
    {
        $this->getOptionLabelFromRecordUsing = $callback;

        return $this;
    }

    public function hasOptionLabelFromRecordUsingCallback(): bool
    {
        return $this->getOptionLabelFromRecordUsing !== null;
    }

    public function getOptionLabelFromRecord(Context $context, Model $record): string | Htmlable
    {
        if ($this->getOptionLabelFromRecordUsing !== null) {
            return $this->evaluate($this->getOptionLabelFromRecordUsing, $context, ['record' => $record]);
        }

        $title = $this->getRelationshipTitleAttribute($context) ?? throw new LogicException('Provide a relationship title attribute or getOptionLabelFromRecordUsing().');

        $label = data_get($record, str_replace('->', '.', $title));

        return is_scalar($label) ? (string) $label : '';
    }

    public function preload(bool | Closure $condition = true): static
    {
        $this->isPreloaded = $condition;

        return $this;
    }

    public function isPreloaded(Context $context): bool
    {
        return $this->evaluateBoolean($this->isPreloaded, $context);
    }

    /** As in Classic, a multiple select is searchable until `searchable(false)`. Other remote options search only with `searchable()`. */
    public function isSearchable(Context $context): bool
    {
        $default = ($this->hasRelationship() || ! $this->searchesServer()) ? $this->getMultipleSetting($context) : false;

        return $this->evaluateBoolean($this->isSearchable ?? $default, $context, $this->hasRelationship() ? null : 'searchable');
    }

    /** @return list<string> | null */
    public function getSearchColumns(?Context $context = null): ?array
    {
        return $this->searchColumns;
    }

    public function forceSearchCaseInsensitive(bool | Closure | null $condition = true): static
    {
        $this->isSearchForcedCaseInsensitive = $condition;

        return $this;
    }

    public function isSearchForcedCaseInsensitive(Context $context): ?bool
    {
        return $this->evaluate($this->isSearchForcedCaseInsensitive, $context);
    }

    /** @param array<string, mixed> | Closure $data */
    public function pivotData(array | Closure $data): static
    {
        $this->pivotData = $data;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getPivotData(Context $context): array
    {
        return $this->evaluate($this->pivotData, $context);
    }

    protected function optionParent(Context $context): Model
    {
        $type = $context->getSubjectType();

        if ($type === null || ! is_a($type, Model::class, true)) {
            throw new LogicException('A relationship select needs a model subject.');
        }

        return $context->getSubject($type) ?? app($type);
    }

    /** Whether the subject's relationship method declares a `BelongsToMany` return type. */
    protected function isRelationshipMultiple(Context $context): bool
    {
        $type = $context->getSubjectType();
        $name = $this->getRelationshipName($context) ?? $this->getName();

        if ($type === null || ! is_a($type, Model::class, true) || ! method_exists($type, $name)) {
            return false;
        }

        $returnType = new ReflectionMethod($type, $name)->getReturnType();

        return $returnType instanceof ReflectionNamedType && is_a($returnType->getName(), BelongsToMany::class, true);
    }

    /** @return BelongsTo<Model, Model> | BelongsToMany<Model, Model> */
    public function getOptionRelationship(Context $context, Model $parent): BelongsTo | BelongsToMany
    {
        $expected = $this->isMultiple($context) ? BelongsToMany::class : BelongsTo::class;
        $name = $this->checkedRelationshipName($context, $parent, $expected);
        $relationship = $parent->{$name}();

        if (! $relationship instanceof $expected || $relationship instanceof MorphTo || $relationship instanceof MorphToMany) {
            throw new LogicException('A select requires a BelongsTo or BelongsToMany relationship.');
        }

        return $relationship;
    }

    /** @param class-string $expected */
    protected function checkedRelationshipName(Context $context, Model $parent, string $expected): string
    {
        $name = $this->getRelationshipName($context) ?? $this->getName();
        $method = method_exists($parent, $name) ? new ReflectionMethod($parent, $name) : null;
        $type = $method?->getReturnType();

        if ($method === null || ! $method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() !== 0
            || ! $type instanceof ReflectionNamedType || ! is_a($type->getName(), $expected, true)) {
            throw new LogicException("The relationship [{$name}] must declare a [{$expected}] return type.");
        }

        return $name;
    }

    /**
     * @param  BelongsTo<Model, Model> | BelongsToMany<Model, Model> | HasMany<Model, Model>  $relationship
     * @param  Builder<Model> | null  $exclude
     * @return Builder<Model>
     */
    protected function getRelationshipOptionsQuery(Context $context, BelongsTo | BelongsToMany | HasMany $relationship, ?string $search = null, bool $forLookup = false, ?Builder $exclude = null): Builder
    {
        $parent = $relationship->getParent();
        $related = $relationship->getRelated();
        $scope = $context->scopeToTenant(clone $relationship->getQuery());
        // Remove only the parent constraint added by Eloquent. Nested relationship queries must keep their constraints.
        $base = $scope->getQuery();
        $constraint = array_shift($base->wheres);
        $column = match (true) {
            $relationship instanceof BelongsTo => $relationship->getQualifiedOwnerKeyName(),
            $relationship instanceof HasMany => $relationship->getQualifiedForeignKeyName(),
            default => $relationship->getQualifiedForeignPivotKeyName(),
        };

        if (! is_array($constraint) || ($constraint['column'] ?? null) !== $column || ! in_array($constraint['type'], ['Basic', 'Null'], true)) {
            throw new LogicException('Unable to isolate the relationship constraint.');
        }
        $base->setBindings(array_slice($base->getRawBindings()['where'], $constraint['type'] === 'Null' ? 0 : 1), 'where');

        if ($relationship instanceof HasMany) {
            $notNull = array_shift($base->wheres);

            if (! is_array($notNull) || ($notNull['column'] ?? null) !== $column || ($notNull['type'] ?? null) !== 'NotNull') {
                throw new LogicException('Unable to isolate the has-many constraint.');
            }
        }

        if ($relationship instanceof BelongsToMany) {
            $base->joins = array_slice($base->joins ?? [], 1);
            // Membership uses the original relationship, including pivot restrictions.
            $pivot = $relationship->getTable() . '.';
            $isPivot = static fn (mixed $where): bool => is_array($where) && (
                (is_string($where['column'] ?? null) && str_starts_with($where['column'], $pivot))
                || (($where['type'] ?? null) === 'Nested' && $where['query'] instanceof QueryBuilder && $where['query']->from === $relationship->getTable())
            );

            if (array_any($base->wheres, $isPivot)) {
                $bindings = $base->getRawBindings()['where'];
                $remaining = [];

                foreach ($base->wheres as $index => $where) {
                    if (! is_array($where)) {
                        throw new LogicException('Invalid relationship constraint.');
                    }
                    $count = match ($where['type']) {
                        'Basic' => 1,
                        'In', 'NotIn' => is_array($where['values']) ? count($where['values']) : -1,
                        'between' => 2,
                        'Null', 'NotNull', 'Column', 'InRaw', 'NotInRaw' => 0,
                        'Nested' => $where['query'] instanceof QueryBuilder ? count($where['query']->getRawBindings()['where']) : -1,
                        default => throw new LogicException('Unable to preserve relationship query bindings.'),
                    };

                    if ($count < 0 || $count > count($bindings)) {
                        throw new LogicException('Unable to preserve relationship query bindings.');
                    }
                    $values = array_splice($bindings, 0, $count);

                    if ($isPivot($where)) {
                        unset($base->wheres[$index]);
                    } else {
                        array_push($remaining, ...$values);
                    }
                }

                if ($bindings !== []) {
                    throw new LogicException('Unable to preserve relationship query bindings.');
                }
                $base->setBindings($remaining, 'where');
            }
        }

        $query = clone $scope;

        if ($this->modifyRelationshipQueryUsing !== null) {
            $query = $this->evaluate($this->modifyRelationshipQueryUsing, $context, ['query' => $query, 'search' => $search]) ?? $query;

            if (! $query instanceof Builder || $query->getModel()::class !== $related::class || $query->getConnection() !== $related->getConnection()) {
                throw new LogicException('The relationship modifier must retain the related model and connection.');
            }
        }

        // Apply tenant, search and selected-key filters to every branch of the union.
        if ($query->getQuery()->unions !== null) {
            $union = $query->toBase();
            $query = clone $scope;
            $query->setQuery($base->newQuery()->fromSub($union, $related->getTable()));
            // Keep the union's own order, which applies to the replaced query.
            $query->getQuery()->orders = $union->unionOrders;
            $query->getQuery()->setBindings($union->getRawBindings()['unionOrder'], 'order');
        }

        $key = $query->qualifyColumn($related->getKeyName());

        if ($this->shouldIgnoreRelationshipRecord && $parent->exists && $parent::class === $related::class) {
            $scope->whereKeyNot($parent->getKey());
        }

        // Eloquent groups top-level OR clauses before applying the scope, even for a replacement query.
        if ($this->modifyRelationshipQueryUsing !== null || $this->shouldIgnoreRelationshipRecord) {
            $scope->reorder();
            $scope->getQuery()->limit = null;
            $scope->getQuery()->offset = null;
            $query->withGlobalScope('filament_options', static fn (Builder $query) => $query->whereIn($key, $scope->select($related->getQualifiedKeyName())));
        }

        if ($exclude !== null) {
            $query->withGlobalScope('filament_unlinked', static fn (Builder $query) => $query->whereNotIn($key, $exclude->reorder()->select($related->getQualifiedKeyName())));
        }

        $bounded = $query->getQuery()->limit !== null || $query->getQuery()->offset !== null;

        if (! $forLookup || $bounded) {
            if ($query->getQuery()->orders === null && ($title = $this->getRelationshipTitleAttribute($context)) !== null) {
                $query->orderBy($query->qualifyColumn($title));
            }
            $query->orderBy(match (true) {
                $relationship instanceof BelongsTo => $query->qualifyColumn($relationship->getOwnerKeyName()),
                $relationship instanceof HasMany => $key,
                default => $query->qualifyColumn($relationship->getRelatedKeyName()),
            });
        }

        // Page, search and look up keys within the same ordered window. MySQL requires a derived table for a limited subquery in `IN`.
        if ($bounded) {
            $window = (clone $query)->toBase();

            if ($window->columns === null) {
                // PostgreSQL requires the ordered columns in a `DISTINCT` projection.
                $window->select($window->distinct ? $query->qualifyColumn('*') : $key);
            }
            $query->getQuery()->limit = null;
            $query->getQuery()->offset = null;
            $choices = $window->newQuery()->fromSub($window, 'choices')->select($related->getKeyName());
            $query->withGlobalScope('filament_window', static fn (Builder $query) => $query->whereIn($key, $choices));
        }

        return $query;
    }

    /**
     * @param  BelongsTo<Model, Model> | BelongsToMany<Model, Model> | null  $relationship
     * @return array{Builder<Model>, string, string, integerKey?: bool}
     */
    protected function optionSource(Context $context, ?string $search, bool $forLookup, BelongsTo | BelongsToMany | null $relationship = null): array
    {
        $relationship ??= $this->getOptionRelationship($context, $this->optionParent($context));
        $query = $this->getRelationshipOptionsQuery($context, $relationship, $search, $forLookup);
        $key = $relationship instanceof BelongsTo ? $relationship->getOwnerKeyName() : $relationship->getRelatedKeyName();

        return [$query, $key, $query->qualifyColumn($key)];
    }

    /** Pages count only authorized options, so a later page rechecks the records before it. */
    public function getOptionsPageFromRelationship(Context $context, ?string $search, int $page, int $perPage): SelectOptionPage
    {
        $search = $search === '' ? null : $search;

        if ($search === null && $this->isSearchable($context) && ! $this->isPreloaded($context)) {
            return SelectOptionPage::make([], hasMore: false);
        }

        [$query, $key] = $this->optionSource($context, $search, false);

        if ($search !== null) {
            $columns = array_map($query->qualifyColumn(...), $this->getSearchColumns($context) ?? [$this->getRelationshipTitleAttribute($context) ?? $key]);
            $insensitive = $this->isSearchForcedCaseInsensitive($context) ?? true;
            $query->withGlobalScope('filament_search', static fn (Builder $query) => $query->where(static function (Builder $query) use ($columns, $search, $insensitive): void {
                foreach ($columns as $column) {
                    if ($insensitive) {
                        $query->orWhereLike($column, '%' . $search . '%');
                    } else {
                        $query->orWhere($column, 'like', '%' . $search . '%');
                    }
                }
            }));
        }

        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        $skip = ($page - 1) * $perPage;
        $options = [];
        $seen = [];

        foreach ($query->lazy($perPage + 1) as $record) {
            $value = $record->getAttribute($key);

            // A joined or unioned modifier can return a record more than once.
            if ((! is_string($value) && ! is_int($value) && ! $value instanceof BackedEnum) || isset($seen[$text = (string) ($value instanceof BackedEnum ? $value->value : $value)])) {
                continue;
            }
            $seen[$text] = true;

            if (! $this->canUseOption($context, $record)) {
                continue;
            }

            if ($skip > 0) {
                $skip--;

                continue;
            }

            if (count($options) === $perPage) {
                return SelectOptionPage::make($options, hasMore: true);
            }
            $options[] = SelectOption::make($value, $this->getOptionLabelFromRecord($context, $record));
        }

        return SelectOptionPage::make($options, hasMore: false);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  BelongsTo<Model, Model> | BelongsToMany<Model, Model> | null  $relationship
     * @return list<SelectOption>
     */
    protected function relationshipOptions(Context $context, array $values, BelongsTo | BelongsToMany | null $relationship = null): array
    {
        return array_map(static fn (array $choice): SelectOption => $choice[0], $this->selectedOptions($context, $values, $relationship));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  BelongsTo<Model, Model> | BelongsToMany<Model, Model> | null  $relationship
     * @return list<array{SelectOption, Model}>
     */
    protected function selectedOptions(Context $context, array $values, BelongsTo | BelongsToMany | null $relationship = null, bool $lock = false): array
    {
        $source = $this->optionSource($context, null, true, $relationship);
        [$query, $key, $qualified] = $source;

        if ($lock) {
            $query->lockForUpdate();
        }

        $integerKey = $source['integerKey'] ?? ($key === $query->getModel()->getKeyName() && $query->getModel()->getKeyType() === 'int');

        if ($integerKey) {
            $values = array_filter($values, static fn (mixed $value): bool => is_string($value) && (string) (int) $value === $value);
        }
        $query->withGlobalScope('filament_selected', static fn (Builder $query) => $query->whereIn($qualified, $values));

        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        $options = [];
        $seen = [];

        foreach ($query->get() as $record) {
            $value = $record->getAttribute($key);

            // Decide a repeated record by its first row, as pages do.
            if ((! is_string($value) && ! is_int($value) && ! $value instanceof BackedEnum) || isset($seen[$text = (string) ($value instanceof BackedEnum ? $value->value : $value)])) {
                continue;
            }
            $seen[$text] = true;

            if ($this->canUseOption($context, $record)) {
                $options[] = [SelectOption::make($value, $this->getOptionLabelFromRecord($context, $record)), $record];
            }
        }

        return $options;
    }

    /**
     * `null` means the links exceed the limit. `false` means the field isn't editing an existing pivot.
     *
     * @return list<int|string>|null|false
     */
    protected function getPersistedSelection(Context $context): array | false | null
    {
        $owner = $context->getResolvedComponent()?->persistenceOwner;

        if ($owner === null || $this->getAssociation() === null) {
            return false;
        }

        $context = $context->withSubjectScope($owner);
        $record = $context->getSubject();

        if (! $record instanceof Model || ! $record->exists) {
            return false;
        }

        if (isset($this->linkedOptions[$context->request][$record])) {
            return $this->linkedOptions[$context->request][$record]['keys'];
        }

        // Browser input can supply the field without triggering a fill. Never infer the limit from that input.
        return $this->isRelationshipMultiple($context) ? $this->getLinkedOptionKeys($context, $this->getOptionRelationship($context, $record)) : false;
    }

    public function isUpdateRestricted(Context $context): bool
    {
        return parent::isUpdateRestricted($context) || $this->getPersistedSelection($context) === null;
    }

    public function isSubmitted(Context $context): bool
    {
        $selection = $this->getPersistedSelection($context);

        // A draft opened above the limit holds `null`, never the explicit `[]` that clears a selection.
        return $selection !== null && ($selection === false || $context->getRaw($this->getName()) !== null) && parent::isSubmitted($context);
    }

    public function isValidated(Context $context): bool
    {
        return $this->getPersistedSelection($context) !== null && parent::isValidated($context);
    }

    public function getLinkedOptionKeys(Context $context, BelongsTo | BelongsToMany $relationship): ?array
    {
        if ($relationship instanceof BelongsTo) {
            if ($relationship->getParentKey() === null) {
                return [];
            }

            $key = $relationship->getOwnerKeyName();
            $linked = [$relationship->getParentKey()];
        } else {
            $key = $relationship->getRelatedKeyName();
            $linked = clone $relationship->getQuery();
            $linked->reorder()->select($relationship->getQualifiedRelatedPivotKeyName());
            $linked->withGlobalScope('filament_parent', static fn (Builder $query) => $query->where(
                $relationship->getQualifiedForeignPivotKeyName(),
                $relationship->getParent()->getAttribute($relationship->getParentKeyName()),
            ));

            if ($context->editSnapshot?->locking) {
                $linked->lockForUpdate();
            }
        }

        // Keep the parent constraint outside any `orWhere()` in the options query.
        $query = $this->getRelationshipOptionsQuery($context, $relationship, forLookup: true);
        $qualified = $query->qualifyColumn($key);
        $query->withGlobalScope('filament_linked', static fn (Builder $query) => $query->whereIn($qualified, $linked));
        $query->orderBy($qualified);

        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }
        $keys = [];

        foreach ($query->lazy(static::MAX_LABELS + 1) as $option) {
            if (! $this->canUseOption($context, $option)) {
                continue;
            }
            $value = $option->getAttribute($key);
            $value = $value instanceof BackedEnum ? $value->value : $value;

            if (! is_string($value) && ! is_int($value)) {
                throw new LogicException('An association requires scalar related keys.');
            }
            $keys[$value] = $value;

            if (count($keys) > static::MAX_LABELS) {
                break;
            }
        }

        if ($relationship instanceof BelongsTo) {
            return array_values($keys);
        }

        // Only reuse the selection for this request's draft. Persistence reads the links again in its transaction.
        $this->linkedOptions ??= new WeakMap;
        /** @var WeakMap<Model, array{keys: list<int|string>|null}> $selections */
        $selections = $this->linkedOptions[$context->request] ?? new WeakMap;
        $this->linkedOptions[$context->request] = $selections;
        $selection = count($keys) > static::MAX_LABELS ? null : array_values($keys);
        $selections[$relationship->getParent()] = ['keys' => $selection];

        return $selection;
    }

    public function getAuthorizedOptionKeys(Context $context, BelongsTo | BelongsToMany $relationship, mixed $value, string $path): array
    {
        return array_column($this->authorizedOptions($context, $value, $path, $relationship), 0);
    }

    /**
     * @param  BelongsTo<Model, Model> | BelongsToMany<Model, Model> | null  $relationship
     * @return list<array{int | string, Model}>
     */
    protected function authorizedOptions(Context $context, mixed $value, string $path, BelongsTo | BelongsToMany | null $relationship = null, bool $lock = false): array
    {
        $invalid = static fn (): ValidationException => ValidationException::withMessages([$path => Localization::get('filament-forms::validation.select.invalid_option')]);
        $multiple = $this->isMultiple($context);

        if ($value === null || ($multiple && $value === [])) {
            return [];
        }

        if ($multiple && (! is_array($value) || ! array_is_list($value) || count($value) > static::MAX_LABELS)) {
            throw $invalid();
        }

        $keys = [];

        foreach ($multiple ? $value : [$value] as $item) {
            $item = $item instanceof BackedEnum ? $item->value : $item;

            if ((! is_int($item) && ! is_string($item)) || $item === '' || isset($keys[$item])) {
                throw $invalid();
            }
            $keys[$item] = (string) $item;
        }

        $options = $this->selectedOptions($context, array_values($keys), $relationship, $lock);
        $enabled = $this->getEnabledLabels(static::flattenOptions($this->applyOptionDisabling($context, $this->normalizeOptions(array_column($options, 0)))));
        $canonical = [];

        foreach ($options as [$option, $record]) {
            $key = $option->getValue();
            $key = $key instanceof BackedEnum ? $key->value : $key;

            if ((is_int($key) || is_string($key)) && isset($enabled[$key])) {
                $canonical[$key] = [$key, $record];
            }
        }

        if (array_diff_key($keys, $canonical) !== []) {
            throw $invalid();
        }

        return array_map(static fn (string $key): array => $canonical[$key], array_values($keys));
    }
}
