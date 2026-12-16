# Tables and infolists

[Specification index](README.md) · **Status: Draft**

A table lets users compare orders across rows. An infolist can show the details of one order, including its line items. Each works independently, with or without a model, resource, or panel.

## Tables

Applications can let users show, hide, and rearrange permitted columns. Hiding a column changes the presentation. It doesn't restrict [access to its data](reading-data.md#field-access-and-representation).

A row can open the order, while a cell in that row can take the user to the customer. Applications can configure either a row or a cell to navigate or invoke an [action](actions.md). Tables support responsive arrangements so the data and interactions remain usable on smaller screens.

Users can edit a value directly in a cell with a text input, select, checkbox, or toggle. The same validation, authorization, and application rules apply as in a [form](forms.md).

### Record reordering

Moving a priority column changes the layout. Sorting by priority changes the order of a [read](reading-data.md). Moving a task to the top of a work queue can change the priority order the application saves.

You can enable controls for reordering records in the table. Reordering invokes authorized application behavior and respects tenant, parent, and record access restrictions. You can customize how to save the new order and reuse that behavior outside the table.

## Infolists

An infolist presents data through read-only entries. An order summary can include a repeatable entry for the lines, a formatted total, and a payment status badge. Through [schema composition](schemas-and-components.md#schemas), editable fields and actions can appear alongside entries without each entry needing an editable counterpart.

Use a repeatable entry to show order lines and a [repeater](forms.md#repeated-items) to edit them. Both let you describe the contents of one item once. A repeatable entry contributes no values to a form submission.

If you offer an action on a line, it applies to that line even if the list changes. If the line is gone or the user can no longer act on it, the action can't proceed.

## Columns and entries

These displays are available both as table columns and as infolist entries:

| Type | Purpose |
| --- | --- |
| Text | Display text, formatted numbers, money, dates, and values styled as badges. |
| Icon | Display icons, including boolean and status indicators. |
| Image | Display images or avatars. |
| Color | Show the color itself, for example alongside its name. |
| Custom | Provide application-defined content and interactions. |

Infolist text entries also support rich text and Markdown. Infolists offer three further entries: code with syntax highlighting, key-value pairs for named values, and repeatable entries that use the same child schema for each item.

[Back to the specification index](README.md)
