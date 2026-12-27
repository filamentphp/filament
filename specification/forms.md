# Forms

[Specification index](README.md) · **Status: Draft**

A form collects input. The same fields that edit a record can collect filters for a table or credentials for a sign-in page. Forms work with models or on their own, without a resource or panel. Collecting input doesn't commit the application to saving it.

## Form state

A form's **state** holds the values its fields contain while the user works. A container can nest the state of its fields. For example, a delivery address and a billing address can each have a city. Logic inside either address can read and write values relative to that address, so the same [schema](schemas-and-components.md#schemas) works in both places.

When an editable field appears, the form preserves any value the application set and any edit the user made, including an explicit clear. Otherwise it loads the mapped record value. **A stored `null` is a value.** A field's default applies only when no value is available.

Suppose choosing pickup hides the delivery address. The fields still belong to the form, so switching back to delivery reveals the customer's edits. If you [remove the fields from the schema](schemas-and-components.md#state-driven-behavior) instead, their values leave the current form state and can't be submitted while the fields are absent.

Applications can prepare values for display independently of how they transform submitted input. The two transformations needn't be inverses. For example, a password field can start empty rather than display a stored password hash.

## Repeated items

An order line keeps its identity when the user moves it from third to first. Its values, validation errors, and [reactions](schemas-and-components.md#state-driven-behavior) move with it. Logic inside the item can read its own quantity and price regardless of its position. Submission supplies the items in their current order.

Users can add items, insert them between others, remove them, and reorder them. You can also enable duplication. Existing items keep their identities through all these changes. A copy starts with the item's current values but gets its own identity. Saving a copy of an order line creates a new line without updating the original.

You can restrict each operation separately for the whole list or for individual items while leaving their fields editable. For example, a user might be able to correct a quantity but not remove the line. The server checks the applicable restrictions again for every change.

For a list with just one field per item, such as a list of email addresses, the form accepts and submits a flat list of values. Where space allows, each field appears beside its item actions.

## Submission

You choose which fields contribute values. A password confirmation field can participate in validation without becoming part of the action's input. Fields hidden or disabled in the current state are excluded by default, but you can include them.

A request cannot change the value of a disabled field, even if you include it in submission. Nor can it supply values for fields absent from the current state. These restrictions complement the action's [write access](actions.md#write-access) checks.

A **read-only input** still submits its value by default. A user can focus and copy a reference number without editing it, but the browser can still send a different number. If the user must never change the reference, use the value the application knows instead.

A **hidden input** deliberately carries a value without showing a control. Unlike a field hidden by a visibility rule, it participates in submission by default. Treat its value as user input, just as you would for a visible field.

You can [map the form's input to an action](actions.md#input-objects-validation-and-mapping) without declaring each field a second time.

Choice fields reject values outside the options available for the current state. Valid options include those a server-side search could return, even if the field hasn't displayed them yet. A choice of `false` or `0` is different from making no selection. When you let users reorder selected options, the form submits them in the chosen order.

Validation messages remain visible even when their fields are hidden or missing. If the form can't reliably match an error to a submitted item, it shows the error on the form rather than guessing which item to mark.

## Saving a form

When an application opts into model persistence, fields infer which stored values they map to without a separate mapping. Applications can override the mapping for any field. Only declared, submitted fields can supply values to write. An excluded field can still load its stored value and participate in validation without writing it back.

If saving succeeds but refreshing the form fails, Filament confirms the save and blocks further writes from the stale form. Retrying could create a duplicate.

### Independently saved form sections

You can let a user save just the delivery address without submitting the rest of the order. Only the selected section and its [owned data](#saving-owned-data) are saved. Other sections keep their validation errors and unfinished edits, including changes made while the save was in progress.

The section uses the same form and action capabilities, including relevant input validation, authorization, application rules, and [customizable saving](actions.md#saving-data).

### Unsaved-change warnings

You can enable a warning when navigating away or dismissing an editing dialog would discard input. Users can stay and continue editing or explicitly discard their changes. A warning doesn't save a draft and may not reach the user if the browser closes or crashes.

## Relationship-aware forms

You configure a relationship on the component that edits it. A customer selector, a section of address fields, and a repeater of order lines can all use the host framework's conventional loading and saving behavior. You can customize either step without maintaining a second copy of the form's structure.

[Relationship ownership](panels-and-resources.md#relationship-ownership) determines what a save can change. Selecting a customer for an order or tags for a product changes an association to independent records. Removing a tag from a product doesn't delete the tag. An order's own delivery address or line items, by contrast, can be configured as part of the order and saved with it.

### Saving owned data

The form scopes owned records to their parent. Permission to read the parent covers reading its configured owned data. Permission to save the parent covers creating, updating, and deleting those owned records. These permissions don't extend to editing independent records just because the form links to them.

Configure additional restrictions on owned data explicitly. A separate policy for the related model doesn't apply automatically. If the application denies the parent write, no related write can proceed, even when you customize how the form saves.

The parent write, related writes, and configured deletions succeed or fail together. For example, if the application denies deletion of a line item, the form can't save the new order total while leaving the old line in place.

### A single owned record

An application can decide whether a related record should exist when the user submits its layout's data. For example, an order might need a separate delivery address only when the user chooses delivery.

If the condition holds, the form creates the address or updates the existing one. Otherwise it skips creation or deletes the existing address. The condition governs saving only: it doesn't suppress loading, control visibility, or bypass validation or authorization. **Excluding the relationship from submission leaves it unchanged.**

### A list of owned records

When a related list first appears, the form loads existing records subject to read permissions. If the list reappears, it preserves edits, removals, and item order. The form automatically tracks which record each item represents, separately from the identity used to display and move the item.

Updating one line leaves the other lines intact. Replacing the list determines which lines remain. In particular, **omitting the list leaves the records untouched; submitting an empty list removes them all**, subject to the same permissions and rules as any other deletion.

## Basic form field catalogue

| Category | Fields |
| --- | --- |
| Text | Single-line text input and multiline textarea. |
| Specialized text input | Numeric, password, email, and URL inputs. |
| Hidden input | Submit a user-supplied value without a visible control. |
| Boolean | Checkbox and toggle. |
| Choice | Single- and multiple-selection dropdowns, radio buttons, and checkbox lists. |
| Date and time | Date, time, and combined date-time inputs. |

## Richer form field catalogue

| Input | Purpose |
| --- | --- |
| Rich-text, Markdown, and code editors | Edit formatted content, Markdown, or code. |
| File and image uploads | Collect files and images. |
| One-time code | Enter, paste, or autofill a code as a single text value, preserving leading zeros. |
| Tags input | Edit a collection of tags. |
| Key-value input | Edit a collection of named values. |
| Repeater | Edit multiple items that share a child schema. |
| Builder | Compose content from application-defined block types, each with its own schema. |
| Color picker | Select or enter a color. |
| Slider | Choose a numeric value or range. |
| Toggle-button choices | Select one or more options presented as buttons. |
| Table select | Choose one or more records from a [table](tables-and-infolists.md#tables) in a dialog, using its columns, search, filters, and pagination. |

A table select offers the same choices as an ordinary select for the same records. Filtering the table helps the user find a customer, but it never makes a customer selectable that the field would otherwise reject.

[Back to the specification index](README.md)
