---
name: syncing-rust-go-demo-skeletons
description: Brings Laravel Rust and Laravel Go skeleton changes into the Rust and Go demos (`rust/demo`, `go/demo`) without undoing their deliberate cuts. Use when asked to check, compare, update or sync the demos with the latest laravel/rust or laravel/go skeleton.
---

# Syncing the demos with their Laravel skeletons

`rust/demo` follows [laravel/rust](https://github.com/laravel/rust) and `go/demo` follows [laravel/go](https://github.com/laravel/go). Each demo's `.skeleton` file holds the skeleton commit it was last synced to, so a check only looks at the skeleton's commits since then.

## Deliberate cuts

Keep these; bring in only skeleton changes that still apply:

- Routes are only the panels and `/up`: no welcome page, profile, error page, API or channel routes, and no route fallbacks.
- No example commands, events, listeners, jobs, services, CORS or services config.
- No Tailwind or `app.css`; panels load their themes from `resources/css/filament/`.
- SQLite by default, with the SQLite, MySQL and PostgreSQL drivers.
- Filament code lives in `filament/` (`src/filament/` in Rust), and the demo's README and AGENTS.md describe the demo.
- Go lints and formats with golangci-lint (`tools/go.mod`), not `go vet` and `gofmt`.

## Checking

1. Run `git fetch origin 5.x` and work on an up-to-date 5.x, since other threads push there.
2. Run `.agents/skeleton status rust go`. It lists each skeleton's commits since `.skeleton` and the files they touch, marking files the demo removed.
3. Read each commit (`git -C "${XDG_CACHE_HOME:-$HOME/.cache}/filament-skeletons/<rust|go>" show <commit>`) and decide whether it applies given the cuts above.
4. A change that needs a framework release the demo doesn't have yet waits. Check the released version (crates.io for `laravel-rust`, the `go.laravel.com` tags) before deciding.
5. Propose the changes to the requester as a short list per demo: what applies, what's skipped and why, and what waits. Change nothing until they approve.

## Applying

1. Fetch 5.x again, then run `.agents/skeleton apply rust|go [commit]` with no uncommitted changes in the demo. It applies only the skeleton's changes since `.skeleton` with a three-way merge, stages them, skips files the demo removed and lock files, keeps files the skeleton deletes but the demo changed (delete them yourself if the demo should follow; when the skeleton renamed one, move the demo's changes into the new file and delete the old one), and moves `.skeleton` to `commit` (default: the skeleton's latest).
2. If the patch can't apply at all, nothing is applied and `.skeleton` stays put; fix the cause, commit the fix, and run it again.
3. Resolve conflicts by keeping the demo's deliberate changes and taking the rest of the skeleton's change, then `git add` the files. Revert what the proposal rejected with `git restore --staged --worktree <paths>`.
4. When a change has to wait, pass the commit before it to `apply`, so `.skeleton` stays behind it and `status` keeps listing it until it can land. This also holds back every later commit, so apply those by hand if they can't wait. Never move `.skeleton` past a change that wasn't brought in or deliberately rejected.
5. When the skeleton changes `package.json`, `Cargo.toml` or `go.mod`, regenerate the lock file with `npm install`, `cargo update -p <crate>` or `go mod tidy` in the demo.

## Verifying

- Rust demo: `cargo clippy --all-targets -- -D warnings` and `cargo test` in `rust/demo`.
- Go demo: `go tool -modfile=../tools/go.mod golangci-lint run ./...` and `go test -race ./...` in `go/demo`.
- Frontend changes: `npm run types:check`, `npm run check` and `npm run build` in each changed demo.
- Start or restart the demos with `.agents/demo start rust go` (or `restart`) and check `/admin` in each in the browser.
- Keep `rust/AGENTS.md`, `go/AGENTS.md` and `ui/AGENTS.md` accurate when a sync changes what they describe.

Report what changed, what was skipped and what waits, with the skeleton commits each demo is now synced to, and ask before pushing to 5.x.
