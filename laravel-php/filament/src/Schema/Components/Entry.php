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

class Entry extends Component
{
    /** @var array<array-key, mixed> | Closure(mixed ...): array<array-key, mixed> | null */
    protected array | Closure | null $data = null;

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

    public function getType(): string
    {
        return 'entry';
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @param array<array-key, mixed> | Closure | null $data */
    public function data(array | Closure | null $data): static
    {
        $this->data = $data;

        return $this;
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
        if ($this->hasValue) {
            $value = $this->evaluate($this->value, $context->inside(''));
        } else {
            $path = $this->getName();

            if ($this->data !== null) {
                $value = $this->evaluate($this->data, $context->inside(''));
            } else {
                $scope = $context->getEntryScope();
                $value = $scope['data'] ?? $context->getSubject();

                if (($scope['path'] ?? '') !== '') {
                    $path = $scope['path'] . '.' . $path;
                }
            }

            // Native array keys distinguish canonical list indices from literal map keys such as `01`.
            foreach (explode('.', $path) as $segment) {
                $value = (is_array($value) || $value instanceof ArrayAccess) && Arr::exists($value, $segment)
                    ? $value[$segment]
                    : ($value->{$segment} ?? null);
            }
        }

        if ($value === null || (is_string($value) && static::isBlank($value))) {
            $value = $this->evaluate($this->default, $context->inside(''));

            if (is_string($value) && static::isBlank($value)) {
                return null;
            }
        }

        if (($value !== null && ! is_scalar($value)) || (is_float($value) && ! is_finite($value))) {
            throw new LogicException('An entry value must be a string, finite number, boolean or null.');
        }

        return $value;
    }

    protected static function isBlank(string $value): bool
    {
        return ! preg_match('/[^\p{Z}\x{0009}-\x{000D}\x{0085}]/u', $value);
    }

    public function getProps(Context $context): array
    {
        $value = $this->getValue($context);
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
            'value' => is_int($value) && abs($value) > 9_007_199_254_740_991 ? (string) $value : $value,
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
