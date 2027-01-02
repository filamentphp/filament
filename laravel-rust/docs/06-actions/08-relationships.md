---
title: Relationship actions
---

## Creating related records

To create a task without a resource, pass the native relationship and a saved project to `relationship()`. You may also pass a callback that receives `Context` and returns the project:

```rust
use filament::Context;
use filament::actions::CreateAction;
use filament::forms::TextInput;
use serde_json::{Map, Value};

use crate::models::{Project, Task, User};

async fn create_task(context: &Context, project: Project, data: Map<String, Value>) -> laravel::Result<Task> {
    CreateAction::<Task>::new()
        .relationship(Project::tasks, project)
        .authorize(|context: Context| async move {
            let project = context.parent_subject::<Project>()?;

            Ok(context.request().user::<User>().await?.is_some_and(|user| {
                user.editor && project.is_some_and(|project| project.organization_id == user.organization_id)
            }))
        })
        .schema([TextInput::new(Task::title).required(true)])
        .run_standalone(context, data)
        .await
}
```

Standalone actions don't inherit resource policies. Use `authorize()` to check that the caller may view the project and create tasks.

Filament reloads the project and checks that the saved task belongs to it. For tenant-owned projects and tasks, [scope both models](../panels/tenancy#scoping-models-to-the-current-tenant) with `scope_model_to_tenant()` and run the action in a verified tenant request.

## Sharing related actions across interfaces

To [share actions](overview#sharing-an-action-across-interfaces) or expose nested API writes, configure the parent on the child resource instead of each action:

```rust
use filament::actions::{CreateAction, DeleteAction, EditAction};
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::{Page, Panel};
use laravel::model::{HasMany, model};

use crate::models::User;

#[model]
struct Project {
    id: u64,
    #[has_many]
    tasks: HasMany<Task>,
}

#[model]
struct Task {
    id: u64,
    project_id: u64,
    title: String,
}

fn staff() -> laravel::Result<Panel> {
    let projects = Resource::<_, User>::new(Project::query);
    let tasks = Resource::<_, User>::new(Task::query)
        .parent_resource(projects.as_parent().relationship(Project::tasks))
        .form([
            TextInput::new(Task::title)
                .required(true),
        ])
        .actions([&CreateAction::new(), &EditAction::new(), &DeleteAction::new()]);
    let view = Page::route("/{record}")
        .header_actions([tasks.action("create")?]);

    Ok(Panel::new("staff")
        .resources([projects.pages([("view", view)])])
        .resources([tasks]))
}
```

Register both resources on the panel with the same database connection. The native relationship is required, and both resources must use the same user type. The task resource's pages and API routes then [nest under each project](../resources/nesting). Use `without_parent_resource()` to remove the registration.

You may name the inverse relationship and the parent page on the registration, for example `projects.as_parent().relationship(Project::tasks).inverse_relationship("project").page("work")`. Use `without_inverse_relationship()` or `without_page()` to clear an override. These names don't change which records the action may write: Filament checks membership through `Project::tasks`.

The caller must be able to view the project and create tasks. Permission to edit the project doesn't grant permission to change tasks.

For `HasMany`, Filament sets the foreign key from the current parent. For `BelongsToMany`, Filament attaches the new record in the same transaction:

```rust
use filament::actions::CreateAction;
use filament::resources::Resource;
use laravel::model::{BelongsToMany, model};

use crate::models::User;

#[model]
struct Project {
    id: u64,
    #[belongs_to_many]
    members: BelongsToMany<User>,
}

fn members(projects: &Resource<Project, User>) -> Resource<User, User> {
    Resource::new(User::query)
        .parent_resource(projects.as_parent().relationship(Project::members))
        .actions([&CreateAction::new()])
}
```

## Customizing how a related record is created

When you [customize the insert](create#customizing-the-creation-process) with `using()`, return a newly created record and keep model events enabled. For `HasMany`, use the supplied builder to keep the parent's foreign key.

Registered related create actions listen for the model's creation event automatically. For a standalone action with `using()`, register the listener once in your application:

```rust
use filament::actions::CreateAction;
use laravel::Application;

use crate::models::Task;

Application::configure()
    .with_events(|events, _| CreateAction::<Task>::observe_creates(events));
```

In create and edit callbacks that receive a `Context`, use `context.parent_subject::<Project>()?` to access the project.

## Editing and deleting related records

For a standalone [edit](edit) or [delete](delete) action, supply the child with `record()` and the owner with `relationship()`. For example, use `EditAction::new().record(task).relationship(Project::tasks, project)` and supply a `schema()`.

Use `authorize()` to check that the caller may view the project and edit or delete the task. Filament rejects a task that no longer belongs to the project.

For a registered action, give the action the related record as its [subject](../forms/subjects), directly or through its enclosing schema. For example, pass a `Subject::of::<Task>()` with a `resolve_using()` callback to `tasks.action("edit")?.subject(task_subject)`. The page supplies the project.

For registered actions, Filament checks the project's view permission separately from the task's edit or delete permission.

Deleting a record removes the record itself, even if other parents share it. To remove only the link, [detach it](#attaching-and-detaching-records).

## Running related actions outside a page

Call `for_parent()` with the parent's primary key on the [registered action](overview#sharing-an-action-across-interfaces). Pass the related record's key to `run()` when editing or deleting:

```rust
use filament::Context;
use filament::actions::EditAction;
use filament::resources::Resource;

use crate::models::{Task, User};

async fn rename_task(
    edit: &EditAction<Task>,
    tasks: &Resource<Task, User>,
    context: &Context,
    project_id: u64,
    task_id: u64,
    title: String,
) -> laravel::Result<Task> {
    let data = [("title".to_owned(), title.into())].into_iter().collect();

    edit.for_parent(project_id)
        .run(tasks, context, task_id, data)
        .await
}
```

## Exposing related actions through the API

Enable `create(true)`, `update(true)` or `delete(true)` on the task's [resource API](../resources/api). Filament registers each enabled write only under the project:

```http
POST /api/staff/projects/42/tasks
PATCH /api/staff/projects/42/tasks/7
DELETE /api/staff/projects/42/tasks/7
```

For create and update, declare and send the task's writable attributes. The URL supplies the project, so you don't need to expose `project_id`. Include the task's string `data.id` for `PATCH`. Leave the `DELETE` body empty unless you need `meta`.

For a retryable action, check the result under the same parent, for example `GET /api/staff/projects/42/tasks/actions/create/results/{requestId}`.

## Attaching and detaching records

Use `AttachAction` and `DetachAction` to add and remove existing records on a `BelongsToMany` relationship. A record page supplies the owner of the relationship:

```rust
use filament::Page;
use filament::actions::{AttachAction, DetachAction};
use filament::resources::Resource;
use laravel::model::{BelongsToMany, model};

use crate::models::User;

#[model]
struct Project {
    id: u64,
    #[belongs_to_many]
    members: BelongsToMany<User>,
}

fn projects() -> Resource<Project, User> {
    let attach = AttachAction::new()
        .relationship(Project::members, User::name);
    let detach = DetachAction::new()
        .relationship(Project::members, User::name);

    let view = Page::route("/{record}")
        .header_actions((attach, detach));

    Resource::new(Project::query).pages([("view", view)])
}
```

On a table that queries projects, use `record_actions([attach])` to attach users to the current row. On a page without a record, use `attach.record(project)` or pass `record()` a callback that returns a saved project. Neither placement requires registration.

`relationship()` takes the relationship and the column to show in the searchable select. Instead of a typed column, you may pass the Rust field name as a string, even when the SQL column has a different name.

Filament uses the relationship name to build the modal heading. To translate the name or use a different label, [customize the modal](modals#customizing-a-modal) with `heading()`.

On a resource, the caller must be able to view and edit the project. They may then attach or detach any user in the relationship query, unless you [restrict the records they may link](#restricting-which-records-users-may-link). Use `authorize()` to decide who may run each action.

A tenant-scoped resource requires a verified tenant. If a change would remove the current tenant's ownership of the parent or a selected record, Filament rolls it back.

Detaching removes only the link. It doesn't require permission to delete the user. If the user no longer belongs to the project, the action reports that the record is no longer related.

### Restricting which records users may link

Use `authorize_option_using()` on each action to decide which users the caller may attach or detach. For example, you may allow someone to view a user but prevent them from attaching that user to a project:

```rust
use filament::Context;
use filament::actions::{AttachAction, DetachAction};
use laravel::model::{BelongsToMany, model};

use crate::models::User;

#[model]
struct Project {
    id: u64,
    organization_id: u64,
    #[belongs_to_many]
    members: BelongsToMany<User>,
}

async fn can_attach(context: Context, member: User) -> laravel::Result<bool> {
    let editor = context.request().user::<User>().await?;
    let project = context.subject::<Project>()?;
    Ok(editor.is_some_and(|user| user.editor && user.organization_id == member.organization_id)
        && project.is_some_and(|project| project.organization_id == member.organization_id))
}

async fn can_detach(context: Context, member: User) -> laravel::Result<bool> {
    Ok(!member.editor && can_attach(context, member).await?)
}

let attach = AttachAction::new()
    .relationship(Project::members, User::name)
    .authorize_option_using(can_attach);

let detach = DetachAction::new()
    .relationship(Project::members, User::name)
    .authorize_option_using(can_detach);
```

Return `Ok(true)` or an allowed `Access`. Filament checks each option before showing it and checks every selected record again when the action runs, including [shared actions](overview#sharing-an-action-across-interfaces) called outside the panel. Use `without_authorize_option_using()` to remove the restriction.

## Attaching with pivot attributes

A user may manage one project and contribute to another. Declare `role` on the `members` relationship's join row and describe the role as an [attribute](../resources/attributes):

```rust
use filament::{Attribute, Attributes, Context};
use laravel::auth::Access;
use laravel::model::{BelongsToMany, join_row, model};
use laravel::validation::Rule;

use crate::models::User;

#[join_row(table = "project_user")]
struct Membership {
    role: Option<String>,
}

#[model]
struct Project {
    id: u64,
    owner_id: u64,
    #[belongs_to_many]
    members: BelongsToMany<User, Membership>,
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum MembershipAttribute {
    Role,
}

impl Attributes for MembershipAttribute {
    fn attribute(self) -> Attribute {
        let owns_project = |context: Context| async move {
            let project = context.subject::<Project>()?;
            let user = context.request().user::<User>().await?;
            Ok(Access::from(
                project
                    .zip(user)
                    .is_some_and(|(project, user)| project.owner_id == user.id),
            ))
        };
        Attribute::new("role")
            .label("Role")
            .rules([Rule::required()])
            .options([("manager", "Manager"), ("contributor", "Contributor")])
            .authorize_view(owns_project)
            .authorize_update(owns_project)
    }
}
```

Pass the attribute to `allow_pivot_attributes()` and add its field alongside the record select. Filament checks the attribute's view and update access on the parent project, not on the user:

```rust
use filament::actions::AttachAction;
use filament::forms::Select;

use crate::models::{MembershipAttribute, Project, User};

let attach = AttachAction::new()
    .relationship(Project::members, User::name)
    .allow_pivot_attributes([MembershipAttribute::Role]);
let picker = attach.get_record_select();

attach.schema([
    picker,
    Select::from_attribute(MembershipAttribute::Role),
])
```

Define the role options on the attribute. A caller who can't assign roles can still attach a user without one, so check that permission in [`authorize_option_using()`](#restricting-which-records-users-may-link) if every member needs a role.

Call `multiple(true)` before `get_record_select()` to apply the same validated role to every selected user. For an [API action](../resources/api#exposing-a-record-action), send `role` beside `recordId` in `meta.input`, or in the data given to `run()`. A custom `using()` callback reads the role with `context.get("role")`.

## Creating with pivot attributes

Allow the same attributes on a related [create action](create) and add a field for each one with `from_pivot_attribute()`. Filament attaches the new user to the project with the validated role in the same transaction:

```rust
use filament::actions::CreateAction;
use filament::forms::{Select, TextInput};
use filament::resources::relation_managers::RelationManager;

use crate::models::{MembershipAttribute, Project, User};

RelationManager::<User>::new(Project::members)
    .table(|table| table
        .header_actions([CreateAction::<User>::new()
            .allow_pivot_attributes([MembershipAttribute::Role])
            .schema((
                TextInput::new(User::name)
                    .required(true),
                Select::from_pivot_attribute(MembershipAttribute::Role),
            ))]))
```

`Select`, `Radio`, `ToggleButtons`, [`CheckboxList`](../forms/checkbox-list#saving-pivot-data-to-the-relationship), `TextInput`, `Textarea`, `Checkbox`, `Toggle`, `Hidden` and `DateTimePicker` have `from_pivot_attribute()`, and `filament::forms::from_pivot_attribute()` builds a [custom field](../forms/custom-fields) the same way. Selects, radios and checkbox lists take their options from the attribute. A checkbox list stores a list of values, so declare the column on the relationship's `#[join_row]` as `Option<Json<Vec<String>>>` and define the attribute with `Attribute::field()` from that field.

Filament writes only the attributes passed to `allow_pivot_attributes()`, and only on a `BelongsToMany` relationship. A pivot field whose attribute the action doesn't allow returns an error.

## Editing with pivot attributes

Allow the same attributes on a related [edit action](edit). Editing fills the role from the user's link to the project and saves it on that link, and an omitted role keeps its current value:

```rust
use filament::actions::EditAction;
use filament::forms::Select;
use filament::resources::relation_managers::RelationManager;

use crate::models::{MembershipAttribute, Project, User};

RelationManager::<User>::new(Project::members)
    .table(|table| table
        .record_actions([EditAction::<User>::new()
            .allow_pivot_attributes([MembershipAttribute::Role])
            .schema([Select::from_pivot_attribute(MembershipAttribute::Role)])]))
```

If the caller can't view the role, the field is hidden and Filament rejects a submitted value. If they can't update it, the field is disabled. The caller also needs permission to edit the user.

In a table that [allows duplicate records](../resources/managing-relationships#allowing-duplicate-records), the edit action changes the row's link. If a user has several links to the project and the row doesn't identify one, the action fails without writing.

On either action, pass `pivot.role` in the data given to `run()`. After a custom `using()` callback saves the user, Filament writes the role on their link.

## Sending pivot attributes through the API

For a [related API write](#exposing-related-actions-through-the-api), allow the pivot attributes on the create and edit actions of the resource registered under the parent:

```rust
use filament::actions::{CreateAction, EditAction};
use filament::resources::{Api, Resource};

use crate::models::{MembershipAttribute, Project, User};

let projects = Resource::<_, User>::new(Project::query);

Resource::<_, User>::new(User::query)
    .slug("members")
    .parent_resource(projects.as_parent().relationship(Project::members))
    .actions([
        &CreateAction::new()
            .allow_pivot_attributes([MembershipAttribute::Role]),
        &EditAction::new()
            .allow_pivot_attributes([MembershipAttribute::Role]),
    ])
    .api(Api::new().create(true).update(true))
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

To read pivot values from the nested [resource API](../resources/api), allow them on the parent registration. This list is separate from the actions' `allow_pivot_attributes()`, so a create or edit response shows a value only when the registration allows it too:

```rust
use filament::resources::{Api, Resource};

use crate::models::{MembershipAttribute, Project, User};

let projects = Resource::<_, User>::new(Project::query);

Resource::<_, User>::new(User::query)
    .slug("members")
    .parent_resource(
        projects
            .as_parent()
            .relationship(Project::members)
            .allow_pivot_attributes([MembershipAttribute::Role]),
    )
    .api(Api::new())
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

Use `AssociateAction` and `DissociateAction` for a `HasMany` relationship. Associating sets the foreign key on the related record. Dissociating sets it to `None`, so the column must be nullable:

```rust
use filament::Context;
use filament::actions::{AssociateAction, DissociateAction};
use laravel::model::{HasMany, model};

use crate::models::User;

#[model]
struct Project {
    id: u64,
    #[has_many]
    tasks: HasMany<Task>,
}

#[model]
struct Task {
    id: u64,
    project_id: Option<u64>,
    title: String,
    completed: bool,
}

async fn can_assign(context: Context, task: Task) -> laravel::Result<bool> {
    let user = context.request().user::<User>().await?;
    Ok(user.is_some_and(|user| user.editor) && !task.completed)
}

let associate = AssociateAction::new()
    .relationship(Project::tasks, Task::title)
    .authorize_option_using(can_assign);

let dissociate = DissociateAction::new()
    .relationship(Project::tasks, Task::title);
```

A task may already belong to another project. Check whether the user may move it in [`authorize_option_using()`](#restricting-which-records-users-may-link).

## Selecting multiple records

Use `multiple(true)` to attach or associate several records at once. If any selection is invalid or a write fails, Filament rolls back the whole batch:

```rust
use filament::actions::AttachAction;

use crate::models::{Post, Tag};

AttachAction::new()
    .relationship(Post::tags, Tag::name)
    .multiple(true)
```

<DynamicSetting language="rust" methods="multiple()" expressions="browser" />

## Preloading the record select

By default, the select loads results when the user searches. Call `preload_record_select(true)` on an attach or associate action to load the first page when the select opens.

<DynamicSetting language="rust" methods="preload_record_select()" expressions="server" />

## Scoping the options

If a `BelongsToMany` filter includes join table columns, use qualified column equalities joined with `&`. For example, `col("project_user.role").eq("editor") & User::active.eq(true)` limits the choices to active users and sets the role on attachment.

Use `record_select_options_query()` to restrict the records available to attach or associate. The callback receives `Context`, the query and an `Option<String>` search term. Filament passes `None` when resolving selected labels and checking a submission:

```rust
use filament::actions::AttachAction;

use crate::models::{Post, Tag};

fn active_tags(attach: AttachAction<Post, Tag>) -> AttachAction<Post, Tag> {
    attach
        .record_select_options_query(|_, query, _| async move {
            Ok(query.filter(Tag::active.eq(true)))
        })
        .preload_record_select(true)
}
```

## Searching multiple columns

By default, Filament searches the title column. Use `record_select_search_columns()` to search other columns. Pass `false` to `force_search_case_insensitive()` to use the database's normal `LIKE` behavior:

```rust
use filament::actions::AttachAction;

use crate::models::{Project, User};

fn search_members(attach: AttachAction<Project, User>) -> AttachAction<Project, User> {
    attach
        .record_select_search_columns([User::name, User::email])
        .force_search_case_insensitive(false)
}
```

<DynamicSetting language="rust" methods="record_select_search_columns()" expressions="none" />

<DynamicSetting language="rust" methods="force_search_case_insensitive()" expressions="server" />

## Customizing the record select

Use `record_title_attribute()` to replace the column passed to `relationship()` for labeling, sorting and searching. Use `record_title()` to change only the labels, with a fixed string or a callback that receives the `Context` and related record.

<DynamicSetting language="rust" methods="record_title_attribute() record_title()" expressions="none" />

Use `record_select()` to configure the [select](../forms/select). When supplying your own `schema()`, include `action.get_record_select()` in it:

```rust
use filament::actions::AttachAction;

use crate::models::{Project, User};

fn member_picker(attach: AttachAction<Project, User>) -> AttachAction<Project, User> {
    let action = attach
        .record_title(|_, user: User| async move {
            Ok(format!("{} ({})", user.name, user.email))
        })
        .record_select(|select| select.options_limit(20));

    let picker = action.get_record_select();
    action.schema([picker])
}
```

## Allowing duplicates

By default, you can't attach the same record twice. To allow duplicates, call `allow_duplicates(true)` on both actions and give the join table a unique numeric `id` column. The detach action shows the title and `#id` and uses the join row's ID to remove only the selected link.

<DynamicSetting language="rust" methods="allow_duplicates()" expressions="server" />

## Disabling the option to link another record

Use `attach_another(false)` or `associate_another(false)` to hide the button that saves the selection and resets the form for another submission.

<DynamicSetting language="rust" methods="attach_another() associate_another()" expressions="browser" />

## Customizing the write

Use `using()` to replace the write for each authorized record. The callback receives `Context` and the related model. Get the parent with `context.subject::<Project>()?`. Return `Ok(false)` or an error to reject the batch.

Reporting `context.failure()`, `context.partial_success()` or `context.unknown()` doesn't roll back the write. The last report wins, including one from `after()`. Use `context.success()` to clear an earlier report.

## Running a relationship action outside the panel

For a standalone attach or detach action, pass the saved owner to `record()`. For example, use `attach.record(project).run_standalone::<User>(&context, data).await?` with the `AttachAction` configured above.

For a shared action, pass the registered resource, authenticated caller, parent key and form data to `run()`. Set `recordId` to the related key as a string, or to an array of strings for `multiple(true)`:

```rust
use filament::actions::AttachAction;
use filament::resources::Resource;
use serde_json::{Map, json};

use crate::models::{Project, User};

async fn attach_members(
    projects: &Resource<Project, User>,
    attach: &AttachAction<Project, User>,
    editor: &User,
    project_id: u64,
    members: Vec<String>,
) -> laravel::Result<bool> {
    let data = Map::from_iter([("recordId".to_owned(), json!(members))]);
    attach.run(projects, editor, project_id, data).await
}
```

`run()` and `run_with_read_identifier()` return `Ok(true)` on success or `Ok(false)` for a reported failure, partial success or unknown outcome. A rejected batch returns an error.

To [expose the action through the resource API](../resources/api#exposing-a-record-action), call `api(true)` on both the action and the resource. Send the same key or array in `meta.input.recordId`. An `ActionApi::result_using()` callback receives `&bool`, which is `true` only for a successful outcome.
