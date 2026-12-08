---
name: maintaining-the-specification
description: "Rules for editing Filament's cross-language specification in `specification/`: what belongs in it and how it reads. Use when editing `specification/`, or when deciding whether a Rust, Go or UI decision belongs in it."
---

# Maintaining the specification

`specification/` is Filament's language-neutral contract for PHP, Rust, Go and later implementations. It describes capabilities and the safeguards around them, not any language's API.

## What belongs

Add a decision only when it holds in every implementation and changes what developers or users can rely on.

- Shared Rust/Go behaviour is usually a candidate; their API names are not.
- Leave out API names, routes, request and response shapes, status codes, timings, request ordering, libraries and code layout. Keep the guarantee instead: "outdated responses never win", not how the queue achieves it.
- Developer tooling, such as startup configuration checks, isn't a capability.
- Don't copy or drop something only because PHP has it. Record a deliberate difference from PHP in the README's "Relationship to Filament PHP" tables: Direction for a PHP concept the spec changes, Decision/Reason for a new choice.
- Ignore backwards compatibility.
- Approved later features and undecided ideas go in `future-scope.md`.

## How it reads

- One voice, simple language, not overly prescriptive. Explain the thinking behind a decision briefly.
- Facts people scan through tables and headings, not a history of how something was built.
- Each requirement has one home; link to it instead of repeating it.
- Plain examples (a slug following its title, a repeater totalling its line items) instead of mechanics.

Ask Dan before changing a decision he made, and before pushing.
