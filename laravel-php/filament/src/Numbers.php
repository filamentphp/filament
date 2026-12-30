<?php

namespace Filament;

use BackedEnum;
use Illuminate\Support\Number;
use LogicException;

/**
 * Formats numbers and money for `numeric()` and `money()`.
 *
 * @internal
 */
class Numbers
{
    public static function format(int | float $number, ?int $decimalPlaces, ?int $maxDecimalPlaces, ?string $decimalSeparator, ?string $thousandsSeparator, string $locale): string | false
    {
        if (($decimalSeparator !== null) || ($thousandsSeparator !== null)) {
            return strtr(
                (string) Number::format($number, $decimalPlaces, $maxDecimalPlaces, 'en'),
                [',' => $thousandsSeparator ?? ',', '.' => $decimalSeparator ?? '.'],
            );
        }

        return Number::format($number, $decimalPlaces, $maxDecimalPlaces, $locale);
    }

    public static function money(float $amount, mixed $currency, ?int $divideBy, string $locale, ?int $decimalPlaces): string | false
    {
        $currency ??= 'usd';
        $currency = $currency instanceof BackedEnum ? (string) $currency->value : $currency;

        if (! is_string($currency)) {
            throw new LogicException('A currency must be a string or a backed enum.');
        }

        if ($divideBy) {
            $amount /= $divideBy;
        }

        return Number::currency($amount, strtoupper($currency), $locale, $decimalPlaces);
    }
}
