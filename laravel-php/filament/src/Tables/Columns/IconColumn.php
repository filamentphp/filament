<?php

namespace Filament\Tables\Columns;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\EnumPresentation;
use Filament\Expression;
use Filament\IconSize;
use Filament\Resources\Record;
use LogicException;
use Stringable;
use Traversable;
use UnitEnum;

class IconColumn extends Column
{
    /** @var bool | Expression<bool> | Closure | null */
    protected bool | Expression | Closure | null $isBoolean = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $icon = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $trueIcon = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $falseIcon = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $color = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null */
    protected string | BackedEnum | Expression | Closure | null $trueColor = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null */
    protected string | BackedEnum | Expression | Closure | null $falseColor = null;

    /** @var IconSize | string | Expression<IconSize | string | null> | Closure | null */
    protected IconSize | string | Expression | Closure | null $size = null;

    /** @var string | Expression<string | null> | Closure | null */
    protected string | Expression | Closure | null $tooltip = null;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $canWrap = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isListWithLineBreaks = false;

    public function getType(): string
    {
        return 'icon-column';
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null $icon */
    public function icon(string | BackedEnum | Expression | Closure | false | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null $color */
    public function color(string | BackedEnum | Expression | Closure | false | null $color): static
    {
        $this->color = $color;

        return $this;
    }

    /** @param IconSize | string | Expression<IconSize | string | null> | Closure | null $size */
    public function size(IconSize | string | Expression | Closure | null $size): static
    {
        $this->size = $size;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function boolean(bool | Expression | Closure $condition = true): static
    {
        $this->isBoolean = $condition;

        return $this;
    }

    /**
     * @param  string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null  $icon
     * @param  string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null  $color
     */
    public function true(string | BackedEnum | Expression | Closure | false | null $icon = null, string | BackedEnum | Expression | Closure | null $color = null): static
    {
        return $this->trueIcon($icon)->trueColor($color);
    }

    /**
     * @param  string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null  $icon
     * @param  string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null  $color
     */
    public function false(string | BackedEnum | Expression | Closure | false | null $icon = null, string | BackedEnum | Expression | Closure | null $color = null): static
    {
        return $this->falseIcon($icon)->falseColor($color);
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null $icon */
    public function trueIcon(string | BackedEnum | Expression | Closure | false | null $icon): static
    {
        $this->trueIcon = $icon;

        return $this->boolean();
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null $icon */
    public function falseIcon(string | BackedEnum | Expression | Closure | false | null $icon): static
    {
        $this->falseIcon = $icon;

        return $this->boolean();
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function trueColor(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->trueColor = $color;

        return $this->boolean();
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function falseColor(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->falseColor = $color;

        return $this->boolean();
    }

    /** @param string | Expression<string | null> | Closure | null $tooltip */
    public function tooltip(string | Expression | Closure | null $tooltip): static
    {
        $this->tooltip = $tooltip;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function wrap(bool | Expression | Closure $condition = true): static
    {
        $this->canWrap = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function listWithLineBreaks(bool | Expression | Closure $condition = true): static
    {
        $this->isListWithLineBreaks = $condition;

        return $this;
    }

    public function needsBoundAttributes(): bool
    {
        if (parent::needsBoundAttributes()) {
            return true;
        }

        $settings = [
            $this->isBoolean, $this->icon, $this->trueIcon, $this->falseIcon, $this->color, $this->trueColor,
            $this->falseColor, $this->size, $this->tooltip, $this->canWrap, $this->isListWithLineBreaks,
        ];

        return array_any($settings, fn (mixed $setting): bool => $this->usesRecord($setting));
    }

    protected function getCellProps(Context $context, mixed $state, Record $record): array
    {
        $parameters = ['record' => $record];
        $state = $this->normalizeIcons($state);

        if ($state === null) {
            $placeholder = $this->getPlaceholder($context, [...$parameters, 'state' => null]);

            return ['items' => [], ...($placeholder === null ? [] : ['placeholder' => $placeholder])];
        }

        $parameters['state'] = $state;
        $cases = EnumPresentation::cases($this->attributeCase?->getAttribute()->getOptions());
        $items = [];

        foreach (is_array($state) ? $state : [$state] as $item) {
            $icon = $this->getItem($context, $item, EnumPresentation::resolve($item, $cases), $record);

            if ($icon !== null) {
                $items[] = $icon;
            }
        }

        return array_filter([
            'items' => $items,
            'wrap' => $context->evaluateBoolean($this->canWrap, parameters: ['column' => $this, ...$parameters]),
            'listWithLineBreaks' => $context->evaluateBoolean($this->isListWithLineBreaks, parameters: ['column' => $this, ...$parameters]),
        ], static fn (mixed $value, string $key): bool => ($key === 'items') || $value, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * One icon, or `null` when the item displays none. A boolean item sends its truth, so the
     * browser can choose the default icon, color and text. Other items send their text.
     *
     * @return array<string, mixed> | null
     */
    protected function getItem(Context $context, mixed $state, ?UnitEnum $case, Record $record): ?array
    {
        $parameters = ['record' => $record, 'state' => $state];
        $isBoolean = ($this->isBoolean === null)
            ? is_bool($state)
            : $context->evaluateBoolean($this->isBoolean, parameters: ['column' => $this, ...$parameters]);
        // A blank icon falls back to the enum's or the boolean one.
        $icon = EnumPresentation::icon($this->evaluate($this->icon, $context, $parameters), $case);
        $icon = filled($icon) ? $icon : null;
        $color = EnumPresentation::color($this->evaluate($this->color, $context, $parameters), $case, 'icon column');
        $isTrue = (bool) ($state instanceof BackedEnum ? $state->value : $state);

        if ($isBoolean) {
            if ($icon === null) {
                $booleanIcon = $this->evaluate($isTrue ? $this->trueIcon : $this->falseIcon, $context, $parameters);

                if ($booleanIcon === false) {
                    return null;
                }

                $icon = EnumPresentation::icon($booleanIcon, case: null);
                $icon = filled($icon) ? $icon : null;
            }

            $color ??= EnumPresentation::color($this->evaluate($isTrue ? $this->trueColor : $this->falseColor, $context, $parameters), case: null, component: 'icon column');
        } elseif ($icon === null) {
            return null;
        }

        return array_filter([
            'state' => match (true) {
                $isBoolean => $isTrue,
                $case !== null => EnumPresentation::label($case),
                is_int($state) && abs($state) > 9_007_199_254_740_991 => (string) $state,
                default => $state,
            },
            'boolean' => $isBoolean ?: null,
            'icon' => $icon,
            'color' => $color,
            'size' => $this->getSize($context, $parameters),
            'tooltip' => $this->getTooltip($context, $parameters),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @param array<string, mixed> $parameters */
    protected function getSize(Context $context, array $parameters): ?string
    {
        $size = $this->evaluate($this->size, $context, $parameters);

        if (($size === null) || ($size === '')) {
            return null;
        }

        $size = $size instanceof IconSize ? $size->value : $size;

        if ((! is_string($size)) || (IconSize::tryFrom($size) === null)) {
            throw new LogicException(sprintf('Unsupported icon size [%s].', var_export($size, true)));
        }

        return $size;
    }

    /** @param array<string, mixed> $parameters */
    protected function getTooltip(Context $context, array $parameters): ?string
    {
        $tooltip = $this->evaluate($this->tooltip, $context, $parameters);

        if (($tooltip !== null) && (! is_scalar($tooltip)) && (! $tooltip instanceof Stringable)) {
            throw new LogicException('An icon column tooltip must be text.');
        }

        return blank($tooltip) ? null : (string) $tooltip;
    }

    /** A list keeps its filled items. A keyed array is usually a record, which a cell can't display. */
    protected function normalizeIcons(mixed $state): mixed
    {
        if (($state instanceof Traversable) || (is_array($state) && array_is_list($state))) {
            $items = [];

            foreach ($state as $item) {
                if (! blank($item = $this->normalizeIcon($item))) {
                    $items[] = $item;
                }
            }

            return $items === [] ? null : $items;
        }

        $state = $this->normalizeIcon($state);

        return blank($state) ? null : $state;
    }

    protected function normalizeIcon(mixed $state): mixed
    {
        return $state instanceof UnitEnum ? $state : $this->normalizeState($state);
    }
}
