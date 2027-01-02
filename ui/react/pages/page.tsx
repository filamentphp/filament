import { router } from '@inertiajs/react'
import { useLayoutEffect, useMemo } from 'react'

import type {
    Localization,
    Notification,
    Page as PageData,
    Panel,
} from '../../core/contract'
import { AgentScope } from '../agent'
import { MethodsUrlContext } from '../call-method'
import { DisclosureScope } from '../disclosure'
import { EmptyState } from '../empty-state'
import { ErrorBoundary } from '../error-boundary'
import {
    ErrorNotificationsContext,
    notifyRequestFailure,
} from '../error-notifications'
import { FormTargets } from '../form-targets'
import { sendNotification } from '../notification-queue'
import { createLazyGroups, LazyGroupsContext } from '../lazy-content'
import { BrandingContext } from '../logo'
import { useRealtimeNavigation } from '../navigation-updates'
import { Notifications } from '../notifications'
import { PageFilters } from '../page-filters'
import { PageHeader } from '../page-header'
import { usePageNavigation } from '../page-navigation'
import { PanelIdContext } from '../panel-id'
import { PanelLayout } from '../panel-layout'
import { PresenceScope } from '../presence'
import { Schema } from '../schema'
import { SimpleLayout } from '../simple-layout'
import { SubNavigation, SubNavigationMenu } from '../sub-navigation'
import { bindTabPage } from '../tab-history'
import { TranslationProvider, useTranslations } from '../translations'
import { rememberShownPage, UnsavedChangesAlerts } from '../unsaved-changes'

export interface PageProps {
    panel: Panel
    page: PageData
    localization: Localization
}

/** Every panel page: the panel's layout around the page's schema. */
export default function Page({ panel, page, localization }: PageProps) {
    useLayoutEffect(() => {
        const root = document.documentElement
        const lang = root.getAttribute('lang')
        const dir = root.getAttribute('dir')
        root.lang = localization.locale.replaceAll('_', '-')
        root.dir = localization.direction

        return () => {
            if (lang === null) root.removeAttribute('lang')
            else root.lang = lang
            if (dir === null) root.removeAttribute('dir')
            else root.dir = dir
        }
    }, [localization.locale, localization.direction])

    usePageNavigation(page)
    useLayoutEffect(() => {
        if (bindTabPage(page.methodsUrl)) rememberShownPage()
    }, [page.methodsUrl])

    const scope =
        panel.databaseNotifications?.scope ??
        panel.broadcastNotifications?.scope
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
    const lazyGroups = useMemo(createLazyGroups, [page.methodsUrl])
    const navigation = useRealtimeNavigation(panel, page.methodsUrl)
    const shown = useMemo(
        () =>
            navigation === panel.navigation ? panel : { ...panel, navigation },
        [panel, navigation],
    )

    const layout = (
        <TranslationProvider {...localization}>
            <Notifications
                {...panel.notifications}
                scope={scope}
                methodsUrl={page.methodsUrl}
                broadcastNotifications={panel.broadcastNotifications}
            >
                <ErrorNotificationsContext.Provider value={errorNotifications}>
                    <Layout panel={shown} page={page}>
                        <MethodsUrlContext.Provider
                            key={page.methodsUrl}
                            value={page.methodsUrl}
                        >
                            <DisclosureScope
                                panelId={panel.id}
                                pageUrl={page.methodsUrl}
                            >
                                <LazyGroupsContext.Provider value={lazyGroups}>
                                    <ErrorBoundary
                                        fallback={
                                            <PageError simple={page.simple} />
                                        }
                                        resetKey={page}
                                    >
                                        <PageContent page={page} />
                                    </ErrorBoundary>
                                </LazyGroupsContext.Provider>
                            </DisclosureScope>
                        </MethodsUrlContext.Provider>
                    </Layout>
                </ErrorNotificationsContext.Provider>
            </Notifications>
        </TranslationProvider>
    )

    return (
        <PanelIdContext.Provider value={panel.id}>
            <BrandingContext.Provider value={panel}>
                <UnsavedChangesAlerts panel={panel} page={page}>
                    <AgentScope
                        agent={panel.agent}
                        methodsUrl={page.methodsUrl}
                    >
                        {layout}
                    </AgentScope>
                </UnsavedChangesAlerts>
            </BrandingContext.Provider>
        </PanelIdContext.Provider>
    )
}

/** Stands in for page content that failed to render, inside the panel's layout. */
function PageError({ simple }: { simple?: boolean }) {
    const t = useTranslations()

    return (
        <div className={simple ? 'fi-simple-page-content' : 'fi-page-content'}>
            <EmptyState
                headingLevel="h1"
                heading={t('filament-panels::error-notifications.title')}
                description={t('filament-panels::error-notifications.body')}
            />
        </div>
    )
}

export function PageContent({ page }: { page: PageData }) {
    const components = useMemo(
        () => [
            ...(page.header ?? []),
            ...(page.headingSchema ?? []),
            ...(page.subheadingSchema ?? []),
            ...(page.headerActions ?? []),
            ...page.schema,
            ...(page.footer ?? []),
        ],
        [page],
    )
    const content = (
        <Schema
            className={page.simple ? 'fi-simple-page-content' : undefined}
            schema={page.schema}
            layout={page.schemaLayout}
        />
    )

    const filters = page.filters && !page.simple && (
        <PageFilters filters={page.filters} />
    )

    return (
        <FormTargets schema={components}>
            <PresenceScope>
                {page.simple ? (
                    content
                ) : page.subNavigation?.length ? (
                    <>
                        <SubNavigationMenu navigation={page.subNavigation} />
                        <PageHeader page={page} />
                        <SubNavigation
                            navigation={page.subNavigation}
                            position={page.subNavigationPosition}
                        >
                            <div className="fi-page-content">{content}</div>
                        </SubNavigation>
                    </>
                ) : (
                    <>
                        <PageHeader
                            page={page}
                            actions={page.filters?.layout && filters}
                        />
                        <div className="fi-page-content">
                            {!page.filters?.layout && filters}
                            {content}
                        </div>
                    </>
                )}
                {!!page.footer?.length && (
                    <footer className="fi-page-footer">
                        <Schema
                            schema={page.footer}
                            layout={page.footerLayout}
                        />
                    </footer>
                )}
            </PresenceScope>
        </FormTargets>
    )
}
