---
name: writing-neo-docs
description: Writes Filament Neo documentation under `laravel-php/`, `laravel-rust/docs`, `laravel-go/docs` and `ui/docs`, keeping implemented Laravel Rust and Laravel Go features parallel and checking their examples compile. Use when changing Neo public APIs or behaviour or editing its documentation. Not for Classic documentation.
---

# Writing Neo docs

Document supported developer usage and configuration, not implementation details or automatic interaction fixes. Use direct, second-person prose, simple examples, and gerund headings. Keep common setup before specialized options. State authorization, accessibility, compatibility and data-loss boundaries beside the first affected example. Check examples against the current implementation; do not import Classic's Livewire recipes or screenshot workflow.

Neo is the internal name for this experimental Inertia implementation family; Classic is the existing Livewire Filament in `packages/`. User-facing docs and package-source comments call it Filament, qualified as Filament for Laravel PHP, Filament for Laravel Rust or Filament for Laravel Go when naming an implementation. Reserve Neo for internal tooling, CI and agent guidance. Use unqualified language names only for languages and their tools. These Inertia implementations are unreleased and have no compatibility guarantees; do not promise a 1.0 compatibility boundary.

## Keeping them current

- Update the docs in the same commit as the API or behaviour change they describe.
- Keep each implementation's README and capability descriptions aligned with its source and tests as features land. Document supported usage without implying parity for features it does not implement.
- `laravel-rust/docs/` and `laravel-go/docs/` have the same pages, headings and terms, so a reader can switch language on any page. Update both when a change affects both. When only one language differs, keep the structure parallel and say in one sentence what it does differently.
- `ui/docs/` covers the frontend half: props, the form sync protocol, `useField()`, the Vite plugin and themes. It stays backend-neutral; Laravel Rust and Laravel Go pages link to it instead of repeating it.
- Keep headings stable; they're link anchors across all three trees. When you rename one, update every link to it.
- Laravel Rust and Laravel Go installation pages list the toolchain version (`rust-version`, the `go` directive) and the `npm install` command from `ui/package.json` `peerDependencies`; update them when those change.

## Examples

- Use the API as it exists today, with realistic admin-panel names (`site_name`, a country and its cities).
- Put each method of a builder chain on its own line after the constructor.
- Introduce a setting in its fixed form, then say in one sentence that it also takes a callback or a [condition](../schemas/overview#working-out-settings-from-the-forms-state). Show one only when it teaches something.
- Name the callback argument `context` in Rust and `ctx` in Go.
- Go examples are top-level expressions or declarations (the checker wraps statements in `var _ = ...`). A Go type that implements an interface asserts it, such as `var _ filamentlaravel.Field = (*Rating)(nil)`.
- UI examples use only the package's public entry points (`@filament-hq/ui/pages`, `/react`, `/theme.css`, `/components.css`), and custom fields keep `aria-invalid` and `aria-describedby` on the focusable input.

## Checking

```bash
python3 .agents/skills/writing-neo-docs/scripts/check-rust-examples.py [pages...]
python3 .agents/skills/writing-neo-docs/scripts/check-go-examples.py [pages...]
```

They compile every Rust and Go block and list the ones they skip, such as blocks using the app's own modules; check those by hand. Keep examples at the top level of a page, not inside a note or list, where the checker can't read them. Nothing compiles `ui/docs`; check names against `ui/core/contract.ts` and `ui/react/index.ts`.

Compiling proves names and types only. Check each behavioural claim, such as a status code or when a hook runs, against the code and its tests.
