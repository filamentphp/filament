<?php

namespace Filament;

use Closure;
use Filament\Schemas\Components\Component;
use LogicException;

enum Alignment: string
{
    case Start = 'start';
    case Left = 'left';
    case Center = 'center';
    case End = 'end';
    case Right = 'right';
    case Justify = 'justify';
    case Between = 'between';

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
                throw new LogicException('An alignment must be start, left, center, end, right, justify or between.');
            }

            return $alignment;
        };

        if ($value instanceof Expression) {
            $value = $value->mapResults($normalize);
        }

        return $normalize($context->prop($prop, $value, $component, $parameters));
    }
}
