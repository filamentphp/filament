import type { Plugin } from 'vite'

export interface FilamentOptions {
    /**
     * The `ui` directory to copy, relative to the Vite root. Defaults to the
     * one in the Filament Rust crate or Go module that the app depends on.
     */
    path?: string
}

export default function filament(options?: FilamentOptions): Plugin[]
