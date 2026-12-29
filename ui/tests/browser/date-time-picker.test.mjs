import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

function booking(state, schema) {
    return {
        type: 'form',
        key: 'booking',
        props: { state, submitActionLabel: 'Save' },
        schema,
    }
}

const custom = {
    native: false,
    date: true,
    time: false,
    seconds: false,
    locale: 'en_US',
    firstDayOfWeek: 1,
    defaultFocusedDate: '2026-06-12',
    disabledDates: [],
    displayValue: null,
    displayText: null,
}

function picker(name, label, props) {
    return {
        type: 'date-time-picker',
        key: `booking.${name}`,
        props: { name, label, ...props },
    }
}

test('native pickers accept typed dates outside the suggestions and submit local date-times', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [
            booking(
                {
                    arrival: null,
                    departure: '2026-06-15T09:30+02:00',
                    breakfast: '08:00',
                    locked: true,
                },
                [
                    picker('arrival', 'Arrival', {
                        native: true,
                        date: true,
                        datalist: ['2026-06-10', '2026-06-11', '2026-06-10'],
                    }),
                    picker('departure', 'Departure', {
                        native: true,
                        date: true,
                        time: true,
                        step: 900,
                        datalist: [],
                    }),
                    {
                        ...picker('breakfast', 'Breakfast', {
                            native: true,
                            date: false,
                            time: true,
                            readOnly: true,
                            datalist: ['09:00'],
                        }),
                        expressions: { readOnly: { state: 'locked' } },
                    },
                    {
                        type: 'checkbox',
                        key: 'booking.locked',
                        props: { name: 'locked', label: 'Lock breakfast' },
                    },
                ],
            ),
        ],
        (request) => {
            calls.push(request)
            return { result: null }
        },
    )
    const arrival = page.getByLabel('Arrival')
    await expect(arrival).toHaveAttribute('type', 'date')
    expect(
        await arrival.evaluate((input) =>
            Array.from(input.list.options, (option) => option.value),
        ),
    ).toEqual(['2026-06-10', '2026-06-11'])
    await arrival.pressSequentially('06122026')
    await expect(arrival).toHaveValue('2026-06-12')
    const departure = page.getByLabel('Departure')
    await expect(departure).toHaveAttribute('type', 'datetime-local')
    await expect(departure).toHaveAttribute('step', '900')
    await expect(departure).toHaveValue('2026-06-15T09:30')
    await departure.fill('2026-06-15T10:45')
    const breakfast = page.getByLabel('Breakfast', { exact: true })
    await expect(breakfast).toHaveAttribute('type', 'time')
    await expect(breakfast).not.toBeEditable()
    await expect(breakfast).toHaveJSProperty('list', null)
    await page.getByRole('checkbox', { name: 'Lock breakfast' }).click()
    await expect(breakfast).toBeEditable()
    expect(
        await breakfast.evaluate((input) => input.list.options[0].value),
    ).toBe('09:00')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect
        .poll(() => calls[0])
        .toMatchObject({
            method: 'submit',
            state: {
                arrival: '2026-06-12',
                departure: '2026-06-15T10:45',
                breakfast: '08:00',
            },
        })
})

test('a partially typed native date cannot be submitted as a clear', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [
            booking({ arrival: null }, [
                picker('arrival', 'Arrival', {
                    native: true,
                    date: true,
                    datalist: [],
                }),
            ]),
        ],
        (request) => {
            calls.push(request)
            return { result: null }
        },
    )
    const arrival = page.getByLabel('Arrival')
    await arrival.pressSequentially('06')
    expect(await arrival.evaluate((input) => input.validity.badInput)).toBe(
        true,
    )
    const save = page.getByRole('button', { name: 'Save' })
    await save.click()
    await expect(arrival).toBeFocused()
    await arrival.fill('2026-06-20')
    await arrival.fill('')
    await save.click()
    await expect
        .poll(() => calls.map((request) => request.state))
        .toEqual([{ arrival: null }])
})

test('the custom calendar focuses the selected day and requests a new display label without changing the submitted date', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [
            booking({ arrival: '2026-06-15' }, [
                picker('arrival', 'Arrival', {
                    ...custom,
                    autofocus: true,
                    displayValue: '2026-06-15',
                    displayText: '15 Jun 2026',
                    closeOnDateSelection: true,
                }),
            ]),
        ],
        (request) => {
            calls.push(request)
            return {
                result: request.method === 'format' ? '16 Jun 2026' : null,
            }
        },
    )
    const arrival = page.getByRole('button', { name: /^Arrival/ })
    await expect(arrival).toHaveText('15 Jun 2026')
    await expect(arrival).toBeFocused()
    await page.keyboard.press('ArrowDown')
    await expect(page.getByRole('gridcell', { name: /June 15,/ })).toBeFocused()
    await page.keyboard.press('ArrowRight')
    await page.keyboard.press('Enter')
    await expect(page.getByRole('dialog')).toBeHidden()
    await expect(arrival).toBeFocused()
    await expect(arrival).toHaveText('16 Jun 2026')
    expect(calls).toHaveLength(1)
    expect(calls[0]).toMatchObject({
        component: 'booking.arrival',
        method: 'format',
        arguments: { value: '2026-06-16' },
    })
    await page.getByRole('button', { name: 'Save' }).click()
    await expect
        .poll(() => calls[1])
        .toMatchObject({
            method: 'submit',
            state: { arrival: '2026-06-16' },
        })
})

test('a custom time picker focuses the hour and steps each part independently', async (context) => {
    const submissions = []
    const page = await schemaPage(
        context,
        [
            booking({ alarm: '08:30:10' }, [
                picker('alarm', 'Wake-up call', {
                    ...custom,
                    date: false,
                    time: true,
                    seconds: true,
                    displayValue: '08:30:10',
                    hoursStep: 2,
                    minutesStep: 15,
                    secondsStep: 5,
                }),
            ]),
        ],
        (request) => {
            if (request.method === 'submit') submissions.push(request.state)
            return { result: null }
        },
    )
    const alarm = page.getByRole('button', { name: /^Wake-up call/ })
    await alarm.click()
    await expect(page.getByRole('spinbutton', { name: 'Hour' })).toBeFocused()
    await page.keyboard.press('ArrowUp')
    await page.getByRole('spinbutton', { name: 'Minute' }).press('ArrowUp')
    await page.getByRole('spinbutton', { name: 'Second' }).press('ArrowDown')
    await page.keyboard.press('Escape')
    await expect(alarm).toBeFocused()
    await expect(alarm).toHaveText('10:45:05')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => submissions).toEqual([{ alarm: '10:45:05' }])
})

test('a picker becoming read-only retains its validation description and cannot be opened or cleared', async (context) => {
    const arrival = picker('arrival', 'Arrival', {
        ...custom,
        displayValue: '2026-06-15',
        helperText: 'Use a weekday.',
    })
    arrival.expressions = { readOnly: { state: 'locked' } }
    const page = await schemaPage(
        context,
        [
            booking({ arrival: '2026-06-15', locked: false }, [
                arrival,
                {
                    type: 'checkbox',
                    key: 'booking.locked',
                    props: { name: 'locked', label: 'Lock arrival' },
                },
            ]),
        ],
        () => ({ result: null, errors: { arrival: 'No rooms available.' } }),
    )
    const trigger = page.getByRole('button', { name: /^Arrival/ })
    const clear = page.getByRole('button', { name: 'Clear Arrival' })
    await expect(clear).toBeVisible()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(trigger).toBeFocused()
    const description = 'Use a weekday. No rooms available.'
    await expect(trigger).toHaveAccessibleDescription(description)
    await page.getByRole('checkbox', { name: 'Lock arrival' }).check()
    await expect(trigger).toHaveAttribute('aria-disabled', 'true')
    await expect(trigger).toHaveAttribute('aria-invalid', 'true')
    await expect(trigger).toHaveAccessibleDescription(description)
    await expect(clear).toBeHidden()
    await trigger.press('ArrowDown')
    await expect(trigger).toBeFocused()
    await expect(page.getByRole('dialog')).toBeHidden()
    await trigger.press('Delete')
    await expect(trigger).toHaveText('2026-06-15')
})

test('a range previews without committing, cancels on Escape and excludes disabled days from selections and presets', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [
            booking({ stay: null }, [
                {
                    type: 'date-range-picker',
                    key: 'booking.stay',
                    props: {
                        ...custom,
                        name: 'stay',
                        label: 'Stay',
                        disabledDates: ['2026-06-17'],
                        presets: [
                            {
                                label: 'Midweek',
                                start: '2026-06-16',
                                end: '2026-06-18',
                            },
                            {
                                label: 'Weekend',
                                start: '2026-06-20',
                                end: '2026-06-21',
                            },
                        ],
                    },
                },
            ]),
        ],
        (request) => {
            calls.push(request)
            return { result: null }
        },
    )
    const stay = page.getByRole('button', { name: /^Stay/ })
    const day = (number) =>
        page.getByRole('gridcell', { name: `June ${number},` })
    await stay.click()
    await expect(day(12)).toBeFocused()
    await expect(day(17)).toBeDisabled()
    await expect(day(18)).toBeEnabled()
    await checkAccessibility(page)
    await page.keyboard.press('Enter')
    await day(14).hover()
    await expect(page.getByRole('gridcell', { selected: true })).toHaveText([
        '12',
        '13',
        '14',
    ])
    await expect(day(18)).toBeDisabled()
    await expect(stay).toHaveText('Select a date range')
    await page.keyboard.press('Escape')
    await expect(day(18)).toBeEnabled()
    await expect(page.getByRole('gridcell', { selected: true })).toHaveCount(0)
    expect(calls).toHaveLength(0)

    await day(15).click()
    await day(16).click()
    await expect
        .poll(() => calls[0])
        .toMatchObject({
            method: 'format',
            arguments: { value: { start: '2026-06-15', end: '2026-06-16' } },
        })
    await expect(page.getByRole('button', { name: 'Midweek' })).toBeDisabled()
    const weekend = page.getByRole('button', { name: 'Weekend' })
    await weekend.click()
    await expect(weekend).toHaveAttribute('aria-pressed', 'true')
    await expect(day(20)).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(stay).toBeFocused()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect
        .poll(() => calls.find(({ method }) => method === 'submit')?.state)
        .toEqual({
            stay: { start: '2026-06-20', end: '2026-06-21' },
        })
})
