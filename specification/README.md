# Filament specification

**Draft.** The Inertia-based implementations for Laravel PHP, Laravel Rust, and Laravel Go are experimental and unreleased. This document describes what we're building. It doesn't say which features work today or promise compatibility. The Livewire-based Filament 5.x release has its own [documentation](../docs/).

## Introduction

Filament is an application layer for building business software. When you decide which orders a customer can cancel, that decision should hold whether they click a button, use an API, or ask an agent to cancel an order for them.

The interfaces have different jobs. The button might open a dialog explaining what happens to the customer's payment. An API client needs a result it can act on. Both should be able to use the same cancellation action, and you should be able to change the dialog without changing the API.

That's also how to read this specification across languages. We want someone building an application in any of them to be able to make the same choices and rely on the same safeguards. Each implementation chooses the APIs, libraries, storage, and rendering that suit its framework.

## Reading guide

Start with the part of the application you're designing:

| Topic | What it covers |
| --- | --- |
| [Panels and resources](panels-and-resources.md) | Who can use the application, whose records they work with, and how those records relate. |
| [Reading data](reading-data.md) | Access to records and fields, filtering, ordering, grouping, summaries, and detecting stale information. |
| [Actions and saving data](actions.md) | Collecting input, applying business rules, saving changes, and reporting what happened. |
| [Schemas and components](schemas-and-components.md) | Composing an interface, reacting to changes, and adding your own components. |
| [Forms](forms.md) | Field types, editing and validating input, and saving records and their relationships. |
| [Tables and infolists](tables-and-infolists.md) | Browsing records, presenting details, and working directly in a table. |
| [Widgets](widgets.md) | Reusable stats, charts, tables, and custom content. |
| [Pages and navigation](pages-and-navigation.md) | Resource pages, custom pages, and how users reach them. |
| [Notifications](notifications.md) | Immediate feedback and messages users can return to. |
| [Collaboration](collaboration.md) | Live editing, presence, discussions, history, and recovery. |
| [Work and reviews](work-and-reviews.md) | Assignments, review queues, proposals, and approvals. |
| [Agent interfaces](agent-interfaces.md) | What agents can see and do, delegated work, and interactive conversations. |

Unless a topic says otherwise, the specification requires every implementation to support the features described here, including the component catalogues. An application chooses what to enable in each panel and what to expose through each interface. [Future scope](future-scope.md) lists ideas still under discussion.

## Definition reuse and inference

A form tells us quite a lot about the input an action expects. Starting with an API description and trying to reconstruct the form is harder. There's little in a list of address fields to tell us that selecting a country should change the cities on offer.

Filament can use a richer definition to supply defaults for a simpler one, without making any interface the starting point for all the others. You can override an inferred definition without editing its source, or define an API or agent tool without building a UI at all.

Reusing a definition must preserve access restrictions and each interface's rules for validating, transforming, and mapping input. Hiding a field in a form, for example, doesn't decide who may read it.

## Dynamic configuration

You might let a manager assign several people to a job while everyone else can pick just one. Even a setting like whether a field accepts multiple values should be able to depend on who's using it.

This applies throughout Filament. Component settings without side effects can vary with the same context: the current caller, any current form state, and relevant details such as the record in a table row. A component's identity and the location of its state may need to stay fixed because other components rely on them.

Until submission, form state is unvalidated user input. It can help a [component look up options](schemas-and-components.md#component-server-calls), but it can't establish the caller's permissions or replace validation and application rules.

## Inspecting application definitions

If a refund action that used to be available only in the panel is now available to agents, you should be able to spot the change and see whether the agent needs confirmation, without reading the application's source code or issuing a refund.

Developers can inspect and compare:

- A panel's resources, relationships, pages, reads, and actions, including which interfaces expose each read and action.
- How access, validation, confirmation, approval, concurrent editing, and [safe retries](actions.md#retries-and-unknown-outcomes) differ between interfaces.
- Which writes trigger live updates or appear in [record history](collaboration.md#record-history-and-recovery). Observing a write doesn't mean Filament can prevent it.
- Which settings are dynamic and how they resolve in a given context, including the relevant form state.

Inspection never runs an action or grants access to its data. It also needs to distinguish “no restriction” from “Filament can't tell.” For example, Filament can identify where an application hands a refund to a custom service without knowing what changed inside that service.

## UI accessibility

Every interactive component must work with a keyboard. Assistive technology must be able to identify controls, their state, and validation errors. Never rely on color alone to convey meaning.

Keep focus usable as content changes and dialogs open or close. When a submission fails, move focus to the first field with an error that can receive focus. If none can, make the [errors on the form](forms.md#submission) accessible without relying on a field to announce them.

## Localization

Applications can translate Filament's built-in text, supply their own translations, and choose how to format numbers, money, dates, and times for a locale. Layouts must work in right-to-left languages. Translating the interface is separate from translating content stored in the application's records.

## Testing applications

You can test pages, forms, tables, and actions with each language's usual test runner, without knowing how Filament encodes requests. A test can open an order's edit page as a member of one organization, change the delivery date, save, and check both the validation errors and the saved order.

Tests go through the same boundary as a browser, API client, or agent, so access checks, tenancy, validation, and application rules still apply. A test can't do anything the user it acts as couldn't do.
