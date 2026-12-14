<?php

namespace Filament\Schema\Components;

use ArrayAccess;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Alignment;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LogicException;
use ReflectionMethod;

abstract class Entry extends Component
{
    protected bool $hasState = false;

    // Keep `Stringable` objects intact until `getState()` can reject them instead of coercing records to JSON.
    /** @var string | int | float | bool | Expression<string | int | float | bool | null> | Closure | null */
    protected mixed $state = null;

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
        if (preg_match('/(?:\A|\.)[\p{Z}\x{0009}-\x{000D}\x{0085}]*(?:\.|\z)/u', $name) !== 0) {
            throw new LogicException('Entry names must not contain blank segments.');
        }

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

    protected function getEntryPath(Context $context): string
    {
        $prefix = $context->getEntryScope()['path'] ?? '';

        return $prefix === '' ? $this->getName() : $prefix . '.' . $this->getName();
    }

    /** @param string | int | float | bool | Expression<string | int | float | bool | null> | Closure | null $state */
    public function state(mixed $state): static
    {
        $this->hasState = true;
        $this->state = $state;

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

    public function getState(Context $context): string | int | float | bool | null
    {
        return $this->resolveState($context)[0];
    }

    /** @return array{string | int | float | bool | null, bool, ?string} */
    protected function resolveState(Context $context): array
    {
        $scope = $context->getEntryScope();
        $statePath = null;

        if ($this->hasState) {
            $state = $this->evaluate($this->state, $context->inside(''));
        } elseif ($scope['fromState'] ?? false) {
            $path = $this->getName();
            $statePath = $context->hasEntryField($path) ? $path : null;
            $state = $statePath === null ? null : $context->getExpressionValue($statePath);
            $state = is_scalar($state) ? $state : null;
        } else {
            $state = $context->getSubject();

            // Native array keys distinguish canonical list indices from literal map keys such as `01`.
            foreach (explode('.', $this->getEntryPath($context)) as $segment) {
                $state = (is_array($state) || $state instanceof ArrayAccess) && Arr::exists($state, $segment)
                    ? $state[$segment]
                    : ($state->{$segment} ?? null);
            }
        }

        $state = static::normalizeState($state);

        return [
            $state ?? static::normalizeState($this->evaluate($this->default, $context->inside(''))),
            $state === null,
            $statePath,
        ];
    }

    protected static function normalizeState(mixed $state): string | int | float | bool | null
    {
        if (($state !== null && ! is_scalar($state)) || (is_float($state) && ! is_finite($state))) {
            throw new LogicException('An entry value must be a string, finite number, boolean or null.');
        }

        return is_string($state) && static::isBlank($state) ? null : $state;
    }

    protected static function browserState(string | int | float | bool | null $state): string | int | float | bool | null
    {
        return is_int($state) && abs($state) > 9_007_199_254_740_991 ? (string) $state : $state;
    }

    protected static function isBlank(string $value): bool
    {
        return ! preg_match('/[^\p{Z}\x{0009}-\x{000D}\x{0085}]/u', $value);
    }

    /** @return array<string, mixed> | null */
    protected function getStateExpression(Context $context, bool $usesDefault, ?string $statePath): ?array
    {
        if ($this->default instanceof Closure) {
            return null;
        }

        $scalar = static fn (mixed $state): string | int | float | bool | null => static::browserState(static::normalizeState($state));
        $source = match (true) {
            $this->state instanceof Expression => $this->state->mapResults($scalar),
            $statePath !== null => Expression::state($statePath),
            $usesDefault && $this->default instanceof Expression => Expression::value(null),
            default => null,
        };

        if ($source === null) {
            return null;
        }

        $fallback = $this->default instanceof Expression ? $this->default->mapResults($scalar) : Expression::value($scalar($this->default));

        return ['entryState' => [$source->toArray($context->getContainer()), $fallback->toArray($context->getContainer())]];
    }

    public function getProps(Context $context): array
    {
        // A browser rule can't reproduce a custom `getState()` projection.
        if ((new ReflectionMethod($this, 'getState'))->getDeclaringClass()->name === self::class) {
            [$state, $usesDefault, $statePath] = $this->resolveState($context);
            $context->setEntryStateExpression($this->getStateExpression($context, $usesDefault, $statePath));
        } else {
            $state = $this->getState($context);
            $context->setEntryStateExpression(null);
        }

        $parameters = ['state' => $state];
        $label = $this->label instanceof Expression ? $this->label->orIfBlank($this->defaultLabel) : $this->label;
        $label = $context->prop('label', $label, $this, $parameters);
        $alignment = $context->prop('alignment', $this->alignment, $this, $parameters);
        $alignment = $alignment instanceof Alignment ? $alignment->value : $alignment;

        if (Alignment::tryFrom($alignment) === null) {
            throw new LogicException('An entry alignment must be start, center or end.');
        }

        return [
            'label' => is_string($label) && ! static::isBlank($label) ? $label : $this->defaultLabel,
            'state' => static::browserState($state),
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
