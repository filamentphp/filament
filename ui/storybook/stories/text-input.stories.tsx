import { registerMasks, type TextInputFieldProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { colors, textControls } from './support/layout'
import {
    button,
    component,
    form,
    SchemaStory,
    slot,
    textInput,
    textInputProps,
} from './support/schema'
import { rejectWith } from './support/server'

const meta = {
    title: 'Fields/Text input',
    args: textInputProps('name', 'Project name', {
        placeholder: 'Acme website',
        helperText: 'Shown on invoices and in the sidebar.',
    }),
    argTypes: {
        ...textControls(
            'placeholder',
            'helperText',
            'prefix',
            'suffix',
            'prefixIcon',
            'suffixIcon',
            'hint',
            'hintIcon',
            'hintIconTooltip',
            'inputMode',
            'autocomplete',
            'autocapitalize',
        ),
        type: {
            control: 'select',
            options: [
                'text',
                'email',
                'password',
                'tel',
                'url',
                'numeric',
                'integer',
            ],
        },
        prefixIconColor: { control: 'select', options: colors },
        suffixIconColor: { control: 'select', options: colors },
        hintColor: { control: 'select', options: colors },
    },
    render: (props) => (
        <SchemaStory
            schema={[form([component('text-input', props)], { name: '' })]}
        />
    ),
} satisfies Meta<TextInputFieldProps>

export default meta
type Story = StoryObj<typeof meta>

/** Every prop the backends send for a `text-input`. Change them in Controls. */
export const Playground: Story = {}

export const Types: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        textInput('name', 'Name', { autocomplete: 'name' }),
                        textInput('email', 'Email address', { type: 'email' }),
                        textInput('password', 'Password', {
                            type: 'password',
                            revealable: true,
                        }),
                        textInput('phone', 'Phone', { type: 'tel' }),
                        textInput('website', 'Website', { type: 'url' }),
                        textInput('seats', 'Seats', {
                            type: 'integer',
                            minValue: 1,
                            maxValue: 500,
                            step: 1,
                        }),
                        textInput('price', 'Price', {
                            type: 'numeric',
                            step: 0.01,
                            minValue: 0,
                            inputMode: 'decimal',
                        }),
                    ],
                    {
                        name: 'Ada Lovelace',
                        email: 'ada@example.com',
                        password: 'analytical-engine',
                        phone: '+44 20 7946 0958',
                        website: 'https://example.com',
                        seats: 12,
                        price: 49.99,
                    },
                ),
            ]}
        />
    ),
}

export const Affixes: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        textInput('domain', 'Domain', {
                            prefix: 'https://',
                            suffix: '.example.com',
                        }),
                        textInput('handle', 'Handle', {
                            prefix: '@',
                            inlinePrefix: true,
                        }),
                        textInput('search', 'Search', {
                            prefixIcon: 'heroicon-magnifying-glass',
                            inlinePrefix: true,
                            placeholder: 'Search projects',
                        }),
                        textInput('amount', 'Amount', {
                            type: 'numeric',
                            prefix: '$',
                            suffix: 'USD',
                            inlinePrefix: true,
                        }),
                        textInput('verified', 'Verified email', {
                            type: 'email',
                            suffixIcon: 'heroicon-check-circle',
                            suffixIconColor: 'success',
                        }),
                        textInput('weight', 'Weight', {
                            type: 'numeric',
                            suffix: 'kg',
                            inlineSuffix: true,
                        }),
                    ],
                    {
                        domain: 'acme',
                        handle: 'ada',
                        search: '',
                        amount: 1200,
                        verified: 'ada@example.com',
                        weight: 2.4,
                    },
                ),
            ]}
        />
    ),
}

/** Buttons attached to the input through the `prefixActions` and `suffixActions` slots. */
export const WithAttachedActions: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        textInput(
                            'token',
                            'API token',
                            { readOnly: true, copyable: true },
                            {
                                schema: [
                                    slot('suffixActions', [
                                        button(
                                            'Regenerate',
                                            {
                                                trigger: 'iconButton',
                                                icon: 'heroicon-arrow-path',
                                                tooltip: 'Regenerate token',
                                                action: {
                                                    method: 'action',
                                                    writing: true,
                                                },
                                            },
                                            { key: 'form.token.regenerate' },
                                        ),
                                    ]),
                                ],
                            },
                        ),
                        textInput(
                            'website',
                            'Website',
                            { type: 'url', prefix: 'https://' },
                            {
                                schema: [
                                    slot('suffixActions', [
                                        button('Visit', {
                                            trigger: 'iconButton',
                                            icon: 'heroicon-arrow-top-right-on-square',
                                            url: 'https://example.com',
                                            openUrlInNewTab: true,
                                        }),
                                    ]),
                                ],
                            },
                        ),
                        textInput(
                            'slug',
                            'Slug',
                            {},
                            {
                                schema: [
                                    slot('prefixActions', [
                                        button('Generate from name', {
                                            trigger: 'iconButton',
                                            icon: 'heroicon-sparkles',
                                            color: 'primary',
                                        }),
                                    ]),
                                    slot('suffixActions', [
                                        button('Clear', {
                                            trigger: 'iconButton',
                                            icon: 'heroicon-x-mark',
                                        }),
                                    ]),
                                ],
                            },
                        ),
                        textInput(
                            'coupon',
                            'Coupon',
                            { placeholder: 'SPRING25' },
                            {
                                schema: [
                                    slot('suffixActions', [
                                        button(
                                            'Apply',
                                            {
                                                trigger: 'link',
                                                action: {
                                                    method: 'action',
                                                    writing: false,
                                                },
                                            },
                                            { key: 'form.coupon.apply' },
                                        ),
                                    ]),
                                ],
                            },
                        ),
                    ],
                    {
                        token: 'sk_live_51HvA2pK9rQ8xT0mF3',
                        website: 'example.com',
                        slug: 'acme-website',
                        coupon: '',
                    },
                ),
            ]}
        />
    ),
}

/** A hint beside the label, with its own icon, tooltip and actions in the `hintActions` slot. */
export const HintsAndHelperText: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        textInput('name', 'Display name', {
                            hint: 'Public',
                            hintIcon: 'heroicon-globe-alt',
                            hintIconTooltip:
                                'Everyone in the workspace can see this.',
                            helperText: 'Use the name your team knows you by.',
                        }),
                        textInput(
                            'password',
                            'Password',
                            { type: 'password', revealable: true },
                            {
                                schema: [
                                    slot('hintActions', [
                                        button('Forgot password?', {
                                            trigger: 'link',
                                            url: '#',
                                        }),
                                    ]),
                                ],
                            },
                        ),
                        textInput('limit', 'Monthly limit', {
                            hint: 'Over budget',
                            hintColor: 'danger',
                            hintIcon: 'heroicon-exclamation-triangle',
                            type: 'integer',
                            suffix: 'requests',
                        }),
                    ],
                    { name: 'Ada', password: '', limit: 12000 },
                ),
            ]}
        />
    ),
}

export const States: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        textInput('empty', 'Empty', {
                            placeholder: 'Placeholder text',
                        }),
                        textInput('required', 'Required', { required: true }),
                        textInput('disabled', 'Disabled', { disabled: true }),
                        textInput('readOnly', 'Read-only', { readOnly: true }),
                        textInput('disabledAffixes', 'Disabled with affixes', {
                            disabled: true,
                            prefix: 'https://',
                            suffixIcon: 'heroicon-globe-alt',
                        }),
                    ],
                    {
                        empty: '',
                        required: 'Ada',
                        disabled: 'Locked by an administrator',
                        readOnly: 'proj_8f2k1',
                        disabledAffixes: 'example.com',
                    },
                ),
            ]}
        />
    ),
}

/** Messages from a rejected submission. The story submits once on load. */
export const ValidationErrors: Story = {
    parameters: {
        server: rejectWith({
            email: 'The email address must be a valid email address.',
            domain: 'The domain has already been taken.',
            password: [
                'The password must be at least 12 characters.',
                'The password must contain at least one number.',
            ],
        }),
    },
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        textInput('email', 'Email address', {
                            type: 'email',
                            required: true,
                        }),
                        textInput('domain', 'Domain', {
                            prefix: 'https://',
                            suffix: '.example.com',
                        }),
                        textInput('password', 'Password', {
                            type: 'password',
                            revealable: true,
                            helperText:
                                'At least 12 characters, with a number.',
                        }),
                    ],
                    { email: 'ada@', domain: 'acme', password: 'short' },
                ),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button', { name: 'Save' }))
    },
}

export const LabelPlacement: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        textInput('above', 'Label above'),
                        textInput('inline', 'Inline label', {
                            inlineLabel: true,
                        }),
                        textInput('hidden', 'Hidden label', {
                            hiddenLabel: true,
                            placeholder: 'The label is only for screen readers',
                        }),
                    ],
                    { above: '', inline: '', hidden: '' },
                ),
            ]}
        />
    ),
}

registerMasks({
    cardNumber: (input) =>
        input.startsWith('34') || input.startsWith('37')
            ? '9999 999999 99999'
            : '9999 9999 9999 9999',
})

/** Patterns, a registered dynamic mask and the built-in `money` mask format the text as the user types. */
export const Masks: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        textInput('phone', 'Phone', {
                            type: 'tel',
                            mask: '(999) 999-9999',
                            hasStateCleanup: true,
                        }),
                        textInput('birthday', 'Birthday', {
                            mask: '99/99/9999',
                            placeholder: 'MM/DD/YYYY',
                        }),
                        textInput('card', 'Card number', {
                            mask: { name: 'cardNumber' },
                            prefixIcon: 'heroicon-credit-card',
                            inlinePrefix: true,
                        }),
                        textInput('amount', 'Amount', {
                            type: 'numeric',
                            mask: {
                                name: 'money',
                                arguments: {
                                    decimalSeparator: '.',
                                    thousandsSeparator: ',',
                                    precision: 2,
                                },
                            },
                            hasStateCleanup: true,
                            prefix: '$',
                            inlinePrefix: true,
                        }),
                        textInput('minutes', 'Break', {
                            type: 'integer',
                            mask: '99',
                            suffix: 'min',
                            minValue: 0,
                            maxValue: 59,
                        }),
                    ],
                    {
                        phone: '5551234567',
                        birthday: '',
                        card: '378282246310005',
                        amount: 1234567.5,
                        minutes: 15,
                    },
                ),
            ]}
        />
    ),
}

export const Suggestions: Story = {
    args: textInputProps('framework', 'Framework', {
        datalist: ['Laravel', 'Rails', 'Django', 'Phoenix', 'Next.js'],
        placeholder: 'Start typing',
        helperText:
            'The browser suggests these values, but any value is accepted.',
    }),
}
