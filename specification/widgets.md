# Widgets

[Specification index](README.md) · **Status: Draft**

A **widget** is a self-contained, reusable block of UI that presents data or application content and can offer interactions. A sales chart might appear on a dashboard, a customer's page, or in an agent conversation. The chart is the widget, not each field or button inside it.

## Widget types

| Type | Purpose |
| --- | --- |
| Stats overview | Present labeled values with optional descriptions, units, status or trend indicators, and small trend charts. |
| Chart | Show labeled data series and their relationships using the chart types below. |
| Table | Embed a [table](tables-and-infolists.md#tables) with its configured columns, selection capabilities, and interactions intact. |
| Custom | Present application-defined content and interactions under the same access rules as built-in widgets. |

## Data and filters

Widgets can accept supplied data or ask the application for it. They can reuse [reads and summaries](reading-data.md) without belonging to a resource or model.

A widget can declare inputs that affect its data. A page, user, or agent can supply those inputs where permitted. For example, a chart and a stats overview can share the page's date range so they report sales for the same period. The server validates inputs and enforces access restrictions. Widgets connected to application data can update live without losing filters or user input.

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
