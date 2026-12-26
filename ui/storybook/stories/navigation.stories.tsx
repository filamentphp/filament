import {
    type NavigationItem,
    SidebarItem,
    TopbarItem,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { useState } from 'react'

const items: NavigationItem[] = [
    {
        label: 'Overview',
        icon: 'heroicon-o-home',
        url: '#overview',
        active: false,
    },
    {
        label: 'Sales',
        key: 'sales',
        icon: 'heroicon-o-shopping-bag',
        active: false,
        custom: true,
        childItems: [
            {
                label: 'Orders',
                url: '#orders',
                badge: '12',
                badgeColor: 'warning',
                badgeTooltip: 'Awaiting payment',
                active: true,
            },
            { label: 'Returns', url: '#returns', badge: '0', active: false },
            { label: 'Customers', url: '#customers', active: false },
        ],
    },
    {
        label: 'Help center',
        url: 'https://example.org/help',
        custom: true,
        openUrlInNewTab: true,
        extraAttributes: { 'data-track': 'help' },
        active: false,
        badge: 'New',
        badgeColor: 'success',
    },
]

const meta = { title: 'Layout/Navigation' } satisfies Meta
export default meta
type Story = StoryObj<typeof meta>

export const Topbar: Story = {
    render: function Topbar() {
        const [container, setContainer] = useState<HTMLElement | null>(null)

        return (
            <nav className="fi-topbar" ref={setContainer}>
                <span className="fi-logo">Acme</span>
                <ul className="fi-topbar-nav-groups">
                    {items.map((item) => (
                        <TopbarItem
                            key={item.key ?? item.url ?? item.label}
                            item={item}
                            container={container}
                        />
                    ))}
                </ul>
            </nav>
        )
    },
}

export const Sidebar: Story = {
    render: () => (
        <div className="story-row" style={{ alignItems: 'start', gap: '2rem' }}>
            {['expanded', 'collapsed'].map((mode) => (
                <nav key={mode} aria-label={mode}>
                    <ul
                        style={{
                            margin: 0,
                            padding: 0,
                            width: mode === 'expanded' ? '15rem' : '2.5rem',
                        }}
                    >
                        {items.map((item) => (
                            <SidebarItem
                                key={item.key ?? item.url ?? item.label}
                                item={item}
                                collapsed={mode === 'collapsed'}
                            />
                        ))}
                    </ul>
                </nav>
            ))}
        </div>
    ),
}
