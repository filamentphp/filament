# Schemas and components

[Specification index](README.md) · **Status: Draft**

## Introduction

Schemas compose Filament's UI. This document covers their composition, extensibility, and the shared catalogues for forms, tables, infolists, and widgets.

## Schemas

A **schema** composes the UI from layout components, editable fields, read-only entries, tables, and action controls. These components can appear together. Shared application behavior remains in [reads](reading-data.md) and [actions](actions.md).

A schema configures the layout of its immediate components, including responsive columns, without introducing a form-state, binding, execution or persistence boundary. Nested schemas configure their layout independently. A repeated item's schema arranges the components inside that item, not the list of items.

A table retains its own configuration and behavior when used as a schema component. An action's UI representation participates in schema composition without making its shared execution depend on a schema.

Forms and infolists are uses of this composition system, rather than incompatible systems with separate sets of permitted components. For example, one schema may combine delivery-address fields, a read-only payment summary, and a refund action.

Appearing in a schema does not mean a component contributes input to a form submission.

### Custom renderable components

**The built-in component catalogue is a baseline, not a closed set.** Applications can create custom form fields, schema and layout components, table columns, infolist entries, widgets, and other renderable UI components.

Custom components can be composed alongside built-in components in the appropriate UI contexts. They participate in the applicable state, input, validation, and interaction contracts; custom rendering does not bypass application safeguards.

Filament's own components are built on the same public contracts. No capability is reserved for built-in components, so anything a built-in component can do is available to a custom one.

Extension APIs, component registration, rendering technologies, and frontend integration remain implementation-owned.

### Component server calls

Components, built-in or custom, can call server behavior after they render, such as searching for options.

| Call | Behavior |
| --- | --- |
| Reading | Retrieves information, such as search results, from what the user has entered so far. It cannot change the form's state, so it stays responsive while other changes are in progress. |
| Changing state | Changes the form's state, such as adding a repeated item, building on the [reactions](#state-driven-behavior) to the user's earlier changes. |

A component hidden for the current state offers no server calls. These calls belong to the UI.

### Plugins

Developers can package and reuse custom components and related Filament configuration across applications as plugins through each language's package ecosystem.

Packaging and registration mechanisms remain implementation-owned. No common cross-language plugin format, marketplace, or runtime plugin loader is required.

### UI schemas and data schemas

A Filament schema composes UI components. An API or tool's data schema describes the values that interface accepts or returns.

Implementations must support describing structured inputs and outputs, rather than only flat lists of fields. The schema format and authoring mechanism are implementation-owned; no common Filament data-schema language is required.

Data schemas describe interface representations, which may differ from an action's internal input object. They do not replace execution-time authorization or application rules.

Implementations may infer data definitions from UI configuration without requiring UI schemas and data schemas to use the same format. Each interface remains independently customizable. API-only and agent-only panels do not require UI schemas.

### Shared frontend boundary

Implementations that share frontend components also share the definition of the data those components receive. That data is serializable and language-neutral, with types derived from one source. A renamed or missing value should be caught by a build or test rather than silently breaking the UI. The implementations also run the same test cases against the shared frontend's requests and responses, so the frontend can rely on the same behavior rather than only the same types.

This keeps a shared frontend reliable without forcing backends to offer the same configuration methods or execute behavior in the same way. The participating implementations choose the data format and tooling; this is not a universal Filament wire protocol.

### State-driven behavior

Schemas must support UI behavior driven by current state before submission. This includes dependent field choices, conditional visibility and requiredness, and calculated read-only feedback. For example, changing a country can update the available cities, and changing quantities can update a displayed order total.

This is the UI use of [dynamic configuration](README.md#dynamic-configuration): useful feedback while the user works. Reactions run on the server; each implementation decides where other calculations run. Submission still enforces server-side validation and application rules.

| Capability | Requirement |
| --- | --- |
| Reactions | A change to one value can run application behavior on the server that updates others, with access to the previous value. For example, a slug can follow its title until the user edits the slug. |
| Timing | Each field can choose when its changes are reacted to, such as immediately, after typing pauses, or when the user leaves the field. Submission runs any pending reactions first, so none are missed. |
| Container reactions | A section, repeater, or other container can react to changes inside it. It reacts after the fields inside it, so it sees their results; for example, a repeater can total its line items. |
| Changing structure | State can determine which components a schema contains, not only whether they are visible. For example, choosing a company or a person can show different details. A component that is no longer part of the schema takes its value out of the form's state, so the value is not submitted. |
| Preserving input | Responses to the user's own changes and submissions do not overwrite edits made while waiting, an outdated response never replaces a newer one, and a failed request loses no input. For safety, when saving changes how a list's items are identified, edits made meanwhile inside that list are dropped rather than risk landing on a different item. A response that replaces an item's underlying record likewise drops concurrent edits inside that item. Live updates from elsewhere follow the [live-editing guarantees](collaboration-and-agents.md#live-editing-guarantees). |

Reactions may run more than once, so lasting side effects belong in submission or actions.

### Layout component catalogue

These layout concepts are part of the shared catalogue:

| Component | Purpose |
| --- | --- |
| Group | Compose components without adding a visible container. |
| Section | Visually group related content, optionally with a heading and description. |
| Fieldset | Give related fields a shared label and grouping. |
| Grid / split layout | Arrange content alongside other content, with responsive layout support. |
| Tabs | Organize content into selectable views. |
| Wizard | Organize an interaction into steps. |

### Basic schema content catalogue

These components present instructions, feedback, and other content without needing an editable field or an infolist entry:

| Component | Purpose |
| --- | --- |
| Text | Display ordinary text and instructions. |
| Icon | Display a meaningful symbol or indicator. |
| Image | Display an image independently of a record-detail entry. |
| List | Display a collection of content items. |
| Callout | Draw attention to a message, notice, warning, or tip. |
| Empty state | Explain that content is absent and optionally guide the user toward a configured action. |

## Forms, tables, and infolists

These are independently usable UI building blocks. They should support models without requiring a model, resource, or panel.

A form can edit a record, collect table filters, or support an authentication page. Its existence does not imply that anything will be persisted.

When a form opts into model persistence, its fields infer their model attributes without a separate mapping declaration. Applications can override the inferred attribute. A field excluded from submission can still load an existing value and participate in validation, but does not write that value. Persistence accepts only the declared, submitted fields, never arbitrary input from the browser.

Validation of UI input stays with the components collecting it. The UI layer transforms the collected values and maps them into the action's input object. Component field names and validation need not match that object's fields and types.

Input mapping must preserve convenient component configuration without requiring duplicate declarations or leaving rules disconnected from their fields. Shared definitions should be reusable where appropriate, not mandatory when representations differ.

### Form initialization and submission

| Capability | Requirement |
| --- | --- |
| Initialization | Use a field's default only when no value is available. When an editable field appears, preserve edits, including explicit clears, and values the application set. Otherwise, load its mapped record value, including `null`, just as on initial display. |
| Display preparation | Customize how values are prepared for display, independently of how submitted values are transformed. |
| Submission participation | Configure which field values contribute to submission. Some fields may only support the interaction. |
| Validation feedback | Keep messages visible even when a field is missing or hidden. If a submitted item cannot be matched reliably, show its error on the form rather than guessing which item it belongs to. |
| Save confirmation | If a save succeeds but the form cannot refresh, confirm the save and prevent further writes from the stale form. Retrying could create a duplicate. |

For example, a password-confirmation field can participate in validation without becoming part of the action's input.

Display preparation and submission mapping need not be reversible. Applications control submission participation: fields hidden or disabled for the current state are left out by default, and applications can opt them in. Server-side authorization and application rules still apply.

### Form state

A form's **state** is the data its fields hold while the user works.

| Concern | Requirement |
| --- | --- |
| Nesting | Containers can nest the state of the fields inside them. |
| Repeated items | Each item keeps its identity when items are added, inserted between others, removed, duplicated, or reordered, so its values, errors, and reactions stay together. Applications can prevent each of these changes for the whole list or for individual items while their fields stay editable, and the server checks this again for every change. Submission receives the items in order. A list whose items each hold one field shows each beside its actions where space allows and fills and submits as a flat list of that field's values. |
| Relative access | Logic inside a repeated item or other container reads and writes values relative to it, so one item schema works at any position. |
| Trusted values | A request cannot add values for fields the current state does not contain, or change a disabled field's value, even when that field is opted into submission. This complements [write access](actions.md#write-access) checks rather than replacing them. |

### Independently saved form sections

Implementations must support configurable submission and saving of a chosen part of a form without submitting or discarding unrelated unsaved edits.

Relevant input validation, shared authorization and application rules, and customizable saving behavior still apply. This capability uses existing forms and actions; it does not require a separate operation abstraction or particular transaction mechanics.

### Unsaved-change warnings

Implementations must support configurable warnings when navigating away or dismissing an editing dialog would discard unsaved input. Users can stay and continue editing or explicitly discard their changes.

This does not require automatic saving, durable drafts, or guaranteed warning delivery when a browser closes or crashes.

### Relationship-aware forms

Forms must support configurable binding to related data:

| Form use | Example |
| --- | --- |
| Select related records | Choose an order's customer or a product's tags. |
| Edit related items | Manage an order's line items through a repeater. |
| Edit related details | Load and save address fields within a nested section. |

Conventional relationships integrate with the host framework without custom loading or saving plumbing, while remaining customizable. Writes retain shared authorization and application rules rather than becoming a UI-only persistence shortcut.

Relationship configuration belongs to the component editing that relationship, so applications do not maintain a second copy of the form's structure. Related-item identity is preserved automatically and remains separate from an item's presentation identity. Related records are scoped to their owner. Permission to read the form's main record covers reading its configured owned relationships; permission to persist that main record covers creating, updating and deleting them. A denied main-record write prevents all related writes, including custom saving behavior. Applications can add relationship-specific authorization and customize persistence, but cannot bypass the main-record check. Model policies are not discovered automatically.

An application can condition whether a singular related record should exist when its layout's data is submitted. A true result creates or updates the owned record; a false result skips creation or deletes the existing record. This does not suppress loading, change visibility or bypass validation and authorization. An excluded relationship remains unchanged. Related writes and configured deletions are atomic with the parent write, so a denied deletion cannot leave a partially saved form.

When a related list first appears, it loads existing records subject to read permissions. When it reappears, it retains edits, removals and item order. Updating one item leaves the others intact. Replacing the whole list determines which items remain.

Omitting the list from a submission leaves the records unchanged. Explicitly submitting an empty list removes them, subject to the same permissions and rules as other changes.

This does not require a relation manager, nested resource, particular ORM relationship class, or database layout.

### Basic form field catalogue

The shared catalogue includes these input concepts:

| Category | Required concepts |
| --- | --- |
| Text | Single-line text input and multiline textarea. |
| Specialized text input | Numeric, password, email, and URL input. |
| Boolean | Checkbox and toggle. |
| Choice | Single- and multiple-selection dropdowns, radio buttons, and checkbox lists. |
| Date and time | Date, time, and combined date-time inputs. |

Choice fields reject submitted values that are not among the options for the current state. Those options include values a server-side search could return.

### Richer form field catalogue

The catalogue also includes these richer inputs:

| Input | Purpose |
| --- | --- |
| Rich-text, Markdown, and code editors | Edit formatted content, Markdown, or code. |
| File and image uploads | Collect files and images. |
| Tags input | Edit a collection of tags. |
| Key-value input | Edit a collection of named values. |
| Repeater | Edit multiple items sharing the same child schema. |
| Builder | Compose content from different application-defined block types, each with its own schema. |
| Color picker | Select or enter a color. |
| Slider | Choose a numeric value or range. |
| Toggle-button choices | Select one or multiple options presented as buttons. |

### Table column catalogue

These column capabilities must be available across implementations, without requiring a separate class for each one.

| Type | Purpose |
| --- | --- |
| Text | Display text, including formatted numbers, money, dates, and badge-style values. |
| Icon | Display icons, including boolean or status indicators. |
| Image | Display images or avatars. |
| Color | Display a color value visually. |
| Inline-editable inputs | Edit values using text inputs, selects, checkboxes, or toggles directly within the table. |
| Custom | Provide application-defined cell content and interactions. |

Inline editing must enforce validation, authorization, and application rules. It is another UI for changing data, not a persistence shortcut.

### Table UI controls

Implementations must support these configurable table UI capabilities:

| Capability | Required support |
| --- | --- |
| Column management | Users can show, hide, and reorder permitted columns. |
| Row and cell interactions | Rows or individual cells can open configured destinations or invoke actions. |
| Responsive presentation | Support arrangements that remain usable on smaller screens. |

Column visibility is presentation, not authorization. Reordering columns is distinct from changing the order of records.

Column-manager design, breakpoints, and whether or how preferences are remembered remain implementation-owned.

### Record reordering

Applications can enable table controls for changing an application-defined record order, distinct from sorting a read or rearranging columns.

| Concern | Required support |
| --- | --- |
| Shared safeguards | Reordering invokes authorized application behavior and preserves tenant, parent, and record access restrictions. |
| Saving | Applications can customize how the new order is saved. The underlying behavior need not depend on the table UI. |

The specification does not require a numeric order column, drag-only interaction, or a particular persistence algorithm.

### Infolist entry catalogue

These entry capabilities must be available across implementations.

| Type | Purpose |
| --- | --- |
| Text | Display text, formatted numbers, money, dates, badge-style values, and rich-text or Markdown content. |
| Icon | Display icons, including boolean or status indicators. |
| Image | Display images or avatars. |
| Color | Display a color value visually. |
| Code | Display code with syntax highlighting. |
| Key-value | Display a collection of named values. |
| Repeatable | Display multiple items using the same child schema. |
| Custom | Provide application-defined content and interactions. |

These entries display data and do not require editable equivalents of their own. Editable fields and actions may appear alongside them through schema composition.

## Widgets

**A widget is a self-contained, reusable UI block that presents data or application content and may offer interactions.** It can appear on a page or within an agent conversation; it is not limited to dashboards.

A widget does not introduce a new resource, persistence layer, or action-execution model. A table widget hosts a table; it does not redefine table behavior. Individual fields, columns, and buttons do not all become widgets.

### Types

| Type | Purpose and capabilities |
| --- | --- |
| Stats overview | Present labelled values, with optional descriptions, units, status or trend indicators, and small trend charts. |
| Chart | Present labelled data series and their relationships visually using the required chart types below. |
| Table | Embed a table with its configured columns, selection capabilities, and interactions, reusing the table's existing behavior. |
| Custom | Allow application-defined content and interactions beyond the standard types. Custom widgets retain the same access and interaction boundaries; extensibility does not imply executing agent-generated code. |

### Chart type catalogue

The shared chart catalogue includes all eight types:

| Type | Purpose |
| --- | --- |
| Line | Show trends across an ordered sequence, commonly time. |
| Bar | Compare values across categories. |
| Pie | Show proportions of a whole. |
| Doughnut | Show proportions of a whole in a ring-shaped chart. |
| Scatter | Show relationships between two numeric dimensions. |
| Bubble | Add a size dimension to plotted points. |
| Radar | Compare several measures across shared axes. |
| Polar area | Compare magnitudes using radial segments. |

### Shared capabilities

These capabilities are available where relevant; an individual widget need not use all of them.

| Capability | Boundary |
| --- | --- |
| Data and context | Accept supplied data or obtain it through application behavior. Widgets can reuse reads and summaries without belonging to a resource or model. |
| Filters and configuration | Declare inputs that affect the data. Pages, users, or agents can supply them where permitted. Widgets may reuse page filters. Inputs are validated on the server and respect access restrictions. |
| Presentation | Support meaningful headings, labels, descriptions, and formatting, with loading, empty, and error feedback where relevant. Charts need an accessible way to convey their meaningful data. Layout and styling APIs remain implementation-owned. |
| Interaction | Offer configured navigation or actions and type-specific interactions. Rendering a widget does not grant permission to run its actions or expose it to agents automatically. |
| Live updates | Widgets connected to application data can update while preserving filters and user input. Displaying agent-processed data does not automatically connect it to its source. |
| Agent rendering | Tools can render explicitly exposed widgets with permitted settings, or agent-processed data where supported. Application-backed interactions do not require another agent response. |

Widget visibility does not replace authorization for its data or interactions. Existing record, field, and action safeguards still apply.

---

Related: [Shared reads](reading-data.md) · [Action inputs](actions.md#input-objects-validation-and-mapping) · [Page composition](pages-and-navigation.md#whole-page-composition-and-behavior) · [Agent rendering](collaboration-and-agents.md#ui-within-conversations)

[Back to the specification index](README.md)
