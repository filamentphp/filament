<?php

namespace Filament\Schema\Components;

use ArrayAccess;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Alignment;
use Filament\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LogicException;
use ReflectionMethod;

abstract class Entry extends Component
{
    protected bool $hasValue = false;

    // Keep `Stringable` objects intact until `getValue()` can reject them instead of coercing records to JSON.
    /** @var string | int | float | bool | Expression<string | int | float | bool | null> | Closure | null */
    protected mixed $value = null;

    /** @var string | int | float | bool | Expression<string | int | float | bool | null> | Closure | null */
    protected mixed $default = null;

    protected string $defaultLabel;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $label = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $placeholder = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isLabelHidden = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $isLabelInline = null;

    /** @var Alignment | Expression<Alignment | string> | Closure(mixed ...): (Alignment | string) */
    protected Alignment | Expression | Closure $alignment = Alignment::Start;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $tooltip = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $url = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $shouldOpenUrlInNewTab = false;

    public function __construct(protected string $name)
    {
        Schema::validateEntryPath($name);
        $this->defaultLabel = Str::ucfirst(str_replace(['-', '_'], ' ', Str::kebab(Str::afterLast($name, '.'))));

        if (static::isBlank($this->defaultLabel)) {
            throw new LogicException('An entry name must generate a nonblank label.');
        }
    }

    public static function make(string $name): static
    {
        return app(static::class, ['name' => $name]);
    }

    public function getName(): string
    {
        return $this->name;
    }

    protected function getDataPath(Context $context): string
    {
        $prefix = $context->getEntryScope()['path'] ?? '';

        return $prefix === '' ? $this->getName() : $prefix . '.' . $this->getName();
    }

    /** @param string | int | float | bool | Expression<string | int | float | bool | null> | Closure | null $value */
    public function value(mixed $value): static
    {
        $this->hasValue = true;
        $this->value = $value;

        return $this;
    }

    /** @param string | int | float | bool | Expression<string | int | float | bool | null> | Closure | null $value */
    public function default(mixed $value): static
    {
        $this->default = $value;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $label */
    public function label(string | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $placeholder */
    public function placeholder(string | Expression | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function hiddenLabel(bool | Expression | Closure $condition = true): static
    {
        $this->isLabelHidden = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure | null $condition */
    public function inlineLabel(bool | Expression | Closure | null $condition = true): static
    {
        $this->isLabelInline = $condition;

        return $this;
    }

    /** @param Alignment | Expression<Alignment | string> | Closure $alignment */
    public function alignment(Alignment | Expression | Closure $alignment): static
    {
        $this->alignment = $alignment;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $tooltip */
    public function tooltip(string | Expression | Closure | null $tooltip): static
    {
        $this->tooltip = $tooltip;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $url */
    public function url(string | Expression | Closure | null $url): static
    {
        $this->url = $url;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function openUrlInNewTab(bool | Expression | Closure $condition = true): static
    {
        $this->shouldOpenUrlInNewTab = $condition;

        return $this;
    }

    public function getValue(Context $context): string | int | float | bool | null
    {
        return $this->resolveValue($context)[0];
    }

    /** @return array{string | int | float | bool | null, bool, ?string} */
    protected function resolveValue(Context $context): array
    {
        $scope = $context->getEntryScope();
        $statePath = null;

        if ($this->hasValue) {
            $value = $this->evaluate($this->value, $context->inside(''));
        } elseif ($scope['fromState'] ?? false) {
            $path = $this->getDataPath($context);
            $statePath = $context->hasEntryField($path) ? $path : null;
            $value = $statePath === null ? null : $context->getExpressionValue($statePath);
            $value = is_scalar($value) ? $value : null;
        } else {
            $value = $scope['data'] ?? $context->getSubject();

            // Native array keys distinguish canonical list indices from literal map keys such as `01`.
            foreach (explode('.', $this->getDataPath($context)) as $segment) {
                $value = (is_array($value) || $value instanceof ArrayAccess) && Arr::exists($value, $segment)
                    ? $value[$segment]
                    : ($value->{$segment} ?? null);
            }
        }

        $value = static::normalizeValue($value);

        return [
            $value ?? static::normalizeValue($this->evaluate($this->default, $context->inside(''))),
            $value === null,
            $statePath,
        ];
    }

    protected static function normalizeValue(mixed $value): string | int | float | bool | null
    {
        if (($value !== null && ! is_scalar($value)) || (is_float($value) && ! is_finite($value))) {
            throw new LogicException('An entry value must be a string, finite number, boolean or null.');
        }

        return is_string($value) && static::isBlank($value) ? null : $value;
    }

    protected static function browserValue(string | int | float | bool | null $value): string | int | float | bool | null
    {
        return is_int($value) && abs($value) > 9_007_199_254_740_991 ? (string) $value : $value;
    }

    protected static function isBlank(string $value): bool
    {
        return ! preg_match('/[^\p{Z}\x{0009}-\x{000D}\x{0085}]/u', $value);
    }

    /** @return array<string, mixed> | null */
    protected function getValueExpression(Context $context, bool $usesDefault, ?string $statePath): ?array
    {
        if ($this->default instanceof Closure) {
            return null;
        }

        $scalar = static fn (mixed $value): string | int | float | bool | null => static::browserValue(static::normalizeValue($value));
        $source = match (true) {
            $this->value instanceof Expression => $this->value->mapResults($scalar),
            $statePath !== null => Expression::state($statePath),
            $usesDefault && $this->default instanceof Expression => Expression::value(null),
            default => null,
        };

        if ($source === null) {
            return null;
        }

        $fallback = $this->default instanceof Expression ? $this->default->mapResults($scalar) : Expression::value($scalar($this->default));

        return ['entryValue' => [$source->toArray($context->getContainer()), $fallback->toArray($context->getContainer())]];
    }

    public function getProps(Context $context): array
    {
        // A browser rule can't reproduce a custom `getValue()` projection.
        if ((new ReflectionMethod($this, 'getValue'))->getDeclaringClass()->name === self::class) {
            [$value, $usesDefault, $statePath] = $this->resolveValue($context);
            $context->setEntryValueExpression($this->getValueExpression($context, $usesDefault, $statePath));
        } else {
            $value = $this->getValue($context);
            $context->setEntryValueExpression(null);
        }

        $parameters = ['value' => $value];
        $label = $this->label instanceof Expression ? $this->label->orIfBlank($this->defaultLabel) : $this->label;
        $label = $context->prop('label', $label, $this, $parameters);
        $alignment = $context->prop('alignment', $this->alignment, $this, $parameters);
        $alignment = $alignment instanceof Alignment ? $alignment->value : $alignment;

        if (Alignment::tryFrom($alignment) === null) {
            throw new LogicException('An entry alignment must be start, center or end.');
        }

        return [
            'label' => is_string($label) && ! static::isBlank($label) ? $label : $this->defaultLabel,
            'value' => static::browserValue($value),
            'placeholder' => $this->evaluateText($this->placeholder, $context, 'placeholder', $parameters),
            'hiddenLabel' => $this->evaluateBoolean($this->isLabelHidden, $context, 'hiddenLabel', $parameters),
            'inlineLabel' => $this->evaluateBoolean($this->isLabelInline ?? $context->getEntryScope()['inlineLabel'] ?? false, $context, 'inlineLabel', $parameters),
            'alignment' => $alignment,
            'tooltip' => $this->evaluateText($this->tooltip, $context, 'tooltip', $parameters),
            'url' => $this->evaluateText($this->url, $context, 'url', $parameters),
            'openUrlInNewTab' => $this->evaluateBoolean($this->shouldOpenUrlInNewTab, $context, 'openUrlInNewTab', $parameters),
        ];
    }

    /**
     * @param  string | Expression<string | null> | Closure(mixed ...): (string | null) | null  $setting
     * @param  array<string, mixed>  $parameters
     */
    protected function evaluateText(string | Expression | Closure | null $setting, Context $context, string $name, array $parameters): ?string
    {
        $text = $context->prop($name, $setting, $this, $parameters);

        return $text === '' ? null : $text;
    }
}
