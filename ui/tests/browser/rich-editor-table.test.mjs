import { test } from 'node:test'
import { expect } from 'playwright/test'

import { schemaPage } from './schema-page.mjs'

async function tablePage(
    context,
    rows,
    columns,
    floatingToolbars = [],
    maxHeight = null,
) {
    const table = {
        type: 'table',
        content: Array.from({ length: rows }, (_, row) => ({
            type: 'tableRow',
            content: Array.from({ length: columns }, (_, column) => ({
                type: 'tableCell',
                content: [
                    {
                        type: 'paragraph',
                        content: [{ type: 'text', text: `${row}:${column}` }],
                    },
                ],
            })),
        })),
    }
    const body = { document: JSON.stringify({ type: 'doc', content: [table] }) }
    return schemaPage(context, [
        {
            type: 'form',
            key: 'post',
            props: { state: { body }, submitActionLabel: 'Save' },
            schema: [
                {
                    type: 'rich-editor',
                    key: 'post.body',
                    props: {
                        name: 'body',
                        label: 'Body',
                        toolbarButtons: [['tableMergeCells']],
                        floatingToolbars,
                        minHeight: '10rem',
                        maxHeight,
                        stickyToolbar: false,
                        textColors: {},
                        linkProtocols: ['https'],
                    },
                },
            ],
        },
    ])
}

test('the floating table toolbar leaves adjacent rows clickable on a narrow screen', async (context) => {
    const page = await tablePage(
        context,
        3,
        3,
        [
            { node: 'paragraph', buttons: ['bold', 'italic'] },
            {
                node: 'table',
                buttons: [
                    'tableAddColumnBefore',
                    'tableAddColumnAfter',
                    'tableDeleteColumn',
                    'tableAddRowBefore',
                    'tableAddRowAfter',
                    'tableDeleteRow',
                    'tableMergeCells',
                    'tableSplitCell',
                    'tableToggleHeaderRow',
                    'tableToggleHeaderCell',
                    'tableDelete',
                ],
            },
        ],
        '24rem',
    )
    await page.setViewportSize({ width: 320, height: 720 })
    await page.evaluate(() => {
        document.documentElement.dir = 'rtl'
    })
    const cells = page.getByRole('cell')
    await cells.first().click()
    await expect(
        page.getByRole('button', { name: 'Add row after' }),
    ).toBeVisible()
    await cells.nth(3).click()
    await page.keyboard.press('Shift+Tab')
    await expect
        .poll(() => page.evaluate(() => getSelection().toString()))
        .toBe('0:2')
    await expect(page.getByRole('button', { name: 'Bold' })).toBeVisible()
    await cells.nth(5).click({ timeout: 3000 })
    await page.keyboard.press('End')
    await page.keyboard.type(' hours')
    await expect(cells.nth(5)).toHaveText('1:2 hours')

    await cells.nth(2).click({ modifiers: ['Shift'] })
    const toolbar = page.getByRole('toolbar', { name: 'Contextual formatting' })
    await expect(
        toolbar.getByRole('button', { name: 'Merge cells' }),
    ).toBeEnabled()
    await page.keyboard.press('Alt+F10')
    await expect(
        toolbar.getByRole('button', { name: 'Add column before' }),
    ).toBeFocused()
    await page.keyboard.press('Escape')
    await cells.nth(8).click({ timeout: 3000 })
    await page.keyboard.press('End')
    await page.keyboard.type(' days')
    await expect(cells.nth(8)).toHaveText('2:2 days')
    const editor = await page
        .getByRole('textbox', { name: 'Body' })
        .boundingBox()
    await expect
        .poll(async () => {
            const box = await toolbar.boundingBox()
            return (
                box.x >= editor.x &&
                box.x + box.width <= editor.x + editor.width &&
                box.y + box.height <= editor.y + editor.height
            )
        })
        .toBe(true)
})

test('pasting a row can grow a table to 100 columns but not beyond it', async (context) => {
    const page = await tablePage(context, 1, 99)
    const body = page.getByRole('textbox', { name: 'Body' })
    const cells = body.getByRole('cell')
    const paste = async () => {
        await cells.last().click()
        await body.evaluate((element) => {
            const clipboardData = new DataTransfer()
            clipboardData.setData(
                'text/html',
                '<table><tr><td>Left</td><td>Right</td></tr></table>',
            )
            element.dispatchEvent(
                new ClipboardEvent('paste', {
                    clipboardData,
                    bubbles: true,
                    cancelable: true,
                }),
            )
        })
    }

    await paste()
    await expect(cells).toHaveCount(100)
    await expect(cells.last()).toHaveText('Right')
    await paste()
    await expect(cells).toHaveCount(100)
    await expect(cells.last()).toHaveText('Right')
    await expect(cells.first()).toHaveText('0:0')
})

test('merging cells cannot create a rowspan greater than 100', async (context) => {
    const page = await tablePage(context, 101, 2)
    const rows = page.getByRole('textbox', { name: 'Body' }).getByRole('row')
    const merge = page.getByRole('button', { name: 'Merge cells' })
    const firstCell = (row) => rows.nth(row).getByRole('cell').first()

    await firstCell(0).click()
    await firstCell(100).click({ modifiers: ['Shift'] })
    await merge.click()
    await expect(firstCell(0)).toHaveText('0:0')
    await expect(firstCell(100)).toHaveText('100:0')

    await firstCell(0).click()
    await firstCell(99).click({ modifiers: ['Shift'] })
    await merge.click()
    await expect(firstCell(0)).toHaveAttribute('rowspan', '100')
})
