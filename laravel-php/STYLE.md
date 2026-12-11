# PHP internal style

How PHP code in `filament/` and `demo/` is written, beyond what Pint enforces. Frontend code follows [UI internal style](../ui/STYLE.md).

## Functions and spacing

- Separate logical phases within a function with blank lines, such as validation, state resolution, persistence and the result. Keep closely related statements together.
- Follow Pint's statement-spacing rules in [`pint.json`](../pint.json), including before `return`; do not remove required blank lines to make a function more compact.
