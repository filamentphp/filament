<?php

namespace Filament;

use BackedEnum;
use Closure;
use Filament\Schemas\Components\Component;
use LogicException;

enum FontWeight: string
{
    case Thin = 'thin';
    case ExtraLight = 'extralight';
    case Light = 'light';
    case Normal = 'normal';
    case Medium = 'medium';
    case SemiBold = 'semibold';
    case Bold = 'bold';
    case ExtraBold = 'extrabold';
    case Black = 'black';

    /**
     * @internal
     *
     * @param  self | string | Expression<self | string | null> | Closure(mixed ...): (self | string | null) | null  $value
     * @param  array<string, mixed>  $parameters
     */
    public static function resolve(self | string | Expression | Closure | null $value, Context $context, string $prop, ?Component $component = null, array $parameters = []): ?string
    {
        $normalize = static function (mixed $weight): ?string {
            if ($weight instanceof BackedEnum) {
                $weight = $weight->value;
            }

            if ($weight !== null && (! is_string($weight) || self::tryFrom($weight) === null)) {
                throw new LogicException(sprintf('Unsupported font weight [%s].', var_export($weight, true)));
            }

            return $weight;
        };

        if ($value instanceof Expression) {
            $value = $value->mapResults($normalize);
        }

        return $normalize($context->prop($prop, $value, $component, $parameters));
    }
}
