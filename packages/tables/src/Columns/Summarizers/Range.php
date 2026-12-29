<?php

namespace Filament\Tables\Columns\Summarizers;

use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Support\Enums\ArgumentValue;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

use function Filament\Support\is_database_driver_supported;

class Range extends Summarizer
{
    protected bool | Closure $shouldExcludeNull = true;

    /**
     * @return array{0: mixed, 1: mixed}
     */
    public function summarize(Builder $query, string $attribute): array
    {
        if ($this->shouldExcludeNull()) {
            $query->whereNotNull($attribute);
        }

        if (! is_database_driver_supported($query->getConnection())) {
            return [$query->clone()->min($attribute), $query->clone()->max($attribute)];
        }

        $minSelectAlias = Str::random();
        $maxSelectAlias = Str::random();

        $column = $query->getGrammar()->wrap($attribute);

        $state = $query->selectRaw("min({$column}) as \"{$minSelectAlias}\", max({$column}) as \"{$maxSelectAlias}\"")->get()[0];

        return [$state->{$minSelectAlias}, $state->{$maxSelectAlias}];
    }

    public function excludeNull(bool | Closure $condition = true): static
    {
        $this->shouldExcludeNull = $condition;

        return $this;
    }

    public function limit(int $length = 100, ?string $end = '...'): static
    {
        parent::limit($length, $end);

        return $this->formatEndpointsIndependently();
    }

    public function money(string | BackedEnum | Closure | null $currency = null, int $divideBy = 0, string | BackedEnum | Closure | null $locale = null, int | Closure | null $decimalPlaces = null): static
    {
        parent::money($currency, $divideBy, $locale, $decimalPlaces);

        return $this->formatEndpointsIndependently();
    }

    public function numeric(int | Closure | null $decimalPlaces = null, string | Closure | ArgumentValue | null $decimalSeparator = ArgumentValue::Default, string | Closure | ArgumentValue | null $thousandsSeparator = ArgumentValue::Default, int | Closure | null $maxDecimalPlaces = null, string | BackedEnum | Closure | null $locale = null): static
    {
        parent::numeric($decimalPlaces, $decimalSeparator, $thousandsSeparator, $maxDecimalPlaces, $locale);

        return $this->formatEndpointsIndependently();
    }

    protected function formatEndpointsIndependently(): static
    {
        $formatStateUsing = $this->formatStateUsing;

        return $this->formatStateUsing(static fn (Range $summarizer, ?array $state): ?array => blank($state) ? null : array_map(
            static fn (mixed $endpoint): ?string => $summarizer->evaluate($formatStateUsing, ['state' => $endpoint]),
            $state,
        ));
    }

    public function minimalDateTimeDifference(string | Closure | null $timezone = null): static
    {
        $this->formatStateUsing(static function (Range $summarizer, array $state) use ($timezone): array {
            if (blank($state[1])) {
                unset($state[1]);
            }

            if (blank($state[0])) {
                unset($state[0]);
            }

            if (count($state) !== 2) {
                return $state;
            }

            $originalFrom = CarbonImmutable::make($state[0]);
            $originalTo = CarbonImmutable::make($state[1]);

            $timezone = $summarizer->evaluate($timezone);
            $column = $summarizer->getColumn();

            if (($timezone === null) && ($column instanceof TextColumn) && ($column->isDateTime() || $column->isTime())) {
                $timezone = FilamentTimezone::get();
            }

            if ($timezone !== null) {
                $originalFrom = $originalFrom->setTimezone($timezone);
                $originalTo = $originalTo->setTimezone($timezone);
            }

            $fromDate = $originalFrom->translatedFormat($defaultDateDisplayFormat = $summarizer->getTable()->getDefaultDateDisplayFormat());
            $toDate = $originalTo->translatedFormat($defaultDateDisplayFormat);

            if ($fromDate !== $toDate) {
                return [$fromDate, $toDate];
            }

            $fromDateTime = $originalFrom->translatedFormat($defaultDateTimeDisplayFormat = $summarizer->getTable()->getDefaultDateTimeDisplayFormat());
            $toDateTime = $originalTo->translatedFormat($defaultDateTimeDisplayFormat);

            if ($fromDateTime === $toDateTime) {
                return [$fromDateTime];
            }

            return [$fromDateTime, $toDateTime];
        });

        return $this;
    }

    public function minimalTextualDifference(): static
    {
        $this->formatStateUsing(static function (array $state): array {
            $originalFrom = trim(strval($state[0]));
            $originalTo = trim(strval($state[1]));

            if (($originalFrom === $originalTo) || blank($originalTo)) {
                unset($state[1]);
            }

            if (blank($originalFrom)) {
                unset($state[0]);
            }

            if (count($state) !== 2) {
                return $state;
            }

            $originalFromCharacters = mb_str_split($originalFrom, 1, 'UTF-8');
            $originalToCharacters = mb_str_split($originalTo, 1, 'UTF-8');

            $from = '';
            $to = '';

            $isFromLonger = (count($originalFromCharacters) > count($originalToCharacters));

            $characterIndex = 0;

            foreach (($isFromLonger ? $originalToCharacters : $originalFromCharacters) as $characterIndex => $character) {
                $fromCharacter = ($isFromLonger ? $originalFromCharacters[$characterIndex] : $character);
                $toCharacter = ($isFromLonger ? $character : $originalToCharacters[$characterIndex]);

                $from .= $fromCharacter;
                $to .= $toCharacter;

                if (Str::lower($fromCharacter) !== Str::lower($toCharacter)) {
                    break;
                }
            }

            if ($from !== $to) {
                return [$from, $to];
            }

            $characterIndex++;

            if ($isFromLonger) {
                $from .= ($originalFromCharacters[$characterIndex] ?? '');
            } else {
                $to .= ($originalToCharacters[$characterIndex] ?? '');
            }

            return [$from, $to];
        });

        return $this;
    }

    public function shouldExcludeNull(): bool
    {
        return (bool) $this->evaluate($this->shouldExcludeNull);
    }

    protected function decorateFormattedState(mixed $state): mixed
    {
        if ($state instanceof Arrayable) {
            $state = $state->toArray();
        }

        if (! is_array($state)) {
            return parent::decorateFormattedState($state);
        }

        if (blank(array_filter($state, filled(...)))) {
            return parent::decorateFormattedState(null);
        }

        return array_map(
            fn (mixed $endpoint): mixed => filled($endpoint) ? parent::decorateFormattedState($endpoint) : $endpoint,
            $state,
        );
    }

    public function toEmbeddedHtml(): string
    {
        $attributes = $this->getExtraAttributeBag()
            ->class(['fi-ta-range-summary']);

        $state = Arr::wrap($this->formatState($this->getState()));
        $from = $state[0] ?? null;
        $to = $state[1] ?? null;

        ob_start(); ?>

        <div <?= $attributes->toHtml() ?>>
            <?php if (filled($label = $this->getLabel())) { ?>
                <span class="fi-ta-range-summary-label<?= $this->isLabelHidden() ? ' fi-sr-only' : '' ?>">
                    <?= e($label) ?>
                </span>
            <?php } ?>

            <?php if (filled($from) || filled($to)) { ?>
                <span>
                    <?= e($from) ?>

                    <?= (filled($from) && filled($to)) ? '-' : '' ?>

                    <?= e($to) ?>
                </span>
            <?php } ?>
        </div>

        <?php return ob_get_clean();
    }
}
