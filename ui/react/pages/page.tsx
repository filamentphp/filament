import { router } from '@inertiajs/react'
import { useLayoutEffect } from 'react'

import type { Notification, Page as PageData, Panel } from '../../core/contract'
import { MethodsUrlContext } from '../call-method'
import { DisclosureScope } from '../disclosure'
import { sendNotification } from '../notification-queue'
import { Notifications } from '../notifications'
import { PageHeader, PanelLayout } from '../panel-layout'
import { PresenceScope } from '../presence'
import { Schema } from '../schema'
import { SimpleLayout } from '../simple-layout'

export interface PageProps {
    panel: Panel
    page: PageData
}

/** Every panel page: the panel's layout around the page's schema. */
export default function Page({ panel, page }: PageProps) {
    const scope = panel.databaseNotifications?.scope
    // Inertia skips the flash event when restoring a page from history.
    useLayoutEffect(
        () =>
            router.on('flash', ({ detail }) => {
                const messages = detail.flash.filamentNotifications as
                    Notification[] | undefined
                for (const message of messages ?? []) {
                    const popup = { ...message, scope }
                    sendNotification(popup)
                }
            }),
        [scope],
    )
    const Layout = page.simple ? SimpleLayout : PanelLayout
    const content = (
        <Schema
            className={page.simple ? 'fi-simple-page-content' : undefined}
            schema={page.schema}
            layout={page.schemaLayout}
        />
    )

    return (
        <Notifications {...panel.notifications} scope={scope}>
            <Layout panel={panel} page={page}>
                <MethodsUrlContext.Provider
                    key={page.methodsUrl}
                    value={page.methodsUrl}
                >
                    <DisclosureScope
                        panelId={panel.id}
                        pageUrl={page.methodsUrl}
                    >
                        {page.simple ? (
                            content
                        ) : (
                            <PresenceScope>
                                <PageHeader page={page} />
                                <div className="fi-page-content">{content}</div>
                            </PresenceScope>
                        )}
                    </DisclosureScope>
                </MethodsUrlContext.Provider>
            </Layout>
        </Notifications>
    )
}
