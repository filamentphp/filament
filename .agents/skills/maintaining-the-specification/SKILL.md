---
name: maintaining-the-specification
description: "Maintains Filament Neo's framework- and language-neutral specification in `specification/`: what belongs in it and how it reads. Use when editing `specification/`, or deciding whether a Neo implementation or UI decision belongs in it."
---

# Maintaining the specification

`specification/` is Neo's framework- and language-neutral contract for Laravel PHP, Laravel Rust, Laravel Go and later implementations. It describes intended capabilities and safeguards, not any implementation's API or current completeness. Neo is unreleased and experimental, with no compatibility guarantees. Classic is the separate Livewire implementation in `packages/`; Neo's Laravel PHP implementation in `laravel-php/` is foundation-only.

## What belongs

Add a decision only when it holds in every implementation and changes what developers or users can rely on.

- Shared Laravel Rust and Laravel Go behaviour is usually a candidate; their API names are not.
- Leave out API names, routes, request and response shapes, status codes, timings, request ordering, libraries and code layout. Keep the guarantee instead: "outdated responses never win", not how the queue achieves it.
- Developer tooling, such as startup configuration checks, isn't a capability.
- Don't copy or drop something only because Classic has it. Record a deliberate difference from Classic in the README's "Relationship to Classic" tables: Direction for a Classic concept the spec changes, Decision/Reason for a new choice.
- Ignore backwards compatibility.
- Approved later features and undecided ideas go in `future-scope.md`.

## How it reads

- One voice, simple language, not overly prescriptive. Explain the thinking behind a decision briefly.
- Facts people scan through tables and headings, not a history of how something was built.
- Each requirement has one home; link to it instead of repeating it.
- Plain examples (a slug following its title, a repeater totalling its line items) instead of mechanics.

Ask Dan before changing a decision he made, and before pushing.
