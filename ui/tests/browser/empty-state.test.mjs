import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

test('`EmptyState` names its region and hides the footer when its last component disappears', async (context) => {
    const searching = { filled: { state: 'query' } }
    const page = await schemaPage(context, [
        {
            type: 'empty-state',
            props: { heading: 'No projects', description: null },
        },
        {
            type: 'form',
            key: 'search',
            props: { state: { query: 'Ada' }, submitActionLabel: 'Search' },
            schema: [
                {
                    type: 'text-input',
                    key: 'search.query',
                    props: { name: 'query', label: 'Name', type: 'text' },
                },
                {
                    type: 'empty-state',
                    props: {
                        heading: 'No matches',
                        headingLevel: 'h3',
                        description: {
                            html: 'Try <em>another</em> name.',
                            plain: 'Try another name.',
                        },
                        icon: 'heroicon-o-users',
                        contained: false,
                    },
                    expressions: {
                        heading: {
                            if: [
                                searching,
                                { value: 'No matches' },
                                { value: 'No members' },
                            ],
                        },
                        compact: searching,
                    },
                    schema: [
                        {
                            type: 'slot',
                            props: { slot: 'footer' },
                            schema: [
                                {
                                    type: 'plain',
                                    props: { content: 'Invite someone' },
                                    hiddenWhen: searching,
                                },
                            ],
                        },
                    ],
                },
            ],
        },
    ])

    const projects = page.getByRole('region', { name: 'No projects' })
    await expect(projects.getByRole('heading', { level: 2 })).toBeVisible()
    await expect(
        projects.locator('p, footer, .fi-empty-state-icon-bg'),
    ).toHaveCount(0)
    const matches = page.getByRole('region', { name: 'No matches' })
    await expect(matches).toHaveAccessibleDescription('Try another name.')
    await expect(matches.locator('em')).toHaveText('another')
    await expect(matches.locator('.fi-empty-state-icon-bg svg')).toBeVisible()
    await expect(matches).toHaveClass(/fi-compact/)
    await expect(matches.locator('footer')).toHaveCount(0)

    await page.getByLabel('Name').clear()
    const members = page.getByRole('region', { name: 'No members' })
    await expect(members.getByRole('heading', { level: 3 })).toBeVisible()
    await expect(members).not.toHaveClass(/fi-compact/)
    await expect(members.locator('footer')).toHaveText('Invite someone')
    await checkAccessibility(page)
})
