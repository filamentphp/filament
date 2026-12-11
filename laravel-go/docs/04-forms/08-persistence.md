---
title: Model persistence
---

## Introduction

Use `Form.Persistence()` to load and save a native Laravel model and its mapped, owned relationships. Without `RecordUsing()`, the form creates its own root record; with it, the form updates the resolved record. Each form owns an independent root, even when sibling forms use the same model type. Submitting one never saves the others.

Use native Laravel Go models and a configured database connection. Data-only forms and passive [subjects](subjects) need no database. `ModelPersistence` replaces the form's `Subject()`, `FillUsing()` and `SubmitUsing()` settings; combining them is a configuration error. Those APIs remain available for manual writes and service-backed forms.

For example, using your application's native `Post` model and authorization helper:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"app/models"
)

filament.NewForm("post").
	Persistence(filament.NewModelPersistence[models.Post]().
		AuthorizeUsing(models.AuthorizePost)).
	Schema([]filament.Component{
		filament.NewTextInput("title").Required(true),
		filament.NewTextInput("body"),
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

`PersistenceOperation` describes persistence work, not a form's UI mode or a Laravel policy ability. `PersistenceOperationRead` applies when loading an edit form too; explicitly map each operation to the native ability function your application requires, using `auth.Authorize()`. Create, update and delete describe changes to each record, so one submission can require all three for different related records.

Custom workflows such as publishing belong in an authorized `SubmitUsing()` handler or registered component method, with their own native policy checks. A writing component method can change form state without saving records. Filament emits only the four declared persistence operations; converting a custom string to `PersistenceOperation` does not register another operation. Custom `SaveUsing()` callbacks still require the normal persistence authorization and cannot replace the root permission check.

In authorization and save callbacks, `ctx.Subject[models.Post]()` supplies the native existing record, or `nil` during creation. A related mapping's `ctx.ParentSubject[models.Post]()` supplies its immediate owner, including a newly saved parent. Handle the error returned by either method. The root has no parent context. Asking for the wrong model type is a developer error. State remains untrusted input, separate from these records.

## Mapping allowed attributes

Fields infer their native column from their name: `NewTextInput("title")` reads and writes `title`. Use the field's `Attribute("title")` to override that column, for example `NewTextInput("headline").Attribute("title")`. A layout's `StatePath()` nests the source state path without changing the inferred column. Go uses idiomatic string column names; native model attribute descriptors are not required.

Only server-declared fields included in the validated submission are written; Filament does not mass-assign arbitrary JSON. `Submitted(false)` excludes a field from writes without preventing initial filling. Missing submitted paths leave columns unchanged on update. Writable primary-key mappings are rejected. Normal defaults, conversion, validation, hidden/disabled protection and submitted-state transformations still apply before persistence. Dynamic schemas are snapshotted from the full state that was validated, before helper fields are excluded or submission transformations run.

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

`Value()` also accepts a fixed value. Unlike Laravel PHP and Laravel Rust, it does not evaluate expressions. Server values run after mapped input, so they override browser input for the same column. Choose values appropriate for both creation and updates; the callback runs for each native write.

Calling `Value()` again for the same column replaces its previous value or callback; replaced callbacks do not run. Values for other columns remain configured.

## Saving owned relationships

Configure `Relationship()` on a component with a `StatePath()` for an owned singular relationship, or on a field with an item schema for an owned collection. Supply both parent and related type parameters for native Laravel Go relationship queries. Ordinary owned relationships need no separate persistence policy. For example, if your `Post` declares owned `Metadata` and `Comments` relationships:

Keep the native relationship name, model types and layout state path explicit. Laravel PHP can infer relationship names from Repeater names and layout paths from relationship names; Laravel Go keeps typed configuration without untyped overloads or empty-name conventions. Relationship components must have distinct state paths within each persistence scope, even when they have different component keys. Data-only components may still share state paths.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"app/models"
)

filament.NewForm("post").
	Persistence(filament.NewModelPersistence[models.Post]().
		AuthorizeUsing(models.AuthorizePost)).
	Schema([]filament.Component{
		filament.NewTextInput("title"),
		filament.NewSection("Metadata").
			StatePath("metadata").
			Relationship[models.Post, models.PostMetadata]("Metadata").
			Schema([]filament.Component{filament.NewTextInput("summary")}),
		filament.NewRepeater("comments").
			Relationship[models.Post, models.Comment]("Comments").
			Schema([]filament.Component{filament.NewTextInput("body")}),
	})
```

Related records are resolved through the native relationship, not a global model lookup. Descendant field and component callbacks automatically receive the authorized related-model scope, including a `nil` record for new items; you do not need to reconstruct a `Subject()` tree. Custom fields embedding `FieldBase` and custom components embedding `ComponentBase` have the same APIs.

Pass one optional `ModelPersistence[Related]` to add child authorization, server values or a custom save. For example, add a comment-specific restriction on top of the root's permission:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"app/models"
)

filament.NewRepeater("comments").
	Relationship[models.Post]("Comments", filament.NewModelPersistence[models.Comment]().
		AuthorizeUsing(models.AuthorizeComment)).
	Schema([]filament.Component{filament.NewTextInput("body")})
```

The related type can be inferred when you supply a policy. `models.AuthorizeComment` is application code with the same signature as `models.AuthorizePost`; use `Subject()` and `ParentSubject()` for record-specific checks. You can also supply a child policy with only `Value()` or `SaveUsing()` and no authorizer. Supplied policies are copied, so using one on a relationship does not remove the explicit authorization requirement if you reuse it as a root. Passing `nil` or more than one policy is a configuration error. Related policies cannot configure `RecordUsing()` or `AfterSave()`.

To retain row order after saving and reloading, configure an integer order column on the related persistence policy:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"app/models"
)

filament.NewRepeater("comments").
	Relationship[models.Post]("Comments", filament.NewModelPersistence[models.Comment]().
		OrderColumn("position")).
	Schema([]filament.Component{filament.NewTextInput("body")})
```

Add the integer `Position` field and `position` column to your related model and table. Filament writes positions starting at 1 in submitted order, after any collection submission transform, and loads by position with the primary key as a tie-breaker. You do not need a position field in the form; submitted attributes and `Value()` cannot override the assigned position.

A custom `SaveUsing()` still receives the normal submitted data, then Filament writes its result's position inside the same transaction. Do not use an immediately checked unique constraint on positions: rows can temporarily share a position during a reorder.

Roots and singular relationships cannot configure an order column. Pass an empty string to `OrderColumn()` to clear it. Without an order column, collections load by primary key and reordering is not persisted.

Without form persistence, a relationship under an application-resolved passive subject can still scope callbacks through the owner's native lookup. It does not automatically fill fields, write records or grant authorization. The subject resolver and manual handlers remain responsible for root access and writes; optional child authorization adds checks. See [subject inheritance](subjects#inheriting-and-overriding-context). The automatic root authorization boundary described on this page applies only to forms with `Persistence()`.

Dynamic schemas retain the full root state and each item's original browser-key container, so they may read root helpers such as `ctx.Get("../../mode")` even when those helpers use `Submitted(false)`. A relationship cannot be nested inside a plain, nonrelationship collection: configure the owning collection's relationship first, rather than treating its entire value as an attribute.

When a trusted repeater submission transform changes the list, existing rows retain their validated schema by `_record`, not by list position. Rows with no record selector correspond only to original new rows, consumed in their original order. Additional rows created by the transform resolve the normal schema using field defaults in a separate synthetic row container, with the full root source state and the related model's authorization scope. Do not rely on inserting or reordering indistinguishable new rows to carry transient per-item helpers to a different row.

Transform-created rows rebuild only their item schema, without the containing repeater's ancestor submission opt-ins. Hidden or disabled fields still need the normal submission opt-ins; set `SubmittedWhenHidden(true)` or `SubmittedWhenDisabled(true)` on the affected field rather than relying on an outer repeater. Source-matched rows keep their full validated submission snapshot.

The submitted shape determines the write:

- An absent relationship path leaves it unchanged.
- A singular object creates or updates the owned record. Explicit `null` deletes it within the root write permission, with `PersistenceOperationDelete` checked when a child authorizer is configured.
- A collection is a list of objects. An item without `_record` (or with `null`) creates a record. An existing `_record` must select a native ID within this parent's relationship; duplicate or out-of-scope selectors fail. Existing rows omitted from the submitted list are deleted within the root write permission and any optional child checks. An empty list deletes all existing rows on that basis.

> [!WARNING]
> `_record` is untrusted record identity, separate from a repeater's browser item key. `Relationship()` automatically preserves it and disables duplication for relationship collections. Never add a writable field for this metadata. A state path or passive subject alone does not opt into persistence. Select relationship integrations are not provided yet.

The root and mapped related writes run in one native transaction on one database connection. A failure in a mapped write or authorization check rolls back that transaction. Use one connection for the whole tree. Belongs-to and many-to-many mappings are not supported.

When deleting an owned record, Filament recursively deletes its mapped owned descendants before deleting their owner, in the same transaction and within the root write permission. Optional child authorizers check each deletion. Database cascades and model hooks affecting records outside the mapped tree remain your application's responsibility, including authorization and any further cleanup.

An omitted row has no browser item state. Filament reconstructs its deletion schema from stored native attributes and field defaults, retaining the full root source state in a separate synthetic row container. Relationship declarations that control recursive deletion must be reproducible from that server data. Do not make them depend on transient per-item browser values or hook-only state that disappears when an item is removed; use a stored discriminator, a stable default, or fixed relationship containers instead.

Reconstructed item callbacks still receive an item key and zero-based index. Rows added by a trusted collection transform use a synthetic key and their submitted position. An omitted row without a source item uses a synthetic key and its position in the related-record traversal. Neither identifies a persisted record: choose deletion schemas from stored values and defaults, never item keys or positions.

Hidden layouts and named slots do not skip this deletion discovery or their descendants' authorization checks. During normal loading, hidden dynamic schemas stay unevaluated; fixed children still load their protected server values.

### Conditioning singular relationship writes

Use `RelationshipCondition(false)` on a singular relationship layout to skip creating its owned record, or to delete an existing record through the root write permission, optional child `PersistenceOperationDelete` checks and recursive deletion. The default is `true`, which creates or updates submitted relationship data normally:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"app/models"
)

filament.NewSection("Metadata").
	StatePath("metadata").
	Relationship[models.Post, models.PostMetadata]("Metadata").
	RelationshipCondition(false).
	Schema([]filament.Component{filament.NewTextInput("summary")})
```

<DynamicSetting language="go" methods="RelationshipCondition()" expressions="server" />

For example, use `RelationshipCondition(filament.State("metadata_mode").Is("enabled"))`. The last call replaces the previous boolean, callback or expression without evaluating a replaced callback. Set it to `true` to restore unconditional create/update. Calling `Relationship()` replaces the relationship and its optional child persistence configuration, but leaves the independently configured condition unchanged, regardless of call order. Custom layouts embedding `ComponentBase` have the same API; relationship collections do not have this setting.

Filament evaluates the condition only for submitted singular relationship data, after validation and against the full source state, before submitted fields are projected or transformed. You can read helpers using `Submitted(false)`. Conditions inside relationship collections retain their original browser-key container and authorized related-model scope: `Subject()` supplies the related record or `nil`, and `ParentSubject()` supplies its owner. `Get()` reads relative to the layout's containing state path, as other layout settings do. A condition error stops the submission without writing data.

Conditions run before the owner is written. For a new root or collection item, its owning record is therefore still `nil` in the condition; write authorization later receives the newly saved parent. Expressions read server-hidden driver fields as `null`, just as other expressions do. Use a callback with `ctx.Get()` when the condition needs a server-only helper's value.

Extra rows introduced by a trusted collection transformation have no validated row snapshot. Their conditions use the reconstructed source state and field defaults described above, rather than another row's frozen condition.

An absent or excluded relationship path stays unchanged, even when the condition is `false`. Loading existing data never evaluates the condition or hides that data. Visibility, disabled state and validation remain independent: a false condition does not bypass validation or make hidden or disabled fields submit. Use the normal field and layout settings for those decisions.

> [!WARNING]
> Returning `false` can delete existing owned records and their mapped descendants. Every deletion is authorized, and denial rolls back the tree's transaction. Descendant relationship conditions are not evaluated when their owner is being deleted and cannot prevent recursive cleanup; conditions govern submitted relationship data, not recursive cleanup.

## Continuing after a save

Filament replaces the subject of the saved root and refills the form after a successful submission. `AfterSave()` runs after the transaction commits, with that root in `ctx.Subject[models.Post]()`. Use it to store a server-session continuation or arrange an edit-route continuation, so a later request resolves the newly created record rather than creating again. Replacing the subject is request-local; it does not select a record for the next request.

<DynamicSetting language="go" methods="AfterSave()" expressions="none" />

Inside an enclosing transaction, `AfterSave()` waits for the outermost commit; rolling back discards it. An error in the hook cannot roll back committed data and follows native Laravel after-commit error handling: transaction helpers report it through the application's error reporter rather than failing the committed submission. Do not use it for database work that must be atomic with the mapped writes.

## Replacing the native write

Use `ModelPersistence.SaveUsing()` for a custom write of one mapped model. Its callback receives `*filament.Context` and a decoded input type, and must return the saved native model pointer and an error. Authorization, the surrounding transaction and mapped related writes still run. For a related create, preserve the owning native relationship; Filament checks that the returned record belongs to it.

<DynamicSetting language="go" methods="SaveUsing()" expressions="none" />

The custom callback receives submitted state, not an attribute-filtered write set. It replaces native attribute and server-`Value()` assignment, so explicitly allow-list input and apply server-controlled values yourself. Pass `ctx` to native database calls to retain the transaction; external side effects are not rolled back.

## Deleting a root record

ModelPersistence does not delete the root. Implement root deletion as an explicit application action with its own scoped lookup, authorization, transaction and related-record policy. Removing a form, clearing its state or omitting it from a schema never requests root deletion.
