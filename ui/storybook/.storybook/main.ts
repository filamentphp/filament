import filament from '@filament-hq/ui-vite-plugin'
import type { StorybookConfig } from '@storybook/react-vite'
import { mergeConfig } from 'vite'

import { collaborationServer } from './collaboration-server'

// An Amp orb portal serves Storybook from its public URL, besides `localhost`.
const allowedHosts = process.env.PUBLIC_URL
    ? [new URL(process.env.PUBLIC_URL).hostname]
    : []

const config: StorybookConfig = {
    framework: '@storybook/react-vite',
    stories: ['../stories/**/*.stories.tsx'],
    storySorts: [
        {
            order: [
                'Foundations',
                'Actions',
                'Fields',
                'Layout',
                'Infolists',
                'Tables',
                'Overlays',
                'Compositions',
            ],
        },
    ],
    core: {
        disableTelemetry: true,
        disableWhatsNewNotifications: true,
        allowedHosts,
        // `ui/vite.config.ts` only configures linting.
        builder: {
            name: '@storybook/builder-vite',
            options: { viteConfigPath: null },
        },
    },
    features: {
        sidebarOnboardingChecklist: false,
        menuOnboardingChecklist: false,
    },
    // Stories render through the same copied package, compiled CSS and icon modules as a panel.
    viteFinal: (viteConfig) =>
        mergeConfig(viteConfig, {
            plugins: [filament({ path: '..' }), collaborationServer()],
            server: { allowedHosts },
        }),
}

export default config
