import { build } from 'esbuild'
import { resolve } from 'node:path'
import { chromium } from 'playwright'

import { addTheme } from './accessibility.mjs'

export function repeater(
    items,
    {
        name = 'members',
        label = 'Members',
        addActionLabel = 'Add member',
        disabled = false,
        addable = true,
        reorderable = true,
        addBetween = false,
        addBetweenActionLabel = 'Insert between',
        addActionAlignment = 'start',
        cloneable = true,
        reorderableWithDragAndDrop = false,
        reorderableWithButtons = true,
        collapsible = false,
        itemLabel,
        simple = false,
        root = 'settings',
        itemProps = () => ({}),
    } = {},
) {
    return {
        type: 'repeater',
        key: `${root}.${name}`,
        props: {
            name,
            label,
            addActionLabel,
            addable,
            reorderable,
            addBetween,
            addBetweenActionLabel,
            addActionAlignment,
            cloneable,
            reorderableWithDragAndDrop,
            reorderableWithButtons,
            minItems: null,
            maxItems: null,
            collapsible,
            collapsed: false,
            itemNumbers: false,
            itemHeaders: true,
            truncateItemLabel: true,
            labelBetweenItems: null,
            compact: false,
            simple,
            disabled,
            required: false,
            helperText: null,
            live: null,
        },
        schema: items.map((item) => ({
            type: 'repeater-item',
            key: `${root}.${name}.${item}`,
            props: {
                item,
                ...(itemLabel ? { label: itemLabel(item) } : {}),
                ...itemProps(item),
            },
            schema: [
                {
                    type: 'text-input',
                    key: `${root}.${name}.${item}.name`,
                    props: {
                        name: `${name}.${item}.name`,
                        label: 'Member name',
                        type: 'text',
                        disabled,
                        required: false,
                        helperText: null,
                        live: null,
                    },
                },
            ],
        })),
    }
}

export async function renderRepeater(
    context,
    method,
    {
        direction = 'ltr',
        state = {
            members: ['ada', 'grace', 'linus'],
            'members.ada.name': 'Ada',
            'members.grace.name': 'Grace',
            'members.linus.name': 'Linus',
        },
        component = repeater(state.members),
        localItems,
        inForm = true,
        strict = false,
        hasTouch = false,
        query = '',
    } = {},
) {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/repeater.tsx'],
        outfile: 'repeater.js',
        bundle: true,
        write: false,
        jsx: 'automatic',
        nodePaths: [dependencies],
        alias: {
            '@filament-hq/ui/react': resolve('ui/react/index.ts'),
            react: resolve(dependencies, 'react'),
            'react-dom': resolve(dependencies, 'react-dom'),
        },
        define: { 'process.env.NODE_ENV': '"development"' },
    })
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage({ hasTouch })
    await page.route('http://filament.test/', (route) => {
        if (route.request().method() === 'POST') {
            return method(route)
        }

        return route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html><html lang="en" dir="${direction}"><title>Repeater</title><body ${strict ? 'data-strict' : ''}><header><h1>Teams</h1></header><main id="root"></main></body></html>`,
        })
    })
    await page.goto('http://filament.test/')
    if (query)
        await page.evaluate((url) => history.replaceState(null, '', url), query)
    await page.evaluate(
        (schema) => {
            window.exampleSchema = schema
        },
        inForm
            ? [
                  {
                      type: 'form',
                      key: 'settings',
                      props: {
                          submitActionLabel: 'Save',
                          successNotification: { title: 'Saved' },
                          state,
                          localItems,
                      },
                      schema: [component].flat(),
                  },
              ]
            : [component],
    )
    await addTheme(page)
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })

    return page
}

export function confirmedRepeater(items) {
    const component = repeater(items)
    for (const child of component.schema) {
        const item = child.props.item
        child.schema.push({
            type: 'slot',
            key: `${child.key}.@deleteButton`,
            props: { slot: 'deleteButton' },
            schema: [
                confirmedButton(
                    `${child.key}.@deleteButton.button`,
                    {
                        label: 'Remove',
                        trigger: 'link',
                        action: {
                            component: 'settings.members',
                            method: 'delete',
                            arguments: { item },
                            writing: true,
                        },
                    },
                    {
                        props: {
                            slideOver: true,
                            heading: 'Remove member?',
                            description: 'Remove this member from the draft.',
                            submitActionLabel: 'Remove member',
                            cancelActionLabel: 'Keep member',
                        },
                        expressions: {
                            description: { state: `members.${item}.name` },
                        },
                    },
                ),
            ],
        })
    }
    return component
}

export function confirmedButton(key, props, modal) {
    return {
        type: 'button',
        key,
        props: {
            actionName: key.split('.').at(-1),
            ...props,
            surface: 'modal',
        },
        surfaces: {
            modal: {
                key: 'modal',
                applyForm: null,
                unsavedChangesAlert: false,
                action: true,
                defaultFooter: true,
                closeAfterSubmit: true,
                content: { schema: [defaultFooter()] },
                ...modal,
            },
        },
    }
}

export function defaultFooter({ extras = [], submit = true } = {}) {
    return {
        type: 'slot',
        key: 'footer',
        props: { slot: 'footer' },
        schema: [
            {
                type: 'button',
                key: 'footer.cancel',
                props: { label: 'Cancel', modalLabel: 'cancel', close: true },
            },
            ...extras,
            ...(submit
                ? [
                      {
                          type: 'button',
                          key: 'footer.submit',
                          props: {
                              label: 'Confirm',
                              modalLabel: 'submit',
                              submit: true,
                          },
                      },
                  ]
                : []),
        ],
    }
}

export function modalButton(key, { label = 'Edit' } = {}) {
    return {
        type: 'button',
        key,
        surfaces: {
            modal: {
                key: 'modal',
                applyForm: 'editor',
                unsavedChangesAlert: false,
                props: {
                    heading: label,
                    submitActionLabel: 'Apply',
                    cancelActionLabel: 'Cancel',
                },
            },
        },
        props: {
            label,
            actionName: key.split('.').at(-1),
            surface: 'modal',
        },
    }
}

export function surfaceContent(state = {}, schema = []) {
    return {
        schema: [
            {
                type: 'form',
                key: 'editor',
                props: { state, submitActionLabel: null },
                schema,
            },
            {
                type: 'slot',
                key: 'footer',
                props: { slot: 'footer' },
                schema: [
                    {
                        type: 'button',
                        key: 'footer.apply',
                        props: { label: 'Apply', submit: 'editor' },
                    },
                    {
                        type: 'button',
                        key: 'footer.cancel',
                        props: { label: 'Cancel', close: true },
                    },
                ],
            },
        ],
    }
}

export function surfaceField(root = 'editor') {
    return {
        type: 'text-input',
        key: `${root}.name`,
        props: {
            name: 'name',
            label: 'Member name',
            type: 'text',
            live: null,
        },
    }
}
