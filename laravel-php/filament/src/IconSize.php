<?php

declare(strict_types=1);

namespace Filament;

/** The size of an icon. */
enum IconSize: string
{
    case ExtraSmall = 'xs';
    case Small = 'sm';
    case Medium = 'md';
    case Large = 'lg';
    case ExtraLarge = 'xl';
    case TwoExtraLarge = '2xl';
}
