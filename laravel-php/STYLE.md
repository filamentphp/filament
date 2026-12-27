# PHP internal style

How PHP code in `filament/` and `demo/` is written, beyond what Pint enforces. Frontend code follows [UI internal style](../ui/STYLE.md).

## Formatting PHP

Run `composer cs` from `filament/` or `demo/` to apply Rector's PHP modernization rules followed by Pint. Both projects use `rector.php` in this directory, infer the target PHP version from their own `composer.json`, and load only their own Composer dependencies. Use `composer rector -- --dry-run` to preview rewrites without changing files.

## Functions and spacing

- Separate logical phases within a function with blank lines, such as validation, state resolution, persistence and the result. Keep closely related statements together.
- Follow Pint's statement-spacing rules in [`pint.json`](../pint.json), including before `return`; do not remove required blank lines to make a function more compact.
