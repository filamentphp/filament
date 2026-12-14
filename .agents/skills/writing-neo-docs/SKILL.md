---
name: writing-neo-docs
description: Writes Filament Neo documentation under `laravel-php/`, `laravel-rust/docs`, `laravel-go/docs` and `ui/docs`, keeping implemented PHP, Rust and Go concepts aligned and checking examples against their native APIs. Use when changing Neo public APIs or behaviour or editing its documentation. Not for Classic documentation.
---

# Writing Neo docs

Document supported developer usage and configuration, not implementation details or automatic interaction fixes. Use direct, second-person prose, simple examples, and gerund headings. Keep common setup before specialized options. State authorization, accessibility, compatibility and data-loss boundaries beside the first affected example. Check examples against the current implementation; do not import Classic's Livewire recipes or screenshot workflow.

Neo is the internal name for this experimental Inertia implementation family; Classic is the existing Livewire Filament in `packages/`. User-facing docs and package-source comments call it Filament, qualified as Filament for Laravel PHP, Filament for Laravel Rust or Filament for Laravel Go when naming an implementation. Reserve Neo for internal tooling, CI and agent guidance. Use unqualified language names only for languages and their tools. These Inertia implementations are unreleased and have no compatibility guarantees; do not promise a 1.0 compatibility boundary.

Write user-facing documentation so it stands alone, without Classic or Livewire comparisons. Explain setup in the reader's own application, including prerequisites, installation and application wiring; do not refer readers to demos or development harnesses. Internal research and agent guidance may compare implementations. When related text settings could be confused, explain where and when each appears, including single/multiple differences where applicable; use the naming distinctions in `designing-neo-apis`.

## Keeping them current

- Update the docs in the same commit as the API or behaviour change they describe.
- Keep each implementation's README and capability descriptions aligned with its source and tests as features land. Document supported usage without implying parity for features it does not implement.
- Check `laravel-php/docs/`, `laravel-rust/docs/` and `laravel-go/docs/` for every shared change, and update each affected implementation. Rust and Go have parallel pages and headings; PHP groups some topics differently. Keep shared concepts and terms aligned without forcing identical APIs or page layouts. State language-specific differences beside the affected usage.
- `ui/docs/` owns props, form sync, `useField()`, the Vite plugin and themes. Link there from each backend instead of repeating the shared instructions. From UI guides, link to each backend's installation page for setup. For custom components, PHP uses its schema overview; Rust and Go have separate custom component guides.
- Keep headings stable; they're link anchors across the backend and UI docs. When you rename one, update every link to it.
- Each backend's installation page lists its runtime and framework requirements (`rust-version`, the `go` directive) and frontend dependencies from `ui/package.json` `peerDependencies`. Keep setup instructions aligned with manifests and `.agents/toolchain` when those change.

## Examples

- Use the API as it exists today, with realistic admin-panel names (`site_name`, a country and its cities).
- Put each method of a builder chain on its own line after the constructor.
- Order independent builder calls by lifecycle, such as fill → schema → submit. Keep equivalent examples parallel across PHP, Rust and Go, while preserving behavior-sensitive sequencing.
- Introduce a setting in its fixed form where supported. Beside methods that accept contextual callbacks, use a reusable component such as `<DynamicSetting language="php" methods="label() helperText()" expressions="browser" />`, with `language` set to `php`, `rust` or `go` and space-separated method names in that language's spelling. Show a callback or expression example only when it teaches something.
- Set `expressions="browser"` when the browser follows the expression, `"server"` when only the server evaluates it, or `"none"` when expressions are unsupported. The component always describes contextual callbacks: verify each method's actual inputs before using it, preserving PHP utility injection versus typed Rust/Go context. Describe fixed-only or expression-only inputs directly.
- Keep method-specific restrictions beside the method. Keep expression guides focused on capabilities, evaluation boundaries and examples, without inventories of supported settings. Shared explanatory copy belongs in the site's renderer component, not generated comment blocks or repeated prose.
- PHP callbacks request only the native injections they use; name a `Context` argument `$context`. Name the callback argument `context` in Rust and `ctx` in Go.
- Import each component from its feature family, for example `Filament\Schemas\Components\Section`, `filament::schemas::Section` or `schemas.NewSection()` from `github.com/filamentphp/filament-laravel-go/schemas`. Import `Schema` itself from the root.
- Go examples include their own imports and use top-level expressions or declarations (the checker wraps expressions in `var _ = ...`). A Go type that implements an interface asserts it, such as `var _ filament.Field = (*Rating)(nil)`.
- UI examples use only the package's public entry points (`@filament-hq/ui/pages`, `/react`, `/theme.css`, `/components.css`), and custom fields keep `aria-invalid` and `aria-describedby` on the focusable input.

## Checking

Run the lightweight structure and relative-reference checks without installing dependencies or compiling the site:

```bash
bin/check docs
```

This checks source conventions, including `DynamicSetting` attributes and export-incompatible alias anchors. It does not render components, export Markdown or guarantee rendered-anchor correctness.

With the owning stack's dependencies installed, run its example checker:

```bash
python3 .agents/skills/writing-neo-docs/scripts/check-php-examples.py [pages...]
python3 .agents/skills/writing-neo-docs/scripts/check-rust-examples.py [pages...]
python3 .agents/skills/writing-neo-docs/scripts/check-go-examples.py [pages...]
python3 .agents/skills/writing-neo-docs/scripts/check-typescript-examples.py [pages...]
```

These scripts check guides, READMEs and source-documentation examples, reporting fixture-backed application fragments separately. PHP lints, constructs examples through Testbench and checks callback bodies with PHPStan; Rust compiles guides and READMEs, with native rustdoc owned by `cargo test --locked --all-features`; Go builds and vets examples and exercises root-view templates through HTTP tests; TypeScript checks TS/TSX and parses JSON across all four documentation areas. Keep examples at the top level of a page, not inside a note or list, where the checker can't read them. Use PHP's separate Composer installation, not Classic's root tests.

Compiling proves names and types, not application behaviour or authorization. Check each behavioural claim, such as a status code or when a hook runs, against the code and its tests. `bin/check laravel-php`, `bin/check laravel-rust`, `bin/check laravel-go` and `bin/check ui` include the owning example checks in CI.
