---
name: syncing-neo-demo-skeletons
description: Brings Laravel Rust and Laravel Go skeleton changes into the Neo demos (`laravel-rust/demo`, `laravel-go/demo`) without undoing their deliberate cuts. Use when asked to check, compare, update or sync those demos with laravel/rust or laravel/go. Does not sync the Laravel PHP demo.
---

# Syncing the Neo demos with their Laravel skeletons

`laravel-rust/demo` follows [laravel/rust](https://github.com/laravel/rust) and `laravel-go/demo` follows [laravel/go](https://github.com/laravel/go). Each demo's `.skeleton` file holds the skeleton commit it was last synced to, so a check only looks at the skeleton's commits since then. `laravel-php/demo` is not managed by this skeleton sync workflow.

## Deliberate cuts

Keep these; bring in only skeleton changes that still apply:

- Routes are only the panels and `/up`: no welcome page, profile, error page, API or channel routes, and no route fallbacks.
- No example commands, events, listeners, jobs, services, CORS or services config.
- Keep Tailwind and `@tailwindcss/node` for the Filament Vite plugin. Don't restore the skeleton's `app.css` or a second Tailwind pipeline. Panels load themes from `resources/css/filament/`.
- SQLite by default, with the SQLite, MySQL and PostgreSQL drivers.
- Filament code lives in `filament/` (`src/filament/` in Laravel Rust). Keep demo-specific instructions when comparing skeleton guidance. Check for `AGENTS.md` changes before applying a range and get explicit approval before editing those files.
- Laravel Go lints and formats with golangci-lint (`tools/go.mod`), not `go vet` and `gofmt`.

## Checking

1. Fetch the current GitHub default branch of `filamentphp/filament` and work from its latest tip. Confirm it contains the requested demos.
2. Run `.agents/skeleton status laravel-rust laravel-go`. It lists each skeleton's commits since `.skeleton` and the files they touch, marking files the demo removed.
3. Read each commit (`git -C "${XDG_CACHE_HOME:-$HOME/.cache}/filament-skeletons/<laravel-rust|laravel-go>" show <commit>`) and decide whether it applies given the cuts above.
4. A change that needs a framework release the demo doesn't have yet waits. Check the released version (crates.io for `laravel-rust`, the `go.laravel.com` tags) before deciding.
5. Propose the changes to the requester as a short list per demo: what applies, what's skipped and why, and what waits. Change nothing until they approve.

## Applying

1. Fetch the target branch again, then run `.agents/skeleton apply laravel-rust|laravel-go [commit]` with no uncommitted changes in the demo. It applies only the skeleton's changes since `.skeleton` with a three-way merge, stages them, skips files the demo removed and lock files, keeps files the skeleton deletes but the demo changed (delete them yourself if the demo should follow; when the skeleton renamed one, move the demo's changes into the new file and delete the old one), and moves `.skeleton` to `commit` (default: the skeleton's latest).
2. If the patch can't apply at all, nothing is applied and `.skeleton` stays put; fix the cause, commit the fix, and run it again.
3. Resolve conflicts by keeping the demo's deliberate changes and taking the rest of the skeleton's change, then `git add` the files. Revert what the proposal rejected with `git restore --staged --worktree <paths>`.
4. When a change has to wait, pass the commit before it to `apply`, so `.skeleton` stays behind it and `status` keeps listing it until it can land. This also holds back every later commit, so apply those by hand if they can't wait. Never move `.skeleton` past a change that wasn't brought in or deliberately rejected.
5. When the skeleton changes `package.json`, `Cargo.toml` or `go.mod`, regenerate the lock file with `npm install`, `cargo update -p <crate>` or `go mod tidy` in the demo.

## Verifying

- Laravel Rust demo: `cargo clippy --all-targets -- -D warnings` and `cargo test` in `laravel-rust/demo`.
- Laravel Go demo: `go tool -modfile=../tools/go.mod golangci-lint run ./...` and `go test -race ./...` in `laravel-go/demo`.
- Frontend changes: `npm run types:check` and `npm run check` in each changed demo.
- Run `.agents/demo restart laravel-rust laravel-go` to build and serve the demos, then check `/admin` in each in the browser. Building separately while serving can blank the page.

Report what changed, what was skipped and what waits, with the skeleton commits each demo is now synced to, and ask before pushing.
