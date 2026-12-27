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

A panel form save records the panel's signed-in user as the actor, with the source `panel`, unless it runs inside your own `Change`. An [approved action](../actions/approvals#running-an-approved-action) records its requester as the actor, with the source `approval` and the approval request ID as the group. When a [reviewer applies changes](../actions/approvals#letting-the-reviewer-apply-changes), Filament records the reviewer as the actor and the requester separately.

Writes in `after_save()` and other work after the commit aren't part of it. Filament never assumes the signed-in user did any other write. Start a new change in a separately spawned task or job, reusing the group ID for writes from the same import. Everyone who can see any change in an entry can see its source, group, reason and attribution, so keep restricted values out of that information.

## Reporting writes that bypass model events

Filament observes `Created` and `Updated` events. It records changes after the outer transaction commits on the model's connection. Rolling back a savepoint discards its changes. A failure to store history after commit cannot undo the write.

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
