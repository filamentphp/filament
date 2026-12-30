---
title: Edit action
---

## Editing a record

For records without a model, configure [`updateUsing()` on a data source](../resources/data-sources#writing-through-a-source). You may also bind it directly with `EditAction::make()->source($source)`.

Register `EditAction` on a [resource](../resources/overview) and add it to a record page. The **Edit** button opens the resource form in a modal. **Save changes** updates the record, closes the modal and shows a **Saved** notification.

```php
use App\Models\Project;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schema;

$projects = Resource::make(Project::class)
    ->recordTitleAttribute('name')
    ->form(Schema::make()
        ->components([
            TextInput::make('name')->required(),
        ]))
    ->actions([EditAction::make()]);

$projects->pages([
    'view' => Page::route('/{record}')
        ->headerActions([$projects->getAction('edit')]),
]);
```

You may also place the action in a schema with a saved [subject](../forms/subjects). The subject takes precedence over the page's `{record}`.

Filament loads the record through the resource query and checks [edit access](../resources/overview#checking-edit-access) when the modal opens and again on submit. A deleted record or one the user can no longer view or edit returns a 404.

Use `schema()` on the action to supply a different fixed schema. Put dynamic fields in a section.

Use `steps()` instead of `schema()` to [split the form into steps](../schemas/wizards#using-a-wizard-to-create-a-record).

Filament infers model attributes from the form fields, not the table columns. An explicit resource `attributes()` list limits which attributes the form loads and updates by default.

The form uses [`protectAgainstConflicts()`](../forms/persistence#resolving-concurrent-edits). If two people set the same field to different values, the second person chooses which value to keep before saving. Changes to different fields merge automatically.

Edit actions don't support `requiresApproval()` or `retryable()`.

## Customizing data before filling the form

Use `mutateRecordDataUsing()` to change the values mapped to form fields. You may inject `$record` to read other attributes. Filament also runs this callback when checking for conflicts, so keep it free of side effects.

```php
use Filament\Actions\EditAction;

EditAction::make()
    ->mutateRecordDataUsing(static fn (array $data): array => [
        ...$data,
        'name' => trim($data['name']),
    ]);
```

Use `fillForm()` instead to supply all the initial values yourself.

## Customizing data before saving

Use `mutateDataUsing()` to change the validated data before saving:

```php
use Filament\Actions\EditAction;

EditAction::make()
    ->mutateDataUsing(static fn (array $data): array => [
        ...$data,
        'status' => 'draft',
    ]);
```

## Customizing the saving process

Use `using()` to replace the write. Save the attributes you choose on the supplied record. Filament then saves related fields and runs `after()` in the same transaction.

```php
use App\Models\Project;
use Filament\Actions\ActionFailed;
use Filament\Actions\EditAction;

EditAction::make()
    ->using(static function (Project $record, array $data): Project {
        $record->name = $data['name'];

        if (! $record->save()) {
            throw new ActionFailed('The project could not be saved.');
        }

        return $record;
    });
```

## Redirecting after saving

The user stays on the current page by default. Use `successRedirectUrl()` to redirect after saving:

```php
use Filament\Actions\EditAction;

EditAction::make()
    ->successRedirectUrl('/admin/projects');
```

<DynamicSetting language="php" methods="successRedirectUrl()" expressions="server" />

## Customizing the save notification

Use `successNotificationTitle()` to change the **Saved** [notification](../notifications/overview):

```php
use Filament\Actions\EditAction;

EditAction::make()
    ->successNotificationTitle('Project updated');
```

<DynamicSetting language="php" methods="successNotificationTitle()" expressions="server" />

Use `successNotification()` to customize the whole notification. You may inject the default `$notification` and the saved `$record`:

```php
use App\Models\Project;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;

EditAction::make()
    ->successNotification(static fn (Notification $notification, Project $record): Notification => $notification
        ->title("Updated {$record->name}")
        ->body('Your team can see the changes now.'));
```

Pass `null` to either method to turn the notification off.

## Lifecycle hooks

Use `beforeFormFilled()` and `afterFormFilled()` around filling, and `beforeFormValidated()` and `afterFormValidated()` around validation. `before()` runs after data mutation and `after()` runs after the write, before the transaction commits.

```php
use App\Models\Project;
use Filament\Actions\EditAction;
use Illuminate\Support\Facades\DB;

EditAction::make()
    ->after(static function (Project $record): void {
        DB::table('project_events')->insert([
            'project_id' => $record->getKey(),
            'event' => 'updated',
        ]);
    });
```

Throw `Filament\Actions\ActionFailed` with a user-facing message from `after()` to roll back the write and keep the form open.

## Halting the saving process

Call `failure()` with a message, then `halt()` to stop the save and keep the draft open. Use `cancel()` instead to close the modal.

```php
use App\Models\Project;
use Filament\Actions\EditAction;

EditAction::make()
    ->before(static function (EditAction $action, Project $record): void {
        if ($record->getAttribute('status') === 'archived') {
            $action->failure('Restore this project before editing it.');
            $action->halt();
        }
    });
```

## Displaying the form on a page

Register an [edit page](../resources/editing-records) to use the same action on a dedicated page. To display just the form on a custom record page, add `$projects->getAction('edit')->getForm()` to the page's content.

To edit a record without a page, call `$projects->getAction('edit')->run($id, ['name' => 'Atlas'])`. To reject a stale read, configure [`readIdentifierUsing()`](../resources/api#rejecting-stale-records) on the resource and pass `readIdentifier: $identifier` to `run()`.
