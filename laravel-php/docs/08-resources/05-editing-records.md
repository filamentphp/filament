---
title: Editing records
---

## Registering an edit page

Define your fields in `configureForm()` and register `EditRecord` as `edit` in `getPages()`. The `{record}` route parameter identifies the project to edit:

```php
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;

public function getPages(): array
{
    return [
        'index' => ListRecords::route('/'),
        'edit' => EditRecord::route('/{record}/edit'),
    ];
}
```

An [edit action](../actions/edit) on another resource page for the record now opens this page instead of a modal. Use `$projects->getUrl('edit', ['record' => $project])` to link to it directly.

Set `recordTitleAttribute('name')` on the resource to show the project's name in the heading and browser title. If the title is empty or the attribute isn't readable, Filament uses the model label.

## Authorizing access

Filament resolves the record through the [resource query](overview#restricting-records) and [tenant scope](../panels/tenancy) on every request. To open the page, run a header action or save, the signed-in user needs resource access, [permission to view and update the record](overview#checking-edit-access), and authorization to run the edit action.

## Customizing the saving process

The page supplies its own `EditAction` unless you register one as `edit` in `getActions()`. Configure the registered action to [change data before filling](../actions/edit#customizing-data-before-filling-the-form) or [saving](../actions/edit#customizing-data-before-saving), [replace the write](../actions/edit#customizing-the-saving-process), [run code after saving](../actions/edit#lifecycle-hooks) or [halt the save](../actions/edit#halting-the-saving-process).

**Save changes** (Ctrl+S or ⌘S) checks for [concurrent edits](../forms/persistence#resolving-concurrent-edits) before writing. If another user changed the same field, you can review both values before saving again.

## Redirecting after saving

By default, saving keeps the edit page open and shows a **Saved** notification. If the save changes the record's route key, Filament opens the new edit URL. If the user can no longer edit the saved record, Filament returns to the list when it's accessible. **Cancel** also returns to the list.

When saving only a section, Filament asks the user to reload instead of redirecting if the edit URL changes or the user loses access. This keeps unsaved changes in other sections on screen.

Use `successRedirectUrl()` on the registered action to redirect after saving, or pass `null` to remove the redirect:

```php
use Filament\Actions\EditAction;

public function getActions(): array
{
    return [
        EditAction::make()
            ->successRedirectUrl('/admin/projects'),
    ];
}
```

<DynamicSetting language="php" methods="successRedirectUrl()" expressions="server" />

You may also [customize or disable the notification](../actions/edit#customizing-the-save-notification).

## Adding header actions

Page actions receive the current record. Use `refreshForm('edit')` to reload untouched fields without replacing the user's edits:

```php
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;

EditRecord::route('/{record}/edit')
    ->headerActions([
        Action::make('refresh')
            ->label('Refresh')
            ->refreshForm('edit'),
    ]);
```

## Warning about unsaved changes

When the panel enables [unsaved changes alerts](../panels/overview#warning-about-unsaved-changes), leaving the page with unsaved edits asks the user to confirm first. To turn this off for the page, use `unsavedDataChangesAlert(false)`:

```php
use Filament\Resources\Pages\EditRecord;

EditRecord::route('/{record}/edit')
    ->unsavedDataChangesAlert(false);
```

## Customizing the page content

Extend `EditRecord` and register `EditProject::route('/{record}/edit')` to place other components alongside the form:

```php
use Filament\Resources\Pages\EditRecord;
use Filament\Schema;
use Filament\Schemas\Components\Text;

class EditProject extends EditRecord
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Text::make('The project name is visible to the whole team.'),
            $this->getFormContentComponent(),
        ]);
    }
}
```

## Creating another edit page

One edit page may not be enough space for many fields. You may register as many edit pages as you want. Give each its own name and path, and pass its fields to `form()`:

```php
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;

public function getPages(): array
{
    return [
        'index' => ListRecords::route('/'),
        'edit' => EditRecord::route('/{record}/edit'),
        'edit-billing' => EditRecord::route('/{record}/edit/billing')
            ->form([
                TextInput::make('budget'),
                TextInput::make('spent'),
            ]),
    ];
}
```

Saving the page writes only its own fields, using the same edit action, [authorization](#authorizing-access) and conflict checks as the main edit page. In a page class, override `configureForm()` instead. Without `form()`, the page uses the edit action's form. A page with `form()` can't also set `content()`, so [override `configureContent()`](#customizing-the-page-content) to place other components beside its form.

Use `authorizeAccess()` to add a check for one page, such as a separate policy for billing details. It receives the record, as on [custom record pages](custom-pages#authorizing-access).
