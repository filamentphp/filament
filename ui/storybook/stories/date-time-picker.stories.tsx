import {
    type DateRangePickerFieldProps,
    TranslationProvider,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { affixDefaults, component, form, SchemaStory } from './support/schema'
import type { Server } from './support/server'

const base = {
    ...affixDefaults,
    helperText: null,
    live: null,
    required: false,
    disabled: false,
    readOnly: false,
    placeholder: null,
    date: true,
    time: false,
    seconds: false,
    minDate: null,
    maxDate: null,
}

const custom = {
    ...base,
    native: false,
    locale: 'en',
    firstDayOfWeek: 1,
    disabledDates: [],
    defaultFocusedDate: '2026-10-14',
    closeOnDateSelection: true,
    hoursStep: 1,
    minutesStep: 15,
    secondsStep: 1,
    loadingPlaceholder: null,
    displayValue: null,
    displayText: null,
} as const satisfies Omit<
    DateRangePickerFieldProps,
    'name' | 'label' | 'presets' | 'minDays' | 'maxDays'
>

const period: DateRangePickerFieldProps = {
    ...custom,
    name: 'period',
    label: 'Reporting period',
    minDays: 1,
    maxDays: null,
    presets: [
        'today',
        'yesterday',
        'weekToDate',
        'pastSevenDays',
        'pastThirtyDays',
        'monthToDate',
        'previousMonth',
        'yearToDate',
    ],
    displayValue: { start: '2026-10-26', end: '2026-11-03' },
    displayText: 'Oct 26, 2026 – Nov 3, 2026',
}

const server: Server = (request) => {
    const value = request.arguments.value
    if (request.method !== 'format' || !value) return { result: null }
    const locale = request.component === 'form.report' ? 'ar' : 'en-US'
    const format = (date: string) =>
        new Date(`${date.slice(0, 10)}T00:00:00`).toLocaleDateString(locale, {
            month: 'short',
            day: 'numeric',
            year: 'numeric',
        })
    if (typeof value === 'string')
        return {
            result: value.includes('-')
                ? [format(value), value.split('T')[1]].filter(Boolean).join(' ')
                : value,
        }
    const { start, end } = value as { start: string; end: string }
    return { result: `${format(start)} – ${format(end)}` }
}

const meta = {
    title: 'Fields/Date and time pickers',
    parameters: { server },
} satisfies Meta
export default meta
type Story = StoryObj<typeof meta>

export const Schedule: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        component('date-range-picker', period),
                        component('date-time-picker', {
                            ...custom,
                            name: 'start',
                            label: 'Starts at',
                            time: true,
                            closeOnDateSelection: false,
                            disabledDates: ['2026-10-09', '2026-10-10'],
                            displayValue: '2026-10-14T09:30',
                            displayText: 'Oct 14, 2026 09:30',
                        }),
                        component('date-time-picker', {
                            ...custom,
                            name: 'due',
                            label: 'Due date',
                        }),
                        component('date-time-picker', {
                            ...custom,
                            name: 'alarm',
                            label: 'Reminder',
                            date: false,
                            time: true,
                            seconds: true,
                        }),
                        component('date-time-picker', {
                            ...base,
                            name: 'birthday',
                            label: 'Birthday',
                            native: true,
                            step: null,
                            datalist: ['1990-01-01', '2000-01-01'],
                        }),
                    ],
                    { period: period.displayValue, start: '2026-10-14T09:30' },
                ),
            ]}
        />
    ),
}

export const Range: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form([component('date-range-picker', period)], {
                    period: period.displayValue,
                }),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(
            await canvas.findByRole('button', { name: /^Reporting period/ }),
        )
    },
}

export const Arabic: Story = {
    globals: { direction: 'rtl' },
    render: () => (
        <TranslationProvider
            locale="ar"
            translations={{
                'filament-forms::components.date_time_picker.actions.clear.label':
                    'مسح :label',
                'filament-forms::components.date_time_picker.actions.next_month.label':
                    'الشهر التالي',
                'filament-forms::components.date_time_picker.actions.previous_month.label':
                    'الشهر السابق',
                'filament-forms::components.date_time_picker.month_select.label':
                    'الشهر',
                'filament-forms::components.date_time_picker.year_input.label':
                    'السنة',
                'filament-forms::components.date_range_picker.placeholder':
                    'اختر نطاقًا زمنيًا',
                'filament-forms::components.date_range_picker.presets.today':
                    'اليوم',
                'filament-forms::components.date_range_picker.presets.yesterday':
                    'أمس',
                'filament-forms::components.date_range_picker.presets.past_seven_days':
                    'الأيام السبعة الماضية',
                'filament-forms::components.date_range_picker.presets.previous_month':
                    'الشهر السابق',
            }}
        >
            <SchemaStory
                schema={[
                    form(
                        [
                            component(
                                'date-range-picker',
                                {
                                    ...period,
                                    name: 'report',
                                    label: 'فترة التقرير',
                                    locale: 'ar',
                                    firstDayOfWeek: 6,
                                    displayText:
                                        '26 أكتوبر 2026 – 3 نوفمبر 2026',
                                    presets: [
                                        'today',
                                        'yesterday',
                                        'pastSevenDays',
                                        'previousMonth',
                                    ],
                                },
                                { key: 'form.report' },
                            ),
                        ],
                        { report: period.displayValue },
                        { submitActionLabel: 'حفظ' },
                    ),
                ]}
            />
        </TranslationProvider>
    ),
}

export const Limits: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        component('date-range-picker', {
                            ...period,
                            displayValue: null,
                            displayText: null,
                            minDays: 2,
                            maxDays: 10,
                            disabledDates: ['2026-10-18'],
                            presets: [
                                {
                                    label: 'Autumn sale',
                                    start: '2026-10-12',
                                    end: '2026-10-16',
                                },
                                {
                                    label: 'Holiday',
                                    start: '2026-10-16',
                                    end: '2026-10-20',
                                },
                            ],
                        }),
                        component('date-time-picker', {
                            ...custom,
                            name: 'due',
                            label: 'Due date',
                            readOnly: true,
                            displayValue: '2026-10-14',
                            displayText: 'Oct 14, 2026',
                        }),
                        component('date-time-picker', {
                            ...custom,
                            name: 'alarm',
                            label: 'Reminder',
                            date: false,
                            time: true,
                            disabled: true,
                        }),
                    ],
                    { due: '2026-10-14' },
                ),
            ]}
        />
    ),
}
