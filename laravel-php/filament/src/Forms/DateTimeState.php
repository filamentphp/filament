<?php

namespace Filament\Forms;

use Carbon\AbstractTranslator;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use DateTimeZone;

/** @internal */
class DateTimeState
{
    private const string DATE = '(?!0000)\d{4}-\d{2}-\d{2}';

    private const string TIME = '\d{2}:\d{2}(?::\d{2}(?:\.\d{1,3})?)?';

    private const string DATE_TIME = '(' . self::DATE . ')T(' . self::TIME . ')(?:[+-]\d{2}:\d{2})?';

    private readonly string $storageZone;

    private readonly DateTimeZone $displayZone;

    private readonly bool $plainDate;

    private readonly bool $hasFractions;

    public function __construct(
        private readonly bool $hasDate,
        private readonly bool $hasTime,
        private readonly bool $hasSeconds,
        private readonly string $format,
        string $timezone,
    ) {
        $this->storageZone = config()->string('app.timezone');
        $this->displayZone = new DateTimeZone($timezone);
        $tokens = preg_replace('/\\\\./s', '', $format) ?? '';
        $this->plainDate = ! $hasTime && ! preg_match('/[eIOPpTZUcr]/', $tokens);
        $this->hasFractions = (bool) preg_match('/[uv]/', $tokens);
    }

    public function fill(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            $date = CarbonImmutable::instance($value);
        } elseif ((is_string($value) || is_int($value)) && filled($value) && ! str_contains((string) $value, "\0")) {
            $value = (string) $value;
            $date = null;

            try {
                if ($this->plainDate) {
                    // Supply omitted parts in the app calendar, without normalizing through a midnight gap.
                    $today = CarbonImmutable::now($this->storageZone)->toDateString();
                    $date = CarbonImmutable::createFromFormat("Y-m-d {$this->format}|", "{$today} {$value}", 'UTC');

                    if ($date) {
                        return (CarbonImmutable::getLastErrors()['warning_count'] ?? false) ? null : $date->toDateString();
                    }
                } else {
                    $date = CarbonImmutable::createFromFormat($this->format . ($this->hasDate ? '|' : ''), $value, $this->storageZone);
                }
            } catch (InvalidFormatException) {
                // A model can supply an ISO timestamp instead of the configured storage format.
            }

            if (! $date) {
                try {
                    $date = CarbonImmutable::parse($value, $this->storageZone);
                } catch (InvalidFormatException) {
                    return null;
                }
            }

            if (CarbonImmutable::getLastErrors()['warning_count'] ?? false) {
                return null;
            }
        } else {
            return null;
        }

        $date = $date->setTimezone($this->displayZone);

        if (! $this->hasTime) {
            return $date->toDateString();
        }

        $milliseconds = $this->hasFractions && $date->millisecond;
        $clock = $date->format($this->hasSeconds || $date->second || $milliseconds ? 'H:i:s' : 'H:i');

        if ($milliseconds) {
            $clock .= '.' . $date->format('v');
        }

        if (! $this->hasDate) {
            return $clock;
        }

        $local = $date->toDateString() . 'T' . $clock;

        // Only the second occurrence of a repeated clock time needs a disambiguating offset.
        return $this->parse($local)?->offset === $date->offset ? $local : $local . $date->format('P');
    }

    public function toBrowser(mixed $value): ?string
    {
        if (is_string($value) && $this->isBrowserValue($value)) {
            return $value;
        }

        // A live update can add or hide a part. The existing part is already in the display zone.
        if (is_string($value)) {
            if (! $this->hasDate || ! $this->hasTime) {
                if (preg_match('/^' . self::DATE_TIME . '$/D', $value, $parts)) {
                    return $this->hasDate ? $parts[1] : $parts[2];
                }
            } elseif (preg_match('/^' . self::DATE . '$/D', $value)) {
                return $value . ($this->hasSeconds ? 'T00:00:00' : 'T00:00');
            } elseif (preg_match('/^' . self::TIME . '$/D', $value)) {
                return CarbonImmutable::now($this->displayZone)->toDateString() . 'T' . $value;
            }
        }

        return $this->fill($value);
    }

    public function isBrowserValue(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $pattern = match (true) {
            ! $this->hasTime => self::DATE,
            ! $this->hasDate => self::TIME,
            default => self::DATE_TIME,
        };

        return (bool) preg_match("/^{$pattern}$/D", $value);
    }

    public function parse(mixed $value): ?CarbonImmutable
    {
        if (! $this->hasTime) {
            return self::parseDate($value);
        }

        if (! is_string($value) || ! $this->isBrowserValue($value)) {
            return null;
        }

        $offset = strlen($value) > 16 && in_array($value[-6], ['+', '-'], true) ? substr($value, -6) : null;
        $local = $offset === null ? $value : substr($value, 0, -6);

        if (! $this->hasDate) {
            $local = CarbonImmutable::today($this->storageZone)->toDateString() . 'T' . $local;
        }

        $pattern = match (true) {
            strlen($local) === 16 => 'Y-m-d\TH:i',
            strlen($local) === 19 => 'Y-m-d\TH:i:s',
            default => 'Y-m-d\TH:i:s.v',
        };

        $wall = CarbonImmutable::createFromFormat('!' . $pattern, $local, 'UTC');

        if (! $wall || (CarbonImmutable::getLastErrors()['warning_count'] ?? false)) {
            return null;
        }

        foreach ($this->instants($wall) as $instant) {
            if ($offset === null || $offset === $instant->format('P')) {
                return $instant;
            }
        }

        return null;
    }

    public function isRepeated(string $limit): bool
    {
        return count($this->instants(CarbonImmutable::parse($limit)->shiftTimezone('UTC'))) > 1;
    }

    /** @return list<CarbonImmutable> */
    private function instants(CarbonImmutable $wall): array
    {
        // Try the offsets in chronological order. A gap has no matching instant; a fold has two.
        $timestamp = $wall->getTimestamp();
        $transitions = $this->displayZone->getTransitions($timestamp - 86400, $timestamp + 86400);
        $offsets = $transitions ? array_column($transitions, 'offset') : [$this->displayZone->getOffset($wall)];

        $instants = [];

        foreach (array_unique($offsets) as $seconds) {
            $instant = $wall->subSeconds($seconds)->setTimezone($this->displayZone);

            if ($instant->offset === $seconds) {
                $instants[] = $instant;
            }
        }

        return $instants;
    }

    private static function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^' . self::DATE . '$/D', $value)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');

        return $date && $date->toDateString() === $value ? $date : null;
    }

    /** @return array{start: CarbonImmutable, end: CarbonImmutable} | null */
    public static function parseRange(mixed $value): ?array
    {
        if (! is_array($value) || count($value) !== 2 || ! isset($value['start'], $value['end'])) {
            return null;
        }

        $start = self::parseDate($value['start']);
        $end = self::parseDate($value['end']);

        return $start && $end && $start <= $end ? ['start' => $start, 'end' => $end] : null;
    }

    public function store(CarbonImmutable $date): string
    {
        if ($this->hasTime) {
            $date = $date->setTimezone($this->storageZone);
        } elseif (! $this->plainDate) {
            $date = $date->shiftTimezone($this->displayZone);
        }

        return $date->format($this->format);
    }

    public function display(mixed $value, string $format, string $locale): ?string
    {
        $date = $value instanceof CarbonImmutable ? $value : $this->parse($value);

        if (! $date) {
            return null;
        }

        $date->locale($locale);
        $translator = $date->getLocalTranslator();

        if ($translator instanceof AbstractTranslator && ! $translator->getMessages()) {
            $date->locale('en');
        }

        return $date->translatedFormat($format);
    }
}
