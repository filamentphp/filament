# Filament UI

- `core/` holds framework-free CSS and code, and `react/` the React components built on it. Together they are the `@filament-hq/ui` package; `package.json` `files` lists what ships.
- The package ships as TypeScript source inside the Rust crate and Go module. `vite-plugin/` (`@filament-hq/ui-vite-plugin`) copies it into an app's `node_modules/@filament-hq/ui` on `npm install` and on each Vite dev or build run.
- The Rust and Go demos copy this directory through the plugin's `path` option and reload on changes. Check changes there with `npm run types:check`, `npm run check`, and `npm run build`.
- Test the plugin with `node --test ui/vite-plugin/`. Prettier formats this directory, and CI commits formatting on 5.x.
