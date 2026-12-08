---
name: writing-rust-go-ui-docs
description: Writes and updates the Filament for Rust, Go and UI documentation in `rust/docs`, `go/docs` and `ui/docs`, keeping Rust and Go parallel and checking their examples compile. Use when changing the public API or behaviour of `rust/filament`, `go/filament` or `ui/`, or when editing pages under those docs directories.
---

# Writing Rust, Go and UI docs

Also load `writing-php-docs` for what to document, page structure, security boundaries and formatting. Skip its screenshot step.

## Keeping them current

- Update the docs in the same commit as the API or behaviour change they describe.
- `rust/docs/` and `go/docs/` have the same pages, headings and terms, so a reader can switch language on any page. Update both when a change affects both. When only one language differs, keep the structure parallel and say in one sentence what it does differently.
- `ui/docs/` covers the frontend half: props, the form sync protocol, `useField()`, the Vite plugin and themes. It stays backend-neutral; Rust and Go pages link to it instead of repeating it.
- Keep headings stable; they're link anchors across all three trees. When you rename one, update every link to it.
- Rust/Go installation pages list the toolchain version (`rust-version`, the `go` directive) and the `npm install` command from `ui/package.json` `peerDependencies`; update them when those change.

## Examples

- Use the API as it exists today, with realistic admin-panel names (`site_name`, a country and its cities).
- Put each method of a builder chain on its own line after the constructor.
- Introduce a setting in its fixed form, then say in one sentence that it also takes a callback or a [condition](../schemas/overview#working-out-settings-from-the-forms-state). Show one only when it teaches something.
- Name the callback argument `context` in Rust and `ctx` in Go.
- Go examples are top-level expressions or declarations (the checker wraps statements in `var _ = ...`). A Go type that implements an interface asserts it, such as `var _ filament.Field = (*Rating)(nil)`.
- UI examples use only the package's public entry points (`@filament-hq/ui/pages`, `/react`, `/theme.css`, `/components.css`), and custom fields keep `aria-invalid` and `aria-describedby` on the focusable input.

## Checking

```bash
python3 .agents/skills/writing-rust-go-ui-docs/scripts/check-rust-examples.py [pages...]
python3 .agents/skills/writing-rust-go-ui-docs/scripts/check-go-examples.py [pages...]
```

They compile every Rust and Go block and list the ones they skip, such as blocks using the app's own modules; check those by hand. Keep examples at the top level of a page, not inside a note or list, where the checker can't read them. Nothing compiles `ui/docs`; check names against `ui/core/contract.ts` and `ui/react/index.ts`.

Compiling proves names and types only. Check each behavioural claim, such as a status code or when a hook runs, against the code and its tests.
