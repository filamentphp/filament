/// <reference path="./virtual-components.d.ts" />
import type { ResolvedComponent } from '@inertiajs/react'

import type { Notification, Panel } from '../core/contract'
import { rememberAssetVersion } from './asset-version'
import type { ComponentRenderer } from './components'
import { redirectWithNotifications } from './notification-queue'
import type { Realtime } from './realtime'

interface PageObject {
    url: string
    version?: string | null
    props: Record<string, unknown>
    flash?: Record<string, unknown>
}

// The CSS the current document loaded: the app's, or one panel's theme.
let loadedCss: string | undefined

function cssFor(name: string, page: PageObject): string {
    if (!name.startsWith('filament/')) {
        return 'app'
    }

    return `panel:${(page.props.panel as { id?: string } | undefined)?.id}`
}

/**
 * Creates the `resolve` option of `createInertiaApp()`. It resolves Filament's
 * pages by name, and the app's through `resolveAppPage`.
 *
 * The root view loads the app's CSS on the app's pages and a panel's theme on
 * that panel's pages, so a visit that crosses between them loads the new
 * page in full instead of keeping the previous page's CSS. Component method
 * calls send the first page's asset version, so the page reloads in full
 * when the host has deployed new assets since. It registers the
 * schema components of the Filament packages that the Vite plugin's
 * `packages` option copies, from `virtual:filament/components`, then the
 * app's own `components`, which replace a package's of the same `type`.
 */
export function createPageResolver(
    resolveAppPage: (name: string) => Promise<ResolvedComponent>,
    options: {
        /**
         * Schema components to render by `type`, such as the app's custom
         * fields and those of packages it uses, as `registerComponents()`
         * registers them.
         */
        components?: Record<string, ComponentRenderer<never>>
        /** Schema component overrides by panel ID, then by `type`. */
        panelComponents?: Record<
            string,
            Record<string, ComponentRenderer<never>>
        >
        /** Create a shared private-channel client when a component receives real-time updates. */
        realtime?: Realtime
    } = {},
) {
    return async (
        name: string,
        page?: PageObject,
    ): Promise<ResolvedComponent> => {
        if (typeof window !== 'undefined' && page) {
            rememberAssetVersion(page.version)

            const css = cssFor(name, page)

            loadedCss ??= css

            if (css !== loadedCss) {
                const panel = page.props.panel as Panel | undefined
                const flash = page.flash?.filamentNotifications as
                    Notification[] | undefined
                void redirectWithNotifications(
                    page.url,
                    flash?.map((message) => ({
                        ...message,
                        scope:
                            panel?.databaseNotifications?.scope ??
                            panel?.broadcastNotifications?.scope,
                    })),
                )

                return new Promise<never>(() => {})
            }
        }

        if (name !== 'filament/Page') {
            return resolveAppPage(name)
        }

        // The registry loads with Filament's pages, so app pages don't bundle it.
        const [
            { registerComponents },
            { components: packageComponents },
            { default: component },
            { configureRealtime },
        ] = await Promise.all([
            import('./components'),
            import('virtual:filament/components'),
            import('./pages/page'),
            import('./realtime'),
        ])

        configureRealtime(options.realtime)
        registerComponents(packageComponents)
        registerComponents(options.components ?? {})
        for (const [panel, components] of Object.entries(
            options.panelComponents ?? {},
        )) {
            registerComponents(components, panel)
        }

        return component
    }
}
