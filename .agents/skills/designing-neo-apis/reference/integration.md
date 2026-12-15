# Integration and verification

- Built-ins use the same public extension points as custom components. The shared base owns keys, visibility and children. Extend the common field contract rather than checking a concrete field type in the core.
- GET renders the page. POST runs methods at the server-advertised URL with the same query context, separate handlers and limits. Preserve authentication, CSRF and JSON boundaries. Never put form state in the URL.
- `ui/core/contract.ts` owns wire types. After changing it, run `npm run schema` in `conformance/` and commit `contract.schema.json`. Derive expected HTTP behaviour from the contract and supported usage. Add shared cases per `conformance/README.md`, update fixtures together and run all three conformance suites.
- Respect native differences: JSON float formatting, Go sorting hook-supplied repeater map keys, Rust's `kind` and lack of named routes, and native constructors such as Go's `SelectOption` literal. Check whether a difference affects what the user can do.
- Check existing coverage first. Use native tests for startup, transactions and model events; shared browser tests for interactions and accessibility. Run the affected `bin/check` targets. For renames search filenames and contents, including fixtures, tests, demos, docs and authorized guidance.
- Measure affected paths alongside existing ones as field counts and nested collections grow. Check copied state as well as callback counts. Preserve callback isolation. Prefer deterministic operation-count regressions to timing thresholds.
