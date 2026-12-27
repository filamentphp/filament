# Settings and callbacks

## Choosing the public surface

Compare complete create, edit, dynamic and manual/service-backed call sites before adding a type or a second configuration path. Which current use requires it? Keep one source for a model, record or setting. Infer only what the framework exposes reliably; explicit overrides win regardless of setter order. Keep native typing. Never infer from diagnostic strings.

Follow Classic's shape: separate setters where Classic has them, named arguments where Classic uses them. Don't merge Classic's separate booleans, such as `gap()` and `dense()`, into one enum. Rust or Go needing a builder doesn't justify a PHP wrapper. Use an object when users need to customize that group independently, not for internal caching or hypothetical reuse. State backend restrictions beside the first example; wait for a second backend before adding an adapter interface. Check the installed frameworks under `~/.cargo/registry/src/*/laravel-rust-*` and `$(go env GOMODCACHE)/go.laravel.com@*`.

## Vocabulary

- A schema holds components. A key addresses a component; an absolute key joins keys. A state path addresses data. A field contributes to form state. An entry resolves state for display without adding it to the form. Say “submitted” for what reaches a handler; saving is separate.
- Trace where text renders. Use `Placeholder` for empty-control hints, `Message` for status, `label` for fields and options, `InputLabel` for auxiliary inputs and `ActionLabel` for actions. Distinguish an empty query, no matches and a result count.

## Setters

- Give a side-effect-free setting one setter for fixed values, callbacks and expressions where supported: PHP native types followed by `Expression | Closure` (`string | Expression | Closure | null`), Rust `impl Into<Prop<T>>`, Go a method constrained to `T | func(ctx *Context) (T, error) | Expression[T]`. Avoid untyped overloads and parallel callback setters. PHP flags may default to `true`; `false` undoes them. Rust and Go flags take a value, and Rust and Go shortcuts such as `email()` take none. PHP shortcuts take Classic's `$condition = true`.
- Rust and Go have no optional arguments. The method takes Classic's required arguments, and each optional one becomes its own setter prefixed with the method's name: `->money('EUR', divideBy: 100)` is `.money("EUR").money_divide_by(100)` and `Money("EUR").MoneyDivideBy(100)`. A value nearly every call passes stays required, as in `limit(50)`. An optional argument that changes what one call does, rather than configuring a setting, becomes a method named for that, as `->extraAttributes($attributes, merge: true)` is `.merge_extra_attributes(attributes)`. Never make callers pass `None`, zero values or option lists to reach a default. An explicit flag value such as `copyable(true)` is fine, since it can also be a callback or expression. Where Classic removes a setting with `null` or `false`, Rust and Go use a `without_` method, as their frameworks do (`without_ssr()`, `WithoutRedirects()`): `.without_modal()` and `WithoutModal()`. Setters take the plain value, never `None` or `nil`. Add a `without_` method only where removal is a real use, such as turning off a default.
- The last call replaces the whole declaration, including omitted defaults and any earlier callback. Shortcuts replace the same setting. Don't merge by testing argument presence or `null`. Independent setters replace only their own setting. Methods that add to earlier calls in Classic, such as `afterStateUpdated()` and `rules()`, add in Neo too. Test both orders, including inherited builders, narrower component kinds and omitted defaults. Reject unsupported configuration without evaluating callbacks.

## What can be dynamic

Keys, state paths, page titles and panel brand names stay fixed. A page owns a schema but isn't a component. Page and form schemas stay fixed. Sections, custom components and individual repeater items can resolve children through server callbacks. Validate fixed schemas at startup, callbacks at request time. Request timing such as `live()` and search debounce takes no expression.

## Expressions

An expression describes a rule over state. Distinguish server-only evaluation from a rule the browser also follows. Name predicates in words (`isGreaterThan()`), preserve wire operators, join complete expressions left to right with `and`/`or`, and group with `all`/`any`. Keep comparison operands separate from settings. Use literal results for `when`/`switch`, naming branches, cases and fallbacks in PHP. In PHP, a boolean setting that accepts an expression reads it through `$context->evaluateBoolean()` (or `Component::evaluateBoolean()`), never a `(bool)` cast or a raw `$context->prop()` after a hand-written check, so an expression whose branches return `'false'` is rejected before it reaches the browser. `tests/BooleanSettingTest.php` catches the cast, not the hand-written check.

## Callback injection

PHP injects reserved names, then Laravel contextual attributes, then contextual object types or container services. `Get` and `Set` share the scoped context. Use `$state` for the current field or resolved entry state, `$formState` for the whole `FormState` object and `$data` for the validated submission. In option callbacks, `$value` identifies the option. Rust and Go callbacks take `Context` then their specific input. Keep settings and reads isolated, hooks and writes on shared state. Never spread browser arguments into injections.
