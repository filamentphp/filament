---
name: writing-go-docs
description: Writes and updates the Filament for Go documentation in go/docs, keeping it parallel with rust/docs and checking that its examples build. Use when changing the public API or behaviour of the filament-go module, or when adding, editing, or reviewing pages under go/docs/.
---

# Writing Filament for Go documentation

`go/docs/` documents the `github.com/filamentphp/filament-go` module for app developers. Also load `writing-php-docs` and follow its rules on what to document, page structure, accurate guidance, security boundaries, and formatting. Skip its screenshot step: nothing captures Go screenshots yet. This skill adds what is specific to Go.

## Keeping the docs current

- Update the docs in the same commit as the change to the module's public API or behaviour that they describe.
- `go/docs/` and `rust/docs/` have the same pages, headings, concepts, and terms, so a reader can switch languages on any page. A section may exist in only one tree when its concept exists in only one language, and headings may name the language's own words, such as installing the module. When a change affects both languages, update both trees. When it affects only Go, keep the pages' structure parallel and add a sentence that says what Go does differently, such as `Items` keeping a repeater's order because Go maps have none.
- When the `go` directive in `go/filament/go.mod` changes, update the Requirements list in `01-introduction/02-installation.md`. When `ui/package.json` `peerDependencies` change, update that page's `npm install` command.
- When the change affects what the frontend receives or does, such as `ui/core/contract.ts` or a React hook, load `writing-ui-docs` and update `ui/docs/`. Go pages link there for the React half of custom components and fields instead of repeating it.

## Finding the page

- `01-introduction/`: what Filament for Go is, and installing it in an app.
- `02-panels/`: panels, pages, and themes.
- `03-schemas/`: schemas, keys and state paths, sections, and custom components with the interfaces they implement.
- `04-forms/`: the forms overview (filling, submitting, settings every field has, callbacks and `*filament.Context`), one page per field, live updates and hooks, and custom fields.

A new field or component gets its own numbered page with `title` frontmatter beside its siblings, with the same file name in `rust/docs/`.

## Linking

Link within the docs tree by section and page slug, without numbers or `.md`, such as `[forms](../forms/overview#filling-a-form)`. Link to `ui/docs/` by file path, such as `[UI documentation](../../../ui/docs/03-custom-components.md#writing-a-custom-field)`. Existing headings are link anchors: keep them when you edit a page, even where they aren't gerunds, and when you must rename one, update every link to it in `rust/docs/`, `go/docs/`, and `ui/docs/`.

## Writing Go examples

- Write each example as a builder chain, declarations, or both, with the imports it needs. The check turns each top-level statement into `var _ = ...`, so write expressions that return a value, not `:=` statements or calls that return nothing. Use the API as the module exports it today, such as `filament.NewTextInput("name")` and `filament.NewSelectOption("gb", "United Kingdom")`.
- When a builder chain is the subject of an example, put each of its methods on its own line after the constructor, ending each line with `.`, as `filament.NewTextInput("site_name").` followed by `	MaxLength(255)`. Indent with tabs.
- Introduce a setting with its fixed form, then say in one sentence that the same method also takes a callback or a condition, linking to the schemas overview's "Working out settings from the form's state": "The `Placeholder()` method also takes a callback or a [condition](../schemas/overview#working-out-settings-from-the-forms-state)." Show the callback or condition only when it teaches something, such as reading another field with `ctx.String()`.
- In callbacks, name the argument `ctx`. Read relative values with `ctx.Get()`, `ctx.String()`, and `ctx.Set()`, and authorize from the request that `ctx` carries.
- A custom field or component example that declares a type asserts the interface it implements, such as `var _ filament.Field = (*Rating)(nil)`, so a wrong method signature fails the check.
- Custom components are Go types implementing `Component`, and `Renderer` or `MethodComponent` as they need; those that hold others, or have a key, state path, hook or hidden/disabled setting, embed `ComponentBase[Self]`. Where Rust documents a builder method on `Component`, document the same `ComponentBase` setter in Go.
- Use realistic names and values from an admin panel, such as `site_name`, `support_email`, or a country and its cities.

## Checking examples

Run the check after every edit to `go/docs/`:

```bash
python3 .agents/skills/writing-go-docs/scripts/check-examples.py
```

It builds every Go block against `go/filament` with `go vet`, giving a block the types other blocks on its page declare and the imports `encoding/json`, `fmt`, `math`, and `filament`, so it can't catch a missing one of those, and lists the blocks it skips: those importing the app's own `app/...` packages. Check skipped blocks by hand. Pass page paths to check only those pages. Put examples at the top level of the page, not inside a `> [!NOTE]` block or an indented list, where the check can't read them.

Building proves only the names and types. Check each behavioural claim, such as what a field submits, which status code a request fails with, or when a hook runs, against the code in `go/filament/` and its `_test.go` files.
