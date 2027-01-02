---
title: Creating records
---

## Registering a create page

Define your fields in `configureForm()`, register `CreateRecord` as `create` and add a [create action](../actions/create) to the [list page](listing-records) header. **New project** now opens the resource form at `/admin/projects/create` instead of in a modal:

```php
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\ListRecords;

public function getPages(): array
{
    return [
        'index' => ListRecords::route('/')
            ->headerActions([CreateAction::make()]),
        'create' => CreateRecord::route('/create'),
    ];
}
```

## Authorizing access

Filament checks the signed-in user's [resource access](overview#authorizing-resource-access) and the model policy's `create()` method before showing the link, opening the page or handling any component request, including submission. For [tenant-scoped resources](../panels/tenancy), Filament associates the new record with the current tenant.

## Customizing the creation process

The page supplies its own `CreateAction` unless you register one as `create` in `getActions()`. Configure the registered action, not the header button, to [change validated data](../actions/create#customizing-data-before-saving), [replace the write](../actions/create#customizing-the-creation-process) or [run code after saving](../actions/create#lifecycle-hooks):

```php
use Filament\Actions\CreateAction;

public function getActions(): array
{
    return [
        CreateAction::make()
            ->mutateDataUsing(static fn (array $data): array => [...$data, 'status' => 'draft']),
    ];
}
```

To keep the draft open, [halt the action with a message](../actions/create#halting-the-creation-process). Create pages don't support actions that require [approval](../actions/approvals).

## Retrying a submission safely

**Create** is disabled while a submission is in progress, so clicking it twice creates one record. To also create only one record when the same submission reaches the server twice, such as after a lost response, make the registered action `retryable()` and authorize reading its result:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Actions\CreateAction;

public function getActions(): array
{
    return [
        CreateAction::make()
            ->retryable()
            ->authorizeResultUsing(static fn (User $user): bool => $user->can('create', Project::class)),
    ];
}
```

Publish and run the [action receipt migration](../actions/overview#retrying-an-action-safely) first. The receipt must commit before the save, so don't wrap the request in a database transaction. In tests, use `DatabaseMigrations` or `DatabaseTruncation` instead of `RefreshDatabase`. Resources that [write through a data source](data-sources#writing-through-a-source) can't use receipts.

## Redirecting after creation

By default, **Create** opens the new record's [edit page](editing-records) if it's registered as `edit` and the user can access it. Otherwise, **Create** returns to the list, as does **Cancel**, if the user can access it. Use `successRedirectUrl()` on the registered action to choose another destination:

```php
use App\Models\Project;
use Filament\Actions\CreateAction;

CreateAction::make()
    ->successRedirectUrl(static fn (Project $record): string => route('projects.show', $record));
```

<DynamicSetting language="php" methods="successRedirectUrl()" expressions="server" />

Use `successRedirectUrl(null)` to stay on the create page. The **Created** notification follows the redirect to a [same-origin page that renders Filament notifications](../../../ui/docs/notifications#navigating-between-pages). You may [customize or disable it](../actions/create#customizing-the-save-notification).

## Creating another record

**Create & create another** saves the record and resets the form without redirecting. Use `preserveFormDataWhenCreatingAnother()` to carry values into the next draft:

```php
use Filament\Actions\CreateAction;

CreateAction::make()
    ->preserveFormDataWhenCreatingAnother(['status']);
```

You may also [customize or disable the button](../actions/create#creating-another-record).

## Warning about unsaved changes

When the panel enables [unsaved changes alerts](../panels/overview#warning-about-unsaved-changes), leaving the page with unsaved edits asks the user to confirm first. To turn this off for the page, use `unsavedDataChangesAlert(false)`:

```php
use Filament\Resources\Pages\CreateRecord;

CreateRecord::route('/create')
    ->unsavedDataChangesAlert(false);
```

## Customizing the page content

Extend `CreateRecord` and register `CreateProject::route('/create')` to place the form alongside other components. A [retryable](#retrying-a-submission-safely) form requires a request ID, so it doesn't support `submitDirectly()`:

```php
use Filament\Resources\Pages\CreateRecord;
use Filament\Schema;
use Filament\Schemas\Components\Text;

class CreateProject extends CreateRecord
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Text::make('You can invite your team after creating the project.'),
            $this->getFormContentComponent(),
        ]);
    }
}
```
