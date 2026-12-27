# Schemas and components

[Specification index](README.md) · **Status: Draft**

## Schemas

On an order page, you might put delivery address fields beside a read-only payment summary and a refund button. A **schema** brings these components together. [Forms](forms.md) and [infolists](tables-and-infolists.md#infolists) use the same composition system, so you can mix editable fields, read-only entries, and actions in either. A component's presence alone doesn't make it part of a form submission.

Each schema arranges its immediate components, including how many columns to use at different screen sizes. Layout can also respond to form state. For example, a field can fill the row when its neighbor disappears without losing its value.

Nested schemas make their own layout choices. For example, a repeater's child schema arranges the fields *within* one line item. The repeater arranges the items themselves.

Nesting a schema changes layout without creating a separate scope for form state, data binding, execution, or persistence. A [table](tables-and-infolists.md#tables) embedded in a schema keeps its configuration and behavior. A schema can place a button that runs an [action](actions.md), but neither the action nor the [reads](reading-data.md) that supply data depend on a schema.

## State-driven behavior

[Dynamic configuration](README.md#dynamic-configuration) lets a schema respond to what the user has entered so far. Choosing a country can narrow the list of cities. Selecting delivery can reveal an address and make it required. Changing a quantity can update a read-only total before the user submits the order.

State can also determine which components belong to the schema. A company and a person might need different sets of fields. When a component leaves the schema, its value leaves the form state and won't be submitted. This differs from [hiding a field](forms.md#submission) that still belongs to the schema.

### Reactions

A change to one field can run application behavior on the server to update other values. A reaction has access to the previous value. For example, a slug can follow a title as long as it still matches the slug for the previous title, leaving a hand-edited slug alone.

Each field can react immediately, after a pause in typing, or when the user leaves the field. A section, repeater, or other container can react to changes inside it **after** its fields have reacted. That way, a repeater totaling line items sees the new subtotals. Submission runs any pending reactions first.

Reactions can run more than once. Lasting effects, such as reserving stock, belong in submission or an action. Other calculations can run on the client or server, but submission always enforces validation and application rules on the server.

### Preserving edits

Responses to changes and submissions preserve edits made while the user was waiting. An outdated response never replaces a newer one, and a failed request loses no input.

For [repeated items](forms.md#repeated-items), applying an edit to the wrong record is worse than dropping it. If saving changes how the list identifies its items, the form drops concurrent edits inside that list. If a response replaces the record behind one item, the form drops concurrent edits inside that item. Edits elsewhere remain intact.

Updates from other sources follow the [live-editing guarantees](collaboration.md#live-editing-guarantees).

## Loading and refreshing content

You can load part of a schema on demand. For example, an order page can wait to load a [sales chart](widgets.md) until the user opens its tab. Waiting to show a field doesn't remove it from the form. Even if the user never opens the tab, the usual rules for defaults, validation, and [submission](forms.md#submission) still apply.

You can refresh read-only data at an interval without saving the form. A refresh preserves applied filters and unsaved input. If the user changes the date range while a chart is loading, the old figures must never replace the new results. Likewise, a late result can't bring back a removed item or appear on its replacement.

Each load or refresh checks current access. Users can tell when content is loading, when there's nothing to show, and when loading failed. They can retry a failed load without losing their edits.

## Component server calls

Built-in and custom components can call the server after rendering. These calls serve the UI and are unavailable when the component is hidden in the current state.

| Kind of call | What it can do |
| --- | --- |
| Read | Search for options using what the user has typed so far. A read cannot change form state, so it can stay responsive while other changes are in progress. |
| Change state | Add a line item, for example. The change builds on the results of [reactions](#reactions) to earlier edits. |

## Layout component catalogue

| Component | Purpose |
| --- | --- |
| Group | Compose components without a visible container. |
| Section | Visually group related content, optionally with a heading and description. |
| Fieldset | Group related fields under a shared label. |
| Fused group | Join adjacent fields, such as an amount and a currency, while keeping their values and validation errors separate. |
| Grid or split layout | Arrange content side by side and adapt it to the available space. |
| Tabs | Organize content into selectable views. |
| Wizard | Divide a form or [action dialog](actions.md#action-interaction) into steps. Going back preserves answers. Skipping a step never bypasses final validation. |

## Basic schema content catalogue

A schema can present instructions and feedback directly, without a field or infolist entry.

| Component | Purpose |
| --- | --- |
| Text | Display ordinary text and instructions. |
| Icon | Convey meaning with a symbol or indicator. |
| Image | Show an image independently of a record detail. |
| List | Present a collection of content items. |
| Callout | Draw attention to a message, notice, warning, or tip. |
| Empty state | Explain why content is absent and optionally point to a configured action. |

## Custom renderable components

You can build fields, layout and content components, table columns, infolist entries, [widgets](widgets.md), and other UI components. **Every capability a built-in component uses is available to custom components through the same public contracts.** A custom field can sit beside a built-in field and follows the same rules for state, input, validation, and interactions. Custom rendering never bypasses application safeguards.

### Plugins

You can distribute components, resources, and pages through your language's package ecosystem. A package can support just one implementation. Each implementation chooses how to register plugins, render components, and integrate them with the frontend.

You can use what a package supplies directly, or the package can bundle it into a **panel plugin**. For example, you might use a payment status column on its own or register a billing plugin that adds [invoices and payments](panels-and-resources.md#resources) and a reports page together. Registering the plugin preserves the panel's existing resources and pages.

Installing a package doesn't enable its plugin on any panel. You choose which panels use it and can override its defaults separately in each. Sharing the column's renderer across panels doesn't give any panel access to invoices.

You can check whether a plugin is enabled and look it up by its identifier to read the current panel's settings, such as the billing currency. A plugin can also run setup when a panel that uses it becomes active.

## UI schemas and data schemas

A UI schema describes what people see and interact with. A data schema describes the values an API or tool accepts or returns, including structured inputs and outputs. For example, a tool might accept a list of products and quantities without knowing that a form uses a repeater to collect them.

Data schemas describe each interface's representation, which can differ from the action's [input object](actions.md#input-objects-validation-and-mapping). They don't enforce authorization or application rules at execution time. Implementations can infer definitions from UI configuration while allowing each interface to customize them independently and use its own format. API-only and agent-only panels need no UI schemas.

## Shared frontend compatibility

Backends that share frontend components agree on the serializable, language-neutral data those components receive. They derive types from a single definition so a missing or renamed value is detected before it silently breaks the UI.

Matching types alone can't tell a city selector whether a search respects the chosen country. Participating implementations also check conformance against the same request and response cases for the shared frontend. That agreement covers observable behavior while leaving backend configuration, execution, and the choice of data format to the implementations involved.

---

Related: [Page composition](pages-and-navigation.md#whole-page-composition-and-behavior) · [Forms](forms.md) · [Tables and infolists](tables-and-infolists.md) · [Widgets](widgets.md)

[Back to the specification index](README.md)
