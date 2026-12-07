---
name: checking-rust-go-parity
description: Reviews Filament for Rust (`rust/`) and Filament for Go (`go/`), the shared `ui/` frontend and both demos for differences, proposes fixes, and grows the shared conformance cases. Use when asked for a parity check, to compare the Rust and Go packages, or to find drift between them.
---

# Checking Rust/Go parity

Filament for Rust and Filament for Go serve one React frontend (`ui/`), so they must have the same API: the same components, options, validation, status codes, error shapes, state handling, startup checks and JSON props. `checks.md` beside this file records where the last check stopped and the differences accepted on purpose. Any other difference is a finding.

## Rules

- No API differences between Rust and Go. Use the same concepts and terms in both, even where each language's idioms shape the API. Don't copy Filament PHP's names without a good reason.
- Rust, Go and `ui/` are in development, so ignore backwards compatibility.
- `ui/core/contract.ts` is the one source of the props' types (see `ui/AGENTS.md` and `conformance/README.md`). The side that matches the contract and the docs in `rust/docs/`, `go/docs/` and `ui/docs/` is right. When neither does, decide from what the browser needs and say why.
- Don't raise a difference listed under "Accepted differences" in `checks.md` unless its reason no longer holds.

## Running a check

1. `git checkout 5.x && git pull --ff-only origin 5.x`, then install tooling with `.agents/toolchain rust` and `.agents/toolchain go`.
2. List the work since the last check: `git log --reverse <last>..origin/5.x -- rust go ui conformance specification`. Note the newest commit in that range: it becomes the "Checked up to" commit. Check whether it fixed any open finding in `checks.md`. On a first pass, or when asked, review everything instead.
3. Compare the two sides feature by feature, not file by file, including the demos (`rust/demo`, `go/demo`): the same pages, frontend dependencies and theme. Syncing a demo with its Laravel skeleton is the `syncing-rust-go-demo-skeletons` skill's job. Confirm each suspected difference with a temporary case in `conformance/cases/`, which both runners execute (`cargo test --test conformance` in `rust/filament`, `go test -run TestEveryConformanceCasePasses` in `go/filament`). If the fixture lacks what the case needs, add it to both fixtures. If the fix is approved, keep the case and its fixture changes; otherwise delete both. Start the demos with `.agents/demo start rust go` when you need them.
4. Before calling a difference a bug, find the intent behind it. Read commit bodies and `rust/AGENTS.md`, `go/AGENTS.md` and `ui/AGENTS.md`, and the threads that built it: an `Amp-Thread-ID` trailer, or `find_thread` (`repo:filamentphp/filament after:<date of the last checked commit>`) with `read_thread` and `context: "full"`. Prefer Dan's own words. Note threads still building Rust, Go or UI that already own a gap.
5. Propose the findings for Dan to review in one document, linked from `checks.md`, without changing code. For each, give what differs, which side is right and why, and the fix. Pass findings a working thread owns to that thread with `send_thread_message` once Dan agrees, and review its fix when it reports back.
6. Apply only what Dan approves. For each fix the browser can see, add a case under `conformance/cases/` (see `conformance/README.md`) and show that it fails on the code before the fix. Prefer a case to a test in one language, as `rust/AGENTS.md` and `go/AGENTS.md` say; startup checks have no HTTP response, so they stay in each language's own tests. Update the docs with the `writing-rust-docs`, `writing-go-docs` and `writing-ui-docs` skills, and keep `rust/AGENTS.md`, `go/AGENTS.md` and `ui/AGENTS.md` accurate; leave the PHP packages' AGENTS.md files alone.
7. Run the checks below, then an oracle loop on the diff: ask a read-only review subagent for remaining Rust/Go differences, cases that only pass on one side, expectations taken from one language's output, and stale docs or AGENTS.md. Fix what holds up, record what you reject and why in the proposals document, and repeat until there are no substantive findings.
8. Add a row to `checks.md` with the fix commits, or none if Dan approved nothing, update its accepted differences and open findings, and commit it. An accepted difference the browser can see also gets a case with separate `rust` and `go` responses. Ask Dan before pushing to 5.x, unless he already approved the push.

Don't subscribe to events or schedule checks. Dan asks for each check.

## Checks

Put `$HOME/.cargo/bin:/usr/local/go/bin:$HOME/go/bin` on `PATH`. Run the checks that `rust/AGENTS.md`, `go/AGENTS.md` and `ui/AGENTS.md` list, plus these:

- Contract schema, in `conformance/`: `npm ci`, then `npm run schema:check`.
- Rust demo, in `rust/demo`: `DB_CONNECTION=sqlite DATABASE_URL='sqlite://storage/app/database.sqlite?mode=rwc' cargo test`.
- Go demo, in `go/demo`: `DATABASE_URL=sqlite:storage/database.sqlite go test -race ./...`.
