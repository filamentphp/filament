<?php

namespace Filament;

use BackedEnum;
use Closure;
use Filament\Schemas\Components\Component;
use LogicException;

/** The size of a control, such as an action button. */
enum Size: string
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
        $normalize = static function (mixed $value): ?string {
            if ($value instanceof BackedEnum) {
                $value = $value->value;
            }

            if ($value !== null && (! is_string($value) || self::tryFrom($value) === null)) {
                throw new LogicException(sprintf('Unsupported size [%s].', var_export($value, true)));
            }

            return $value;
        };

        if ($value instanceof Expression) {
            $value = $value->mapResults($normalize);
        }

        return $normalize($context->prop($prop, $value, $component, $parameters));
    }
}
