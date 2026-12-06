import { Head, Link } from '@inertiajs/react'
import type { ReactNode } from 'react'

import type { Panel } from '../core/contract'

export interface PanelLayoutProps {
    panel: Panel
    heading: string
    children: ReactNode
}

export function PanelLayout({ panel, heading, children }: PanelLayoutProps) {
    return (
        <div className="fi-layout" data-panel={panel.id}>
            <Head title={`${heading} - ${panel.brandName}`} />
            <header className="fi-topbar">
                <Link href={panel.path} className="fi-logo">
                    {panel.brandName}
                </Link>
                <nav className="fi-topbar-nav" aria-label="Main">
                    <ul className="fi-topbar-nav-groups">
                        {panel.navigation.map((item) => (
                            <li
                                key={item.url}
                                className={
                                    item.isActive
                                        ? 'fi-topbar-item fi-active'
                                        : 'fi-topbar-item'
                                }
                            >
                                <Link
                                    href={item.url}
                                    className="fi-topbar-item-btn"
                                    aria-current={
                                        item.isActive ? 'page' : undefined
                                    }
                                >
                                    <span className="fi-topbar-item-label">
                                        {item.label}
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </nav>
            </header>
            <main className="fi-main">
                <h1 className="fi-header-heading">{heading}</h1>
                {children}
            </main>
        </div>
    )
}
