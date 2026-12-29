import {
    addDays,
    clampDate,
    daysBetween,
    startOfMonth,
    startOfWeek,
    todayDate,
    weekdayNames,
} from '@ui-sdk/core/date'
import {
    Calendar,
    CalendarDay,
    CalendarGrid,
    CalendarHeading,
    CalendarMonthSelect,
    CalendarNext,
    CalendarPrevious,
    CalendarWeekday,
    createCalendarController,
} from '@ui-sdk/react/calendar'
import { FieldControl } from '@ui-sdk/react/field'
import { Popover, PopoverContent, PopoverTrigger } from '@ui-sdk/react/popover'
import { Fragment, useEffect, useRef, useState } from 'react'

import type {
    DateRangePickerFieldProps,
    DateRangePreset,
    DateTimePickerFieldProps,
    FormValue,
} from '../core/contract'
import { useComponentMethod, type useField } from './component-methods'
import { useFieldAutofocus } from './field-wrapper'
import { Icon } from './icon'
import { withInputAttributes } from './input-attributes'
import { type Translate, useTranslations } from './translations'

type Picker =
    | Extract<DateTimePickerFieldProps, { native: false }>
    | DateRangePickerFieldProps
type Selection = Picker['displayValue']

function selection(value: FormValue): Selection {
    if (typeof value === 'string') return value || null
    if (
        value &&
        typeof value === 'object' &&
        !Array.isArray(value) &&
        typeof value.start === 'string' &&
        typeof value.end === 'string'
    )
        return { start: value.start, end: value.end }
    return null
}

function presetRange(
    preset: DateRangePreset,
    today: string,
    firstDay: number,
    t: Translate,
) {
    if (typeof preset !== 'string') return preset
    const yesterday = addDays(today, -1)
    const previous = addDays(startOfMonth(today), -1)
    const [start, end, key] = {
        today: [today, today, 'today'],
        yesterday: [yesterday, yesterday, 'yesterday'],
        weekToDate: [startOfWeek(today, firstDay), today, 'week_to_date'],
        pastSevenDays: [addDays(today, -6), today, 'past_seven_days'],
        pastThirtyDays: [addDays(today, -29), today, 'past_thirty_days'],
        monthToDate: [startOfMonth(today), today, 'month_to_date'],
        previousMonth: [startOfMonth(previous), previous, 'previous_month'],
        yearToDate: [`${today.slice(0, 4)}-01-01`, today, 'year_to_date'],
    }[preset]
    return {
        start,
        end,
        label: t(`filament-forms::components.date_range_picker.presets.${key}`),
    }
}

function Clock({
    props,
    value,
    change,
}: {
    props: Picker
    value: string
    change: (clock: string) => void
}) {
    const t = useTranslations()
    const units = ['hour', 'minute', 'second'].slice(0, props.seconds ? 3 : 2)
    const [time, fraction] = value.split('.')
    const parts = time.split(':')
    if (props.seconds && parts.length === 2) parts.push('00')
    return (
        <div dir="ltr" className="fi-fo-date-time-picker-time-inputs">
            {units.map((unit, index) => {
                const part = parts[index] ?? '00'
                return (
                    <Fragment key={unit}>
                        {index > 0 && (
                            <span className="fi-fo-date-time-picker-time-input-separator">
                                :
                            </span>
                        )}
                        <input
                            aria-label={t(
                                `filament-forms::components.date_time_picker.${unit}_input.label`,
                            )}
                            type="number"
                            inputMode="numeric"
                            min={0}
                            max={index ? 59 : 23}
                            step={
                                [
                                    props.hoursStep,
                                    props.minutesStep,
                                    props.secondsStep,
                                ][index]
                            }
                            value={part}
                            onFocus={(event) => event.currentTarget.select()}
                            onChange={(event) => {
                                const input = event.currentTarget
                                if (
                                    !input.value ||
                                    input.validity.rangeOverflow ||
                                    input.validity.rangeUnderflow ||
                                    !Number.isInteger(input.valueAsNumber)
                                )
                                    return
                                const next = [...parts]
                                next[index] = String(
                                    input.valueAsNumber,
                                ).padStart(2, '0')
                                change(
                                    next.join(':') +
                                        (fraction ? `.${fraction}` : ''),
                                )
                            }}
                        />
                    </Fragment>
                )
            })}
        </div>
    )
}

function PickerPanel({
    props,
    value,
    change,
}: {
    props: Picker
    value: Selection
    change: (value: Selection, selected: boolean) => void
}) {
    const t = useTranslations()
    const [calendar] = useState(() => createCalendarController())
    const range = 'presets' in props ? props : null
    const [wide, setWide] = useState(
        () => window.matchMedia('(min-width: 48rem)').matches,
    )
    useEffect(() => {
        const media = window.matchMedia('(min-width: 48rem)')
        const update = () => setWide(media.matches)
        media.addEventListener('change', update)
        return () => media.removeEventListener('change', update)
    }, [])
    const twoMonths = range && wide
    const today = todayDate()
    const firstDay = props.firstDayOfWeek % 7
    const locale = props.locale.replaceAll('_', '-')
    // Some languages, including Arabic, use full names even for short weekdays.
    const narrow =
        props.date &&
        weekdayNames(locale, 'two-letter').some((name) => name.length > 4)
    const min = props.date ? props.minDate?.slice(0, 10) : undefined
    const max = props.date ? props.maxDate?.slice(0, 10) : undefined
    const local =
        typeof value === 'string' ? value.replace(/[+-]\d\d:\d\d$/, '') : ''
    const date =
        typeof value === 'object'
            ? value?.start
            : props.date
              ? local.slice(0, 10)
              : null
    const focus = clampDate(
        date || props.defaultFocusedDate?.slice(0, 10) || today,
        min,
        max,
    )
    const clock =
        (props.date ? local.split('T')[1] : local) ||
        (props.seconds ? '00:00:00' : '00:00')
    const [month, setMonth] = useState(focus.slice(0, 7))
    const [initialFocus] = useState(focus)
    useEffect(() => {
        if (!props.date) return
        const frame = requestAnimationFrame(() => calendar.focus(initialFocus))
        return () => cancelAnimationFrame(frame)
    }, [calendar, initialFocus, props.date])

    const header = (offset: number, label: string) => (
        <div className="fi-fo-date-time-picker-panel-header">
            {offset === 0 && (
                <CalendarPrevious
                    aria-label={t(
                        'filament-forms::components.date_time_picker.actions.previous_month.label',
                    )}
                >
                    <Icon
                        alias="forms::components.date-time-picker.previous-month"
                        size="sm"
                    />
                </CalendarPrevious>
            )}
            {offset === 0 ? (
                <>
                    <CalendarMonthSelect
                        className="fi-fo-date-time-picker-month-select"
                        aria-label={t(
                            'filament-forms::components.date_time_picker.month_select.label',
                        )}
                    />
                    <input
                        className="fi-fo-date-time-picker-year-input"
                        type="number"
                        inputMode="numeric"
                        min={Number(min?.slice(0, 4) ?? 1)}
                        max={Number(max?.slice(0, 4) ?? 9999)}
                        aria-label={t(
                            'filament-forms::components.date_time_picker.year_input.label',
                        )}
                        key={month.slice(0, 4)}
                        defaultValue={month.slice(0, 4)}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault()
                                event.currentTarget.blur()
                                requestAnimationFrame(() => calendar.focus())
                            }
                        }}
                        onBlur={(event) => {
                            const input = event.currentTarget
                            if (input.value && input.validity.valid)
                                setMonth(
                                    clampDate(
                                        `${String(input.valueAsNumber).padStart(4, '0')}-${month.slice(5)}-01`,
                                        min,
                                        max,
                                    ).slice(0, 7),
                                )
                            else input.value = month.slice(0, 4)
                        }}
                    />
                </>
            ) : (
                label
            )}
            {(!twoMonths || offset === 1) && (
                <CalendarNext
                    aria-label={t(
                        'filament-forms::components.date_time_picker.actions.next_month.label',
                    )}
                >
                    <Icon
                        alias="forms::components.date-time-picker.next-month"
                        size="sm"
                    />
                </CalendarNext>
            )}
        </div>
    )

    return (
        <>
            {!!range?.presets.length && (
                <div className="fi-fo-date-range-picker-presets">
                    {range.presets.map((preset) => {
                        const { start, end, label } = presetRange(
                            preset,
                            today,
                            firstDay,
                            t,
                        )
                        const days = daysBetween(start, end) + 1
                        const disabled = !!(
                            (min && start < min) ||
                            (max && end > max) ||
                            days < (range.minDays ?? 1) ||
                            days > (range.maxDays ?? Infinity) ||
                            props.disabledDates.some(
                                (day) => day >= start && day <= end,
                            )
                        )
                        return (
                            <button
                                key={`${label}:${start}:${end}`}
                                type="button"
                                disabled={disabled}
                                aria-pressed={
                                    typeof value === 'object' &&
                                    value?.start === start &&
                                    value.end === end
                                }
                                onClick={() => {
                                    calendar.setValue([start, end])
                                    calendar.focus(start)
                                }}
                            >
                                {label}
                            </button>
                        )
                    })}
                </div>
            )}
            <div>
                {props.date && (
                    <Calendar
                        controller={calendar}
                        mode={range ? 'range' : 'single'}
                        months={twoMonths ? 2 : 1}
                        locale={locale}
                        weekStartsOn={firstDay}
                        weekdayFormat={narrow ? 'narrow' : 'two-letter'}
                        showOutsideDays={false}
                        month={month}
                        onMonthChange={setMonth}
                        min={min}
                        max={max}
                        minDays={range?.minDays ?? undefined}
                        maxDays={range?.maxDays ?? undefined}
                        unavailable={props.disabledDates}
                        value={
                            typeof value === 'object' && value
                                ? [value.start, value.end]
                                : date || null
                        }
                        onValueChange={(next) => {
                            if (typeof next === 'string') {
                                const time =
                                    !local && min === next
                                        ? (props.minDate?.split('T')[1] ??
                                          clock)
                                        : clock
                                change(
                                    props.time ? `${next}T${time}` : next,
                                    true,
                                )
                            } else if (next)
                                change({ start: next[0], end: next[1] }, true)
                        }}
                    >
                        <CalendarHeading className="fi-fo-date-time-picker-calendar-description" />
                        <div className="fi-fo-date-time-picker-months">
                            {(twoMonths ? [0, 1] : [0]).map((offset) => (
                                <CalendarGrid
                                    key={offset}
                                    offset={offset}
                                    className="fi-fo-date-time-picker-calendar"
                                    render={(attributes, grid) => (
                                        <div>
                                            {header(offset, grid.label)}
                                            <table {...attributes} />
                                        </div>
                                    )}
                                >
                                    {(grid) => (
                                        <>
                                            <thead>
                                                <tr className="fi-fo-date-time-picker-calendar-header">
                                                    {grid.weekdays.map(
                                                        (_, index) => (
                                                            <CalendarWeekday
                                                                key={
                                                                    (firstDay +
                                                                        index) %
                                                                    7
                                                                }
                                                                index={index}
                                                                className="fi-fo-date-time-picker-calendar-header-day"
                                                            />
                                                        ),
                                                    )}
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {grid.weeks.map((week) => (
                                                    <tr
                                                        key={week[0].date}
                                                        className="fi-fo-date-time-picker-calendar-week"
                                                    >
                                                        {week.map((cell) =>
                                                            cell.hidden ? (
                                                                <td
                                                                    key={
                                                                        cell.date
                                                                    }
                                                                />
                                                            ) : (
                                                                <CalendarDay
                                                                    key={
                                                                        cell.date
                                                                    }
                                                                    value={
                                                                        cell.date
                                                                    }
                                                                    className="fi-fo-date-time-picker-calendar-day"
                                                                />
                                                            ),
                                                        )}
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </>
                                    )}
                                </CalendarGrid>
                            ))}
                        </div>
                    </Calendar>
                )}
                {props.time && (
                    <Clock
                        props={props}
                        value={clock}
                        change={(time) =>
                            change(
                                props.date ? `${date || focus}T${time}` : time,
                                false,
                            )
                        }
                    />
                )}
            </div>
        </>
    )
}

export function CustomPicker({
    props,
    field,
    className,
}: {
    props: Picker & { componentKey: string }
    field: ReturnType<typeof useField>
    className: string
}) {
    const t = useTranslations()
    const [open, setOpen] = useState(false)
    const trigger = useRef<HTMLButtonElement>(null)
    useFieldAutofocus(props.autofocus, field.id)
    const { call } = useComponentMethod(props.componentKey)
    const value = selection(field.value)
    const raw =
        typeof value === 'string'
            ? value
            : value
              ? `${value.start} – ${value.end}`
              : ''
    const initial =
        value === props.displayValue ||
        (value &&
            typeof value === 'object' &&
            typeof props.displayValue === 'object' &&
            value.start === props.displayValue?.start &&
            value.end === props.displayValue.end)
    const [formatted, setFormatted] = useState<{ raw: string; text: string }>()
    const format = useRef(call)
    useEffect(() => {
        format.current = call
    }, [call])
    const current = field.value
    useEffect(() => {
        if (!raw || initial) return
        const controller = new AbortController()
        const timer = setTimeout(() => {
            format
                .current<string | null>(
                    'format',
                    { value: current },
                    controller.signal,
                )
                .then((text) => {
                    if (text && !controller.signal.aborted)
                        setFormatted({ raw, text })
                })
                .catch(() => {
                    /* Keep the editable value visible when formatting fails. */
                })
        }, 100)
        return () => {
            clearTimeout(timer)
            controller.abort()
        }
    }, [initial, raw, current, props.locale, props.componentKey])
    const text = initial
        ? (props.displayText ?? raw)
        : formatted?.raw === raw
          ? formatted.text
          : raw
    const placeholder =
        props.placeholder ??
        t(
            'presets' in props
                ? 'filament-forms::components.date_range_picker.placeholder'
                : !props.date
                  ? 'filament-forms::components.date_time_picker.time_placeholder'
                  : props.time
                    ? 'filament-forms::components.date_time_picker.date_time_placeholder'
                    : 'filament-forms::components.date_time_picker.placeholder',
        )
    const editable = !props.disabled && !props.readOnly
    function clear() {
        field.commit(null)
        setOpen(false)
        trigger.current?.focus()
    }
    return (
        <Popover
            open={editable && open}
            onOpenChange={(next) => setOpen(editable && next)}
        >
            <FieldControl
                render={<PopoverTrigger ref={trigger} />}
                {...withInputAttributes(
                    props.extraInputAttributes,
                    withInputAttributes(props.extraTriggerAttributes, {
                        id: field.id,
                        disabled: props.disabled,
                        'aria-disabled': props.readOnly || undefined,
                        className: [
                            className,
                            'fi-fo-date-time-picker-trigger',
                            'fi-fo-date-time-picker-display-text-input',
                        ].join(' '),
                    }),
                )}
                onKeyDown={(event) => {
                    if (!editable) return
                    if (['Delete', 'Backspace'].includes(event.key)) {
                        event.preventDefault()
                        clear()
                    }
                    if (event.key === 'ArrowDown') {
                        event.preventDefault()
                        setOpen(true)
                    }
                }}
            >
                <span data-placeholder={!text || undefined}>
                    {text || placeholder}
                </span>
                <Icon
                    alias={
                        props.date
                            ? 'forms::components.date-time-picker.calendar'
                            : 'forms::components.date-time-picker.clock'
                    }
                    size="sm"
                />
            </FieldControl>
            {editable && value && (
                <button
                    type="button"
                    className="fi-fo-date-time-picker-clear"
                    aria-label={t(
                        'filament-forms::components.date_time_picker.actions.clear.label',
                        { label: props.label },
                    )}
                    onClick={clear}
                >
                    <Icon
                        alias="forms::components.date-time-picker.clear"
                        size="xs"
                    />
                </button>
            )}
            <PopoverContent
                className="fi-fo-date-time-picker-panel"
                aria-label={props.label}
                align="start"
                sideOffset={6}
                initialFocus={props.date ? 'none' : 'input'}
            >
                {editable && open && (
                    <PickerPanel
                        props={props}
                        value={value}
                        change={(next, selected) => {
                            field.commit(next)
                            if (selected && props.closeOnDateSelection)
                                setOpen(false)
                        }}
                    />
                )}
            </PopoverContent>
        </Popover>
    )
}
