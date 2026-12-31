---
title: Model persistence
---

## Introduction

You may load and save Laravel Go model attributes from your fields and relationships using the `Persistence()` method. The `filament.NewModelPersistence()` type parameter names its model: without a record, the form creates one, and an existing record from the form's `Subject()` is updated. For plain Go values, use a [subject](subjects) with your own handlers.

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"

	"app/models"
)

func ManagePosts(ctx context.Context, user *models.User) error {
	// Check the user's permission...
	return auth.Allow(false)
}

forms.NewForm("post").
	Persistence(filament.NewModelPersistence[models.Post]().
		AuthorizeUsing(func(ctx *filament.Context, operation filament.PersistenceOperation) error {
			return auth.Authorize(ctx, ManagePosts)
		})).
	Schema([]filament.Component{
		forms.NewTextInput("title").
			Required(true),
	})
```

The root persistence requires `AuthorizeUsing()`, which grants access by returning `nil`, and covers the record's owned relationships too. The `filament.PersistenceOperation` is `PersistenceOperationRead` when loading, and `PersistenceOperationCreate`, `PersistenceOperationUpdate` or `PersistenceOperationDelete` for each record a submission changes.

Persistence fills and submits the form, so you can't combine it with the form's `FillUsing()` or `SubmitUsing()`.

## Resolving and authorizing records

Use `Subject()` to resolve an existing root through a scoped model query. For example, in an authenticated application whose posts belong to users:

<DynamicSetting language="go" methods="AuthorizeUsing()" expressions="none" />

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"

	"app/models"
)

forms.NewForm("post").
	Subject(filament.NewSubject[models.Post]().
		ResolveUsing(func(ctx *filament.Context) (*models.Post, error) {
			post, err := model.Query[models.Post]().
				Where("user_id", "=", models.CurrentUser(ctx).ID).
				Find(ctx, ctx.Request().URL.Query().Get("post"))
			if err != nil {
				return nil, err
			}

			return &post, nil
		})).
	Persistence(filament.NewModelPersistence[models.Post]().
		AuthorizeUsing(models.AuthorizePost)).
	ProtectAgainstConflicts(true)
```

Open this page with a query such as `/admin/posts?post=123`. A missing or denied record keeps its status. Callbacks read the record with `ctx.Subject[models.Post]()`, which is `nil` when creating.

Check ownership in `AuthorizeUsing()` too. With conflict protection enabled, Filament checks read and update access on the locked record without repeating your scoped query.

## Resolving concurrent edits

Use `ProtectAgainstConflicts(true)` on a form with `ModelPersistence` to check for conflicting edits, including in a modal. This is off by default. Pass `false` to turn it off again.

If your form saves through `SubmitUsing()` instead, see [protecting manual edits](subjects#protecting-manual-edits).

Protection applies when editing an existing record. You don't need a timestamp column or live updates.

When you save, Filament compares your draft with the values you opened and the values now in the database. If you edit the title and someone else edits the summary, Filament saves both changes.

If you both change the same field to different values, Filament saves nothing. Choose which values to keep, then save again. Filament checks the choices against the latest values and validates the combined changes before writing.

Filament only shows values you can still read. If the record disappears, you lose access or you switch accounts before saving, Filament removes the editor and prevents further saves.

Filament matches owned repeater items by record key, even after reordering. If someone edits an item you remove, or you make incompatible changes to the list, open the latest version in another tab and reapply the edits you want to keep.

### Refreshing untouched fields

Use a [refresh action](../actions/overview#refreshing-a-form) or enable [real-time updates](../schemas/realtime#refreshing-an-edit-form) on the protected form. Filament resolves the subject again and fills the form from its persistence mapping without submitting, validating or running pending field hooks.

Filament keeps edits, including cleared fields and changes made during the refresh. Only values the form adopts become the starting point for the next comparison.

### Distinguishing records that reuse a key

If your application reuses primary keys, use `GenerationUsing()` on the root or related persistence to identify each lifetime of a record. Return a string or integer that changes on recreation or restoration and stays the same on ordinary updates:

```go
import "github.com/filamentphp/filament-laravel-go"

type Post struct {
	ID         int64
	Generation string
}

filament.NewModelPersistence[Post]().
	GenerationUsing(func(ctx *filament.Context, post *Post) (string, error) {
		return post.Generation, nil
	})
```

<DynamicSetting language="go" methods="GenerationUsing()" expressions="none" />

Without a generation, Filament treats a record with the same key as the same record.

## Mapping allowed attributes

Each field reads and writes the attribute with its name. Use `Attribute()` when they differ, such as `forms.NewTextInput("headline").Attribute("title")`. A section's `StatePath()` doesn't change the attribute, and Filament writes only mapped fields.

When a schema callback adds a field, the field starts with the record's stored value, or its default for a new record. Use `Submitted(false)` to load a field without writing it.

You may set an attribute from the server, without a field, using the `Value()` method. It overrides any submitted value for the same attribute:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewModelPersistence[models.Post]().
	Value("user_id", func(ctx *filament.Context) (int64, error) {
		return models.CurrentUser(ctx).ID, nil
	})
```

When the server value matches the model field's type, Filament assigns it directly. This lets you use values such as `crypt.Encrypted[string]` that can't be encoded as JSON.

<DynamicSetting language="go" methods="Value()" expressions="server" />

## Linking existing records

Use a [relationship select](select#integrating-with-a-model-relationship) for a `belongs_to` foreign key or `belongs_to_many` pivot rows, or a [relationship checkbox list](checkbox-list#integrating-with-a-model-relationship) to check a user's roles. Each of these fields requires `AuthorizeOptionUsing()` in addition to the form's authorization.

If a pivot row links the record to the current tenant, removing that link rolls back the save before `AfterCreate()` or `AfterUpdate()` runs.

You can also [link existing records from a custom field](custom-fields#linking-existing-records).

## Saving linked records

To edit a customer's details on an order form, pass the name of the order's `belongs_to` relationship to `Relationship()` on a section or another layout. Authorize reading, creating and updating the customer separately, even when the user can edit the order:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"

	"app/models"
)

type Order struct {
	ID         int64
	CustomerID *int64
	Customer   *models.User `model:"belongs_to"`
}

var customers = filament.NewModelPersistence[models.User]().
	AuthorizeUsing(func(ctx *filament.Context, operation filament.PersistenceOperation) error {
		return auth.Allow(models.CurrentUser(ctx).IsAdmin)
	})

schemas.NewSection("Customer").
	Relationship[Order, models.User]("Customer").
	RelationshipPersistence(customers).
	Schema([]filament.Component{
		forms.NewTextInput("name"),
		forms.NewTextInput("email").
			Email(),
	})
```

Use the layout on a form with `Persistence()` or in a resource's create or edit form. Filament saves the order first, then updates its customer or creates one and saves the link on the order.

Make `customer_id` nullable and use the same database connection for both models so a failed write or denied permission rolls back the whole save.

Filament ignores changes to a hidden, disabled or omitted section. If the order already has a link but the customer can't be found or is outside the current tenant, Filament ignores the section's changes and keeps the link. An authorization denial fails the request.

### Making a linked record optional

To link a customer only when the name is filled, call `RelationshipCondition(filament.State("customer.name").IsFilled())` on the section. A false condition or a `nil` value for the entire section clears the link without creating or deleting a customer.

### Creating a polymorphic record

For a `morph_to` relationship, make both `customer_id` and `customer_type` nullable. Register the concrete models in `laravel.Options.Morphs` and pass a `ModelPersistence` with `AuthorizeUsing()` for each to `RelationshipPersistence()`.

Pass `RelationshipRelatedModel(model.MorphName[Organization]())` to create an organization, or choose the model from form state. For example, place `forms.NewCheckbox("is_company").Submitted(false)` alongside the section to choose the type without saving the checkbox on the order:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/model"
)

type Customer interface{ IsCustomer() }

type User struct {
	ID   int64
	Name string
}

func (User) IsCustomer() {}

type Organization struct {
	ID   int64
	Name string
}

func (Organization) IsCustomer() {}

var _ Customer = (*User)(nil)
var _ Customer = (*Organization)(nil)

type Order struct {
	ID           int64
	CustomerID   *int64
	CustomerType *string
	Customer     Customer `model:"morph_to"`
}

func CustomerSection(people *filament.ModelPersistence[User], companies *filament.ModelPersistence[Organization]) filament.Component {
	return schemas.NewSection("Customer").
		Relationship[Order, Customer]("Customer").
		RelationshipPersistence(people, companies).
		RelationshipRelatedModel(func(ctx *filament.Context) (string, error) {
			if ctx.Get("is_company") == true {
				return model.MorphName[Organization](), nil
			}

			return model.MorphName[User](), nil
		}).
		Schema([]filament.Component{forms.NewTextInput("name")})
}
```

<DynamicSetting language="go" methods="RelationshipRelatedModel()" expressions="none" />

Filament always edits an existing customer using its stored type. To leave a missing customer unlinked, omit `RelationshipRelatedModel()`, call `WithoutRelationshipRelatedModel()` or return `"", nil` from the callback.

## Saving owned relationships

You may load and save a has-many or morph-many relationship's records using a repeater's `Relationship()` method. Pass the owning model and the related model as type parameters, and the relationship's name:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	Schema([]filament.Component{
		forms.NewTextInput("body").
			Required(true),
	})
```

For a has-one or morph-one relationship, call `Relationship[models.Post, models.PostMetadata]("Metadata")` on a section. Its fields read and write the related record's attributes, and its state path defaults to the relationship's name, such as `metadata`. A form has no `Relationship()` of its own: it starts a fresh state boundary, so put the relationship on a section inside it.

The relationship must be a `has_one`, `has_many`, `morph_one` or `morph_many` field declared with the `model` tag on the owning model. The form around it needs root persistence, or the relationship only gives callbacks the related records without saving them.

For a morph-one or morph-many relationship, Filament sets the related record's type and key columns, such as `addressable_type` and `addressable_id`, when it creates the record, and refuses a save that would move the record to another parent.

> [!WARNING]
> Submitting an empty repeater deletes all its records.

Permission to save the main record covers the relationship. Each item holds its record's key in `_record`, which is untrusted input, so Filament looks it up through the relationship. If a hook switches an item to a different record, replace the whole item, since changing only `_record` could save its other values to the wrong record.

### Authorizing related records

You may add authorization for the related records by passing a `ModelPersistence` to `RelationshipPersistence()`. It can only restrict what the root's authorization allows:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		AuthorizeUsing(models.AuthorizeComment))
```

The same `ModelPersistence` accepts `Value()` and `SaveUsing()` for the related records, but not `AfterSave()`.

### Making a singular relationship optional

You may pass a condition to a section's `RelationshipCondition()` method to choose whether its record should exist. When it's false, Filament doesn't create the record, or deletes the existing one:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

schemas.NewSection("Metadata").
	Relationship[models.Post, models.PostMetadata]("Metadata").
	RelationshipCondition(filament.State("metadata.summary").IsFilled()).
	Schema([]filament.Component{
		forms.NewTextInput("summary"),
	})
```

The condition accepts a `bool`, a callback or an expression, which only the server evaluates. Repeaters don't accept a condition.

### Removing related records

The submitted values decide which related records Filament saves or deletes:

- A related record whose path isn't submitted stays unchanged.
- A section's `null` value deletes its record.
- Repeater items that are left out of the submitted list delete their records.

Each deletion is authorized first. Use `Submitted(false)` on a repeater to show its records without saving them.

### Saving related row order

You may save the order of a repeater's records to an integer column using the repeater's `OrderColumn()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	OrderColumn("position").
	Schema([]filament.Component{
		forms.NewTextInput("body"),
	})
```

Filament writes positions from `1` in the submitted order, and loads the records in that order. Without an order column, records load in the order of the relationship's query, then by primary key, and reordering isn't saved.

When saving a relationship, Filament checks `Deletable()` against each removed item's stored data. With an `OrderColumn()`, it also rejects changes to the relative order of saved items when `Reorderable()` returns `false`.

### Editing pivot records

The repeater saves its items to the related model, not to the pivot table, so it can't use a `belongs_to_many` relationship. To edit each row of a pivot table as an item, use a `has_many` relationship to a pivot model, such as an `OrderProducts` relationship on an `Order` model.

The pivot model needs its own primary key column, such as `ID`, so Filament can tell which rows to create, update and delete.

Then use that relationship with the repeater:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("order_products").
	Relationship[models.Order, models.OrderProduct]("OrderProducts").
	Schema([]filament.Component{
		forms.NewTextInput("product_id").
			Integer().
			Required(true),
		forms.NewTextInput("quantity").
			Integer().
			Required(true),
	})
```

### Mutating related item data before filling the field

You may mutate the data for a related item before it is filled into the field using the `MutateDataBeforeFillUsing()` method. It receives the item's data and returns the modified map:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		MutateDataBeforeFillUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
			body, _ := data["body"].(string)
			data["body"] = strings.TrimSpace(body)

			return data, nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

### Mutating related item data before creating

You may mutate the data for a new related item before it is created using the `MutateDataBeforeCreateUsing()` method. It receives the item's data and returns the modified map:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		MutateDataBeforeCreateUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
			data["body"] = "New: " + ctx.String("body")

			return data, nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

Only mapped attributes are written, so use [`Value()`](#mapping-allowed-attributes) for a server-controlled column, such as the current user's ID.

### Mutating related item data before saving

You may mutate the data for an existing related item before it is saved using the `MutateDataBeforeSaveUsing()` method. It receives the item's data and returns the modified map:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		MutateDataBeforeSaveUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
			body, _ := data["body"].(string)
			data["body"] = strings.TrimSpace(body)

			return data, nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

These callbacks run after authorization, before the attributes are written or [`SaveUsing()`](#replacing-the-native-write) runs.

### Running code after creating a related item

You may run code after a new related item is created using the `AfterCreate()` method. It receives the data that created the record and the record:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		AfterCreate(func(ctx *filament.Context, data map[string]any, comment *models.Comment) error {
			// ...

			return nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

`AfterCreate()`, `AfterUpdate()` and `AfterDelete()` run inside the save transaction. If a hook or a later write fails, the entire save rolls back, including database writes the hooks made using `ctx`.

For work that should only run after commit, use [`AfterSave()`](#continuing-after-a-save) on the form's root mapping, not the relationship.

### Running code after updating a related item

You may run code after an existing related item is updated using the `AfterUpdate()` method. It receives the data that updated the record and the record:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		AfterUpdate(func(ctx *filament.Context, data map[string]any, comment *models.Comment) error {
			// ...

			return nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

### Running code after deleting a related item

You may run code after a related item is deleted using the `AfterDelete()` method. It receives the deleted record, whose fields you can still read:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/db"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		AfterDelete(func(ctx *filament.Context, comment *models.Comment) error {
			return db.Table("deleted_comments").Insert(ctx, db.Values{"comment_id": comment.ID})
		})).
	Schema([]filament.Component{
		// ...
	})
```

### Modifying the related records query

You may limit which related records the repeater loads using the `ModifyQueryUsing()` method. It receives the relationship query and returns the query to use:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"

	"app/models"
)

forms.NewRepeater("pinned_comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		ModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[models.Comment]) *model.Builder[models.Comment] {
			return query.Where("position", "<", 3)
		})).
	Schema([]filament.Component{
		// ...
	})
```

The repeater only loads, selects and deletes records matching the query. When Filament deletes a parent record, it ignores the repeater's filters for its children but still applies [tenant scoping](../panels/tenancy#scoping-models-to-the-current-tenant).

### Modifying related records after retrieval

You may filter or reorder the related records after they are retrieved using the `ModifyRecordsUsing()` method. It receives the records and returns the records to fill the repeater with:

```go
import (
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		ModifyRecordsUsing(func(ctx *filament.Context, comments []models.Comment) ([]models.Comment, error) {
			return slices.DeleteFunc(comments, func(comment models.Comment) bool {
				return strings.TrimSpace(comment.Body) == ""
			}), nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

Saving only deletes removed items whose records this callback returns, so two repeaters can split one relationship between them.

For a tenant-scoped model, the callback receives only the current tenant's matching records. Returning an ID outside that set results in a `404`.

### Keeping writes in one transaction

Filament saves the record and its relationships in one database transaction, so a failed write or denied authorization rolls back the others. Changes outside the database, such as emails, aren't rolled back.

### Resolving dynamic schemas when deleting records

When it deletes a repeater item, Filament works out the item's schema from its stored attributes and defaults, so it can delete the item's own relationships. Choose an item's schema from its stored values, not from values only a hook sets.

If Filament can't check a nested record's relationships without running a hidden schema callback, it refuses to delete the parent item. Use a fixed schema for the nested record if users need to delete the parent while that relationship is hidden.

## Continuing after a save

After a save, an ordinary form fills from the saved record. A [direct submission](../panels/pages#submitting-a-form-directly) redirects instead.

Use `AfterSave()` on the form's root mapping to run code once the transaction commits, such as clearing a cached list of recent posts:

<DynamicSetting language="go" methods="AfterSave()" expressions="none" />

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/cache"

	"app/models"
)

filament.NewModelPersistence[models.Post]().
	AfterSave(func(ctx *filament.Context) error {
		return cache.Forget(ctx, "posts.recent")
	})
```

The saved record lasts for the current request only. To keep editing a new record, open a URL that identifies it, such as `/admin/posts?post=123`.

> [!WARNING]
> If loading the saved record or `AfterSave()` fails, the write has already committed. Don't retry it. An ordinary form still reports a successful save. A direct submission returns a server error instead of redirecting if `AfterSave()` fails before the response. If you wrap the request in another transaction, `AfterSave()` waits for that transaction to commit.

## Replacing the native write

You may replace how Filament writes a record's attributes using the `SaveUsing()` method. It receives the submitted values, decoded into the type its second argument declares, and returns the saved model. Authorization, the transaction and relationship writes still run:

<DynamicSetting language="go" methods="SaveUsing()" expressions="none" />

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/model"

	"app/models"
)

type PostInput struct {
	Title string `json:"title"`
}

filament.NewModelPersistence[models.Post]().
	SaveUsing(func(ctx *filament.Context, input PostInput) (*models.Post, error) {
		post := &models.Post{}
		if existing, err := ctx.Subject[models.Post](); err != nil {
			return nil, err
		} else if existing != nil {
			copied := *existing
			post = &copied
		}

		post.Title = input.Title
		if err := model.Save(ctx, post); err != nil {
			return nil, err
		}

		return post, nil
	})
```

The input holds every submitted value, so write only the attributes you allow. `SaveUsing()` also replaces the `Value()` assignments, so apply server-controlled values yourself.

With conflict protection enabled, `SaveUsing()` receives the merged values after the usual submission transformations. Update the supplied record using the same context and return it. If a transformation loses information, such as rounding a price for display, keep the original value from the record when the displayed value hasn't changed.

If you make additional writes, check for conflicts atomically with each write yourself, even in the same transaction.

### Replacing the insert of a new record

You may replace only the insert of a new record using the `CreateUsing()` method. It receives the `Context`, the new record and the columns to write, which already hold the mapped attributes, `Value()` assignments and tenant relationship. Fill the record with the created row, such as to reuse an existing record:

```go
import (
	"database/sql"
	"errors"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/models"
)

filament.NewModelPersistence[models.Post]().
	CreateUsing(func(ctx *filament.Context, post *models.Post, attributes db.Values) error {
		query, err := ctx.NewQuery[models.Post]()
		if err != nil {
			return err
		}
		existing, err := query.WhereEq("title", attributes["title"]).First(ctx)
		if !errors.Is(err, sql.ErrNoRows) {
			*post = existing

			return err
		}

		return model.Create(ctx, post)
	})
```

<DynamicSetting language="go" methods="CreateUsing()" expressions="none" />

Look up existing records through `ctx.NewQuery()`: on a [tenant panel](../panels/tenancy), Filament rejects a record that belongs to another tenant. Updates still use the native write, and `SaveUsing()` takes precedence over `CreateUsing()`. Related records, and panels that link records to their tenant through a relationship other than `belongs_to` or `morph_to`, can't use `CreateUsing()`.

## Deleting a root record

Persistence never deletes the form's own record. Delete it from an [action](../actions/overview) that looks up and authorizes the record itself.
