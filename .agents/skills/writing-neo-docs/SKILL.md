---
name: writing-neo-docs
description: Writes Filament Neo documentation under `laravel-php/`, `laravel-rust/docs`, `laravel-go/docs` and `ui/docs`, modelled on Classic Filament's documentation and checked against each implementation's native API. Use when changing Neo public APIs or behaviour or editing its documentation. Not for Classic documentation.
---

# Writing Neo docs

Write Neo docs like Classic Filament's (`docs/`, `packages/*/docs/`) and Laravel's: short statements of fact and examples. Readers and agents infer the rest. Start from the Classic page for the same feature, and keep its page split, headings and order where the feature matches.

## Style

- Give each capability its own gerund heading, such as "Setting a maximum file size". Under it, write one or two sentences saying what the method does, then the example. Most sections need nothing more.
- State facts. Don't explain internals, justify the design or walk through cases the reader can infer. Mention an edge case only when it changes the code a developer writes.
- Keep paragraphs to about two sentences. If a section needs a long explanation, the API may be wrong, so raise it instead of writing around it.
- Split pages like Classic does: one page per field, entry or major topic, in a directory per area. When a page grows well past Classic's page for the same capabilities, split or cut it.
- Use direct second person ("You may…"). Lead with the simplest useful example and put specialized options later.
- State an authorization, accessibility, data-loss or compatibility boundary once, in one sentence beside the first affected example.

## Naming and audience

Document supported developer usage and configuration, not implementation details or automatic interaction fixes.

Call it Filament, or Filament for Laravel PHP, Laravel Rust or Laravel Go, never Neo, and don't promise a compatibility boundary. User-facing docs stand alone: no Classic or Livewire comparisons, and no Livewire recipes or Classic screenshot workflow. Explain setup in the reader's own application, including prerequisites, installation and application wiring; do not refer readers to demos or development harnesses.

## Keeping them current

- Update the docs in the same commit as the API or behaviour change they describe.
- Laravel PHP's docs set the page structure and headings. Rust and Go follow them with native examples, stating language-specific differences beside the affected usage. Check `laravel-php/docs/`, `laravel-rust/docs/` and `laravel-go/docs/` for every shared change.
- Keep each implementation's README and capability descriptions aligned with its source and tests. Don't imply parity for features an implementation lacks.
- `ui/docs/` owns props, form sync, `useField()`, the Vite plugin and themes. Link there from each backend instead of repeating the shared instructions. From UI guides, link to each backend's installation page for setup.
- Keep headings stable; they're link anchors across the backend and UI docs. When you rename one, update every link to it.
- When you rename or move a `ui/docs` page, also update `ui/tests/token-policy.test.mjs`, which finds the Themes page by filename, and `scripts/check-typescript-examples.py`, which finds the rating fixture by page path.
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

It fails when Laravel Rust or Laravel Go lacks a Laravel PHP page, or a page's title and headings differ from Laravel PHP's. Allow a heading that only some implementations need, because of a real language difference, in `language_only_headings` in `bin/docs/check.py`.

With the owning stack's dependencies installed, run its example checker:

```bash
python3 .agents/skills/writing-neo-docs/scripts/check-php-examples.py [pages...]
python3 .agents/skills/writing-neo-docs/scripts/check-rust-examples.py [pages...]
python3 .agents/skills/writing-neo-docs/scripts/check-go-examples.py [pages...]
python3 .agents/skills/writing-neo-docs/scripts/check-typescript-examples.py [pages...]
```

Keep examples at the top level of a page, not inside a note or list, where the checker can't read them. Use PHP's separate Composer installation, not Classic's root tests.

Compiling proves names and types, not application behaviour or authorization. Check each behavioural claim, such as a status code or when a hook runs, against the code and its tests. `bin/check laravel-php`, `bin/check laravel-rust`, `bin/check laravel-go` and `bin/check ui` include the owning example checks in CI.
