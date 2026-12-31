---
title: Record history
---

## Tracking changes

Record history shows which fields changed, when, who changed them and why. You can use it without real-time updates.

Enable Filament's `database` feature and a Laravel database driver. Create an application migration and run it on each database where you track records:

```rust
use laravel::db::Connection;

pub async fn migrate(connection: &Connection) -> laravel::Result<()> {
    filament::history::migrate(connection).await
}
```

In `src/app.rs`, register one `History` provider alongside your panels. Use `without_values()` to record that a field changed without keeping either value:

```rust
use filament::History;
use filament::history::Tracking;
use laravel::Application;

use crate::models::Project;

Application::configure()
    .with_providers(|providers| {
        providers.add(History::new()
            .observe::<Project>(Tracking::new()
                .fields([Project::name, Project::status])
                .without_values(["budget"])));
    })
```

`fields()` keeps database values. `without_values()` takes precedence if you list a field in both places. Changing this setting hides previously recorded values from the timeline without erasing them from storage.

Both methods accept Rust field names or typed model columns. `history.tracking::<Project>()` returns `None` for an unregistered model. On a registration, use `get_fields()` and `fields_without_values()` to inspect its fields.

To track only some records, use `when()`. Filament checks the record at the time of each write:

```rust
use filament::history::Tracking;

use crate::models::Project;

Tracking::new()
    .fields(["name"])
    .when(|record: &Project| record.status == "published")
```

## Showing a record's history

Add `History::record()` to a [timeline](timeline) with an existing `Project` as its [subject](../forms/subjects). Pass the model and user types and the slug of the [resource](../resources/overview) registered on the current panel:

```rust
use filament::History;
use filament::schemas::Timeline;

use crate::models::{Project, User};

Timeline::new()
    .sources([History::record::<Project, User>("projects")])
```

Use `History::record_from_extension::<Project, Membership>("projects")` instead if middleware supplies the resource's access object as a request extension.

Filament checks the current tenant, resource, record and readable attributes on every request, including when loading older entries or following a link. An entry with no readable changes disappears, including its actor and reason. A missing value appears as unavailable, distinct from `null` or an empty string.

On a shared database, history follows the record when it moves between tenants. Restrict history access if the new tenant shouldn't see earlier changes, and don't reuse record IDs.

Keep the model's morph name, connection name, database name, table name and primary key stable. Changing any of them disconnects the record from its earlier history. Moving the database to another server keeps it.

### Showing new entries as they're recorded

Call `realtime(true)` to add new entries to the top of the timeline after each change commits. [Observe the model](realtime#observing-model-changes) to signal its changes:

```rust
use filament::History;
use filament::schemas::Timeline;

use crate::models::{Project, User};

Timeline::new()
    .sources([History::record::<Project, User>("projects")
        .realtime(true)])
```

Filament reads the new entries for each viewer with the same access checks, and removes the timeline if the viewer loses access. [Reported changes](#reporting-writes-that-bypass-model-events) also refresh the timeline.

<DynamicSetting language="rust" methods="realtime()" expressions="none" />

## Restricting access to history

Use `authorize_using()` to require additional permission. The policy receives the freshly loaded record:

```rust
use filament::History;

use crate::models::{Project, User};

History::record::<Project, User>("projects")
    .authorize_using(|user: &User, project: &Project| {
        user.editor && user.organization_id == project.organization_id
    })
```

## Restoring previous values

History is read-only by default. To offer **Restore previous values**, pass the handle of a [shared action](../actions/overview#sharing-an-action-across-interfaces) registered on the resource to `recovery_action()`:

```rust
use filament::actions::Action;
use filament::forms::TextInput;
use filament::resources::{Attribute, Resource};
use filament::schemas::Timeline;
use filament::History;
use laravel::validation::InvalidInput;
use serde::Deserialize;

use crate::models::{Project, User};

#[derive(Deserialize)]
struct UpdateProject {
    name: String,
}

async fn update_project(user: &User, mut project: Project, input: UpdateProject) -> laravel::Result<()> {
    if !user.editor || user.organization_id != project.organization_id {
        return Err(laravel::abort(403));
    }
    if input.name.trim().is_empty() || input.name.chars().count() > 100 {
        return Err(InvalidInput::new()
            .with("name", "Enter a name of 1 to 100 characters.")
            .into());
    }

    project.update().name(input.name).await?;
    Ok(())
}

let update = Action::new("update")
    .schema([TextInput::new(Project::name)
        .required(true)
        .max_length(100)])
    .handler(update_project);

let projects = Resource::<_, User>::new(Project::query)
    .modify_query_using(|user: &User, query| query.filter(Project::organization_id.eq(user.organization_id)))
    .attributes([Attribute::new(Project::name)])
    .actions([&update]);

let timeline = Timeline::new()
    .sources([History::record::<Project, User>("projects")
        .recovery_action(&update)]);
```

Place `timeline` on the project subject. Use a fixed schema with one field per scalar attribute. Exclude the record key, layouts, relationships, collections, uploads and passwords. Keep numbers within JavaScript's safe integer range.

The user reviews retained values and chooses which to keep if a field changed again. Every action field must remain readable and editable with both saved and proposed values.

Use `without_recovery_action()` to make the history read-only again.

### Requiring approval to restore values

If the action [requires approval](../actions/approvals), confirmation requests approval instead of changing the record, unless the user may run the action directly. The request stores only the selected, retained changes. Reviewers need access to both the history and the request.

The requester confirms the approved values in the history. If any input to the action has changed, they need fresh approval. If [the reviewer applies changes](../actions/approvals#letting-the-reviewer-apply-changes), they resolve conflicts and confirm the restore instead. History records both people.

### Saving restored values in the handler

Filament validates the fields and passes the selected previous values and the latest saved values for all other inputs to the handler. As with `run()`, UI hooks and rate limits don't run. Enforce authorization and application rules in the handler.

Update the locked record once and [report writes that bypass model events](#reporting-writes-that-bypass-model-events). Both versions must satisfy `when()`.

Save the confirmed values exactly. Apart from automatic timestamps, changes to other fields cancel the restore. Use the history entry to identify the editor instead of updating `edited_by` in an observer.

The new `recovery` entry records the signed-in user as performer and the original entry's ID as its group. Restoring values doesn't undo external effects such as payments.

## Identifying the requester and the actor

For `update()`, load the record with `lock_for_update()` inside the writing transaction. Laravel uses the model's in-memory values as the previous values, so don't pass a model with unsaved edits.

Wrap related writes in `Change::run()`. For example, a buyer may request an import that a background process performs:

```rust
use filament::Actor;
use filament::history::Change;

use crate::models::{Project, User};

async fn import_project(project: &mut Project, buyer: &User, batch: String, name: String) -> laravel::Result<()> {
    Change::new("import")
        .requested_by(buyer)
        .performed_by(Actor::process("project-import"))
        .group(batch)
        .reason("Updated the project from the supplier catalogue.")
        .run(async || {
            project.update().name(name).await?;
            Ok(())
        })
        .await
}
```

Use `Actor::agent("catalogue-assistant")` for an agent or `Actor::user(user)` for a person. User identities include the Rust type, authentication ID and `web` guard. For another guard, use `requested_by_guard("buyers")` before or after `requested_by()`, or `Actor::user(user).guard("buyers")`.

A panel form save records the panel's signed-in user as the actor, with the source `panel`, unless it runs inside your own `Change`.

An [approved action](../actions/approvals#running-an-approved-action) records its requester as the actor, with the source `approval` and the approval request ID as the group. [Restoring previous values](#restoring-previous-values) keeps the `recovery` source and original entry ID even after approval. When a [reviewer applies changes](../actions/approvals#letting-the-reviewer-apply-changes), Filament records the reviewer as the actor and the requester separately.

Writes in `after_save()` and other work after the commit aren't part of it. Filament never assumes the signed-in user did any other write. Start a new change in a separately spawned task or job, reusing the group ID for writes from the same import. Everyone who can see any change in an entry can see its source, group, reason and attribution, so keep restricted values out of that information.

## Reporting writes that bypass model events

Filament observes `Created` and `Updated` events. It normally records changes after the outer transaction commits on the model's connection. Rolling back a savepoint discards its changes. A failure to store history after commit cannot undo the write.

When [restoring previous values](#restoring-previous-values), Filament saves the restored values and their history entry in the same transaction. If either fails, both roll back.

Report deletes explicitly. `Deleted` carries the model passed to `delete()`, which may contain unsaved edits. Load and lock the persisted record in the authorized writing transaction before deleting it, then call `report_change(&record, before, json!({})).await?` after the delete succeeds.

Quiet saves, mass updates and deletes, raw SQL and writes outside the application need an explicit report. For each affected record, pass only the changed fields, using Rust field names rather than database column names in both snapshots:

```rust
use filament::history::report_change;
use serde_json::json;

use crate::models::Project;

async fn rename_project(project: &mut Project, name: String) -> laravel::Result<()> {
    let before = json!({"name": project.name});
    project.update().name(name).quietly().await?;

    report_change(project, before, json!({"name": project.name})).await
}
```

Report inside the writing transaction or after a successful commit. Omit an unavailable value from the corresponding object. Don't report an observed write a second time.
