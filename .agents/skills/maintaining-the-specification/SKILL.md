---
name: maintaining-the-specification
description: "Maintains Filament Neo's language-neutral specification. Use when editing or reviewing `specification/`, deciding whether a feature or UI decision belongs there, or moving an idea out of future scope."
---

# Maintaining the specification

Write about Filament as a developer designing an application would see it. What choices can they make? What can their users rely on in every implementation? Call the product Filament in the text. Neo is the internal name.

## What belongs

Read `specification/README.md` and the relevant topics first. The main specification describes agreed behavior, even before it ships. Unless the text says otherwise, every implementation must support it. Be clear when the choice belongs to the application instead.

Keep the guarantee that survives a change of framework or language. Developers can inspect whether agents can issue refunds without issuing one. The command they run, its output format and any startup checks belong to the implementation. Leave API names, storage, request mechanics, compatibility and current support to the implementation docs. Classic is the baseline for porting features (see `designing-neo-apis`), not a checklist to copy into the specification.

Keep open questions in `future-scope.md`. When a proposal is accepted into scope, move the decision to its topic. Remove the question or narrow it to what remains undecided.

## Where to put a decision

Search for the behavior as well as the proposed name. If an existing rule already covers the case, leave it alone or sharpen its example. Extend the section that defines the rule. Elsewhere, link to it and explain only what changes in that context. For example, `actions.md` defines confirmation. `agent-interfaces.md` explains when an agent must ask again.

Use the README for principles that apply across topics. Give a new topic its own page when readers would look for it independently. Follow the neighboring pages' layout and add it to the reading guide.

## How it reads

Address the developer as “you”. Name the user, agent or application when they make the choice. Use the terms the surrounding pages use, especially where two decisions sound alike, such as confirming an action and approving a proposal.

Explain a surprising rule through the situation that makes it necessary. “Confirming a $20 refund on one order doesn't confirm a $200 refund or a refund on another order.” Keep the general rule clear enough to apply beyond the example. Use tables for comparisons and catalogues. Let the subject determine the headings rather than giving every feature the same outline.

Read the changed passages alongside the pages that refer to them. Check that shortening the text hasn't lost a default, an exception or a safeguard, or turned an example into a requirement. Check links and heading anchors after moving text.

Ask the user before changing an existing decision, and before pushing.
