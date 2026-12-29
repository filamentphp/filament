import {
    type MultiFactorAuthenticationProps,
    Notifications,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { component, SchemaStory } from './support/schema'
import type { Server } from './support/server'

const qrCode = `data:image/svg+xml,${encodeURIComponent(`
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 25 25">
    <path fill="white" d="M0 0h25v25H0z"/>
    <path fill-rule="evenodd" d="M2 2h7v7H2zM3 3h5v5H3zM4 4h3v3H4zM16 2h7v7h-7zM17 3h5v5h-5zM18 4h3v3h-3zM2 16h7v7H2zM3 17h5v5H3zM4 18h3v3H4zM11 2h1v4h2v3h-3zM2 10h4v2h3v2H2zM11 10h2v2h4v-2h4v2h2v3h-4v-2h-4v4h2v-2h1v5h5v3h-7v-2h-2v2h-3v-4h2v-5h-2zM20 16h3v2h-3z"/>
</svg>`)}`

const server: Server = ({ arguments: { operation, provider, code } }) => {
    if (code === '000000')
        return {
            result: null,
            errors: { code: 'The code you entered is invalid.' },
        }
    if (operation === 'begin' && provider === 'app') {
        return { result: { secret: 'EXAMPLE-SETUP-KEY', qrCode } }
    }
    if (
        operation === 'send' ||
        operation === 'resend' ||
        operation === 'begin'
    ) {
        return {
            result: {},
            notifications: [
                {
                    title:
                        operation === 'resend'
                            ? "We've sent you a new code by email"
                            : 'Code sent',
                    status: 'success',
                },
            ],
        }
    }
    if (
        provider === 'app' &&
        (operation === 'regenerate' || operation === 'confirm')
    ) {
        return {
            result: {
                recoveryCodes: Array.from(
                    { length: 8 },
                    (_, index) => `example-${index + 1}`,
                ),
            },
        }
    }
    return { result: {} }
}

const meta = {
    title: 'Panels/Multi-factor authentication',
    args: {
        mode: 'profile',
        providers: [
            { id: 'app', enabled: true },
            { id: 'email', enabled: false },
        ],
        recoverable: true,
        regenerableRecoveryCodes: true,
        revealablePasswords: true,
    },
    parameters: { server },
    render: (props) => (
        <Notifications>
            <SchemaStory
                schema={[
                    component('multi-factor-authentication', props, {
                        key: 'multiFactorAuthentication',
                    }),
                ]}
            />
        </Notifications>
    ),
} satisfies Meta<MultiFactorAuthenticationProps>

export default meta
type Story = StoryObj<MultiFactorAuthenticationProps>

export const Profile: Story = {}
export const OnlyAcceptedMethod: Story = {
    args: {
        providers: [{ id: 'app', enabled: true, canDisable: false }],
    },
}
export const Setup: Story = {
    args: {
        mode: 'setup',
        providers: [
            { id: 'app', enabled: false },
            { id: 'email', enabled: false },
        ],
    },
}
/** Enter `000000` to show a validation error. */
export const Challenge: Story = {
    args: {
        mode: 'challenge',
        providers: [
            { id: 'app', enabled: true },
            { id: 'email', enabled: true },
        ],
    },
}
