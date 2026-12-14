import type { Plugin } from 'vite'

interface IconifyAttributes {
    left?: number
    top?: number
    width?: number
    height?: number
    rotate?: number
    hFlip?: boolean
    vFlip?: boolean
}

interface IconifyCollection extends IconifyAttributes {
    prefix?: string
    icons: Record<string, IconifyAttributes & { body: string }>
    aliases?: Record<string, IconifyAttributes & { parent: string }>
}

export interface FilamentOptions {
    /**
     * Filament's `ui` directory to copy, relative to the Vite root. Defaults
     * to the one in Filament's Laravel Rust crate or Laravel Go module that the
     * app depends on.
     */
    path?: string
    /**
     * The Filament packages whose frontend to copy: each the name of a Rust
     * crate or the path of a Go module that the app depends on, or `{ path }`
     * to a local `ui` directory, relative to the Vite root. Each `ui`
     * directory has a `package.json` with its npm `name`, the `files` it
     * ships, and a `./components` export of a `components` map of its schema
     * components, which `virtual:filament/components` merges in this order
     * and `createPageResolver()` registers.
     */
    packages?: (string | { path: string })[]
    /** Trusted SVG directories relative to the Vite root or Iconify JSON collections, by prefix. */
    icons?: Record<string, string | IconifyCollection>
}

/** The module that exports the merged schema components of `packages`. */
export const componentsModule: 'virtual:filament/components'

export default function filament(options?: FilamentOptions): Plugin[]
