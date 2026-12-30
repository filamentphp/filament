<?php

namespace Filament\Tables\Columns\Summarizers;

use Carbon\AbstractTranslator;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Range extends Summarizer
{
    protected bool | Closure $shouldExcludeNull = true;

    /** @var (Closure(array{mixed, mixed}): list<string>) | null */
    protected ?Closure $formatRangeUsing = null;

    public function excludeNull(bool | Closure $condition = true): static
    {
        $this->shouldExcludeNull = $condition;

        return $this;
    }

    public function shouldExcludeNull(): bool
    {
        return (bool) $this->resolve($this->shouldExcludeNull);
    }

    /** @return array<string, string> */
    public function getSelectExpressions(Grammar $grammar, string $column): array
    {
        // Including `null` makes it the lowest value, as it sorts first.
        return [
            'minimum' => $this->shouldExcludeNull() ? "min({$column})" : "case when count(*) > count({$column}) then null else min({$column}) end",
            'maximum' => "max({$column})",
        ];
    }

    /**
     * @param  array<mixed>  $row
     * @return array{mixed, mixed}
     */
    public function getStateFromSelected(array $row): array
    {
        return [$row['minimum'] ?? null, $row['maximum'] ?? null];
    }

    public function formatStateUsing(?Closure $callback): static
    {
        $this->formatRangeUsing = null;

        return parent::formatStateUsing($callback);
    }

    public function minimalDateTimeDifference(string | Closure | null $timezone = null): static
    {
        parent::formatStateUsing(null);
        $this->formatRangeUsing = function (array $state) use ($timezone): array {
            $dates = [];

            foreach (array_filter($state, filled(...)) as $value) {
                if (! is_string($value) && ! $value instanceof DateTimeInterface) {
                    return array_map($this->stringify(...), array_values(array_filter($state, filled(...))));
                }

                // A calendar date has no time zone, so it never moves to another day.
                $isDate = is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value);
                $date = Carbon::parse($value);

                if (! $isDate) {
                    $date->setTimezone($this->resolveString($timezone, ['state' => $state]) ?? config()->string('app.timezone'));
                }

                $date->locale(app()->getLocale());
                $translator = $date->getLocalTranslator();

                if (($translator instanceof AbstractTranslator) && ! $translator->getMessages()) {
                    $date->locale('en');
                }

                $dates[] = $date;
            }

            if (count($dates) < 2) {
                return array_map(static fn (Carbon $date): string => $date->translatedFormat('M j, Y H:i:s'), $dates);
            }

            [$from, $to] = $dates;

            if ($from->translatedFormat('Y-m-d') !== $to->translatedFormat('Y-m-d')) {
                return [$from->translatedFormat('M j, Y'), $to->translatedFormat('M j, Y')];
            }

            $from = $from->translatedFormat('M j, Y H:i:s');
            $to = $to->translatedFormat('M j, Y H:i:s');

            return ($from === $to) ? [$from] : [$from, $to];
        };

        return $this;
    }

    public function minimalTextualDifference(): static
    {
        parent::formatStateUsing(null);
        $this->formatRangeUsing = function (array $state): array {
            $from = trim($this->stringify($state[0]));
            $to = trim($this->stringify($state[1]));

            if (($from === $to) || ($to === '') || ($from === '')) {
                return array_values(array_filter([$from, ($from === $to) ? '' : $to], filled(...)));
            }

            $fromCharacters = mb_str_split($from, 1, 'UTF-8');
            $toCharacters = mb_str_split($to, 1, 'UTF-8');
            $length = min(count($fromCharacters), count($toCharacters));

            for ($index = 0; $index < $length; $index++) {
                if (Str::lower($fromCharacters[$index]) !== Str::lower($toCharacters[$index])) {
                    break;
                }
            }

            // Keep the first differing character, or one more character of the longer text.
            $end = min($index, $length - 1) + 1;

            if ($index === $length) {
                $end = $length + 1;
            }

            return [implode('', array_slice($fromCharacters, 0, $end)), implode('', array_slice($toCharacters, 0, $end))];
        };

        return $this;
    }

    /**
     * @param  array{mixed, mixed}  $state
     * @return list<string>
     *
     * @internal
     */
    public function formatRange(array $state): array
    {
        if ($this->formatRangeUsing !== null) {
            $prefix = $this->resolveString($this->prefix, ['state' => $state]) ?? '';
            $suffix = $this->resolveString($this->suffix, ['state' => $state]) ?? '';

            return array_map(static fn (string $endpoint): string => $prefix . $endpoint . $suffix, ($this->formatRangeUsing)($state));
        }

        $endpoints = [];

        foreach ($state as $endpoint) {
            if (blank($endpoint)) {
                continue;
            }

            $formatted = $this->formatState($endpoint);
            $text = $formatted['state'];
            $endpoints[] = is_array($text) ? $text['plain'] : (isset($formatted['html']) ? strip_tags((string) $text) : (string) $text);
        }

        // A range over a single value shows it once.
        return (count($endpoints) === 2 && $endpoints[0] === $endpoints[1]) ? [$endpoints[0]] : $endpoints;
    }
}
