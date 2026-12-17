<?php

namespace Filament;

use BackedEnum;
use Closure;
use Filament\Schemas\Components\Component;
use LogicException;

/** A maximum width on Tailwind's scale, such as a modal's or a dropdown's. */
enum Width: string
{
    case ThreeExtraSmall = '3xs';
    case TwoExtraSmall = '2xs';
    case ExtraSmall = 'xs';
    case Small = 'sm';
    case Medium = 'md';
    case Large = 'lg';
    case ExtraLarge = 'xl';
    case TwoExtraLarge = '2xl';
    case ThreeExtraLarge = '3xl';
    case FourExtraLarge = '4xl';
    case FiveExtraLarge = '5xl';
    case SixExtraLarge = '6xl';
    case SevenExtraLarge = '7xl';
    case None = 'none';
    case Full = 'full';
    case MinContent = 'min';
    case MaxContent = 'max';
    case FitContent = 'fit';
    case Prose = 'prose';
    case Container = 'container';
    case ScreenSmall = 'screen-sm';
    case ScreenMedium = 'screen-md';
    case ScreenLarge = 'screen-lg';
    case ScreenExtraLarge = 'screen-xl';
    case ScreenTwoExtraLarge = 'screen-2xl';
    case Screen = 'screen';

    /**
     * @internal
     *
     * @param  self | string | Expression<self | string | null> | Closure(mixed ...): (self | string | null) | null  $value
     * @param  array<string, mixed>  $parameters
     */
    public static function resolve(self | string | Expression | Closure | null $value, Context $context, string $prop, ?Component $component = null, array $parameters = []): ?string
    {
        $normalize = static function (mixed $value): ?string {
            if ($value instanceof BackedEnum) {
                $value = $value->value;
            }

            if (is_string($value) && blank($value)) {
                return null;
            }

            if ($value !== null && (! is_string($value) || self::tryFrom($value) === null)) {
                throw new LogicException(sprintf('Unsupported width [%s].', var_export($value, true)));
            }

            return $value;
        };

        if ($value instanceof Expression) {
            $value = $value->mapResults($normalize);
        }

        return $normalize($context->prop($prop, $value, $component, $parameters));
    }
}
