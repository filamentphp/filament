---
name: designing-neo-apis
description: Designs Filament Neo public APIs and the shared UI wire contract across `laravel-php/`, `laravel-rust/`, `laravel-go/` and `ui/`. Use when adding or changing public types, methods, settings, callbacks, wire keys or props, or checking implementation parity. Not for Classic's `packages/`.
---

# Designing Neo APIs

Neo implementations share one Inertia + React frontend and consistent concepts and wire names. Each implementation follows its language and framework's idioms: Laravel PHP conventions, the Rust API Guidelines and Laravel Rust, Effective Go and Laravel Go (sources under `~/.cargo/registry/src/*/laravel-rust-*` and `$(go env GOMODCACHE)/go.laravel.com@*`). Neo is unreleased and experimental, with no compatibility guarantees: rename and remove directly, without deprecations. Classic is the separate Livewire implementation in `packages/`.

While developing a feature, reassess the APIs it touches, including merged or tagged APIs, for clearer names, consistent concepts and fewer duplicate configuration methods. Existing code is evidence of behaviour, not a reason to preserve a confusing design. Apply agreed improvements across affected implementations, docs and fixtures; bring changes that alter scope or application semantics to Dan before expanding the work.

## Names

- One concept, one word, across Neo implementations, the wire and the docs. Evaluate Classic, Laravel Rust and Laravel Go names and API shapes on their merits; none gets automatic precedence. Preserve instance-level configuration and dynamic capabilities while using language-appropriate APIs. The `fi-` CSS hook classes are shared with Classic. Package identities and code namespaces include Laravel: Rust `filament-laravel` / `filament_laravel`, Go `github.com/filamentphp/filament-laravel-go` / `filamentlaravel`, and PHP `filament/laravel` / `Filament\Laravel`. Go may move to a `filament.dev` vanity import before launch; do not invent that path now.
- Words: "expression" is a rule both the server and the browser evaluate (`Expression`, `filament_laravel::expression`, wire `expressions`), never "condition"; "schema" is the components inside a component; "state" is a form's data and "value" one field's; "key" addresses a component and "absolute key" is the joined one; "state path" is where a value lives; "submitted", never "saved", for what reaches the submit handler.
- Constructors: Rust `new()`, plus named constructors where a type is built several ways (`Method::write`); Go `NewX()`.
- Rust and Go setters take the bare name (`label()`, `Label()`). No `With`, `Set` or `Get` prefixes. Where a Go getter would clash with a setter, the core reads the setting privately through `FieldBase` or `ComponentBase` instead of exposing a getter.
- Read-only flags read with `is_` / `Is` (`is_required()`, `IsDisabled()`).
- `_using` / `Using` marks callback-only configuration (`fill_using`, `submit_using`, `search_using`). Settings with fixed and callback forms share one setter, including `schema`. Event hooks take their event names (`after_state_updated`). Forms and fields share the `fill_using` / `submit_using` pair: forms load data and handle a submission; fields transform one value. Keep custom-field representation conversions separate from these application callbacks.
- Wire booleans are bare words (`required`, `multiple`) or say what happens (`searchesServer`).

## Shapes

- Every setting without side effects has one setter that takes a fixed value, a callback, or an expression (Rust `impl Into<Prop<T>>`, Go a generic method constrained to `T | func(*Context) (T, error) | Expression[T]`), with the exceptions below. Never add an `x` / `x_using` pair or use untyped catch-all arguments to simulate overloads. The last call replaces the previous configuration in either direction; replaced callbacks do not run. Addresses (`key`, `state_path`) stay fixed.
- Expression predicates read as words (`isGreaterThan()` / `is_greater_than()` / `IsGreaterThan()`). Fluent `and`/`or` join complete expressions left to right; `all`/`any` group explicitly. Keep comparison operands separate from settings, and `when`/`switch` results literal-only. PHP examples name conditional branches and switch cases/fallbacks. Readable API names do not change wire operators.
- Flags take their value (`required(true)`, `renders_only_itself(true)`), since the same setter takes a callback or expression. Shortcuts such as `email()` and `live_on_blur()` take none.
- Exceptions on purpose: `live()` takes no expression, since it changes how the browser sends requests rather than a prop; a page's title and a panel's brand name stay fixed, since they have no form state. A Page owns a schema but is not a schema component. Section and custom-component schemas take fixed components or server callbacks, never browser expressions. Page, form and repeater schemas stay fixed; put request-dependent children in a section inside them. Combining configuration methods must preserve startup checks of fixed schemas and request-time resolution of callbacks, without running callbacks during startup validation.
- Laravel Rust and Laravel Go callbacks take one `Context`, then only their own input. Add shared contextual data to `Context`. Laravel PHP callbacks use reflection-based injection: reserved names, then native Laravel contextual attributes, then contextual object types or application services through Laravel's container. `Get`/`Set` delegate to the same scoped context; `$value` is one field's value, `$state` the whole state object and `$data` the form's validated submission payload. Preserve isolated settings/reads and shared-state hooks/writes. Never spread browser method arguments into contextual injections.
- Built-in fields and components use only the public API custom ones use: Laravel Rust `Field` + `FieldBase` + `field_builders!` for fields and `CustomComponent` for components; Laravel Go `FieldBase[Self]` and `ComponentBase[Self]`. A custom component returns only its type and props; keys, hiding and children go through those shared builders, so it can't bypass the form. The core never checks for a particular field type. A feature one field needs becomes a setter or defaulted `Field` method any field can use.
- Props match `ui/core/contract.ts`, the one source of the wire types. After changing it, run `npm run schema` in `conformance/` and commit `contract.schema.json`.

## Field lifecycle

- Distinguish source values, browser representation and submitted data. Field fill callbacks transform loaded values and defaults before native representation conversion, including defaults introduced later. Do not reapply them to browser edits, hook or method writes, or old hook values. Preserve custom fields' representation contracts; a default already in browser representation must not be converted twice.
- Fill fields in schema order: earlier siblings expose transformed values, later siblings expose raw loaded values or absence. A repeater's fill callback receives its raw list or object before item keys are assigned; descendants fill from the transformed items. Preserve record identity and item limits, and do not resurrect children removed by the parent transform.
- When restoring protected values, restore parent subtrees before descendants and discard obsolete browser children. Newly appearing children still need transformed defaults. Preserve explicit `null` versus absence and cache transformed defaults only within the request so later resolution passes do not transform them again.

## Implementation parity

- Establish catch-up targets from merged implementation code, tests, the shared wire contract and conformance cases. The specification describes intended capabilities; Linear tracks work. Neither proves a capability is implemented, and an unmerged PR is not part of the merged baseline.
- Browser-visible behaviour shared by Laravel Rust and Laravel Go, such as status codes, response bodies and props, gets a case in `conformance/cases/` (see `conformance/README.md`) rather than a test in one language. Write the expected values from the contract, not from one language's output. Startup checks have no HTTP response, so they're tested in each language.
- Differences accepted on purpose: float formatting in JSON; Laravel Go sorts a repeater's object keys set by a hook (Go maps have no order) where Laravel Rust keeps them; each language's own callback style; names a language forces (`kind` for `type` in Rust); Laravel Go route names, which Laravel Rust lacks; how `SelectOption` is built (`SelectOption::new(..).disabled(true)` vs a Go literal with `Disabled: true`). Any other difference is a bug.
- When the two disagree, the side that matches the contract and the docs is right.

## Checking

Run the affected packages' checks from `laravel-php/AGENTS.md`, `laravel-rust/AGENTS.md`, `laravel-go/AGENTS.md` and `ui/AGENTS.md`. For shared behaviour, run the Laravel Rust and Laravel Go conformance runners and Laravel PHP's supported-case subset in `laravel-php/filament/tests/ConformanceTest.php`. Expand that explicit subset as PHP capabilities land; do not imply that skipped cases pass. After a rename, update filenames and fixture names as well as code, doc comments, docs, AGENTS.md, demos and tests across Neo; search file paths and contents for the old name.
