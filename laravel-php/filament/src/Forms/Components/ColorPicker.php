<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Concerns\CanBeReadOnly;
use Filament\Forms\Components\Concerns\HasAffixes;
use Filament\Forms\Components\Concerns\HasPlaceholder;
use Filament\Localization;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use LogicException;

/** A text input with a panel for picking a color, whose state is the color as text in its format, or `null`. */
class ColorPicker extends Field
{
    use CanBeReadOnly;
    use HasAffixes;
    use HasPlaceholder;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected mixed $default = '';

    /** @var string | Closure(mixed ...): string */
    protected string | Closure $format = 'hex';

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasEyeDropper = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCopyable = false;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $copyMessage = null;

    /** @var array<string | int, string> | Arrayable<string | int, string> | null | Closure(mixed ...): (array<string | int, string> | Arrayable<string | int, string> | null) */
    protected array | Arrayable | Closure | null $presetColors = null;

    /** @var View | Htmlable | null | Closure(mixed ...): (View | Htmlable | null) */
    protected View | Htmlable | Closure | null $loadingPlaceholder = null;

    public function getType(): string
    {
        return 'color-picker';
    }

    public function showsConflictValues(Context $context): bool
    {
        return true;
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    /** @param string | Closure $format One of `hex`, `hsl`, `rgb` or `rgba`. */
    public function format(string | Closure $format): static
    {
        $this->format = $format;

        return $this;
    }

    public function hex(): static
    {
        return $this->format('hex');
    }

    public function hsl(): static
    {
        return $this->format('hsl');
    }

    public function rgb(): static
    {
        return $this->format('rgb');
    }

    public function rgba(): static
    {
        return $this->format('rgba');
    }

    public function getFormat(Context $context): string
    {
        $format = $this->evaluate($this->format, $context);

        if (! in_array($format, ['hex', 'hsl', 'rgb', 'rgba'], true)) {
            throw new LogicException("Unsupported color picker format [{$format}].");
        }

        return $format;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function eyeDropper(bool | Expression | Closure $condition = true): static
    {
        $this->hasEyeDropper = $condition;

        return $this;
    }

    public function hasEyeDropper(Context $context): bool
    {
        return $this->evaluateBoolean($this->hasEyeDropper, $context, 'eyeDropper');
    }

    /**
     * @param  bool | Expression<bool> | Closure  $condition
     * @param  string | Expression<string> | Closure | null  $copyMessage
     */
    public function copyable(
        bool | Expression | Closure $condition = true,
        string | Expression | Closure | null $copyMessage = null,
    ): static {
        $this->isCopyable = $condition;
        $this->copyMessage = $copyMessage;

        return $this;
    }

    public function isCopyable(Context $context): bool
    {
        return $this->evaluateBoolean($this->isCopyable, $context, 'copyable');
    }

    public function getCopyMessage(Context $context): string
    {
        return $this->evaluateText($this->copyMessage, $context, 'copyMessage') ?? Localization::get('filament-forms::components.text_input.actions.copy.message');
    }

    /** @param array<string | int, string> | Arrayable<string | int, string> | Closure | null $colors A list of colors, or labels keyed by color. */
    public function presetColors(array | Arrayable | Closure | null $colors): static
    {
        $this->presetColors = $colors;

        return $this;
    }

    /** @return list<array{color: string, label: string}> */
    public function getPresetColors(Context $context): array
    {
        $colors = $this->evaluate($this->presetColors, $context);

        if ($colors instanceof Arrayable) {
            $colors = $colors->toArray();
        }

        $presets = [];

        foreach ($colors ?? [] as $color => $label) {
            $label = (string) $label;
            $presets[] = ['color' => is_int($color) ? $label : $color, 'label' => $label];
        }

        return $presets;
    }

    public function loadingPlaceholder(View | Htmlable | Closure | null $loadingPlaceholder): static
    {
        $this->loadingPlaceholder = $loadingPlaceholder;

        return $this;
    }

    public function getLoadingPlaceholder(Context $context): View | Htmlable | null
    {
        return $this->evaluate($this->loadingPlaceholder, $context);
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return is_scalar($value) && ! is_bool($value) ? (string) $value : $value;
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return $value === '' ? null : $value;
    }

    protected function getTypeRules(Context $context): array
    {
        return ['string'];
    }

    public function getJsonSchema(bool $isRequired): array
    {
        // Empty optional text is submitted as `null`.
        return $isRequired ? ['type' => 'string', 'minLength' => 1] : ['type' => 'string'];
    }

    public function getProps(Context $context): array
    {
        $placeholder = $this->getLoadingPlaceholder($context);

        return [
            ...parent::getProps($context),
            ...($this->hasStateCleanup() ? ['hasStateCleanup' => true] : []),
            ...$this->getAffixProps($context),
            'format' => $this->getFormat($context),
            'placeholder' => $this->getPlaceholder($context),
            'readOnly' => $this->isReadOnly($context),
            'presetColors' => $this->getPresetColors($context),
            'eyeDropper' => $this->hasEyeDropper($context),
            'copyable' => $this->isCopyable($context),
            'copyMessage' => $this->getCopyMessage($context),
            'loadingPlaceholder' => $placeholder instanceof View ? $placeholder->render() : $placeholder?->toHtml(),
        ];
    }
}
