import { Head } from '@inertiajs/react'
import type { ReactNode } from 'react'

import type { Panel } from '../core/contract'
import { PanelActions } from './panel-layout'

interface SimpleLayoutProps {
    panel: Panel
    page: { title: string }
    children: ReactNode
}

export function SimpleLayout({ panel, page, children }: SimpleLayoutProps) {
    return (
        <div className="fi-simple-layout" data-panel={panel.id}>
            <Head title={`${page.title} - ${panel.brandName}`} />
            <main id="fi-main-content" className="fi-simple-main" tabIndex={-1}>
                {children}
                <PanelActions
                    panel={panel}
                    className="fi-simple-page-actions"
                />
            </main>
        </div>
    )
}
