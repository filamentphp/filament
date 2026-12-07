# Go internal style

How code in `filament/` and `demo/` is written, beyond what golangci-lint enforces. It follows Laravel Go's own source where that is more readable; the `reviewing-go-code-style` skill keeps it in step.

## Files and ordering

- A type's exported methods come first, then the unexported helpers they call. Keep related functions together.
- Lookup tables and regexes live at package scope.

## Functions and errors

- `ctx` is the first parameter; revive's `context-as-argument` checks it in `filament/`.
- Use `cmp.Or` for fallbacks, `errors.AsType` instead of `errors.As`, and `errors.New` for a fixed message. Wrap with `: %w` at the end, and never cut the error chain.
- No type aliases for pointers.
- Inline a helper that only passes a call through and has one caller. Share logic that is written out twice.
- Receivers are one letter and the same for every method of a type. Spell other local names out in full, except `ctx`, `err`, `ok` and `t`.

## Comments

- Comment only to explain why. Leave out comments that restate the next line, and doc comments that only restate an unexported name; keep ones that give a reason or an edge case.
- Describe behaviour directly, without comparing it with Filament PHP or Livewire, except where behaviour deliberately matches it.

## Tests

- Test names are behaviour sentences, and shared helpers call `t.Helper()`.
- Tables are inline in the `range` header; a table of structs uses the loop variable `test`.
- Check with a plain `if`, or a shared assertion helper such as `assertJSONEqual()`. A message with an expected value reads "got …, want …". Compare values with go-cmp, imported as `gocmp`: `gocmp.Diff(want, got)` reported as "(-want +got)", not `reflect.DeepEqual`.
