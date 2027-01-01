<?php

namespace Filament\Concerns;

use Carbon\AbstractTranslator;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use DateTimeInterface;
use Filament\Context;
use Illuminate\Support\Carbon;

/** @internal */
trait CanFormatDates
{
    protected string | Closure | null $timezone = null;

    public function date(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->formatStateUsing($this->dateFormatter(
            static fn (Carbon $date, ?string $format): string => $date->translatedFormat($format ?? 'M j, Y'),
            $format,
            $timezone,
        ));
    }

    public function dateTime(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->date($format ?? 'M j, Y H:i:s', $timezone);
    }

    public function time(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->date($format ?? 'H:i:s', $timezone);
    }

    public function isoDate(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->formatStateUsing($this->dateFormatter(
            static fn (Carbon $date, ?string $format): string => $date->isoFormat($format ?? 'L'),
            $format,
            $timezone,
        ));
    }

    public function isoDateTime(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->isoDate($format ?? 'LLL', $timezone);
    }

    public function isoTime(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->isoDate($format ?? 'LT', $timezone);
    }

    public function since(string | Closure | null $timezone = null): static
    {
        return $this->formatStateUsing($this->dateFormatter(
            static fn (Carbon $date): string => $date->diffForHumans(),
            null,
            $timezone,
        ));
    }

    public function dateTooltip(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->tooltip($this->dateFormatter(
            static fn (Carbon $date, ?string $format): string => $date->translatedFormat($format ?? 'M j, Y'),
            $format,
            $timezone,
        ));
    }

    public function dateTimeTooltip(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->dateTooltip($format ?? 'M j, Y H:i:s', $timezone);
    }

    public function timeTooltip(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->dateTooltip($format ?? 'H:i:s', $timezone);
    }

    public function isoDateTooltip(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->tooltip($this->dateFormatter(
            static fn (Carbon $date, ?string $format): string => $date->isoFormat($format ?? 'L'),
            $format,
            $timezone,
        ));
    }

    public function isoDateTimeTooltip(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->isoDateTooltip($format ?? 'LLL', $timezone);
    }

    public function isoTimeTooltip(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->isoDateTooltip($format ?? 'LT', $timezone);
    }

    public function sinceTooltip(string | Closure | null $timezone = null): static
    {
        return $this->tooltip($this->dateFormatter(
            static fn (Carbon $date): string => $date->diffForHumans(),
            null,
            $timezone,
        ));
    }

    public function timezone(string | Closure | null $timezone): static
    {
        $this->timezone = $timezone;

        return $this;
    }

    /**
     * @param  Closure(Carbon, ?string): string  $format
     * @return Closure(Context, self, mixed): mixed
     */
    protected function dateFormatter(Closure $format, string | Closure | null $pattern, string | Closure | null $timezone): Closure
    {
        return static function (Context $context, self $component, mixed $state, mixed $record = null) use ($format, $pattern, $timezone): mixed {
            if (! is_string($state) && ! is_int($state) && ! $state instanceof DateTimeInterface) {
                return $state;
            }

            // A column passes its record on to the settings this formatter captured.
            $parameters = ['state' => $state, ...(($record === null) ? [] : ['record' => $record])];
            $timezone = $component->evaluateString($timezone, $context, $parameters)
                ?? $component->evaluateString($component->timezone, $context, $parameters)
                ?? config()->string('app.timezone');

            try {
                $date = Carbon::parse($state);
            } catch (InvalidFormatException) {
                return $state;
            }

            $date->setTimezone($timezone);

            if (! $date->hasLocalTranslator()) {
                $date->locale(app()->getLocale());
                $translator = $date->getLocalTranslator();

                if (($translator instanceof AbstractTranslator) && ! $translator->getMessages()) {
                    $date->locale('en');
                }
            }

            return $format($date, $component->evaluateString($pattern, $context, $parameters));
        };
    }
}
