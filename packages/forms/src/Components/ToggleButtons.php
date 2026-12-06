<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Forms\View\FormsIconAlias;
use Filament\Schemas\Components\StateCasts\BooleanStateCast;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\EnumArrayStateCast;
use Filament\Schemas\Components\StateCasts\EnumStateCast;
use Filament\Schemas\Components\StateCasts\OptionArrayStateCast;
use Filament\Schemas\Components\StateCasts\OptionStateCast;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Enums\GridDirection;
use Filament\Support\Enums\IconSize;
use Filament\Support\Enums\Size;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
use Filament\Support\View\Components\ButtonComponent;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Js;

use function Filament\Support\generate_icon_html;

class ToggleButtons extends Field implements Contracts\CanDisableOptions, Contracts\HasNestedRecursiveValidationRules, HasEmbeddedView
{
    use Concerns\CanDisableOptions;
    use Concerns\CanDisableOptionsWhenSelectedInSiblingRepeaterItems;
    use Concerns\CanFixIndistinctState;
    use Concerns\HasColors;
    use Concerns\HasExtraInputAttributes;
    use Concerns\HasGridDirection;
    use Concerns\HasIcons;
    use Concerns\HasNestedRecursiveValidationRules;
    use Concerns\HasOptions;
    use Concerns\HasTooltips;

    public const GROUPED_VIEW = 'filament-forms::components.toggle-buttons.grouped';

    protected bool | Closure $isMultiple = false;

    protected bool | Closure $isInline = false;

    protected bool | Closure $isGrouped = false;

    protected bool | Closure $areButtonLabelsHidden = false;

    protected bool | Closure $isFullWidth = false;

    protected Size | string | Closure | null $size = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prohibited(static fn (ToggleButtons $component): bool => $component->isMultiple() && filled($component->getRawState()) && blank($component->getState()));
    }

    public function size(Size | string | Closure | null $size): static
    {
        $this->size = $size;

        return $this;
    }

    public function getSize(): Size | string
    {
        $size = $this->evaluate($this->size);

        if (! $size instanceof Size) {
            $size = filled($size) ? (Size::tryFrom($size) ?? $size) : Size::Medium;
        }

        return $size;
    }

    public function grouped(bool | Closure $condition = true): static
    {
        $this->isGrouped = $condition;

        return $this;
    }

    public function isGrouped(): bool
    {
        return (bool) $this->evaluate($this->isGrouped);
    }

    public function getPublishedViewOverrideCheckPath(): ?string
    {
        if ($this->isGrouped()) {
            return static::GROUPED_VIEW;
        }

        return 'filament-forms::components.toggle-buttons.index';
    }

    public function toEmbeddedHtml(): string
    {
        if ($this->isGrouped()) {
            return $this->toGroupedEmbeddedHtml();
        }

        $gridDirection = $this->getGridDirection() ?? GridDirection::Column;
        $id = $this->getId();
        $isDisabled = $this->isDisabled();
        $isInline = $this->isInline();
        $isMultiple = $this->isMultiple();
        $isRequired = $this->isRequired();
        $isToggleButton = (! $isMultiple) && (! $isRequired);
        $statePath = $this->getStatePath();
        $state = $this->getRawState();
        $state = is_scalar($state) ? (string) $state : null;
        $areButtonLabelsHidden = $this->areButtonLabelsHidden();
        $size = $this->getSize();
        $iconSize = match ($size) {
            Size::ExtraSmall, Size::Small => IconSize::Small,
            default => null,
        };
        $wireModelAttribute = $this->applyStateBindingModifiers('wire:model');
        $extraInputAttributeBag = $this->getExtraInputAttributeBag()
            ->merge([
                'aria-describedby' => $this->getAccessibilityAttributes()['aria-describedby'],
                'aria-invalid' => $isToggleButton ? null : $this->getAccessibilityAttributes()['aria-invalid'],
            ], escape: false)
            ->class(['fi-fo-toggle-buttons-input' => ! $isToggleButton]);
        $isAutofocused = $this->isAutofocused();
        $isFullWidth = $this->isFullWidth();

        $containerAttributes = $this->getExtraAttributeBag();

        if (! $isInline) {
            $containerAttributes = $containerAttributes->grid($this->getColumns(), $gridDirection);
        }

        $containerAttributes = $containerAttributes
            ->merge([
                'aria-describedby' => $this->getAccessibilityAttributes()['aria-describedby'] ?? null,
                'aria-invalid' => (! $isMultiple) && $isRequired ? $this->getAccessibilityAttributes()['aria-invalid'] : null,
                'aria-labelledby' => filled($this->getLabel()) ? e("{$id}-label") : null,
                'aria-required' => (! $isMultiple) && $isRequired && (! $isDisabled) ? 'true' : null,
                'role' => (! $isMultiple) && $isRequired ? 'radiogroup' : 'group',
                'wire:key' => $this->getLivewireKey() . '.' . ($isToggleButton ? 'buttons' : 'inputs'),
                'x-load' => $isToggleButton ? '' : null,
                'x-load-src' => $isToggleButton ? e(FilamentAsset::getAlpineComponentSrc('toggle-buttons', 'filament/forms')) : null,
                'x-data' => ! $isToggleButton ? null : e('toggleButtonsFormComponent({
                    stateBindingModifiers: ' . Js::from($this->getStateBindingModifiers()) . ',
                    state: $wire.$entangle(' . Js::from($statePath) . ', false),
                })'),
            ], escape: false)
            ->class([
                'fi-fo-toggle-buttons',
                'fi-inline' => $isInline,
                'fi-width-full' => $isFullWidth,
            ]);

        $first = true;

        ob_start(); ?>

        <div <?= $containerAttributes->toHtml() ?>>
            <?php if ($isToggleButton) { ?>
                <input type="checkbox" hidden x-ref="submissionLock" />
            <?php } ?>
            <?php foreach ($this->getOptions() as $value => $label) { ?>
                <?php
                    $inputId = "{$id}-{$value}";
                $shouldOptionBeDisabled = $isDisabled || $this->isOptionDisabled($value, $label);
                $color = $this->getColor($value) ?? 'primary';
                $icon = $this->getIcon($value);
                $tooltip = $this->getTooltip($value);

                $buttonAttributes = (new FilamentComponentAttributeBag)
                    ->merge($isToggleButton ? $extraInputAttributeBag->getAttributes() : [], escape: false)
                    ->merge([
                        'aria-disabled' => $shouldOptionBeDisabled ? 'true' : null,
                        'aria-label' => $areButtonLabelsHidden ? e(trim(strip_tags((string) $label))) : null,
                        'disabled' => $shouldOptionBeDisabled && blank($tooltip),
                        'for' => $isToggleButton ? null : e($inputId),
                    ], escape: false)
                    ->class([
                        'fi-btn',
                        ($size instanceof Size) ? "fi-size-{$size->value}" : e($size),
                        'fi-disabled' => $shouldOptionBeDisabled,
                    ])
                    ->color(ButtonComponent::class, $color);
                ?>

                <div class="fi-fo-toggle-buttons-btn-ctn">
                    <?php if (! $isToggleButton) { ?>
                    <input
                        <?php if ($first && $isAutofocused) { ?> autofocus <?php } ?>
                        <?php if ($shouldOptionBeDisabled) { ?> disabled <?php } ?>
                        <?php if ($areButtonLabelsHidden) { ?> aria-label="<?= e(trim(strip_tags((string) $label))) ?>" <?php } ?>
                        id="<?= e($inputId) ?>"
                        <?php if (! $isMultiple) { ?> name="<?= e($id) ?>" <?php } ?>
                        type="<?= $isMultiple ? 'checkbox' : 'radio' ?>"
                        value="<?= e($value) ?>"
                        <?= $wireModelAttribute ?>="<?= e($statePath) ?>"
                        <?= $extraInputAttributeBag->merge(['required' => (! $isMultiple) && $isRequired && (! $shouldOptionBeDisabled)], escape: false)->toHtml() ?>
                    />
                    <?php } ?>

                    <<?= $isToggleButton ? 'button' : 'label' ?>
                        <?php if ($isToggleButton) { ?>
                            type="button"
                            id="<?= e($inputId) ?>"
                            <?php if ($first && $isAutofocused) { ?> autofocus <?php } ?>
                            aria-pressed="<?= $state === (string) $value ? 'true' : 'false' ?>"
                            x-bind:aria-pressed="isSelected(<?= e(Js::from((string) $value)) ?>) ? 'true' : 'false'"
                            x-bind:disabled="submissionLocked || <?= Js::from($shouldOptionBeDisabled && blank($tooltip)) ?>"
                            x-on:blur="blur()"
                            <?php if (! $shouldOptionBeDisabled) { ?>
                                x-on:click="select(<?= e(Js::from((string) $value)) ?>)"
                            <?php } ?>
                        <?php } ?>
                        <?php if (filled($tooltip)) { ?>
                            x-tooltip="{ content: <?= Js::from($tooltip) ?>, theme: $store.theme, allowHTML: <?= Js::from($tooltip instanceof Htmlable) ?> }"
                        <?php } ?>
                        <?= $buttonAttributes->toHtml() ?>
                    >
                        <?php if (filled($icon)) { ?>
                            <?= generate_icon_html($icon, size: $iconSize)?->toHtml() ?>
                        <?php } ?>

                        <?php if (! $areButtonLabelsHidden) { ?>
                            <?= e($label) ?>
                        <?php } ?>
                    </<?= $isToggleButton ? 'button' : 'label' ?>>
                </div>
                <?php $first = false; ?>
            <?php } ?>
        </div>

        <?php return $this->wrapEmbeddedHtml(ob_get_clean(), extraWrapperAttributes: ['class' => 'fi-fo-toggle-buttons-wrp', 'tabindex' => '-1'], labelTag: 'div');
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function toGroupedEmbeddedHtml(): string
    {
        $id = $this->getId();
        $isDisabled = $this->isDisabled();
        $isMultiple = $this->isMultiple();
        $isRequired = $this->isRequired();
        $isToggleButton = (! $isMultiple) && (! $isRequired);
        $statePath = $this->getStatePath();
        $state = $this->getRawState();
        $state = is_scalar($state) ? (string) $state : null;
        $areButtonLabelsHidden = $this->areButtonLabelsHidden();
        $size = $this->getSize();
        $iconSize = match ($size) {
            Size::ExtraSmall, Size::Small => IconSize::Small,
            default => null,
        };
        $wireModelAttribute = $this->applyStateBindingModifiers('wire:model');
        $extraInputAttributeBag = $this->getExtraInputAttributeBag()
            ->merge([
                'aria-describedby' => $this->getAccessibilityAttributes()['aria-describedby'],
                'aria-invalid' => $isToggleButton ? null : $this->getAccessibilityAttributes()['aria-invalid'],
            ], escape: false)
            ->class(['fi-fo-toggle-buttons-input' => ! $isToggleButton]);
        $isFullWidth = $this->isFullWidth();
        $isAutofocused = $this->isAutofocused();

        $containerAttributes = $this->getExtraAttributeBag()
            ->merge([
                'aria-describedby' => $this->getAccessibilityAttributes()['aria-describedby'] ?? null,
                'aria-invalid' => (! $isMultiple) && $isRequired ? $this->getAccessibilityAttributes()['aria-invalid'] : null,
                'aria-labelledby' => filled($this->getLabel()) ? e("{$id}-label") : null,
                'aria-required' => (! $isMultiple) && $isRequired && (! $isDisabled) ? 'true' : null,
                'role' => (! $isMultiple) && $isRequired ? 'radiogroup' : 'group',
                'wire:key' => $this->getLivewireKey() . '.' . ($isToggleButton ? 'buttons' : 'inputs'),
                'x-load' => $isToggleButton ? '' : null,
                'x-load-src' => $isToggleButton ? e(FilamentAsset::getAlpineComponentSrc('toggle-buttons', 'filament/forms')) : null,
                'x-data' => ! $isToggleButton ? null : e('toggleButtonsFormComponent({
                    stateBindingModifiers: ' . Js::from($this->getStateBindingModifiers()) . ',
                    state: $wire.$entangle(' . Js::from($statePath) . ', false),
                })'),
            ], escape: false)
            ->class([
                'fi-fo-toggle-buttons',
                'fi-btn-group',
                'fi-width-full' => $isFullWidth,
            ]);

        $first = true;

        ob_start(); ?>

        <div <?= $containerAttributes->toHtml() ?>>
            <?php if ($isToggleButton) { ?>
                <input type="checkbox" hidden x-ref="submissionLock" />
            <?php } ?>
            <?php foreach ($this->getOptions() as $value => $label) { ?>
                <?php
                    $inputId = "{$id}-{$value}";
                $shouldOptionBeDisabled = $isDisabled || $this->isOptionDisabled($value, $label);
                $color = $this->getColor($value) ?? 'primary';
                $icon = $this->getIcon($value);
                $tooltip = $this->getTooltip($value);

                $buttonAttributes = (new FilamentComponentAttributeBag)
                    ->merge($isToggleButton ? $extraInputAttributeBag->getAttributes() : [], escape: false)
                    ->merge([
                        'aria-disabled' => $shouldOptionBeDisabled ? 'true' : null,
                        'aria-label' => $areButtonLabelsHidden ? e(trim(strip_tags((string) $label))) : null,
                        'disabled' => $shouldOptionBeDisabled && blank($tooltip),
                        'for' => $isToggleButton ? null : e($inputId),
                    ], escape: false)
                    ->class([
                        'fi-btn',
                        'fi-btn-group-btn',
                        ($size instanceof Size) ? "fi-size-{$size->value}" : e($size),
                        'fi-disabled' => $shouldOptionBeDisabled,
                    ])
                    ->color(ButtonComponent::class, $color);
                ?>

                <?php if (! $isToggleButton) { ?>
                <input
                    <?php if ((! $isMultiple) && $first && $isAutofocused) { ?> autofocus <?php } ?>
                    <?php if ($shouldOptionBeDisabled) { ?> disabled <?php } ?>
                    <?php if ($areButtonLabelsHidden) { ?> aria-label="<?= e(trim(strip_tags((string) $label))) ?>" <?php } ?>
                    id="<?= e($inputId) ?>"
                    <?php if (! $isMultiple) { ?> name="<?= e($id) ?>" <?php } ?>
                    type="<?= $isMultiple ? 'checkbox' : 'radio' ?>"
                    value="<?= e($value) ?>"
                    <?= $wireModelAttribute ?>="<?= e($statePath) ?>"
                    <?= $extraInputAttributeBag->merge(['required' => (! $isMultiple) && $isRequired && (! $shouldOptionBeDisabled)], escape: false)->toHtml() ?>
                />
                <?php } ?>

                <<?= $isToggleButton ? 'button' : 'label' ?>
                    <?php if ($isToggleButton) { ?>
                        type="button"
                        id="<?= e($inputId) ?>"
                        <?php if ($first && $isAutofocused) { ?> autofocus <?php } ?>
                        aria-pressed="<?= $state === (string) $value ? 'true' : 'false' ?>"
                        x-bind:aria-pressed="isSelected(<?= e(Js::from((string) $value)) ?>) ? 'true' : 'false'"
                        x-bind:disabled="submissionLocked || <?= Js::from($shouldOptionBeDisabled && blank($tooltip)) ?>"
                        x-on:blur="blur()"
                        <?php if (! $shouldOptionBeDisabled) { ?>
                            x-on:click="select(<?= e(Js::from((string) $value)) ?>)"
                        <?php } ?>
                    <?php } ?>
                    <?php if (filled($tooltip)) { ?>
                        x-tooltip="{ content: <?= Js::from($tooltip) ?>, theme: $store.theme, allowHTML: <?= Js::from($tooltip instanceof Htmlable) ?> }"
                    <?php } ?>
                    <?= $buttonAttributes->toHtml() ?>
                >
                    <?php if (filled($icon)) { ?>
                        <?= generate_icon_html($icon, size: $iconSize)?->toHtml() ?>
                    <?php } ?>

                    <?php if (! $areButtonLabelsHidden) { ?>
                        <?= e($label) ?>
                    <?php } ?>
                </<?= $isToggleButton ? 'button' : 'label' ?>>
                <?php $first = false; ?>
            <?php } ?>
        </div>

        <?php return $this->wrapEmbeddedHtml(ob_get_clean(), extraWrapperAttributes: ['class' => 'fi-fo-toggle-buttons-wrp', 'tabindex' => '-1'], labelTag: 'div');
    }

    public function boolean(?string $trueLabel = null, ?string $falseLabel = null): static
    {
        $this->options([
            1 => $trueLabel ?? __('filament-forms::components.toggle_buttons.boolean.true'),
            0 => $falseLabel ?? __('filament-forms::components.toggle_buttons.boolean.false'),
        ]);

        $this->colors([
            1 => 'success',
            0 => 'danger',
        ]);

        $this->icons([
            1 => FilamentIcon::resolve(FormsIconAlias::COMPONENTS_TOGGLE_BUTTONS_BOOLEAN_TRUE) ?? Heroicon::Check,
            0 => FilamentIcon::resolve(FormsIconAlias::COMPONENTS_TOGGLE_BUTTONS_BOOLEAN_FALSE) ?? Heroicon::XMark,
        ]);

        $this->stateCast(app(BooleanStateCast::class, ['isStoredAsInteger' => true]));

        return $this;
    }

    public function inline(bool | Closure $condition = true): static
    {
        $this->isInline = $condition;

        return $this;
    }

    public function isInline(): bool
    {
        return (bool) $this->evaluate($this->isInline);
    }

    public function fullWidth(bool | Closure $condition = true): static
    {
        $this->isFullWidth = $condition;

        return $this;
    }

    public function isFullWidth(): bool
    {
        return (bool) $this->evaluate($this->isFullWidth);
    }

    public function hiddenButtonLabels(bool | Closure $condition = true): static
    {
        $this->areButtonLabelsHidden = $condition;

        return $this;
    }

    public function areButtonLabelsHidden(): bool
    {
        return (bool) $this->evaluate($this->areButtonLabelsHidden);
    }

    public function multiple(bool | Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function isMultiple(): bool
    {
        return (bool) $this->evaluate($this->isMultiple);
    }

    public function getRequiredDescription(): ?string
    {
        return ($this->isRequired() && (! $this->isDisabled()))
            ? __('filament-forms::components.toggle_buttons.required_description')
            : null;
    }

    public function getDefaultState(): mixed
    {
        $state = parent::getDefaultState();

        if (is_bool($state)) {
            return $state ? 1 : 0;
        }

        return $state;
    }

    public function getEnumDefaultStateCast(): ?StateCast
    {
        $enum = $this->getEnum();

        if (blank($enum)) {
            return null;
        }

        return app(
            $this->isMultiple() ? EnumArrayStateCast::class : EnumStateCast::class,
            ['enum' => $enum],
        );
    }

    /**
     * @return array<StateCast>
     */
    public function getDefaultStateCasts(): array
    {
        if ($this->hasCustomStateCasts() || filled($this->getEnum())) {
            return parent::getDefaultStateCasts();
        }

        if ($this->isMultiple()) {
            return [app(OptionArrayStateCast::class)];
        }

        return [app(OptionStateCast::class, ['isNullable' => true])];
    }

    /**
     * @return ?array<string>
     */
    public function getInValidationRuleValues(): ?array
    {
        $values = parent::getInValidationRuleValues();

        if ($values !== null) {
            return $values;
        }

        return array_keys($this->getEnabledOptions());
    }

    public function hasInValidationOnMultipleValues(): bool
    {
        return $this->isMultiple();
    }

    public function hasNullableBooleanState(): bool
    {
        return true;
    }
}
