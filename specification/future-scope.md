# Future scope and open questions

[Specification index](README.md) · **Status: Draft**

## Introduction

These questions mark where the [initial scope](README.md#reading-guide) ends. Each needs a proposal before it becomes part of the specification.

## Ideas still under consideration

- When should one editor be able to reserve a record or field while they work?
- Which changes could Filament safely merge automatically? How should people reconcile changes that can't be resolved [field by field](collaboration.md#live-editing-guarantees)?
- Should the [collaboration center](collaboration.md#collaboration-center) also support channels and direct messages?
- How much project planning, such as dependencies between tasks, belongs alongside the [work inbox](work-and-reviews.md#work-inbox)?
- Should [approvals](work-and-reviews.md#approval-rounds) support multiple stages, voting thresholds, deadlines, or escalation?
- Who gives an agent authority to start work when no user has [delegated a task](agent-interfaces.md#delegated-agent-work)?
- How should relationships work between resources whose records come from different [data sources](panels-and-resources.md#resources)?
- How should [attributes](README.md#attributes) describe formatting, values calculated rather than stored, and fields reached through a relationship? Should a panel be able to change an attribute's label or rules without a separate definition?
- When would you need Filament to apply presentation defaults automatically? So far, ordinary functions cover the examples. You can build a fresh field from the price [attribute](README.md#attributes) each time, give it a £ prefix, and override the placeholder in just the edit form. A [table column and an infolist entry](tables-and-infolists.md#columns-and-entries) can share a price formatter while only the entry lets users copy the price. Revisit this if you need the same default across components that Filament or a [plugin](schemas-and-components.md#plugins) builds for you and their own settings aren't enough. Any such defaults must never leak between applications, concurrent requests, or tests.
- When must one field change another before the server responds? None of the examples so far needs a separate browser hook. A [label can follow the chosen contact method](schemas-and-components.md#state-driven-behavior), and a [custom field](schemas-and-components.md#custom-renderable-components) can treat a grid preset and its column widths as one value. A [server reaction](schemas-and-components.md#reactions) can suggest a work email from a name. The user waits for the suggestion, but submission runs pending reactions first. Revisit this if two fields must agree immediately and one custom field can't reasonably handle both.

- For [multi-factor authentication](panels-and-resources.md#multi-factor-authentication), how can a panel tell which challenge someone passed? Does a remembered sign-in count? When do account or credential changes invalidate that proof?
- How do you supply setup and challenge fields for an authentication method of your own?
- How can the application limit attempts and prevent simultaneous requests from reusing a code or restoring old codes?

---

[Back to the specification index](README.md)
