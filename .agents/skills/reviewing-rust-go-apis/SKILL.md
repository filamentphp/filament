---
name: reviewing-rust-go-apis
description: Reviews the public API names and shapes of Filament for Rust (`rust/`), Filament for Go (`go/`), the shared `ui/` package and its wire contract since the last check, proposes changes, and applies the ones Dan approves. Use when asked for an API review, a naming check, to propose names or API shapes, or to check the Rust, Go or UI work since the last API check.
---

# Reviewing Rust, Go and UI APIs

This check keeps the public API of `rust/filament`, `go/filament` and `ui/` (`core/contract.ts` and the exports of `react/`) consistent, idiomatic in each language, and named for what each thing does. `checks.md` beside this file records where the last check stopped and the decisions taken on purpose.

## Rules

- Public names and shapes only: types, traits, interfaces, methods, constructors, callbacks, wire keys, props and exported React components. Internal style belongs to the `reviewing-rust-code-style`, `reviewing-go-code-style` and `reviewing-ui-code-style` skills. Behaviour that differs between Rust and Go belongs to the `checking-rust-go-parity` skill; a concept with two names, one per language, belongs here.
- Rust, Go and `ui/` are in development, so ignore backwards compatibility: rename and remove, with no deprecations, aliases or upgrade notes.
- Don't copy Filament PHP's names or concepts without a good reason. Matching PHP is no reason to rename or to keep a name. The `fi-` hook classes are the exception: they are a theming contract shared with PHP.
- Every name needs a reason that someone who has never used PHP would accept, and one concept gets one word in Rust, Go, the wire and the docs, even where each language's idioms shape the API differently.
- Each language follows its own idioms: the Rust API Guidelines, Effective Go, and laravel-rust's and laravel-go's own APIs. Read their sources (`~/.cargo/registry/src/*/laravel-rust-*`, `$(go env GOMODCACHE)/go.laravel.com@*`) to settle a question, and check what the pinned toolchain allows before ruling an idiom out, as Go's generic methods showed.
- Don't raise a decision listed in `checks.md`, or under "Accepted differences" in the `checking-rust-go-parity` skill's `checks.md`, unless its reason no longer holds.

## Running a check

1. `git checkout 5.x && git pull --ff-only origin 5.x`, then install tooling with `.agents/toolchain rust` and `.agents/toolchain go`.
2. List the work since the last check: `git log --stat <last>..origin/5.x -- rust go ui conformance`, where `<last>` is the newest row's "Checked up to" in `checks.md`. The short SHA of `origin/5.x` becomes this check's. Read the public API that changed in the code, `rust/docs`, `go/docs` and `ui/docs`, and re-read what's around it for anything the change made inconsistent. On a first pass, or when asked, review everything instead.
3. Before proposing a change, find the intent: read commit bodies, the AGENTS.md files, and the threads that built it (an `Amp-Thread-ID` trailer, or `find_thread` with `repo:filamentphp/filament` and dates after the last check, then `read_thread` with `context: "full"`). Prefer Dan's own words. Note threads still building an area, and don't propose renames of settings they're changing now.
4. Propose the changes in one document artifact, linked from this check's row in `checks.md` (step 7), without changing code. For each, give the current name or pattern, the proposed one, where it applies in Rust, Go, `ui/` and the docs, and why. Add a "Kept, after checking" list for names you considered and kept. Approve or reject happens by number.
5. Apply only what Dan approves, after fetching 5.x again, since other threads push often. Change the code, both demos (including `resources/js/filament/`), the tests, the conformance cases, `rust/docs`, `go/docs` and `ui/docs` (with the `writing-rust-docs`, `writing-go-docs` and `writing-ui-docs` skills), and `rust/AGENTS.md`, `go/AGENTS.md` and `ui/AGENTS.md`; leave the PHP packages' AGENTS.md files alone. Add a test only for a behaviour change, such as an API that now decodes or validates something.
6. Run the checks below, and try both demos in a browser (`.agents/demo start rust go`): load the settings page, change a live field and save. Then run an oracle loop on the diff: ask a read-only review subagent for leftover old names (in code, doc comments, docs, AGENTS.md, demos and tests), a wire key renamed on one side only, doc comments whose wording no longer fits, and new names that clash or break an idiom. Fix what holds up, record what you reject and why in the proposals document, and repeat until there are no substantive findings.
7. Add a row to `checks.md` with the fix commits, or none if Dan approved nothing, add the decisions to its lists, and commit it with the changes. Before pushing, fetch 5.x and rebase. Ask Dan before pushing to 5.x, unless he already approved the push.
8. After pushing, tell every thread still building Rust, Go or UI (`find_thread` with `repo:filamentphp/filament` and `archived:false`) which names changed, old to new, so it can rebase. Say no reply is needed.

Don't subscribe to events or schedule checks. Dan asks for each check.

## Checks

Put `$HOME/.cargo/bin:/usr/local/go/bin:$HOME/go/bin` on `PATH`. Run the checks that `rust/AGENTS.md`, `go/AGENTS.md` and `ui/AGENTS.md` list, plus these:

- Contract schema, in `conformance/`: `npm ci`, then `npm run schema:check`. After a wire key changes, regenerate it with `npm run schema` and commit `contract.schema.json`, as `ui/AGENTS.md` says.
- Rust demo, in `rust/demo`: `DB_CONNECTION=sqlite DATABASE_URL='sqlite://storage/app/database.sqlite?mode=rwc' cargo test`. Without `DATABASE_URL`, every test fails before it runs.
- Go demo, in `go/demo`: `DATABASE_URL=sqlite:storage/database.sqlite go test -race ./...`.
- Demo frontends, in each demo: `npm ci` (or `npm run postinstall`, which copies the current `ui/` into `node_modules`), then `npm run types:check` and `npm run check`. Without the copy, the type check reads the old `ui/`.
