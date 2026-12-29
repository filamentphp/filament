<?php

namespace Filament\Actions\Exports;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Filament\Concerns\HasAttributeCase;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\EnumPresentation;
use Filament\Expression;
use Filament\Forms\SelectOption;
use Filament\Html;
use Filament\Schemas\Concerns\HasName;
use Filament\Subject\SubjectScope;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Stringable;
use Traversable;
use UnitEnum;

class ExportColumn
{
    use HasAttributeCase;
    use HasName;

    protected ?Exporter $exporter = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $label = null;

    protected bool | Closure $isHidden = false;

    protected bool | Closure $isVisible = true;

    protected bool | Closure $isEnabledByDefault = true;

    /** @var array{string, string | Closure, string | Closure} | null */
    protected ?array $aggregate = null;

    protected mixed $state = null;

    protected mixed $defaultState = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $separator = null;

    protected bool | Closure $isDistinctList = false;

    protected bool $isListedAsJson = false;

    protected ?Closure $formatStateUsing = null;

    /** @var int | Closure(mixed ...): (int | null) | null */
    protected int | Closure | null $characterLimit = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $characterLimitEnd = null;

    /** @var int | Closure(mixed ...): (int | null) | null */
    protected int | Closure | null $wordLimit = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $wordLimitEnd = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $prefix = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $suffix = null;

    public function __construct(
        protected string $name,
    ) {
        if (blank($name)) {
            throw new InvalidArgumentException('An export column must have a name.');
        }
    }

    public static function make(?string $name = null): static
    {
        return app(static::class, ['name' => $name ?? static::getDefaultName() ?? '']);
    }

    public static function getDefaultName(): ?string
    {
        return null;
    }

    public function exporter(?Exporter $exporter): static
    {
        $this->exporter = $exporter;

        return $this;
    }

    public function getExporter(): ?Exporter
    {
        return $this->exporter;
    }

    public function getRecord(): ?Model
    {
        return $this->getExporter()?->getRecord();
    }

    /** @return array<string, mixed> */
    private function parameters(): array
    {
        return ['column' => $this, 'exporter' => $this->getExporter(), 'record' => $this->getRecord(), 'options' => $this->getExporter()?->getOptions() ?? []];
    }

    public static function fromAttribute(HasAttribute $case): static
    {
        $attribute = $case->getAttribute();
        $column = static::make($attribute->getName());
        $column->attributeCase = $case;

        if (($label = $attribute->getLabel()) !== null) {
            $column->label($label);
        }

        return $column;
    }

    /** @param string | Expression<string | null> | Closure(mixed ...): (string | null) | null $label */
    public function label(string | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(Context $context): string
    {
        return $context->evaluate($this->label, parameters: $this->parameters())
            ?? static::generateDefaultLabel(Str::beforeLast($this->getName(), '.'));
    }

    public function hidden(bool | Closure $condition = true): static
    {
        $this->isHidden = $condition;

        return $this;
    }

    public function visible(bool | Closure $condition = true): static
    {
        $this->isVisible = $condition;

        return $this;
    }

    public function isHidden(Context $context): bool
    {
        $parameters = $this->parameters();

        return $context->evaluateBoolean($this->isHidden, parameters: $parameters)
            || ! $context->evaluateBoolean($this->isVisible, parameters: $parameters);
    }

    public function isVisible(Context $context): bool
    {
        return ! $this->isHidden($context);
    }

    public function enabledByDefault(bool | Closure $condition = true): static
    {
        $this->isEnabledByDefault = $condition;

        return $this;
    }

    public function isEnabledByDefault(Context $context): bool
    {
        return $context->evaluateBoolean($this->isEnabledByDefault, parameters: $this->parameters());
    }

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
        $relationship = $context->evaluate($relationship, parameters: $this->parameters());

        if ($relationship === null) {
            return null;
        }

        $column = $context->evaluate($column, parameters: $this->parameters());

        if ($column === null) {
            return null;
        }

        if (! is_string($relationship) || ! is_string($column)) {
            throw new LogicException('Expected a relationship and a column name.');
        }

        return [$operation, $relationship, $column];
    }

    public function state(mixed $state): static
    {
        $this->aggregate = null;
        $this->state = $state;

        return $this;
    }

    public function getStateUsing(mixed $callback): static
    {
        return $this->state($callback);
    }

    /** @internal */
    public function hasState(): bool
    {
        return $this->state !== null;
    }

    public function default(mixed $state): static
    {
        $this->defaultState = $state;

        return $this;
    }

    public function separator(string | Closure | null $separator = ','): static
    {
        $this->separator = $separator;

        return $this;
    }

    public function distinctList(bool | Closure $condition = true): static
    {
        $this->isDistinctList = $condition;

        return $this;
    }

    public function listAsJson(bool $condition = true): static
    {
        $this->isListedAsJson = $condition;

        return $this;
    }

    public function formatStateUsing(?Closure $callback): static
    {
        $this->formatStateUsing = $callback;

        return $this;
    }

    public function limit(int | Closure | null $length = 100, string | Closure | null $end = '...'): static
    {
        $this->characterLimit = $length;
        $this->characterLimitEnd = $end;

        return $this;
    }

    public function words(int | Closure | null $words = 100, string | Closure | null $end = '...'): static
    {
        $this->wordLimit = $words;
        $this->wordLimitEnd = $end;

        return $this;
    }

    public function prefix(string | Closure | null $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
    }

    public function suffix(string | Closure | null $suffix): static
    {
        $this->suffix = $suffix;

        return $this;
    }

    /** @param array<string, mixed> $options */
    public function getFormattedState(Context $context, Model $record, mixed $state, array $options = []): ?string
    {
        $parameters = ['column' => $this, 'exporter' => $this->getExporter(), 'record' => $record, 'options' => $options];
        $context = $context->withSubjectScope(new SubjectScope($record::class, $record));

        if ($this->hasState()) {
            $state = $context->evaluate($this->state, parameters: $parameters);
        }

        if (is_string($state) && filled($state) && ($separator = $context->evaluate($this->separator, parameters: $parameters))) {
            $state = explode($separator, $state);
        }

        if (blank($state)) {
            $state = $context->evaluate($this->defaultState, parameters: $parameters);
        }

        $labels = $state !== null && $this->attributeCase !== null && $this->formatStateUsing === null
            ? $this->optionLabels($context->evaluate($this->attributeCase->getAttribute()->getOptions($record), parameters: $parameters))
            : [];

        if ($state instanceof Traversable) {
            $state = iterator_to_array($state, preserve_keys: false);
        }

        if (! is_array($state)) {
            return $this->stringify($this->formatItem($context, $parameters, $state, $labels));
        }

        if ($context->evaluateBoolean($this->isDistinctList, parameters: $parameters)) {
            $state = array_values(array_unique($state, SORT_REGULAR));
        }

        $values = array_map(fn (mixed $item): mixed => $this->formatItem($context, $parameters, $item, $labels), $state);

        return $this->isListedAsJson
            ? json_encode($values, JSON_THROW_ON_ERROR)
            : implode(', ', array_map(fn (mixed $value): string => $this->stringify($value) ?? '', $values));
    }

    private function stringify(mixed $value): ?string
    {
        if ($value !== null && ! is_scalar($value)) {
            throw new LogicException('Expected an export value that can be displayed as text.');
        }

        return $value === null ? null : (string) $value;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  array<array-key, string>  $labels
     */
    protected function formatItem(Context $context, array $parameters, mixed $state, array $labels): mixed
    {
        $parameters['state'] = $state;

        if ($this->formatStateUsing !== null) {
            $state = $context->evaluate($this->formatStateUsing, parameters: $parameters);
        } elseif ($this->attributeCase !== null && (is_scalar($state) || $state instanceof UnitEnum)) {
            $state = $labels[self::optionKey($state)] ?? ($state instanceof UnitEnum ? EnumPresentation::label($state) : $state);
        }

        $state = match (true) {
            $state instanceof BackedEnum => $state->value,
            $state instanceof UnitEnum => $state->name,
            $state instanceof DateTimeInterface => $state->format('Y-m-d H:i:s'),
            $state instanceof Stringable => (string) $state,
            default => $state,
        };

        if (blank($state) || ($this->isListedAsJson && is_array($state))) {
            return $state;
        }

        if (! is_scalar($state)) {
            throw new LogicException('Expected an export value that can be displayed as text.');
        }

        if ($limit = $context->evaluate($this->characterLimit, parameters: $parameters)) {
            $state = Str::limit((string) $state, $limit, $context->evaluate($this->characterLimitEnd, parameters: $parameters) ?? '');
        }

        if ($words = $context->evaluate($this->wordLimit, parameters: $parameters)) {
            $state = Str::words((string) $state, $words, $context->evaluate($this->wordLimitEnd, parameters: $parameters) ?? '');
        }

        $prefix = $context->evaluate($this->prefix, parameters: $parameters);
        $suffix = $context->evaluate($this->suffix, parameters: $parameters);

        if (filled($prefix)) {
            $state = $prefix . $state;
        }

        if (filled($suffix)) {
            $state .= $suffix;
        }

        return $state;
    }

    private static function optionKey(string | int | float | bool | UnitEnum $value): string
    {
        return match (true) {
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof UnitEnum => $value->name,
            is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };
    }

    /** @return array<array-key, string> */
    private function optionLabels(mixed $options): array
    {
        if (is_string($options) && enum_exists($options)) {
            $options = $options::cases();
        }

        $labels = [];

        foreach (is_array($options) ? $options : [] as $key => $option) {
            if ($option instanceof SelectOption) {
                if (($group = $option->getOptions()) !== null) {
                    $labels += $this->optionLabels($group);

                    continue;
                }

                $labels[self::optionKey($option->getValue())] = $option->getLabel();
            } elseif ($option instanceof UnitEnum) {
                $labels[self::optionKey($option)] = EnumPresentation::label($option);
            } elseif (is_array($option)) {
                $labels += $this->optionLabels($option);
            } elseif (is_string($option) || $option instanceof Htmlable) {
                $label = Html::content($option);
                $labels[$key] = is_string($label) ? $label : $label['plain'];
            }
        }

        return $labels;
    }
}
