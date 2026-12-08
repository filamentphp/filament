# Filament conformance cases

Shared HTTP cases keep Filament's implementations aligned with each other and with the props `ui/core/contract.ts` describes. Laravel Rust and Laravel Go run every case. Laravel PHP runs the explicit capability manifest in `laravel-php/filament/tests/ConformanceTest.php`, covering forms, nested state paths, live partial renders, protected fields, expressions, Select search, nested Repeater methods and submissions, custom methods and request validation/limits. Unsupported cases are not counted as passing; binding and persistence remain unimplemented in Laravel PHP.

- Laravel Rust runs them in `laravel-rust/filament/tests/conformance.rs` (`cargo test --all-features --test conformance`), Laravel Go in `laravel-go/filament/conformance_test.go` (`go test -run TestEveryConformanceCasePasses`).
- Laravel PHP runs its supported subset with `composer --working-dir=laravel-php/filament test -- --filter=ConformanceTest`. Its fixtures reproduce the corresponding Rust/Go forms without substituting unsupported field types. Add applicable cases to its manifest as capabilities land; unsupported cases are not counted as passing.
- Both build the same fixture panel: panel `admin` with one page, `conformance`, at `/admin/conformance`, whose methods URL is `/admin/conformance/methods`. The page holds a text and a form keyed `form`, which fills with its last submission, then one form per area that its cases name, such as `expressions`, whose settings are expressions the server and the browser both work out. Forms whose last component is a text keyed `received` list in it the values their submit handler last received, by path and sorted, so a case can see what was submitted. Change the fixture in both languages together.
- The apps have no middleware that trims text or turns empty text into `null`, so cases see Filament's own handling.
- The `lock-resolution` page exercises cyclic protection and a hidden controlling value. All three implementations reject unresolved protected state with `422`, while retaining browser edits when restoring the controlling value unlocks a field.

## A case

Each file in `cases/<area>/` is one case, with steps that run in order against a fresh app:

```json
{
    "description": "What the case shows.",
    "steps": [
        {
            "request": { "method": "POST", "path": "/admin/conformance/methods", "json": { "component": "form", "method": "submit" } },
            "response": { "status": 200, "json": { "result": null, "errors": { "name": "$any" } } }
        }
    ]
}
```

- `request` has `method` (`GET` or `POST`), `path`, optional `headers`, and a body as `json` or raw text as `body`. Every request sends `Accept: application/json`.
- `response` has `status` and, optionally, `json`, which the body must match: objects must have exactly the keys given unless they hold `"$etc": true`, and `"$any"` matches any value.
- A difference that was accepted on purpose puts each language's response under `"rust"` and `"go"` instead. Add a `note` to the step saying why, and the commit or thread that decided it.
- Every 200 from the methods URL must fit `MethodResponse`, and every Inertia visit's (`X-Inertia` header) `panel` and `page` props must fit `Panel` and `Page`, from `contract.schema.json`.

The `designing-neo-apis` skill lists the differences between Laravel Rust and Laravel Go accepted on purpose.

Write expected values from the contract and the rules in `laravel-rust/AGENTS.md` and `laravel-go/AGENTS.md`, not from what one language returns.

## The contract's JSON Schema

`contract.schema.json` is generated from `ui/core/contract.ts`, the one source of the props' types. After changing the contract, run `npm install` once and then `npm run schema` here, and commit the result; CI fails when it's stale (`npm run schema:check`).
