import { test } from 'node:test'
import { expect } from 'playwright/test'

import { assertAccessible } from './fixtures/accessibility.mjs'
import { schemaPage } from './schema-page.mjs'

test('a registered renderer can navigate a `Dropdown` and run one component method from the keyboard', async (context) => {
    const page = await schemaPage(context, [
        { type: 'team-picker', key: 'owner', props: {} },
    ])
    const requests = []
    const response = Promise.withResolvers()
    await page.route('http://filament.test/', async (route) => {
        requests.push(route.request().postDataJSON())
        await response.promise
        await route.fulfill({ json: { result: null } })
    })
    const trigger = page.getByRole('button', { name: 'Assign team' })
    await expect(trigger).toBeVisible()
    await page.keyboard.press('Tab')
    await expect(trigger).toBeFocused()
    await expect(page.getByRole('tooltip')).toHaveText('Choose a team')
    await trigger.press('ArrowDown')
    const finance = page.getByRole('menuitem', { name: 'Finance 0' })
    await expect(finance).toBeFocused()
    await expect(
        page.getByRole('menuitem', { name: 'Unavailable' }),
    ).toBeDisabled()
    await expect(page.getByRole('separator')).toBeVisible()
    await assertAccessible(page)
    await page.keyboard.press('End')
    const teams = page.getByRole('menuitem', { name: 'Manage teams' })
    await expect(teams).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(trigger).toBeFocused()
    await trigger.press('Enter')
    await expect(finance).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(
        page.getByRole('status').filter({ hasText: 'Assigning…' }),
    ).toBeVisible()
    await expect(trigger).toBeDisabled()
    await expect(trigger).toBeFocused()
    await page.keyboard.press('ArrowDown')
    await expect(trigger).toHaveAttribute('aria-expanded', 'false')
    response.resolve()
    await expect(page.getByRole('link', { name: 'Finance' })).toHaveAttribute(
        'href',
        '#finance',
    )
    await expect(page.getByRole('link', { name: 'Finance' })).toHaveAttribute(
        'target',
        '_blank',
    )
    expect(requests).toMatchObject([
        {
            component: 'owner',
            method: 'assign',
            arguments: { team: 'Finance' },
        },
    ])
    await expect(trigger).toBeFocused()
    await trigger.press('ArrowUp')
    await expect(teams).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(page).toHaveURL(/#teams$/)
})

test('`Pagination` offers real links for the chosen page size', async (context) => {
    const page = await schemaPage(context, [
        { type: 'invoice-links', props: {} },
    ])
    await page.setViewportSize({ width: 920, height: 640 })
    await expect(
        page.getByRole('link', { name: 'New invoice' }),
    ).toHaveAttribute('href', '#new')
    const navigation = page.getByRole('navigation', { name: 'Pagination' })
    await expect(navigation).toContainText('Showing 11 to 20 of 23 results')
    await expect(
        navigation.getByRole('link', { name: 'Next' }),
    ).toHaveAttribute('href', '#page-3-10')
    await navigation.getByLabel('Per page').selectOption('5')
    await expect(navigation).toContainText('Showing 6 to 10 of 23 results')
    await expect(navigation.locator('a[aria-current="page"]')).toHaveAttribute(
        'href',
        '#page-2-5',
    )
    const unpaid = page.getByRole('navigation', { name: 'Unpaid' })
    await expect(unpaid.getByRole('link')).toHaveAttribute('href', '#unpaid-2')
    const paid = page.getByRole('navigation', { name: 'Paid', exact: true })
    await expect(paid.getByRole('link')).toHaveAttribute('href', '#paid-a%2Bb')
    await assertAccessible(page)
    await navigation.getByRole('link', { name: 'Next' }).press('Enter')
    await expect(page).toHaveURL(/#page-3-5$/)
})
