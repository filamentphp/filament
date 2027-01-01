<?php

namespace Filament\Infolists\Components;

use BackedEnum;
use Closure;
use Filament\Attribute;
use Filament\Context;
use Filament\EnumPresentation;
use Filament\Expression;
use Filament\Infolists\Concerns\CanListWithLineBreaks;
use Filament\Infolists\Concerns\HasColor;
use Filament\Infolists\Concerns\HasEntryList;
use Filament\Infolists\Concerns\HasIcon;
use Filament\Schemas\Concerns\HasIconSize;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class IconEntry extends Entry
{
    use CanListWithLineBreaks;
    use HasColor;
    use HasEntryList;
    use HasIcon;
    use HasIconSize;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $isBoolean = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | false | null> | Closure | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $trueIcon = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | false | null> | Closure | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $falseIcon = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null */
    protected string | BackedEnum | Expression | Closure | null $trueColor = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null */
    protected string | BackedEnum | Expression | Closure | null $falseColor = null;

    public function getType(): string
    {
        return 'icon-entry';
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function boolean(bool | Expression | Closure $condition = true): static
    {
        $this->isBoolean = $condition;

        return $this;
    }

    /**
     * @param  string | BackedEnum | Expression<string | BackedEnum | false | null> | Closure | false | null  $icon
     * @param  string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null  $color
     */
    public function true(string | BackedEnum | Expression | Closure | false | null $icon = null, string | BackedEnum | Expression | Closure | null $color = null): static
    {
        return $this->trueIcon($icon)->trueColor($color);
    }

    /**
     * @param  string | BackedEnum | Expression<string | BackedEnum | false | null> | Closure | false | null  $icon
     * @param  string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null  $color
     */
    public function false(string | BackedEnum | Expression | Closure | false | null $icon = null, string | BackedEnum | Expression | Closure | null $color = null): static
    {
        return $this->falseIcon($icon)->falseColor($color);
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | false | null> | Closure | false | null $icon */
    public function trueIcon(string | BackedEnum | Expression | Closure | false | null $icon): static
    {
        $this->trueIcon = $icon;

        return $this->boolean();
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | false | null> | Closure | false | null $icon */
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

    protected function normalizeResolvedState(mixed $state, Context $context): mixed
    {
        return $this->normalizeList($state);
    }

    protected function canDisplayStateInBrowser(): bool
    {
        return ! $this->default instanceof UnitEnum && ! is_iterable($this->default);
    }

    /** @param object | class-string | null $record */
    protected function hasBooleanCast(Context $context, object | string | null $record, ?Attribute $attribute): bool
    {
        if ($record !== null && $attribute !== null) {
            return $attribute->getType($record) === 'bool';
        }

        if (is_string($record) && is_subclass_of($record, Model::class)) {
            $record = app($record);
        }

        return $record instanceof Model && $record->hasCast($this->getEntryPath($context), ['bool', 'boolean']);
    }

    protected function getValueProps(Context $context, mixed $state, array $parameters): array
    {
        $subject = $context->getSubject();
        $record = is_object($subject) ? $subject : ($context->getSubjectScope()->displayModel ?? $context->getSubjectType());
        $attribute = $this->attributeCase?->getAttribute();
        $cases = EnumPresentation::cases($attribute?->getOptions($record));
        $boolean = $this->isBoolean ?? $this->hasBooleanCast($context, $record, $attribute);

        if ($state instanceof UnitEnum || $cases !== [] || is_array($state)) {
            $context->setEntryStateExpression(null);
        }

        $props = [
            'wrap' => $this->evaluateBoolean($this->canWrap, $context, 'wrap', $parameters),
            'listWithLineBreaks' => $this->evaluateBoolean($this->isListWithLineBreaks, $context, 'listWithLineBreaks', $parameters),
            'openUrlInNewTab' => $this->evaluateBoolean($this->shouldOpenUrlInNewTab, $context, 'openUrlInNewTab', $parameters),
        ];

        if (is_array($state)) {
            return [
                ...$props,
                'tooltip' => null,
                'url' => null,
                'items' => array_map(fn (mixed $item): array => $this->getItem($context->inside(''), $item, EnumPresentation::resolve($item, $cases), $boolean), $state),
            ];
        }

        if ($this->emptyTooltip !== null) {
            $props['emptyTooltip'] = $this->evaluateText($this->emptyTooltip, $context, 'emptyTooltip', $parameters);
        }

        return [...$props, ...$this->getItem($context, $state, EnumPresentation::resolve($state, $cases), $boolean)];
    }

    /**
     * @param  bool | Expression<bool> | Closure  $boolean
     * @return array<string, mixed>
     */
    protected function getItem(Context $context, mixed $state, ?UnitEnum $case, bool | Expression | Closure $boolean): array
    {
        $parameters = ['state' => $state];
        $props = [
            'state' => $case === null ? static::browserState($state) : EnumPresentation::label($case),
            'url' => $this->evaluateText($this->url, $context, 'url', $parameters),
            'tooltip' => null,
        ];
        $live = isset($context->getExpressions()['state']);
        $empty = $state === null && ! $live;

        if (! $empty || ! $boolean instanceof Closure) {
            $props['boolean'] = $this->evaluateBoolean($boolean, $context, 'boolean', $parameters);
        }

        if ($empty) {
            return $props;
        }

        $props['icon'] = $this->getIcon($context, $state, $case);
        $props['color'] = $this->getColor($context, $state, $case);
        $props['size'] = $this->getSize($context, $parameters);
        $props['tooltip'] = $this->evaluateText($this->tooltip, $context, 'tooltip', $parameters);

        if (! $props['boolean'] && ! $boolean instanceof Expression) {
            return $props;
        }

        // A live state can switch branches in the browser. Otherwise only resolve the selected settings.
        foreach ($live ? [true, false] : [(bool) $props['state']] as $value) {
            $branch = $value ? 'true' : 'false';

            if (blank($props['icon']) || $this->icon instanceof Expression) {
                $icon = $context->prop($branch . 'Icon', $value ? $this->trueIcon : $this->falseIcon, $this, $parameters);
                $props[$branch . 'Icon'] = $icon === false ? false : EnumPresentation::icon($icon, case: null);
            }

            if ($props['color'] === null || $this->color instanceof Expression) {
                $props[$branch . 'Color'] = $this->resolveEntryColor($context, $branch . 'Color', $value ? $this->trueColor : $this->falseColor, $state);
            }
        }

        return $props;
    }
}
