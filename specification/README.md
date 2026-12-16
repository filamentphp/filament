# Filament specification

## Introduction

**Status: Draft.** This specification describes the intended shared capabilities of Filament implementations across frameworks and languages. It is not a feature-completeness claim for the current Laravel PHP, Laravel Rust, Laravel Go, or any other implementation. The current Inertia-based implementations are unreleased and experimental, with no compatibility guarantees.

Filament is an application layer for building business software. Its UI, APIs, and agents use the same underlying application capabilities.

This specification describes the concepts and behavior shared by Filament implementations, including Laravel PHP, Laravel Rust, Laravel Go, and future frameworks and languages. It is a conceptual contract, not a common backend API or serialized format.

This specification covers the Inertia-based implementations in `laravel-php/`, `laravel-rust/`, and `laravel-go/`. The Livewire-based implementation is in `packages/` and has its own documentation in `docs/` and `packages/*/docs/`.

Its location on the Filament repository's 5.x branch does not make this a specification for the Livewire-based Filament 5.x release.

## Reading guide

Start here for the shared principles, then follow the topics in the order below or jump to the area you need. Each document links back to this index and to related concepts. A requirement has one home; cross-links connect the topics rather than repeat their definitions.

| Topic | What you will find |
| --- | --- |
| [Panels and resources](panels-and-resources.md) | Application organization, record ownership, access, tenancy, nesting, and relationships. |
| [Actions and saving data](actions.md) | Inputs, validation, execution, outcomes, persistence customization, bulk actions, and ongoing work. |
| [Reading data](reading-data.md) | Record and field access, lists, filters, sorting, grouping, summaries, and stale-context protection. |
| [Schemas and components](schemas-and-components.md) | UI composition, forms, tables, infolists, widgets, component catalogues, and plugins. |
| [Pages and navigation](pages-and-navigation.md) | Resource pages, custom pages, page composition, and navigation. |
| [Notifications](notifications.md) | Shared content, transient and stored notifications, access, and delivery. |
| [Collaboration](collaboration.md) | Live editing, history and recovery, presence, discussions, and the collaboration center. |
| [Work and reviews](work-and-reviews.md) | The work inbox, assignments, review queues, stored proposals, and approval rounds. |
| [Agent interfaces](agent-interfaces.md) | Agent authority, delegation, confirmation, and UI within conversations. |
| [Future scope and open questions](future-scope.md) | Ideas outside the initial scope and implementation-owned API design. |

### How the concepts fit together

- [Panels](panels-and-resources.md#panels) organize capabilities; [resources](panels-and-resources.md#resources) describe records within them.
- [Reads](reading-data.md) retrieve data; [actions](actions.md) describe what callers can do. Their shared safeguards apply across configured interfaces.
- [Schemas](schemas-and-components.md#schemas) compose UI on [pages](pages-and-navigation.md) and in other supported contexts.
- [Agent interfaces](agent-interfaces.md) use the same permitted reads and actions and can render application-controlled UI.

The principles below apply across the topic documents. The [future-scope document](future-scope.md) is separate from the initial requirements.

## Core constructs and component coverage

**Every Filament implementation covered by this specification must provide these core building blocks.** Familiar UI concepts are part of Filament, even when each implementation builds them differently.

- Schemas, forms, tables, and infolists.
- Widgets.
- Resource pages and custom pages.
- Transient notifications, including flash notifications, and stored notifications, including database notifications.

The agreed component catalogues appear in [Schemas and components](schemas-and-components.md). Inclusion of a construct does not require feature parity with the Livewire-based implementation. Remaining open decisions and deferred ideas are tracked in [Future scope and open questions](future-scope.md).

Throughout this specification, a required capability must be available to applications; it need not be enabled in every panel or exposed through every interface. Explicitly optional and deferred capabilities are identified separately.

Each implementation chooses its libraries, APIs, rendering, storage, and internal design. The catalogues describe recognizable capabilities, not matching classes or methods. The important common ground is what developers and users can do, and which safeguards hold across interfaces.

## Definition reuse and inference

**A richer definition can supply defaults for a simpler one.** For example, a UI form may supply information for an API or agent interface. A form captures layout and interaction choices that an API data shape cannot recreate, so developers should not have to start with the reduced shape and rebuild that intention.

- Reuse should avoid duplicate declarations while preserving differences between reads, actions, and interfaces.
- Every interface remains independently customizable, whether its behavior is defined directly or inferred from another definition. Customizing an interface must not require changing the definition it inherits from.
- Explicit definitions remain possible without a UI.
- Inference must preserve access restrictions and input validation, transformation, and mapping boundaries. Presentation choices alone do not establish authorization.

The specification supports reuse from richer definitions without requiring a fixed inheritance direction between interfaces. Which information is inferred, from which definitions, and by what mechanism is owned by each implementation.

## Dynamic configuration

Filament supports configuration whose values depend on current state or context, rather than only fixed values. This is a shared capability across implementations, not just a feature of form fields. It lets applications adapt their behavior and presentation without rebuilding the surrounding definitions.

Dynamic values share one context, which includes the current caller and any current form state, rather than each component defining its own. Where relevant it adds more, such as the record a table row shows. Any component setting without side effects should be able to be dynamic, even choices such as whether a field accepts several values, which may differ between users. An implementation may keep fixed what identifies a component and where its value is kept, because other parts of the application rely on them. Each implementation decides how dynamic values are expressed, what else the context contains, and when values are recalculated. The specification does not prescribe a callback API.

Dynamic configuration does not replace authorization, validation, or application rules. Form state used before submission, including by [component server calls](schemas-and-components.md#component-server-calls), comes from the user and has not been validated, so it never proves access; access decisions use the caller.

## Inspecting application definitions

**Developers can inspect and compare what an application declares in Filament without reading its source code.** For example, they can tell when a refund action previously available only in the UI becomes available to agents and whether it requires confirmation there.

| Area | What developers can inspect |
| --- | --- |
| Structure | A panel's resources, relationships, pages, reads, and actions, including which interfaces expose each read and action. |
| Safeguards | Declared access restrictions, validation, confirmation, approval requirements, concurrent-edit protection, and [safe retries](actions.md#retries-and-unknown-outcomes), including differences between interfaces. |
| Collaboration | Which writes trigger live updates or appear in [record history](collaboration.md#record-history-and-recovery). Observing a write does not imply that Filament can prevent it. |
| [Dynamic configuration](#dynamic-configuration) | Which settings depend on context and how they resolve for a given context, including any relevant form state. |
| Custom behavior | Where application code supplies behavior that Filament cannot describe, such as a refund handled by an external service. |

Inspection distinguishes unknown behavior from an absent restriction. It does not execute actions or grant access to their data. Comparing definitions can reveal changes in configuration, but cannot establish what changed inside arbitrary application code.

## UI accessibility

Filament's UI must be usable with a keyboard and assistive technology:

| Area | Requirement |
| --- | --- |
| Keyboard interaction | Interactive components can be operated using a keyboard. |
| Assistive technology | Controls, their state, and validation errors can be identified through assistive technology. |
| Focus | Focus remains usable when dialogs open or close and when dynamic content changes. After a submission fails with field errors, focus moves to the first field with an error. |
| Meaning | Meaning is communicated through more than color alone. |

## Localization

| Area | Requirement |
| --- | --- |
| Translation | Built-in UI text can be translated, and applications can supply their own translations. |
| Formatting | Numbers, money, dates, and times support configurable locale-aware presentation. |
| Text direction | UI layouts support right-to-left languages. |

This covers the interface and its formatting, not a system for translating stored business content.

## Shared concepts

Filament's Livewire-based and Inertia-based implementations share familiar concepts, with APIs and rendering suited to their underlying frameworks. This specification defines how those concepts apply to the Inertia-based implementations it covers.

| Concept | Role in this specification |
| --- | --- |
| Panels | Organize capabilities across the browser UI and other interfaces. |
| Resources backed by models | Provide straightforward model integration and allow other persistence layers. |
| Actions | Provide schema placement and UI configuration. Support shared application behavior without requiring it for UI-only actions. |
| Custom persistence in actions and pages | Allow flexible persistence, with a shared home for behavior needed by all interfaces. |
| Model-aware forms, tables, and infolists | Support model integration and independent use. |
| [UI schemas](schemas-and-components.md#schemas) | Own component composition and immediate layout, without taking over form state, execution or persistence. |
| Validation configured on UI fields | Attach validation to the component, including support for frontend feedback. API and agent inputs may use different representations and rules. |
| Pages and server-configured UI | Compose UI through schemas. Reads and actions own behavior shared with other interfaces; pages establish their destination, access, and context. |
| Nested resources | Require parent-record context across interfaces, independently of relation managers or related pages. |
| Framework-specific features | Assess the user-facing need separately from the implementation mechanism. A feature's presence in one implementation does not determine its inclusion in another. |

The specification also defines these design choices:

| Decision | Reason |
| --- | --- |
| Alternative persistence layers | Familiar model integration should be convenient without tying resources to one ORM. |
| Typed action inputs | Different interfaces need a common execution contract without having to collect data in the same shape. |
| Partial success for single-record and multi-step actions | One action can complete useful work before another step fails. Its result should describe what happened. |
| [Per-record bulk outcomes](actions.md#partial-success) | A summary alone cannot tell callers which records still need attention or whether retrying could repeat completed work. |
| [Container reactions](schemas-and-components.md#state-driven-behavior) after their fields | A container reacts after the fields inside it, rather than before, so it sees their results, such as a repeater totalling its line items. |

These choices describe the intended behavior, not the current completion status of any implementation.
