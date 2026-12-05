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
            </header>
            <main className="fi-main">
                <h1 className="fi-header-heading">{heading}</h1>
                {children}
            </main>
        </div>
    )
}
