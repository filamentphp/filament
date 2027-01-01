<?php

namespace Filament\Schemas\Components;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Concerns\CanFormatNumbers;
use Filament\Context;
use Filament\Expression;
use Filament\Html;
use Filament\IconPosition;
use Filament\Localization;
use Filament\Schemas\Concerns\HasIcon;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;
use Stringable;

class Stat extends Component
{
    use CanFormatNumbers;
    use HasIcon;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected ?Closure $formatStateUsing = null;

    protected string | Closure | null $prefix = null;

    protected string | Closure | null $suffix = null;

    /** @var string | Htmlable | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Closure | null $placeholder = null;

    /** @var string | Htmlable | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Closure | null $description = null;

    /** @var string | BackedEnum | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Closure | null $descriptionIcon = null;

    /** @var IconPosition | string | Closure(mixed ...): (IconPosition | string | null) | null */
    protected IconPosition | string | Closure | null $descriptionIconPosition = null;

    /** @var string | BackedEnum | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Closure | null $color = null;

    /** @var string | BackedEnum | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Closure | null $descriptionColor = null;

    /** @var string | BackedEnum | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Closure | null $chartColor = null;

    /** @var array<array-key, mixed> | Closure(mixed ...): mixed | null */
    protected array | Closure | null $chart = null;

    protected string | Closure | null $url = null;

    protected bool | Closure $shouldOpenUrlInNewTab = false;

    /**
     * @param  string | Htmlable | Closure(mixed ...): (string | Htmlable)  $label
     */
    public function __construct(
        protected string | Htmlable | Closure $label,
        /** @var string | int | float | bool | Htmlable | Stringable | Closure(mixed ...): (string | int | float | bool | Htmlable | Stringable | null) | null */
        protected string | int | float | bool | Htmlable | Stringable | Closure | null $value,
    ) {}

    /**
     * @param  string | Htmlable | Closure(mixed ...): (string | Htmlable)  $label
     */
    public static function make(string | Htmlable | Closure $label, string | int | float | bool | Htmlable | Stringable | Closure | null $value): static
    {
        return app(static::class, ['label' => $label, 'value' => $value]);
    }

    /** @param string | Htmlable | Closure(mixed ...): (string | Htmlable) $label */
    public function label(string | Htmlable | Closure $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function value(string | int | float | bool | Htmlable | Stringable | Closure | null $value): static
    {
        $this->value = $value;

        return $this;
    }

    /** Formats a value that isn't blank or `Htmlable`, before the prefix and suffix are added. A blank result shows the placeholder. */
    public function formatStateUsing(?Closure $callback): static
    {
        $this->formatStateUsing = $callback;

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

    public function placeholder(string | Htmlable | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function description(string | Htmlable | Closure | null $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function descriptionIcon(string | BackedEnum | Closure | null $icon, IconPosition | string | Closure | null $position = null): static
    {
        $this->descriptionIcon = $icon;
        $this->descriptionIconPosition = $position;

        return $this;
    }

    public function color(string | BackedEnum | Closure | null $color): static
    {
        $this->color = $color;

        return $this;
    }

    public function descriptionColor(string | BackedEnum | Closure | null $color): static
    {
        $this->descriptionColor = $color;

        return $this;
    }

    public function chartColor(string | BackedEnum | Closure | null $color): static
    {
        $this->chartColor = $color;

        return $this;
    }

    /** @param array<array-key, int | float | numeric-string | null> | Arrayable<array-key, int | float | numeric-string | null> | Closure | null $chart */
    public function chart(array | Arrayable | Closure | null $chart): static
    {
        $this->chart = $chart instanceof Arrayable ? $chart->toArray() : $chart;

        return $this;
    }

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

    public function getType(): string
    {
        return 'stat';
    }

    public function getKey(): ?string
    {
        return parent::getKey() ?? $this->inferKeyFromHeading($this->label, 'stat', isDynamic: $this->value instanceof Closure || $this->chart instanceof Closure || $this->description instanceof Closure);
    }

    public function validate(): void
    {
        if ($this->needsKey() && blank($this->getKey())) {
            throw new LogicException('Give this stat a key() or a fixed label.');
        }

        if ($this->icon instanceof Expression) {
            throw new LogicException('A stat icon cannot be an expression.');
        }
    }

    public function getProps(Context $context): array
    {
        $label = $context->prop('label', $this->label, $this);
        $value = $this->resolveValue($context);
        $chart = $this->resolveChart($context);
        $color = $this->resolveColor($this->color, $context, 'color');
        $description = $context->prop('description', $this->description, $this);
        $placeholder = $context->prop('placeholder', $this->placeholder, $this);
        $descriptionIconPosition = IconPosition::resolve($this->descriptionIconPosition, $context, 'descriptionIconPosition', $this);

        if (blank($description) && ($chart !== null)) {
            $description = $this->describeTrend($chart['values']);
        }

        return [
            'label' => Html::content($label),
            ...$value,
            'placeholder' => Html::content(blank($placeholder) ? Localization::get('filament-widgets::stats-overview.stat.placeholder') : $placeholder),
            ...$this->getIconProps($context, $this),
            'description' => blank($description) ? null : Html::content($description),
            'descriptionIcon' => $this->resolveIcon($this->descriptionIcon, $context, 'descriptionIcon'),
            'descriptionIconPosition' => $descriptionIconPosition ?? IconPosition::After->value,
            'descriptionColor' => $this->resolveColor($this->descriptionColor, $context, 'descriptionColor') ?? $color,
            'chart' => $chart,
            'chartColor' => $this->resolveColor($this->chartColor, $context, 'chartColor') ?? $color,
            'url' => $this->resolveString($this->url, $context, 'url'),
            'openUrlInNewTab' => $this->evaluateBoolean($this->shouldOpenUrlInNewTab, $context, 'openUrlInNewTab'),
        ];
    }

    /** @return array{value: string | array{html: string, plain: string} | null, prefix: ?string, suffix: ?string} */
    protected function resolveValue(Context $context): array
    {
        $value = $context->prop('value', $this->value, $this);
        $blank = ['value' => null, 'prefix' => null, 'suffix' => null];

        if (blank($value)) {
            return $blank;
        }

        $parameters = ['state' => $value];

        if (($this->formatStateUsing !== null) && (! $value instanceof Htmlable)) {
            $value = $this->evaluate($this->formatStateUsing, $context->inside(''), $parameters);

            if (blank($value)) {
                return $blank;
            }
        }

        $value = match (true) {
            $value instanceof Htmlable => Html::content($value),
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) || $value instanceof Stringable => (string) $value,
            default => throw new LogicException('A stat value must be a string, number, boolean, Htmlable or null.'),
        };

        return [
            'value' => $value,
            'prefix' => $this->resolveString($this->prefix, $context, 'prefix', $parameters),
            'suffix' => $this->resolveString($this->suffix, $context, 'suffix', $parameters),
        ];
    }

    /** @return array{values: list<int | float | null>, labels: list<string> | null} | null */
    protected function resolveChart(Context $context): ?array
    {
        $chart = $context->prop('chart', $this->chart, $this);

        if ($chart instanceof Arrayable) {
            $chart = $chart->toArray();
        }

        if (($chart === null) || ($chart === [])) {
            return null;
        }

        if (! is_array($chart)) {
            throw new LogicException('A stat chart must be an array of finite numbers, numeric strings or null.');
        }

        $chart = array_map(static function (mixed $point): int | float | null {
            if (is_numeric($point)) {
                $point += 0;
            }

            if (($point !== null) && ((! is_int($point) && ! is_float($point)) || ! is_finite($point))) {
                throw new LogicException('A stat chart must be an array of finite numbers, numeric strings or null.');
            }

            return $point;
        }, $chart);

        return [
            'values' => array_values($chart),
            'labels' => array_is_list($chart) ? null : array_map(strval(...), array_keys($chart)),
        ];
    }

    /** @param list<int | float | null> $values */
    protected function describeTrend(array $values): ?string
    {
        $points = array_values(array_filter($values, static fn (int | float | null $value): bool => $value !== null));

        if (count($points) < 2) {
            return null;
        }

        $change = $points[array_key_last($points)] <=> $points[0];

        return Localization::get('filament-widgets::stats-overview.stat.trend.' . match ($change) {
            1 => 'up',
            -1 => 'down',
            default => 'flat',
        });
    }

    protected function resolveColor(mixed $setting, Context $context, string $prop): ?string
    {
        $color = $context->prop($prop, $setting, $this);

        return $color === null ? null : Color::resolveName($color, 'stat');
    }

    protected function resolveIcon(mixed $setting, Context $context, string $prop): ?string
    {
        $icon = $context->prop($prop, $setting, $this);

        if ($icon instanceof BackedEnum) {
            $icon = $icon->value;
        }

        if (($icon !== null) && ! is_string($icon)) {
            throw new LogicException('An icon must be a string or a string-backed enum.');
        }

        return blank($icon) ? null : $icon;
    }

    /** @param array<string, mixed> $parameters */
    protected function resolveString(mixed $setting, Context $context, string $prop, array $parameters = []): ?string
    {
        $text = $context->prop($prop, $setting, $this, $parameters);

        if (($text !== null) && ! is_string($text)) {
            throw new LogicException("A stat [{$prop}] must be a string or null.");
        }

        return blank($text) ? null : $text;
    }
}
