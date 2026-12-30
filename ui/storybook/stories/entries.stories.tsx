import type { SchemaComponent, TextEntryProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { colors } from './support/layout'
import {
    button,
    component,
    entryItem,
    methodButton,
    SchemaStory,
    section,
    slot,
    textEntry,
    textEntryProps,
} from './support/schema'
import { delay, type Server } from './support/server'

const meta = {
    title: 'Infolists/Text entry',
    args: textEntryProps('Status', 'Published', {
        badge: true,
        color: 'success',
        icon: 'heroicon-check-circle',
        helperText: 'Published on 12 December 2026.',
    }),
    argTypes: {
        color: { control: 'select', options: colors },
        iconColor: { control: 'select', options: colors },
        alignment: {
            control: 'inline-radio',
            options: ['start', 'center', 'end', 'justify'],
        },
        size: { control: 'inline-radio', options: ['xs', 'sm', 'md', 'lg'] },
        weight: {
            control: 'select',
            options: ['normal', 'medium', 'semibold', 'bold'],
        },
        fontFamily: {
            control: 'inline-radio',
            options: ['sans', 'serif', 'mono'],
        },
    },
    render: (props) => (
        <SchemaStory schema={[component('text-entry', props)]} />
    ),
} satisfies Meta<TextEntryProps>

export default meta
type Story = StoryObj<typeof meta>

/** A labelled read-only value. Change its props in Controls. */
export const Playground: Story = {}

export const RichContent: Story = {
    render: () => (
        <SchemaStory
            schema={[
                textEntry('Saved post', null, {
                    html: true,
                    richContent: true,
                    items: [
                        entryItem({
                            html: '<h2>Studio hours</h2><p>Our <span class="color" data-color="brand" style="--color: #4338ca; --dark-color: #a5b4fc">summer timetable</span> starts on 1 May.</p><div class="grid-layout" data-cols="2" data-from-breakpoint="sm"><div class="grid-layout-col" data-col-span="1"><p><strong>Weekdays</strong></p><p>8 am to 6 pm</p></div><div class="grid-layout-col" data-col-span="1"><p><strong>Saturday</strong></p><p>10 am to 4 pm</p></div></div><details><summary>Getting here</summary><div data-type="detailsContent"><p>Use the entrance on King Street. <a href="https://example.com/directions">Get directions</a></p></div></details>',
                            plain: 'Studio hours Our summer timetable starts on 1 May. Weekdays 8 am to 6 pm Saturday 10 am to 4 pm Getting here Use the entrance on King Street. Get directions',
                        }),
                    ],
                }),
            ]}
        />
    ),
}

export const Formatting: Story = {
    render: () => (
        <SchemaStory
            wide
            layout={{ columns: { default: 1, md: 2 } }}
            schema={[
                textEntry('Customer', 'Ada Lovelace', { weight: 'semibold' }),
                textEntry('Email', 'ada@example.com', {
                    icon: 'heroicon-envelope',
                    url: 'mailto:ada@example.com',
                    copyable: true,
                    copyMessage: 'Email copied',
                }),
                textEntry('Total', null, {
                    items: [
                        entryItem('1250.00', {
                            currency: 'USD',
                            numberLocale: 'en',
                        }),
                    ],
                    size: 'lg',
                    weight: 'semibold',
                }),
                textEntry('Order ID', 'ord_3021_9fb2', {
                    fontFamily: 'mono',
                    copyable: true,
                }),
                textEntry('Website', 'acme.example.com', {
                    url: 'https://acme.example.com',
                    openUrlInNewTab: true,
                    color: 'primary',
                    icon: 'heroicon-arrow-top-right-on-square',
                    iconPosition: 'after',
                }),
                textEntry('Phone', null, { placeholder: 'Not provided' }),
            ]}
        />
    ),
}

/** Lists of values from `items`, as badges, bullets, or with a limit. */
export const Lists: Story = {
    render: () => (
        <SchemaStory
            wide
            layout={{ columns: { default: 1, md: 2 } }}
            schema={[
                textEntry('Tags', null, {
                    badge: true,
                    items: [
                        entryItem('Design', { color: 'info' }),
                        entryItem('Urgent', {
                            color: 'danger',
                            icon: 'heroicon-fire',
                        }),
                        entryItem('Q1', { color: 'gray' }),
                    ],
                }),
                textEntry('Members', null, {
                    bulleted: true,
                    items: [
                        'Ada Lovelace',
                        'Grace Hopper',
                        'Linus Torvalds',
                    ].map((name) => entryItem(name)),
                }),
                textEntry('Regions', null, {
                    limitList: 3,
                    listWithLineBreaks: true,
                    items: [
                        'Europe',
                        'United States',
                        'Canada',
                        'Australia',
                        'Japan',
                        'Brazil',
                    ].map((name) => entryItem(name)),
                }),
                textEntry('Integrations', null, {
                    badge: true,
                    limitList: 2,
                    moreListItemsCount: 5,
                    items: [
                        entryItem('Slack', { color: 'primary' }),
                        entryItem('GitHub', { color: 'primary' }),
                    ],
                }),
            ]}
        />
    ),
}

export const LongText: Story = {
    render: () => (
        <SchemaStory
            schema={[
                textEntry(
                    'Summary',
                    'The onboarding flow lets new members join a workspace from an invite link, choose their notification preferences and pick the projects they want to follow. It replaces the three-step wizard, which most people abandoned at the second step.',
                    {
                        lineClamp: 2,
                        tooltip: 'Open the project to read the full summary',
                    },
                ),
                textEntry(
                    'Release notes',
                    '**Faster search.** Results now load as you type.\n\n- New keyboard shortcuts\n- Fixed the export timeout',
                    { html: true, markdown: true, prose: true },
                ),
            ]}
        />
    ),
}

export const LabelsAndHints: Story = {
    render: () => (
        <SchemaStory
            schema={[
                section({ heading: 'Subscription' }, [
                    textEntry('Plan', 'Team', { inlineLabel: true }),
                    textEntry(
                        'Seats',
                        '12 of 20',
                        {
                            inlineLabel: true,
                            hint: '8 left',
                            hintColor: 'success',
                        },
                        {
                            schema: [
                                slot('hintActions', [
                                    button('Add seats', { trigger: 'link' }),
                                ]),
                            ],
                        },
                    ),
                    textEntry('Renews', '1 February 2027', {
                        inlineLabel: true,
                        hintIcon: 'heroicon-information-circle',
                        hintIconTooltip: 'Billed yearly in advance.',
                    }),
                    textEntry(
                        'Hidden label',
                        'The label is only for screen readers.',
                        { hiddenLabel: true },
                    ),
                ]),
            ]}
        />
    ),
}

const notes =
    '**Faster search.** Results now load as you type.\n\n- New keyboard shortcuts\n- Fixed the export timeout'

const server: Server = ({ component, method }) =>
    component === 'notes.@action.edit' && method === 'action'
        ? { result: null }
        : { result: null, outcome: 'failure', message: 'Unknown action.' }

/** Rich content keeps its paragraphs and lists when it links, copies or runs an action: the link or button covers it. */
export const RichContentActions: Story = {
    parameters: { server },
    render: () => (
        <SchemaStory
            schema={[
                textEntry('Release notes', notes, {
                    markdown: true,
                    url: '#release-notes',
                    tooltip: 'Open the full release notes',
                }),
                textEntry('Changelog', notes, {
                    markdown: true,
                    copyable: true,
                }),
                textEntry(
                    'Draft notes',
                    notes,
                    { markdown: true, tooltip: 'Edit the draft' },
                    {
                        key: 'notes',
                        schema: [
                            slot('action', [
                                methodButton(
                                    'Edit notes',
                                    'edit',
                                    {},
                                    {
                                        key: 'notes.@action.edit',
                                    },
                                ),
                            ]),
                        ],
                    },
                ),
            ]}
        />
    ),
}

const lazyEntry = (
    key: string,
    label: string,
    group?: string,
    entry: { hiddenLabel?: boolean; inlineLabel?: boolean } = {},
): SchemaComponent => ({
    type: 'text-entry',
    key,
    props: {},
    lazyLoaded: {
        target: 'component',
        entry: { label, hiddenLabel: false, inlineLabel: false, ...entry },
        ...(group && { group }),
    },
})

const lazyStates: Record<string, [string, string | number | null]> = {
    score: ['Health score', 87],
    rank: ['Risk rank', 0],
    owner: ['Owner', 'Ada Lovelace'],
    forecast: ['Forecast', null],
}
let forecastAttempts = 0

/**
 * Entries whose state loads after the page renders. The health score and risk
 * rank load in one grouped read, and the forecast fails once so it can be retried.
 */
export const LazyLoadedState: Story = {
    parameters: {
        server: (async ({ component, arguments: methodArguments }) => {
            await delay(1500)
            const keys = (methodArguments.components as
                string[] | undefined) ?? [component]
            if (component === 'forecast' && forecastAttempts++ % 2 === 0)
                return { result: null }
            const nodes = keys.map((key) =>
                textEntry(
                    lazyStates[key][0],
                    lazyStates[key][1],
                    {
                        inlineLabel: key === 'owner',
                        placeholder: 'No forecast',
                    },
                    { key },
                ),
            )
            return { result: methodArguments.components ? nodes : nodes[0] }
        }) satisfies Server,
    },
    render: () => (
        <SchemaStory
            schema={[
                lazyEntry('score', 'Health score', 'metrics'),
                lazyEntry('rank', 'Risk rank', 'metrics'),
                lazyEntry('owner', 'Owner', undefined, { inlineLabel: true }),
                lazyEntry('forecast', 'Forecast'),
            ]}
        />
    ),
}
