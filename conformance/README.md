# Filament conformance cases

Shared HTTP cases keep Filament's implementations aligned with each other and with the props `ui/core/contract.ts` describes. Laravel PHP, Laravel Rust and Laravel Go discover and run every case. Native database tests in each implementation exercise actual persistence writes, authorization, ownership and rollback separately from the shared custom-save protocol fixture.

- Laravel PHP runs them in `laravel-php/filament/tests/ConformanceTest.php` (`composer --working-dir=laravel-php/filament test -- --filter=ConformanceTest`).
- Laravel Rust runs them in `laravel-rust/filament/tests/conformance.rs` (`cargo test --all-features --test conformance`).
- Laravel Go runs them in `laravel-go/filament/conformance_test.go` (`go test -run TestEveryConformanceCasePasses`).
- All three build the same fixture panel: panel `admin` with a page, `conformance`, at `/admin/conformance`, whose methods URL is `/admin/conformance`, and supporting pages for combinations, numbers, subject, persistence and field callbacks. The main page holds a text and a form keyed `form`, which fills with its last submission, then one form per area that its cases name, such as `expressions`, whose settings are expressions the server and the browser both work out. Forms whose last component is a text keyed `received` list in it the values their submit handler last received, by path and sorted, so a case can see what was submitted. Change the fixture in all three languages together.
- PHP submit callbacks receive native arrays. Its recording fixture encodes empty item records as JSON objects, preserving the distinction from an empty item list, and the typed-submit failure explicitly constructs an application input object. The package does not automatically hydrate DTOs.
- The apps have no middleware that trims text or turns empty text into `null`, so cases see Filament's own handling.
- The `validation` page holds one form, `validation`, whose fields attach application rules, a validation attribute, built-in message overrides, a rules callback, a rule inside repeater items, a rule reading an item by its key and `validated(false)`, with `received` last.
- The `lock-resolution` page exercises cyclic protection and a hidden controlling value. All three implementations reject unresolved protected state with `422`, while retaining browser edits when restoring the controlling value unlocks a field.
- The `section-collapse` page exercises independent fixed, callback and expression collapse settings, default omission and replacement. Its collapsed section retains body, header and footer fields through fill, validation and submission; browser storage and interaction are covered by the shared UI tests.

## A case

Each file in `cases/<area>/` is one case, with steps that run in order against a fresh app:

```json
{
    "description": "What the case shows.",
    "steps": [
        {
            "request": { "method": "POST", "path": "/admin/conformance", "json": { "component": "form", "method": "submit" } },
            "response": { "status": 200, "json": { "result": null, "errors": { "name": "$any" } } }
        }
    ]
}
```

- `request` has `method` (`GET` or `POST`), `path`, optional `headers`, and a body as `json` or raw text as `body`. Every request sends `Accept: application/json`.
- `response` has `status` and, optionally, `json`, which the body must match: objects must have exactly the keys given unless they hold `"$etc": true`, and `"$any"` matches any value.
- A difference that was accepted on purpose puts Rust or Go's response under `"rust"` or `"go"`. PHP always checks the shared response. Add a `note` to the step saying why, and the commit or thread that decided it.
- Every 200 from the methods URL must fit `MethodResponse`, and every Inertia visit's (`X-Inertia` header) `panel` and `page` props must fit `Panel` and `Page`, from `contract.schema.json`.

The `designing-neo-apis` skill lists the differences between Laravel PHP, Laravel Rust and Laravel Go accepted on purpose.

Write expected values from the contract and the rules in `laravel-php/AGENTS.md`, `laravel-rust/AGENTS.md` and `laravel-go/AGENTS.md`, not from what one language returns. `bin/check laravel-php`, `bin/check laravel-rust` and `bin/check laravel-go` include their respective runners; changes to shared cases or the schema must select all three CI jobs. Conformance covers the implemented shared protocol, not specification completeness or production performance.

## The contract's JSON Schema

`contract.schema.json` is generated from `ui/core/contract.ts`, the one source of the props' types. After changing the contract, run `npm install` once and then `npm run schema` here, and commit the result; CI fails when it's stale (`npm run schema:check`).

## Running the Teams browser integration

This opt-in suite visits `/admin/teams` on three running demos without mocking HTTP. It is separate from the UI fixtures and `bin/check`. From the repository root, with the root npm dependencies installed, run `npx playwright install chromium` once. Pass the demo URLs in Laravel PHP, Laravel Rust and Laravel Go order. In an orb with all three demos running via `.agents/demo`, use Bash:

```bash
node conformance/browser/teams.mjs $(jq -r '.links[0].url' .amp/portals/laravel-{php,rust,go}-demo.json)
```

Each test uses a fresh browser context to retry a rejected nested name edit, confirm add, insert, move up, move down, duplicate and remove, then save and reload the ordered members and their roles. A second isolated context checks that another visitor still sees the defaults. No existing browser session is used or reset.
