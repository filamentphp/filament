import { Head } from '@inertiajs/react'
import type { ReactNode } from 'react'

import type { Panel } from '../core/contract'
import { UserMenu } from './user-menu'

interface SimpleLayoutProps {
    panel: Panel
    page: { title: string }
    children: ReactNode
}

export function SimpleLayout({ panel, page, children }: SimpleLayoutProps) {
    return (
        <div className="fi-simple-layout" data-panel={panel.id}>
            <Head title={`${page.title} - ${panel.brandName}`} />
            {panel.userMenu && (
                <div className="fi-simple-user-menu-ctn">
                    <UserMenu {...panel.userMenu} />
                </div>
            )}
            <main id="fi-main-content" className="fi-simple-main" tabIndex={-1}>
                {children}
            </main>
        </div>
    )
}
