<?php

namespace Filament\Tables\Columns;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Filament\Concerns\HasAttributeCase;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Resources\Attribute;
use Filament\Resources\Record;
use Filament\Schemas\Concerns\HasName;
use Filament\Subject\HasRequiredAttributes;
use Filament\Tables\Table;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;
use LogicException;
use ReflectionFunction;
use UnitEnum;

abstract class Column
{
    use HasAttributeCase;
    use HasName;
    use HasRequiredAttributes;

    protected Attribute $attribute;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isToggleable = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isToggledHiddenByDefault = false;

    protected bool $hasSortable = false;

    /** @var non-empty-list<string> | Closure | null */
    protected array | Closure | null $sortQuery = null;

    protected bool | Closure $isSearchable = false;

    protected bool $isGloballySearchable = false;

    protected bool $isIndividuallySearchable = false;

    /** @var list<string> | null */
    protected ?array $searchColumns = null;

    protected ?Closure $searchQuery = null;

    /** @var bool | Closure(mixed ...): (bool | null) | null */
    protected bool | Closure | null $shouldSplitIndividualSearchTerms = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $label = null;

    protected bool $hasState = false;

    protected mixed $state = null;

    protected ?Closure $formatStateUsing = null;

    /** @var array{string, string | Closure, string | Closure} | null */
    protected ?array $aggregate = null;

    public function counts(string | Closure | null $relationships): static
    {
        return $this->aggregate('count', $relationships, '*');
    }

    public function exists(string | Closure | null $relationships): static
    {
        return $this->aggregate('exists', $relationships, '*');
    }

    public function avg(string | Closure | null $relationship, string | Closure | null $column): static
    {
        return $this->aggregate('avg', $relationship, $column);
    }

    public function sum(string | Closure | null $relationship, string | Closure | null $column): static
    {
        return $this->aggregate('sum', $relationship, $column);
    }

    public function min(string | Closure | null $relationship, string | Closure | null $column): static
    {
        return $this->aggregate('min', $relationship, $column);
    }

    public function max(string | Closure | null $relationship, string | Closure | null $column): static
    {
        return $this->aggregate('max', $relationship, $column);
    }

    protected function aggregate(string $operation, string | Closure | null $relationship, string | Closure | null $column): static
    {
        $this->aggregate = ($relationship === null || $column === null) ? null : [$operation, $relationship, $column];
        $this->hasState = false;
        $this->state = null;

        return $this;
    }

    /** @internal */
    public function hasAggregate(): bool
    {
        return $this->aggregate !== null;
    }

    /** @return array{string, string, string} | null */
    public function getAggregate(Context $context): ?array
    {
        if ($this->aggregate === null) {
            return null;
        }

        [$operation, $relationship, $column] = $this->aggregate;
        $relationship = $context->evaluate($relationship, parameters: ['column' => $this]);

        if ($relationship === null) {
            return null;
        }

        $column = $context->evaluate($column, parameters: ['column' => $this]);

        if ($column === null) {
            return null;
        }

        if (! is_string($relationship) || ! is_string($column)) {
            throw new LogicException('Expected a relationship and a column name.');
        }

        return [$operation, $relationship, $column];
    }

    public function __construct(
        protected string $name,
    ) {
        $this->attribute = Attribute::make($name);
    }

    public static function fromAttribute(HasAttribute $case): static
    {
        $attribute = $case->getAttribute();
        $column = static::make($attribute->getName());
        $column->attributeCase = $case;
        $column->attribute->attributeCase($case);

        if (($label = $attribute->getLabel()) !== null) {
            $column->label($label);
        }

        // An attribute's sort callback takes form context, which sorting a list doesn't have.
        if ($attribute->getSortableCondition() === true) {
            $column->sortable();
        }

        return $column;
    }

    public function __clone(): void
    {
        $this->attribute = clone $this->attribute;
    }

    abstract public function getType(): string;

    /** @param string | Expression<string | null> | Closure(mixed ...): (string | null) | null $label */
    public function label(string | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(Context $context): string
    {
        return $context->evaluate($this->label, parameters: ['column' => $this]) ?? static::generateDefaultLabel(Str::beforeLast($this->getName(), '.'));
    }

    /**
     * @param  bool | Expression<bool> | Closure  $condition
     * @param  bool | Expression<bool> | Closure  $isToggledHiddenByDefault
     */
    public function toggleable(bool | Expression | Closure $condition = true, bool | Expression | Closure $isToggledHiddenByDefault = false): static
    {
        $this->isToggleable = $condition;

        return $this->toggledHiddenByDefault($isToggledHiddenByDefault);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function toggledHiddenByDefault(bool | Expression | Closure $condition = true): static
    {
        $this->isToggledHiddenByDefault = $condition;

        return $this;
    }

    public function isToggleable(Context $context, Table $table): bool
    {
        return $context->evaluateBoolean($this->isToggleable, $table, parameters: ['column' => $this, 'table' => $table]);
    }

    public function isToggledHiddenByDefault(Context $context, Table $table): bool
    {
        return $context->evaluateBoolean($this->isToggledHiddenByDefault, $table, parameters: ['column' => $this, 'table' => $table]);
    }

    /** @internal */
    public function needsBoundAttributes(): bool
    {
        return $this->usesRecord($this->state, hasState: false) || $this->usesRecord($this->formatStateUsing);
    }

    protected function usesRecord(mixed $setting, bool $hasState = true): bool
    {
        if (! $setting instanceof Closure) {
            return false;
        }

        foreach (new ReflectionFunction($setting)->getParameters() as $parameter) {
            $name = $parameter->getName();

            if ($name === 'record') {
                return true;
            }

            if (($name === 'column') || ($hasState && ($name === 'state'))) {
                continue;
            }

            $class = Reflector::getParameterClassName($parameter);

            // A custom `Record` binding may implement an injected interface.
            if (($class !== null) && (is_a($class, Record::class, true) || (app()->bound(Record::class) && interface_exists($class)))) {
                return true;
            }
        }

        return false;
    }

    /** @param bool | list<string> | string | Closure $condition */
    public function searchable(bool | array | string | Closure $condition = true, ?Closure $query = null, bool $isIndividual = false, bool $isGlobal = true): static
    {
        $this->searchColumns = is_array($condition) || is_string($condition) ? (array) $condition : null;
        $this->isSearchable = is_bool($condition) || $condition instanceof Closure ? $condition : true;
        $this->searchQuery = $query;
        $this->isIndividuallySearchable = $isIndividual;
        $this->isGloballySearchable = $isGlobal;

        return $this;
    }

    public function isSearchable(Context $context): bool
    {
        return $context->evaluate($this->isSearchable, parameters: ['column' => $this]) === true;
    }

    public function isGloballySearchable(Context $context): bool
    {
        return $this->isGloballySearchable && $this->isSearchable($context);
    }

    public function isIndividuallySearchable(Context $context): bool
    {
        return $this->isIndividuallySearchable && $this->isSearchable($context);
    }

    /** @return list<string> */
    public function getSearchColumns(): array
    {
        return $this->searchColumns ?? ($this->getAttribute() === null ? [] : [$this->getName()]);
    }

    public function getSearchQuery(): ?Closure
    {
        return $this->searchQuery;
    }

    public function splitIndividualSearchTerms(bool | Closure | null $condition = true): static
    {
        $this->shouldSplitIndividualSearchTerms = $condition;

        return $this;
    }

    public function shouldSplitIndividualSearchTerms(Context $context): ?bool
    {
        return $context->evaluate($this->shouldSplitIndividualSearchTerms, parameters: ['column' => $this]);
    }

    /** @param bool | list<string> | Closure $condition */
    public function sortable(bool | array | Closure $condition = true, ?Closure $query = null): static
    {
        if (is_array($condition)) {
            if (! $condition || array_any($condition, static fn (string $name): bool => blank($name) || str_contains($name, '.'))) {
                throw new LogicException('Expected one or more sort columns on the model.');
            }

            $query ??= $condition;
            $condition = true;
        }

        $this->hasSortable = true;
        $this->attribute->sortable($condition);
        $this->sortQuery = $query;

        return $this;
    }

    /** @return non-empty-list<string> | Closure | null */
    public function getSortQuery(): array | Closure | null
    {
        return $this->sortQuery;
    }

    /** @internal */
    public function allowsCustomSort(Table $table): bool
    {
        return ! $this->hasAggregate() && ! $this->readsRelationship() && ((! $this->hasSortable) || $this->attribute->isSortable($this, $table));
    }

    public function getAttribute(): ?Attribute
    {
        return $this->hasState || $this->aggregate !== null || str_contains($this->name, '.') ? null : $this->attribute;
    }

    /** @internal */
    public function readsRelationship(): bool
    {
        return ! $this->hasState && $this->aggregate === null && str_contains($this->name, '.');
    }

    /** @internal */
    public function allowsSort(Attribute $attribute, Table $table): bool
    {
        return ! $this->hasState && ((! $this->hasSortable) || ($attribute === $this->attribute) || $this->attribute->isSortable($this, $table));
    }

    /** @param scalar|DateTimeInterface|UnitEnum|iterable<array-key, mixed>|Closure|null $state */
    public function state(mixed $state): static
    {
        $this->aggregate = null;
        $this->hasState = true;
        $this->state = $state;

        return $this;
    }

    public function formatStateUsing(?Closure $callback): static
    {
        $this->formatStateUsing = $callback;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getProps(Context $context, mixed $state): array
    {
        return [];
    }

    /** @return array{type: string, props: array<string, mixed>} */
    public function render(Context $context, Record $record): array
    {
        return ['type' => $this->getType(), 'props' => $this->getCellProps($context, $this->getState($context, $record), $record)];
    }

    protected function getState(Context $context, Record $record): mixed
    {
        return $this->hasState ? $context->evaluate($this->state, parameters: ['column' => $this, 'record' => $record]) : ($record->attributes[$this->getName()] ?? null);
    }

    /** @return array<string, mixed> */
    protected function getCellProps(Context $context, mixed $state, Record $record): array
    {
        if ($this->formatStateUsing !== null) {
            $state = $context->evaluate($this->formatStateUsing, parameters: ['column' => $this, 'record' => $record, 'state' => $state]);
        }

        $state = $this->normalizeState($state);
        $props = $this->getProps($context, $state);
        $props['state'] = is_int($state) && abs($state) > 9_007_199_254_740_991 ? (string) $state : $state;

        return $props;
    }

    protected function normalizeState(mixed $state): string | int | float | bool | null
    {
        if ($state instanceof BackedEnum) {
            $state = $state->value;
        }

        if (($state !== null) && (! is_scalar($state))) {
            throw new LogicException('A table cell must be a scalar or null.');
        }

        return $state;
    }
}
