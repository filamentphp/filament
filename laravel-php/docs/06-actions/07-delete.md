---
title: Delete action
---

## Deleting a record

Register `DeleteAction` on a resource and add it to a record page. Filament asks for confirmation, then loads the record through the resource query and checks [delete access](../resources/overview#checking-delete-access) again before calling the model's `delete()` method.

```php
use App\Models\Project;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

$projects = Resource::make(Project::class)
    ->table(Table::make()->columns([TextColumn::make('name')]))
    ->actions([DeleteAction::make()]);

$projects->pages([
    'index' => ListRecords::route('/'),
    'view' => Page::route('/{record}')
        ->headerActions([$projects->getAction('delete')]),
]);
```

You may also place the action in a schema with a saved [subject](../forms/subjects). The subject takes precedence over the page's `{record}`.

If the model uses `SoftDeletes`, the action soft deletes it. If the record is no longer available or a foreign key prevents deletion, the action reports a failure and leaves the user on the page.

Use `requiresConfirmation(false)` to skip confirmation.

<DynamicSetting language="php" methods="requiresConfirmation()" expressions="browser" />

## Redirecting after deletion

When you delete the current page's record, Filament redirects to the resource's list page or, if it has none, the panel home. Use `successRedirectUrl()` to choose a different destination:

```php
use Filament\Actions\DeleteAction;

DeleteAction::make()
    ->successRedirectUrl('/admin/dashboard');
```

<DynamicSetting language="php" methods="successRedirectUrl()" expressions="browser" />

## Customizing the delete notification

Use `successNotificationTitle()` to replace “Deleted”. Pass `null` to disable the notification.

```php
use Filament\Actions\DeleteAction;

DeleteAction::make()
    ->successNotificationTitle('Project deleted');
```

<DynamicSetting language="php" methods="successNotificationTitle()" expressions="browser" />

## Customizing the deletion process

Use `using()` to replace the deletion. Return `true` on success or `false` to roll back the transaction and report a failure.

```php
use App\Models\Project;
use Filament\Actions\DeleteAction;

DeleteAction::make()
    ->using(static function (Project $record): bool {
        if ($record->getAttribute('status') === 'published') {
            return false;
        }

        return (bool) $record->delete();
    });
```

## Running code before or after deletion

Use `before()` and `after()` to run code inside the transaction. `after()` also runs if the deletion returns `false`.

```php
use App\Models\Project;
use Filament\Actions\DeleteAction;

DeleteAction::make()
    ->before(static function (Project $record): void {
        // ...
    })
    ->after(static function (Project $record, ?bool $result): void {
        // ...
    });
```

## Running the action without a page

Call `$projects->getAction('delete')->run($id)` as the authenticated user to run the registered action without confirmation. Filament applies the resource query, resource and delete policies, and registered hooks. The button's `authorize()` applies only to the interface.

To reject a stale read, configure `readIdentifierUsing()` on the resource and pass `readIdentifier: $identifier` to `run()`. Set `requiresReadIdentifier()` on the definition to require a [read identifier](../resources/api#rejecting-stale-records) on every call.
