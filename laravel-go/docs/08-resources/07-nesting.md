---
title: Nested resources
---

## Nesting a resource under its parent

When lessons are too complex to create and edit in a modal, give them their own resource nested under courses. Its pages, data and [API](api) routes then sit under each course, such as `/admin/courses/5/lessons/12/edit`, and only ever read or write that course's lessons.

Pass the parent resource to `ParentResource()` and register both resources on the panel:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func Panel() *filament.Panel {
	courses := filament.NewResource[models.Course]()

	lessons := filament.NewResource[models.Lesson]().
		ParentResource(courses).
		Pages(map[string]*filament.Page{
			"index":  filament.NewListRecords("/"),
			"create": filament.NewCreateRecord("/create"),
			"edit":   filament.NewEditRecord("/{record}/edit"),
		})

	return filament.NewPanel("admin").
		Resources(courses, lessons)
}
```

Filament infers the `Lessons` relationship on the course model and the `Course` relationship on the lesson model, and names the route parameter `{course}`. The relationship must be `has_many` or `belongs_to_many`. Through a `belongs_to_many` relationship, the API can also [send](../actions/relationships#sending-pivot-attributes-through-the-api) and [read](../actions/relationships#reading-pivot-attributes-through-the-api) pivot values, such as a member's role. Call `ParentResource()` before registering the resource on a panel, and `WithoutParentResource()` to stop nesting it.

[Agent resource tools](../panels/agents#offering-resource-tools) on lessons take the course's key as their `course` argument and read and write only that course's lessons.

A nested resource doesn't appear in the navigation. New lessons, including imported ones, are linked to the course through its `Lessons` relationship. A lesson stays in its course whatever course the submitted data names, and a save that moves it elsewhere, such as from an `After` hook, is refused.

## Linking to nested pages

Pass the parent record to `Parent()` on the resource's URL, using the route parameter's name. For example, link to a course's lessons from its edit page:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"

	"app/models"
)

func Courses(lessons *filament.Resource[models.Lesson]) *filament.Resource[models.Course] {
	return filament.NewResource[models.Course]().
		Pages(map[string]*filament.Page{
			"edit": filament.NewEditRecord("/{record}/edit").
				HeaderActions(actions.NewAction("lessons").
					URL(func(ctx *filament.Context) (string, error) {
						course, err := ctx.Subject[models.Course]()
						if err != nil {
							return "", err
						}

						return lessons.URL().Parent("course", course).Build(ctx)
					})),
		})
}
```

`Parent()` accepts the record or its route key. On a nested page, Filament fills in the current parent, so `lessons.URL().Page("edit").Record(lesson).Build(ctx)` links to a lesson under the same course.

The breadcrumbs and redirects lead to the nested list. Without access to it, they lead to the parent's relation page. Redirects then fall back to the parent's view or edit page, then its list.

## Authorizing nested resources

Filament checks [resource access](overview#authorizing-resource-access) and `AuthorizeRecordUsing()` on every ancestor record before each request, then authorizes the nested record separately. Access to a course grants nothing on its lessons, and access to a lesson requires access to its course.

A missing course, or a lesson that belongs to another course, returns a 404 response. A course the user can't view returns a 403 response.

Read the verified course in a callback with `filament.ParentRecord[models.Course](ctx)`. It returns an error when the request doesn't name a course.

## Customizing the relationship names

Pass a registration from `AsParent()` to `ParentResource()` when the relationships don't follow the naming convention:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func Lessons(courses *filament.Resource[models.Course]) *filament.Resource[models.Lesson] {
	return filament.NewResource[models.Lesson]().
		ParentResource(courses.AsParent().
			Relationship("Units").
			InverseRelationship("Syllabus"))
}
```

`Relationship()` and `InverseRelationship()` take the models' field names. The inverse relationship also names the route parameter, `{syllabus}` here. You may omit either call to keep its default, or call `WithoutInverseRelationship()` to restore it.

## Linking to a relation page

The parent's relation page is the page registered under the kebab-cased relationship name, such as `lessons`. To link breadcrumbs and redirects to another parent page instead of the nested list, pass its name to `Page()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func Lessons(courses *filament.Resource[models.Course]) *filament.Resource[models.Lesson] {
	return filament.NewResource[models.Lesson]().
		ParentResource(courses.AsParent().
			Page("manage-lessons"))
}
```

Call `WithoutPage()` to restore the inferred page. A parent record page can't share the nested list's path. For example, register a `lessons` relation page at `/{record}/lessons` only when the lesson resource has no list page.

## Listing nested records on the parent's page

[Embed](../schemas/embedding) the nested resource's table on a course's record page to list that course's lessons:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func Courses(lessons *filament.Resource[models.Lesson]) *filament.Resource[models.Course] {
	return filament.NewResource[models.Course]().
		Pages(map[string]*filament.Page{
			"edit": filament.NewEditRecord("/{record}/edit").
				Content([]filament.Component{
					lessons.GetTable(),
				}),
		})
}
```

## Nesting a resource in a tenant panel

On a [tenant panel](../panels/tenancy), a nested resource is scoped to the current tenant as well as to its parent. When its model only reaches the tenant through its parent, disable its own tenant scope. The parent's scope still keeps its records in the tenant:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func Tasks(projects *filament.Resource[models.Project]) *filament.Resource[models.Task] {
	return filament.NewResource[models.Task]().
		ParentResource(projects).
		ScopeToTenant(false)
}
```

## Nesting a data source resource

A resource [backed by a data source](data-sources#using-a-source-as-a-resource) may be nested under a model-backed resource. Call `filament.ParentRecord[models.Course](ctx)` in each read and write callback and limit the service request to that parent's records:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

type RecordingService interface {
	Recordings(ctx context.Context, courseID int64, keys []string) ([]filament.Record, error)
}

func Recordings(courses *filament.Resource[models.Course], service RecordingService) *filament.Resource[filament.Record] {
	source := filament.NewDataSource().
		Name("recordings").
		Records(func(ctx *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			course, err := filament.ParentRecord[models.Course](ctx)
			if err != nil {
				return nil, err
			}

			return service.Recordings(ctx, course.ID, options.Keys)
		})

	return filament.NewResourceFromSource(source).
		ParentResource(courses)
}
```

Filament verifies access to the course before calling the source. The route parameter is named after the parent model, `{course}` here. A resource backed by a data source can't be a parent.

## Searching nested records

A [globally searchable](global-search) nested resource returns results only on pages under a parent, such as its own pages or the parent's record pages. It searches that parent's records and links to them under it.
