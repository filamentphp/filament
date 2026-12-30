<?php

namespace Filament\Concerns;

use BackedEnum;
use Closure;
use Filament\Context;
use Illuminate\Support\Number;
use LogicException;

/**
 * @internal
 *
 * The component provides `formatStateUsing()`, which receives the formatter.
 */
trait CanFormatNumbers
{
    public function numeric(int | Closure | null $decimalPlaces = null, string | Closure | null $decimalSeparator = null, string | Closure | null $thousandsSeparator = null, int | Closure | null $maxDecimalPlaces = null, string | BackedEnum | Closure | null $locale = null): static
    {
        return $this->formatStateUsing(static function (Context $context, self $component, mixed $state) use ($decimalPlaces, $decimalSeparator, $thousandsSeparator, $maxDecimalPlaces, $locale): mixed {
            if (! is_numeric($state)) {
                return $state;
            }

            $parameters = ['state' => $state];
            $decimalPlaces = $component->evaluateInteger($decimalPlaces, $context, $parameters);
            $maxDecimalPlaces = $component->evaluateInteger($maxDecimalPlaces, $context, $parameters);
            $decimalSeparator = $component->evaluateString($decimalSeparator, $context, $parameters);
            $thousandsSeparator = $component->evaluateString($thousandsSeparator, $context, $parameters);

            if (($decimalSeparator !== null) || ($thousandsSeparator !== null)) {
                return strtr(
                    (string) Number::format($state + 0, $decimalPlaces, $maxDecimalPlaces, 'en'),
                    [',' => $thousandsSeparator ?? ',', '.' => $decimalSeparator ?? '.'],
                );
            }

            return Number::format($state + 0, $decimalPlaces, $maxDecimalPlaces, $component->resolveLocale($locale, $context, $parameters));
        });
    }

    public function money(string | BackedEnum | Closure | null $currency = null, int | Closure $divideBy = 0, string | BackedEnum | Closure | null $locale = null, int | Closure | null $decimalPlaces = null): static
    {
        return $this->formatStateUsing(static function (Context $context, self $component, mixed $state) use ($currency, $divideBy, $locale, $decimalPlaces): mixed {
            if (! is_numeric($state)) {
                return $state;
            }

            $parameters = ['state' => $state];
            $currency = $component->evaluate($currency, $context, $parameters) ?? 'usd';
            $currency = $currency instanceof BackedEnum ? (string) $currency->value : $currency;
            $divideBy = $component->evaluateInteger($divideBy, $context, $parameters);
            $state = (float) $state;

            if (! is_string($currency)) {
                throw new LogicException('A currency must be a string or a backed enum.');
            }

            if ($divideBy) {
                $state /= $divideBy;
            }

            return Number::currency(
                $state,
                strtoupper($currency),
                $component->resolveLocale($locale, $context, $parameters),
                $component->evaluateInteger($decimalPlaces, $context, $parameters),
            );
        });
    }

    /** @param array<string, mixed> $parameters */
    protected function resolveLocale(string | BackedEnum | Closure | null $setting, Context $context, array $parameters): string
    {
        $locale = $this->evaluate($setting, $context, $parameters);
        $locale = $locale instanceof BackedEnum ? $locale->value : $locale;

        return is_string($locale) ? $locale : app()->getLocale();
    }

    /** @param array<string, mixed> $parameters */
    protected function evaluateInteger(int | Closure | null $setting, Context $context, array $parameters): ?int
    {
        $value = $this->evaluate($setting, $context->inside(''), $parameters);

        if (($value !== null) && (! is_int($value))) {
            throw new LogicException('A formatting setting expected an integer.');
        }

        return $value;
    }

    /** @param array<string, mixed> $parameters */
    protected function evaluateString(string | Closure | null $setting, Context $context, array $parameters): ?string
    {
        $value = $this->evaluate($setting, $context->inside(''), $parameters);

        if (($value !== null) && (! is_string($value))) {
            throw new LogicException('A formatting setting expected a string.');
        }

        return $value;
    }
}
