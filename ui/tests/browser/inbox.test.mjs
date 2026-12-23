import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

test('an inbox counts personal and group work without conflating their IDs', async (context) => {
    const item = (title, assignee) => ({
        type: 'inbox-item',
        key: title,
        props: { title, assignee },
    })
    const page = await schemaPage(context, [
        {
            type: 'inbox',
            props: {},
            schema: [
                item('Call Acme', {
                    type: 'group',
                    id: '7',
                    label: 'Sales',
                    mine: true,
                }),
                item('Review brief', {
                    type: 'person',
                    id: '7',
                    label: 'Sam',
                    mine: false,
                }),
                item('Visit site', {
                    type: 'person',
                    id: '8',
                    label: 'Ada',
                    mine: true,
                }),
                { type: 'inbox-item', hidden: true, key: 'hidden' },
                {
                    ...item('Hidden', {
                        type: 'group',
                        id: '9',
                        label: 'Private',
                        mine: true,
                    }),
                    hiddenWhen: { value: true },
                },
            ],
        },
    ])
    const filter = page.getByRole('combobox', { name: 'Filter by assignee' })
    const rows = page.getByRole('listitem')
    await expect(filter.getByText('Group: Private')).toHaveCount(0)
    await expect(rows).toHaveText([/Call Acme/, /Visit site/])
    await expect(page.getByText('2 outstanding')).toBeVisible()
    await filter.selectOption({ label: 'Person: Sam' })
    await expect(rows).toHaveText([/Review brief/])
    await filter.selectOption({ label: 'Group: Sales' })
    await expect(rows).toHaveText([/Call Acme/])
    await filter.selectOption({ label: 'All work' })
    await expect(page.getByText('3 outstanding')).toBeVisible()
    await checkAccessibility(page)
    await filter.selectOption({ label: 'Unassigned' })
    await expect(page.getByText('No work matches this filter')).toBeVisible()
    await expect(page.getByText('0 outstanding')).toBeVisible()
    await checkAccessibility(page)
})

test('an assignee returning to the inbox does not change the filter back', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            props: { state: { paused: false }, submitActionLabel: 'Save' },
            schema: [
                {
                    type: 'checkbox',
                    key: 'settings.paused',
                    props: {
                        name: 'paused',
                        label: 'Pause calls',
                        inline: true,
                    },
                },
                {
                    type: 'inbox',
                    props: {},
                    schema: [
                        {
                            type: 'inbox-item',
                            key: 'call',
                            hiddenWhen: { state: 'paused' },
                            props: {
                                title: 'Call Acme',
                                assignee: {
                                    type: 'group',
                                    id: '7',
                                    label: 'Sales',
                                    mine: false,
                                },
                            },
                        },
                    ],
                },
            ],
        },
    ])
    const filter = page.getByRole('combobox', { name: 'Filter by assignee' })
    const pause = page.getByRole('checkbox', { name: 'Pause calls' })
    await filter.selectOption({ label: 'Group: Sales' })
    await expect(page.getByText('Call Acme')).toBeVisible()
    await pause.check()
    await expect(filter).toHaveValue('mine')
    await pause.uncheck()
    await expect(filter.getByText('Group: Sales')).toHaveCount(1)
    await expect(filter).toHaveValue('mine')
})

test('a deferred group item loads in Mine before the user changes filters', async (context) => {
    const page = await schemaPage(
        context,
        [
            {
                type: 'inbox',
                props: {},
                schema: [
                    {
                        type: 'inbox-item',
                        key: 'call',
                        props: {},
                        lazyLoaded: { target: 'component' },
                    },
                ],
            },
        ],
        () => ({
            result: {
                type: 'inbox-item',
                key: 'call',
                props: {
                    title: 'Call Acme',
                    assignee: {
                        type: 'group',
                        id: '7',
                        label: 'Sales',
                        mine: true,
                    },
                },
            },
        }),
    )
    await expect(page.getByText('Call Acme')).toBeVisible()
    await expect(page.getByText('1 outstanding')).toBeVisible()
})
