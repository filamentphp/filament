import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    checkbox,
    component,
    form,
    SchemaStory,
    section,
    textInput,
} from './support/schema'

const emailOnly = { state: 'email_only' }
const contact = component(
    'grid',
    {},
    {
        gridContainer: true,
        schemaLayout: { columns: { '@md': 2 } },
        schema: [
            textInput(
                'name',
                'Full name',
                {},
                { columnSpan: { default: 'full' } },
            ),
            textInput(
                'email',
                'Email address',
                { type: 'email' },
                {
                    columnSpan: [
                        {
                            if: [
                                emailOnly,
                                { value: { default: 'full' } },
                                { value: { default: 1 } },
                            ],
                        },
                    ],
                },
            ),
            textInput(
                'phone',
                'Phone number',
                { type: 'tel' },
                {
                    hiddenWhen: emailOnly,
                    columnStart: { '@md': 2 },
                },
            ),
        ],
    },
)

const preferences = component(
    'group',
    {},
    {
        schemaLayout: { gap: 'compact' },
        schema: [checkbox('email_only', 'Contact by email only'), contact],
    },
)

const meta = {
    title: 'Layout/Grid',
    render: () => (
        <SchemaStory
            layout={{ rootHeadingLevel: 2 }}
            schema={[
                section({ heading: 'Contact details' }, [
                    form([preferences], {
                        name: 'Ada Lovelace',
                        email: 'ada@example.com',
                        phone: '+44 20 7946 0182',
                        email_only: false,
                    }),
                ]),
            ]}
        />
    ),
} satisfies Meta

export default meta
export const ContactDetails: StoryObj<typeof meta> = {}
