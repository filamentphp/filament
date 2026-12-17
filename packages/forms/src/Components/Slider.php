<?php

namespace Filament\Forms\Components;

use Brick\Math\BigDecimal;
use Closure;
use Filament\Forms\Components\Concerns\HasNestedRecursiveValidationRules;
use Filament\Forms\Components\Concerns\HasStep;
use Filament\Forms\Components\Slider\Enums\Behavior;
use Filament\Forms\Components\Slider\Enums\PipsMode;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\SliderStateCast;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Concerns\HasExtraAlpineAttributes;
use Filament\Support\Enums\VerticalAlignment;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\RawJs;
use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
use Illuminate\Support\Arr;
use Illuminate\Support\Js;
use Illuminate\Validation\Validator;

class Slider extends Field implements Contracts\HasNestedRecursiveValidationRules, HasEmbeddedView
{
    use Concerns\HasLoadingPlaceholder;
    use HasExtraAlpineAttributes;
    use HasNestedRecursiveValidationRules;
    use HasStep;

    protected ?string $publishedViewOverrideCheckPath = 'filament-forms::components.slider';

    protected int | float | Closure $minValue = 0;

    protected int | float | Closure $maxValue = 100;

    protected int | Closure | null $minDifference = null;

    protected int | Closure | null $maxDifference = null;

    /**
     * @var int | array<int> | Closure | null
     */
    protected int | array | Closure | null $rangePadding = null;

    /**
     * @var array<bool> | Closure | null
     */
    protected array | Closure | null $fillTrack = null;

    protected bool | Closure $isVertical = false;

    protected bool | Closure | null $isRtl = null;

    /**
     * @var Behavior | array<Behavior> | Closure | null
     */
    protected Behavior | array | Closure | null $behavior = Behavior::Tap;

    /**
     * @var bool | RawJs | array<bool | RawJs> | Closure
     */
    protected bool | RawJs | array | Closure $tooltips = false;

    protected PipsMode | Closure | null $pipsMode = null;

    protected int | Closure | null $pipsDensity = null;

    protected RawJs | Closure | null $pipsFormatter = null;

    /**
     * @var int | float | array<int | float> | Closure | null
     */
    protected int | float | array | Closure | null $pipsValues = null;

    protected bool | Closure $arePipsStepped = false;

    protected RawJs | Closure | null $pipsFilter = null;

    /**
     * @var array<string, int | float | array<int | float>> | Closure | null
     */
    protected array | Closure | null $nonLinearPoints = null;

    protected int | Closure | null $decimalPlaces = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->default(static fn (Slider $component): float | int => $component->getMinValue());

        $this->required();

        $this->rule('numeric', static fn (Slider $component): bool => ! $component->isMultiple());

        $this->rule(static function (Slider $component): string {
            $value = $component->getMinValueWithPadding();

            return "min:{$value}";
        }, static fn (Slider $component): bool => ! $component->isMultiple());

        $this->rule(static function (Slider $component): string {
            $value = $component->getMaxValueWithPadding();

            return "max:{$value}";
        }, static fn (Slider $component): bool => ! $component->isMultiple());

        $this->rule(static function (Slider $component): string | Closure {
            return $component->getStepValidationRule();
        }, static fn (Slider $component): bool => (! $component->isMultiple()) && filled($component->getStep()));

        $this->rule('array', static fn (Slider $component): bool => $component->isMultiple());

        $this->nestedRecursiveRule('required', static fn (Slider $component): bool => $component->isMultiple());
        $this->nestedRecursiveRule('numeric', static fn (Slider $component): bool => $component->isMultiple());

        $this->nestedRecursiveRule(static function (Slider $component): string {
            $value = $component->getMinValueWithPadding();

            return "min:{$value}";
        }, static fn (Slider $component): bool => $component->isMultiple());

        $this->nestedRecursiveRule(static function (Slider $component): string {
            $value = $component->getMaxValueWithPadding();

            return "max:{$value}";
        }, static fn (Slider $component): bool => $component->isMultiple());

        $this->nestedRecursiveRule(static function (Slider $component): string | Closure {
            return $component->getStepValidationRule();
        }, static fn (Slider $component): bool => $component->isMultiple() && filled($component->getStep()));
    }

    protected function getStepValidationRule(): string | Closure
    {
        $step = $this->getStep();
        $validationRule = ($step === 1) ? 'integer' : 'multiple_of';

        // Nonlinear section steps retain their existing validation policy.
        if (filled($this->getNonLinearPoints()) || (! is_numeric($step)) || ((float) $step <= 0)) {
            return ($validationRule === 'integer') ? 'integer' : "multiple_of:{$step}";
        }

        $step = (float) $step;
        $minValue = $this->getMinValue();
        $maxValue = $this->getMaxValue();
        $decimalPlaces = $this->getDecimalPlaces();

        return function (string $attribute, mixed $value, Closure $fail, Validator $validator) use ($step, $minValue, $maxValue, $decimalPlaces, $validationRule): void {
            if ((! is_numeric($value)) || (! is_finite((float) $value))) {
                return;
            }

            $value = (float) $value;

            // Match the value returned by `SliderStateCast` after validation.
            if ($decimalPlaces !== null) {
                $value = round($value, $decimalPlaces);
            }

            // Decimal arithmetic avoids cancellation and multiplication errors at large magnitudes.
            $remainder = abs(BigDecimal::of(json_encode($value, JSON_THROW_ON_ERROR))
                ->minus(json_encode($minValue, JSON_THROW_ON_ERROR))
                ->remainder(json_encode($step, JSON_THROW_ON_ERROR))
                ->toFloat());
            $tolerance = min($step * 1e-5, PHP_FLOAT_EPSILON * max(abs($value), abs($minValue), $step) * 8);

            $isWithinPaddedBounds = ($value >= ($this->getMinValueWithPadding() - $tolerance)) &&
                ($value <= ($this->getMaxValueWithPadding() + $tolerance));

            // Formatted values represent a rounding interval, not the original point.
            // Include both midpoint outcomes: JS and PHP round binary floats differently.
            if ($decimalPlaces !== null) {
                $tolerance += (10 ** -$decimalPlaces) / 2;
            }

            // The original maximum is selectable even when it is off-step.
            if ($isWithinPaddedBounds && (abs($value - $maxValue) <= $tolerance)) {
                return;
            }

            if ($isWithinPaddedBounds && (min($remainder, abs($step - $remainder)) <= $tolerance)) {
                return;
            }

            // noUiSlider steps in percentage space. Accept its representable result
            // without widening the tolerance to admit unrelated off-step values.
            $range = $maxValue - $minValue;

            if ($isWithinPaddedBounds && is_finite((float) $range) && ($range > 0)) {
                $stepPercentage = ($step * 100) / $range;
                $percentage = (($value - $minValue) * 100) / $range;

                if (is_finite($stepPercentage) && ($stepPercentage > 0) && is_finite($percentage)) {
                    $steppedPercentage = round($percentage / $stepPercentage) * $stepPercentage;

                    if (is_finite($steppedPercentage)) {
                        $steppedValue = ($steppedPercentage >= 100) ? $maxValue : (($steppedPercentage * $range) / 100) + $minValue;

                        if ($decimalPlaces !== null) {
                            $steppedValue = round($steppedValue, $decimalPlaces);
                        }

                        if ($value === (float) $steppedValue) {
                            return;
                        }
                    }
                }
            }

            // Apply field messages to individual handles as well as scalar state.
            if ($message = $this->getValidationMessages()[$validationRule] ?? null) {
                $validator->setCustomMessages(["{$attribute}.{$validationRule}" => $message]);
            }

            // Preserve named failures, custom messages, and replacers.
            $validator->addFailure($attribute, ($validationRule === 'integer') ? 'Integer' : 'MultipleOf', [$step]);
        };
    }

    public function getRequiredValidationRule(): string | Closure
    {
        // A slider always has a value, so a blank value is rejected even when `required(false)` is used.
        return 'required';
    }

    public function range(int | float | Closure $minValue, int | float | Closure $maxValue): static
    {
        $this->minValue($minValue);
        $this->maxValue($maxValue);

        return $this;
    }

    /**
     * @param  array<string, int | float | array<int | float>> | Closure | null  $points
     */
    public function nonLinearPoints(array | Closure | null $points): static
    {
        $this->nonLinearPoints = $points;

        return $this;
    }

    public function minValue(int | float | Closure $minValue): static
    {
        $this->minValue = $minValue;

        return $this;
    }

    public function maxValue(int | float | Closure $maxValue): static
    {
        $this->maxValue = $maxValue;

        return $this;
    }

    public function minDifference(int | Closure | null $minDifference = null): static
    {
        $this->minDifference = $minDifference;

        return $this;
    }

    public function maxDifference(int | Closure | null $difference = null): static
    {
        $this->maxDifference = $difference;

        return $this;
    }

    /**
     * @param  int | array<int> | Closure | null  $padding
     */
    public function rangePadding(int | array | Closure | null $padding = null): static
    {
        $this->rangePadding = $padding;

        return $this;
    }

    /**
     * @param  array<bool> | Closure | null  $fill
     */
    public function fillTrack(array | Closure | null $fill = [true, false]): static
    {
        $this->fillTrack = $fill;

        return $this;
    }

    public function vertical(bool | Closure $condition = true): static
    {
        $this->isVertical = $condition;

        return $this;
    }

    public function rtl(bool | Closure | null $condition = true): static
    {
        $this->isRtl = $condition;

        return $this;
    }

    /**
     * @param  Behavior | array<Behavior> | Closure | null  $behavior
     */
    public function behavior(Behavior | array | Closure | null $behavior = null): static
    {
        $this->behavior = $behavior;

        return $this;
    }

    /**
     * @param  bool | RawJs | array<bool | RawJs> | Closure  $tooltips
     */
    public function tooltips(bool | RawJs | array | Closure $tooltips = true): static
    {
        $this->tooltips = $tooltips;

        return $this;
    }

    public function pips(PipsMode | Closure | null $mode = PipsMode::Range, int | Closure | null $density = null): static
    {
        $this->pipsMode($mode);
        $this->pipsDensity($density);

        return $this;
    }

    public function pipsMode(PipsMode | Closure | null $mode): static
    {
        $this->pipsMode = $mode;

        return $this;
    }

    public function pipsDensity(int | Closure | null $density): static
    {
        $this->pipsDensity = $density;

        return $this;
    }

    public function pipsFormatter(RawJs | Closure | null $formatter): static
    {
        $this->pipsFormatter = $formatter;

        return $this;
    }

    /**
     * @param  int | float | array<int | float> | Closure | null  $values
     */
    public function pipsValues(int | float | array | Closure | null $values): static
    {
        $this->pipsValues = $values;

        return $this;
    }

    public function steppedPips(bool | Closure $condition = true): static
    {
        $this->arePipsStepped = $condition;

        return $this;
    }

    public function pipsFilter(RawJs | Closure | null $filter): static
    {
        $this->pipsFilter = $filter;

        return $this;
    }

    public function getMinValue(): int | float
    {
        return $this->evaluate($this->minValue) ?? 0;
    }

    public function getMaxValue(): int | float
    {
        return $this->evaluate($this->maxValue) ?? 100;
    }

    public function getMinValueWithPadding(): int | float
    {
        $minValue = $this->getMinValue();
        $padding = $this->getRangePadding();

        if (is_numeric($padding)) {
            return $minValue + $padding;
        }

        if (is_array($padding) && is_numeric($padding[0] ?? null)) {
            return $minValue + $padding[0];
        }

        return $minValue;
    }

    public function getMaxValueWithPadding(): int | float
    {
        $maxValue = $this->getMaxValue();
        $padding = $this->getRangePadding();

        if (is_numeric($padding)) {
            return $maxValue - $padding;
        }

        if (is_array($padding) && is_numeric($padding[1] ?? null)) {
            return $maxValue - $padding[1];
        }

        return $maxValue;
    }

    public function getMinDifference(): ?int
    {
        return $this->evaluate($this->minDifference);
    }

    public function getMaxDifference(): ?int
    {
        return $this->evaluate($this->maxDifference);
    }

    /**
     * @return int | array<int> | null
     */
    public function getRangePadding(): int | array | null
    {
        return $this->evaluate($this->rangePadding);
    }

    /**
     * @return ?array<bool>
     */
    public function getFillTrack(): ?array
    {
        return $this->evaluate($this->fillTrack);
    }

    public function isVertical(): bool
    {
        return (bool) $this->evaluate($this->isVertical);
    }

    public function isRtl(): bool
    {
        return (bool) ($this->evaluate($this->isRtl) ?? ($this->isVertical() || (__('filament-panels::layout.direction') === 'rtl')));
    }

    /**
     * @return Behavior | array<Behavior> | null
     */
    public function getBehavior(): Behavior | array | null
    {
        return $this->evaluate($this->behavior);
    }

    public function getBehaviorForJs(): string
    {
        $behaviors = Arr::wrap($this->getBehavior());

        if (blank($behaviors)) {
            return 'none';
        }

        return implode('-', array_map(fn (Behavior $behavior): string => $behavior->value, $behaviors));
    }

    /**
     * @return bool | RawJs | array<bool | RawJs>
     */
    public function getTooltips(): bool | RawJs | array
    {
        return $this->evaluate($this->tooltips);
    }

    /**
     * @return bool | RawJs | array<bool | RawJs>
     */
    public function getTooltipsForJs(): bool | RawJs | array
    {
        return $this->convertRawJsExpressionsToFormatterObjects($this->getTooltips());
    }

    protected function convertRawJsExpressionsToFormatterObjects(mixed $value): mixed
    {
        if ($value instanceof RawJs) {
            return RawJs::make("{ to: (\$value) => {$value} }");
        }

        if (is_array($value)) {
            return RawJs::make('[' . implode(', ', array_map(
                function (mixed $value): string {
                    $value = $this->convertRawJsExpressionsToFormatterObjects($value);

                    if ($value instanceof RawJs) {
                        return $value->toHtml();
                    }

                    return Js::from($value)->toHtml();
                },
                $value,
            )) . ']');
        }

        return $value;
    }

    public function hasTooltips(): bool
    {
        $tooltips = $this->getTooltips();

        if (is_array($tooltips)) {
            foreach ($tooltips as $tooltip) {
                if ($tooltip !== false) {
                    return true;
                }
            }

            return false;
        }

        return $tooltips !== false;
    }

    public function getPipsMode(): ?PipsMode
    {
        return $this->evaluate($this->pipsMode);
    }

    public function getPipsDensity(): ?int
    {
        return $this->evaluate($this->pipsDensity);
    }

    public function getPipsFormatter(): ?RawJs
    {
        return $this->evaluate($this->pipsFormatter);
    }

    public function getPipsFormatterForJs(): ?RawJs
    {
        return $this->convertRawJsExpressionsToFormatterObjects($this->getPipsFormatter());
    }

    /**
     * @return int | float | array<int | float> | null
     */
    public function getPipsValues(): int | float | array | null
    {
        return $this->evaluate($this->pipsValues);
    }

    public function arePipsStepped(): bool
    {
        return (bool) $this->evaluate($this->arePipsStepped);
    }

    public function getPipsFilter(): ?RawJs
    {
        return $this->evaluate($this->pipsFilter);
    }

    public function getPipsFilterForJs(): ?RawJs
    {
        $filter = $this->getPipsFilter();

        if ($filter instanceof RawJs) {
            return RawJs::make("(\$value) => {$filter}");
        }

        return $filter;
    }

    /**
     * @return ?array<string, int | float | array<int | float>>
     */
    public function getNonLinearPoints(): ?array
    {
        return $this->evaluate($this->nonLinearPoints);
    }

    public function decimalPlaces(int | Closure | null $decimalPlaces): static
    {
        $this->decimalPlaces = $decimalPlaces;

        return $this;
    }

    public function getDecimalPlaces(): ?int
    {
        return $this->evaluate($this->decimalPlaces);
    }

    public function toEmbeddedHtml(): string
    {
        $isVertical = $this->isVertical();
        $pipsMode = $this->getPipsMode();
        $livewireKey = $this->getLivewireKey();
        $isDisabled = $this->isDisabled();
        $statePath = $this->getStatePath();

        $id = $this->getId();

        $attributes = (new FilamentComponentAttributeBag)
            ->merge([
                'aria-labelledby' => "{$id}-label",
                'id' => $id,
                'role' => 'group',
            ], escape: false)
            ->merge($this->getExtraAttributes(), escape: false)
            ->merge($this->getExtraAlpineAttributes(), escape: false)
            ->class([
                'fi-fo-slider',
                'fi-async-component-content',
                'fi-fo-slider-has-pips' => $pipsMode,
                'fi-fo-slider-has-tooltips' => $this->hasTooltips(),
                'fi-fo-slider-vertical' => $isVertical,
            ]);
        $accessibilityAttributes = $attributes
            ->merge([
                'aria-describedby' => $this->getAccessibilityAttributes()['aria-describedby'],
                'aria-invalid' => $this->isMultiple() ? null : $this->getAccessibilityAttributes()['aria-invalid'],
            ], escape: false)
            ->only(['aria-describedby', 'aria-invalid']);

        $alpineComponentSrc = FilamentAsset::getAlpineComponentSrc('slider', 'filament/forms');

        ob_start(); ?>

        <div hidden data-field-accessibility <?= $accessibilityAttributes->toHtml() ?>></div>
        <div
            x-bind:inert="isLoading"
            x-bind:aria-hidden="isLoading"
            inert
            aria-hidden="true"
            x-load
            x-load-src="<?= e($alpineComponentSrc) ?>"
            x-data="sliderFormComponent({
                        arePipsStepped: <?= Js::from($this->arePipsStepped()) ?>,
                        behavior: <?= Js::from($this->getBehaviorForJs()) ?>,
                        decimalPlaces: <?= Js::from($this->getDecimalPlaces()) ?>,
                        fillTrack: <?= Js::from($this->getFillTrack()) ?>,
                        isDisabled: <?= Js::from($isDisabled) ?>,
                        isRtl: <?= Js::from($this->isRtl()) ?>,
                        isVertical: <?= Js::from($isVertical) ?>,
                        maxDifference: <?= Js::from($this->getMaxDifference()) ?>,
                        minDifference: <?= Js::from($this->getMinDifference()) ?>,
                        maxValue: <?= Js::from($this->getMaxValue()) ?>,
                        minValue: <?= Js::from($this->getMinValue()) ?>,
                        nonLinearPoints: <?= Js::from($this->getNonLinearPoints()) ?>,
                        pipsDensity: <?= Js::from($this->getPipsDensity()) ?>,
                        pipsFilter: <?= Js::from($this->getPipsFilterForJs()) ?>,
                        pipsFormatter: <?= Js::from($this->getPipsFormatterForJs()) ?>,
                        pipsMode: <?= Js::from($pipsMode) ?>,
                        pipsValues: <?= Js::from($this->getPipsValues()) ?>,
                        rangePadding: <?= Js::from($this->getRangePadding()) ?>,
                        state: $wire.<?= $this->applyStateBindingModifiers("\$entangle('{$statePath}')") ?>,
                        step: <?= Js::from($this->getStep()) ?>,
                        tooltips: <?= Js::from($this->getTooltipsForJs()) ?>,
                    })"
            wire:ignore
            wire:key="<?= e($livewireKey) ?>.<?= substr(md5(serialize([
                $isDisabled,
            ])), 0, 64) ?>"
            <?= $attributes->toHtml() ?>
        ></div>

        <?php return $this->wrapEmbeddedHtml(
            $this->wrapAsyncComponentHtml(
                ob_get_clean(),
                key: $livewireKey . '.' . md5(serialize([$isDisabled])),
            ),
            extraWrapperAttributes: ['class' => 'fi-fo-slider-wrp'],
            inlineLabelVerticalAlignment: VerticalAlignment::Center,
            labelTag: 'div',
        );
    }

    /**
     * @return array<StateCast>
     */
    public function getDefaultStateCasts(): array
    {
        return [
            ...parent::getDefaultStateCasts(),
            app(SliderStateCast::class, ['decimalPlaces' => $this->getDecimalPlaces()]),
        ];
    }

    public function isMultiple(): bool
    {
        return is_array($this->getRawState());
    }
}
