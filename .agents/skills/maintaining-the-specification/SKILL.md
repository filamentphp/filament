---
name: maintaining-the-specification
description: Reviews Rust, Go and shared UI work on 5.x since the last check, finds the decisions behind it, and proposes and applies changes to Filament's cross-language specification in specification/. Use when Dan asks for a specification check, or when editing specification/ or deciding whether a decision belongs in it.
---

# Maintaining the Filament Specification

`specification/` on `5.x` holds Filament's conceptual, language-neutral contract for PHP, Rust, Go and later implementations. It describes capabilities and the safeguards around them. It does not describe any language's API, wire format, transport or current completeness. `checks.md` beside this file records where the last check stopped.

## What belongs in the spec

Add a decision only when it would hold in every implementation and changes what developers or users can rely on.

- Behavior Rust and Go share is usually a candidate; their API names are not.
- Leave out API names, routes, request and response shapes, status codes, timings, scheduling, request ordering, libraries, code layout and other implementation detail. For example, the spec leaves pagination modes and how filters interact, beyond compounding, to implementations.
- Don't copy PHP names or concepts without a reason, and don't keep or drop something only because PHP has it. Record deliberate differences in the README's "Relationship to Filament PHP" section: the Direction table for a PHP concept the spec changes, and the Decision/Reason table for a new deliberate choice.
- Developer tooling, such as startup configuration checks, is not a capability. Leave it out.
- Rust and Go are in development, so ignore backwards compatibility.
- Don't reopen a decision listed in `checks.md` unless its reason no longer holds.

Other checks own the rest of the Rust, Go and UI work: `checking-rust-go-parity` for behaviour that differs between Rust and Go, `reviewing-rust-go-apis` for names and API shapes, the `reviewing-*-code-style` skills for internal style, and the `writing-*-docs` skills for each implementation's docs. A spec check reads their results for intent but doesn't redo them.

## How it reads

The spec is written for people, as shaped by Dan in its original thread (T-455db2da-13b1-41b6-aa93-962507c871b2):

- One cohesive voice, simple language, not overly prescriptive. Explain the thinking behind a decision, briefly.
- A "specification of facts" that people scan through tables and headings, not a transcript of discussions or an account of how something was built.
- Each requirement has one home. Link to it from elsewhere instead of repeating it.
- Use plain examples (a slug following its title, a repeater totalling its line items) instead of mechanics.
- Approved later features and undecided ideas belong in `future-scope.md`, not the main requirements.

For a single edit outside a check, follow these rules, run the oracle loop (step 6) and ask before pushing. Don't touch `checks.md`, unless the edit applies recommendations from an earlier check: then add a row with the same "Checked up to" and say so.

## Running a check

1. `git checkout 5.x && git pull --ff-only origin 5.x`, then read every file in `specification/` and `checks.md`.
2. List the work since the last check: `git log --reverse <last>..origin/5.x -- rust go ui conformance`. Note the newest commit in that range: it becomes the "Checked up to" commit. Skip format-and-build, dependency-bump and skill-only commits. Also check whether the work resolves an open item in `checks.md`.
3. Find the intent behind each change. Read commit bodies and `rust/AGENTS.md`, `go/AGENTS.md` and `ui/AGENTS.md`. Find the threads that built it with `find_thread` (`repo:filamentphp/filament after:<date of the last checked commit>`), or an `Amp-Thread-ID` trailer when a commit has one. Read them with `read_thread` and `context: "full"`, asking for decisions, who made them and why. Prefer Dan's own words.
4. Find threads still building Rust, Go or UI (`find_thread` with `archived:false` and recent dates). Note which of them already own any gap between the spec and the build. A decision still being built can go in the spec, as long as the thread building it is told.
5. Propose changes for Dan to review in one document artifact, linked from `checks.md`, without editing the spec. For each, give the change in a sentence or two, the file and section, why, and a link to where it was decided. Also list where the spec and the build disagree, with the thread that owns each gap, and what you left out as implementation-owned.
6. Apply only what Dan approves. Run an oracle loop on the diff: ask a read-only review subagent for contradictions, duplicated requirements, implementation detail, claims too strong for any language, lost safeguards, voice and broken anchors. Fix what holds up, record what you reject and why in the proposals document, and repeat until there are no substantive findings. Backtrack on earlier choices if you come to disagree with them, and say so.
7. Commit only the `specification/` changes, then fetch 5.x and rebase them, since other threads push often. Then add the `checks.md` row with their SHAs as its own commit, and update its decisions and open items. If Dan approved nothing, still add the row, with no spec commits. Ask Dan before pushing both to `5.x`, unless he already approved the push. If 5.x moves before the push, rebase again and update the SHAs in the row.
8. Tell the threads from step 4 what changed with `send_thread_message`, so they can merge it and keep it in mind. Say no reply is needed.

Don't subscribe to events or schedule checks. Dan asks for each check.
