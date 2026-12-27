import { router } from '@inertiajs/react'
import { useLayoutEffect, useMemo } from 'react'

import type { Notification, Page as PageData, Panel } from '../../core/contract'
import { MethodsUrlContext } from '../call-method'
import { DisclosureScope } from '../disclosure'
import {
    ErrorNotificationsContext,
    notifyRequestFailure,
} from '../error-notifications'
import { sendNotification } from '../notification-queue'
import { createLazyGroups, LazyGroupsContext } from '../lazy-content'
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
    const errorNotifications = page.errorNotifications
    useLayoutEffect(() => {
        if (!errorNotifications) return
        const removeHttpException = router.on('httpException', (event) => {
            // An Inertia response with an error status still renders its page.
            if (event.detail.response.headers['x-inertia']) return
            if (
                notifyRequestFailure(
                    errorNotifications,
                    event.detail.response.status,
                )
            )
                event.preventDefault()
        })
        const removeNetworkError = router.on('networkError', () => {
            notifyRequestFailure(errorNotifications, undefined)
        })
        return () => {
            removeHttpException()
            removeNetworkError()
        }
    }, [errorNotifications])
    const Layout = page.simple ? SimpleLayout : PanelLayout
    // The page's header and content load explicit lazy groups together.
    const lazyGroups = useMemo(createLazyGroups, [page.methodsUrl])
    const content = (
        <Schema
            className={page.simple ? 'fi-simple-page-content' : undefined}
            schema={page.schema}
            layout={page.schemaLayout}
        />
    )

    return (
        <Notifications {...panel.notifications} scope={scope}>
            <ErrorNotificationsContext.Provider value={errorNotifications}>
                <Layout panel={panel} page={page}>
                    <MethodsUrlContext.Provider
                        key={page.methodsUrl}
                        value={page.methodsUrl}
                    >
                        <DisclosureScope
                            panelId={panel.id}
                            pageUrl={page.methodsUrl}
                        >
                            <LazyGroupsContext.Provider value={lazyGroups}>
                                {page.simple ? (
                                    content
                                ) : (
                                    <PresenceScope>
                                        <PageHeader page={page} />
                                        <div className="fi-page-content">
                                            {content}
                                        </div>
                                    </PresenceScope>
                                )}
                            </LazyGroupsContext.Provider>
                        </DisclosureScope>
                    </MethodsUrlContext.Provider>
                </Layout>
            </ErrorNotificationsContext.Provider>
        </Notifications>
    )
}
