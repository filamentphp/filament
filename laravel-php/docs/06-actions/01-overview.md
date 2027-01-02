---
title: Overview
---

## Adding actions to a schema

You may add an action to a schema to open a URL, run a server method or display a [modal](modals). Give each action a unique name within its container:

```php
use Filament\Actions\Action;

Action::make('viewProjects')
    ->link()
    ->url('/admin/projects');
```

Filament uses the name to generate a label, such as “View projects” for `viewProjects`. You may customize it using `label()`.

## Choosing a trigger style

Actions appear as buttons by default. You may use `button()`, `link()`, `iconButton()` or `badge()` to choose a different style.

Actions in field and entry content slots and hints default to small links. The same applies to section slots before and after the label and above and below the content. Action groups in these slots default to small icon buttons. A trigger you choose in these slots, such as `button()`, stays small unless you set its size.

To customize the trigger, pass a `Button`, `Link`, `IconButton` or `Badge` to `trigger()`. You may also pass a callback to customize the current trigger:

```php
use Filament\Actions\Action;
use Filament\Heroicon;
use Filament\Schemas\Components\IconButton;
use Filament\Schemas\Components\Trigger;
use Filament\Size;

Action::make('delete')
    ->icon(Heroicon::Trash)
    ->color('danger')
    ->trigger(IconButton::make()
        ->size(Size::Small)
        ->tooltip('Delete this post'));

Action::make('archive')
    ->link()
    ->trigger(static fn (Trigger $trigger): Trigger => $trigger->tooltip('Archive this post'));
```

An explicit trigger or shortcut overrides the default set by `defaultTrigger()`, and uses the default's size unless it sets its own. Passing a new trigger replaces any earlier callbacks.

In a [dropdown](grouping-actions), the callback always receives a `DropdownItem`. Use `Trigger` for a callback that accepts any trigger.

### Setting an icon

Use `icon()` to display an [icon](../../../ui/docs/icons) beside the label, such as `Heroicon::Trash`. An icon button requires an icon and uses the label as its accessible name.

### Setting a color

Use `color()` on the action to set the color of its trigger and the default modal submit button. You may use a semantic color like `'danger'`, a palette like `Color::Indigo` or a [custom color](../../../ui/docs/colors#defining-stylesheet-values-and-surfaces).

Use `color(null)` to restore the default.

### Registering keybindings

Use `keyBindings(['alt+h'])` on the action to assign a keyboard shortcut. Avoid shortcuts used by browsers and assistive technology.

### Opening a URL

Use `openUrlInNewTab()` with `url()` to open a new tab. To send a POST request to a URL on the same origin, use `postToUrl()`.

Use trusted URLs and authorize the destination route. Include a `csrf-token` meta tag in your root view for Laravel's CSRF check.

<DynamicSetting language="php" methods="label() icon() color() url() hidden() disabled()" expressions="browser" />

## Refreshing a form

Use `refreshForm()` inside an edit form with [conflict protection](../forms/persistence#resolving-concurrent-edits) to load the latest values without submitting the form. Filament keeps the user's unsaved edits.

```php
use Filament\Actions\Action;

Action::make('refresh')
    ->refreshForm();
```

Without a key, Filament uses the enclosing form or the [primary modal form](modals#editing-an-isolated-draft-in-a-modal) selected with `applyUsing()`. Otherwise, pass the form's full key on the current page or modal, including any layout prefix:

```php
use Filament\Actions\Action;

Action::make('refreshContact')
    ->refreshForm('details.editor', only: ['email', 'phone']);
```

`only` selects state paths relative to the form, including their descendants. Omit it to refresh all untouched fields or pass `only: []` to refresh none.

The selection applies to editable fields. Filament still restores disabled and server-hidden fields from trusted values.

### Refreshing after a server action

Combine `refreshForm()` with a [server action](#running-a-server-action) to refresh only after the handler succeeds. This action normalizes the saved project name without replacing a name you've edited in the draft:

```php
use App\Models\Project;
use Filament\Actions\Action;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

Action::make('normalizeName')
    ->action(static function (Project $subject): void {
        Gate::authorize('update', $subject);

        $subject->name = Str::squish($subject->name);
        $subject->saveOrFail();
    })
    ->refreshForm(only: ['name']);
```

If the refresh fails, **Try again** retries only the refresh, not the action. You can't combine `refreshForm()` with `submit()`, `close()` or `url()`.

## Running a server action

Use `action()` with a closure to update a draft without submitting the surrounding form. For example, place this action inside a form with a `title` field:

```php
use Filament\Forms\Set;
use Filament\Actions\Action;

Action::make('reset-title')
    ->action(static function (Set $set): void {
        $set('title', 'Untitled');
    });
```

Filament runs pending field hooks before a writing action. Use `Method::make()` for a read-only operation instead.

`action()`, `url()`, `submit()` and `close()` replace one another. Use `action(null)` to clear the operation and any form refresh.

### Reading a field's value from an action

When you place an action in a [field slot](../forms/overview#adding-extra-content-to-a-field), request `$state` to read the field's current value. This also works for hint, prefix and suffix actions, including actions inside a group:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;

TextInput::make('email')
    ->belowContent(
        Action::make('useForBilling')
            ->action(static function (string $state, Set $set): void {
                $set('billing_email', $state);
            }),
    );
```

In the handler, `$component` is the action. If the action opens a form, `$data` contains the validated modal input and `$state` still comes from the field that owns the slot.

### Passing arguments

Use `arguments()` to set default arguments. Read them using `$arguments`.

The browser can change or omit any argument. Validate them separately from form data and check access to each requested record.

<DynamicSetting language="php" methods="arguments()" expressions="none" />

### Sending notifications and redirecting

Use `successNotificationTitle()` or `failureNotificationTitle()` to display a notification after the action runs. To add a body or change its appearance, [pass a notification](../notifications/overview#customizing-action-feedback).

To redirect with or without a notification, pass a trusted URL to `successRedirectUrl()` or `failureRedirectUrl()`. Validation errors leave the form open for corrections.

<DynamicSetting language="php" methods="successNotificationTitle() failureNotificationTitle() successRedirectUrl() failureRedirectUrl()" expressions="browser" />

### Authorizing and controlling execution

Use `requiresEnabledOwner()` to make all server methods, including opening a modal, return `404` when the action or a component around it is disabled. This also applies to read-only methods.

Use `authorize()` to hide an action and prevent unauthorized requests. You may pass a Laravel Gate ability, a boolean or a callback returning a boolean or authorization response. Hiding a trigger alone doesn't authorize the operation.

```php
use Filament\Actions\Action;
use Illuminate\Http\Request;

Action::make('clearDraft')
    ->authorize('clear-draft')
    ->rateLimit(5)
    ->before(static function (Action $action, Request $request): void {
        if (! $request->session()->has('draft')) {
            $action->cancel();
        }
    })
    ->action(static function (Request $request): void {
        $request->session()->forget('draft');
    })
    ->successNotificationTitle('Draft cleared');
```

### Rate limiting actions

Use `rateLimit(5, decaySeconds: 60)` to allow five executions per minute for each action and user, or IP address for guests. Repeater items share the same limit.

### Running code before or after an action

`before()` runs after validation and rate limiting. Use `after()` to extend an action without replacing its handler. It runs whenever the handler returns normally, even if it reports a failure. Both hooks require a server handler.

Call `$action->halt()` to stop the action and keep the modal open, or `$action->cancel()` to dismiss it. Neither applies changes to the draft.

### Reporting the outcome of an action

Return normally for success. Use `$action->failure()` when nothing completed, `$action->partialSuccess()` when some work completed and the rest failed, or `$action->unknown()` when you can't confirm part or all of the work.

Pass the message you want the user to see. For example, bind `PlaceOrder` to an implementation that saves the order before sending the receipt. Both actions receive the same `OrderResult`, but choose different messages for the customer and the support agent:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;

enum OrderResult
{
    case NotSaved;
    case ReceiptSent;
    case ReceiptNotSent;
    case DeliveryUnknown;
}

interface PlaceOrder
{
    public function __invoke(string $recipient): OrderResult;
}

Action::make('checkout')
    ->schema([
        TextInput::make('email')
            ->required(),
    ])
    ->action(static function (Action $action, array $data, PlaceOrder $placeOrder): void {
        match ($placeOrder($data['email'])) {
            OrderResult::NotSaved => $action->failure('Order not saved.'),
            OrderResult::ReceiptSent => $action->success(),
            OrderResult::ReceiptNotSent => $action->partialSuccess('Order saved. Receipt not sent.'),
            OrderResult::DeliveryUnknown => $action->unknown('Order saved. Receipt delivery unknown.'),
        };
    });

Action::make('placeForCustomer')
    ->schema([
        TextInput::make('customer_email')
            ->required(),
    ])
    ->action(static function (Action $action, array $data, PlaceOrder $placeOrder): void {
        match ($placeOrder($data['customer_email'])) {
            OrderResult::NotSaved => $action->failure('No order was created for this customer.'),
            OrderResult::ReceiptSent => $action->success(),
            OrderResult::ReceiptNotSent => $action->partialSuccess('Order saved. Contact the customer about their receipt.'),
            OrderResult::DeliveryUnknown => $action->unknown('Order saved. Check the delivery log before contacting the customer.'),
        };
    });
```

Reporting an outcome doesn't stop the action or roll back its transaction. Filament uses the last outcome reported across `before()`, the handler and `after()`. Call `$action->success()` to clear an earlier report.

If a callback throws an exception, Filament handles the exception instead. Otherwise, a final failure, partial success or unknown outcome shows the message in a [notification](../notifications/overview) and skips draft changes, configured notifications, redirects and action replacements.

If an outer transaction is still open, Filament replaces partial or uncertain feedback with a warning that the transaction hasn't committed yet.

After a direct writing action succeeds, Filament reports an unknown outcome if a form hook or an after-commit callback fails, or if Filament can't build the response.

Users can correct a failure. After partial success, an unknown outcome or a lost response to a write, Filament blocks the action until the page reloads.

When the database rejects a write by a built-in action, such as create, edit or attach, Filament reports the exception with Laravel's `report()` and shows the action's failure message. In debug mode, the request fails instead, so you see the exception. A data or constraint error in the action's own write, without `using()`, still shows the message, and a bulk action still marks the record as failed.

### Associating errors with inputs

Throw a `ValidationException` to let the user correct the action's modal form or, for a direct writing action, the surrounding form. In the action, map an application error to one or more field state paths:

```php
use Filament\Actions\Action;
use Illuminate\Validation\ValidationException;

Action::make('checkDelivery')
    ->validateParentForm()
    ->action(static function (array $parentData): void {
        if ($parentData['starts_at'] >= $parentData['ends_at']) {
            throw ValidationException::withMessages([
                'starts_at' => 'Check the delivery window.',
                'ends_at' => 'Check the delivery window.',
            ]);
        }
    });
```

To mark a group, use the section's key relative to the form, such as `'delivery'` for `Section::make('Delivery')->key('delivery')`. Choose a key that isn't a field state path.

For a message in the form summary alone, use a key such as `'order'` that doesn't match any field or group. Filament shows the first message for each field and lists each distinct message once in the summary.

For a repeater, use the draft item key in a direct action (`'items.abc.email'`) and the submitted index in a modal form (`'items.0.email'`).

### Using a database transaction

Use `databaseTransaction()` to wrap the handler and both hooks in a transaction. Exceptions, halting and cancelling roll back by default. Pass `shouldRollBackDatabaseTransaction: false` to `halt()` or `cancel()` to commit instead.

The transaction doesn't cover parent field hooks, a modal form's own persistence or external effects like sending email.

<DynamicSetting language="php" methods="authorize() rateLimit() databaseTransaction()" expressions="none" />

### Validating the parent form

Use `validateParentForm()` on a writing action to validate the surrounding form without saving it. Filament validates before opening a modal and again when the action runs.

Read the validated, transformed values using `array $parentData`. For nested actions, `$context->getAncestorDrafts()` returns **unvalidated drafts** of earlier owners, outermost first.

## Asking for confirmation

Use `requiresConfirmation()` to ask for confirmation before running an action:

```php
use Filament\Actions\Action;

Action::make('leaveEditor')
    ->url('/admin/projects')
    ->requiresConfirmation();
```

You may pass a condition to skip a simple confirmation. A modal with content or a form still opens. See [customizing a modal](modals#customizing-a-modal) to change the heading or buttons.

To require someone else's decision before an action runs, see [approvals](approvals). Approval never replaces confirmation.

## Collecting input before running an action

Use `schema()` on a writing action to collect input in a modal. Filament creates the form and passes the validated data to the handler.

For example, use `fillForm()` to copy the current title from the surrounding form when the modal opens:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Filament\Actions\Action;

Action::make('editTitle')
    ->fillForm(['title' => Expression::state('title')])
    ->schema([
        TextInput::make('title')
            ->required()
            ->maxLength(80),
    ])
    ->action(static function (array $data, Set $set): void {
        $set('title', $data['title']);
    });
```

`Get` and `Set` read and write the surrounding draft. To [preview fields](../infolists/overview#showing-entries-alongside-fields) in the editor, pass a schema with `fromState()` to `schema()`.

### Comparing choices in a modal

Use [radio cards](../forms/radio#displaying-options-as-cards) to compare two options. This action changes only the project's visibility in the surrounding draft. Canceling leaves the draft untouched.

```php
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Set;
use Filament\Schemas\Components\Modal;

Action::make('chooseVisibility')
    ->modal(Modal::make()->submitActionLabel('Apply'))
    ->schema([
        Radio::make('visibility')
            ->options(['team' => 'Team', 'company' => 'Company'])
            ->descriptions([
                'team' => 'Only project members can read the brief.',
                'company' => 'Everyone in your company can read the brief.',
            ])
            ->cards()
            ->required(),
    ])
    ->action(static function (array $data, Set $set): void {
        $set('visibility', $data['visibility']);
    });
```

### Filling the form on the server

Pass a callback to `fillForm()` to supply trusted initial values. Filament applies the form's normal fill transformations:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Actions\Action;

Action::make('suggestTitle')
    ->fillForm(static fn (): array => ['title' => 'Annual report ' . now()->year])
    ->schema(static fn (Get $get): array => [
        TextInput::make('title')
            ->label($get('type') === 'report' ? 'Report title' : 'Title')
            ->required(),
    ])
    ->action(static function (array $data, Set $set): void {
        $set('title', $data['title']);
    });
```

Keep the callback read-only since it may run again on later requests. Authorize access before loading records.

Don't return opening arguments or values from the surrounding draft in this callback. Use [a state expression](#collecting-input-before-running-an-action) to copy a draft value or [`fillFormFromArgument()`](#filling-a-form-from-an-argument) for browser input.

If the handler adds repeater items, check the parent's item limit **before writing to the database**. Filament checks the limit after the transaction ends, so retrying a rejected edit could repeat the write.

Without an operation, `schema()` displays [read-only content](modals#showing-read-only-content). For multiple forms or persistence, [define the forms on the modal](modals#editing-an-isolated-draft-in-a-modal) instead of combining the two schemas.

### Filling a form from an argument

Use `fillFormFromArgument()` when the browser supplies an object of initial values, such as a [custom block's settings](../forms/rich-editor#using-custom-blocks). It requires an action with its own `schema()` and a writing handler. You can't use it on create, edit or view record forms.

Pass the argument name, not its value:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;

Action::make('editBanner')
    ->fillFormFromArgument('config')
    ->schema([
        TextInput::make('heading')->required(),
    ])
    ->action(static fn (array $data): array => $data);
```

Filament treats the values as edits, including nested repeater rows. Server-hidden and disabled fields keep their server values. The form validates the edits on submit.

`fillFormFromArgument()` and `fillForm()` replace each other. Pass `null` to clear the prefill.

## Sharing an action across interfaces

To reuse a project rename in a modal and an import, return the action from `getActions()` on your [resource](../resources/overview) and pass an invokable class to `action()`. For a button that only opens a dialog, keep the action in the page schema.

```php
namespace App\Filament\Resources\Projects;

use App\Actions\RenameProject;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;

class ProjectResource extends Resource
{
    public function getActions(): array
    {
        return [
            Action::make('rename')
                ->schema([
                    TextInput::make('name')
                        ->required()
                        ->maxLength(80),
                ])
                ->action(RenameProject::class),
        ];
    }
}
```

Register `ProjectResource::class` on the panel and use `$panel->getResource('projects')` to retrieve it. You may also use `ProjectResource::make()` directly.

On a resource instance, pass the same list to `actions()`. Each call replaces the instance definitions and invalidates earlier copies. To include those definitions in an override, spread `...parent::getActions()` into the list.

Filament resolves the definitions when you register the resource on a panel or first call `getAction()`. Use unique, nonblank keys and keep request-dependent logic in callbacks.

### Writing the handler

Authorize the write and enforce application rules in `__invoke()`. List filters, `viewAny()`, `view()` and readable attributes apply to reads, and the button's `authorize()` only applies to that interface.

```php
namespace App\Actions;

use App\Models\Project;
use App\Models\User;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RenameProject
{
    public function __invoke(Project $project, array $data, User $user, Factory $validator): Project
    {
        Gate::forUser($user)->authorize('update', $project);

        $data = $validator->make($data, [
            'name' => ['required', 'string', 'max:80'],
        ])->validate();

        $name = trim($data['name']);

        if (strtolower($name) === 'admin') {
            throw ValidationException::withMessages(['name' => 'Choose another name.']);
        }

        $project->name = $name;

        if (! $project->saveOrFail()) {
            throw ValidationException::withMessages(['name' => 'The project could not be renamed.']);
        }

        return $project;
    }
}
```

Request only the arguments you need in `__invoke()`, in any order. Filament injects the authenticated `$user`, the submitted `$data` and a fresh `$record` from the [resource query](../resources/overview#restricting-records). Laravel's container resolves the handler and its services.

You may type-hint the resource model as `Project $project`. If the user and record share a type, name the parameters `$user` and `$record` to distinguish them.

If middleware sets a custom user resolver on the request, use `$user` for the request's caller. Laravel's `#[CurrentUser]` attribute on another parameter reads from the guard.

### Placing a shared action in a schema

Use `getAction()` to customize a copy. The action takes the record key from the saved [subject](../forms/subjects) and its input from the validated modal form:

```php
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Modal;

function renameLink(Resource $projects, Project $project): Action
{
    return $projects->getAction('rename')
        ->subject($project)
        ->link()
        ->modal(Modal::make()->heading('Rename project'));
}
```

Omit `subject()` when the enclosing schema already supplies the project. Give sibling copies different keys using `key()`.

You may replace `schema()` on the copy. For this rename, keep the `name` field.

If the handler needs no input, use `schema(null)` and `fillForm(null)` to clear an inherited form and its prefill. Without a schema, the handler receives an empty array, never the browser arguments.

The `after()` hook receives the handler's `$result` to [report an outcome](#reporting-the-outcome-of-an-action), but Filament doesn't send the returned model to the browser.

### Running an action without a page

Call `run()` with the record key and your mapped input. For example, after validating an import row:

```php
use App\Models\Project;
use Filament\Resources\Resource;

function renameFromRow(Resource $projects, int $id, array $row): Project
{
    return $projects->getAction('rename')->run($id, [
        'name' => $row['display_name'],
    ]);
}
```

`run()` returns the handler's result without running the modal schema, UI hooks, rate limit or UI transaction. To [expose a record action over HTTP](../resources/api#exposing-a-record-action), call `api()` on both the resource and the action.

For an action with `requiresReadIdentifier()`, the button sends the [read identifier](../resources/api#rejecting-stale-records) from its saved subject. When calling the action yourself, pass the identifier from the original read as `run($id, $data, readIdentifier: $record->readIdentifier)`. Catch `Filament\Actions\StaleRecord` to ask the caller to review the updated record. This check rejects stale actions without merging drafts like `protectAgainstConflicts()`.

Direct calls don't run panel middleware or check [`canAccessPanel()`](../panels/authentication). In a job, supply the authenticated user and verified organization scope. Enforce permissions that apply to every caller in the handler.

For ordinary model edits, use [model persistence](../forms/persistence) instead.

### Running an action on selected records

Use `selectRecords()` to choose records by key across pages. To select every matching record except a few, pass the excluded keys to `selectAllRecords()` instead. Both methods accept the same list name and filters as [resource pagination](../resources/overview).

For this example, register an `archive` record action on the resource and configure a `status` filter on its list.

```php
use Filament\Resources\Resource;

function archiveProjects(Resource $projects): array
{
    $filters = ['status' => 'open'];
    $selection = $projects->selectRecords([1, 8], filters: $filters);

    return $projects->getAction('archive')->runBulk($selection);
}
```

To archive all open projects except 3 and 5, use `$projects->selectAllRecords(filters: $filters, except: [3, 5])` instead.

The selection holds the permitted keys in memory for the current caller, panel, tenant and resource instance. It doesn't persist across requests. Never rebuild it on refresh, since that could include new matches.

If your interface applies new filters, clear the selection. Pass the current filters as `filters:` to `runBulk()` to reject a mismatch before writing.

Filament rechecks the list, record access and any required read identifier before calling your handler for each key. Enforce the permission to archive in the handler. Pass shared input as the second argument to `runBulk()`.

#### Continuing after a failure

Each record runs in its own transaction in string key order. Call `runBulk()` outside a transaction. By default, processing continues after a rejection and stops on a failure or uncertain outcome. To continue after a known failure too:

```php
use Filament\Actions\Action;
use Filament\Resources\RecordSelection;

function archiveRemaining(Action $archive, RecordSelection $selection): array
{
    return $archive->runBulk(
        $selection,
        continueUsing: static fn (array $result): bool => $result['status'] !== 'unknown',
    );
}
```

Each result contains a string `key` and a `status`:

| Status | Meaning |
| --- | --- |
| `completed` | The handler returned normally and the transaction committed. |
| `rejected` | The record left the scope or failed an access, validation or freshness check. |
| `failed` | The handler threw `Filament\Actions\ActionFailed` to signal a known failure and the transaction rolled back. |
| `unknown` | Filament couldn't confirm the outcome, for example after losing a response from another service. |
| `unattempted` | Processing stopped before reaching this record. |

Outside `runBulk()`, an uncaught `ActionFailed` causes a server error on a page or in the API. Use `$action->failure()` for page feedback without rolling back.

Stopping leaves earlier commits intact. A database rollback can't undo external effects. Check an unknown outcome before retrying.

#### Running one handler for the whole selection

Use `bulkHandler()` on a custom resource action to process up to 250 selected records in one database transaction. Filament passes the locked models to the handler once, as an Eloquent collection named `$records`:

```php
namespace App\Actions;

use App\Models\Order;
use Filament\Actions\Action;
use Filament\Actions\ActionFailed;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Collection;

class SettleOrders
{
    /** @param Collection<int, Order> $records */
    public function __invoke(Collection $records): void
    {
        foreach ($records as $order) {
            if ($order->getAttribute('status') !== 'paid') {
                throw new ActionFailed;
            }

            $order->setAttribute('status', 'settled');

            if (! $order->saveOrFail()) {
                throw new ActionFailed;
            }
        }
    }
}

$orders = Resource::make(Order::class)
    ->actions([
        Action::make('settle')
            ->authorize('settle')
            ->bulkHandler(SettleOrders::class),
    ]);

$results = $orders->getAction('settle')->runBulk($orders->selectRecords([1, 8]));
```

For every record, Filament checks the registered action's `authorize()` permission, record access, selection rules and any configured freshness or [approval](approvals#approving-an-action-on-selected-records) requirements. If one record fails a check, every key is `rejected` and the handler doesn't run.

The handler may also receive `$data`, `$user` and `$action`. Throw `ActionFailed` to roll back the whole selection and mark every key `failed`. An uncertain outcome is `unknown` for every key.

Call `runBulk()` outside a transaction, without `continueUsing`. If you also set `action()`, it handles single records. Use `bulkHandler(null)` before registration to restore per-record bulk processing.

### Retrying an action safely

If a caller loses the response to a refund, it can check the original result without issuing a second refund. Publish the optional receipt migration and run it before enabling retries:

```bash
php artisan vendor:publish --tag=filament-actions-migrations
php artisan migrate
```

Use `retryable()` on a registered resource action and `authorizeResultUsing()` to check permission to read the result without running the handler. Filament separately rechecks any [approval requirement](approvals) on each attempt and result lookup:

```php
use App\Actions\RenameProject;
use App\Models\Project;
use App\Models\User;
use Filament\Actions\Action;

Action::make('rename')
    ->retryable()
    ->authorizeResultUsing(static fn (User $user, ?Project $record): bool =>
        $record !== null && $user->can('update', $record))
    ->resultDataUsing(static fn (Project $result): array => ['name' => $result->name])
    ->action(RenameProject::class);
```

Keep authorization and application rules in the handler too. The guard receives the original `$key`, the current scoped `$record` or `null`, the `$requestId` and the submitted `$data` (`null` for a result lookup). For [HTTP requests](../resources/api#checking-a-retryable-action), this is the input before validation and mapping. If the record is gone, the guard must explicitly allow access to return even the status.

Put checks the user can correct in form validation or the guard. Filament saves and replays `halt()` and `cancel()` from `before()`. Once the handler starts, an exception or a stop in `after()` leaves the outcome unknown because an external effect may already have happened.

`resultDataUsing()` selects the original values to save. For a record, Filament returns only declared resource attributes the caller can still read. For actions without a record, the guard controls access to all selected values. Omit the projection to save just the outcome.

### Checking the original result

Generate a unique request ID **before** sending the request. Call `attempt()` with the same ID, target and input to retry, or `result()` to check the outcome without starting a write:

```php
use Filament\Actions\ActionReceipt;
use Filament\Resources\Resource;

function renameProject(Resource $projects, int $id, string $requestId): ActionReceipt
{
    return $projects->getAction('rename')->attempt($id, ['name' => 'Spring'], $requestId);
}

function checkRename(Resource $projects, string $requestId): ActionReceipt
{
    return $projects->getAction('rename')->result($requestId);
}
```

`attempt()` claims the ID before the handler runs. Call it outside a transaction. Concurrent callers may see `unknown` until the first request finishes. If the action requires a read identifier, pass it as the fourth argument to `attempt()`. Use a new ID for a different action, target, input or read identifier. `run()` doesn't deduplicate requests.

Retry and check the result as the same signed-in user, in the same panel and verified tenant. A direct call outside the panel is a separate request even with the same ID. Keep `authorizeResultUsing()` when you turn retries off with `retryable(false)` so callers can still check existing receipts.

The browser checks the receipt after losing a response to a retryable action. It never automatically repeats the write. Receipts don't expire. Deleting one allows the same request to run again.

Keep the authentication guard, user and tenant identifiers, model morph names and panel ID stable across deployments. Changing them can make an old request look new. If you must change them, migrate the receipt identities and request keys before allowing retries.

### Preventing duplicate external effects

Only opt in if the external service can also prevent duplicates. Request `string $receiptId` in the handler, save it before delivery and send it as the provider's idempotency key on every delivery attempt. This server-issued ID is separate from the caller's request ID returned by `result()`. A database rollback can't undo an external refund.

If the provider doesn't respond, don't assume the refund failed. After verifying the provider's response, use the server-issued receipt ID and a confirmation reference to resolve an `unknown` outcome:

```php
use Filament\Actions\ActionReceipts;

function confirmRefund(string $receiptId, string $reference, int $amount): bool
{
    return app(ActionReceipts::class)->resolve($receiptId, 'success', $reference, ['refunded' => $amount]);
}
```

`resolve()` accepts `success`, `failure` or `partialSuccess` and returns `false` if the receipt is no longer unknown. Only call it from trusted server code.

### Calling an action from a form

If your form calls the project name `title`, pass it as `name` and [map validation errors](#associating-errors-with-inputs) back to `title`. Use a `void` callback to keep the returned project on the server:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Illuminate\Validation\ValidationException;

function renameForm(Resource $projects, int $id): Form
{
    $rename = $projects->getAction('rename');

    return Form::make('edit')
        ->schema([
            TextInput::make('title')
                ->required(),
        ])
        ->submitUsing(static function (array $data) use ($rename, $id): void {
            try {
                $rename->run($id, ['name' => $data['title']]);
            } catch (ValidationException $exception) {
                $errors = $exception->errors();

                if (! isset($errors['name'])) {
                    throw $exception;
                }

                $errors['title'] = $errors['name'];
                unset($errors['name']);

                throw ValidationException::withMessages($errors);
            }
        });
}
```

### Registering an action without a record

Omit the record parameter from `__invoke()` to run an action without a record. You may register these actions on the resource or directly on the panel. For example, to run an existing Artisan command:

```php
use App\Models\User;
use Filament\Actions\Action;
use Filament\Panel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;

class SyncCatalogue
{
    public function __invoke(User $user): int
    {
        Gate::forUser($user)->authorize('syncCatalogue');

        return Artisan::call('catalogue:sync');
    }
}

$panel = Panel::make('staff')
    ->actions([
        Action::make('sync')->action(SyncCatalogue::class),
    ]);
```

Call `$panel->getAction('sync')->run()` to get the exit code. For a handler that accepts input, use `run(data: $data)`.

For a panel action, look up the button on the panel that serves the page. A button from another panel can't run the shared handler here.

## Starting background work

Use `accept()` inside a registered resource action to return a receipt while a Laravel job finishes the work. Publish the [action receipt migration](#retrying-an-action-safely), configure an asynchronous [queue](https://laravel.com/docs/queues) and run a worker. Bulk actions can't accept work, so `runBulk()` reports a record whose handler calls `accept()` as `unknown`.

```php
use App\Models\Project;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionReceipt;
use Illuminate\Support\Facades\Gate;

class StartProjectSync
{
    public function __invoke(Action $action, Project $record, User $user): ActionReceipt
    {
        Gate::forUser($user)->authorize('sync', $record);

        $receipt = $action->accept();
        SyncProject::dispatch($receipt->id)->afterCommit();

        return $receipt;
    }
}

Action::make('sync')
    ->authorizeResultUsing(static fn (User $user, ?Project $record): bool =>
        $record !== null && $user->can('view', $record))
    ->action(StartProjectSync::class);
```

A popup says the work was accepted, instead of running success notifications or redirects. **Check status** reads the receipt without submitting the action again and shows the outcome in a popup. Accepting work doesn't enable retries.

### Reporting the result from a job

Call `acceptedIdentity()` with the job's receipt ID. It returns `null` once the work is no longer accepted. Reload the requester and check their current access before processing records. This example serves the `staff` panel without tenancy. For a tenant-aware panel, verify membership and scope the project lookup to `tenantType` and `tenantId`.

```php
use App\Models\Project;
use App\Models\User;
use Filament\Actions\ActionReceipts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncProject implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $receiptId) {}

    public function handle(ActionReceipts $receipts): void
    {
        $identity = $receipts->acceptedIdentity($this->receiptId);

        if ($identity === null) {
            return;
        }

        if (
            $identity->panel !== 'staff' || $identity->tenantId !== null ||
            $identity->guard !== 'web' || $identity->requesterType !== (new User)->getMorphClass() ||
            $identity->target === null
        ) {
            $receipts->fail($this->receiptId);

            return;
        }

        $user = User::query()->find($identity->requesterId);
        $project = Project::query()->find($identity->target);

        if (! $project || ! $user?->can('sync', $project)) {
            $receipts->fail($this->receiptId);

            return;
        }

        // Synchronize the project here.

        $receipts->complete($this->receiptId, ['name' => $project->name]);
    }

    public function failed(?Throwable $exception): void
    {
        app(ActionReceipts::class)->unknown($this->receiptId);
    }
}
```

Use `partialSuccess()` when some work committed and some failed. For large imports, store counts and a reference to a private report instead of every row. Check access again before serving the file.

Only the first update to an accepted receipt returns `true`, which protects the result but not the job's side effects. Don't repeat uncertain work unless the operation itself is safe to retry. If you record history, identify the process separately from the person who requested the work.

To tell the requester when the work finishes, [send a database notification](../notifications/database-notifications#sending-notifications-from-a-background-job) after an update returns `true`.

### Checking background work

Keep the ID returned by `$receipt = $projects->getAction('sync')->run($id)`. For a [retryable action](#retrying-an-action-safely), call `attempt($id, [], $requestId)` instead. The caller keeps the original request ID, while the job receives a separate server-issued ID.

Call `$projects->getAction('sync')->result($receipt->id)` to read `outcome` and `data` with current permissions. For record actions, only return values for declared attributes the caller may read. [API callers](../resources/api#checking-background-work) can check the same receipt over HTTP.

## Opening another action after success

Use `$action->replace()` with a sibling action's key and opening arguments to open its modal without running its handler:

```php
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Modal;

ActionGroup::make('tools')
    ->actions([
        Action::make('invite')
            ->schema([
                TextInput::make('email')
                    ->email()
                    ->required(),
            ])
            ->action(static function (Action $action, array $data): void {
                $action->replace('review', ['email' => $data['email']]);
            }),
        Action::make('review')
            ->hiddenTrigger()
            ->modal(Modal::make()
                ->heading('Invitation preview')
                ->icon(Heroicon::Envelope))
            ->schema(static fn (array $arguments): array => [
                Text::make(is_string($arguments['email'] ?? null) ? 'Prepared for ' . $arguments['email'] : 'No recipient selected.'),
            ]),
    ]);
```

Unlike `hidden()`, `hiddenTrigger()` hides only the trigger. Keep the preview lazy so it can read the opening arguments. These pass through the browser, so authorize the next action independently.

You may request a replacement in the handler or either hook. Failure, halting or cancelling prevents replacement. `resetFormAfterSubmit()` takes precedence over a replacement.

## Customizing repeater buttons

The [repeater's action callbacks](../forms/repeater#customizing-the-repeater-item-actions) receive an action with its operation already configured:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;

Repeater::make('members')
    ->addAction(static fn (Action $action): Action => $action
        ->label('Invite member')
        ->icon(Heroicon::Plus)
        ->modal(Modal::make()->heading('Add a member to this draft?')))
    ->moveUpAction(static fn (Action $action): Action => $action
        ->iconButton()
        ->icon(Heroicon::ArrowUp))
    ->schema([TextInput::make('name')]);
```

Replacing the action or its handler also replaces the default operation. Pass `null` to restore the default.

Item callbacks run in the item's scope. The add action runs in the repeater's scope. Validate the final collection when submitting the form, since users can also change it without running the action.
