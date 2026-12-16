# Widgets

[Specification index](README.md) · **Status: Draft**

A **widget** is a reusable [schema component](schemas-and-components.md#schemas) that presents data or application content and can offer interactions. You can put a sales chart beside an order form or a group of stats above a table. The surrounding schema arranges them just as it arranges other components. You don't need a dashboard to use them.

You can also offer the same chart in an agent conversation. The chart is the widget, not each field or button inside it.

## Widget types

| Type | Purpose |
| --- | --- |
| Stats overview | Present labeled values with optional descriptions, units, status or trend indicators, and small trend charts. |
| Chart | Show labeled data series and their relationships using the chart types below. |
| Table | Embed a [table](tables-and-infolists.md#tables) with its configured columns, selection capabilities, and interactions intact. |
| Custom | Present application-defined content and interactions under the same access rules as built-in widgets. |

## Data and filters

Widgets can accept supplied data or ask the application for it. They can reuse [reads and summaries](reading-data.md) without belonging to a resource or model.

A widget can declare inputs that affect its data. A page, user, or agent can supply those inputs where permitted. The server validates them and enforces access restrictions.

Use ordinary [form fields](forms.md) to filter one widget or share a filter across several. For example, a sales chart and a revenue total can use the same date range. You can apply changes as the user edits or wait for them to choose Apply. Canceling unapplied changes leaves the results alone. Reset restores the current defaults.

Widgets connected to application data can update live. As with other [schema refreshes](schemas-and-components.md#loading-and-refreshing-content), users keep both their applied filters and any edits they haven't applied yet.

## Presentation and interaction

Widgets support meaningful headings, labels, descriptions, and formatting. Where relevant, they distinguish between loading, an empty result, and an error. Charts must convey their meaningful data accessibly. For example, a chart can offer the same monthly figures in a table.

Alongside interactions specific to their type, widgets can offer configured navigation and [actions](actions.md). The application handles saving and action execution as it would elsewhere. Seeing a widget grants no permission to read a record or field, or to run an action.

## Widgets in conversations

You choose which widgets and settings an agent can use [in a conversation](agent-interfaces.md#ui-within-conversations). You can expose a custom widget the same way as a built-in one. Your application supplies the rendering code, so it never needs to run code written by the agent.

## Chart type catalogue

| Type | Purpose |
| --- | --- |
| Line | Show trends across an ordered sequence, often time. |
| Bar | Compare values across categories. |
| Pie | Show proportions of a whole. |
| Doughnut | Show proportions of a whole in a ring. |
| Scatter | Show relationships between two numeric dimensions. |
| Bubble | Use the size of each plotted point to show another measure. |
| Radar | Compare several measures across shared axes. |
| Polar area | Compare magnitudes using radial segments. |

[Back to the specification index](README.md)
