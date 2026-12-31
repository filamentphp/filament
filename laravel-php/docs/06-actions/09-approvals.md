---
title: Approvals
---

## Requiring approval for an action

Use `requiresApproval()` on a [shared action](overview#sharing-an-action-across-interfaces) to require a decision before it runs. By default, the requester runs the approved action. You can also [let the reviewer apply changes](#letting-the-reviewer-apply-changes).

```php
use App\Actions\RefundOrder;
use App\Models\Order;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\Approval;

Action::make('refund')
    ->requiresApproval(
        Approval::make()
            ->authorizeRequestUsing(static fn (User $user, Order $record): bool => $user->can('requestRefund', $record))
            ->authorizeDecisionUsing(static fn (User $user, Order $record): bool => $user->can('approveRefund', $record)),
    )
    ->action(RefundOrder::class);
```

Without `authorizeRequestUsing()` and `authorizeDecisionUsing()`, nobody can request or decide. Both callbacks receive the `$user`, the `$record` (`null` for an action without a record), its `$key` and the proposed `$data`, and may return a boolean or an `Illuminate\Auth\Access\Response`.

Neither callback authorizes the action itself, so keep the handler's own authorization and validation checks. Approval doesn't replace [confirmation](overview#asking-for-confirmation).

The action needs a [handler class](overview#writing-the-handler), because an approved request runs outside the page that requested it. Built-in actions such as [`DeleteAction`](delete) and [actions without a record](overview#registering-an-action-without-a-record) accept `requiresApproval()` too.

Publish and run the migrations before requesting a review:

```bash
php artisan vendor:publish --tag=filament-actions-migrations
php artisan migrate
```

Run the migration on your default database connection. Approved runs also need the resource's model on that connection.

Use `requiresApproval(null)` to remove the requirement before registration.

## Letting some users run the action directly

By default, nobody can skip approval. Use `authorizeDirectRunUsing()` to let some users run the action without a request:

```php
use App\Actions\RefundOrder;
use App\Models\Order;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\Approval;

Action::make('refund')
    ->requiresApproval(
        Approval::make()
            ->authorizeRequestUsing(static fn (User $user, Order $record): bool => $user->can('requestRefund', $record))
            ->authorizeDecisionUsing(static fn (User $user, Order $record): bool => $user->can('approveRefund', $record))
            ->authorizeDirectRunUsing(static fn (User $user, Order $record): bool => $user->can('refundWithoutApproval', $record)),
    )
    ->action(RefundOrder::class);
```

For these users, submitting the action's modal runs it directly, and `run()` works without an approval. Filament checks this permission on every run, and always checks an approval you pass.

Base the permission on the `$user`, the `$record` and its `$key`. The callback's `$data` is always empty, so it can't check an input such as the refund amount.

Use `authorizeDirectRunUsing(null)` to require approval again for everyone.

## Requiring approval based on the submitted input

Use `requiredWhen()` to require review even for users who may run the action directly. For example, require approval for refunds of 10,000 cents or more:

```php
use App\Models\Order;
use App\Models\User;
use Filament\Actions\Approval;

Approval::make()
    ->authorizeRequestUsing(static fn (User $user, Order $record): bool => $user->can('requestRefund', $record))
    ->authorizeDecisionUsing(static fn (User $user, Order $record): bool => $user->can('approveRefund', $record))
    ->authorizeDirectRunUsing(static fn (User $user, Order $record): bool => $user->can('refundWithoutApproval', $record))
    ->requiredWhen(static fn (array $data): bool => $data['amount'] >= 10000);
```

Returning `false` never grants permission. The condition receives the validated form data or mapped API input, and may also request `$user`, `$record` and `$key`. When calling `run()`, `attempt()` or `runBulk()` yourself, pass validated, normalized data.

Keep the condition and API input mapper read-only. Filament checks the input again before writing and on retries, but not when displaying the action or looking up a result. Use `requiredWhen(null)` to remove the condition.

## Requesting approval

Pass the record key and the exact input the handler will receive to `requestApproval()`. Filament stores these values with the request, so don't include credentials or other secrets.

```php
use Filament\Actions\Action;
use Filament\Actions\ApprovalRequest;

function requestRefund(Action $action, int $id): ApprovalRequest
{
    return $action->requestApproval($id, ['amount' => 50, 'reason' => 'Late delivery']);
}
```

For an [action without a record](overview#registering-an-action-without-a-record), leave out the key, as in `$action->requestApproval(data: ['amount' => 500])`, and do the same when you run it.

Unless the user may [run the action directly](#letting-some-users-run-the-action-directly), submitting the action's modal requests approval and shows an "Approval requested" notification. Submitting it again replaces your earlier request for that record that hasn't run yet, so an earlier decision stops authorizing the action.

Pass the current `readIdentifier` when the action requires one. The approved run checks the record against it, so a record that changed in the meantime needs another review, as does a different target or input.

By default, requests belong to the panel and tenant they were made in. Direct calls outside a panel have their own scope.

Keep the panel ID, tenant, resource slug, action name, authentication guard and user model morph name stable across deployments. Changing any of them, or enabling or disabling `appliedByReviewer()`, detaches open requests, which then need another review.

## Sharing approvals across panels

Use `sharedAcrossPanels()` on the same approval in both panels. For example, a customer can request a refund in `app` and a manager can decide it in `staff` without either person needing access to the other panel:

```php
use App\Models\Order;
use App\Models\User;
use Filament\Actions\Approval;

Approval::make()
    ->sharedAcrossPanels(['app', 'staff'])
    ->authorizeRequestUsing(static fn (User $user, Order $record): bool => $user->can('requestRefund', $record))
    ->authorizeDecisionUsing(static fn (User $user, Order $record): bool => $user->can('approveRefund', $record))
    ->reviewableInputs(['amount']);
```

Register the same action on the same resource model and slug in both panels. You can show just the [timeline](#reviewing-requests-in-a-timeline) in `staff`. For a [standalone decision](#requesting-a-standalone-decision), use the same approval name.

Both panels must use the same set of panel IDs and the same authentication guard. They must have the same verified tenant or both have no tenant. Panels outside the set stay separate.

Each panel checks its own record and field access. In another panel, even the requester needs permission to view or decide to see the request. Everyone who can see the request can see the participants and explanation, so keep private notes separate.

The requester revises, runs or retries the request in `app`. With [`appliedByReviewer()`](#letting-the-reviewer-apply-changes), the manager applies the edit in `staff` using that panel's action and their own permissions.

Use `sharedAcrossPanels(null)` to stop sharing. Changing the set of panels detaches open requests.

## Showing inputs to reviewers

`getInput()` returns the input the current user may see. Inputs that match a resource attribute follow the reviewer's read access. Other inputs stay hidden unless you list them with `reviewableInputs()`:

```php
use App\Models\Order;
use App\Models\User;
use Filament\Actions\Approval;

Approval::make()
    ->authorizeRequestUsing(static fn (User $user, Order $record): bool => $user->can('requestRefund', $record))
    ->authorizeDecisionUsing(static fn (User $user, Order $record): bool => $user->can('approveRefund', $record))
    ->reviewableInputs(['amount', 'reason']);
```

The same field access applies to the requester and anyone else who can view the request.

## Reviewing requests in a timeline

[Recovery requests](../schemas/record-history#restoring-previous-values) appear only in the record history with recovery enabled. Reviewers need access to both the history and the request. When applying a recovery, they choose between saved and previous values instead of entering replacements.

Add `Approvals::forRecord()` to a [timeline](../schemas/timeline) whose [subject](../forms/subjects) is the record to show the approval requests for that record's actions:

```php
use App\Filament\Resources\Orders\OrderResource;
use Filament\Actions\Approvals;
use Filament\Schemas\Components\Timeline;

Timeline::make()
    ->sources([Approvals::forRecord(OrderResource::class)]);
```

Reviewers approve, reject or request changes in the timeline, with an optional explanation. The requester confirms and runs an approved request there, and the timeline shows its outcome beside the decision.

The timeline calls a custom action's handler without the original page's `before()` and `after()` hooks. Put checks that must run every time in the handler. Built-in actions such as `DeleteAction` still run their own hooks.

Nobody can decide their own request. A request from a [delegated task](../panels/agents#proposing-changes-for-review) shows that the assistant made it on the requester's behalf. Requests on selected records and requests for actions without a record don't appear in a record's timeline, so decide them in the [inbox](#deciding-requests-in-the-inbox). Standalone requests appear in neither, so [record their decisions](#recording-a-decision) in your own code. Inputs use the labels from the action's form.

## Deciding requests in the inbox

Add `Approvals::inbox()` to an [inbox](../schemas/inbox) to list the pending requests for the resource's actions:

```php
use App\Filament\Resources\Orders\OrderResource;
use Filament\Actions\Approvals;
use Filament\Schemas\Components\Inbox;

Inbox::make()
    ->sources([Approvals::inbox(OrderResource::class)]);
```

Each request is assigned to the **Reviewers** group and appears in **Mine** for users who may decide it. They can approve, reject or request changes with an optional explanation, and **Open record** links to the record's view or edit page. Users who may only [view the request](#letting-others-view-requests) see it without decision buttons, and requesters don't see their own requests.

Approve and apply [reviewer-applied changes](#letting-the-reviewer-apply-changes) in the record's timeline. The inbox only offers to reject them or request changes, and **Open record** appears only when the resource has a view or edit page, so give reviewers a way to reach the timeline. Requests for a resource nested under a parent resource aren't listed.

To route requests to your own group, reassign the items the source returns. Set `mine` only for users who may decide the requests, or they'll see items in **Mine** that they can't act on:

```php
use App\Filament\Resources\Orders\OrderResource;
use App\Models\User;
use Filament\Actions\Approvals;
use Filament\Context;
use Filament\Schemas\Components\InboxItem;
use Illuminate\Container\Attributes\CurrentUser;

$refunds = static function (Context $context, #[CurrentUser] User $user): iterable {
    foreach (Approvals::inbox(OrderResource::class)($context) as $item) {
        yield $item->assignedToGroup('finance', 'Finance', mine: $user->can('approveRefunds'));
    }
};
```

## Letting others view requests

By default, only the requester in the original panel and people who may decide see a request. Use `authorizeViewUsing()` to let others see it without granting permission to decide:

```php
use App\Models\Order;
use App\Models\User;
use Filament\Actions\Approval;

Approval::make()
    ->authorizeRequestUsing(static fn (User $user, Order $record): bool => $user->can('requestRefund', $record))
    ->authorizeDecisionUsing(static fn (User $user, Order $record): bool => $user->can('approveRefund', $record))
    ->authorizeViewUsing(static fn (User $user, Order $record): bool => $user->can('auditRefunds', $record));
```

Use `authorizeViewUsing(null)` to remove access for additional viewers.

## Letting the reviewer apply changes

Use `appliedByReviewer()` on a single-record action to let a reviewer edit the requested values and run the handler as part of approving them. Give the action a fixed `schema()` with one field for each resource attribute you want people to change. This example builds the fields from a [record attribute enum](../resources/attributes):

```php
namespace App\Filament\Resources\Products;

use App\Actions\CorrectProduct;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\Approval;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;

class ProductResource extends Resource
{
    public function getAttributes(): array
    {
        return [
            Attribute::make(ProductAttribute::Price->value),
            Attribute::make(ProductAttribute::Stock->value),
        ];
    }

    public function getActions(): array
    {
        return [
            Action::make('correct')
                ->schema([
                    TextInput::fromAttribute(ProductAttribute::Price)
                        ->required()
                        ->prefix('£'),
                    TextInput::fromAttribute(ProductAttribute::Stock)
                        ->required(),
                ])
                ->requiresApproval(
                    Approval::make()
                        ->appliedByReviewer()
                        ->authorizeRequestUsing(static fn (User $user, Product $record): bool => $user->can('requestCorrection', $record))
                        ->authorizeDecisionUsing(static fn (User $user, Product $record): bool => $user->can('reviewCorrection', $record))
                        ->authorizeDirectRunUsing(static fn (User $user, Product $record): bool => $user->can('update', $record)),
                )
                ->action(CorrectProduct::class),
        ];
    }
}
```

Here, [`authorizeDirectRunUsing()`](#letting-some-users-run-the-action-directly) lets users with the `update` permission use the same action to change a product directly, without creating a request.

With `appliedByReviewer()`, Filament also checks `authorizeRequestUsing()` with empty `$data` to decide whether to show the action to users who can't run it directly. It checks again with the changed values on submission.

Place the action and the [timeline](../schemas/timeline) in a schema whose [subject](../forms/subjects) is the product:

```php
use Filament\Actions\Approvals;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Timeline;

function productDetails(Resource $products): Section
{
    return Section::make('Product')
        ->schema([
            $products->getAction('correct'),
            Timeline::make()
                ->sources([Approvals::forRecord($products)]),
        ]);
}
```

The form opens with the product's saved values. Submitting it for review requests only the changes, without updating the product.

Requesting and applying changes require read access to every resource attribute in the form. The timeline shows only changes the viewer may read.

The reviewer can reject the request, request changes or open the form to review and apply the changes. The form shows the requested values alongside the latest saved values for unchanged fields.

If someone else edits the same field before or during review, Filament asks the reviewer to [resolve the conflict](../forms/persistence#resolving-concurrent-edits). You can't combine `appliedByReviewer()` with `requiresReadIdentifier()`.

**Approve and apply** runs the handler as the reviewer with the final form values. There's no separate `approve()` or `run()` step.

The approval entry shows the fields the requester asked to change. Use [record history](../schemas/record-history) to see other fields the reviewer changed and who requested and applied the edit.

## Recording a decision

Load a request by its ID with `findApproval()`, then use `approve()`, `reject()` or `requestChanges()` as the reviewer. Each method accepts an optional explanation. A request takes one decision, and later ones fail with a 409 HTTP exception.

```php
use Filament\Actions\Action;

function reviewRefund(Action $action, string $id): void
{
    $action->findApproval($id)->requestChanges('Check the delivery date first.');
}
```

`getStatus()` returns `pending`, `approved`, `rejected` or `changesRequested`. `getExplanation()` and `getDecidedAt()` return the decision's details, and `isSuperseded()` reports whether a later round replaced it.

`getRequesterId()` and `getReviewerId()` return the stored user IDs as strings. `getReviewerId()` returns `null` until someone decides. Only users who can view the request can read these details.

Pass the earlier request as `previous` to start another round for the same target. Filament keeps the earlier decision, but it can no longer authorize the action. Only the original requester can revise a request, and only before it runs:

```php
use Filament\Actions\Action;
use Filament\Actions\ApprovalRequest;

function reviseRefund(Action $action, int $id, ApprovalRequest $previous): ApprovalRequest
{
    return $action->requestApproval($id, ['amount' => 40, 'reason' => 'Late delivery'], previous: $previous);
}
```

## Running an approved action

As the original requester, pass the approved request to `run()`. Without one, `run()` throws a 409 HTTP exception unless [`authorizeDirectRunUsing()`](#letting-some-users-run-the-action-directly) allows you to run the action directly:

```php
use Filament\Actions\Action;
use Filament\Actions\ApprovalRequest;

function refundOrder(Action $action, int $id, ApprovalRequest $approval): void
{
    $action->run($id, ['amount' => 40, 'reason' => 'Late delivery'], approval: $approval);
}
```

Filament checks the approval, the request permission and record access again inside the write. Start the run outside a database transaction, because Filament reserves the approval before the write begins.

If the handler stops or reports a failure, partial success or unknown outcome, `run()` throws an exception instead of returning the handler's result. Reporting an outcome doesn't roll back the handler's writes.

One approval covers one execution. A failed execution leaves the decision unchanged, so request approval again without `previous` to try again.

For [retryable actions](overview#retrying-an-action-safely), pass `approval` to `attempt()` and reuse the original request ID to recover the result. [API](../resources/api#running-an-approved-action) clients send the request's ID as `meta.approvalId`.

If two different request IDs compete for the same approval, only one can run. The other may have a `failure` receipt even if the approved action succeeded.

[Record history](../schemas/record-history) attributes the run's writes to the requester, with the source `approval` and the request ID as the group, unless you run it inside your own `Change`.

[Restoring previous values](../schemas/record-history#restoring-previous-values) uses the `recovery` source and the original history entry ID instead.

## Approving an action on selected records

Pass a [record selection](overview#running-an-action-on-selected-records) to `requestApproval()`. Once it's approved, rebuild the selection with the same keys and pass the request to `runBulk()`:

```php
use Filament\Actions\ApprovalRequest;
use Filament\Resources\Resource;

function requestRefunds(Resource $orders): ApprovalRequest
{
    return $orders->getAction('refund')->requestApproval($orders->selectRecords([1, 8]), ['amount' => 50, 'reason' => 'Late delivery']);
}

function runRefunds(Resource $orders, ApprovalRequest $approval): void
{
    $orders->getAction('refund')->runBulk($orders->selectRecords([1, 8]), ['amount' => 50, 'reason' => 'Late delivery'], approval: $approval);
}
```

The approval covers exactly the records selected when it was requested. Selecting more or fewer records needs another review. When you rebuild the selection, records that were deleted or that the requester can no longer view drop out, and records that changed get a new read identifier if the resource uses them. If the rebuilt selection doesn't match the approval, `runBulk()` throws a 409 HTTP exception before any record runs, so request approval again.

By default, a record that becomes unavailable during the run is `rejected` on its own. With a [whole-selection handler](overview#running-one-handler-for-the-whole-selection), any such rejection stops the entire selection and leaves the approval unused if the handler hasn't started.

## Requesting a standalone decision

Give `Approval::make()` a unique name when there's no action to run. An action's approval uses the action's name, so don't name it. Use `request()` to record the subject and the proposed input:

```php
use App\Models\User;
use Filament\Actions\Approval;

$review = Approval::make('budget')
    ->authorizeRequestUsing(static fn (User $user): bool => $user->can('requestBudget'))
    ->authorizeDecisionUsing(static fn (User $user): bool => $user->can('reviewBudget'));

$request = $review->request('spring', ['amount' => 500]);
```

Keep the request ID. In a later request, the reviewer can use `$review->find($id)->approve()` with the same definition, and you can check the result with `getStatus()`.
