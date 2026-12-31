<?php

namespace Filament\Concerns;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Numbers;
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
        return $this->formatStateUsing(static function (Context $context, self $component, mixed $state, mixed $record = null) use ($decimalPlaces, $decimalSeparator, $thousandsSeparator, $maxDecimalPlaces, $locale): mixed {
            if (! is_numeric($state)) {
                return $state;
            }

            // A column passes its record on to the settings this formatter captured.
            $parameters = ['state' => $state, ...(($record === null) ? [] : ['record' => $record])];
            $decimalPlaces = $component->evaluateInteger($decimalPlaces, $context, $parameters);
            $maxDecimalPlaces = $component->evaluateInteger($maxDecimalPlaces, $context, $parameters);
            $decimalSeparator = $component->evaluateString($decimalSeparator, $context, $parameters);
            $thousandsSeparator = $component->evaluateString($thousandsSeparator, $context, $parameters);

            return Numbers::format($state + 0, $decimalPlaces, $maxDecimalPlaces, $decimalSeparator, $thousandsSeparator, $component->resolveLocale($locale, $context, $parameters));
        });
    }

    public function money(string | BackedEnum | Closure | null $currency = null, int | Closure $divideBy = 0, string | BackedEnum | Closure | null $locale = null, int | Closure | null $decimalPlaces = null): static
    {
        return $this->formatStateUsing(static function (Context $context, self $component, mixed $state, mixed $record = null) use ($currency, $divideBy, $locale, $decimalPlaces): mixed {
            if (! is_numeric($state)) {
                return $state;
            }

            // A column passes its record on to the settings this formatter captured.
            $parameters = ['state' => $state, ...(($record === null) ? [] : ['record' => $record])];

            return Numbers::money(
                (float) $state,
                $component->evaluate($currency, $context, $parameters),
                $component->evaluateInteger($divideBy, $context, $parameters),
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
