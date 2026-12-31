---
title: Delete action
---

## Deleting a record

Add `DeleteAction` to a record page or table. Filament asks for confirmation, then reloads the record and checks [delete access](../resources/overview#checking-delete-access) again before calling the model's `delete()` method.

```php
use App\Models\Project;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

$projects = Resource::make(Project::class)
    ->table(Table::make()->columns([TextColumn::make('name')]));

$projects->pages([
    'index' => ListRecords::route('/'),
    'view' => Page::route('/{record}')
        ->headerActions([DeleteAction::make()]),
]);
```

For records without a model, configure [`deleteUsing()` on a data source](../resources/data-sources#writing-through-a-source). You may also bind it directly with `DeleteAction::make()->source($source)`.

Outside a resource, pass the model to `record()` or place the action in a schema with a saved [subject](../forms/subjects). A table row supplies its own record.

If the model uses `SoftDeletes`, the action soft deletes it. If the record is no longer available or a foreign key prevents deletion, the action reports a failure and leaves the user on the page.

Use `requiresConfirmation(false)` to skip confirmation.

<DynamicSetting language="php" methods="requiresConfirmation()" expressions="browser" />

## Handling soft deletes

On a resource that [opens deleted records](../resources/overview#opening-deleted-records), register `RestoreAction` and `ForceDeleteAction` alongside `DeleteAction`. **Force delete permanently removes the record.**

```php
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Project;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Filters\TrashedFilter;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

$projects = ProjectResource::make()
    ->actions([
        DeleteAction::make(),
        RestoreAction::make(),
        ForceDeleteAction::make(),
    ]);

$projects->table(Table::make()
    ->columns([TextColumn::make('name')])
    ->filters(static fn (User $user): array => $user->can('viewDeleted', Project::class)
        ? [TrashedFilter::make()]
        : [])
    ->recordActions([
        $projects->getAction('delete'),
        $projects->getAction('restore'),
        $projects->getAction('forceDelete'),
    ]));

$projects->pages([
    'index' => ListRecords::route('/'),
    'view' => Page::route('/{record}')
        ->headerActions([
            $projects->getAction('delete'),
            $projects->getAction('restore'),
            $projects->getAction('forceDelete'),
        ]),
]);
```

Active records show Delete. Use the [trashed filter](../tables/filters#filtering-soft-deletable-records) to show deleted records with Restore and Force delete, subject to [separate permissions](../resources/overview#checking-restore-and-force-delete-access). Each action asks for confirmation and checks the record and policy again before writing.

Restoring refreshes the current record page. You may customize `successRedirectUrl()`, `successNotificationTitle()`, `using()`, `before()` and `after()` as for `DeleteAction`.

To restore or permanently delete one record without a confirmation dialog, call `$projects->getAction('restore')->run($id)` or `$projects->getAction('forceDelete')->run($id)`. Neither action supports `runBulk()`.

### Rejecting edits and approvals from before restoration

Give the model a generation that changes on every restoration and stays the same on ordinary edits. For example, add an integer `generation` column that defaults to `0` and increment it in the model's `restoring` event:

```php
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** @property int $generation */
class Project extends Model
{
    use SoftDeletes;

    protected static function booted(): void
    {
        static::restoring(static function (Project $project): void {
            $project->generation++;
        });
    }
}
```

Restore individual models so the event runs. If you restore records with a mass update, change their generation in the same update.

Set `generationUsing()` on the same resource that registers the actions:

```php
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Project;

ProjectResource::make()
    ->generationUsing(static fn (Project $record): int => $record->getAttribute('generation'));
```

<DynamicSetting language="php" methods="generationUsing()" expressions="none" />

Users who opened an edit action before deletion must reload the restored record, even when all the fields match. Earlier proposals, approvals and recovery requests no longer apply.

The generation also forms part of the resource's read identifier. Keep `readIdentifierUsing()` if you also need to detect ordinary updates.

For a standalone form, use `protectAgainstConflicts()` on the form and [generationUsing() on its model persistence](../forms/persistence).

Restoring a record doesn't restart background work. Pass the generation to [queued jobs](overview#reporting-the-result-from-a-job) and check it against the current record along with the requester's permissions before doing any work.

## Redirecting after deletion

When a page header action deletes the current page's record, Filament redirects to the resource's list page if it's accessible, or to the panel home otherwise. A table action or an action deleting a related record stays on the page.

Use `successRedirectUrl()` to choose a different destination:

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

Call `DeleteAction::make()->record($project)->run()` as the authenticated user to delete a record without confirmation. To run a [shared action](overview#sharing-an-action-across-interfaces) with the resource query, permissions and registered hooks, call `$projects->getAction('delete')->run($id)`.

To reject a stale read, configure `readIdentifierUsing()` on the resource and pass `readIdentifier: $identifier` to `run()`. Set `requiresReadIdentifier()` on the definition to require a [read identifier](../resources/api#rejecting-stale-records) on every call.
