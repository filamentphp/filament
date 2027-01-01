---
title: Nested resources
---

## Nesting a resource under its parent

When lessons are too complex to create and edit in a modal, give them their own resource nested under courses. Its pages, data and [API](api) routes then sit under each course, such as `/admin/courses/5/lessons/12/edit`, and only ever read or write that course's lessons.

Call `as_parent()` on the parent resource, pass the parent model's relationship to `relationship()`, and give the registration to `parent_resource()` on the nested resource. Register both resources on the panel:

```rust
use filament::Panel;
use filament::actions::{CreateAction, EditAction};
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::{CreateRecord, EditRecord, ListRecords};

use crate::models::{Course, Lesson, User};

fn courses_panel() -> Panel<User> {
    let courses = Resource::<_, User>::new(Course::query)
        .record_title_attribute(Course::name)
        .form([TextInput::new(Course::name)])
        .actions([&EditAction::new()])
        .pages([
            ("index", ListRecords::route("/")),
            ("edit", EditRecord::route("/{record}/edit")),
        ]);
    let lessons = Resource::<_, User>::new(Lesson::query)
        .parent_resource(courses.as_parent().relationship(Course::lessons))
        .form([TextInput::new(Lesson::title)])
        .actions([&CreateAction::new(), &EditAction::new()])
        .pages([
            ("index", ListRecords::route("/")),
            ("create", CreateRecord::route("/create")),
            ("edit", EditRecord::route("/{record}/edit")),
        ]);
    Panel::new("admin")
        .login::<User>()
        .resources([courses])
        .resources([lessons])
}
```

Call `as_parent()` after setting the parent's slug and its own parent. Filament names the route parameter `{course}` after the parent model. The relationship must be has-many or many-to-many. Through a many-to-many relationship, the API can also [send](../actions/relationships#sending-pivot-attributes-through-the-api) and [read](../actions/relationships#reading-pivot-attributes-through-the-api) pivot values, such as a member's role.

[Agent resource tools](../panels/agents#offering-resource-tools) on lessons take the course's key as their `course` argument and read and write only that course's lessons.

A nested resource doesn't appear in the navigation. New lessons, including imported ones, are saved through the course's `lessons` relationship. A lesson stays in its course whatever course the submitted data names, and a save that moves it elsewhere, such as from an `after()` hook, is refused. Remove the parent with `without_parent_resource()`.

## Linking to nested pages

Pass the parent record to `parent()` on the nested resource's URL, naming it after the route parameter. For example, link to a course's lessons from its edit page:

```rust
use filament::Context;
use filament::actions::{Action, EditAction};
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::{EditRecord, ListRecords};
use laravel::OrAbort;

use crate::models::{Course, Lesson, User};

fn courses() -> Resource<Course, User> {
    Resource::new(Course::query)
        .form([TextInput::new(Course::name)])
        .actions([&EditAction::new()])
        .pages([
            ("index", ListRecords::route("/")),
            ("edit", EditRecord::route("/{record}/edit")
                .header_actions([Action::new("lessons")
                    .url(|context: Context| async move {
                        let course = context.subject::<Course>()?.or_abort(404)?;
                        context
                            .resource::<Lesson, User>("lessons")?
                            .url()
                            .context(&context)
                            .parent("course", course.as_ref())
                            .build()
                    })])),
        ])
}
```

On a nested page, Filament fills in the current parent, so `lessons.url().context(&context).page("edit").record(&lesson)` links to a lesson under the same course.

The breadcrumbs and redirects lead to the nested list. Without access to it, they lead to the parent's relation page. Redirects then fall back to the parent's view or edit page, then its list.

## Authorizing nested resources

Filament checks [resource access](overview#restricting-records) and record access on every ancestor before each request, then authorizes the nested record separately. Access to a course grants nothing on its lessons, and access to a lesson requires access to its course.

A missing course, or a lesson that belongs to another course, returns a 404 response. A course the user can't view returns a 403 response.

Read the verified course in a callback with `context.parent_record::<Course>()?`. It returns a 404 error on a request without one.

## Customizing the relationship names

Pass the nested model's relationship back to the parent to `inverse_relationship()` when it doesn't follow the parent model's name:

```rust
use filament::resources::Resource;

use crate::models::{Course, Lesson, User};

fn lessons(courses: &Resource<Course, User>) -> Resource<Lesson, User> {
    Resource::new(Lesson::query)
        .parent_resource(courses
            .as_parent()
            .relationship(Course::units)
            .inverse_relationship("syllabus"))
}
```

The inverse relationship also names the route parameter, `{syllabus}` here. Use `without_inverse_relationship()` to restore the default.

## Linking to a relation page

The parent's relation page is the page registered under the kebab-cased relationship name, such as `lessons`. To link breadcrumbs and redirects to another parent page instead of the nested list, pass its name to `page()`:

```rust
use filament::resources::Resource;

use crate::models::{Course, Lesson, User};

fn lessons(courses: &Resource<Course, User>) -> Resource<Lesson, User> {
    Resource::new(Lesson::query)
        .parent_resource(courses
            .as_parent()
            .relationship(Course::lessons)
            .page("manage-lessons"))
}
```

Use `without_page()` to restore the default. A parent record page can't share the nested list's path. For example, register a `lessons` relation page at `/{record}/lessons` only when the lesson resource has no list page.

## Listing nested records on the parent's page

[Embed](../schemas/embedding) the nested resource's table on a course's record page to list that course's lessons:

```rust
use filament::actions::EditAction;
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::EditRecord;
use filament::tables::TextColumn;

use crate::models::{Course, Lesson, User};

fn courses() -> (Resource<Course, User>, Resource<Lesson, User>) {
    let courses = Resource::<_, User>::new(Course::query)
        .form([TextInput::new(Course::name)])
        .actions([&EditAction::new()]);
    let lessons = Resource::<_, User>::new(Lesson::query)
        .parent_resource(courses.as_parent().relationship(Course::lessons))
        .table(|table| table.columns([TextColumn::new(Lesson::title)]));
    let table = lessons.get_table();
    let courses = courses.pages([
        ("edit", EditRecord::route("/{record}/edit")
            .content([table])),
    ]);
    (courses, lessons)
}
```

## Nesting a resource in a tenant panel

On a [tenant panel](../panels/tenancy), a nested resource is scoped to the current tenant as well as to its parent. When its model only reaches the tenant through its parent, disable its own tenant scope. The parent's scope still keeps its records in the tenant:

```rust
use filament::resources::Resource;

use crate::models::{Project, Task, User};

fn tasks(projects: &Resource<Project, User>) -> Resource<Task, User> {
    Resource::new(Task::query)
        .parent_resource(projects.as_parent().relationship(Project::tasks))
        .scope_to_tenant(false)
}
```

## Nesting a data source resource

A resource [backed by a data source](data-sources#using-a-source-as-a-resource) may be nested under a model-backed resource. Pass the parent's registration without a relationship. Read the parent with `context.parent_record::<Course>()?` in each read and write callback and limit the service request to that parent's records:

```rust
use std::collections::BTreeMap;

use filament::Context;
use filament::resources::{DataSource, Record, Resource};
use laravel::http::client;
use serde_json::{Map, Value, json};

use crate::models::{Course, User};

fn recordings(courses: &Resource<Course, User>) -> Resource<Record<String>, Context> {
    let source = DataSource::new("recordings")
        .records(|context: Context, options| async move {
            let course = context.parent_record::<Course>()?;
            let rows: BTreeMap<String, Map<String, Value>> =
                client::get("https://example.com/recordings")
                    .query(json!({"course": course.id, "ids": options.keys}))
                    .ensure_successful()
                    .await?
                    .json()?;
            Ok(rows
                .into_iter()
                .map(|(key, attributes)| Record::new(key, attributes))
                .collect::<Vec<_>>())
        });
    Resource::from_source(source)
        .parent_resource(courses.as_parent())
}
```

Filament verifies access to the course before calling the source, and refuses the request without a verified course. The route parameter is named after the parent model, `{course}` here. A source-backed resource can't be a parent.

## Searching nested records

A [globally searchable](global-search) nested resource returns results only on pages under a parent, such as its own pages or the parent's record pages. It searches that parent's records and links to them under it.
