---
name: writing-rust-docs
description: Writes and updates the Filament for Rust documentation in rust/docs, keeping it parallel with go/docs and checking that its examples compile. Use when changing the public API or behaviour of the filament-rust crate, or when adding, editing, or reviewing pages under rust/docs/.
---

# Writing Filament for Rust documentation

`rust/docs/` documents the `filament-rust` crate for app developers. Also load `writing-php-docs` and follow its rules on what to document, page structure, accurate guidance, security boundaries, and formatting. Skip its screenshot step: nothing captures Rust screenshots yet. This skill adds what is specific to Rust.

## Keeping the docs current

- Update the docs in the same commit as the change to the crate's public API or behaviour that they describe.
- `rust/docs/` and `go/docs/` have the same pages, headings, concepts, and terms, so a reader can switch languages on any page. A section may exist in only one tree when its concept exists in only one language, and headings may name the language's own words, such as installing the crate. When a change affects both languages, update both trees. When it affects only Rust, keep the pages' structure parallel and add a sentence that says what Rust does differently.
- When `rust-version` in `rust/filament/Cargo.toml` changes, update the Requirements list in `01-introduction/02-installation.md`. When `ui/package.json` `peerDependencies` change, update that page's `npm install` command.
- When the change affects what the frontend receives or does, such as `ui/core/contract.ts` or a React hook, load `writing-ui-docs` and update `ui/docs/`. Rust pages link there for the React half of custom components and fields instead of repeating it.

## Finding the page

- `01-introduction/`: what Filament for Rust is, and installing it in an app.
- `02-panels/`: panels, pages, and themes.
- `03-schemas/`: schemas, keys and state paths, sections, and custom components with their methods.
- `04-forms/`: the forms overview (filling, submitting, settings every field has, callbacks and `Context`), one page per field, live updates and hooks, and custom fields.

A new field or component gets its own numbered page with `title` frontmatter beside its siblings, with the same file name in `go/docs/`.

## Linking

Link within the docs tree by section and page slug, without numbers or `.md`, such as `[forms](../forms/overview#filling-a-form)`. Link to `ui/docs/` by file path, such as `[UI documentation](../../../ui/docs/03-custom-components.md#writing-a-custom-field)`. Existing headings are link anchors: keep them when you edit a page, even where they aren't gerunds, and when you must rename one, update every link to it in `rust/docs/`, `go/docs/`, and `ui/docs/`.

## Writing Rust examples

- Write each example as an expression or items that compile on their own, with every `use` line it needs. Use Filament's constructors (`TextInput::new("name")`) and the API as the crate exports it today.
- When a builder chain is the subject of an example, put each of its methods on its own line after the constructor, as `TextInput::new("site_name")` followed by `    .max_length(255)`.
- When a list mixes component types, wrap each in `Component::from()`.
- Introduce a setting with its fixed form, then say in one sentence that the same method also takes a closure or a condition, linking to the schemas overview's "Working out settings from the form's state": "The `placeholder()` method also takes a closure or a [condition](../schemas/overview#working-out-settings-from-the-forms-state)." Show the closure or condition only when it teaches something, such as reading another field with `context.get_string()`.
- In callbacks, name the argument `context`. Read relative values with `context.get()`, `context.get_string()`, and `context.set()`, and use `context.request()` for anything that authorizes.
- Use realistic names and values from an admin panel, such as `site_name`, `support_email`, or a country and its cities.

## Checking examples

Run the check after every edit to `rust/docs/`:

```bash
python3 .agents/skills/writing-rust-docs/scripts/check-examples.py
```

It compiles every Rust block against `rust/filament` and lists the blocks it skips: trait-method fragments starting with `fn `, and blocks that use the app's own `crate::` modules. Check skipped blocks by hand against the crate, or against the demo's code they copy, such as `rust/demo/src/filament/rating.rs`. Pass page paths to check only those pages. Put examples at the top level of the page, not inside a `> [!NOTE]` block or an indented list, where the check can't read them.

Compiling proves only the names and types. Check each behavioural claim, such as what a field submits, which status code a request fails with, or when a hook runs, against the code in `rust/filament/src/` and its tests in `rust/filament/tests/`.
