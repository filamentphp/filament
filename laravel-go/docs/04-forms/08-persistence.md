---
title: Model persistence
---

## Introduction

Use `Persistence()` to load and save a Laravel Go model and its owned relationships. By default, the form creates a record; add `RecordUsing()` to edit an existing one. Each form saves independently, even when sibling forms use the same model type.

Use native Laravel Go models and a configured database connection. Data-only forms and passive [subjects](subjects) need no database. `ModelPersistence` replaces the form's `Subject()`, `FillUsing()` and `SubmitUsing()` settings; combining them is a configuration error. Those APIs remain available for manual writes and service-backed forms.

For example, using your application's native `Post` model and authorization helper:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewForm("post").
	Persistence(filament.NewModelPersistence[models.Post]().
		AuthorizeUsing(models.AuthorizePost)).
	Schema([]filament.Component{
		forms.NewTextInput("title").
			Required(true),
		forms.NewTextInput("body"),
	})
```

`models.AuthorizePost` is application code with the signature `func(*filament.Context, filament.PersistenceOperation) error`, not a Filament helper. It must check your authenticated user's permissions for each operation described below.

## Resolving and authorizing records

Use `RecordUsing()` for an existing root. Scope the native lookup to records the current user may access:

<DynamicSetting language="go" methods="RecordUsing() AuthorizeUsing()" expressions="none" />

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/model"

	"app/models"
)

func editPost(selected int64) *filament.ModelPersistence[models.Post] {
	return filament.NewModelPersistence[models.Post]().
		RecordUsing(func(ctx *filament.Context) (*models.Post, error) {
			post, err := model.Query[models.Post]().
				Where("user_id", "=", models.CurrentUser(ctx).ID).
				Find(ctx, selected)
			if err != nil {
				return nil, err
			}

			return &post, nil
		}).
		AuthorizeUsing(models.AuthorizePost)
}
```

A failed lookup retains its error status; it never falls back to creation. Resolution and authorization run on each request that uses the form, not only on submit. Browser IDs and route parameters are selectors, not authorization.

The root persistence requires `AuthorizeUsing()`. Filament fails closed without it and calls it with `PersistenceOperationRead`, `PersistenceOperationCreate` or `PersistenceOperationUpdate` as needed. Root read permission allows loading the declared owned relationship tree; root create or update permission allows writing that tree, including creating, updating and deleting owned descendants. Declare only relationships that belong within that permission boundary. `PersistenceOperationRead` does not grant write permission, and root denial prevents every descendant write, including custom saves.

Child persistence checks are optional and can only restrict this boundary, never bypass it. When configured, child `AuthorizeUsing()` receives `PersistenceOperationRead`, `PersistenceOperationCreate`, `PersistenceOperationUpdate` or `PersistenceOperationDelete` as needed. Delegate checks to your native Laravel policies or gates explicitly; Filament does not discover policies automatically. Authorization callbacks may run more than once, so keep them read-only.

Map each `PersistenceOperation` to your application's native ability using `auth.Authorize()`. These operations describe record work, not the form's UI mode: `PersistenceOperationRead` applies when loading an edit form, and one submission may create, update and delete different related records.

For custom workflows such as publishing, use a manual form with an authorized `SubmitUsing()` handler or a registered component method. A writing method can change state without saving records. Custom `SaveUsing()` callbacks still require normal persistence authorization and cannot replace the root permission check.

In authorization and save callbacks, `ctx.Subject[models.Post]()` supplies the native existing record, or `nil` during creation. A related mapping's `ctx.ParentSubject[models.Post]()` supplies its immediate owner, including a newly saved parent. Handle the error returned by either method. The root has no parent context. Asking for the wrong model type is a developer error. State remains untrusted input, separate from these records.

## Mapping allowed attributes

Fields use their name as the column: `forms.NewTextInput("title")` reads and writes `title`. Use `Attribute("title")` to map a differently named field, such as `forms.NewTextInput("headline")`, to that column. A layout's `StatePath()` nests form values without changing the inferred column.

When the browser omits an editable field, Filament fills it from the authorized record. This applies both to fields present from the start and to fields that appear during editing, even if you submit before the next live update. A stored `null` counts as a value. The field's `FillUsing()` transformation still runs on the stored value. New records use the field's default. In a relationship repeater, `_record` identifies the stored row even after reordering.

If a hook reveals the field again, Filament keeps any edit the browser sends, including an explicit `null`. A value set by the hook or a writing method takes precedence. Hidden and disabled fields still follow their normal protection rules.

Only server-declared fields included in the validated submission are written; Filament does not mass-assign arbitrary JSON. `Submitted(false)` excludes a field from writes without preventing initial filling. Columns excluded from the validated submission stay unchanged on update. Writable primary-key mappings are rejected. Normal defaults, conversion, validation, hidden/disabled protection and submitted-state transformations still apply before persistence. Dynamic schemas are snapshotted from the full state that was validated, before helper fields are excluded or submission transformations run.

Use `Value()` for a server-controlled column without adding it to form state:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewModelPersistence[models.Post]().
	AuthorizeUsing(models.AuthorizePost).
	Value("user_id", func(ctx *filament.Context) (any, error) {
		return models.CurrentUser(ctx).ID, nil
	})
```

<DynamicSetting language="go" methods="Value()" expressions="none" />

`Value()` also accepts a fixed value, but not an expression. Server values override mapped browser input for the same column. Choose values appropriate for both creation and updates; the callback runs for each native write.

Calling `Value()` again for the same column replaces its previous value or callback; replaced callbacks do not run. Values for other columns remain configured.

## Saving owned relationships

Use `Relationship()` on a layout with `StatePath()` for an owned has-one relationship, or on a repeater for an owned has-many relationship. Pass the native relationship name and both model types. For example, if your `Post` model declares `Metadata` and `Comments` relationships:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

forms.NewForm("post").
	Persistence(filament.NewModelPersistence[models.Post]().
		AuthorizeUsing(models.AuthorizePost)).
	Schema([]filament.Component{
		forms.NewTextInput("title"),
		schemas.NewSection("Metadata").
			StatePath("metadata").
			Relationship[models.Post, models.PostMetadata]("Metadata").
			Schema([]filament.Component{forms.NewTextInput("summary")}),
		forms.NewRepeater("comments").
			Relationship[models.Post, models.Comment]("Comments").
			Schema([]filament.Component{forms.NewTextInput("body")}),
	})
```

> [!WARNING]
> Removing an existing collection item deletes its owned record when the form submits successfully. Submitting an empty collection deletes all its existing records. Deletions require the root write permission and any configured child checks.

If a dynamic schema adds the comments repeater after the form loads, Filament fills it from the post's authorized comments. Submitting the form before the browser has received the repeater leaves the comments unchanged. If a later change reveals a disabled field inside an existing item, Filament restores its value from the selected record, even after reordering.

If an `AfterStateUpdated()` hook reveals the repeater, setting a single field or item keeps the other rows in the order the browser sends. If the browser has no list yet, the hook's edits apply to the loaded comments. For example, `ctx.Set("comments.1.body", "Updated")` edits the comment with item key `1` without clearing its `_record`. Setting `comments` itself chooses which rows to keep, and `ctx.Set("comments", []any{})` clears the list.

When replacing a whole item with `ctx.Set("comments.1", ...)`, include its `_record` to update the existing comment. Omitting `_record` creates a new comment in its place on save. For an existing row with the same item key and `_record`, Filament keeps browser edits and nested drafts for fields the hook leaves out. Reusing a key for a different record does not transfer those drafts.

If a hook switches an item to a different record and then edits a field in a nested repeater, the edit applies to the new record's loaded rows. Setting the nested repeater itself replaces those rows.

Related records resolve through the owner's relationship, not a global lookup. Overriding or clearing `Subject()` on a surrounding schema or layout changes its callbacks' context without changing which record supplies mapped attributes or owns the relationship. Related callbacks receive the related-model subject, with a `nil` record for new items. Custom fields embedding `FieldBase` and layouts embedding `ComponentBase` have the same APIs.

Give each relationship a distinct state path within its persistence scope, even when component keys differ. If a plain repeater shares a path with a relationship repeater, the relationship supplies the rows and record identifiers in either declaration order. Use `Submitted(false)` on the plain repeater unless it also maps to an attribute on the owner.

If the plain repeater is hidden and the browser sends no list, revealing the relationship repeater loads the existing rows. Use a separate state path for a visible helper that can appear before the relationship repeater. Otherwise, the browser can send the helper's empty list, which deletes the existing rows when you save.

The submitted shape determines the write:

- A relationship path absent from the validated submission stays unchanged. If the browser includes a relationship collection, it must send a list of distinct, valid item keys. Live updates and submissions reject malformed lists with `422` before any records change.
- A singular object creates or updates the owned record. Explicit `null` deletes it within the root write permission, with `PersistenceOperationDelete` checked when a child authorizer is configured.
- A collection is a list of objects. An item without `_record` (or with `null`) creates a record. An existing `_record` must select a native ID within this parent's relationship; duplicate or out-of-scope selectors fail. Existing rows omitted from the submitted list are deleted within the root write permission and any optional child checks. An empty list deletes all existing rows on that basis.

> [!WARNING]
> `_record` is untrusted record identity, separate from a repeater's browser item key. `Relationship()` automatically preserves it and disables duplication for relationship collections. Never add a writable field for this metadata. A state path or passive subject alone does not opt into persistence. Select relationship integrations are not provided yet.

### Configuring related persistence

Pass one optional `ModelPersistence[Related]` to add child authorization, server values or a custom save. For example, add a comment-specific restriction on top of the root's permission:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

var commentPersistence = filament.NewModelPersistence[models.Comment]().
	AuthorizeUsing(models.AuthorizeComment)

forms.NewRepeater("comments").
	Relationship[models.Post]("Comments", commentPersistence).
	Schema([]filament.Component{forms.NewTextInput("body")})
```

The related type can be inferred when you supply a policy. `models.AuthorizeComment` is application code with the same signature as `models.AuthorizePost`; use `Subject()` and `ParentSubject()` for record-specific checks. Child authorization is optional, including when using `Value()`, `SaveUsing()` or `OrderColumn()`. Reusing a policy as a root still requires explicit authorization. Passing `nil`, multiple policies, or a policy with `RecordUsing()` or `AfterSave()` is a configuration error.

### Ordering related records

To retain row order after saving and reloading, configure an integer order column on the related persistence policy:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

var commentPersistence = filament.NewModelPersistence[models.Comment]().
	OrderColumn("position")

forms.NewRepeater("comments").
	Relationship[models.Post]("Comments", commentPersistence).
	Schema([]filament.Component{forms.NewTextInput("body")})
```

Add the integer `Position` field and `position` column to your related model and table. Filament writes positions starting at 1 in submitted order, after any collection submission transform, and loads by position with the primary key as a tie-breaker. You do not need a position field in the form; submitted attributes and `Value()` cannot override the assigned position.

A custom `SaveUsing()` still receives the normal submitted data, then Filament writes its result's position inside the same transaction. Do not use an immediately checked unique constraint on positions: rows can temporarily share a position during a reorder.

Roots and singular relationships cannot configure an order column. Pass an empty string to `OrderColumn()` to clear it. Without an order column, collections load by primary key and reordering is not persisted.

Without form persistence, a relationship under an application-resolved passive subject can still scope callbacks through the owner's native lookup. It does not automatically fill fields, write records or grant authorization. The subject resolver and manual handlers remain responsible for root access and writes; optional child authorization adds checks. See [subject inheritance](subjects#inheriting-and-overriding-context). The automatic root authorization boundary described on this page applies only to forms with `Persistence()`.

### Using dynamic relationship schemas

Dynamic schemas can read root helpers with `ctx.Get("../../mode")` even when those fields use `Submitted(false)`. A relationship cannot be nested inside a plain data collection: configure the owning repeater's relationship first.

If a repeater's `SubmitUsing()` changes its list, existing rows keep their validated schema by `_record`, not position. New rows match the original new rows in order. Extra rows resolve their schema using field defaults, root state and the related model's subject. Do not rely on reordering new rows to move transient per-item helpers between them.

For extra rows created by that transform, put `SubmittedWhenHidden(true)` or `SubmittedWhenDisabled(true)` on each affected field. Submission opt-ins on the outer repeater do not carry into rebuilt item schemas. Matched rows keep their validated submission settings.

### Deleting owned records

The root and mapped related writes run in one native transaction on one database connection. A failure in a mapped write or authorization check rolls back that transaction. Use one connection for the whole tree. Belongs-to and many-to-many mappings are not supported.

When deleting an owned record, Filament recursively deletes its mapped owned descendants before deleting their owner, in the same transaction and within the root write permission. Optional child authorizers check each deletion. Database cascades and model hooks affecting records outside the mapped tree remain your application's responsibility, including authorization and any further cleanup.

For an omitted row, Filament rebuilds the deletion schema from stored attributes and field defaults, with access to root state. Relationship declarations needed for recursive deletion must be reproducible from that data. Use stored discriminators, stable defaults or fixed layouts, not transient item values or hook-only state that disappears with the row.

Rebuilt items have synthetic keys and positional indexes, not record identities. Never choose a deletion schema from an item key or position.

Hidden layouts and named slots do not skip this deletion discovery or their descendants' authorization checks.

During normal loading, Filament skips dynamic schemas inside a layout or repeater hidden by a fixed setting or server callback, except for [repeaters that opt into hidden submission](../schemas/overview#hiding-components). It still loads related rows and protected values for fixed children. A browser expression can reveal the content again, so Filament still resolves schemas hidden by expressions. Authorize subject lookups independently of visibility.

### Conditioning singular relationship writes

Use `RelationshipCondition()` to decide whether to keep a singular owned record. For example, a helper excluded from writes can control whether to save metadata:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

forms.NewForm("post").
	Persistence(filament.NewModelPersistence[models.Post]().
		AuthorizeUsing(models.AuthorizePost)).
	Schema([]filament.Component{
		forms.NewTextInput("title"),
		forms.NewTextInput("store_metadata").
			Default("yes").
			Submitted(false),
		schemas.NewSection("Metadata").
			StatePath("metadata").
			Relationship[models.Post, models.PostMetadata]("Metadata").
			RelationshipCondition(filament.State("store_metadata").Is("yes")).
			Schema([]filament.Component{forms.NewTextInput("summary")}),
	})
```

> [!WARNING]
> A false condition deletes existing owned data and its mapped descendants; it does not merely hide or ignore it. Every deletion is authorized, and denial rolls back the tree's transaction. Descendant conditions are not evaluated during recursive deletion and cannot prevent it.

<DynamicSetting language="go" methods="RelationshipCondition()" expressions="server" />

The default is `true`, which creates or updates submitted relationship data normally. Each call replaces the previous setting; pass `true` to restore unconditional writes. Calling `Relationship()` does not reset the condition. Custom layouts embedding `ComponentBase` have the same API, but relationship collections do not.

Filament evaluates the condition only for submitted singular relationship data, after validation and against the full source state, before submitted fields are projected or transformed. You can read helpers using `Submitted(false)`. Conditions inside relationship collections retain their original browser-key container and authorized related-model scope: `Subject()` supplies the related record or `nil`, and `ParentSubject()` supplies its owner. `Get()` reads relative to the layout's containing state path, as other layout settings do. A condition error stops the submission without writing data.

Conditions run before the owner is written. For a new root or collection item, its owning record is therefore still `nil` in the condition; write authorization later receives the newly saved parent. Expressions read server-hidden driver fields as `null`, just as other expressions do. Use a callback with `ctx.Get()` when the condition needs a server-only helper's value.

Extra rows introduced by a trusted collection transformation have no validated row snapshot. Their conditions use the reconstructed source state and field defaults described above, rather than another row's frozen condition.

An absent or excluded relationship path stays unchanged, even when the condition is `false`. Loading existing data never evaluates the condition or hides that data. Visibility, disabled state and validation remain independent: a false condition does not bypass validation or make hidden or disabled fields submit. Use the normal field and layout settings for those decisions.

## Continuing after a save

Filament replaces the subject of the saved root and refills the form after a successful submission. `AfterSave()` runs after the transaction commits, with that root in `ctx.Subject[models.Post]()`. Replacing the subject does not select the record for the next request.

<DynamicSetting language="go" methods="AfterSave()" expressions="none" />

To keep editing a newly created record, open an edit URL that identifies it. On each request, use `RecordUsing()` on the root `ModelPersistence` to look up the record within the user's allowed records and authorize it again. If you use `AfterSave()` to store the ID in the session instead, remember that tabs share a session. A single selection per user is only suitable when all tabs should edit the same record.

> [!WARNING]
> If the form can't reload after saving, for example because the user can create a record but can't read it, Filament reports the error on the server and tells the browser the save succeeded without returning any form data. Reload the page before making further changes. Don't retry the write.

Inside an enclosing transaction, `AfterSave()` waits for the outermost commit; rolling back discards it. An error or panic in the hook cannot roll back committed data. Laravel's transaction helpers report it through the application's error reporter rather than failing the committed submission. Do not use it for database work that must be atomic with the mapped writes.

## Replacing the native write

Use `ModelPersistence.SaveUsing()` for a custom write of one mapped model. Its callback receives `*filament.Context` and a decoded input type, and must return the saved native model pointer and an error. Authorization, the surrounding transaction and mapped related writes still run. For a related create, preserve the owning native relationship; Filament checks that the returned record belongs to it.

<DynamicSetting language="go" methods="SaveUsing()" expressions="none" />

The custom callback receives submitted state, not an attribute-filtered write set. It replaces native attribute and server-`Value()` assignment, so explicitly allow-list input and apply server-controlled values yourself. Pass `ctx` to native database calls to retain the transaction; external side effects are not rolled back.

## Deleting a root record

`ModelPersistence` does not delete the root. Implement root deletion as an explicit application action with its own scoped lookup, authorization, transaction and related-record policy. Removing a form, clearing its state or omitting it from a schema never requests root deletion.
