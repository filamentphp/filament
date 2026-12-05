# Filament UI

- `core/` holds framework-free CSS and code, and `react/` the React components built on it. Together they are the `@filament-hq/ui` package; `package.json` `files` lists what ships.
- Components build on UI SDK (`@ui-sdk/core`, `@ui-sdk/react`), a beta pinned to an exact version. Apps install it, and `package.json` lists it as a peer dependency, so update that pin and both demos together. Read `rust/demo/node_modules/@ui-sdk/react/docs/llms.txt` and the component pages next to it before using it.
- Expose only Filament's own names in props and classes, never UI SDK's. Reuse Filament PHP's `fi-` hook class names, and style state from UI SDK's `data-*` attributes.
- `react/pages.ts` maps Filament's Inertia page names (`filament/<Name>`) to components. Apps pass `createPageResolver(resolveAppPage)` to `createInertiaApp()`; it fully reloads visits that cross between app and panel pages or between panels, so each loads only its own CSS. `core/contract.ts` types the props the Rust and Go packages send.
- Panel pages load a theme instead of the app's CSS: `core/theme.css` (base styles and `core/components.css`) by default, or the panel's own via `vite_theme()` / `WithViteTheme()`, which imports it and overrides `--fi-` variables or `fi-` classes. App pages can import `@filament-hq/ui/components.css` without base styles. `react/` imports no CSS, and the plugin adds the default theme to build inputs.
- `package.json` `peerDependencies` are the versions apps must install. The Vite plugin fails with an `npm install` command when they don't match.
- The package ships as TypeScript source inside the Rust crate and Go module. `vite-plugin/` (`@filament-hq/ui-vite-plugin`) copies it into an app's `node_modules/@filament-hq/ui` on `npm install` and on each Vite dev or build run.
- The Rust and Go demos copy this directory through the plugin's `path` option and reload on changes. Check changes there with `npm run types:check`, `npm run check`, and `npm run build`.
- Test the plugin with `node --test ui/vite-plugin/`. Prettier formats this directory, and CI commits formatting on 5.x.
