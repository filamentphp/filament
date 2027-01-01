---
title: Relationship actions
---

## Creating related records

Pass the name of a native `has_many` or `belongs_to_many` field and the saved owner to `Relationship()`. For example, to create a task on a project:

```go
import (
	"context"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type Project struct {
	ID    int64
	Tasks []Task `model:"has_many"`
}

type Task struct {
	ID        int64
	ProjectID int64
	Title     string
}

func CreateTask(ctx context.Context, project *Project, title string, authorize func(*filament.Context) error) (*Task, error) {
	return actions.NewCreateAction().
		Relationship[Project]("Tasks", project).
		AuthorizeUsing(authorize).
		Schema(filament.NewSchema(
			forms.NewTextInput("title").
				Required(true),
		)).
		RunRecord[Task](ctx, map[string]any{"title": title})
}
```

`RunRecord[Task]()` supplies the child model. When placing the action on a `Project` resource page instead, use `actions.NewCreateAction().Model[Task]().Relationship[Project]("Tasks", project)` so the action creates a task rather than inheriting `Project` from the page.

You may also pass `func(ctx *filament.Context) (*Project, error)` instead of `project`. Check access to the project and permission to create tasks before writing; standalone actions don't inherit a resource's policies.

For `has_many`, Filament sets the foreign key from the current owner. For `belongs_to_many`, Filament attaches the new record in the same transaction.

To [customize how the related record is created](create) with `Using()`, call `model.Create(ctx, task)` with the supplied context and model, keeping the foreign key Filament set. A panel must be installed in the application and model events must be enabled so Filament can verify that the callback inserted a new record. You don't need to register the action or a resource.

In create and edit callbacks that receive a `*filament.Context`, use `ctx.ParentSubject[Project]()` to access the project.

## Editing and deleting related records

Give the [edit](edit) or [delete](delete) action both the record and the relationship, for example `actions.NewDeleteAction().Record[Task](task).Relationship[Project]("Tasks", project)`. Filament rejects a task that no longer belongs to the project.

On the owner's page, select the related record with `Record()` or place the action on a [table row](../tables/actions). Filament won't select the page record as the child, even when it belongs to its own relationship.

Deleting a record removes the record itself, even if other parents share it. To remove only the link, [detach it](#attaching-and-detaching-records).

## Sharing related actions across interfaces

To [share actions](overview#sharing-an-action-across-interfaces) between a project page and the API, declare the parent on the task resource. Filament uses the project's `Tasks` relationship:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

var projects = filament.NewResource[models.Project]()

var tasks = filament.NewResource[models.Task]().
	ParentResource(projects).
	Form(filament.NewSchema(
		forms.NewTextInput("title").
			Required(true),
	)).
	Actions(
		actions.NewCreateAction(),
		actions.NewEditAction(),
		actions.NewDeleteAction(),
	)
```

Register both resources on the same panel. Filament checks the parent's view permission separately from the child's permissions.

To use a different relationship, pass `projects.AsParent().Relationship("OpenTasks")` to `ParentResource()` instead. Use `WithoutParentResource()` to remove the parent declaration.

You may name the inverse relationship and the parent page with `projects.AsParent().InverseRelationship("Project").Page("work")`. Use `WithoutInverseRelationship()` or `WithoutPage()` to clear an override. Neither name changes which tasks the action may write. Filament checks membership through the project's `Tasks` relationship.

## Running related actions outside a page

Call `ForParent()` with the parent's primary key on the [registered action](overview#sharing-an-action-across-interfaces). Use `RunCreate()` to create a record. Pass the related record's key to `RunEdit()` when editing or `Run()` when deleting:

```go
import (
	"context"
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

func RenameTask(ctx context.Context, tasks *filament.Resource[models.Task], projectID, taskID int64, title string) error {
	edit, err := actions.Lookup(tasks, "edit")
	if err != nil {
		return err
	}

	_, err = edit.ForParent(projectID).
		RunEdit(ctx, tasks, taskID, map[string]any{"title": title})

	return err
}
```

## Exposing related actions through the API

Enable `Create(true)`, `Update(true)` or `Delete(true)` on the task's [resource API](../resources/api). Since the task resource is [nested](../resources/nesting) under projects, Filament registers each enabled write, like its reads, only under the project:

```http
POST /api/staff/projects/42/tasks
PATCH /api/staff/projects/42/tasks/7
DELETE /api/staff/projects/42/tasks/7
```

For create and update, declare and send the task's writable attributes. The URL supplies the project, so you don't need to expose `project_id`. Include the task's string `data.id` for `PATCH`. Leave the `DELETE` body empty unless you need `meta`.

For a retryable action, check the result under the same parent, for example `GET /api/staff/projects/42/tasks/actions/create/results/{requestId}`.

## Attaching and detaching records

Use `actions.NewAttachAction()` and `actions.NewDetachAction()` to add and remove existing records on a `belongs_to_many` relationship. A record page supplies the owner:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
)

type Project struct {
	ID      int64
	OwnerID int64
	Members []models.User `model:"belongs_to_many"`
}

var attach = actions.NewAttachAction().
	Relationship[Project, models.User]("Members", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, user *models.User) error {
		return auth.Allow(auth.User[models.User](ctx).IsAdmin && user.HasVerifiedEmail())
	})

var detach = actions.NewDetachAction().
	Relationship[Project, models.User]("Members", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, user *models.User) error {
		project, err := ctx.Subject[Project]()
		if err != nil {
			return err
		}
		return auth.Allow(auth.User[models.User](ctx).IsAdmin && user.ID != project.OwnerID)
	})

func Projects() *filament.Resource[Project] {
	return filament.NewResource[Project]().
		Pages(map[string]*filament.Page{
			"view": filament.NewResourcePage("/{record}").
				HeaderActions(attach, detach),
		})
}
```

`Relationship()` takes the relationship field name and the column to show in the searchable select. Use `ctx.Subject[Project]()` to access the parent.

Filament uses the relationship name to build the modal heading. To translate the name or use a different label, [customize the modal](modals#customizing-a-modal) with `Heading()`.

On a resource, Filament checks that the caller may view the parent project. Without a resource, use `AuthorizeUsing()` to check access to the project.

Viewing a user doesn't grant permission to attach or detach them. Set `AuthorizeOptionUsing()` separately on each action.

Filament checks each option before showing it and checks every selected record again when the action runs, including [shared actions](overview#sharing-an-action-across-interfaces) called outside the panel.

If a change would remove the current tenant's ownership of the parent or a selected record, Filament rolls it back.

Detaching removes only the link. It doesn't require permission to delete the user. If the user no longer belongs to the project, the action reports that the record is no longer related.

## Attaching with pivot attributes

A user may manage one project and contribute to another. Declare `role` on the join struct of the `Members` relationship and describe the role as an [attribute](../resources/attributes):

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

type Project struct {
	ID      int64
	OwnerID int64
	Members []Membership `model:"belongs_to_many"`
}

type Membership struct {
	models.User
	Join struct {
		Role string
	} `model:"join"`
}

type MembershipAttribute string

const MembershipRole MembershipAttribute = "role"

var _ filament.HasAttribute = MembershipRole

func (a MembershipAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).
		Label("Role").
		Rules([]validation.Rule{rule.Required, rule.String}).
		Options([][2]string{{"manager", "Manager"}, {"contributor", "Contributor"}}).
		AuthorizeView(canManageRoles).
		AuthorizeUpdate(canManageRoles)
}

func canManageRoles(ctx *filament.Context) error {
	project, err := ctx.Subject[Project]()
	if err != nil {
		return err
	}
	user := auth.User[models.User](ctx)

	return auth.Allow(project != nil && user != nil && project.OwnerID == user.ID)
}
```

Pass the attribute to `AllowPivotAttributes()` and add its field alongside the record select. Filament checks the attribute's view and update access on the parent project, not on the user:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
)

var attach = actions.NewAttachAction().
	Relationship[models.Project, models.User]("Members", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, user *models.User) error {
		return auth.Allow(user.HasVerifiedEmail())
	}).
	AllowPivotAttributes(models.MembershipRole)

attach.Schema(filament.NewSchema(
	attach.GetRecordSelect(),
	forms.NewSelectFromAttribute(models.MembershipRole),
))
```

Define the role options on the attribute. A caller who can't assign roles can still attach a user without one, so check that permission in `AuthorizeOptionUsing()` if every member needs a role.

Call `Multiple(true)` before `GetRecordSelect()` to apply the same validated role to every selected user. For an [API action](../resources/api#exposing-a-record-action), send `role` beside `recordId` in `meta.input`, or in the data given to `RunRelationship()`. A custom `Using()` callback reads the role with `ctx.Get("role")`.

## Creating with pivot attributes

Allow the same attributes on a related [create action](create) and add a field for each one with `forms.NewSelectFromPivotAttribute()`. Filament attaches the new user to the project with the validated role in the same transaction:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
)

var members = filament.NewRelationManager[models.Project, models.User]("Members").
	Table(tables.NewTable().
		Columns(
			tables.NewTextColumn("name"),
		).
		HeaderActions(actions.NewCreateAction().
			AllowPivotAttributes(models.MembershipRole).
			Schema(filament.NewSchema(
				forms.NewTextInput("name").
					Required(true),
				forms.NewSelectFromPivotAttribute(models.MembershipRole),
			))))
```

The `forms` package also has `NewRadioFromPivotAttribute()`, `NewToggleButtonsFromPivotAttribute()`, [`NewCheckboxListFromPivotAttribute()`](../forms/checkbox-list#saving-pivot-data-to-the-relationship), `NewTextInputFromPivotAttribute()`, `NewTextareaFromPivotAttribute()`, `NewCheckboxFromPivotAttribute()`, `NewToggleFromPivotAttribute()`, `NewHiddenFromPivotAttribute()`, `NewDatePickerFromPivotAttribute()`, `NewDateTimePickerFromPivotAttribute()` and `NewTimePickerFromPivotAttribute()`, and a [custom field](../forms/custom-fields) can call `filament.FromPivotAttribute()`. Selects, radios and checkbox lists take their options from the attribute. A checkbox list stores a list of values, so declare its column on the join model as a `*db.JSON[[]string]`.

Filament writes only the attributes passed to `AllowPivotAttributes()`, and only on a `belongs_to_many` relationship. A pivot field whose attribute the action doesn't allow returns an error.

## Editing with pivot attributes

Allow the same attributes on a related [edit action](edit). Editing fills the role from the user's link to the project and saves it on that link, and an omitted role keeps its current value:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
)

var members = filament.NewRelationManager[models.Project, models.User]("Members").
	Table(tables.NewTable().
		Columns(
			tables.NewTextColumn("name"),
			tables.NewTextColumnFromPivotAttribute(models.MembershipRole),
		).
		RecordActions(actions.NewEditAction().
			AllowPivotAttributes(models.MembershipRole).
			Schema(filament.NewSchema(
				forms.NewSelectFromPivotAttribute(models.MembershipRole),
			))))
```

If the caller can't view the role, the field is hidden and Filament rejects a submitted value. If they can't update it, the field is disabled. The caller also needs permission to edit the user.

In a table that [allows duplicate records](../resources/managing-relationships#allowing-duplicate-records), the edit action changes the row's link. If a user has several links to the project and the row doesn't identify one, the action fails without writing.

On either action, pass `pivot.role` in the data given to `RunRecord()`, `RunCreate()` or `RunEdit()`. After a custom `Using()` callback saves the user, Filament writes the role on their link.

## Sending pivot attributes through the API

For a [related API write](#exposing-related-actions-through-the-api), allow the pivot attributes on the create and edit actions of the resource registered under the parent:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

var projects = filament.NewResource[models.Project]()

var members = filament.NewResource[models.User]().
	Slug("members").
	ParentResource(projects.AsParent().Relationship("Members")).
	Actions(
		actions.NewCreateAction().
			AllowPivotAttributes(models.MembershipRole),
		actions.NewEditAction().
			AllowPivotAttributes(models.MembershipRole),
	).
	API(filament.NewAPI().
		Create(true).
		Update(true))
```

Send pivot values in `data.meta.pivot`, not in `data.attributes`:

```json
{
    "data": {
        "type": "members",
        "id": "7",
        "attributes": { "name": "Ada Lovelace" },
        "meta": { "pivot": { "role": "manager" } }
    }
}
```

Send this body to `PATCH /api/staff/projects/42/members/7`, or leave out `data.id` and send it to `POST /api/staff/projects/42/members`. Errors point to the value, such as `/data/meta/pivot/role`. An edit that sends pivot values for a user linked to the project more than once fails without writing.

[Resource tools](../panels/agents#offering-resource-tools) on the nested resource take the same values in `meta.pivot`.

## Reading pivot attributes through the API

To read pivot values from the nested [resource API](../resources/api), allow them on the parent registration. This list is separate from the actions' `AllowPivotAttributes()`, so a create or edit response shows a value only when the registration allows it too:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
)

var projects = filament.NewResource[models.Project]()

var members = filament.NewResource[models.User]().
	Slug("members").
	ParentResource(projects.AsParent().
		Relationship("Members").
		AllowPivotAttributes(models.MembershipRole)).
	API(filament.NewAPI())
```

Each record from `GET /api/staff/projects/42/members` or `GET /api/staff/projects/42/members/7` then carries the values of the user's link to that project in `meta.pivot`. Create and edit responses carry the saved link's values the same way:

```json
{
    "type": "members",
    "id": "7",
    "attributes": { "name": "Ada Lovelace" },
    "meta": { "pivot": { "role": "manager" } }
}
```

Filament leaves out each value the caller can't view on the project, and leaves out `meta.pivot` when none remain.

## Associating and dissociating records

Use `actions.NewAssociateAction()` and `actions.NewDissociateAction()` for a `has_many` relationship. Associating sets the foreign key on the related record. Dissociating sets it to `NULL`, so the column must be nullable:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
)

type Project struct {
	ID    int64
	Tasks []Task `model:"has_many"`
}

type Task struct {
	ID        int64
	ProjectID *int64
	Title     string
}

filament.NewResource[Project]().
	Actions(
		actions.NewAssociateAction().
			Relationship[Project, Task]("Tasks", "title").
			AuthorizeOptionUsing(func(ctx *filament.Context, task *Task) error {
				return auth.Allow(auth.User[models.User](ctx).IsAdmin && task.ProjectID == nil)
			}),
		actions.NewDissociateAction().
			Relationship[Project, Task]("Tasks", "title").
			AuthorizeOptionUsing(func(ctx *filament.Context, task *Task) error {
				return auth.Allow(auth.User[models.User](ctx).IsAdmin)
			}),
	)
```

A task may already belong to another project. Check whether the user may move it in `AuthorizeOptionUsing()`.

## Selecting multiple records

Use `Multiple(true)` to attach or associate several records at once. If any selection is invalid or a write fails, Filament rolls back the whole batch:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
)

func canAttach(ctx *filament.Context, user *models.User) error {
	return auth.Allow(auth.User[models.User](ctx).IsAdmin && user.HasVerifiedEmail())
}

actions.NewAttachAction().
	Relationship[models.Project, models.User]("Members", "name").
	AuthorizeOptionUsing(canAttach).
	Multiple(true)
```

<DynamicSetting language="go" methods="Multiple()" expressions="none" />

## Preloading the record select

By default, the select loads results when the user searches. Call `PreloadRecordSelect(true)` on an attach or associate action to load the first page when the select opens.

<DynamicSetting language="go" methods="PreloadRecordSelect()" expressions="none" />

## Scoping the options

When attaching, Filament checks the relationship scope with `NULL` join columns because the link doesn't exist yet. A scope that requires a specific join value excludes those options. If the new row's defaults don't satisfy the scope, Filament rolls back the attachment.

Use `RecordSelectOptionsQuery()` to restrict the records available to attach or associate. The `search` argument is `nil` when resolving selected labels and checking a submission:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
	"go.laravel.com/model"
)

actions.NewAttachAction().
	Relationship[models.Project, models.User]("Members", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, user *models.User) error {
		return auth.Allow(auth.User[models.User](ctx).IsAdmin)
	}).
	RecordSelectOptionsQuery(func(ctx *filament.Context, query *model.Builder[models.User], search *string) *model.Builder[models.User] {
		return query.WhereNotNull("email_verified_at")
	}).
	PreloadRecordSelect(true)
```

## Searching multiple columns

By default, Filament searches the title column and ignores case. Use `RecordSelectSearchColumns()` to search other columns, and `ForceSearchCaseInsensitive(false)` to follow your database's `LIKE` behavior:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
)

actions.NewAttachAction().
	Relationship[models.Project, models.User]("Members", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, user *models.User) error {
		return auth.Allow(auth.User[models.User](ctx).IsAdmin)
	}).
	RecordSelectSearchColumns([]string{"name", "email"}).
	ForceSearchCaseInsensitive(false)
```

<DynamicSetting language="go" methods="RecordSelectSearchColumns() ForceSearchCaseInsensitive()" expressions="none" />

## Customizing the record select

Use `RecordTitleAttribute()` to change the title column, or `RecordTitle()` to build each label from a record. Use `RecordSelect()` to configure the [select](../forms/select). When supplying your own `Schema()`, include `attach.GetRecordSelect()` in it:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
)

var attach = actions.NewAttachAction().
	Relationship[models.Project, models.User]("Members", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, user *models.User) error {
		return auth.Allow(auth.User[models.User](ctx).IsAdmin)
	}).
	RecordTitle(func(ctx *filament.Context, user *models.User) (string, error) {
		return user.Name + " (" + user.Email + ")", nil
	}).
	RecordSelect(func(selectField *forms.Select) {
		selectField.OptionsLimit(20)
	})

attach.Schema(filament.NewSchema(attach.GetRecordSelect()))
```

<DynamicSetting language="go" methods="RecordTitleAttribute() RecordTitle()" expressions="none" />

## Allowing duplicates

By default, you can't attach the same record twice. To allow duplicates, call `AllowDuplicates(true)` on both actions and give the join table a unique integer `id` column. The detach action shows the title followed by `#id` and uses the join ID instead of the related record's ID to remove only the selected link.

<DynamicSetting language="go" methods="AllowDuplicates()" expressions="none" />

## Disabling the option to link another record

Use `AttachAnother(false)` or `AssociateAnother(false)` to hide the button that saves the selection and resets the form for another submission.

<DynamicSetting language="go" methods="AttachAnother() AssociateAnother()" expressions="none" />

## Customizing the write

Use `Using()` to replace the write for each authorized record. The callback receives `ctx *filament.Context` and the related model, such as `user *models.User`. Return an error to reject the batch.

## Running a relationship action outside the panel

Without a resource, supply the owner with `Record()` and check access to it with `AuthorizeUsing()`. Call `RunRecord[Project](ctx, map[string]any{"recordId": "42"})` to run the action with `AuthorizeOptionUsing()` checks for each selected user.

Call `attach.RunRelationship(ctx, projects, projectID, map[string]any{"recordId": "42"})` on the registered action or the button returned by `actions.Lookup()`. Use `RunRelationshipWithReadIdentifier()` to check a previous read of the parent.

To [expose the action over HTTP](../resources/api#exposing-a-record-action), call `API(true)` on the action and the resource. Send the selected key in `meta.input.recordId`. For `Multiple(true)`, pass a list of keys instead.
