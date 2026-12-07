---
name: reviewing-ui-code-style
description: Reviews the internal code style of Filament's shared frontend package (`ui/`) and the demos' Filament frontend files (`resources/js/filament/`, `resources/css/filament/`) since the last check, applies the changes, and keeps `ui/STYLE.md` up to date. Use when asked for a UI, React, TypeScript or CSS code style check in `ui/`.
---

# Reviewing UI code style

Laravel has no TypeScript to follow, so this check keeps `ui/` consistent with itself and readable. `ui/STYLE.md` holds the agreed conventions. `checks.md` beside this file records where the last check stopped.

## Rules

- Only style that Prettier and the demos' `vp check` don't enforce: file organisation and ordering, names of locals and helpers, how hooks and effects are written and cleaned up, error handling, comments and JSDoc, CSS organisation, test layout and naming, and duplicated logic.
- Never change behaviour or public names: props, `core/contract.ts` wire keys, exported components and `fi-` hook classes belong to the `reviewing-rust-go-apis` skill.
- Keep a finding only when it fixes something wrong, such as a stale comment or `ui/AGENTS.md` describing code that does something else, or when one pattern is used in most places and another in a few. Drop taste.
- Code that breaks `ui/STYLE.md` needs no new decision.

## Running a check

1. `git checkout 5.x && git pull --ff-only origin 5.x`.
2. Review `git diff <last>..origin/5.x -- ui ':!ui/docs' rust/demo/resources/{js,css}/filament go/demo/resources/{js,css}/filament` against `ui/STYLE.md`, where `<last>` is the newest row's "Checked up to" in `checks.md`; the short SHA of `origin/5.x` (`git rev-parse --short origin/5.x`) becomes this check's.
3. Apply findings with a clear right answer without asking. Bring Dan only real judgment calls, each with the current code, the proposed code, where it applies and why it reads better.
4. Run the checks in `ui/AGENTS.md`, and `npm ci`, `npm run types:check`, `npm run check` and `npm run build` in both demos. When a change can alter behaviour without a test noticing, such as how a field binds to its form, also try it on a demo in the browser (`.agents/demo start rust go`).
5. Run an oracle loop on the diff: ask a read-only review subagent for behaviour or public name changes, conventions applied inconsistently, and a stale `ui/STYLE.md`. Fix what holds up, note what you reject and why in your report, and repeat until there are no substantive findings.
6. Record new conventions in `ui/STYLE.md`. Add a row to `checks.md` and commit it with the changes. Before pushing, fetch 5.x and rebase, since other threads push there often. Ask Dan before pushing to 5.x, unless he already approved the push.
7. After pushing, find threads still building `ui/` (`find_thread` with `repo:filamentphp/filament`, `archived:false` and recent dates) and tell each with `send_thread_message` what changed, so it can merge and follow it. Say no reply is needed.

Don't subscribe to events or schedule checks. Dan asks for each check.
