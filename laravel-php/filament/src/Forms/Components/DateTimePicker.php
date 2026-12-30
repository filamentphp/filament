<?php

namespace Filament\Forms\Components;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\DateTimeState;
use Filament\Forms\Rules\DateTimeValue;
use Filament\Schemas\Method;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use LogicException;

class DateTimePicker extends Field
{
    use Concerns\CanBeReadOnly;
    use Concerns\HasAffixes;
    use Concerns\HasPlaceholder;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected bool | Closure $hasDate = true;

    protected bool | Closure $hasTime = true;

    protected bool | Closure $hasSeconds = true;

    protected bool | Closure $isNative = true;

    protected bool | Closure $shouldCloseOnDateSelection = false;

    /** @var string | null | Closure(mixed ...): ?string */
    protected string | Closure | null $format = null;

    /** @var string | null | Closure(mixed ...): ?string */
    protected string | Closure | null $displayFormat = null;

    /** @var string | Closure(mixed ...): string */
    protected string | Closure $defaultDateDisplayFormat = 'M j, Y';

    /** @var string | Closure(mixed ...): string */
    protected string | Closure $defaultDateTimeDisplayFormat = 'M j, Y H:i';

    /** @var string | Closure(mixed ...): string */
    protected string | Closure $defaultDateTimeWithSecondsDisplayFormat = 'M j, Y H:i:s';

    /** @var string | Closure(mixed ...): string */
    protected string | Closure $defaultTimeDisplayFormat = 'H:i';

    /** @var string | Closure(mixed ...): string */
    protected string | Closure $defaultTimeWithSecondsDisplayFormat = 'H:i:s';

    /** @var string | null | Closure(mixed ...): ?string */
    protected string | Closure | null $locale = null;

    /** @var string | null | Closure(mixed ...): ?string */
    protected string | Closure | null $timezone = null;

    protected ?int $firstDayOfWeek = null;

    /** @var DateTimeInterface | string | null | Closure(mixed ...): (DateTimeInterface | string | null) */
    protected DateTimeInterface | string | Closure | null $minDate = null;

    /** @var DateTimeInterface | string | null | Closure(mixed ...): (DateTimeInterface | string | null) */
    protected DateTimeInterface | string | Closure | null $maxDate = null;

    protected DateTimeInterface | string | Closure | null $defaultFocusedDate = null;

    /** @var array<DateTimeInterface | string> | Closure(mixed ...): array<DateTimeInterface | string> */
    protected array | Closure $disabledDates = [];

    /** @var int | null | Closure(mixed ...): ?int */
    protected int | Closure | null $hoursStep = null;

    /** @var int | null | Closure(mixed ...): ?int */
    protected int | Closure | null $minutesStep = null;

    /** @var int | null | Closure(mixed ...): ?int */
    protected int | Closure | null $secondsStep = null;

    protected int | float | string | Closure | null $step = null;

    /** @var array<string> | Arrayable<array-key, string> | null | Closure(mixed ...): (array<string> | Arrayable<array-key, string> | null) */
    protected array | Arrayable | Closure | null $datalistOptions = null;

    /** @var View | Htmlable | null | Closure(mixed ...): (View | Htmlable | null) */
    protected View | Htmlable | Closure | null $loadingPlaceholder = null;

    /** @var list<array<string, scalar | null> | Closure> */
    protected array $extraTriggerAttributes = [];

    public function getType(): string
    {
        return 'date-time-picker';
    }

    public function native(bool | Closure $condition = true): static
    {
        $this->isNative = $condition;

        return $this;
    }

    public function isNative(Context $context): bool
    {
        return $this->evaluateBoolean($this->isNative, $context);
    }

    public function date(bool | Closure $condition = true): static
    {
        $this->hasDate = $condition;

        return $this;
    }

    public function hasDate(Context $context): bool
    {
        return $this->evaluateBoolean($this->hasDate, $context);
    }

    public function time(bool | Closure $condition = true): static
    {
        $this->hasTime = $condition;

        return $this;
    }

    public function hasTime(Context $context): bool
    {
        return $this->evaluateBoolean($this->hasTime, $context);
    }

    public function seconds(bool | Closure $condition = true): static
    {
        $this->hasSeconds = $condition;

        return $this;
    }

    public function hasSeconds(Context $context): bool
    {
        return $this->evaluateBoolean($this->hasSeconds, $context);
    }

    public function closeOnDateSelection(bool | Closure $condition = true): static
    {
        $this->shouldCloseOnDateSelection = $condition;

        return $this;
    }

    public function shouldCloseOnDateSelection(Context $context): bool
    {
        return $this->evaluateBoolean($this->shouldCloseOnDateSelection, $context);
    }

    public function format(string | Closure | null $format): static
    {
        $this->format = $format;

        return $this;
    }

    public function getFormat(Context $context): string
    {
        return $this->evaluate($this->format, $context) ?: str_replace('\\T', ' ', $this->getInternalFormat($context));
    }

    public function getInternalFormat(Context $context): string
    {
        if (! $this->hasTime($context)) {
            return 'Y-m-d';
        }

        return ($this->hasDate($context) ? 'Y-m-d\T' : '') . ($this->hasSeconds($context) ? 'H:i:s' : 'H:i');
    }

    public function displayFormat(string | Closure | null $format): static
    {
        $this->displayFormat = $format;

        return $this;
    }

    public function getDisplayFormat(Context $context): string
    {
        return $this->evaluate($this->displayFormat, $context) ?: match (true) {
            ! $this->hasTime($context) => $this->getDefaultDateDisplayFormat($context),
            ! $this->hasDate($context) => $this->hasSeconds($context) ? $this->getDefaultTimeWithSecondsDisplayFormat($context) : $this->getDefaultTimeDisplayFormat($context),
            default => $this->hasSeconds($context) ? $this->getDefaultDateTimeWithSecondsDisplayFormat($context) : $this->getDefaultDateTimeDisplayFormat($context),
        };
    }

    public function defaultDateDisplayFormat(string | Closure $format): static
    {
        $this->defaultDateDisplayFormat = $format;

        return $this;
    }

    public function getDefaultDateDisplayFormat(Context $context): string
    {
        return $this->evaluate($this->defaultDateDisplayFormat, $context);
    }

    public function defaultDateTimeDisplayFormat(string | Closure $format): static
    {
        $this->defaultDateTimeDisplayFormat = $format;

        return $this;
    }

    public function getDefaultDateTimeDisplayFormat(Context $context): string
    {
        return $this->evaluate($this->defaultDateTimeDisplayFormat, $context);
    }

    public function defaultDateTimeWithSecondsDisplayFormat(string | Closure $format): static
    {
        $this->defaultDateTimeWithSecondsDisplayFormat = $format;

        return $this;
    }

    public function getDefaultDateTimeWithSecondsDisplayFormat(Context $context): string
    {
        return $this->evaluate($this->defaultDateTimeWithSecondsDisplayFormat, $context);
    }

    public function defaultTimeDisplayFormat(string | Closure $format): static
    {
        $this->defaultTimeDisplayFormat = $format;

        return $this;
    }

    public function getDefaultTimeDisplayFormat(Context $context): string
    {
        return $this->evaluate($this->defaultTimeDisplayFormat, $context);
    }

    public function defaultTimeWithSecondsDisplayFormat(string | Closure $format): static
    {
        $this->defaultTimeWithSecondsDisplayFormat = $format;

        return $this;
    }

    public function getDefaultTimeWithSecondsDisplayFormat(Context $context): string
    {
        return $this->evaluate($this->defaultTimeWithSecondsDisplayFormat, $context);
    }

    public function timezone(string | Closure | null $timezone): static
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function getTimezone(Context $context): string
    {
        return $this->evaluate($this->timezone, $context) ?? config()->string('app.timezone');
    }

    public function locale(string | Closure | null $locale): static
    {
        $this->locale = $locale;

        return $this;
    }

    public function getLocale(Context $context): string
    {
        return $this->evaluate($this->locale, $context) ?? app()->getLocale();
    }

    public function firstDayOfWeek(?int $day): static
    {
        $this->firstDayOfWeek = $day >= 0 && $day <= 7 ? $day : null;

        return $this;
    }

    public function resetFirstDayOfWeek(): static
    {
        return $this->firstDayOfWeek(null);
    }

    public function weekStartsOnMonday(): static
    {
        return $this->firstDayOfWeek(1);
    }

    public function weekStartsOnSunday(): static
    {
        return $this->firstDayOfWeek(7);
    }

    public function getFirstDayOfWeek(): int
    {
        return $this->firstDayOfWeek ?? 1;
    }

    public function defaultFocusedDate(DateTimeInterface | string | Closure | null $date): static
    {
        $this->defaultFocusedDate = $date;

        return $this;
    }

    public function getDefaultFocusedDate(Context $context): ?string
    {
        $date = $this->evaluate($this->defaultFocusedDate, $context);

        return $date === null ? null : $this->getDateTimeState($context)->fill($date);
    }

    public function minDate(DateTimeInterface | string | Closure | null $date): static
    {
        $this->minDate = $date;

        return $this;
    }

    public function getMinDate(Context $context): ?string
    {
        return $this->getLimit($context, $this->evaluate($this->minDate, $context));
    }

    public function maxDate(DateTimeInterface | string | Closure | null $date): static
    {
        $this->maxDate = $date;

        return $this;
    }

    public function getMaxDate(Context $context): ?string
    {
        return $this->getLimit($context, $this->evaluate($this->maxDate, $context));
    }

    protected function getLimit(Context $context, DateTimeInterface | string | null $date): ?string
    {
        if (blank($date)) {
            return null;
        }

        if (! $this->hasTime($context)) {
            return $date instanceof DateTimeInterface
                ? $date->format('Y-m-d')
                : CarbonImmutable::parse($date, CarbonImmutable::hasRelativeKeywords($date) ? config()->string('app.timezone') : 'UTC')->toDateString();
        }

        $zone = $this->getTimezone($context);
        $zoned = $date instanceof DateTimeInterface || date_parse($date)['is_localtime'];
        $limit = $zoned
            ? CarbonImmutable::parse($date)->setTimezone($zone)
            : CarbonImmutable::parse($date, CarbonImmutable::hasRelativeKeywords($date) ? $zone : 'UTC');

        // Keep the offset for validation when the same clock time occurs twice.
        return $limit->format($this->getInternalFormat($context) . ($zoned && $this->hasDate($context) ? 'P' : ''));
    }

    public function getDateLimitForInput(?string $date): ?string
    {
        return $date === null ? null : preg_replace('/[+-]\d{2}:\d{2}$/D', '', $date);
    }

    /** @param array<DateTimeInterface | string> | Closure $dates */
    public function disabledDates(array | Closure $dates): static
    {
        $this->disabledDates = $dates;

        return $this;
    }

    /** @return list<string> */
    public function getDisabledDates(Context $context): array
    {
        return array_map(static fn (DateTimeInterface | string $date): string => CarbonImmutable::parse($date)->toDateString(), array_values($this->evaluate($this->disabledDates, $context)));
    }

    public function hoursStep(int | Closure | null $hoursStep): static
    {
        $this->hoursStep = $hoursStep;

        return $this;
    }

    public function getHoursStep(Context $context): int
    {
        return $this->evaluate($this->hoursStep, $context) ?? 1;
    }

    public function minutesStep(int | Closure | null $minutesStep): static
    {
        $this->minutesStep = $minutesStep;

        return $this;
    }

    public function getMinutesStep(Context $context): int
    {
        return $this->evaluate($this->minutesStep, $context) ?? 1;
    }

    public function secondsStep(int | Closure | null $secondsStep): static
    {
        $this->secondsStep = $secondsStep;

        return $this;
    }

    public function getSecondsStep(Context $context): int
    {
        return $this->evaluate($this->secondsStep, $context) ?? 1;
    }

    public function step(int | float | string | Closure | null $interval): static
    {
        $this->step = $interval;

        return $this;
    }

    public function getStep(Context $context): int | float | string | null
    {
        $step = $this->evaluate($this->step, $context);

        if (filled($step)) {
            if ($step !== 'any' && (! is_numeric($step) || $step <= 0 || ! is_finite((float) $step))) {
                throw new LogicException('A picker step must be positive or `any`.');
            }

            return $step;
        }

        return match (true) {
            ! $this->hasTime($context) => null,
            ($seconds = $this->getSecondsStep($context)) > 1 => $seconds,
            ($minutes = $this->getMinutesStep($context)) > 1 => $minutes * 60,
            ($hours = $this->getHoursStep($context)) > 1 => $hours * 3600,
            $this->hasSeconds($context) => 1,
            default => null,
        };
    }

    /** @param array<string> | Arrayable<array-key, string> | Closure | null $options */
    public function datalist(array | Arrayable | Closure | null $options): static
    {
        $this->datalistOptions = $options;

        return $this;
    }

    /** @return list<string> | null */
    public function getDatalistOptions(Context $context): ?array
    {
        $options = $this->evaluate($this->datalistOptions, $context);

        return $options === null ? null : array_values($options instanceof Arrayable ? $options->toArray() : $options);
    }

    public function loadingPlaceholder(View | Htmlable | Closure | null $loadingPlaceholder): static
    {
        $this->loadingPlaceholder = $loadingPlaceholder;

        return $this;
    }

    public function getLoadingPlaceholder(Context $context): View | Htmlable | null
    {
        return $this->evaluate($this->loadingPlaceholder, $context);
    }

    /** @param array<string, scalar | null> | Closure $attributes */
    public function extraTriggerAttributes(array | Closure $attributes, bool $merge = false): static
    {
        if (! $merge) {
            $this->extraTriggerAttributes = [];
        }

        $this->extraTriggerAttributes[] = $attributes;

        return $this;
    }

    /** @return array<string, string | true> */
    public function getExtraTriggerAttributes(Context $context): array
    {
        return $this->evaluateAttributes($this->extraTriggerAttributes, $context);
    }

    /** @internal */
    public function getDateTimeState(Context $context): DateTimeState
    {
        $format = $this->getFormat($context);
        $hasTime = $this->hasTime($context);
        $hasDate = $this->hasDate($context);

        if (! $hasDate && ! $hasTime) {
            throw new LogicException('A picker must include a date or time.');
        }

        return app(DateTimeState::class, [
            'hasDate' => $hasDate,
            'hasTime' => $hasTime,
            'hasSeconds' => $this->hasSeconds($context),
            'format' => $format,
            'timezone' => $hasTime || str_contains(preg_replace('/\\\\./s', '', $format) ?? '', 'U') ? $this->getTimezone($context) : config()->string('app.timezone'),
        ]);
    }

    public function hasLocalItemDefault(): bool
    {
        return $this->default === null && parent::hasLocalItemDefault();
    }

    protected function toFilledState(Context $context, mixed $value): mixed
    {
        return $this->getBrowserValue($this->getDateTimeState($context), $value, fromFill: true);
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return $this->getBrowserValue($this->getDateTimeState($context), $value, fromFill: false);
    }

    protected function getBrowserValue(DateTimeState $state, mixed $value, bool $fromFill): mixed
    {
        return $fromFill ? $state->fill($value) : $state->toBrowser($value);
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return $value === '' ? null : $value;
    }

    public function submitValue(Context $context, mixed $value): mixed
    {
        return parent::submitValue($context, $this->getStoredValue($this->getDateTimeState($context), $value));
    }

    protected function getStoredValue(DateTimeState $state, mixed $value): mixed
    {
        $date = $state->parse($value);

        return $date ? $state->store($date) : null;
    }

    protected function getTypeRules(Context $context): array
    {
        return [app(DateTimeValue::class, ['picker' => $this, 'context' => $context])];
    }

    public function getJsonSchema(bool $isRequired): array
    {
        return ['type' => 'string'];
    }

    protected function getDisplayText(Context $context, mixed $value): ?string
    {
        return $this->getDateTimeState($context)->display($value, $this->getDisplayFormat($context), $this->getLocale($context));
    }

    public function getMethods(): array
    {
        return [...parent::getMethods(), 'format' => Method::make(fn (Context $context, array $arguments): ?string => $this->getDisplayText($context, $arguments['value'] ?? null))];
    }

    public function getProps(Context $context): array
    {
        $entry = $context->getResolvedComponent();
        $readOnly = $this->isReadOnly($context);
        $native = $this->isNative($context);
        $value = $context->get($this->getName());
        $placeholder = $native ? null : $this->getLoadingPlaceholder($context);
        $min = $this->getMinDate($context);
        $max = $this->getMaxDate($context);
        $minimum = $this->getDateLimitForInput($min);
        $maximum = $this->getDateLimitForInput($max);
        // A native input can't order repeated times by instant. The server still enforces both bounds and the step.
        $omitMinimum = $native && $min !== null && $min !== $minimum && $this->getDateTimeState($context)->isRepeated($min);
        $omitMaximum = $native && $max !== null && $max !== $maximum && $this->getDateTimeState($context)->isRepeated($max);
        $canSuggest = $native && $this->datalistOptions !== null
            && (! $readOnly || $this->isReadOnly instanceof Expression)
            && ! ($entry?->tree->isDisabled || ($entry?->isServerDisabled($context, $context->state) ?? $this->isDisabled($context)));

        return [
            ...parent::getProps($context),
            ...$this->getAffixProps($context),
            'placeholder' => $this->getPlaceholder($context),
            'readOnly' => $readOnly,
            'native' => $native,
            'date' => $this->hasDate($context),
            'time' => $this->hasTime($context),
            'seconds' => $this->hasSeconds($context),
            'minDate' => $omitMinimum ? null : $minimum,
            'maxDate' => $omitMaximum ? null : $maximum,
            ...($native ? [
                'datalist' => $canSuggest ? ($this->getDatalistOptions($context) ?? []) : [],
                'step' => $omitMinimum ? 'any' : $this->getStep($context),
            ] : [
                'locale' => $this->getLocale($context),
                'displayValue' => $value,
                'displayText' => $this->getDisplayText($context, $value),
                'firstDayOfWeek' => $this->getFirstDayOfWeek(),
                'disabledDates' => $this->getDisabledDates($context),
                'defaultFocusedDate' => $this->getDefaultFocusedDate($context),
                'closeOnDateSelection' => $this->shouldCloseOnDateSelection($context),
                'hoursStep' => $this->getHoursStep($context),
                'minutesStep' => $this->getMinutesStep($context),
                'secondsStep' => $this->getSecondsStep($context),
                'loadingPlaceholder' => $placeholder instanceof View ? $placeholder->render() : $placeholder?->toHtml(),
                ...(($attributes = $this->getExtraTriggerAttributes($context)) ? ['extraTriggerAttributes' => $attributes] : []),
            ]),
        ];
    }
}
