---
title: Presence
---

## Showing who is on a page

Place `Presence::for_page()` where you want to show the other people on the page. Use `authorize_using()` to decide who may participate:

```rust
use filament::schemas::Presence;

use crate::models::User;

Presence::for_page()
    .authorize_using(|_, participant: User| async move {
        Ok(participant.editor.into())
    })
```

Enable Filament's `database` feature and configure [panel access](../panels/authentication) and [real-time updates](realtime). Use a [cache store](https://github.com/laravel/rust-framework/blob/0.x/docs/cache.md) shared by your servers that supports atomic locks.

Use the panel's user type in `authorize_using()`. Filament uses the signed-in user's `name` and groups their tabs together.

Check the supplied `participant`, who may be someone other than the current user. Filament separates panels and tenants and checks access again before sharing a participant's name or focus.

## Showing who is working on a record

Use `Presence::for_record()` inside a form to share presence across pages for the same saved [subject](../forms/subjects):

```rust
use filament::forms::{Form, TextInput};
use filament::schemas::Presence;
use filament::Subject;
use laravel::OrAbort;

use crate::models::{Project, User};

#[laravel::query]
struct Selection {
    project: u64,
}

Form::new("project")
    .subject(Subject::of::<Project>()
        .resolve_using(|context| async move {
            let request = context.request();
            let user = request.user::<User>().await?.or_abort(401)?;
            let selection: Selection = request.query().await?;

            context.new_query::<Project>()?
                .filter(Project::organization_id.eq(user.organization_id))
                .find_or_fail(selection.project)
                .await
        }))
    .schema((
        Presence::for_record::<Project>()
            .authorize_using(|context, participant: User| async move {
                let project = context.subject::<Project>()?.or_abort(404)?;

                Ok((participant.organization_id == project.organization_id).into())
            }),
        TextInput::new(Project::name),
        TextInput::new(Project::status),
    ))
```

Filament shows focus beside a visible field with the same path on the same page, form and record. Fields inside modals or repeater items and fields revealed only by unsaved changes don't share focus.

Use `for_page()` for focus on forms without a subject. For forms with a subject, only `for_record()` shares focus, so a change of record can't move a focus indicator to the wrong record.

Presence doesn't send draft values, lock fields, grant access or replace [conflict protection](../forms/persistence#resolving-concurrent-edits).

## Sharing a resource audience

Use a resource's [`authorize_participant_using()`](10-discussions.md#sharing-a-participant-check) to share a participant check with record discussions on every page in the panel. Omit `authorize_using()` on `Presence::for_record()` for that model and audience. Use `name("staff")` to select a check registered with `authorize_named_participant_using("staff", ...)`.

## Separating audiences

Give each audience a distinct `name()` when different groups work on the same page or record. If you place two presence components in the same schema, give them different [keys](overview#setting-component-keys):

```rust
use filament::schemas::Presence;

use crate::models::User;

Presence::for_page()
    .key("staffPresence")
    .name("staff")
    .authorize_using(|_, participant: User| async move {
        Ok(participant.editor.into())
    })
```

## Recovering from a dropped connection

Filament checks presence every 10 seconds and when you reconnect. A tab that stops responding expires after 30 seconds. Other participants stop seeing it on their next check.
