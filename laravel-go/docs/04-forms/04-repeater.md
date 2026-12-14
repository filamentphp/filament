---
title: Repeater
---

## Introduction

The repeater holds a list of items that each have the same fields, which the user adds, deletes, duplicates and reorders:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Columns(2).
	Schema([]filament.Component{
		forms.NewTextInput("name").
			Required(true),
		forms.NewSelect("role").
			Options([]forms.SelectOption{
				forms.NewSelectOption("admin", "Admin"),
				forms.NewSelectOption("editor", "Editor"),
			}),
	})
```

Use [`Columns()` and `Gap()`](../schemas/overview#setting-columns) to arrange fields inside each item, not the list of items.

To display a collection without editing it or to preview these items as the user edits them, use a [repeatable entry](../infolists/repeatable-entry).

## Editing items without a request

With a fixed form like the one above, users can add, insert, duplicate, delete and reorder items in the browser. Filament sends one example item per repeater with the initial form, including nested repeaters that start empty. This makes the initial response larger but avoids a request for each edit. The browser respects the [item limits](#limiting-processed-items), and the server checks them again when it receives the form.

Local changes follow the same [hook timing](live-updates#running-a-hook-when-a-field-changes) as other non-live edits. `AfterStateUpdated()` waits for the next live update, writing method or submission. Set `Live(true)` on the repeater itself if a change to its items needs a server response immediately. This doesn't make the fields inside each item live.

You can use simple, nested and table repeaters, sections, text inputs, selects with fixed options or browser expressions, and direct [previews](../infolists/repeatable-entry#previewing-a-repeater).

Filament checks what each edit needs. An unrelated field with a label callback, a disabled input or a server search doesn't prevent local edits. The form's `FillUsing()` and `SubmitUsing()` can still load and save the data.

- Adding or inserting needs a reusable item and fixed defaults. A default callback, default expression or `FillUsing()` on a scalar field makes these operations request the server for that list. Adding a parent with an empty nested list doesn't need the child fields' defaults.
- Duplicating needs a reusable item but copies the current values. A server search, a [custom field](custom-fields) without reusable rendering, a record identity or `FillUsing()` on the repeater prevents the browser from creating rows in that branch. Record-backed rows can't be duplicated.
- Deleting and reordering can reuse existing rows, even when adding requires a request. A callback controlling any item operation, such as `Addable()` or `Deletable()`, sends every list edit in that branch to the server. Even a move can change which row you may delete. Customized buttons and protected state can also require a request for every edit.

A branch includes the outer repeater and its nested lists. If any item needs the server to render it, the browser won't create or duplicate rows anywhere in that branch. Other repeaters can still use their own templates.

If Filament can't determine the item limits, field paths or affected previews in advance, it uses requests for the whole form. Examples include dynamic child schemas, overlapping paths and previews the browser can't rebuild. Validation and saving still run on the server.

## Choosing each item's fields

Pass a callback to `Schema()` to choose fields from the current item's values. Make controlling fields live to show changes immediately:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("contacts").
	Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		name := forms.NewTextInput("name").
			Required(true)

		if ctx.String("kind") == "company" {
			name = forms.NewTextInput("company_name").
				Required(true)
		}

		return []filament.Component{
			forms.NewSelect("kind").
				Options([]forms.SelectOption{
					forms.NewSelectOption("person", "Person"),
					forms.NewSelectOption("company", "Company"),
				}).
				Default("person").
				Live(true),
			name,
		}, nil
	})
```

The callback reads state inside the item, including nested items. Use `../../` to read fields beside the repeater, or `/` for the form root. `ctx.ItemKey()` and `ctx.ItemIndex()` return the stable key and current zero-based position while resolving an item's schema. The key follows the item through reordering. These selectors are untrusted, not record identities or authorization checks.

A newly appearing field uses its default if it has no value to fill. In a [relationship repeater](persistence#mapping-allowed-attributes), Filament checks the selected record's stored attribute first. Existing fields keep their values. Removed fields leave state, validation and submission. Adding and duplicating items resolve each resulting item's schema.

Return a `*filament.Schema` to vary the columns or gap by item. Each `Schema()` call replaces the previous schema, but [settings on the repeater](../schemas/overview#replacing-layout-settings) override the corresponding settings on every item's schema.

Callbacks do not run during startup checks, so duplicate keys and overlapping field paths fail the request instead. Keep callbacks read-only and authorize from the request or server-owned data, since users can select branches through browser state.

<DynamicSetting language="go" methods="Schema()" expressions="none" />

## Submitting items

The submit handler receives the items as a list, in order:

```go
type member struct {
	Name string  `json:"name"`
	Role *string `json:"role"`
}

type settings struct {
	Members []member `json:"members"`
}
```

The form's [`FillUsing()`](overview#filling-a-form) fills them from a list too.

## Repeating one field

When each item holds just one value, such as an email address to invite, pass that field to the `Simple()` method instead of a schema. The repeater shows each field beside its item's buttons where space allows, without the field's label, and its value is a flat list of the field's values:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRepeater("invitations").
	Simple(forms.NewTextInput("email").
		Email().
		Required(true))
```

The form's `FillUsing()` fills it from a list of values, such as `[]any{"dan@example.com", "ryan@example.com"}`, and the submit handler receives one, such as in a `[]string` field. Each item still has a key, and holds its value under the field's name, so validation errors show at `invitations.<item key>.email`, and callbacks inside an item read it with `ctx.Get("email")`. A hook that sets the items sets them that way too, such as `[]any{map[string]any{"email": "dan@example.com"}}`. The field may be a repeater with `Simple()` too, for a list of lists, or a [custom field](custom-fields).

Calling `Simple()` replaces the `Schema()`, and calling `Schema()` replaces `Simple()`. A simple repeater can't [edit related records](#editing-related-records), as their items need more than one value.

Nested simple repeaters keep the same unframed layout. Use an ordinary outer repeater if users need visually distinct groups.

## Editing items in a table

Use `Table()` to line up fields under shared headings. Pass one `schemas.TableColumn` per immediate component in the item schema, in order, including hidden components and actions you add to `Schema()`. The repeater's own buttons don't need columns, even when you customize them. Filament checks fixed item schemas at startup when available and when rendering the repeater, even if it's empty. If a callback defines each item's schema, Filament checks each row when rendering it, after filling values and defaults:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewRepeater("members").
	Table([]schemas.TableColumn{
		schemas.NewTableColumn("Member").
			MarkAsRequired(true),
		schemas.NewTableColumn("Role").
			Width("12rem"),
	}).
	Schema([]filament.Component{
		forms.NewTextInput("name").
			Label("Member").
			Required(true),
		forms.NewSelect("role").
			Options([]forms.SelectOption{
				forms.NewSelectOption("member", "Member"),
				forms.NewSelectOption("lead", "Team lead"),
			}),
	})
```

`MarkAsRequired(true)` marks the heading only. Use `Required(true)` on the field for validation. Keep meaningful field labels for the stacked layout in narrow containers. The [same column settings](../infolists/repeatable-entry#displaying-a-table) apply to read-only tables.

Pass `nil` or an empty slice to `Table()` to remove the table without changing how items are stored. Calling `Simple()` replaces the table with a [flat list](#repeating-one-field). Configuring a nonempty table after `Simple()` keeps that field but submits each item as a map again.

## Setting the add button's label

The button that adds an item is labelled "Add to" and the repeater's label until you set another using the `AddActionLabel()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRepeater("members").
	AddActionLabel("Add member")
```

<DynamicSetting language="go" methods="AddActionLabel()" expressions="browser" />

## Customizing repeater buttons

Use `ModifyDeleteActionUsing()` to customize the existing delete button. For example, ask for [confirmation](../schemas/actions#asking-for-confirmation) before removing an item from the draft:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewRepeater("members").
	ModifyDeleteActionUsing(func(action *schemas.Action) *schemas.Action {
		return action.RequiresConfirmation(true)
	}).
	Schema([]filament.Component{forms.NewTextInput("name")})
```

Confirming removes the item from the draft. It doesn't submit the form or immediately delete a related record.

You can also customize the other buttons with `ModifyAddActionUsing()`, `ModifyAddBetweenActionUsing()`, `ModifyMoveUpActionUsing()`, `ModifyMoveDownActionUsing()` and `ModifyDuplicateActionUsing()`. Each callback receives a fresh [action](../schemas/actions) with its operation configured. Here the add button gets a new label and icon, and the delete button opens a custom confirmation naming the member:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewRepeater("members").
	ModifyAddActionUsing(func(action *schemas.Action) *schemas.Action {
		return action.
			Label("Invite member").
			Icon(filament.HeroiconPlus)
	}).
	ModifyDeleteActionUsing(func(ctx *filament.Context, action *schemas.Action) (filament.Component, error) {
		return action.
			Label("Remove").
			Modal(schemas.NewModal().
				Heading("Remove " + ctx.String("name") + "?")), nil
	}).
	Schema([]filament.Component{forms.NewTextInput("name")})
```

The contextual callback reads the current item's fields, its schema's subject, `ctx.ItemKey()` and `ctx.ItemIndex()`. The add action runs in the repeater's scope instead. Keep customization callbacks read-only: they run while resolving the schema, not just on click. Return `nil` to keep the supplied action or return another component to replace it. Replacing the component or its `Action()` also replaces the default operation. Calling a customization method again replaces its callback; pass a typed nil function to restore the default.

The repeater's capability settings still control which buttons appear. Default operations check those settings and limits again on the server. Adding a confirmation or a required action form only controls that interaction. Validate the final collection when submitting or persisting the surrounding form.

## Preventing changes to the items

The user adds, deletes, duplicates and reorders items until you prevent it using the `Addable()`, `Deletable()`, `Duplicable()` and `Reorderable()` methods. The fields inside the items stay editable, so a list whose items come from elsewhere can still have its values changed:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Addable(false).
	Deletable(false).
	Duplicable(false).
	Reorderable(false).
	Schema([]filament.Component{forms.NewTextInput("name")})
```

<DynamicSetting language="go" methods="Addable() Deletable() Duplicable() Reorderable()" expressions="browser" />

`Addable()` and `Reorderable()` are worked out for the whole repeater, and `Deletable()` and `Duplicable()` for each item, inside it, so `ctx.Get()` reads the item's own fields:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Deletable(func(ctx *filament.Context) (bool, error) {
		return ctx.String("role") != "owner", nil
	}).
	Schema([]filament.Component{
		forms.NewTextInput("name"),
		forms.NewTextInput("role"),
	})
```

The browser hides buttons for changes these settings don't allow. The server checks the settings again when handling a repeater action request. These settings control the buttons, not what the form submits. Validate the submitted items and authorize changes on the server, including when edits happen locally.

## Inserting items between others

The user adds items at the end of the list. You may also let them add an item between two others using the `AddBetween()` method, which shows a button between each pair of items:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRepeater("members").
	AddBetween(true).
	AddBetweenActionLabel("Add a member here")
```

The new item gets its fields' defaults, and the repeater's `AfterStateUpdated()` hook follows the [same timing](#editing-items-without-a-request) as for an item added at the end. The button is labelled "Insert between" until you set another using the `AddBetweenActionLabel()` method. Adding between items also requires `Addable(true)` and respects [`ItemLimit()`](#limiting-processed-items).

<DynamicSetting language="go" methods="AddBetween() AddBetweenActionLabel()" expressions="browser" />

## Aligning the add button

The add button sits at the start of the line under the items until you move it using the `AddActionAlignment()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	AddActionAlignment(filament.AlignmentCenter)
```

It takes `AlignmentStart`, `AlignmentCenter` or `AlignmentEnd`.

<DynamicSetting language="go" methods="AddActionAlignment()" expressions="browser" />

## Limiting processed items

A repeater processes at most 100 items, `filament.DefaultItemLimit`, until you set another limit using the `ItemLimit()` method. The user can't add or duplicate items past it, and a request with more fails with a `422`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRepeater("members").
	ItemLimit(20)
```

<DynamicSetting language="go" methods="ItemLimit()" expressions="none" />

Its callback works out the limit from the request each time it's needed, without the form's state, since a limit read from the browser's state would let the user raise it.

If several repeaters share a state path, the lowest item limit applies to the list. Each item counts once toward the form's limit.

Every item's components resolve for each request, so keep the limit as low as the form needs. The fields with items in a form hold at most 500 items together, `filament.DefaultFormItemLimit`, so nested repeaters can't multiply. You may change that limit using the form's `ItemLimit()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewForm("settings").
	ItemLimit(1000)
```

A form with many items may also need a higher `SERVER_MAX_INPUT_VARS` setting, which defaults to 1,000. Item keys and field values count toward this limit, and each request must still fit in 512 KiB.

A form filled, or set by a hook, with more items than a limit fails the request, naming the field, since that's a mistake in the app.

These limits bound the work a request may cause. They don't validate how many items the user should add, so check a business requirement, such as a minimum item count, with a [validation rule](overview#adding-validation-rules).

## Item keys and state paths

Each item gets a key when the form fills or the user adds the item. The browser generates keys for local additions. The key follows the repeater's key and state path, so a `name` field in the item `k3f9` of a `members` repeater has the state path `members.k3f9.name`. Validation errors use these state paths, so each shows under its item's field.

Callbacks and expressions inside an item read its fields with `ctx.Get()` or `ctx.String()`, and the fields beside the repeater with `../../`, which leaves the item and then the repeater:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("total").
	Placeholder(func(ctx *filament.Context) (string, error) {
		return ctx.String("quantity") + " less " + ctx.String("../../discount"), nil
	})
```

In `ctx.State`, a repeater's value is `filament.Items`, which keeps the items in order, since Go maps have none. The submit handler receives it as a list.

## Editing related records

Use `Relationship()` when the repeater edits an [owned relationship](persistence#saving-owned-relationships) in a form with an explicit persistence policy:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("notes").
	Relationship[models.Post, models.PostNote]("Notes").
	Schema([]filament.Component{
		forms.NewTextInput("body").
			Required(true),
	})
```

> [!WARNING]
> With persistence enabled, removing an existing item deletes its owned record after authorization. Submitting an empty collection deletes all its existing records. Omitting the collection leaves it unchanged. A repeater added by a dynamic schema loads its authorized records when it appears. See [deleting owned records](persistence#deleting-owned-records).

The component owns relationship configuration, including loading and writes in the form's transaction. The root form's explicit authorization allows its declared owned tree; ordinary relationships need no separate policy. Pass an optional child `ModelPersistence` to add checks, server values or a custom save, never to bypass root denial. Filament does not discover policies automatically.

`Relationship()` automatically preserves each item's `_record` selector through fills, live requests, validation and submission, without rendering an input for it. Both model types are explicit for native Laravel Go queries; the related type can be inferred when a child policy is supplied. `RecordIdentity(true)` remains available for manual fill and submit handlers, which must resolve and authorize selectors themselves; it does not enable persistence.

Browser item keys remain separate from record IDs. Reordering does not change which record an item selects. New items carry `null`; removing an item requests deletion only when the form submits successfully. Existing selectors resolve through the owner's relationship. Creates, updates and deletions require the root write permission and any optional child checks. Configure each nested owned collection's relationship on its own item field.

`_record` is reserved item metadata in this mode. Do not add a field for it or treat it as trusted. Relationship-backed descendants automatically receive the authorized related-model [subject](subjects), with a `nil` record for new items. `RecordIdentity()` alone keeps the inherited subject unchanged. Related persistence callbacks receive the native record and its parent.

If a hook switches an item to a different record, replace the whole item. Changing only `_record` leaves the item's other values in form state and can save them to the wrong record.

Disabled or server-hidden fields that opt into submission reload their protected values from the filled item with the same record selector, including nested collections. An existing selector absent from that authorized fill fails with `422`; new items use field defaults. If a hook or submit reload replaces an item's record selector, the browser replaces that item's whole subtree, discarding concurrent edits intended for the previous record.

Record-backed items have no duplicate button, and direct duplicate requests fail with `403`. To retain row order after saving and reloading, configure an [`OrderColumn()` on the related persistence policy](persistence#ordering-related-records). Without an order column, persisted rows load by primary key. Related-record copying is not supported.

## Setting the items from a hook

A [hook](live-updates#running-a-hook-when-a-field-changes) may set the repeater's value to a list of item values, which get keys as a fill's do. A map of item values keeps its keys, in sorted order:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("team").
	Options([]forms.SelectOption{forms.NewSelectOption("core", "Core team")}).
	Live(true).
	AfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("members", []any{
			map[string]any{"name": "Ada Lovelace"},
			map[string]any{"name": "Alan Turing"},
		})

		return nil
	})
```
