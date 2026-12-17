import { test } from 'node:test'
import { expect } from 'playwright/test'

import { addTheme } from './fixtures/accessibility.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

test('`Fieldset` keeps labelled nested groups, responsive columns and field errors when its border changes', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                columnSpan: { default: 'full' },
                props: {
                    state: {
                        borderless: false,
                        hiddenLegend: false,
                        marked: false,
                        'contact.name': 'Ada',
                        'contact.city': 'Paris',
                    },
                    submitActionLabel: 'Save',
                },
                schema: [
                    {
                        type: 'checkbox',
                        key: 'settings.borderless',
                        props: {
                            name: 'borderless',
                            label: 'Hide border',
                            inline: true,
                        },
                    },
                    {
                        type: 'checkbox',
                        key: 'settings.hiddenLegend',
                        props: {
                            name: 'hiddenLegend',
                            label: 'Hide legend',
                            inline: true,
                        },
                    },
                    {
                        type: 'checkbox',
                        key: 'settings.marked',
                        props: {
                            name: 'marked',
                            label: 'Mark group as required',
                            inline: true,
                        },
                    },
                    {
                        type: 'fieldset',
                        key: 'settings.contact',
                        props: {
                            label: 'Contact',
                            extraAttributes: { 'data-testid': 'contact' },
                        },
                        expressions: {
                            label: {
                                if: [
                                    { state: 'borderless' },
                                    { value: 'Contact without border' },
                                    { value: 'Contact' },
                                ],
                            },
                            contained: { not: { state: 'borderless' } },
                            hiddenLabel: { state: 'hiddenLegend' },
                            markedAsRequired: { state: 'marked' },
                        },
                        schemaLayout: { columns: { md: 2 } },
                        schema: [
                            {
                                type: 'text-input',
                                key: 'settings.contact.name',
                                props: {
                                    name: 'contact.name',
                                    label: 'Name',
                                    type: 'text',
                                },
                            },
                            {
                                type: 'text-entry',
                                key: 'settings.contact.plan',
                                props: { label: 'Plan', state: 'Team' },
                            },
                            {
                                type: 'fieldset',
                                key: 'settings.contact.address',
                                columnSpan: { default: 'full' },
                                props: {
                                    label: {
                                        html: '<div><a href="/address-help"><strong class="unsafe" onclick="globalThis.fieldsetUnsafe = true">Address</strong></a></div><img src="/unsafe" onerror="globalThis.fieldsetUnsafe = true"><script>globalThis.fieldsetUnsafe = true</script>',
                                        plain: 'Address',
                                    },
                                    contained: false,
                                },
                                expressions: {
                                    hiddenLabel: { state: 'hiddenLegend' },
                                },
                                schema: [
                                    {
                                        type: 'text-input',
                                        key: 'settings.contact.address.city',
                                        props: {
                                            name: 'contact.city',
                                            label: 'City',
                                            type: 'text',
                                        },
                                    },
                                ],
                            },
                        ],
                    },
                ],
            },
        ],
        (request) => {
            calls.push(request)
            return {
                result: null,
                errors: {
                    'contact.city': 'Choose a city in your delivery region.',
                },
            }
        },
    )
    await addTheme(page)
    const contact = page.getByRole('group', { name: 'Contact', exact: true })
    const address = contact.getByRole('group', { name: 'Address', exact: true })
    const name = page.getByRole('textbox', { name: 'Name', exact: true })
    const city = page.getByRole('textbox', { name: 'City', exact: true })
    await expect(contact).toHaveJSProperty('tagName', 'FIELDSET')
    await expect(contact.locator(':scope > legend')).toHaveText('Contact')
    await expect(address.locator(':scope > legend')).toHaveText('Address')
    await expect(address.locator('legend strong')).toHaveText('Address')
    await expect(
        address.locator(
            'legend [onclick], legend [class], legend div, legend img, legend script',
        ),
    ).toHaveCount(0)
    expect(await page.evaluate(() => globalThis.fieldsetUnsafe)).toBeUndefined()
    await expect(contact).toHaveCSS('border-top-width', '1px')
    await expect(address).toHaveCSS('border-top-width', '0px')
    await expect(name).toHaveValue('Ada')
    await expect(city).toHaveValue('Paris')
    await expect(contact.getByText('Team', { exact: true })).toBeVisible()

    await name.focus()
    await page.keyboard.press('Tab')
    await expect(address.getByRole('link', { name: 'Address' })).toBeFocused()
    await page.getByRole('checkbox', { name: 'Mark group as required' }).check()
    const markedContact = page.getByRole('group', {
        name: 'Contact (required)',
        exact: true,
    })
    await expect(markedContact).toBeVisible()
    await expect(name).toHaveJSProperty('required', false)
    await page.getByRole('checkbox', { name: 'Hide legend' }).check()
    await expect(markedContact.locator(':scope > legend')).toHaveCSS(
        'width',
        '1px',
    )
    await expect(markedContact).toBeVisible()
    await name.focus()
    await page.keyboard.press('Tab')
    await expect(city).toBeFocused()
    await expect(markedContact.getByRole('link')).toHaveCount(0)
    await checkAccessibility(page)
    await page.getByRole('checkbox', { name: 'Hide legend' }).uncheck()
    await page
        .getByRole('checkbox', { name: 'Mark group as required' })
        .uncheck()
    await expect(contact).toBeVisible()
    await expect(contact.locator(':scope > legend')).not.toHaveCSS(
        'width',
        '1px',
    )
    await name.focus()
    await page.keyboard.press('Tab')
    await expect(address.getByRole('link', { name: 'Address' })).toBeFocused()

    const input = await name.boundingBox()
    const plan = await contact.getByText('Plan', { exact: true }).boundingBox()
    expect(plan.x).toBeGreaterThan(input.x + input.width)
    await city.fill('York')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(city).toHaveAccessibleDescription(
        'Choose a city in your delivery region.',
    )
    await expect(city).toBeFocused()
    expect(calls[0]).toMatchObject({
        method: 'submit',
        state: {
            borderless: false,
            hiddenLegend: false,
            marked: false,
            'contact.name': 'Ada',
            'contact.city': 'York',
        },
    })

    await page.getByRole('checkbox', { name: 'Hide border' }).check()
    const borderless = page.getByRole('group', {
        name: 'Contact without border',
        exact: true,
    })
    await expect(borderless).toHaveCSS('border-top-width', '0px')
    await expect(
        borderless.getByRole('textbox', { name: 'Name', exact: true }),
    ).toHaveValue('Ada')
    await expect(city).toHaveAccessibleDescription(
        'Choose a city in your delivery region.',
    )
    await expect(
        borderless.getByRole('group', { name: 'Address', exact: true }),
    ).toBeVisible()

    await page.getByRole('checkbox', { name: 'Hide legend' }).check()
    await expect(borderless).toHaveAccessibleName('Contact without border')
    await expect(borderless.locator(':scope > legend')).toHaveCSS(
        'width',
        '1px',
    )
    await page.getByRole('checkbox', { name: 'Hide legend' }).uncheck()

    await page.setViewportSize({ width: 375, height: 900 })
    const narrowInput = await name.boundingBox()
    const narrowPlan = await borderless
        .getByText('Plan', { exact: true })
        .boundingBox()
    expect(narrowPlan.y).toBeGreaterThan(narrowInput.y + narrowInput.height)
    expect(
        await page.evaluate(() => document.documentElement.scrollWidth),
    ).toBeLessThanOrEqual(375)
    await page.locator('html').evaluate((element) => {
        element.dir = 'rtl'
    })
    await checkAccessibility(page)
})
