import '@filament-hq/ui/theme.css'
import type { Decorator, Preview } from '@storybook/react-vite'
import { useEffect } from 'react'

import { installServer, type Server } from '../stories/support/server'
import './preview.css'

const appearance: Decorator = (Story, { globals, parameters }) => {
    const { theme, direction, density, radius } = globals
    installServer(parameters.server as Server | undefined)

    useEffect(() => {
        const root = document.documentElement
        root.classList.toggle('dark', theme === 'dark')
        root.dir = direction
        root.style.setProperty('--fi-control-density', density)
        root.style.setProperty('--fi-layout-density', density)
        if (radius === 'default') root.style.removeProperty('--radius-md')
        else root.style.setProperty('--radius-md', radius)
    }, [theme, direction, density, radius])

    return (
        <div className="story-canvas">
            <Story />
        </div>
    )
}

const preview: Preview = {
    decorators: [appearance],
    parameters: {
        layout: 'fullscreen',
        controls: { expanded: true, sort: 'requiredFirst' },
    },
    initialGlobals: {
        theme: 'light',
        direction: 'ltr',
        density: '1',
        radius: 'default',
    },
    globalTypes: {
        theme: {
            description: 'Light or dark appearance',
            toolbar: {
                title: 'Theme',
                icon: 'mirror',
                items: [
                    { value: 'light', title: 'Light' },
                    { value: 'dark', title: 'Dark' },
                ],
                dynamicTitle: true,
            },
        },
        direction: {
            description: 'Reading direction',
            toolbar: {
                title: 'Direction',
                icon: 'transfer',
                items: [
                    { value: 'ltr', title: 'Left to right' },
                    { value: 'rtl', title: 'Right to left' },
                ],
                dynamicTitle: true,
            },
        },
        density: {
            description: '`--fi-control-density` and `--fi-layout-density`',
            toolbar: {
                title: 'Density',
                icon: 'component',
                items: [
                    { value: '0.5', title: 'Compact (0.5)' },
                    { value: '0.75', title: 'Snug (0.75)' },
                    { value: '1', title: 'Default (1)' },
                    { value: '1.25', title: 'Relaxed (1.25)' },
                ],
                dynamicTitle: true,
            },
        },
        radius: {
            description: 'The corner baseline, `--radius-md`',
            toolbar: {
                title: 'Radius',
                icon: 'circlehollow',
                items: [
                    { value: '0px', title: 'Square (0)' },
                    { value: '4px', title: 'Small (4px)' },
                    { value: 'default', title: 'Default (6px)' },
                    { value: '8px', title: 'Large (8px)' },
                    { value: '12px', title: 'Extra large (12px)' },
                ],
                dynamicTitle: true,
            },
        },
    },
}

export default preview
