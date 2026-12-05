import type { ResolvedComponent } from '@inertiajs/react'

// Filament's Inertia pages, which the server renders as `filament/<Name>`.
const pages: Record<string, () => Promise<{ default: ResolvedComponent }>> = {
    'filament/Dashboard': () => import('./pages/dashboard'),
}

interface PageObject {
    url: string
    props: Record<string, unknown>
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
 * page in full instead of keeping the previous page's CSS.
 */
export function createPageResolver(
    resolveAppPage: (name: string) => Promise<ResolvedComponent>,
) {
    return async (
        name: string,
        page?: PageObject,
    ): Promise<ResolvedComponent> => {
        if (typeof window !== 'undefined' && page) {
            const css = cssFor(name, page)

            loadedCss ??= css

            if (css !== loadedCss) {
                window.location.assign(page.url)

                return new Promise<never>(() => {})
            }
        }

        const filamentPage = pages[name]

        return filamentPage
            ? (await filamentPage()).default
            : resolveAppPage(name)
    }
}
