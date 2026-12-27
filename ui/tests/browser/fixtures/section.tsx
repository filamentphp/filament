import {
    Schema,
    Section,
    TextInput,
    type Expression,
    type SchemaComponent,
} from '@filament-hq/ui/react'
import { createRoot } from 'react-dom/client'

import { MethodsUrlContext } from '../../../react/call-method'

const layout: Expression = { state: 'layout' }
const isLayout = (value: string): Expression => ({
    eq: [layout, { value }],
})
const whenLayout = (
    value: string,
    then: string,
    otherwise: string,
): Expression => ({
    if: [isLayout(value), { value: then }, { value: otherwise }],
})

const input = (name: string, label: string): SchemaComponent => ({
    type: 'text-input',
    key: `settings.billing.${name}`,
    props: {
        name,
        label,
        type: 'text',
        helperText: null,
        required: false,
        disabled: false,
        live: null,
        placeholder: null,
        prefix: null,
        suffix: null,
        maxLength: null,
        datalist: [],
        revealable: false,
    },
})

const schema: SchemaComponent[] = [
    {
        type: 'form',
        key: 'settings',
        props: {
            state: {
                layout: 'card',
                email: 'billing@example.com',
                'footer.note': 'Accounts',
            },
            submitActionLabel: 'Save billing',
        },
        schema: [
            {
                type: 'section',
                key: 'settings.billing',
                props: {
                    heading: 'Billing settings',
                    description: 'Choose where invoices are sent.',
                },
                expressions: {
                    heading: whenLayout('headerless', '', 'Billing settings'),
                    description: whenLayout(
                        'headerless',
                        '',
                        'Choose where invoices are sent.',
                    ),
                    headingLevel: {
                        if: [
                            isLayout('invalid-array'),
                            { value: ['h3'] },
                            whenLayout('invalid', 'script', 'h3'),
                        ],
                    },
                    aside: isLayout('aside'),
                },
                schema: [
                    {
                        type: 'slot',
                        key: 'settings.billing.afterHeader',
                        props: { slot: 'afterHeader' },
                        schema: [
                            {
                                type: 'text',
                                props: { content: 'Monthly plan' },
                                hiddenWhen: isLayout('headerless'),
                            },
                        ],
                    },
                    {
                        type: 'slot',
                        key: 'settings.billing.footer',
                        props: { slot: 'footer' },
                        schema: [input('footer.note', 'Footer reference')],
                    },
                    input('layout', 'Presentation'),
                    input('email', 'Billing email'),
                ],
            },
        ],
    },
]

createRoot(document.getElementById('root')!).render(
    <MethodsUrlContext.Provider value="/">
        <main style={{ maxWidth: 1200, margin: '0 auto', padding: 24 }}>
            <h1>Workspace settings</h1>
            <div className="fi-sc">
                <Section
                    heading="General"
                    description="Your workspace details."
                >
                    <TextInput
                        label="Workspace name"
                        defaultValue="Acme Studio"
                    />
                </Section>
                <div data-testid="headerless">
                    <Section heading=" " description={null} aside>
                        <TextInput label="Reference" defaultValue="ACME-2048" />
                    </Section>
                </div>
                <div data-testid="description-only">
                    <Section heading="" description="Optional delivery notes.">
                        <TextInput label="Delivery notes" />
                    </Section>
                </div>
                <div data-testid="aside-width">
                    <Section
                        heading="Notifications"
                        description="Choose which workspace updates arrive in your inbox, including important billing and security notices."
                        aside
                        slots={{
                            afterHeader: (
                                <TextInput
                                    label="Notification summary"
                                    defaultValue="Weekly updates"
                                />
                            ),
                            footer: (
                                <TextInput
                                    label="Notification footer"
                                    defaultValue="Unsubscribe at any time."
                                />
                            ),
                        }}
                    >
                        <TextInput
                            label="Notification email"
                            defaultValue="team@example.com"
                        />
                    </Section>
                </div>
                <div data-testid="slot-only-header">
                    <Section
                        heading=""
                        slots={{
                            afterHeader: (
                                <TextInput label="Header without heading" />
                            ),
                            footer: 'Prices exclude tax.',
                        }}
                    >
                        <TextInput label="Slot-only body" />
                    </Section>
                </div>
                <div data-testid="presentation">
                    <Section
                        heading=""
                        description={null}
                        label="Shipping address"
                        icon="heroicon-credit-card"
                        iconColor="primary"
                        iconSize="md"
                        compact
                        secondary
                        divided
                        contained={false}
                        aside
                        collapsible
                        extraAttributes={{
                            class: 'custom-section',
                            'data-extra': 'kept',
                        }}
                        slots={{
                            beforeLabel: 'Before label',
                            afterLabel: 'After label',
                            aboveContent: 'Above content',
                            belowContent: 'Below content',
                        }}
                    >
                        <TextInput label="Street" />
                        <TextInput label="City" />
                    </Section>
                </div>
                <div data-testid="label-slots-only">
                    <Section
                        heading="Contact"
                        description={null}
                        slots={{ afterLabel: 'Orphan label slot' }}
                    >
                        <TextInput label="Contact email" />
                    </Section>
                </div>
                <Schema schema={schema} />
                <Section heading="Nested settings" description={null} aside>
                    <Section
                        heading="Nested details"
                        headingLevel="h3"
                        description={null}
                        aside
                    >
                        <TextInput
                            label="Nested reference"
                            defaultValue="Internal"
                        />
                    </Section>
                </Section>
            </div>
        </main>
    </MethodsUrlContext.Provider>,
)
