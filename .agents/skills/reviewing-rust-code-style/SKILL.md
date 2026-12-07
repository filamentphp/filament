---
name: reviewing-rust-code-style
description: Reviews the internal code style of Filament for Rust (`rust/filament`, `rust/demo`) against Laravel Rust's own source since the last check, applies the changes, and keeps `rust/STYLE.md` up to date. Use when asked for a Rust code style check, to align Rust style with Laravel Rust's, or to check whether Laravel Rust's internal style changed since last time.
---

# Reviewing Rust code style

This check keeps the internal style of `rust/` close to Laravel Rust's (https://github.com/laravel/rust-framework) where theirs is objectively more readable than ours. `rust/STYLE.md` holds the agreed conventions. `checks.md` beside this file records where the last check stopped in Filament and in Laravel Rust, and the Laravel choices rejected on purpose.

## Rules

- Only style that `cargo fmt` and clippy don't enforce: module and file layout, ordering within a file, imports, error handling and error message wording, early returns, names of locals and helpers, comments and rustdoc, test layout and shared test helpers, and the use of iterators, closures and standard-library helpers.
- Never change behaviour or public API. Public names and shapes belong to the `reviewing-rust-go-apis` skill, and differences from Go to the `checking-rust-go-parity` skill.
- Follow Laravel Rust only where it is objectively more readable. Don't copy Filament PHP's style without a good reason. Rust is in development, so ignore backwards compatibility.
- Code that breaks `rust/STYLE.md` needs no new decision. Don't raise a choice listed under "Rejected Laravel choices" in `checks.md` unless Laravel's reasons change.

## Running a check

1. `git checkout 5.x && git pull --ff-only origin 5.x`, then `.agents/toolchain rust`.
2. Clone Laravel Rust under `/tmp`. Read `git log <laravel>..HEAD`, where `<laravel>` is the newest row's "Laravel Rust checked up to" in `checks.md`, and the diffs of commits that change style, such as cleanup, readability, tidy or simplify passes. Its style commits cite a private `STYLE.md`, so infer its rules from the diffs. Note each rule they add or reverse, with the commit. The short SHA of its HEAD becomes this check's "Laravel Rust checked up to".
3. Review `git diff <filament>..origin/5.x -- rust ':!rust/docs'` against `rust/STYLE.md` and any new Laravel rule, where `<filament>` is the newest row's "Filament checked up to". The short SHA of `origin/5.x` (`git rev-parse --short origin/5.x`) becomes this check's "Filament checked up to".
4. Keep a finding only when Laravel Rust does it consistently (cite the file and line or commit), it fixes something wrong such as a stale doc comment, or it makes our own code consistent with itself. Drop taste.
5. Apply findings with a clear right answer without asking. Bring Dan only real judgment calls, such as adopting a new Laravel rule, each with the current code, the proposed code, the Laravel example, where it applies and why it reads better.
6. Run the checks in `rust/AGENTS.md`, plus the demo's tests on SQLite: `DB_CONNECTION=sqlite DATABASE_URL='sqlite://storage/app/database.sqlite?mode=rwc' cargo test` in `rust/demo`. Then run an oracle loop on the diff: ask a read-only review subagent for behaviour or public API changes, conventions applied inconsistently, Laravel rules misread, and a stale `rust/STYLE.md`. Fix what holds up, note what you reject and why in your report, and repeat until there are no substantive findings.
7. Record new conventions in `rust/STYLE.md`. Add a row to `checks.md` and commit it with the changes. Before pushing, fetch 5.x and rebase, since other threads push there often. Ask Dan before pushing to 5.x, unless he already approved the push.
8. After pushing, find threads still building Rust (`find_thread` with `repo:filamentphp/filament`, `archived:false` and recent dates) and tell each with `send_thread_message` which conventions changed and which code moved, so it can merge and follow them. Say no reply is needed.

Don't subscribe to events or schedule checks. Dan asks for each check.
