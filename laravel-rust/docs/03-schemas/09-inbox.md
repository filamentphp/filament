---
title: Inbox
---

## Introduction

An `Inbox` shows outstanding work on a [page](../panels/pages) or dashboard. **Mine** includes work assigned to you and your groups. You can also filter by person or group, see unassigned items or view all the work you have access to.

## Defining sources

Pass one callback per source to `sources()`. For example, to show projects that need a follow-up call, return an `InboxItem` for each open call.

This example uses a [tenant panel](../panels/tenancy) at `/workspace/{slug}` with `Project` registered for tenant scoping using `scope_model_to_tenant::<Project>()`. Only the organization's owner may see these calls, and editors form the Sales group.

```rust
use filament::schemas::{Inbox, InboxItem};
use filament::{Context, Page};
use laravel::OrAbort;

use crate::models::{Organization, Project, User};

async fn calls(context: Context) -> laravel::Result<Vec<InboxItem>> {
    let user = context.request().user::<User>().await?.or_abort(401)?;
    let tenant = context.tenant::<Organization>()?;
    if tenant.user_id != user.id {
        return Ok(Vec::new());
    }

    let projects = context.new_query::<Project>()?
        .filter(Project::needs_call.eq(true))
        .get()
        .await?;

    Ok(projects.into_iter().map(|project| {
        InboxItem::new(format!("call-{}", project.id))
            .title(format!("Follow up on {}", project.name))
            .assigned_to_group("sales", "Sales", user.editor)
    }).collect())
}

Page::new("inbox")
    .content([
        Inbox::new()
            .sources([calls]),
    ])
```

Only return work the current user may see. Filament sends every returned item to the browser so it can filter and count them.

Use a stable, non-blank key without dots, unique across sources. To show the same work on a dashboard, pass `calls` to another inbox there. Give each inbox on the same page a distinct `key()`.

When combining different async functions in one array, wrap each in `filament::props::Prop::from()`, for example `.sources([Prop::from(calls), Prop::from(visits)])`.

## Assigning work

Use `assigned_to()` for a person or `assigned_to_group()` for a group. Pass the assignee's ID, display name and whether the item belongs in **Mine** for this user. Omit both methods for unassigned work.

```rust
use filament::schemas::InboxItem;

use crate::models::User;

|assignee: &User, viewer: &User| {
    InboxItem::new("call-42")
        .title("Call Acme")
        .assigned_to(assignee.id.to_string(), assignee.email.clone(), viewer.id == assignee.id)
}
```

Assignment grants no access. Calculate group membership each time the source runs.

## Acting on an item

Use [actions](../actions/overview) to open, assign, reassign, complete or withdraw an item. Filament runs the sources again before dispatching an action. Check access on the destination route too.

In the source above, pass each assigned item to `with_actions(item, &project, &user, tenant)` before returning it:

```rust
use filament::actions::Action;
use filament::schemas::{InboxItem, Method};
use filament::Context;
use laravel::model::update;
use serde::de::IgnoredAny;

use crate::models::{Organization, Project, User};

fn with_actions(item: InboxItem, project: &Project, user: &User, tenant: &Organization) -> InboxItem {
    let id = project.id;
    let workspace = format!("/workspace/{}", tenant.slug);

    item.actions([
        Action::new("open")
            .url(format!("{workspace}/projects?project={id}")),
        Action::new("complete")
            .authorize(user.editor && user.id == tenant.user_id)
            .action(Method::write(move |context: Context, _: IgnoredAny| async move {
                let query = context.new_query::<Project>()?
                    .filter(Project::id.eq(id))
                    .filter(Project::needs_call.eq(true));

                if update!(query { needs_call: false }).await? != 1 {
                    return Err(laravel::abort(409));
                }

                Ok(())
            }))
            .success_redirect_url(format!("{workspace}/inbox")),
    ])
}
```

Update the shared record once and redirect to refresh the inbox. When anyone opens the inbox again, the source omits the completed call. Reading a notification leaves the call open.

## Listing review requests and agent tasks

Add [`Approvals::inbox()`](../actions/approvals#deciding-requests-in-the-inbox) for each resource whose approval requests you want to list, and [`Tasks::inbox()`](../panels/agents#adding-tasks-to-the-inbox) for delegated tasks waiting for an answer. Pass them alongside your own sources:

```rust
use std::sync::Arc;

use filament::actions::Approvals;
use filament::agents::Tasks;
use filament::resources::Resource;
use filament::schemas::Inbox;

use crate::models::{Order, User};

fn work(orders: &Arc<Resource<Order, User>>) -> Inbox {
    Inbox::new()
        .sources([
            Approvals::inbox(orders),
            Tasks::inbox(),
        ])
}
```

Users decide requests and answer tasks from the inbox with the same permission checks as in the timeline and the assistant.
