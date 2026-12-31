---
title: Approvals
---

## Requiring approval for an action

Use `RequiresApproval()` on a [shared action](overview#sharing-an-action-across-interfaces) to require a decision before it runs. By default, the requester runs the approved action. You can also [let the reviewer apply changes](#letting-the-reviewer-apply-changes).

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"

	"app/models"
)

type Order struct {
	ID        int64
	SupportID int64
	ManagerID int64
}

type RefundInput struct {
	Amount int64  `json:"amount"`
	Reason string `json:"reason"`
}

func refundOrder(ctx context.Context, order *Order, input RefundInput) (*Order, error) {
	return order, nil
}

var refund = actions.NewAction("refund").
	RequiresApproval(actions.NewApproval().
		AuthorizeRequestUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
			return auth.Allow(auth.User[models.User](ctx).ID == order.SupportID)
		}).
		AuthorizeDecisionUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
			return auth.Allow(auth.User[models.User](ctx).ID == order.ManagerID)
		})).
	Handler(refundOrder)

var orders = filament.NewResource[Order]().
	Actions(refund)
```

Without `AuthorizeRequestUsing()` and `AuthorizeDecisionUsing()`, nobody can request or decide. Both callbacks receive the record (`nil` for an action without a record) and an `actions.ApprovalTarget` with its key and the proposed input, and return an `error`: `nil` allows it, and a `*auth.Denial` such as `auth.Allow(false)` keeps its message and status. Neither one authorizes the action itself, so keep the handler's own authorization and validation checks.

Call `RequiresApproval()` on the definition before attaching the handler. Built-in record actions such as [`actions.NewDeleteAction()`](delete) accept it too.

For [actions without a record](overview#registering-an-action-without-a-record), omit the key. Use `sync.RunWithApproval(ctx, panel, input, approval)` for `InputHandler()` or `sync.RunWithApproval(ctx, panel, approval)` for `ContextHandler()`.

Add `filament.ApprovalRoundsMigration()` to your application's `[]db.Migration` and run your migrations before requesting a review.

Use `WithoutApproval()` to remove the requirement before registration.

## Letting some users run the action directly

By default, nobody can skip approval. Use `AuthorizeDirectRunUsing()` to let some users run the action without a request:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"

	"app/models"
)

type Order struct {
	ID        int64
	SupportID int64
	ManagerID int64
}

type RefundInput struct {
	Amount int64  `json:"amount"`
	Reason string `json:"reason"`
}

func managesOrder(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
	return auth.Allow(auth.User[models.User](ctx).ID == order.ManagerID)
}

var refund = actions.NewAction("refund").
	RequiresApproval(actions.NewApproval().
		AuthorizeRequestUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
			return auth.Allow(auth.User[models.User](ctx).ID == order.SupportID)
		}).
		AuthorizeDecisionUsing(managesOrder).
		AuthorizeDirectRunUsing(managesOrder)).
	Handler(func(ctx context.Context, order *Order, input RefundInput) (*Order, error) {
		return order, nil
	})

var orders = filament.NewResource[Order]().
	Actions(refund)
```

For these users, submitting the action's modal runs it directly, and `Run()` works without an approval. Filament checks this permission again on execution and retries, and always checks an approval you supply.

Base direct access on the signed-in user, the record and `target.Key`, not on an input such as a refund amount. `target.Input` is empty because Filament rechecks access when reading a receipt, which doesn't store the submitted values.

Use `WithoutAuthorizeDirectRunUsing()` to require approval again for everyone.

## Requiring approval based on the submitted input

Use `RequiredWhen()` to require review even for users who may run the action directly. For example, require approval for refunds of 10,000 cents or more:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"

	"app/models"
)

type Order struct {
	ID        int64
	SupportID int64
	ManagerID int64
}

type RefundInput struct {
	Amount int64 `json:"amount"`
	Reason string `json:"reason"`
}

func managesOrder(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
	return auth.Allow(auth.User[models.User](ctx).ID == order.ManagerID)
}

actions.NewApproval().
	AuthorizeRequestUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
		user := auth.User[models.User](ctx)

		return auth.Allow(user.ID == order.SupportID || user.ID == order.ManagerID)
	}).
	AuthorizeDecisionUsing(func(ctx context.Context, _ *Order, _ actions.ApprovalTarget) error {
		return auth.Allow(auth.User[models.User](ctx).IsAdmin)
	}).
	AuthorizeDirectRunUsing(managesOrder).
	RequiredWhen(func(_ context.Context, _ *Order, input RefundInput) (bool, error) {
		return input.Amount >= 10000, nil
	})
```

Returning `false` never grants permission. The condition receives the record and the handler's typed input after form validation or API mapping. When calling `Run()`, `Attempt()` or `RunBulk()` yourself, pass validated, normalized input.

Keep the condition and API input mapper read-only. Filament checks the input again before writing and on retries, but not when displaying the action or looking up a result. Use `WithoutRequiredWhen()` to remove the condition.

## Requesting approval

Pass the resource, the record key and the exact input the handler will receive to `RequestApproval()`. Filament stores these values with the request, so don't include credentials or other secrets.

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"

	"app/models"
)

type Order struct {
	ID        int64
	SupportID int64
	ManagerID int64
}

type RefundInput struct {
	Amount int64  `json:"amount"`
	Reason string `json:"reason"`
}

var refund = actions.NewAction("refund").
	RequiresApproval(actions.NewApproval().
		AuthorizeRequestUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
			return auth.Allow(auth.User[models.User](ctx).ID == order.SupportID)
		}).
		AuthorizeDecisionUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
			return auth.Allow(auth.User[models.User](ctx).ID == order.ManagerID)
		})).
	Handler(func(ctx context.Context, order *Order, input RefundInput) (*Order, error) {
		return order, nil
	})

var orders = filament.NewResource[Order]().
	Actions(refund)

func requestRefund(ctx context.Context, id int64) (*actions.ApprovalRequest, error) {
	return refund.RequestApproval(ctx, orders, id, RefundInput{Amount: 50, Reason: "Late delivery"})
}
```

Unless the user may [run the action directly](#letting-some-users-run-the-action-directly), submitting the action's modal requests approval and shows an "Approval requested" notification. Submitting it again replaces your earlier request for that record that hasn't run yet, so an earlier decision stops authorizing the action.

Use `RequestApprovalWithReadIdentifier()` to pass the current read identifier when the action requires one. The approved run checks the record against it, so a record that changed in the meantime needs another review, as does a different target or input.

For a `RecordHandler()` or a built-in action without input, pass the identifier immediately after the key: `remove.RequestApprovalWithReadIdentifier(ctx, orders, id, record.ReadIdentifier)`.

By default, requests belong to the panel and tenant they were made in. Direct calls outside a panel have their own scope.

Keep the panel ID, tenant, resource slug, action name and the requester's user table and ID stable across deployments. Changing any of them, or enabling or disabling `AppliedByReviewer()`, detaches open requests, which then need another review.

## Sharing approvals across panels

Use `SharedAcrossPanels()` on the same approval in both panels. For example, a customer can request a refund in `app` and a manager can decide it in `staff` without either person needing access to the other panel:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"

	"app/models"
)

type Order struct {
	ID         int64
	CustomerID int64
	ManagerID  int64
}

var review = actions.NewApproval().
	SharedAcrossPanels([]string{"app", "staff"}).
	AuthorizeRequestUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
		return auth.Allow(auth.User[models.User](ctx).ID == order.CustomerID)
	}).
	AuthorizeDecisionUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
		return auth.Allow(auth.User[models.User](ctx).ID == order.ManagerID)
	}).
	ReviewableInputs([]string{"amount"})
```

Register the same action on the same resource model and slug in both panels. You can show just the [timeline](#reviewing-requests-in-a-timeline) in `staff`. For a [standalone decision](#requesting-a-standalone-decision), use the same `Name()` in both panels.

Use the same set of panel IDs and configure `Login()` or `CanAccessPanel()` with the same user type in both panels. Both panels must have the same verified tenant, or neither may have a tenant. Panels outside the set stay separate.

Each panel checks its own record and field access. In another panel, even the requester needs permission to view or decide to see the request. Everyone who can see the request can see the participants and explanation, so keep private notes separate.

The requester revises, runs or retries the request in `app`. With [`AppliedByReviewer(true)`](#letting-the-reviewer-apply-changes), the manager applies the edit in `staff` using that panel's action and their own permissions.

Use `WithoutSharedPanels()` to stop sharing. Changing the set of panels detaches open requests.

## Showing inputs to reviewers

`Input()` returns the input the current user may see. Inputs that match a resource attribute follow the reviewer's read access. Other inputs stay hidden unless you list them with `ReviewableInputs()`:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"

	"app/models"
)

type Order struct {
	ID        int64
	SupportID int64
	ManagerID int64
}

var review = actions.NewApproval().
	AuthorizeRequestUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
		return auth.Allow(auth.User[models.User](ctx).ID == order.SupportID)
	}).
	AuthorizeDecisionUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
		return auth.Allow(auth.User[models.User](ctx).ID == order.ManagerID)
	}).
	ReviewableInputs([]string{"amount", "reason"})
```

The same field access applies to the requester and anyone else who can view the request.

## Reviewing requests in a timeline

[Recovery requests](../schemas/record-history#restoring-previous-values) appear only in the record history with recovery enabled. Reviewers need access to both the history and the request. When applying a recovery, they choose between saved and previous values instead of entering replacements.

Add `actions.ApprovalsForRecord()` to a [timeline](../schemas/timeline) whose [subject](../forms/subjects) is the record to show the approval requests for that record's actions:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func OrderApprovals[T any](orders *filament.Resource[T]) *schemas.Timeline {
	return schemas.NewTimeline().
		Sources([]filament.TimelineSource{actions.ApprovalsForRecord(orders)})
}
```

Reviewers approve, reject or request changes in the timeline, with an optional explanation. The requester confirms and runs an approved request there, and the timeline shows its outcome beside the decision.

The timeline calls a custom action's handler without the original page's `Before()` and `After()` hooks. Put checks that must run every time in the handler. Built-in actions such as `DeleteAction` still run their own hooks.

Nobody can decide their own request. A request from a [delegated task](../panels/agents#proposing-changes-for-review) shows that the assistant made it on the requester's behalf. Requests on selected records and requests for actions without a record don't appear in a record's timeline, so decide them in the [inbox](#deciding-requests-in-the-inbox). Standalone requests appear in neither, so [record their decisions](#recording-a-decision) in your own code. Inputs use the labels from the action's form.

## Deciding requests in the inbox

Add `actions.ApprovalsInbox()` to an [inbox](../schemas/inbox) to list the pending requests for the resource's actions:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func OrderRequests[T any](orders *filament.Resource[T]) *schemas.Inbox {
	return schemas.NewInbox().
		Sources(actions.ApprovalsInbox(orders))
}
```

Each request is assigned to the **Reviewers** group and appears in **Mine** for users who may decide it. They can approve, reject or request changes with an optional explanation, and **Open record** links to the record's view or edit page. Users who may only [view the request](#letting-others-view-requests) see it without decision buttons, and requesters don't see their own requests.

Approve and apply [reviewer-applied changes](#letting-the-reviewer-apply-changes) in the record's timeline. The inbox only offers to reject them or request changes, and **Open record** appears only when the resource has a view or edit page, so give reviewers a way to reach the timeline. Requests for a resource nested under a parent resource aren't listed.

To route requests to your own group, reassign the items the source returns. Set `mine` only for users who may decide the requests, or they'll see items in **Mine** that they can't act on:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

func refundRequests[T any](orders *filament.Resource[T]) func(*filament.Context) ([]*schemas.InboxItem, error) {
	requests := actions.ApprovalsInbox(orders)

	return func(ctx *filament.Context) ([]*schemas.InboxItem, error) {
		items, err := requests(ctx)
		if err != nil {
			return nil, err
		}
		for _, item := range items {
			item.AssignedToGroup("finance", "Finance", models.CurrentUser(ctx).IsAdmin)
		}

		return items, nil
	}
}
```

## Letting others view requests

By default, only the requester in the original panel and people who may decide see a request. Use `AuthorizeViewUsing()` to let others see it without granting permission to decide.

Use the same record type as the action, as in `allowAuditors[Order](review)`:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"

	"app/models"
)

func allowAuditors[T any](review *actions.Approval) *actions.Approval {
	return review.
		AuthorizeViewUsing(func(ctx context.Context, _ *T, _ actions.ApprovalTarget) error {
			return auth.Allow(auth.User[models.User](ctx).IsAdmin)
		})
}
```

Use `WithoutAuthorizeViewUsing()` to remove access for additional viewers.

## Letting the reviewer apply changes

Use `AppliedByReviewer(true)` on a single-record action to let a reviewer edit the requested values and run the handler as part of approving them. Give the action a fixed `Schema()` with one field named after each registered [resource attribute](../resources/attributes) you want people to change:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

type Product struct {
	ID          int64
	ManagerID   int64
	Name        string
	Description string
}

type Correction struct {
	Name        string `json:"name"`
	Description string `json:"description"`
}

func managesProduct(ctx context.Context, product *Product, _ actions.ApprovalTarget) error {
	return auth.Allow(auth.User[models.User](ctx).ID == product.ManagerID)
}

var correct = actions.NewAction("correct").
	Schema([]filament.Component{
		forms.NewTextInput("name").
			Required(true),
		forms.NewTextInput("description").
			Required(true),
	}).
	RequiresApproval(actions.NewApproval().
		AppliedByReviewer(true).
		AuthorizeRequestUsing(func(context.Context, *Product, actions.ApprovalTarget) error { return nil }).
		AuthorizeDecisionUsing(managesProduct).
		AuthorizeDirectRunUsing(managesProduct)).
	Handler(func(ctx context.Context, product *Product, input Correction) (*Product, error) {
		if err := auth.Allow(auth.User[models.User](ctx).ID == product.ManagerID); err != nil {
			return nil, err
		}
		product.Name, product.Description = input.Name, input.Description

		return product, model.Save(ctx, product)
	})

var products = filament.NewResource[Product]().
	Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("description")}).
	Actions(correct)
```

Here, [`AuthorizeDirectRunUsing()`](#letting-some-users-run-the-action-directly) lets managers use the same action to change their products directly without creating a request.

With `AppliedByReviewer(true)`, Filament also checks `AuthorizeRequestUsing()` with empty `target.Input` to decide whether to show the action to users who can't run it directly. It checks again with the changed values on submission.

Place the action and the [timeline](../schemas/timeline) in a schema whose [subject](../forms/subjects) is the product:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func productDetails[T any](products *filament.Resource[T], product *filament.Subject) (*schemas.Section, error) {
	correct, err := actions.Lookup(products, "correct")
	if err != nil {
		return nil, err
	}

	return schemas.NewSection("Product").
		Subject(product).
		Schema([]filament.Component{
			correct,
			schemas.NewTimeline().
				Sources([]filament.TimelineSource{actions.ApprovalsForRecord(products)}),
		}), nil
}
```

The form opens with the product's saved values. Submitting it for review requests only the changes, without updating the product.

Requesting and applying changes require read access to every resource attribute in the form. The timeline shows only changes the viewer may read.

The reviewer can reject the request, request changes or open the form to review and apply the changes. The form shows the requested values alongside the latest saved values for unchanged fields.

If someone edits the same field before or during review, Filament asks the reviewer to [resolve the conflict](../forms/persistence#resolving-concurrent-edits). You can't combine `AppliedByReviewer(true)` with `RequiresReadIdentifier(true)` or bulk actions.

**Approve and apply** runs the handler as the reviewer with the final form values. There's no separate `Approve()` or `RunWithApproval()` step.

The approval entry shows the fields the requester asked to change. Use [record history](../schemas/record-history) to see other fields the reviewer changed and who requested and applied the edit.

## Recording a decision

Load a request by its ID with `refund.FindApproval(orders, id)`, then use `Approve()`, `Reject()` or `RequestChanges()` as the reviewer. To record an explanation, use `ApproveWithExplanation()`, `RejectWithExplanation()` or `RequestChangesWithExplanation()`. A request takes one decision, and later ones fail with a 409 error.

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/actions"
)

func reviewRefund(ctx context.Context, request *actions.ApprovalRequest) error {
	return request.RequestChangesWithExplanation(ctx, "Check the delivery date first.")
}
```

`Decision()` returns an `actions.ApprovalDecision` whose `Status` is `actions.ApprovalPending`, `actions.ApprovalApproved`, `actions.ApprovalRejected` or `actions.ApprovalChangesRequested`. `Explanation` and `DecidedAt` hold the decision's details, and `Superseded` reports whether a later round replaced it:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/actions"
)

func isApproved(ctx context.Context, request *actions.ApprovalRequest) (bool, error) {
	decision, err := request.Decision(ctx)

	return decision.Status == actions.ApprovalApproved && !decision.Superseded, err
}
```

`RequesterID` and `ReviewerID` hold the stored user IDs as strings. `ReviewerID` is `nil` until someone decides. Only users who can view the request can read these details.

Pass the earlier request to `ReviseApproval()` to start another round for the same target, as in `refund.ReviseApproval(ctx, orders, id, input, previous)`. If the action requires a read identifier, use `refund.ReviseApprovalWithReadIdentifier(ctx, orders, id, input, identifier, previous)`.

Filament keeps the earlier decision, but it can no longer authorize the action. Only the original requester can revise a request, and only before it runs.

## Running an approved action

As the original requester, pass the approved request to `RunWithApproval()`, as in `refund.RunWithApproval(ctx, orders, id, input, approval)`. Without [`AuthorizeDirectRunUsing()`](#letting-some-users-run-the-action-directly), `Run()` refuses an action that requires approval with a 409 error.

Filament checks the approval, the request permission and record access again inside the write. Call `RunWithApproval()` outside a database transaction, because Filament reserves the approval before the write begins.

One approval covers one execution. A failed execution leaves the decision unchanged, so use `RequestApproval()` to try again.

For [retryable actions](overview#retrying-an-action-safely), use `refund.AttemptWithApproval(ctx, orders, id, input, requestID, approval)` and reuse the original request ID to recover the result. [API](../resources/api#running-an-approved-action) clients send the request's ID as `meta.approvalId`.

If two different request IDs compete for the same approval, only one can run. The other may have a `failure` receipt even if the approved action succeeded.

[Record history](../schemas/record-history) attributes the run's writes to the requester, with the source `approval` and the request ID as the group, unless you run it inside your own `history.NewChange()`. Outside a panel request, Filament looks for the requester through the panels the resource is registered on, and records no actor when none of them knows the user.

[Restoring previous values](../schemas/record-history#restoring-previous-values) uses the `recovery` source and the original history entry ID instead.

## Approving an action on selected records

Pass a [record selection](overview#running-an-action-on-selected-records) to `RequestBulkApproval()`. Once it's approved, rebuild the selection with the same keys and pass the request to `RunBulk()` after the input:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"

	"app/models"
)

type Order struct {
	ID        int64
	SupportID int64
	ManagerID int64
}

type RefundInput struct {
	Amount int64  `json:"amount"`
	Reason string `json:"reason"`
}

var refund = actions.NewAction("refund").
	RequiresApproval(actions.NewApproval().
		AuthorizeRequestUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
			return auth.Allow(auth.User[models.User](ctx).ID == order.SupportID)
		}).
		AuthorizeDecisionUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
			return auth.Allow(auth.User[models.User](ctx).ID == order.ManagerID)
		})).
	Handler(func(ctx context.Context, order *Order, input RefundInput) (*Order, error) {
		return order, nil
	})

var orders = filament.NewResource[Order]().
	Actions(refund)

func requestRefunds(ctx context.Context) (*actions.ApprovalRequest, error) {
	selection, err := orders.SelectRecords(ctx, []int64{1, 8})
	if err != nil {
		return nil, err
	}

	return refund.RequestBulkApproval(ctx, orders, selection, RefundInput{Amount: 50, Reason: "Late delivery"})
}

func runRefunds(ctx context.Context, approval *actions.ApprovalRequest) ([]filament.BulkActionResult, error) {
	selection, err := orders.SelectRecords(ctx, []int64{1, 8})
	if err != nil {
		return nil, err
	}

	return refund.RunBulk(ctx, orders, selection, RefundInput{Amount: 50, Reason: "Late delivery"}, approval)
}
```

The approval covers exactly the records selected when it was requested. Selecting more or fewer records needs another review. When you rebuild the selection, records that were deleted or that the requester can no longer view drop out, and records that changed get a new read identifier if the resource uses them. If the rebuilt selection doesn't match the approval, `RunBulk()` returns a 409 error before any record runs, so request approval again.

To revise a request for the same records, use `refund.ReviseBulkApproval(ctx, orders, selection, input, previous)`.

By default, a record that becomes unavailable during the run is `rejected` on its own. With a [whole-selection handler](overview#running-one-handler-for-the-whole-selection), any such rejection stops the entire selection and leaves the approval unused if the handler hasn't started.

## Requesting a standalone decision

Give `actions.NewApproval()` a unique `Name()` when there's no action to run. Use `Request()` to record the subject's key and the proposed input:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"

	"app/models"
)

var review = actions.NewApproval().
	Name("budget").
	AuthorizeRequestUsing(func(ctx context.Context, _ *struct{}, _ actions.ApprovalTarget) error {
		return auth.Allow(auth.User[models.User](ctx).IsAdmin)
	}).
	AuthorizeDecisionUsing(func(ctx context.Context, _ *struct{}, _ actions.ApprovalTarget) error {
		return auth.Allow(auth.User[models.User](ctx).IsAdmin)
	})

func requestBudget(ctx context.Context) (*actions.ApprovalRequest, error) {
	return review.Request(ctx, "spring", map[string]any{"amount": 500})
}
```

Without a record, the callbacks receive a `nil` record of any type, such as `*struct{}`. Keep the request `ID`. In a later request, the reviewer can use `review.Find(id).Approve(ctx)` with the same definition, and you can check the result with `Decision()`.

To revise the request, use `review.Revise(ctx, "spring", input, previous)`.
