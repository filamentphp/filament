---
name: reviewing-neo-security
description: Reviews Filament Neo in `laravel-php/`, `laravel-rust/`, `laravel-go/`, shared `ui/`, demos and workflows for security problems, proving findings and checking affected implementations. Use for security reviews of Neo code, changes, dependencies or CI. Not for Classic's `packages/`.
---

# Reviewing Neo security

In the Neo form protocol, the browser sends the whole form state, the list of changed fields and method arguments on every request. The server must decide everything that matters from its own data: who may call what, which fields are hidden or disabled, what is valid, and how much work a request may cause. Inspect each implementation's supported capabilities rather than assuming parity; do not report unrequested feature parity as a security flaw. The form and panel checks below apply where those features exist.

## Rules

- A finding needs evidence: a request against a demo with its status, body and timing, a failing test, or the exact code path with file and line. Call anything you could not prove a hypothesis.
- Check every affected Neo implementation for each finding. A safeguard missing from equivalent behaviour in another implementation is a finding; fix each affected implementation with regression coverage that fails without it. Prefer a case in `conformance/cases/` for shared browser-visible behaviour; all three implementations run the full shared suite.
- Neo is unreleased and experimental, with no compatibility guarantees. Don't copy Classic names without a good reason.
- These are by design, not findings:
  - Panels have no access control of their own; apps add it with the panel's middleware. The demos' `admin` panel is open on purpose, `app` needs a login.
  - A condition or callback that reads a field the user can edit lets the user change the outcome; the docs tell apps never to decide what a user may see or change from the form's state alone. Only state the user can't legitimately set (disabled fields, fields the server hides, keys outside the form) is a finding.
  - Hooks may run again whenever the browser asks; side effects belong in the form's submit handler.
  - A component hidden by a condition reaches the browser with its content, so it can show again.

## Running a review

1. Work out the scope: the change, commit range or area Dan names, or everything in `laravel-php/`, `laravel-rust/`, `laravel-go/`, `ui/`, the demos and their workflows.
2. Start the affected demos on the code under review (`.agents/demo restart laravel-php laravel-rust laravel-go`) and read the intent: commit bodies, each subtree's `AGENTS.md` and the docs.
3. Review against the list below and prove each finding. A large scope can be split between read-only review subagents by area, each told to load this skill.
4. Report each finding with the risk in plain words, how you confirmed it, the fix in each affected implementation, and High, Medium or Low, then a short list of what you checked that is clean. Fix only what Dan approves, and run an oracle loop on the fixes before asking to push.

## What to look for

### Access

- GET page visits and POST component methods share the page URL but retain separate handlers, route limits and the panel's middleware. Call a method on the `app` panel without logging in and after session expiry; it must return JSON 401/419 rather than a login redirect. Preserve query inputs used by record resolvers between GET and POST.
- A POST without the XSRF token gets 419, a method request whose body isn't JSON gets 415, and an accidental `X-Inertia` POST fails with a fixed 4xx instead of entering the JSON method protocol.
- An unknown component or method gets 404, and a hidden component has no methods (404).
- A disabled component's writing methods get 403, and a form inside a disabled component refuses `afterStateUpdated` and `submit` with 403.
- Hidden and disabled are checked again after the pending hooks run, before a writing method runs, since a hook can hide or disable its component.
- Reading methods, such as a select's `search`, only read: their state changes are dropped, they ignore `updated` and never render.

### Values the server must own

- The request carries no flag the server trusts for hidden, disabled, required, read-only, submission or limits; the server works each out from its own settings on every request.
- A field with options accepts only values among the options the server resolves, never values the browser invents.
- A disabled field keeps its initial value or default. A field the server hides with a fixed value or a callback is reset the same way, before conditions and callbacks read the state. Only a field hidden by a condition keeps the browser's value, since the user can show it again.
- The value of a field the server hides with a fixed value or a callback, itself or through a component around it, never reaches the browser: not in the page's state, a method response's `state`, or a repeater's item keys.
- A field that opts into submission while hidden is still validated against its rules and options; one that opts in while disabled submits the server's value.
- `updated` and `old` only choose which hooks run and what `old` reads; they never add state paths outside the form's fields. State paths come only from app code, `../` stops at the form root, and keys that aren't fields' are dropped.
- Related-record selectors resolve through their owner after the root read check and any optional child read check, before a component callback receives the record. Test a foreign selector on a live or search request, not only on submit. Root write denial must stop the whole relationship tree, even with a permissive child authorizer or custom saver. Child authorization is an optional restriction; missing child rules must not grant a reused standalone/root persistence configuration permission or trigger automatic policy discovery.
- Persistence writes retain the schema used for validation even when helpers are excluded or a parent write changes model context. Omitted rows still enforce any configured descendant delete checks and atomic rollback; probe dynamic descendant relationships driven by stored values or defaults, since removed items have no browser state.
- Validate a configured native relationship before invoking it. In PHP, reject inherited Eloquent operations, magic dispatch and methods without the declared owned-relationship signature; checking the returned object is too late to prevent setup-time writes from a typo such as `push`. Test native saving/deleting cancellation as well as exceptions after earlier writes, with complete rollback and no success continuation.

### Conditions and dynamic settings

Every setting without side effects takes a fixed value, a callback or an expression (`filament_laravel::expression` / `Expression[T]`), and callbacks and expressions read state that comes from the browser.

- A setting that bounds or authorizes something (item limits, max length, the options used for validation, required, disabled, hidden, submission opt-ins) is resolved without browser state, or documented as browser-controlled. A limit worked out from state lets the browser pick its own limit.
- Raw state operands cannot become settings or `when`/`switch` results; branches choose literal values of the setting's type. Expressions read exact declared field paths, matching the browser's flat state, never container objects or undeclared nested values. Server callbacks may still read the full state.
- The server evaluates every condition against its own copy of the state, never using the browser's result.
- Conditions are data (a JSON tree): no `eval` or `new Function` in `ui/core/expression.ts`.
- Laravel Rust, Laravel Go and the shared TypeScript frontend evaluate the same input the same way, especially numbers: digit strings too long for a float, large integers compared as floats, and blank and whitespace rules. A difference lets a rule fail open on one side; Go's `strconv.ParseFloat` returns a range error for 309 or more digits, which Rust and JavaScript read as infinity.
- Everything written into a condition, every `when` branch, `switch` case and `value()` operand, reaches the browser, so it must not hold secrets; nothing secret sits in a component hidden by a condition either.

### Denial of service

Any user the panel lets in can send a request up to the body limit. Measure with a control (the same size as a plain string, or under an unknown key), and run a few requests in parallel against `GET /up` to show whether one starves the others.

- Each field with items holds at most its limit (default 100) and a form at most 500; more from the browser get 422 before any per-item work, and `add` and `duplicate` stop at the limit.
- Lists the browser sends (`updated`, `reorder` keys, item keys, arguments) are processed in one pass with maps, never a `contains` or `index_of` per entry.
- Hooks run per changed field rebuild the form after each one that writes, so the number of hooked changes one request may run is capped, as is the length of `component` and `method`; nothing looks up every prefix of a browser string.
- Laravel Go and Laravel Rust apply the same body, value-count and depth limits to the methods request, so a request one accepts the other doesn't reject.
- Callbacks run per value the browser sends, such as label lookups, are deduplicated and capped.
- Protected-value restoration and missing-default filling batch whole-form work instead of rebuilding the tree or filling the form once per protected path. Probe large browser-added collections within the permitted limits, including protected parents with dynamic children. Keep a native callback-count budget regression where repeated whole-form work would otherwise go unnoticed; an input limit alone does not bound that multiplication.
- A large value of the wrong shape, such as a 150k-element list in a text field, stays cheap: the body and the number of JSON values are capped, and per-callback state copies don't multiply by value size. Both answer 413 beyond `SERVER_MAX_INPUT_VARS` values (1,000 by default): Laravel Go's framework counts them, Neo for Laravel Rust counts them itself.
- Reading methods are as bounded as writing ones, since the state is resolved before dispatch.
- Nothing recurses over browser JSON beyond the parser's depth limit (Rust 128, Go 64).

### Bad input, crashes and leaked details

- Wrong types (objects for text, nested lists for selects, null arguments, strings for lists, an object as a repeater value, item keys with dots, empty or duplicate keys, a non-object `state`) give 422 or are ignored, never a 500 or a panic.
- Rust: no `unwrap`, `expect`, indexing or overflow on browser data. Go: no nil dereference, index out of range or unchecked type assertion on browser data.
- Bad method arguments fail with the fixed "The arguments are invalid."; the parser's detail is only logged. With debug off a 500 shows only "Server Error", and no message exposes types, parser errors or file paths.

### Laravel Rust and Laravel Go runtime

PHP starts every request in a fresh process, with `max_execution_time` and `memory_limit`, and Blade escapes output. Laravel Rust and Laravel Go apps are one long-lived process serving every user, so check what PHP got for free.

- **Shared state:** nothing about a request, its user or its resolved settings is kept in a `static`, a package-level variable or a cache that outlives the request; per-request memoization lives on the request's `Context`. Run Go tests with `-race`.
- **Run time and memory:** a slow or large request keeps running after the browser gives up, and one request can exhaust memory for every user. Measure memory as well as time, and check that database queries and long callbacks get the request's cancellation (Go's `ctx`).
- **Panics:** a panic in a handler becomes a 500, but a panic in a goroutine the code starts (`go func`) kills the Go process, and a Rust task or thread it spawns loses its work. After a Rust panic, a lock that ignores `PoisonError` hands out whatever state the panic left half-written.
- **Panics from input:** Rust panics when slicing a `str` at a byte that isn't a character boundary (`&text[..n]`); Go panics on unchecked type assertions and writes to nil maps. Count and cut text by characters, not bytes, the same way in Rust, Go and the browser.
- **Numbers:** Go decodes JSON numbers to `float64` unless it uses `json.Number`, losing precision above 2^53; Rust's `as` and Go's `int(...)` saturate or wrap silently, and integer overflow wraps in release builds. Check counts, limits and indexes worked out from browser numbers.
- **JSON decoding:** Go's `encoding/json` matches struct fields case-insensitively, ignores unknown fields and keeps the last of duplicate keys; serde rejects duplicate struct fields. A decoding difference lets the browser pass one language's checks and not the other's.
- **Regular expressions:** Go's `regexp` and Rust's `regex` run in linear time; never run a backtracking engine (`regexp2`, `fancy-regex`, PCRE) on browser input.
- **Templates:** Go's `html/template` and minijinja escape only views rendered as HTML; a plain-text view escapes nothing. The page data the views put into the HTML is escaped by the template, never marked safe.
- **Map order:** Go maps and Rust `HashMap`s iterate in random order, so anything that decides which check, hook or error comes first uses an ordered structure.
- **Logs:** debug logs (`tracing`, `slog`) record errors, not argument or state values, which can hold passwords.
- **`unsafe` and cgo:** there are none; a new one needs a reason the review can check.

### Browser (`ui/`)

- No `dangerouslySetInnerHTML`, `innerHTML`, `eval` or `new Function` outside documented, sanitizing examples.
- Every URL comes from the server and is same-origin; none is built from state. The CSRF header goes with every method request.
- Props that choose markup, such as a text input's `type`, are checked against a fixed list.

### Dependencies and CI

- `cargo deny check` in `laravel-rust/filament`, `cargo deny check advisories` in `laravel-rust/demo`, govulncheck as `laravel-go/AGENTS.md` runs it, Composer audits in `laravel-php/filament` and `laravel-php/demo`, and `npm audit` in all three Neo demos and `conformance` are clean. New runtime dependencies are justified, and test-only ones stay dev-only.
- A workflow that pushes keeps the write token away from every step that runs repository or dependency code: a token-less job runs the tools and uploads a patch, and a separate job that runs only git applies it, rejecting anything beyond the allowed edits.
- Outputs a token-less job passes to a job with a token are checked, or worked out from trusted context instead, such as the branch to push to.
- Actions are pinned by SHA, `permissions` default to read, `persist-credentials: false` is set wherever the job doesn't push, and caches written by jobs that run untrusted code aren't restored into jobs that hold tokens. `uvx zizmor --offline .github/workflows/` and `uvx --from actionlint-py actionlint .github/workflows/*.yml` are clean.

## Probing the demos

- Start the Laravel Rust and Laravel Go feature demos with `.agents/demo start laravel-rust laravel-go`; `amp orb service status laravel-rust-demo` and `laravel-go-demo` show the ports. The Laravel PHP demo uses selector `laravel-php` and service `laravel-php-demo`.
- Component methods are `POST /<panel>/<page>` with JSON `{component, method, arguments, state, updated, old}`, which needs the session cookie and the `X-XSRF-TOKEN` header. Run `scripts/probe.sh PORT JSON_OR_@FILE [PAGE]`, where `PAGE` is a path such as `admin/settings` (the default) or `app/dashboard`; it prints the status, time and the start of the body.
- Read the demo pages (`laravel-rust/demo/src/filament/`, `laravel-go/demo/filament/`) for page, form and field names before building payloads. Write large payloads to a file with a short script and send them with `@file`.
- Prove a finding in code with a throwaway test kept outside the repository, such as Go's `go test -overlay` or a scratch copy.
- Avoid `submit` against the demos' data unless the probe needs it, since it changes what the next request fills from.
