<?php

namespace Filament;

use Closure;
use Filament\Schemas\Components\Component;
use LogicException;

enum Alignment: string
{
    case Start = 'start';
    case Center = 'center';
    case End = 'end';

    /**
     * @internal
     *
     * @param  self | Expression<self | string> | Closure(mixed ...): (self | string)  $value
     * @param  array<string, mixed>  $parameters
     */
    public static function resolve(self | Expression | Closure $value, Context $context, string $prop, ?Component $component = null, array $parameters = []): string
    {
        $normalize = static function (mixed $alignment): string {
            if ($alignment instanceof self) {
                return $alignment->value;
            }

            if (! is_string($alignment) || self::tryFrom($alignment) === null) {
                throw new LogicException('An alignment must be start, center or end.');
            }

            return $alignment;
        };

        if ($value instanceof Expression) {
            $value = $value->mapResults($normalize);
        }

        return $normalize($context->prop($prop, $value, $component, $parameters));
    }
}
