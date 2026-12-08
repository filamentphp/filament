# Conformance cases

Shared HTTP cases that Filament for Rust and Filament for Go both run, so the two packages behave the same and send the props `ui/core/contract.ts` describes.

- Rust runs them in `rust/filament/tests/conformance.rs` (`cargo test --test conformance`), Go in `go/filament/conformance_test.go` (`go test -run TestEveryConformanceCasePasses`).
- Both build the same fixture panel: panel `admin` with one page, `conformance`, at `/admin/conformance`, whose methods URL is `/admin/conformance/methods`. The page holds a text and a form keyed `form`, which fills with its last submission, then one form per area that its cases name, such as `expressions`, whose settings are expressions the server and the browser both work out. Forms whose last component is a text keyed `received` list in it the values their submit handler last received, by path and sorted, so a case can see what was submitted. Change the fixture in both languages together.
- The apps have no middleware that trims text or turns empty text into `null`, so cases see Filament's own handling.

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

The `designing-rust-go-apis` skill lists the differences between Rust and Go accepted on purpose.

Write expected values from the contract and the rules in `rust/AGENTS.md` and `go/AGENTS.md`, not from what one language returns.

## The contract's JSON Schema

`contract.schema.json` is generated from `ui/core/contract.ts`, the one source of the props' types. After changing the contract, run `npm install` once and then `npm run schema` here, and commit the result; CI fails when it's stale (`npm run schema:check`).
