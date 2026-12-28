<?php

namespace Filament\Tables\Columns;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Filament\Context;
use Filament\EnumPresentation;
use Filament\Expression;
use Filament\Resources\Record;
use Traversable;
use UnitEnum;

class TextColumn extends Column
{
    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isBadge = false;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $color = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $icon = null;

    public function getType(): string
    {
        return 'text-column';
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function badge(bool | Expression | Closure $condition = true): static
    {
        $this->isBadge = $condition;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null $color */
    public function color(string | BackedEnum | Expression | Closure | false | null $color): static
    {
        $this->color = $color;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null $icon */
    public function icon(string | BackedEnum | Expression | Closure | false | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function needsBoundAttributes(): bool
    {
        return parent::needsBoundAttributes() || $this->usesRecord($this->color) || $this->usesRecord($this->icon) || $this->usesRecord($this->isBadge);
    }

    protected function getCellProps(Context $context, mixed $state, Record $record): array
    {
        $parameters = ['column' => $this, 'record' => $record, 'state' => $state];
        $badge = $context->evaluateBoolean($this->isBadge, parameters: $parameters);
        $cases = EnumPresentation::cases($this->attributeCase?->getAttribute()->getOptions());
        $isList = ($state instanceof Traversable) || (is_array($state) && array_is_list($state));
        $items = [];

        foreach ($isList ? $state : [$state] as $item) {
            if ($isList && blank($item)) {
                continue;
            }

            $case = EnumPresentation::resolve($item, $cases);
            $parameters['state'] = $item;
            $color = EnumPresentation::color($context->evaluate($this->color, parameters: $parameters), $case, 'text column');
            $icon = EnumPresentation::icon($context->evaluate($this->icon, parameters: $parameters), $case);
            $props = parent::getCellProps($context, $this->formatStateUsing === null ? ($case ?? $item) : $item, $record);
            $items[] = [
                ...$props,
                ...($color === null ? [] : ['color' => $color]),
                ...($icon === null ? [] : ['icon' => $icon]),
            ];
        }

        return [
            ...($isList ? ['state' => null, 'items' => $items] : $items[0]),
            ...($badge ? ['badge' => true] : []),
        ];
    }

    protected function normalizeState(mixed $state): string | int | float | bool | null
    {
        if ($state instanceof UnitEnum) {
            return EnumPresentation::label($state);
        }

        return $state instanceof DateTimeInterface ? $state->format('Y-m-d H:i:s') : parent::normalizeState($state);
    }
}
