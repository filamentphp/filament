# Rust internal style

How code in `filament/` and `demo/` is written, beyond what `cargo fmt` and clippy enforce. It follows Laravel Rust's own source where that is more readable.

## Files and ordering

- `mod` declarations come first, then imports, then the rest.
- Imports sit at the top of the file in three blank-separated groups: `std`; external crates; `super`, `crate` and local modules. No imports inside functions.
- Import the names a file uses (`Arc`, `Submitted`, `PAGE`, `disabled_component`) instead of spelling paths such as `std::sync::Arc::new` (exported macros still spell `$crate::` paths). Call a function through its module when its bare name would be unclear, such as `tree::resolve()` and `tests/common`'s `common::update()`.
- A type is followed by its one inherent `impl`, then its trait impls, then the free helpers they use. Props structs come after the impls that build them. Nothing else sits between a type and its impls: constants go before the type, or after its impls with the helpers.

## Functions and errors

- Separate logical phases within a function with blank lines, such as validation, state resolution, persistence and the result. Keep closely related statements together.
- Keep short builders and simple functions compact. A `return` or tail expression does not need a preceding blank line unless it starts a separate logical phase.
- Inline a helper that only passes a call through and has one caller. Share logic that is written out twice.
- Developer errors (`laravel::Error::msg`) are lowercase without a trailing period. Messages users see, such as validation messages, are sentences.
- Use `#[expect(lint, reason = "...")]`, not `#[allow]`.
- Spell local names out in full (`error`, `request`, `context`). Use `.to_owned()` to turn a `&str` into a `String`.

## Comments

- Comment only to explain why. Leave out comments that restate the next line or assertion, and rustdoc that only restates a private item's name.
- Describe behaviour directly, without comparing it with Classic or Livewire. Mention Classic only where behaviour deliberately matches it, such as labels following `Str::kebab()`.
- Rustdoc on private items uses normal punctuation; bool methods start with "Whether".

## Tests

- Test names are behaviour sentences.
- Helpers more than one test file uses live in `tests/common/mod.rs`, such as `rendered_keys()` and `cities()`.
- Build request bodies with `tests/common`'s `submit()`, `submit_to()`, `update()` and `call()` where they build exactly the body; write the rest, such as bodies with `old` or several `updated` entries, inline.
