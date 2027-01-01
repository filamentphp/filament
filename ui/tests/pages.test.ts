import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { registerHooks } from 'node:module'
import { test } from 'node:test'

import { transformSync } from 'esbuild'

registerHooks({
    resolve: (specifier, context, nextResolve) => {
        // These resolver tests don't start Inertia's browser router.
        if (specifier === '@inertiajs/react')
            return {
                url: 'data:text/javascript,export const router = {}',
                shortCircuit: true,
            }

        try {
            return nextResolve(specifier, context)
        } catch (error) {
            if (
                !specifier.startsWith('.') ||
                /\.[cm]?[jt]sx?$/.test(specifier)
            ) {
                throw error
            }

            try {
                return nextResolve(`${specifier}.ts`, context)
            } catch {
                return nextResolve(`${specifier}.tsx`, context)
            }
        }
    },
    load: (url, context, nextLoad) => {
        if (!new URL(url).pathname.endsWith('.tsx'))
            return nextLoad(url, context)

        return {
            format: 'module',
            source: transformSync(readFileSync(new URL(url), 'utf8'), {
                loader: 'tsx',
                jsx: 'automatic',
                format: 'esm',
            }).code,
            shortCircuit: true,
        }
    },
})

interface PageObject {
    url: string
    props: Record<string, unknown>
}

let visits: string[] = []

const location = Object.assign(new URL('https://filament.test/'), {
    assign: (url: string) => visits.push(url),
})
Object.assign(globalThis, {
    location,
    window: Object.assign(new EventTarget(), {
        location,
        navigator: { userAgent: 'Node' },
    }),
})

let instance = 0

// Each test loads its own copy of the module, which remembers the first page's CSS.
async function freshResolver() {
    visits = []
    instance++
    const { createPageResolver } = (await import(
        `../react/pages.ts?instance=${instance}`
    )) as typeof import('../react/pages.ts')

    return createPageResolver(async (name) => () => name)
}

const appPage = (url: string): PageObject => ({ url, props: {} })
const panelPage = (url: string, id: string): PageObject => ({
    url,
    props: { panel: { id } },
})

// Node can't load the TSX page component, so tests only look at whether a
// Filament page reloads, and ignore its result.
const ignore = (resolving: Promise<unknown>) => {
    resolving.catch(() => {})
}

test('`createPageResolver()` resolves app pages without reloading', async () => {
    const resolve = await freshResolver()

    assert.equal(typeof (await resolve('Welcome', appPage('/'))), 'function')
    assert.equal(
        typeof (await resolve('Dashboard', appPage('/dashboard'))),
        'function',
    )
    assert.deepEqual(visits, [])
})

test('`createPageResolver()` delegates prototype-named app pages', async () => {
    const resolve = await freshResolver()

    for (const name of ['constructor', 'toString', '__proto__']) {
        const component = await resolve(name, appPage('/'))
        assert.equal((component as () => string)(), name)
    }
    assert.deepEqual(visits, [])
})

test('`createPageResolver()` fully reloads a visit from an app page to a panel page, and back', async () => {
    const resolve = await freshResolver()

    await resolve('Welcome', appPage('/'))
    ignore(resolve('filament/Page', panelPage('/admin/settings', 'admin')))
    assert.deepEqual(visits, ['/admin/settings'])

    const otherResolve = await freshResolver()

    ignore(otherResolve('filament/Page', panelPage('/admin/settings', 'admin')))
    ignore(otherResolve('Welcome', appPage('/')))
    assert.deepEqual(visits, ['/'])
})

test('`createPageResolver()` fully reloads a visit between panels, but not within one', async () => {
    const resolve = await freshResolver()

    ignore(resolve('filament/Page', panelPage('/admin', 'admin')))
    ignore(resolve('filament/Page', panelPage('/admin/settings', 'admin')))
    assert.deepEqual(visits, [])

    ignore(resolve('filament/Page', panelPage('/app', 'app')))
    assert.deepEqual(visits, ['/app'])
})
