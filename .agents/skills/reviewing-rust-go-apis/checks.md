# API checks

The next check starts after the newest "Checked up to" commit. Add a row after each check.

| Date | Checked up to | Fix commits | Notes |
| --- | --- | --- | --- |
| 2026-12-06 | `66873bb1c0` | `66873bb1c0` | The first naming review, in T-38ae2a29-08d1-460c-82a6-d57b037a13ea: [naming review](https://ampcode.com/artifacts/naming-review-filament-rust-go-and-ui-db48b3be-2d57-4c43-814c-e1a1dd1f1f4a). It set the `_using` rule. |
| 2026-12-07 | `b94e8d7440` | `54a6e9687a`, `b94e8d7440` | Two passes over all of `rust/`, `go/` and `ui/`, in T-c7aed57f-c003-4c0a-9201-4b9e6e9e1db0: [API consistency review](https://ampcode.com/artifacts/api-consistency-review-filament-rust-go-and-ui-f6faa706-d1f7-4aa7-877e-0c96953343bb). The fix commits landed up to `b94e8d7440`; the work after it, such as `input_type`, `submitted_when_disabled`, `max_items` and the new `_using` twins, hasn't had an API check. |

## Decisions

These were decided on purpose. Don't raise them again unless the reason no longer holds.

- **One setter per setting.** Every setting without side effects has one setter that takes a fixed value, a callback, or a condition (`filament::expr` / `Expr[T]`) that the server evaluates and the browser follows: Rust `impl Into<Prop<T>>`, Go a generic method with a type constraint. Never add an `X` / `X_using` pair. `_using` / `Using` names only callbacks that take input or build structure (`fill_using`, `schema_using`, `search_using`, `option_label_using`, `submitted_state_using`, `render_using`; Go `FillUsing`, `SchemaUsing`, `SearchUsing`, `OptionLabelUsing`, `SubmittedStateUsing`). Event handlers get plain names: `submit` / `Submit`, `after_state_updated` / `AfterStateUpdated`, `method` / `write_method`.
- **Constructors.** Rust's main constructor is `new()`, components included, as the Rust API Guidelines say and laravel-rust does; PHP's `make` is gone. A type with several ways to build it adds named constructors (`Prop::fixed`, `Method::write`, `Component::render_using`). Go uses `NewX` everywhere, including `NewSelectOption` and `NewProp[T]`; a disabled Go option is a `SelectOption` literal with `Disabled: true`.
- **Setters and getters.** Builders set with the bare name in both languages (`label()`, Go `Label()`), as most of laravel-go's setters do. Flags take their value (`required(true)`, Go `Required(true)`), since the same setter takes a callback or a condition; shortcuts such as `email()` and `live_on_blur()` take none. Go never prefixes setters with `With` or `Set`: where a getter would clash, the core reads the setting privately instead, through `FieldBase` / `ComponentBase` (unexported `base()` / `componentBase()`), so the public type has no getter. Getters never take `Get` / `get_`, which Effective Go, the Rust API Guidelines and laravel-go all avoid. Read-only flags read with `is_` / `Is` (`ResolvedField::is_required`, `IsDisabled`), so one name never both sets and reads.
- **Go components share a base.** Components that hold others or have a key, state path, hook or hidden/disabled setting embed `ComponentBase[Self]`, as fields embed `FieldBase[Self]`; there are no `Container`, `StatePathComponent`, `AfterStateUpdatedComponent`, `DynamicContainer`, `Hideable` or `Disableable` interfaces. Interfaces stay only for what a component implements itself: `Component` (`Node()`), `Renderer` (`Render()`), `MethodComponent` (`Methods()`), `Field`. `max_items` / `MaxItems` is a setter every field has in both languages.
- **Words.**
  - "Schema" is the components inside a component, in every API (`schema()`, Go `Schema()`, `item_schema`).
  - "State" is a form's data, "value" one field's.
  - A component's address is its "key", and the joined one its "absolute key"; where a value lives is its "state path".
  - "Submitted", never "saved", in API names and wire keys for what reaches the submit handler (`submitted(false)`, `Submitted(false)`, wire `submitted`); "saved" is only the button's copy.
  - `validation_label()` / `ValidationLabel()`, not PHP's "attribute"; laravel-rust and laravel-go call it a label.
  - `browser_state` and `submitted_state` replaced Livewire's "hydrate" and "dehydrate".
- **Submit handlers.** Rust `submit(|context, values: T|)` and Go `Submit[T any](func(ctx, values T) error)` both decode into the app's type, and a type that doesn't fit fails with a 500. Go 1.27 has generic methods, as laravel-go's `Request.Bind[T]` uses.
- **Wire.** Booleans are bare words (`required`, `active`, `multiple`) or say what happens (`searchesServer`, `runsHooks`); `runsHooks` isn't `afterStateUpdated`, because the form has a method of that name and the flag is also true for hooks around the field. The form's methods are `afterStateUpdated` and `submit` (the internal TS type `FormMethod`). Filament's React components receive a key as `componentKey`, since React reserves `key`.
- **Kept on purpose.**
  - `after_state_updated`: it says when the hook runs; `on_change` would suggest every keystroke, like React's `onChange`.
  - The `live` family, `renders_only` / `renders_only_itself`, `key`, `state_path`.
  - `Method::new` / `Method::write` and `NewMethod` / `NewWriteMethod`: they say which methods can change state.
  - `FieldBase`, `ResolvedField`, `Prop<T>`: they describe their role in the custom-field contract.
  - Go `ctx.String(path)` and `FormState.String(path)`, which don't satisfy `fmt.Stringer`: laravel-go's `Env.String(name, fallback)` has the same shape, and Rust's `get_string` is the counterpart. Rust's isn't `get_str`, which suggests a borrowed `&str`.
  - `XField` React components (`TextInputField`, `SelectField`) beside plain `TextInput` and `Select`: `Field` means bound to a form.
  - Rust `kind` for the wire's `type`, which Rust reserves.
  - The `fi-` hook classes, a theming contract shared with PHP.
