import type { ResolvedComponent } from '@inertiajs/react'

// Filament's Inertia pages, which the server renders as `filament/<Name>`.
const pages: Record<string, () => Promise<{ default: ResolvedComponent }>> = {
    'filament/Dashboard': () => import('./pages/dashboard'),
}

/**
 * Resolves a page component for `createInertiaApp()`: Filament's own pages by
 * name, and the app's pages through `resolveAppPage`.
 */
export async function resolvePage(
    name: string,
    resolveAppPage: (name: string) => Promise<ResolvedComponent>,
): Promise<ResolvedComponent> {
    const page = pages[name]

    return page ? (await page()).default : resolveAppPage(name)
}
