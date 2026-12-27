// The module that the Vite plugin generates from its `packages` option.
declare module 'virtual:filament/components' {
    /** The schema components of the app's Filament packages, by `type`. */
    export const components: Record<
        string,
        import('@filament-hq/ui/react').ComponentRenderer<never>
    >
}
