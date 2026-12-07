# UI internal style

How code in `core/`, `react/`, `vite-plugin/` and `tests/`, and in the demos' `resources/js/filament/` and `resources/css/filament/`, is written, beyond what Prettier and the demos' linters enforce. Laravel has no TypeScript to follow, so this keeps `ui/` consistent with itself; the `reviewing-ui-code-style` skill keeps it in step.

## TypeScript and React

- Spell names out in full: `methodArguments`, not `args` (`arguments` is reserved); no `e`, `el` or `cb`.
- Filament's own fields bind to their form with `useField()`, exactly as custom fields do.
- Declare types before their first use. Use `type` for unions, mapped and derived types (`Pick<…>`), and `interface` otherwise. Use named exports, except where a tool needs a default export.
- Imports: package imports, a blank line, then relative imports.

## Comments

- Documented exports and members use `/** */` JSDoc.
- Describe behaviour directly, without comparing it with Filament PHP or Livewire, except where the code deliberately keeps PHP's names, such as hook classes and colors.

## CSS

- Plain CSS, one block per `fi-` hook class, with child rules nested with `&`.
- States come in the order hover, focus-visible, disabled.

## Tests

- Test names put code in backticks, with `()` for functions.
