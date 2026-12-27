<?php

namespace Filament;

use BackedEnum;
use Closure;
use Filament\Schemas\Components\Component;
use LogicException;

enum TextSize: string
{
    case ExtraSmall = 'xs';
    case Small = 'sm';
    case Medium = 'md';
    case Large = 'lg';
    case ExtraLarge = 'xl';

    /**
     * @internal
     *
     * @param  self | string | Expression<self | string | null> | Closure(mixed ...): (self | string | null) | null  $value
     * @param  array<string, mixed>  $parameters
     */
    public static function resolve(self | string | Expression | Closure | null $value, Context $context, string $prop, ?Component $component = null, array $parameters = []): ?string
    {
        $normalize = static function (mixed $size): ?string {
            if ($size instanceof BackedEnum) {
                $size = $size->value;
            }

            if ($size !== null && (! is_string($size) || self::tryFrom($size) === null)) {
                throw new LogicException(sprintf('Unsupported text size [%s].', var_export($size, true)));
            }

            return $size;
        };

        if ($value instanceof Expression) {
            $value = $value->mapResults($normalize);
        }

        return $normalize($context->prop($prop, $value, $component, $parameters));
    }
}
