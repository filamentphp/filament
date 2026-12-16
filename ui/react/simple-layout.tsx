import { Head } from '@inertiajs/react'
import type { ReactNode, Ref } from 'react'

import type { Panel } from '../core/contract'
import { LogoutButton } from './panel-layout'

interface SimpleLayoutProps {
    panel: Panel
    page: { title: string }
    children: ReactNode
    ref?: Ref<HTMLElement>
}

export function SimpleLayout({ panel, page, children, ref }: SimpleLayoutProps) {
    return (
        <div className="fi-simple-layout" data-panel={panel.id}>
            <Head title={`${page.title} - ${panel.brandName}`} />
            <main className="fi-simple-main" ref={ref}>
                {children}
                {panel.logoutUrl && <LogoutButton url={panel.logoutUrl} />}
            </main>
        </div>
    )
}
