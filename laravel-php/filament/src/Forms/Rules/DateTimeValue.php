<?php

namespace Filament\Forms\Rules;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Context;
use Filament\Forms\Components\DateRangePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\DateTimeState;
use Filament\Localization;
use Illuminate\Contracts\Validation\ValidationRule;

class DateTimeValue implements ValidationRule
{
    public bool $implicit = true;

    public function __construct(
        protected DateTimePicker $picker,
        protected Context $context,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        $picker = $this->picker;
        $context = $this->context;
        $reject = static function (string $rule, ?string $limit = null) use ($picker, $context, $fail): void {
            $message = $picker->getValidationMessages($context)[$rule] ?? null;

            if (in_array($rule, ['min', 'max'], true)) {
                $message ??= Localization::get("filament-forms::components.date_range_picker.validation.{$rule}_days");
                $fail(str_replace(":{$rule}", $limit ?? '', $message));

                return;
            }

            $message === null ? $fail("validation.{$rule}")->translate(['date' => $limit ?? '']) : $fail(str_replace(':date', $limit ?? '', $message));
        };

        $state = $picker->getDateTimeState($context);

        if ($picker instanceof DateRangePicker) {
            $range = DateTimeState::parseRange($value);
            $date = $range['start'] ?? null;
            $end = $range['end'] ?? null;
        } else {
            $date = $state->parse($value);
            $end = $date;
        }

        if ($date === null || $end === null) {
            $reject('date');

            return;
        }

        $min = $picker->getMinDate($context);
        $max = $picker->getMaxDate($context);

        if ($min !== null && $this->compare($date, $min) < 0) {
            $reject('after_or_equal', $picker->getDateLimitForInput($min));

            return;
        }

        if ($max !== null && $this->compare($end, $max) > 0) {
            $reject('before_or_equal', $picker->getDateLimitForInput($max));

            return;
        }

        if ($picker->hasDate($context)) {
            $first = $date->toDateString();
            $last = $end->toDateString();

            if (array_any($picker->getDisabledDates($context), static fn (string $day): bool => $day >= $first && $day <= $last)) {
                $reject('not_in');

                return;
            }
        }

        if ($picker instanceof DateRangePicker) {
            $days = $date->diffInDays($end) + 1;

            if (($minimum = $picker->getMinDays($context)) !== null && $days < $minimum) {
                $reject('min', (string) $minimum);
            } elseif (($maximum = $picker->getMaxDays($context)) !== null && $days > $maximum) {
                $reject('max', (string) $maximum);
            }

            return;
        }

        if (! $picker->isNative($context)) {
            if ($picker->hasTime($context) && (
                $date->hour % max(1, $picker->getHoursStep($context)) ||
                $date->minute % max(1, $picker->getMinutesStep($context)) ||
                ($picker->hasSeconds($context) && $date->second % max(1, $picker->getSecondsStep($context)))
            )) {
                $reject('in');
            }

            return;
        }

        $step = $picker->getStep($context);

        if ($step === null || $step === 'any') {
            return;
        }

        // HTML steps count wall-clock seconds (days for dates) from the minimum, or the Unix epoch.
        $wall = $date->shiftTimezone('UTC');
        $min = $picker->getDateLimitForInput($min);
        $base = $min === null ? 0 : CarbonImmutable::createFromFormat('!' . $picker->getInternalFormat($context), $min, 'UTC')?->getTimestamp();

        if (! $picker->hasDate($context)) {
            $wall = $wall->setDate(1970, 1, 1);
        }

        $milliseconds = ($wall->getTimestamp() - ($base ?? 0)) * 1000 + $wall->millisecond;

        if (! BigDecimal::of($milliseconds)->remainder(BigDecimal::of((string) $step)->multipliedBy($picker->hasTime($context) ? 1000 : 86400000))->isZero()) {
            $reject('in');
        }
    }

    private function compare(CarbonImmutable $value, string $limit): int
    {
        $format = $this->picker->getInternalFormat($this->context);

        if ($limit !== $this->picker->getDateLimitForInput($limit)) {
            return $value->utc()->format($format) <=> CarbonImmutable::parse($limit)->utc()->format($format);
        }

        return $value->format($format) <=> $limit;
    }
}
