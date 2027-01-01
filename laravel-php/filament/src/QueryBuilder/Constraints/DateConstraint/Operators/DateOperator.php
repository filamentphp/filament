<?php

namespace Filament\QueryBuilder\Constraints\DateConstraint\Operators;

use Carbon\AbstractTranslator;
use Carbon\CarbonImmutable;
use Filament\Expression;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Localization;
use Filament\QueryBuilder\Constraints\DateConstraint;
use Filament\QueryBuilder\Constraints\DateConstraint\DateUnit;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Matches a half-open range of dates or times. Inverse rules match values outside it.
 */
abstract class DateOperator extends Operator
{
    protected const bool ONLY_ADDS_WHERE_CLAUSES = true;

    private const array PRESETS = [
        'past_decade' => [false, 'subYearsNoOverflow', 10],
        'past_5_years' => [false, 'subYearsNoOverflow', 5],
        'past_2_years' => [false, 'subYearsNoOverflow', 2],
        'past_year' => [false, 'subYearsNoOverflow', 1],
        'past_6_months' => [false, 'subMonthsNoOverflow', 6],
        'past_quarter' => [false, 'subQuartersNoOverflow', 1],
        'past_month' => [false, 'subMonthsNoOverflow', 1],
        'past_2_weeks' => [false, 'subWeeks', 2],
        'past_week' => [false, 'subWeeks', 1],
        'past_hour' => [true, 'subHours', 1],
        'past_minute' => [true, 'subMinutes', 1],
        'this_decade' => [false, 'startOfDecade'],
        'this_year' => [false, 'startOfYear'],
        'this_quarter' => [false, 'startOfQuarter'],
        'this_month' => [false, 'startOfMonth'],
        'today' => [false, 'startOfDay'],
        'this_hour' => [true, 'startOfHour'],
        'this_minute' => [true, 'startOfMinute'],
        'next_minute' => [true, 'addMinutes', 1],
        'next_hour' => [true, 'addHours', 1],
        'next_week' => [false, 'addWeeks', 1],
        'next_2_weeks' => [false, 'addWeeks', 2],
        'next_month' => [false, 'addMonthsNoOverflow', 1],
        'next_quarter' => [false, 'addQuartersNoOverflow', 1],
        'next_6_months' => [false, 'addMonthsNoOverflow', 6],
        'next_year' => [false, 'addYearsNoOverflow', 1],
        'next_2_years' => [false, 'addYearsNoOverflow', 2],
        'next_5_years' => [false, 'addYearsNoOverflow', 5],
        'next_decade' => [false, 'addYearsNoOverflow', 10],
    ];

    private const array UNITS = [
        'second' => ['Seconds', 1],
        'minute' => ['Minutes', 60],
        'hour' => ['Hours', 3_600],
        'day' => ['Days', 86_400],
        'week' => ['Weeks', 604_800],
        'month' => ['MonthsNoOverflow', 2_629_746],
        'quarter' => ['QuartersNoOverflow', 7_889_238],
        'year' => ['YearsNoOverflow', 31_556_952],
    ];

    /**
     * The first matching value and the first value after the range, in the storage time zone. `null` leaves a side open.
     *
     * @return array{?CarbonImmutable, ?CarbonImmutable}
     */
    abstract protected function getRange(): array;

    /** @return array<string, string> */
    abstract protected function getSummaryParameters(): array;

    protected function getDefaultSummary(): string
    {
        if ($this->translationKey === null) {
            return parent::getDefaultSummary() . ' ' . implode(' ', $this->getSummaryParameters());
        }

        return Localization::get($this->translationKey . ($this->isInverse() ? '.summary.inverse' : '.summary.direct'), [
            'attribute' => $this->getConstraint()->getAttributeLabel(),
            ...$this->getSummaryParameters(),
        ]);
    }

    public function validatedSettings(array $input): array
    {
        $settings = parent::validatedSettings($input);
        $operator = (clone $this)->settings($settings);

        if (! $operator->isInRange()) {
            $field = match (true) {
                ($settings['mode'] ?? null) !== 'relative' => 'date',
                ($settings['preset'] ?? null) === 'custom' => 'relative_value',
                default => 'preset',
            };

            throw ValidationException::withMessages([$field => Localization::get('filament-query-builder::validation.date.range')]);
        }

        return $settings;
    }

    public function describe(): array
    {
        return ['range' => array_combine(['from', 'until'], array_map(fn (?CarbonImmutable $bound): ?string => match (true) {
            $bound === null => null,
            $this->hasTime() => $bound->toIso8601String(),
            default => $bound->toDateString(),
        }, $this->getRange()))];
    }

    public function apply(Builder $query, string $qualifiedColumn): Builder
    {
        [$from, $until] = array_map(fn (?CarbonImmutable $bound): ?string => match (true) {
            $bound === null => null,
            $this->hasTime() => $query->getModel()->fromDateTime($bound),
            default => $bound->toDateString(),
        }, $this->getRange());

        if ($this->isInverse()) {
            match (true) {
                ($from !== null) && ($until !== null) => $query->where($qualifiedColumn, '<', $from)->orWhere($qualifiedColumn, '>=', $until),
                $from !== null => $query->where($qualifiedColumn, '<', $from),
                $until !== null => $query->where($qualifiedColumn, '>=', $until),
                // The range covers every date, so its opposite matches nothing.
                default => $query->whereRaw('0 = 1'),
            };

            return $query;
        }

        match (true) {
            ($from !== null) && ($until !== null) => $query->where($qualifiedColumn, '>=', $from)->where($qualifiedColumn, '<', $until),
            $from !== null => $query->where($qualifiedColumn, '>=', $from),
            $until !== null => $query->where($qualifiedColumn, '<', $until),
            default => $query->whereNotNull($qualifiedColumn),
        };

        return $query;
    }

    protected function hasTime(): bool
    {
        $constraint = $this->getConstraint();

        return $constraint instanceof DateConstraint && $constraint->hasTime();
    }

    protected function getTimezone(): string
    {
        $constraint = $this->getConstraint();

        return $constraint instanceof DateConstraint ? $constraint->getTimezone() : config()->string('app.timezone');
    }

    /** Midnight at the start of a calendar day in the constraint's time zone, or `null` after the year 9999. */
    protected function startOfDay(int $year, int $month = 1, int $day = 1): ?CarbonImmutable
    {
        if ($year > 9999) {
            return null;
        }

        if (! $this->hasTime()) {
            return static::calendarDate($year, $month, $day);
        }

        return static::calendarDate($year, $month, $day, $this->getTimezone())->setTimezone(config()->string('app.timezone'));
    }

    protected static function calendarDate(int $year, int $month = 1, int $day = 1, string $timezone = 'UTC'): CarbonImmutable
    {
        return new CarbonImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day), $timezone);
    }

    /** A validated setting that the operator's form requires. */
    protected function getRequiredSetting(string $key): string
    {
        $value = $this->getSettings()[$key] ?? null;

        return (is_string($value) || is_int($value)) ? (string) $value : throw new LogicException("The date operator needs a [{$key}] setting.");
    }

    protected function nextDay(CarbonImmutable $date): ?CarbonImmutable
    {
        $next = $date->addDay();

        return $this->startOfDay($next->year, $next->month, $next->day);
    }

    /**
     * The selected calendar date, or the selected time in the storage time zone.
     *
     * @return array{CarbonImmutable, bool}
     */
    protected function getPoint(): array
    {
        $settings = $this->getSettings();

        if (($settings['mode'] ?? null) !== 'relative') {
            return $this->hasTime()
                ? [CarbonImmutable::parse($this->getRequiredSetting('date'), config()->string('app.timezone')), true]
                : [CarbonImmutable::parse($this->getRequiredSetting('date'), 'UTC'), false];
        }

        $now = CarbonImmutable::now($this->getTimezone())->startOfSecond();
        $preset = $this->getRequiredSetting('preset');

        if ($preset === 'custom') {
            $unit = DateUnit::from($this->getRequiredSetting('relative_unit'));
            [$method, $seconds] = self::UNITS[$unit->value];
            $value = (int) $this->getRequiredSetting('relative_value');

            // Keep Carbon from wrapping huge offsets back into range.
            if ($value * $seconds > 10_000 * self::UNITS['year'][1]) {
                return [static::calendarDate(10_000), false];
            }

            $date = $now->{($this->getRequiredSetting('tense') === 'future' ? 'add' : 'sub') . $method}($value);
            $isInstant = $unit->isTimeUnit();
        } else {
            [$isInstant, $method] = self::PRESETS[$preset] ?? throw new LogicException("Unknown date preset [{$preset}].");
            $date = $now->{$method}(...array_slice(self::PRESETS[$preset], 2));
        }

        return $isInstant
            ? [$date->setTimezone(config()->string('app.timezone')), true]
            : [$date->shiftTimezone('UTC')->startOfDay(), false];
    }

    protected function isInRange(): bool
    {
        [$point] = $this->getPoint();

        return ($point->year >= 1) && ($point->year <= 9999);
    }

    protected function formatDate(CarbonImmutable $date, bool $withTime): string
    {
        return static::translatedFormat($withTime ? $date->setTimezone($this->getTimezone()) : $date, $withTime ? 'D, M j, Y H:i:s' : 'M j, Y');
    }

    /**
     * Formats a date in the request's locale, falling back to English for locales Carbon can't translate.
     *
     * @internal
     */
    public static function translatedFormat(CarbonImmutable $date, string $format): string
    {
        $date = Carbon::instance($date);
        $date->locale(app()->getLocale());
        $translator = $date->getLocalTranslator();

        if (($translator instanceof AbstractTranslator) && ! $translator->getMessages()) {
            $date->locale('en');
        }

        return $date->translatedFormat($format);
    }

    /** @return list<Component> */
    protected function getPointFormSchema(): array
    {
        $hasTime = $this->hasTime();
        $isRelative = Expression::state('mode')->is('relative');
        $label = static fn (string $key): string => Localization::get("filament-query-builder::query-builder.operators.date.{$key}");
        $presets = array_filter(array_keys(self::PRESETS), static fn (string $preset): bool => $hasTime || ! self::PRESETS[$preset][0]);
        $units = array_filter(DateUnit::cases(), static fn (DateUnit $unit): bool => $hasTime || ! $unit->isTimeUnit());

        return [
            Select::make('mode')
                ->label($label('form.mode.label'))
                ->options([
                    'absolute' => $label('form.mode.options.absolute'),
                    'relative' => $label('form.mode.options.relative'),
                ])
                ->selectablePlaceholder(false)
                ->default('absolute'),
            ($hasTime ? DateTimePicker::make('date')->timezone($this->getTimezone()) : DatePicker::make('date'))
                ->label($label('form.date.label'))
                ->hidden($isRelative)
                ->required(),
            Select::make('preset')
                ->label($label('form.preset.label'))
                ->options(array_combine([...$presets, 'custom'], array_map(static fn (string $preset): string => $label("presets.{$preset}"), [...$presets, 'custom'])))
                ->selectablePlaceholder(false)
                ->default('past_month')
                ->hidden($isRelative->not())
                ->required(),
            Grid::make(2)
                ->schema([
                    Select::make('tense')
                        ->label($label('form.tense.label'))
                        ->options([
                            'past' => $label('form.tense.options.past'),
                            'future' => $label('form.tense.options.future'),
                        ])
                        ->selectablePlaceholder(false)
                        ->default('past')
                        ->required()
                        ->columnSpanFull(),
                    TextInput::make('relative_value')
                        ->label($label('form.relative_value.label'))
                        ->integer()
                        ->minValue(1)
                        ->default(1)
                        ->required(),
                    Select::make('relative_unit')
                        ->label($label('form.relative_unit.label'))
                        ->options(array_combine(array_map(static fn (DateUnit $unit): string => $unit->value, $units), array_map(static fn (DateUnit $unit): string => $unit->getLabel(), $units)))
                        ->selectablePlaceholder(false)
                        ->default(DateUnit::Day->value)
                        ->required(),
                ])
                ->hidden($isRelative->not()->or(Expression::state('preset')->isNot('custom'))),
        ];
    }

    /** @return array<string, string> */
    protected function getPointSummaryParameters(): array
    {
        [$point, $isInstant] = $this->getPoint();

        return ['date' => $this->formatDate($point, $isInstant)];
    }
}
