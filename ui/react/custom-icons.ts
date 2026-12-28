// The Vite plugin supplies the application's packs, its `iconAliases` replacements, the
// packages' aliases with their default icons and the artwork of the initial bundle, by icon
// name, in place of this module.
export type IconLoader = () => Promise<{ icons: Record<string, string> }>
export const customIcons: [names: string, load: IconLoader][] = []
export const iconReplacements: Record<string, string> = {}
export const panelIconReplacements: [
    panel: string,
    aliases: Record<string, string>,
][] = []
export const packageIconAliases: Record<string, string> = {}
export const bundledIcons: Record<string, string> = {}
