---
name: designing-neo-apis
description: Designs and reviews Filament Neo APIs and the shared UI contract. Use for public types, settings, callbacks, wire keys, props, cross-language parity and performance reviews in `laravel-php/`, `laravel-rust/`, `laravel-go/` and `ui/`. Not for Classic's `packages/`.
---

# Designing Neo APIs

Start with a complete developer workflow. Follow it through Laravel PHP, Laravel Rust, Laravel Go and the shared Inertia + React UI. When one implementation solves a problem better, carry the improvement to the others wherever the same need exists. Share concepts and wire names; choose idiomatic calls in each language.

- Establish current behaviour from merged code, tests, docs and conformance cases. Check history for intent. The specification describes the goal; Linear and open PRs don't establish support.
- Compare Classic's actual usage, implementation and tests, including `false`, `null`, callback context and timing. Borrow useful behaviour without importing Livewire mechanics. No implementation gets automatic precedence.
- Reassess the APIs the task touches, even when tagged. Neo has no compatibility guarantee: make agreed changes directly, without aliases or deprecations. Bring changes in scope or application semantics to Dan first. Present the recommendation, one realistic call site and the limitation that could change the decision. Resolve related names and ownership together.
- For field state, transformations, subjects or persistence, read [Forms and persistence](reference/forms.md). For a performance audit, read [Measuring Neo](reference/performance.md).

## Choosing the public surface

Compare complete create, edit, dynamic and manual/service-backed call sites before adding a type or a second configuration path. Which current use requires it? Keep one source for a model, record or setting. Infer only what the framework exposes reliably; explicit overrides win regardless of setter order. Keep native typing. Never infer from diagnostic strings.

Prefer PHP named and default arguments when they keep related settings together. Rust or Go needing a builder doesn't justify a PHP wrapper or separate setters. Use an object when users need to customize that group independently, not for internal caching or hypothetical reuse. State backend restrictions beside the first example; wait for a second backend before adding an adapter interface.

Keep `Schema` at the root and `schema()` singular. Group layout and content components under `Schemas` in PHP and `schemas` in Rust and Go. Use `Forms` / `forms` for fields and `Infolists` / `infolists` for entries. In Go, feature packages import `filament` for shared contracts and runtime behaviour. Keep dependencies one-way and use `internal/` for private helpers shared across packages. Check the installed frameworks under `~/.cargo/registry/src/*/laravel-rust-*` and `$(go env GOMODCACHE)/go.laravel.com@*`.

## Naming concepts

- List implementations in PHP, Rust, Go order. PHP uses container-resolved `make()`, camelCase setters and `get`/`is` getters. Rust uses `new()` or named constructors, bare setters and `is_` flags. Go uses `NewX()`, bare setters and `Is` flags; read settings privately through the base when a getter would clash.
- A schema holds components. A key addresses a component; an absolute key joins keys. A state path addresses data. A field contributes to form state. An entry resolves state for display without adding it to the form. Say “submitted” for what reaches a handler; saving is separate.
- Trace where text renders. Use `Placeholder` for empty-control hints, `Message` for status, `label` for fields and options, `InputLabel` for auxiliary inputs and `ActionLabel` for actions. Distinguish an empty query, no matches and a result count.
- Use `Using` / `_using` for callback-only configuration and event names for hooks (`after_state_updated`). Wire booleans name a state (`required`) or behaviour (`searchesServer`).

## Settings and callbacks

- Give a side-effect-free setting one setter for fixed values, callbacks and expressions where supported: PHP native types with `Closure | Expression`, Rust `impl Into<Prop<T>>`, Go a method constrained to `T | func(*Context) (T, error) | Expression[T]`. Avoid untyped overloads and parallel callback setters. PHP flags may default to `true`; `false` undoes them. Rust and Go flags take a value. Shortcuts such as `email()` take none.
- The last call replaces the whole declaration, including omitted defaults and any earlier callback. Shortcuts replace the same setting. Don't merge by testing argument presence or `null`. Independent setters replace only their own setting; only explicitly additive operations accumulate. Test both orders, including inherited builders, narrower component kinds and omitted defaults. Reject unsupported configuration without evaluating callbacks.
- Keys, state paths, page titles and panel brand names stay fixed. A page owns a schema but isn't a component. Page and form schemas stay fixed. Sections, custom components and individual repeater items can resolve children through server callbacks. Validate fixed schemas at startup, callbacks at request time. Request timing such as `live()` and search debounce takes no expression.
- An expression describes a rule over state. Distinguish server-only evaluation from a rule the browser also follows. Name predicates in words (`isGreaterThan()`), preserve wire operators, join complete expressions left to right with `and`/`or`, and group with `all`/`any`. Keep comparison operands separate from settings. Use literal results for `when`/`switch`, naming branches, cases and fallbacks in PHP.
- PHP injects reserved names, then Laravel contextual attributes, then contextual object types or container services. `Get` and `Set` share the scoped context. Use `$state` for the current field or resolved entry state, `$formState` for the whole `FormState` object and `$data` for the validated submission. In option callbacks, `$value` identifies the option. Rust and Go callbacks take `Context` then their specific input. Keep settings and reads isolated, hooks and writes on shared state. Never spread browser arguments into injections.

## Integration and verification

- At final review, compare the simplest realistic call sites for the same task side by side in Classic and each affected Neo implementation. Include this comparison in any Oracle review of the API. Even when the output matches, flag extra nesting, boilerplate and missing shortcuts. Simplify the common path or explain what the difference buys the developer.
- Built-ins use the same public extension points as custom components. The shared base owns keys, visibility and children. Extend the common field contract rather than checking a concrete field type in the core.
- GET renders the page. POST runs methods at the server-advertised URL with the same query context, separate handlers and limits. Preserve authentication, CSRF and JSON boundaries. Never put form state in the URL.
- `ui/core/contract.ts` owns wire types. After changing it, run `npm run schema` in `conformance/` and commit `contract.schema.json`. Derive expected HTTP behaviour from the contract and supported usage. Add shared cases per `conformance/README.md`, update fixtures together and run all three conformance suites.
- Respect native differences: JSON float formatting, Go sorting hook-supplied repeater map keys, Rust's `kind` and lack of named routes, and native constructors such as Go's `SelectOption` literal. Check whether a difference affects what the user can do.
- Check existing coverage first. Use native tests for startup, transactions and model events; shared browser tests for interactions and accessibility. Run the affected `bin/check` targets. For renames search filenames and contents, including fixtures, tests, demos, docs and authorized guidance. Follow `writing-neo-docs` for supported usage changes.
- Measure affected paths alongside existing ones as field counts and nested collections grow. Check copied state as well as callback counts. Preserve callback isolation. Prefer deterministic operation-count regressions to timing thresholds.
