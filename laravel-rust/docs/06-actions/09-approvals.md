---
title: Approvals
---

## Requiring approval for an action

Use `requires_approval()` on a [shared action](overview#sharing-an-action-across-interfaces) to require a decision before it runs. By default, the requester runs the approved action. You can also [let the reviewer apply changes](#letting-the-reviewer-apply-changes).

```rust
use filament::actions::{Action, Approval, ApprovalContext};
use filament::resources::Resource;
use serde::{Deserialize, Serialize};

use crate::models::{Order, User};

#[derive(Clone, Deserialize, Serialize)]
struct Refund {
    amount: i64,
    reason: String,
}

async fn refund_order(user: &User, order: Order, input: Refund) -> laravel::Result<()> {
    if !user.editor || input.amount > 500 {
        return Err(laravel::abort(403));
    }

    // Send the refund to the payment provider.
    Ok(())
}

let refund = Action::new("refund")
    .handler(refund_order)
    .requires_approval(Approval::new()
        .authorize_request_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor)
        .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor));

let orders = Resource::new(Order::query)
    .actions([&refund]);
```

Derive `Serialize` for the handler's input so Filament can store it with the request. Record actions also need `Deserialize` to run with the approved input.

Without `authorize_request_using()` and `authorize_decision_using()`, nobody can request or decide. Both callbacks receive the user and an `ApprovalContext` with the scoped `record`, its `key` and the proposed `data`, and may return a `bool` or a `laravel::auth::Access`.

Neither callback authorizes the action itself, so keep the handler's own authorization and validation checks. Approval doesn't replace [confirmation](overview#asking-for-confirmation).

[`DeleteAction`](delete) and [handlers without a record](overview#registering-an-action-without-a-record) accept `requires_approval()` too. A handler without a record takes the panel or resource it's registered on instead of a resource and key, such as `sync.request_approval(&panel, user)`, and its callbacks receive an `ApprovalContext<'_>` without a `record` or `key`.

Use an `Authenticatable` user model whose authentication ID is its primary key so Filament can look up requesters and reviewers.

Enable the `database` feature and run this application migration on the default connection before requesting a review. Approved runs also need the resource's model on that connection:

```rust
use filament::actions::ApprovalRounds;
use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    ApprovalRounds::migrate(transaction).await
}
```

Use `without_approval()` to remove the requirement before registration.

## Letting some users run the action directly

By default, nobody can skip approval. Use `authorize_direct_run_using()` to let some users run the action without a request:

```rust
use filament::actions::{Action, Approval, ApprovalContext};
use filament::resources::Resource;
use serde_json::Value;

use crate::models::{Order, User};

async fn refund_order(user: &User, order: Order, input: Value) -> laravel::Result<()> {
    Ok(())
}

let refund = Action::new("refund")
    .handler(refund_order)
    .requires_approval(Approval::new()
        .authorize_request_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor)
        .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Order>| user.can_change_totals)
        .authorize_direct_run_using(|user: &User, _: ApprovalContext<'_, Order>| user.can_change_totals));

let orders = Resource::new(Order::query)
    .actions([&refund]);
```

For these users, submitting the action's modal runs it directly, and `run()` works without an approval. Filament checks this permission on every run and retry, and always checks an approval you supply.

Base the permission on the user, the `record` and its `key`. The callback's `data` is always empty, so it can't check an input such as the refund amount.

Use `without_authorize_direct_run_using()` to require approval again for everyone.

## Requiring approval based on the submitted input

Use `required_when()` to require review even for users who may run the action directly. For example, require approval for refunds of 10,000 cents or more:

```rust
use filament::actions::{Approval, ApprovalContext};

use crate::models::{Order, User};

let approval = Approval::new()
    .authorize_request_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor)
    .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Order>| user.is_admin)
    .authorize_direct_run_using(|user: &User, _: ApprovalContext<'_, Order>| user.can_change_totals)
    .required_when(|_, context| {
        context.data["amount"].as_i64().is_none_or(|amount| amount >= 10000)
    });
```

Returning `false` never grants permission. The condition receives the user and an `ApprovalContext` with the record, its key and the validated form data or mapped API input. When calling `run()`, `attempt()` or `run_bulk()` yourself, pass validated, normalized data.

Keep the condition and API input mapper read-only. Filament checks the input again before writing and on retries, but not when displaying the action or looking up a result. Use `without_required_when()` to remove the condition.

## Requesting approval

Pass the resource, the requester, the record key and the exact input the handler will receive to `request_approval()`. Filament stores these values with the request, so don't include credentials or other secrets.

```rust
use filament::actions::{Action, Approval, ApprovalContext};
use filament::resources::Resource;
use serde_json::{Value, json};

use crate::models::{Order, User};

async fn refund_order(user: &User, order: Order, input: Value) -> laravel::Result<()> {
    Ok(())
}

let refund = Action::new("refund")
    .handler(refund_order)
    .requires_approval(Approval::new()
        .authorize_request_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor)
        .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor));
let orders = Resource::new(Order::query)
    .actions([&refund]);

let request_refund = async |user: &User, id: u64| {
    refund.request_approval(&orders, user, id, json!({"amount": 50, "reason": "Late delivery"}))
        .await
};
```

Unless the user may [run the action directly](#letting-some-users-run-the-action-directly), submitting the action's modal requests approval and shows an "Approval requested" notification. Submitting it again replaces your earlier request for that record that hasn't run yet, so an earlier decision stops authorizing the action.

Chain `read_identifier()` with the current read identifier when the action requires one. The approved run checks the record against it, so a record that changed in the meantime needs another review, as does a different target or input.

By default, requests belong to the panel and tenant they were made in. Direct calls outside a panel have their own scope.

Keep the panel ID, tenant, resource slug, action name and the requester's user table and ID stable across deployments. Changing any of them, or enabling or disabling `applied_by_reviewer()`, detaches open requests, which then need another review.

## Sharing approvals across panels

Use `shared_across_panels()` on the same approval in both panels. For example, a customer can request a refund in `app` and a manager can decide it in `staff` without either person needing access to the other panel:

```rust
use filament::actions::{Approval, ApprovalContext};

use crate::models::{Order, User};

Approval::new()
    .shared_across_panels(["app", "staff"])
    .authorize_request_using(|user: &User, _: ApprovalContext<'_, Order>| user.can_view_orders)
    .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Order>| user.can_change_totals)
    .reviewable_inputs(["amount"]);
```

Register the same action on the same resource model and slug in both panels. You can show just the [timeline](#reviewing-requests-in-a-timeline) in `staff`. For a [standalone decision](#requesting-a-standalone-decision), use the same approval name.

Both panels must use the same set of panel IDs and the same user model. They must have the same verified tenant or both have no tenant. Panels outside the set stay separate.

Each panel checks its own record and field access. In another panel, even the requester needs permission to view or decide to see the request. Everyone who can see the request can see the participants and explanation, so keep private notes separate.

The requester revises, runs or retries the request in `app`. With [`applied_by_reviewer(true)`](#letting-the-reviewer-apply-changes), the manager applies the edit in `staff` using that panel's action and their own permissions.

Use `without_shared_panels()` to stop sharing. Changing the set of panels detaches open requests.

## Showing inputs to reviewers

`input()` returns the input the given user may see. Inputs that match a resource attribute follow the reviewer's read access. Other inputs stay hidden unless you list them with `reviewable_inputs()`:

```rust
use filament::actions::{Approval, ApprovalContext};

use crate::models::{Order, User};

Approval::new()
    .authorize_request_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor)
    .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor)
    .reviewable_inputs(["amount", "reason"]);
```

The same field access applies to the requester and anyone else who can view the request.

## Reviewing requests in a timeline

[Recovery requests](../schemas/record-history#restoring-previous-values) appear only in the record history with recovery enabled. Reviewers need access to both the history and the request. When applying a recovery, they choose between saved and previous values instead of entering replacements.

Add `Approvals::for_record()` to a [timeline](../schemas/timeline) whose [subject](../forms/subjects) is the record to show the approval requests for that record's actions. Pass the resource the actions are registered on:

```rust
use std::sync::Arc;

use filament::actions::Approvals;
use filament::resources::Resource;
use filament::schemas::Timeline;

use crate::models::{Order, User};

fn order_timeline(orders: &Arc<Resource<Order, User>>) -> Timeline {
    Timeline::new()
        .sources([Approvals::for_record(orders)])
}
```

Reviewers approve, reject or request changes in the timeline, with an optional explanation. The requester confirms and runs an approved request there, and the timeline shows its outcome beside the decision.

The timeline calls a custom action's handler without the original page's `before()` and `after()` hooks. Put checks that must run every time in the handler. Built-in actions such as `DeleteAction` still run their own hooks.

Nobody can decide their own request. A request from a [delegated task](../panels/agents#proposing-changes-for-review) shows that the assistant made it on the requester's behalf. Requests on selected records and requests for actions without a record don't appear in a record's timeline, so decide them in the [inbox](#deciding-requests-in-the-inbox). Standalone requests appear in neither, so [record their decisions](#recording-a-decision) in your own code. Inputs use the labels from the action's form.

## Deciding requests in the inbox

Add `Approvals::inbox()` to an [inbox](../schemas/inbox) to list the pending requests for the resource's actions:

```rust
use std::sync::Arc;

use filament::actions::Approvals;
use filament::resources::Resource;
use filament::schemas::Inbox;

use crate::models::{Order, User};

fn order_requests(orders: &Arc<Resource<Order, User>>) -> Inbox {
    Inbox::new()
        .sources([Approvals::inbox(orders)])
}
```

Each request is assigned to the **Reviewers** group and appears in **Mine** for users who may decide it. They can approve, reject or request changes with an optional explanation, and **Open record** links to the record's view or edit page. Users who may only [view the request](#letting-others-view-requests) see it without decision buttons, and requesters don't see their own requests.

Approve and apply [reviewer-applied changes](#letting-the-reviewer-apply-changes) in the record's timeline. The inbox only offers to reject them or request changes, and **Open record** appears only when the resource has a view or edit page, so give reviewers a way to reach the timeline. Requests for a resource nested under a parent resource aren't listed.

To route requests to your own group, reassign the items the source returns. Set `mine` only for users who may decide the requests, or they'll see items in **Mine** that they can't act on:

```rust
use std::sync::Arc;

use filament::actions::Approvals;
use filament::props::Prop;
use filament::resources::Resource;
use filament::schemas::InboxItem;
use filament::Context;
use laravel::OrAbort;

use crate::models::{Order, User};

fn refunds(orders: &Arc<Resource<Order, User>>) -> Prop<Vec<InboxItem>> {
    let approvals = Approvals::inbox(orders);

    Prop::from(move |context: Context| {
        let approvals = approvals.clone();

        async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            let items = approvals.resolve(&context).await?;

            Ok(items.into_iter()
                .map(|item| item.assigned_to_group("finance", "Finance", user.can_change_totals))
                .collect::<Vec<_>>())
        }
    })
}
```

## Letting others view requests

By default, only the requester in the original panel and people who may decide see a request. Use `authorize_view_using()` to let others see it without granting permission to decide:

```rust
use filament::actions::{Approval, ApprovalContext};

use crate::models::{Order, User};

Approval::new()
    .authorize_request_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor)
    .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Order>| user.can_change_totals)
    .authorize_view_using(|user: &User, _: ApprovalContext<'_, Order>| user.can_view_orders);
```

Use `without_authorize_view_using()` to remove access for additional viewers.

## Letting the reviewer apply changes

Use `applied_by_reviewer(true)` on a single-record action to let a reviewer edit the requested values and run the handler as part of approving them. Give the action a fixed `schema()` with one field for each resource attribute you want people to change:

```rust
use std::sync::Arc;

use filament::actions::{Action, Approval, ApprovalContext, Approvals};
use filament::forms::TextInput;
use filament::resources::{Attribute, Resource};
use filament::schemas::{Section, Timeline};
use laravel::model::model;
use serde::{Deserialize, Serialize};

use crate::models::User;

#[model]
struct Product {
    id: u64,
    price: i64,
    stock: i64,
}

#[derive(Deserialize, Serialize)]
struct Correction {
    price: String,
    stock: String,
}

async fn correct_product(user: &User, mut product: Product, input: Correction) -> laravel::Result<()> {
    if !user.editor {
        return Err(laravel::abort(403));
    }

    product.update()
        .price(input.price.parse::<i64>()?)
        .stock(input.stock.parse::<i64>()?)
        .await?;
    Ok(())
}

let correct = Action::new("correct")
    .schema([
        TextInput::new(Product::price)
            .required(true),
        TextInput::new(Product::stock)
            .required(true),
    ])
    .handler(correct_product)
    .requires_approval(Approval::new()
        .applied_by_reviewer(true)
        .authorize_request_using(|_: &User, _: ApprovalContext<'_, Product>| true)
        .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Product>| user.editor)
        .authorize_direct_run_using(|user: &User, _: ApprovalContext<'_, Product>| user.editor));

let products = Arc::new(Resource::new(Product::query)
    .attributes([Attribute::new(Product::price), Attribute::new(Product::stock)])
    .actions([&correct]));

let product_details = || -> laravel::Result<Section> {
    Ok(Section::new("Product")
        .schema((
            correct.for_subject(&products)?,
            Timeline::new()
                .sources([Approvals::for_record(&products)]),
        )))
};
```

Here, [`authorize_direct_run_using()`](#letting-some-users-run-the-action-directly) lets editors use the same action to change a product directly, without creating a request.

With `applied_by_reviewer(true)`, Filament also checks `authorize_request_using()` with empty `data` to decide whether to show the action to users who can't run it directly. It checks again with only the changed values on submission.

Place the section in a schema whose [subject](../forms/subjects) is the product. The form opens with the saved values. Submitting it for review requests only the changes, without updating the product.

Requesting and applying changes require read access to every resource attribute in the form. The timeline shows only changes the viewer may read.

The reviewer can reject the request, request changes or open the form to review and apply the changes. The form shows the requested values alongside the latest saved values for unchanged fields.

If someone else edits the same field before or during review, Filament asks the reviewer to [resolve the conflict](../forms/persistence#resolving-concurrent-edits). You can't combine `applied_by_reviewer(true)` with `requires_read_identifier(true)` or bulk actions.

**Approve and apply** runs the handler as the reviewer with the final form values. There's no separate `approve()` or `run()` step.

The approval entry shows the fields the requester asked to change. Use [record history](../schemas/record-history) to see other fields the reviewer changed and who requested and applied the edit.

## Recording a decision

Load a request by its ID with `find_approval()`, such as `refund.find_approval(&orders, id)?`, then use `approve()`, `reject()` or `request_changes()` with the reviewer. Each one accepts an optional `explanation()`. A request takes one decision, and later ones fail with a `409` error.

```rust
use filament::actions::ApprovalRequest;

use crate::models::{Order, User};

async fn review_refund(reviewer: &User, request: &ApprovalRequest<'_, User, Order>) -> laravel::Result<()> {
    request
        .request_changes(reviewer)
        .explanation("Check the delivery date first.")
        .await
}
```

`decision()` returns an `ApprovalDecision` with the request's `status` (`Pending`, `Approved`, `Rejected` or `ChangesRequested`), its `explanation` and `decided_at`, and whether a later round `superseded` it:

```rust
use filament::actions::{ApprovalRequest, ApprovalStatus};

use crate::models::{Order, User};

async fn is_approved(user: &User, request: &ApprovalRequest<'_, User, Order>) -> laravel::Result<bool> {
    let decision = request.decision(user).await?;

    Ok(decision.status == ApprovalStatus::Approved && !decision.superseded)
}
```

`requester_id` and `reviewer_id` hold the stored user IDs as strings. `reviewer_id` is `None` until someone decides. Only users who can view the request can read these details.

Chain `previous()` with the earlier request to start another round for the same target, such as `refund.request_approval(&orders, user, id, input).previous(&earlier).await`. Filament keeps the earlier decision, but it can no longer authorize the action. Only the original requester can revise a request, and only before it runs.

## Running an approved action

As the original requester, pass the approved request to `run_with_approval()`. Unless [`authorize_direct_run_using()`](#letting-some-users-run-the-action-directly) allows a direct run, `run()` refuses with a `409` error:

```rust
use filament::actions::{Action, Approval, ApprovalContext, ApprovalRequest};
use filament::resources::Resource;
use serde_json::{Value, json};

use crate::models::{Order, User};

async fn refund_order(user: &User, order: Order, input: Value) -> laravel::Result<()> {
    Ok(())
}

let refund = Action::new("refund")
    .handler(refund_order)
    .requires_approval(Approval::new()
        .authorize_request_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor)
        .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor));
let orders = Resource::new(Order::query)
    .actions([&refund]);

let refund_now = async |user: &User, id: u64, approval: &ApprovalRequest<'_, User, Order>| {
    let input = json!({"amount": 40, "reason": "Late delivery"});

    refund.run_with_approval(&orders, user, id, input, approval).await
};
```

Filament checks the approval, the request permission and record access again inside the write. Start the run outside a database transaction, because Filament reserves the approval before the write begins.

One approval covers one execution. A failed execution leaves the decision unchanged, so request approval again without `previous()` to try again.

For [retryable actions](overview#retrying-an-action-safely), use `refund.attempt_with_approval(&orders, user, id, input, request_id, &approval)` and reuse the original request ID to recover the result. [API](../resources/api#running-an-approved-action) clients send the request's ID as `meta.approvalId`.

If two different request IDs compete for the same approval, only one can run. The other may have a `failure` receipt even if the approved action succeeded.

[Record history](../schemas/record-history) attributes the run's writes to the requester, with the source `approval` and the request ID as the group, unless you run it inside your own `Change`.

[Restoring previous values](../schemas/record-history#restoring-previous-values) uses the `recovery` source and the original history entry ID instead.

## Approving an action on selected records

Pass a [record selection](overview#running-an-action-on-selected-records) to `request_bulk_approval()`. Once it's approved, rebuild the selection with the same keys and chain `approval()` on `run_bulk()`:

```rust
use filament::actions::{Action, Approval, ApprovalContext, ApprovalRequest};
use filament::resources::Resource;
use serde_json::{Value, json};

use crate::models::{Order, User};

async fn refund_order(user: &User, order: Order, input: Value) -> laravel::Result<()> {
    Ok(())
}

let refund = Action::new("refund")
    .handler(refund_order)
    .requires_approval(Approval::new()
        .authorize_request_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor)
        .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor));
let orders = Resource::new(Order::query)
    .actions([&refund]);
let input = json!({"amount": 50, "reason": "Late delivery"});

let request_refunds = async |user: &User| {
    let selection = orders.select_records(user, [1, 8]).await?;

    refund.request_bulk_approval(&orders, user, &selection, input.clone()).await
};

let run_refunds = async |user: &User, approval: &ApprovalRequest<'_, User, Order>| {
    let selection = orders.select_records(user, [1, 8]).await?;

    refund.run_bulk(&orders, user, &selection, input.clone())
        .approval(approval)
        .await
};
```

The approval covers exactly the records selected when it was requested. Selecting more or fewer records needs another review. When you rebuild the selection, records that were deleted or that the requester can no longer view drop out, and records that changed get a new read identifier if the resource uses them. If the rebuilt selection doesn't match the approval, `run_bulk()` refuses with a `409` error before any record runs, so request approval again.

By default, a record that becomes unavailable during the run is `Rejected` on its own. With a [whole-selection handler](overview#running-one-handler-for-the-whole-selection), any such rejection stops the entire selection and leaves the approval unused if the handler hasn't started.

## Requesting a standalone decision

Use `Approval::named()` with a unique name when there's no action to run. Use `request()` to record the subject and the proposed input:

```rust
use filament::actions::{Approval, ApprovalContext};
use serde_json::json;

use crate::models::User;

let review = Approval::named("budget")
    .authorize_request_using(|user: &User, _: ApprovalContext<'_>| user.editor)
    .authorize_decision_using(|user: &User, _: ApprovalContext<'_>| user.editor);

let request_budget = async |user: &User| {
    review.request(user, "spring", json!({"amount": 500})).await
};
```

Keep the request's `id`. In a later request, the reviewer can use `review.find(id).approve(&reviewer).await` with the same definition, and you can check the result with `decision()`.
