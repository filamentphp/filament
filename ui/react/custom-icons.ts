// The Vite plugin supplies the application's packs in place of this module.
export type IconLoader = () => Promise<{ icons: Record<string, string> }>
export const customIcons: [names: string, load: IconLoader][] = []
