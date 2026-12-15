---
name: maintaining-the-specification
description: "Maintains Filament Neo's framework- and language-neutral specification in `specification/`: what belongs in it and how it reads. Use when editing `specification/`, or deciding whether a Neo implementation or UI decision belongs in it."
---

# Maintaining the specification

`specification/` is Neo's framework- and language-neutral contract for Laravel PHP, Laravel Rust, Laravel Go and later implementations. It describes intended capabilities and safeguards, not any implementation's API or current completeness. Neo is unreleased and experimental, with no compatibility guarantees. Classic is the separate Livewire implementation in `packages/`.

## What belongs

Add a decision when it changes what developers or users should be able to rely on across implementations. A capability can be agreed before all implementations ship it.

- Shared Laravel PHP, Laravel Rust and Laravel Go behaviour is usually a candidate; their API names are not.
- Leave out API names, routes, request and response shapes, status codes, timings, request ordering, libraries and code layout. Keep the guarantee instead: "outdated responses never win", not how the queue achieves it.
- Developer tooling, such as startup configuration checks, isn't a capability.
- Don't copy Classic's capabilities into the specification only because Classic has them. Implementations still provide them by default (see `designing-neo-apis`). Use the README's “Shared concepts” tables for a concept's role or a design decision and its reason.
- Ignore backwards compatibility.
- Approved later features and undecided ideas go in `future-scope.md`.

## How it reads

- One voice, simple language, not overly prescriptive. Explain the thinking behind a decision briefly.
- Facts people scan through tables and headings, not a history of how something was built.
- Each requirement has one home; link to it instead of repeating it.
- Plain examples (a slug following its title, a repeater totalling its line items) instead of mechanics.

Ask the user before changing an existing decision, and before pushing.
