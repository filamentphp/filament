<?php

namespace Filament\Tables\Columns;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Concerns\CanAggregateRelatedModels;
use Filament\Concerns\CanFormatDates;
use Filament\Concerns\CanFormatNumbers;
use Filament\Concerns\CanFormatText;
use Filament\Concerns\HasAttributeCase;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Resources\Attribute;
use Filament\Resources\Record;
use Filament\Schemas\Concerns\HasName;
use Filament\Subject\HasRequiredAttributes;
use Filament\Tables\Columns\Concerns\CanWrapHeader;
use Filament\Tables\Columns\Concerns\HasAlignment;
use Filament\Tables\Columns\Concerns\HasLayout;
use Filament\Tables\Table;
use Filament\VerticalAlignment;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;
use LogicException;
use ReflectionClass;
use ReflectionFunction;
use Stringable;
use UnitEnum;

abstract class Column
{
    use CanAggregateRelatedModels;
    use CanWrapHeader;
    use HasAlignment;
    use HasAttributeCase;
    use HasLayout;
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

    protected mixed $default = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $placeholder = null;

    protected ?Closure $formatStateUsing = null;

    protected string | Closure | null $url = null;

    protected bool | Closure $shouldOpenUrlInNewTab = false;

    protected ?Action $action = null;

    protected bool | Closure $isClickDisabled = false;

    /** @var VerticalAlignment | string | Closure(mixed ...): (VerticalAlignment | string | null) | null */
    protected VerticalAlignment | string | Closure | null $verticalAlignment = null;

    protected bool | Closure $verticalAlignmentCondition = true;

    protected int | string | Closure | null $width = null;

    protected string | Closure | null $headerTooltip = null;

    /** @return array{column: self} */
    private function parameters(): array
    {
        return ['column' => $this];
    }

    public function __construct(
        protected string $name,
    ) {
        $this->attribute = Attribute::make($name);
    }

    public static function fromAttribute(HasAttribute $case): static
    {
        $column = static::make($case->getAttribute()->getName())->configureFromAttribute($case);
        $column->attribute->attributeCase($case);

        return $column;
    }

    /** A column for a value stored on the link to the relation manager's owner, such as a member's role on a team. */
    public static function fromPivotAttribute(HasAttribute $case): static
    {
        $column = static::make('pivot.' . $case->getAttribute()->getName())->configureFromAttribute($case);
        $column->isPivotAttribute = true;

        return $column;
    }

    private function configureFromAttribute(HasAttribute $case): static
    {
        $attribute = $case->getAttribute();
        $this->attributeCase = $case;

        if (($label = $attribute->getLabel()) !== null) {
            $this->label($label);
        }

        // An attribute's sort callback takes form context, which sorting a list doesn't have.
        if ($attribute->getSortableCondition() === true) {
            $this->sortable();
        }

        return $this;
    }

    public function __clone(): void
    {
        $this->attribute = clone $this->attribute;
        $this->action = $this->action?->copyForConfiguration();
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
        // A related column is labelled after its relationship. A pivot column is labelled after its own attribute.
        return $context->evaluate($this->label, parameters: ['column' => $this]) ?? static::generateDefaultLabel($this->isPivotAttribute ? $this->getName() : Str::beforeLast($this->getName(), '.'));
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
        return $this->usesRecord($this->state, hasState: false)
            || $this->usesRecord($this->default, hasState: false)
            || $this->usesRecord($this->placeholder)
            || $this->usesRecord($this->formatStateUsing)
            || $this->usesRecord($this->isHidden)
            || $this->usesRecord($this->isVisible)
            || $this->usesRecord($this->visibleFrom)
            || $this->usesRecord($this->hiddenFrom)
            || $this->usesRecord($this->url)
            || $this->usesRecord($this->shouldOpenUrlInNewTab)
            || $this->usesRecord($this->isClickDisabled);
    }

    protected function usesRecord(mixed $setting, bool $hasState = true): bool
    {
        if (! $setting instanceof Closure) {
            return false;
        }

        $function = new ReflectionFunction($setting);

        // A formatter that `money()`, `date()` and similar methods build passes the record only to the settings it captured.
        $formatters = array_map(static fn (string $trait): string => (string) new ReflectionClass($trait)->getFileName(), [CanFormatText::class, CanFormatDates::class, CanFormatNumbers::class]);

        if (in_array($function->getFileName(), $formatters, true)) {
            return array_any($function->getClosureUsedVariables(), fn (mixed $value): bool => $this->usesRecord($value));
        }

        foreach ($function->getParameters() as $parameter) {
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
        return $this->searchColumns !== null
            ? array_map($this->queryPath(...), $this->searchColumns)
            : ($this->hasState || $this->isSearchable === false ? [] : [$this->getName()]);
    }

    private function queryPath(string $field): string
    {
        return $this->readsRelationship() && ! str_contains($field, '.') ? Str::before($this->name, '.') . '.' . $field : $field;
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
        return is_array($this->sortQuery) ? array_map($this->queryPath(...), $this->sortQuery) : $this->sortQuery;
    }

    /** @internal */
    public function allowsCustomSort(Table $table): bool
    {
        return (! $this->hasSortable) || $this->attribute->isSortable($this, $table);
    }

    /** @internal */
    public function hasSortSetting(): bool
    {
        return $this->hasSortable;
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

    /** Displayed when the record's value is blank. */
    public function default(mixed $state): static
    {
        $this->default = $state;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $placeholder */
    public function placeholder(string | Expression | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function formatStateUsing(?Closure $callback): static
    {
        $this->formatStateUsing = $callback;

        return $this;
    }

    /** Opens the URL when the cell is clicked, instead of the row's URL or action. Validate untrusted destinations first. */
    public function url(string | Closure | null $url, bool | Closure | null $shouldOpenInNewTab = null): static
    {
        if ($shouldOpenInNewTab !== null) {
            $this->openUrlInNewTab($shouldOpenInNewTab);
        }

        $this->url = $url;

        return $this;
    }

    public function openUrlInNewTab(bool | Closure $condition = true): static
    {
        $this->shouldOpenUrlInNewTab = $condition;

        return $this;
    }

    /** Runs the action when the cell is clicked, instead of the row's URL or action. A `url()` takes precedence. */
    public function action(?Action $action): static
    {
        $this->action = $action;

        return $this;
    }

    /** Stops the cell from opening its URL, running its action or triggering the row's. */
    public function disabledClick(bool | Closure $condition = true): static
    {
        $this->isClickDisabled = $condition;

        return $this;
    }

    /** @internal */
    public function getUrl(Context $context, Record $record): ?string
    {
        $url = $context->evaluate($this->url, parameters: ['column' => $this, 'record' => $record]);

        if (($url !== null) && (! is_string($url))) {
            throw new LogicException('A column URL must be a string or null.');
        }

        return ($url === '') ? null : $url;
    }

    /** @internal */
    public function hasUrl(): bool
    {
        return $this->url !== null;
    }

    /** @internal */
    public function shouldOpenUrlInNewTab(Context $context, Record $record): bool
    {
        return (bool) $context->evaluate($this->shouldOpenUrlInNewTab, parameters: ['column' => $this, 'record' => $record]);
    }

    public function getAction(): ?Action
    {
        return $this->action;
    }

    /** @internal */
    public function isClickDisabled(Context $context, Record $record): bool
    {
        return (bool) $context->evaluate($this->isClickDisabled, parameters: ['column' => $this, 'record' => $record]);
    }

    /** @param VerticalAlignment | string | Closure(mixed ...): (VerticalAlignment | string | null) | null $alignment */
    public function verticalAlignment(VerticalAlignment | string | Closure | null $alignment): static
    {
        $this->verticalAlignment = $alignment;
        $this->verticalAlignmentCondition = true;

        return $this;
    }

    public function verticallyAlignStart(bool | Closure $condition = true): static
    {
        return $this->verticallyAlign(VerticalAlignment::Start, $condition);
    }

    public function verticallyAlignCenter(bool | Closure $condition = true): static
    {
        return $this->verticallyAlign(VerticalAlignment::Center, $condition);
    }

    public function verticallyAlignEnd(bool | Closure $condition = true): static
    {
        return $this->verticallyAlign(VerticalAlignment::End, $condition);
    }

    private function verticallyAlign(VerticalAlignment $alignment, bool | Closure $condition): static
    {
        $this->verticalAlignment = $alignment;
        $this->verticalAlignmentCondition = $condition;

        return $this;
    }

    /** Sets the heading's width as any CSS length. An integer is in pixels. */
    public function width(int | string | Closure | null $width): static
    {
        $this->width = $width;

        return $this;
    }

    public function headerTooltip(string | Closure | null $tooltip): static
    {
        $this->headerTooltip = $tooltip;

        return $this;
    }

    /**
     * The heading and cell settings shared by every record, omitting defaults.
     *
     * @internal
     *
     * @return array<string, string | true>
     */
    public function getColumnProps(Context $context, Table $table): array
    {
        // A heading has no record, so a record parameter is `null` rather than the page's subject.
        $parameters = $this->layoutParameters($table, null, null);
        $verticalAlignment = ($this->verticalAlignment !== null) && $context->evaluateBoolean($this->verticalAlignmentCondition, $table, parameters: $parameters)
            ? $context->evaluate($this->verticalAlignment, $table, $parameters)
            : null;
        $verticalAlignment = is_string($verticalAlignment)
            ? (VerticalAlignment::tryFrom($verticalAlignment) ?? throw new LogicException('A column vertical alignment must be start, center or end.'))
            : $verticalAlignment;
        $width = $context->evaluate($this->width, $table, $parameters);
        $tooltip = $context->evaluate($this->headerTooltip, $table, $parameters);

        if (($width !== null) && ! is_int($width) && ! is_string($width)) {
            throw new LogicException('A column width must be an integer or a string.');
        }

        if (($tooltip !== null) && ! is_string($tooltip)) {
            throw new LogicException('A column header tooltip must be a string.');
        }

        $width = is_int($width) ? "{$width}px" : $width;

        return array_filter([
            'alignment' => $this->resolveAlignment($context, $table, $parameters),
            'verticalAlignment' => ($verticalAlignment === VerticalAlignment::Center) ? null : $verticalAlignment?->value,
            'width' => filled($width) ? $width : null,
            'grow' => (! filled($width)) && ($context->evaluate($this->canGrow, $table, $parameters) === true) ? true : null,
            'wrapHeader' => $this->canHeaderWrap($context, $table, $parameters) ?: null,
            'headerTooltip' => filled($tooltip) ? $tooltip : null,
        ], static fn (mixed $value): bool => $value !== null);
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
        $state = $this->hasState ? $this->evaluate($this->state, $context, ['record' => $record]) : ($record->attributes[$this->getName()] ?? null);

        return blank($state) ? $this->evaluate($this->default, $context, ['record' => $record]) : $state;
    }

    /**
     * Evaluates a setting for this column, with `$column` and any `$record` or `$state` in `$parameters`.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function evaluate(mixed $value, Context $context, array $parameters = []): mixed
    {
        return $context->evaluate($value, parameters: ['column' => $this, ...$parameters]);
    }

    /** @param array<string, mixed> $parameters */
    protected function getPlaceholder(Context $context, array $parameters): ?string
    {
        $placeholder = $this->evaluate($this->placeholder, $context, $parameters);

        if (($placeholder !== null) && (! is_scalar($placeholder)) && (! $placeholder instanceof Stringable)) {
            throw new LogicException('A column placeholder must be text.');
        }

        return filled($placeholder) ? (string) $placeholder : null;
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

        if (blank($state) && (($placeholder = $this->getPlaceholder($context, ['record' => $record, 'state' => $state])) !== null)) {
            $props['placeholder'] = $placeholder;
        }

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
