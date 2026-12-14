<?php

namespace Filament;

use BackedEnum;
use LogicException;

enum Color: string
{
    case Gray = 'gray';
    case Primary = 'primary';
    case Success = 'success';
    case Info = 'info';
    case Warning = 'warning';
    case Danger = 'danger';

    case Red = 'red';
    case Orange = 'orange';
    case Amber = 'amber';
    case Yellow = 'yellow';
    case Lime = 'lime';
    case Green = 'green';
    case Emerald = 'emerald';
    case Teal = 'teal';
    case Cyan = 'cyan';
    case Sky = 'sky';
    case Blue = 'blue';
    case Indigo = 'indigo';
    case Violet = 'violet';
    case Purple = 'purple';
    case Fuchsia = 'fuchsia';
    case Pink = 'pink';
    case Rose = 'rose';
    case Slate = 'slate';
    case Zinc = 'zinc';
    case Neutral = 'neutral';
    case Stone = 'stone';

    /** @internal */
    public static function resolveName(mixed $color, string $component): string
    {
        if ($color instanceof BackedEnum) {
            $color = $color->value;
        }

        if (! is_string($color) || ! preg_match('/^[a-z][a-z0-9-]*$/D', $color)) {
            throw new LogicException(sprintf('Unsupported %s color [%s].', $component, var_export($color, true)));
        }

        return $color;
    }
}
