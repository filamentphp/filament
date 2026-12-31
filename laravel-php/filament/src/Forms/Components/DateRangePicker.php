<?php

namespace Filament\Forms\Components;

use Closure;
use DateTimeInterface;
use Filament\Context;
use Filament\Forms\DateTimeState;
use Filament\Forms\Enums\DateRangePreset;
use LogicException;
use stdClass;

/**
 * @phpstan-type Presets array<DateRangePreset | array{DateTimeInterface | string, DateTimeInterface | string} | Closure>
 */
class DateRangePicker extends DatePicker
{
    protected bool | Closure $shouldCloseOnDateSelection = true;

    /** @var bool | Presets | Closure(mixed ...): (bool | Presets) */
    protected bool | array | Closure $presets = false;

    /** @var int | null | Closure(mixed ...): ?int */
    protected int | Closure | null $minDays = null;

    /** @var int | null | Closure(mixed ...): ?int */
    protected int | Closure | null $maxDays = null;

    public function getType(): string
    {
        return 'date-range-picker';
    }

    public function isNative(Context $context): bool
    {
        return false;
    }

    public function hasDate(Context $context): bool
    {
        return true;
    }

    /** @param bool | Presets | Closure $presets */
    public function presets(bool | array | Closure $presets = true): static
    {
        $this->presets = $presets;

        return $this;
    }

    public function validate(): void
    {
        if (is_array($this->presets)) {
            $this->getPresetOptions($this->presets);
        }
    }

    /** @return list<string | array{label: string, start: string, end: string}> */
    public function getPresets(Context $context): array
    {
        $presets = $this->evaluate($this->presets, $context);

        if (is_bool($presets)) {
            return $presets ? array_column(DateRangePreset::cases(), 'value') : [];
        }

        return $this->getPresetOptions($presets, $context);
    }

    /**
     * @param  Presets  $presets
     * @return list<string | array{label: string, start: string, end: string}>
     */
    protected function getPresetOptions(array $presets, ?Context $context = null): array
    {
        $options = [];

        foreach ($presets as $label => $preset) {
            if ($preset instanceof DateRangePreset) {
                $options[] = $preset->value;

                continue;
            }

            if ($preset instanceof Closure && $context === null) {
                continue;
            }

            $dates = $context ? $this->evaluate($preset, $context) : $preset;

            if (! is_string($label) || blank($label) || ! is_array($dates) || ! array_is_list($dates) || count($dates) !== 2) {
                throw new LogicException('A custom date range preset needs a label and a pair of dates.');
            }

            [$start, $end] = array_map(static fn (mixed $date): mixed => $date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date, $dates);

            if (! is_string($start) || ! is_string($end) || ! DateTimeState::parseRange(['start' => $start, 'end' => $end])) {
                throw new LogicException("The [{$label}] preset needs valid dates in chronological order.");
            }

            $options[] = ['label' => $label, 'start' => $start, 'end' => $end];
        }

        return $options;
    }

    public function minDays(int | Closure | null $days): static
    {
        $this->minDays = $days;

        return $this;
    }

    public function getMinDays(Context $context): ?int
    {
        return $this->evaluate($this->minDays, $context);
    }

    public function maxDays(int | Closure | null $days): static
    {
        $this->maxDays = $days;

        return $this;
    }

    public function getMaxDays(Context $context): ?int
    {
        return $this->evaluate($this->maxDays, $context);
    }

    protected function getBrowserValue(DateTimeState $state, mixed $value, bool $fromFill): mixed
    {
        $value = $value instanceof stdClass ? (array) $value : $value;

        if (! is_array($value) || count($value) !== 2 || ! isset($value['start'], $value['end'])) {
            return null;
        }

        $range = array_map(fn (mixed $date): mixed => parent::getBrowserValue($state, $date, $fromFill), $value);

        return DateTimeState::parseRange($range) ? $range : null;
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return $value;
    }

    protected function getStoredValue(DateTimeState $state, mixed $value): mixed
    {
        $range = DateTimeState::parseRange($value);

        return $range ? array_map($state->store(...), $range) : null;
    }

    protected function getDisplayText(Context $context, mixed $value): ?string
    {
        $state = $this->getDateTimeState($context);
        $range = DateTimeState::parseRange($value);

        if (! $range) {
            return null;
        }

        $format = $this->getDisplayFormat($context);
        $locale = $this->getLocale($context);

        return $state->display($range['start'], $format, $locale) . ' – ' . $state->display($range['end'], $format, $locale);
    }

    public function getJsonSchema(bool $isRequired): array
    {
        $date = ['type' => 'string', 'format' => 'date'];

        return [
            'type' => 'object',
            'properties' => ['start' => $date, 'end' => $date],
            'required' => ['start', 'end'],
            'additionalProperties' => false,
        ];
    }

    public function getProps(Context $context): array
    {
        return [
            ...parent::getProps($context),
            'presets' => $this->getPresets($context),
            'minDays' => $this->getMinDays($context),
            'maxDays' => $this->getMaxDays($context),
        ];
    }
}
