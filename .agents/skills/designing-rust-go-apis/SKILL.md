---
name: designing-rust-go-apis
description: Rules for the public API of Filament for Rust (`rust/filament`), Filament for Go (`go/filament`) and the shared `ui/` wire contract, and for keeping Rust and Go identical. Use when adding, renaming or changing a public type, method, setting, callback, wire key or prop in `rust/`, `go/` or `ui/`, or when comparing Rust and Go.
---

# Designing Rust, Go and UI APIs

Rust and Go serve one React frontend, so they have the same concepts, settings, behaviour, status codes and props. Each follows its own idioms: the Rust API Guidelines and laravel-rust, Effective Go and laravel-go (sources under `~/.cargo/registry/src/*/laravel-rust-*` and `$(go env GOMODCACHE)/go.laravel.com@*`). Nothing is released, so rename and remove freely, with no deprecations.

## Names

- One concept, one word, in Rust, Go, the wire and the docs. Don't copy Filament PHP's names without a reason someone who never used PHP would accept. The `fi-` CSS hook classes are the exception: they're shared with PHP.
- Words: "expression" is a rule both the server and the browser evaluate (`Expr`, `filament::expr`, wire `expressions`), never "condition"; "schema" is the components inside a component; "state" is a form's data and "value" one field's; "key" addresses a component and "absolute key" is the joined one; "state path" is where a value lives; "submitted", never "saved", for what reaches the submit handler.
- Constructors: Rust `new()`, plus named constructors where a type is built several ways (`Method::write`); Go `NewX()`.
- Setters take the bare name in both languages (`label()`, `Label()`). No `With`, `Set` or `Get` prefixes. Where a Go getter would clash with a setter, the core reads the setting privately through `FieldBase` or `ComponentBase` instead of exposing a getter.
- Read-only flags read with `is_` / `Is` (`is_required()`, `IsDisabled()`).
- `_using` / `Using` only for callbacks that take input or build structure (`fill_using`, `schema_using`, `search_using`). Event handlers take plain names (`submit`, `after_state_updated`).
- Wire booleans are bare words (`required`, `multiple`) or say what happens (`searchesServer`).

## Shapes

- Every setting without side effects has one setter that takes a fixed value, a callback, or a condition (Rust `impl Into<Prop<T>>`, Go a generic method constrained to `T | func(*Context) (T, error) | Expr[T]`). Never add an `x` / `x_using` pair. Only addresses (`key`, `state_path`) stay fixed.
- Flags take their value (`required(true)`, `renders_only_itself(true)`), since the same setter takes a callback or expression. Shortcuts such as `email()` and `live_on_blur()` take none.
- Exceptions on purpose: `live()` takes no expression, since it changes how the browser sends requests rather than a prop; a page's title and a panel's brand name stay fixed, since they have no form state.
- Callbacks take one `Context`, then only their own input. Add new things callbacks need to `Context`, never as another argument.
- Built-in fields and components use only the public API custom ones use: Rust `Field` + `FieldBase` + `field_builders!` for fields and `CustomComponent` for components; Go `FieldBase[Self]` and `ComponentBase[Self]`. A custom component returns only its type and props; keys, hiding and children go through those shared builders, so it can't bypass the form. The core never checks for a particular field type. A feature one field needs becomes a setter or defaulted `Field` method any field can use.
- Props match `ui/core/contract.ts`, the one source of the wire types. After changing it, run `npm run schema` in `conformance/` and commit `contract.schema.json`.

## Rust/Go parity

- Anything the browser can see that both must do, such as status codes, response bodies and props, gets a case in `conformance/cases/` (see `conformance/README.md`) rather than a test in one language. Write the expected values from the contract, not from one language's output. Startup checks have no HTTP response, so they're tested in each language.
- Differences accepted on purpose: float formatting in JSON; Go sorts a repeater's object keys set by a hook (Go maps have no order) where Rust keeps them; each language's own callback style; names a language forces (`kind` for `type` in Rust, `Renderer` vs `render_using`); Go route names, which laravel-rust lacks; how `SelectOption` is built (`SelectOption::new(..).disabled(true)` vs a Go literal with `Disabled: true`). Any other difference is a bug.
- When the two disagree, the side that matches the contract and the docs is right.

## Checking

Run each package's checks from `rust/AGENTS.md`, `go/AGENTS.md` and `ui/AGENTS.md`, and both conformance runners. After a rename, search code, doc comments, docs, AGENTS.md, demos and tests on both sides for the old name.
