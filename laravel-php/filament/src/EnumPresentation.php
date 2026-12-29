<?php

namespace Filament;

use BackedEnum;
use Filament\Contracts\HasColor;
use Filament\Contracts\HasIcon;
use Filament\Contracts\HasLabel;
use Filament\Forms\SelectOption;
use Illuminate\Support\Str;
use LogicException;
use UnitEnum;

/** @internal */
class EnumPresentation
{
    public static function label(UnitEnum $case): string
    {
        $label = $case instanceof HasLabel ? $case->getLabel() : null;

        return filled($label) ? $label : Str::ucfirst(Str::lower(Str::headline($case->name)));
    }

    /** @return array<array-key, UnitEnum> */
    public static function cases(mixed $options): array
    {
        if (is_string($options) && enum_exists($options)) {
            $options = $options::cases();
        }

        $cases = [];

        foreach (is_array($options) ? $options : [] as $option) {
            $case = $option instanceof SelectOption ? $option->getValue() : $option;

            if ($case instanceof UnitEnum) {
                $cases[$case instanceof BackedEnum ? $case->value : $case->name] = $case;
            }
        }

        return $cases;
    }

    /** @param array<array-key, UnitEnum> $cases */
    public static function resolve(mixed $state, array $cases): ?UnitEnum
    {
        return match (true) {
            $state instanceof UnitEnum => $state,
            is_string($state), is_int($state) => $cases[$state] ?? null,
            default => null,
        };
    }

    public static function color(mixed $color, ?UnitEnum $case, string $component): ?string
    {
        if ($color === false) {
            return null;
        }

        if (blank($color) && $case instanceof HasColor) {
            $color = $case->getColor();
        }

        return $color === null ? null : Color::resolveName($color, $component);
    }

    public static function icon(mixed $icon, ?UnitEnum $case): ?string
    {
        if ($icon === false) {
            return null;
        }

        if (blank($icon) && $case instanceof HasIcon) {
            $icon = $case->getIcon();
        }

        $icon = $icon instanceof BackedEnum ? $icon->value : $icon;

        if (($icon !== null) && ! is_string($icon)) {
            throw new LogicException('An icon must be a string or a string-backed enum.');
        }

        return $icon;
    }
}
