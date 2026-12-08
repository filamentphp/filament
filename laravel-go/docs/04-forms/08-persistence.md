---
title: Persistence
---

## Introduction

Use `Form.Persistence()` to load and save a native Laravel model and its mapped, owned relationships. Without `RecordUsing()`, the form creates its own root record; with it, the form updates the resolved record. Each form owns an independent root, even when sibling forms use the same model type. Submitting one never saves the others.

Use native Laravel Go models and a configured database connection. Data-only forms and passive [model binding](model-binding) need no database. Persistence replaces the form's `Binding()`, `FillUsing()` and `SubmitUsing()` settings; combining them is a configuration error. Those APIs remain available for manual writes and service-backed forms.

For example, using your application's native `Post` model and authorization helper:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"app/models"
)

filamentlaravel.NewForm("post").
	Persistence(filamentlaravel.NewPersistence[models.Post]().
		AuthorizeUsing(models.AuthorizePost).
		Attribute("headline", "title").
		Attribute("body", "body")).
	Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("headline").Required(true),
		filamentlaravel.NewTextInput("body"),
	})
```

`models.AuthorizePost` is application code with the signature `func(*filamentlaravel.Context, filamentlaravel.Operation) error`, not a Filament helper. It must check your authenticated user's permissions for each operation described below.

## Resolving and authorizing records

Use `RecordUsing()` for an existing root. Scope the native lookup to records the current user may access:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/model"
	"app/models"
)

func editPost(selected int64) *filamentlaravel.Persistence[models.Post] {
	return filamentlaravel.NewPersistence[models.Post]().
		RecordUsing(func(ctx *filamentlaravel.Context) (*models.Post, error) {
			post, err := model.Query[models.Post]().
				Where("user_id", "=", models.CurrentUser(ctx).ID).
				Find(ctx, selected)
			if err != nil {
				return nil, err
			}
			return &post, nil
		}).
		AuthorizeUsing(models.AuthorizePost).
		Attribute("headline", "title")
}
```

A failed lookup retains its error status; it never falls back to creation. Resolution and authorization run on each request that uses the form, not only on submit. Browser IDs and route parameters are selectors, not authorization.

Every mapping requires `AuthorizeUsing()`. Filament fails closed without it and calls it with `OperationRead`, `OperationCreate`, `OperationUpdate` or `OperationDelete` as needed. Delegate these checks to your native Laravel policies or gates. `OperationRead` protects loading records into state or callback context; it does not grant write permission. The callback may run more than once, so keep it read-only.

In authorization and save callbacks, `ctx.Record[models.Post]()` supplies the native existing record, or `nil` during creation. A related mapping's `ctx.ParentRecord[models.Post]()` supplies its immediate owner, including a newly saved parent. Handle the error returned by either method. The root has no parent context. Asking for the wrong model type is a developer error. State remains untrusted input, separate from these records.

## Mapping allowed attributes

`Attribute("headline", "title")` maps a state path to a native database column in both directions. Only configured attributes are loaded and written by the native writer; Filament does not mass-assign the form state. Missing submitted paths leave columns unchanged on update. Writable primary-key mappings are rejected. Normal defaults, conversion, validation, hidden/disabled protection and submitted-state transformations still apply before persistence.

Use `Value()` for a server-controlled column without adding it to form state:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"app/models"
)

filamentlaravel.NewPersistence[models.Post]().
	AuthorizeUsing(models.AuthorizePost).
	Attribute("headline", "title").
	Value("user_id", func(ctx *filamentlaravel.Context) (any, error) {
		return models.CurrentUser(ctx).ID, nil
	})
```

`Value()` also accepts a fixed value. Server values run after mapped input, so they override browser input for the same column. Choose values appropriate for both creation and updates; the callback runs for each native write.

## Saving owned relationships

Add `HasOne()` or `HasMany()` with a form state path, a native relationship and another mapping. For example, if your `Post` declares owned `Metadata` and `Comments` relationships:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"app/models"
)

filamentlaravel.NewPersistence[models.Post]().
	AuthorizeUsing(models.AuthorizePost).
	Attribute("headline", "title").
	HasOne("metadata", "Metadata", filamentlaravel.NewPersistence[models.PostMetadata]().
		AuthorizeUsing(models.AuthorizeMetadata).
		Attribute("summary", "summary")).
	HasMany("comments", "Comments", filamentlaravel.NewPersistence[models.Comment]().
		AuthorizeUsing(models.AuthorizeComment).
		Attribute("body", "body"))
```

The related authorization helpers are application code with the same signature as `models.AuthorizePost`. Each must check its own model operations and ownership using `Record()` and `ParentRecord()`. Related records are resolved through the native relationship, not a global model lookup. Related mappings cannot configure `RecordUsing()` or `AfterSave()`.

The submitted shape determines the write:

- An absent relationship path leaves it unchanged.
- A singular object creates or updates the owned record. Explicit `null` deletes it after `OperationDelete` authorization.
- A collection is a list of objects. An item without `_record` (or with `null`) creates a record. An existing `_record` must select a native ID within this parent's relationship; duplicate or out-of-scope selectors fail. Existing rows omitted from the submitted list are individually authorized for deletion. An empty list deletes all existing rows after authorization.

> [!WARNING]
> `_record` is untrusted record identity, separate from a repeater's browser item key. Enable [`RecordIdentity(true)`](repeater#editing-related-records) on each repeater that edits a mapped collection. Without it, selectors are lost: items become creates and omitted existing records become deletes. A state path or passive binding alone does not connect a component to a related record. Select and Section persistence integrations are not provided yet.

The root and mapped related writes run in one native transaction on one database connection. A failure in a mapped write or authorization check rolls back that transaction. Use one connection for the whole tree. Belongs-to and many-to-many mappings are not supported.

When deleting an owned record, Filament recursively authorizes and deletes its mapped owned descendants before deleting their owner, in the same transaction. Database cascades and model hooks affecting records outside the mapped tree remain your application's responsibility, including authorization and any further cleanup.

## Continuing after a save

Filament rebinds the saved root and refills the form after a successful submission. `AfterSave()` runs after the transaction commits, with that root in `ctx.Record[models.Post]()`. Use it to store a server-session continuation or arrange an edit-route continuation, so a later request resolves the newly created record rather than creating again. Rebinding is request-local; it does not select a record for the next request.

Inside an enclosing transaction, `AfterSave()` waits for the outermost commit; rolling back discards it. An error in the hook cannot roll back committed data and follows native Laravel after-commit error handling: transaction helpers report it through the application's error reporter rather than failing the committed submission. Do not use it for database work that must be atomic with the mapped writes.

## Replacing the native write

Use `Persistence.Save()` for a custom write of one mapped model. Its callback receives `*filamentlaravel.Context` and a decoded input type, and must return the saved native model pointer and an error. Authorization, the surrounding transaction and mapped related writes still run. For a related create, preserve the owning native relationship; Filament checks that the returned record belongs to it.

The custom callback receives submitted state, not an attribute-filtered write set. It replaces native attribute and server-`Value()` assignment, so explicitly allow-list input and apply server-controlled values yourself. Pass `ctx` to native database calls to retain the transaction; external side effects are not rolled back.

## Deleting a root record

Persistence does not delete the root. Implement root deletion as an explicit application action with its own scoped lookup, authorization, transaction and related-record policy. Removing a form, clearing its state or omitting it from a schema never requests root deletion.
