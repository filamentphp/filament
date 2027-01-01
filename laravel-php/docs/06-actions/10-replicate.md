---
title: Replicate action
---

## Replicating a record

Add `ReplicateAction` to a record page header or a table row to [replicate](https://laravel.com/docs/eloquent#replicating-models) the record. The copy keeps the record's attributes, except its key and timestamps, and gets new ones when saved:

```php
use Filament\Actions\ReplicateAction;
use Filament\Resources\Pages\EditRecord;

EditRecord::route('/{record}/edit')
    ->headerActions([ReplicateAction::make()]);
```

The action opens a dialog to confirm the copy. Use `requiresConfirmation()` to add a confirmation message.

Outside a resource, give the action a `record()`. You may omit it on a table row or in a schema with a saved [subject](../forms/subjects).

Filament checks that the user may view the record, then the model policy's `create()` and `replicate()` methods, when the dialog opens and again on submit. A missing policy or method allows the copy unless `Gate::before()` denies it. On a resource, Filament also checks resource access and any restriction you set with [`authorizeReplicateUsing()`](../resources/overview#checking-replicate-access). A deleted record can't be replicated.

## Excluding attributes

Use `excludeAttributes()` to leave attributes out of the copy, so the new record gets their database defaults:

```php
use Filament\Actions\ReplicateAction;

ReplicateAction::make()
    ->excludeAttributes(['slug', 'completed_at']);
```

## Changing the copy in a form

Use `schema()` to let the user change the copy before saving it. Filament fills the form from the record and validates it on submit. The submitted values replace the copied attributes:

```php
use Filament\Actions\ReplicateAction;
use Filament\Forms\Components\TextInput;

ReplicateAction::make()
    ->schema([
        TextInput::make('name')->required(),
    ]);
```

Excluded attributes stay empty in the form.

### Copying related records

A relationship field in the form copies that relationship. A [relationship repeater](../forms/repeater#saving-related-records) or [section](../forms/persistence#saving-owned-relationships) shows the record's related records, and saving creates new ones for the copy, leaving the originals unchanged. A many-to-many [select](../forms/select#integrating-with-an-eloquent-relationship) links the copy to the records it shows, checking each option again when the copy is saved.

Filament only copies the related records the form lists and the user may view, and never copies relationships recursively. A form can't edit a [linked record](../forms/persistence#saving-linked-records), such as an order's customer, because the copy keeps the same link.

```php
use Filament\Actions\ReplicateAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;

ReplicateAction::make()
    ->schema([
        TextInput::make('name')->required(),
        Repeater::make('tasks')
            ->relationship()
            ->schema([
                TextInput::make('name')->required(),
            ]),
    ]);
```

To copy other relationships, use [`after()`](#lifecycle-hooks).

## Customizing data before filling the form

Use `mutateRecordDataUsing()` to change the record's data before it fills the form. You may inject the source `$record`:

```php
use Filament\Actions\ReplicateAction;

ReplicateAction::make()
    ->mutateRecordDataUsing(static fn (array $data): array => [
        ...$data,
        'name' => "{$data['name']} (copy)",
    ]);
```

Without a form, the callback receives the record's attributes, and the values it changes are saved on the copy.

## Customizing data before saving

Use `mutateDataUsing()` to change the validated form data before saving:

```php
use App\Models\User;
use Filament\Actions\ReplicateAction;

ReplicateAction::make()
    ->mutateDataUsing(static fn (array $data, User $user): array => [
        ...$data,
        'owner_id' => $user->getKey(),
    ]);
```

## Customizing the replication process

Use `using()` to replace the write. Replicate the `$record` yourself and return the saved copy so Filament can save related fields and pass the copy to `after()`:

```php
use App\Models\Project;
use Filament\Actions\ReplicateAction;

ReplicateAction::make()
    ->using(static function (array $data, Project $record): Project {
        $replica = $record->replicate(['slug'])->forceFill($data);
        $replica->save();

        return $replica;
    });
```

## Redirecting after replication

From a record page header, Filament opens the copy's [edit page](../resources/editing-records) if the resource has one and the user may edit the copy. Otherwise, and in tables, the user stays where they are.

Use `successRedirectUrl()` to choose where the user goes. The function may inject the copy as `$replica`:

```php
use App\Models\Project;
use Filament\Actions\ReplicateAction;

ReplicateAction::make()
    ->successRedirectUrl(static fn (Project $replica): string => route('projects.show', $replica));
```

Pass `null` to stay on the current page.

## Customizing the replicate notification

When the copy is saved, Filament shows a **Replicated** [notification](../notifications/overview), which stays open through a redirect. Use `successNotificationTitle()` to change its title:

```php
use App\Models\Project;
use Filament\Actions\ReplicateAction;

ReplicateAction::make()
    ->successNotificationTitle(static fn (Project $replica): string => "Created {$replica->name}");
```

<DynamicSetting language="php" methods="successRedirectUrl() successNotificationTitle()" expressions="server" />

Use `successNotification()` to customize the whole notification. The function may inject the default `$notification` and the `$replica`:

```php
use App\Models\Project;
use Filament\Actions\ReplicateAction;
use Filament\Notifications\Notification;

ReplicateAction::make()
    ->successNotification(static fn (Notification $notification, Project $replica): Notification => $notification
        ->title('Project replicated')
        ->body("{$replica->name} is ready to edit."));
```

Pass `null` to either method to turn the notification off.

## Lifecycle hooks

Hooks run code at points in the action's lifecycle. Each hook may inject the source `$record`, and `beforeReplicaSaved()` and `after()` may inject the copy as `$replica`:

```php
use App\Models\Project;
use Filament\Actions\ReplicateAction;

ReplicateAction::make()
    ->before(static function (): void {
        // Runs before the record is replicated.
    })
    ->beforeReplicaSaved(static function (Project $replica): void {
        // Runs after the record is replicated, before the copy is saved.
        $replica->status = 'draft';
    })
    ->after(static function (Project $record, Project $replica): void {
        // Runs after the copy is saved, inside the transaction.
    });
```

Throw `Filament\Actions\ActionFailed` with a user-facing message from `after()` to roll back the copy and keep the dialog open.

The form hooks `beforeFormFilled()`, `afterFormFilled()`, `beforeFormValidated()` and `afterFormValidated()` work as they do for the [create action](create#lifecycle-hooks).

## Halting the replication process

Call `failure()` with a message, then `halt()` to stop before saving and keep the dialog open. Use `cancel()` instead to close it.

```php
use App\Models\User;
use Filament\Actions\ReplicateAction;

ReplicateAction::make()
    ->before(static function (ReplicateAction $action, User $user): void {
        if (! $user->can('use-subscription')) {
            $action->failure('Renew your subscription to copy projects.');
            $action->halt();
        }
    });
```

## Running the action without a page

Call `run()` to replicate a record from your own code. It checks the same permissions and returns the saved copy:

```php
use App\Models\Project;
use Filament\Actions\ReplicateAction;

$replica = ReplicateAction::make()
    ->record(Project::query()->findOrFail(1))
    ->excludeAttributes(['slug'])
    ->run();
```

Replicate actions don't support `requiresApproval()`, `retryable()` or `api()`, and records from a [data source](../resources/data-sources) can't be replicated.
