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

Filament can use a richer definition to supply defaults for a simpler one, without making any interface the starting point for all the others. You can override an inferred definition without editing its source, or define an API or agent tool without building a UI at all. A resource's API takes its fields from its records' [attributes](#attributes), which belong to no single interface.

Reusing a definition must preserve access restrictions and each interface's rules for validating, transforming, and mapping input. Hiding a field in a form, for example, doesn't decide who may read it.

## Attributes

An order's total might appear in an edit form, a refund dialog, a table, an import, and an agent tool. Instead of repeating its label, validation rules, and access checks in each place, you can describe it once as an **attribute** of the order.

You define the attributes of one kind of record together, apart from any form, table, resource, or panel. Models, settings, and other data structures can all have them, and the record doesn't need to know where its attributes are defined. Every resource, page, and action working with orders can use the same attributes, including two resources for the same model in different panels.

An attribute holds the facts that stay true wherever the field appears:

| Fact | Example |
| --- | --- |
| Label | “Order total” |
| Validation rules | Must be a non-negative amount |
| Who can view and update it | Only finance staff can change it |
| Options, and the fields they depend on | The cities on offer depend on the selected country |
| Whether callers can sort or search by it | Orders can be sorted by total |
| A description for agents | “The total including tax, in the order's currency” |

Each component still decides how to present the field: its layout, which control it shows, when it updates, and when it's visible. Filament infers what it can, such as a field's type, whether it can be empty, and the options of an enumeration, so an attribute only needs facts that can't be inferred. An attribute with no extra facts is still valid.

Components don't use attributes unless you point them at one. A component built from a field name has only the settings you give it, even when an attribute with that name exists. A component built from an attribute refers to it directly, never through a name, so a misspelled attribute can't quietly lose its validation rules. The component keeps the attribute: anything you set on the component wins, the attribute supplies whatever you didn't set, and Filament infers the rest. Validation rules add up rather than replace each other, so a refund dialog can require a smaller total than the edit form allows.

This includes access. Restrictions on who can view or update an attribute apply to components built from it and to the resource's API and agent tools. A column built from the field name doesn't know about them, so restrictions that must hold everywhere belong in the record's access rules too, as [field access](reading-data.md#field-access-and-representation) describes.

Each implementation decides how you define attributes and refer to them, using a reference its language can check.

### Resource APIs and agent tools

A resource's API and agent tools take their fields from the attributes the resource names for its records, not from its tables, forms, or infolists. Adding a column to a table or a step to a form never changes what API clients rely on. A resource that names no attributes has no derived API, though you can still build one yourself.

By default, the API and agent tools work like the UI. Reads include every attribute the caller can view, and creates and updates accept every attribute the caller can update. The resource's existing access rules decide whether the caller can create or update a record at all. You restrict individual attributes only where you need to, and you can choose a narrower set for any endpoint, such as fewer attributes in a list than in a single record.

Filters that don't correspond to one attribute, such as orders that are overdue, are named filters of the list rather than attributes. Custom actions describe their own input, because a refund reason isn't an attribute of the order.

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
