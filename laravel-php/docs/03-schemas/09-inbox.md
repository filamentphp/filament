---
title: Inbox
---

## Introduction

An `Inbox` shows outstanding work on a [page](../panels/pages) or dashboard. **Mine** includes work assigned to you and your groups. You can also filter by person or group, see unassigned items or view all the work you have access to.

## Defining sources

Pass one callback per source to `sources()`. For example, to show projects that need a follow-up call, return an `InboxItem` for each open call:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Context;
use Filament\Page;
use Filament\Schemas\Components\Inbox;
use Filament\Schemas\Components\InboxItem;
use Illuminate\Container\Attributes\CurrentUser;

$calls = static function (Context $context, #[CurrentUser] User $user): iterable {
    $projects = $context->newQuery(Project::class)
        ->where('needs_call', true)
        ->get();

    foreach ($projects as $project) {
        if ($user->cannot('view', $project)) {
            continue;
        }

        yield InboxItem::make("call-{$project->getKey()}")
            ->title("Follow up on {$project->name}")
            ->assignedToGroup('sales', 'Sales', mine: $user->can('handleSalesCalls'));
    }
};

Page::make('inbox')
    ->content([
        Inbox::make()
            ->sources([$calls]),
    ]);
```

On a [tenant panel](../panels/tenancy), register `Project` as a tenant-scoped model and only return work the current user may see. Filament sends every returned item to the browser so it can filter and count them.

Use a stable, non-blank key without dots, unique across sources. To show the same work on a dashboard, pass `$calls` to another inbox there. Give each inbox on the same page a distinct `key()`.

## Assigning work

Use `assignedTo()` for a person or `assignedToGroup()` for a group. Pass the assignee's ID, display name and whether the item belongs in **Mine** for this user. Omit both methods for unassigned work.

```php
use App\Models\User;
use Filament\Schemas\Components\InboxItem;

$call = static fn (User $assignee, User $viewer): InboxItem => InboxItem::make('call-42')
    ->title('Call Acme')
    ->assignedTo((string) $assignee->getAuthIdentifier(), $assignee->name, mine: $viewer->is($assignee));
```

Assignment grants no access. Calculate group membership each time the source runs.

## Acting on an item

Use [actions](../actions/overview) to open, assign, reassign, complete or withdraw an item. Filament runs the sources again before dispatching an action. Check access on the destination route too.

```php
use App\Models\Project;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Context;
use Filament\Schemas\Components\InboxItem;
use Illuminate\Container\Attributes\CurrentUser;

$callActions = static fn (InboxItem $item, Project $project): InboxItem => $item
    ->actions([
        Action::make('open')
            ->url(route('projects.show', $project)),
        Action::make('complete')
            ->authorize(static fn (#[CurrentUser] User $user): bool => $user->can('completeCall', $project))
            ->action(static function (Context $context) use ($project): void {
                $changed = $context->newQuery(Project::class)
                    ->whereKey($project)
                    ->where('needs_call', true)
                    ->update(['needs_call' => false]);

                abort_unless($changed === 1, 409);
            })
            ->successRedirectUrl(url()->current()),
    ]);
```

Update the shared record once and redirect to refresh the inbox. When anyone opens the inbox again, the source omits the completed call. Reading a notification leaves the call open.

## Listing review requests and agent tasks

Add [`Approvals::inbox()`](../actions/approvals#deciding-requests-in-the-inbox) for each resource whose approval requests you want to list, and [`Tasks::inbox()`](../panels/agents#adding-tasks-to-the-inbox) for delegated tasks waiting for an answer. Pass them alongside your own sources:

```php
use App\Filament\Resources\Orders\OrderResource;
use Filament\Actions\Approvals;
use Filament\Agents\Tasks;
use Filament\Schemas\Components\Inbox;

Inbox::make()
    ->sources([
        Approvals::inbox(OrderResource::class),
        Tasks::inbox(),
    ]);
```

Users decide requests and answer tasks from the inbox with the same permission checks as in the timeline and the assistant.
