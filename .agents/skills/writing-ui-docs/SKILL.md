---
name: writing-ui-docs
description: Writes and updates the documentation of Filament's shared React and CSS package in ui/docs, which the Rust and Go docs link to for the frontend half. Use when changing ui/core/contract.ts, the exports of ui/react, the form sync protocol in ui/react, ui/vite-plugin, or ui/core's theme variables and fi- classes, or when adding, editing, or reviewing pages under ui/docs/.
---

# Writing Filament UI documentation

`ui/docs/` documents the `@filament-hq/ui` package for app developers who write the React half of custom components and fields, style panels, or need to know what the backends send. Also load `writing-php-docs` and follow its rules on what to document, page structure, accurate guidance, security boundaries, and formatting. Skip its screenshot step. This skill adds what is specific to the UI.

## Keeping the docs current

- Update the docs in the same commit as the change they describe. The changes that need a docs update are those to `ui/core/contract.ts`, the exports of `ui/react/index.ts` and `ui/react/pages.ts`, the request rules in `ui/react/form-updates.ts`, the options and commands of `ui/vite-plugin`, and the theme variables and `fi-` classes in `ui/core/`. When `package.json` `peerDependencies` change, also update the `npm install` command on the installation pages of `rust/docs/` and `go/docs/`.
- `rust/docs/` and `go/docs/` link to these pages and their headings for the React half, so keep page names and headings stable. When you rename one, search both trees for links to it and update them.
- Link to another UI page by slug without `.md`, such as `[forms](forms#handling-failed-requests)`, and to the Rust and Go docs by file path, such as `../../rust/docs/02-panels/03-themes.md`.
- Keep the pages backend-neutral: the props and protocol are the same for Rust and Go. When a page needs a backend example, link to the Rust and Go pages instead of writing one.

## Finding the page

- `01-overview.md`: what the package contains, its entry points, and the Vite plugin.
- `02-pages-and-schemas.md`: the Inertia props, schema nodes, keys and state paths, the props every field gets, and method responses.
- `03-custom-components.md`: registering components, calling server methods, and writing a custom field with `useField()`.
- `04-forms.md`: how a form collects changes, sends them, applies responses, and handles failed requests.
- `05-themes.md`: colors, dark mode, and `fi-` classes.

## Writing UI examples

- Write TypeScript and TSX examples against the package's public entry points only: `@filament-hq/ui/pages`, `@filament-hq/ui/react`, `@filament-hq/ui/theme.css`, and `@filament-hq/ui/components.css`. Something that isn't exported there isn't public; document it only as a limitation, if at all.
- Name props and types as `ui/core/contract.ts` names them, and describe status codes and request rules as `ui/react/form-updates.ts` implements them.
- Custom field examples bind with `useField()`, reuse Filament's `fi-` classes, and stay accessible: put `aria-invalid` and `aria-describedby` on a focusable input, not a wrapper.
- CSS examples override variables in `:root` (and `.dark` for dark mode), and override every shade of a color they change, since the defaults' other shades stay otherwise.

## Checking the docs

Nothing compiles these examples. Check each prop, export, and class name against `ui/core/contract.ts`, `ui/react/index.ts`, and `ui/core/*.css`, and each claim about requests against `ui/react/form-updates.ts` and its tests in `ui/tests/form-updates.test.ts`. The custom field example in `03-custom-components.md` shows the accessible markup to follow.
