---
title: View action
---

## Viewing a record

Add `ViewAction` to a [resource](../resources/overview) record page or table. Filament checks view access and links to the resource's `view` page. If you're already on a `ViewRecord` page or haven't registered one, it opens a modal instead.

```php
use App\Models\Project;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schema;

$projects = Resource::make(Project::class)
    ->recordTitleAttribute('name')
    ->form(Schema::make()
        ->components([
            TextInput::make('name'),
            TextInput::make('status'),
        ]));

$projects->pages([
    'details' => Page::route('/{record}')
        ->headerActions([ViewAction::make()]),
]);
```

Outside a resource, give the action a `schema()` and a `record()`. A [table row](../tables/actions) or saved [subject](../forms/subjects) supplies the record automatically.

The modal displays the resource's infolist without form state. Actions in the infolist keep their own authorization.

If the infolist is empty, Filament displays the resource form with every field disabled. It never submits the form.

## Limiting the displayed attributes

Filament reads the attributes used by the schema, even when the table doesn't show them. An explicit `attributes()` list limits those reads. Model visibility and `readable()` still apply.

To apply an [attribute case's view permission](../resources/attributes#restricting-access-to-an-attribute), use `fromAttribute()` on the field, entry or resource attribute. A matching name alone doesn't apply the case's permissions.

Allow related records with `relationships()`. If you set `attributes()`, include the related fields you want to display, such as `tasks.name` for a repeater or `tags.id` for a multiple select.

## Defining an infolist

Use `configureInfolist()` on your resource class to display [entries](../infolists/overview) instead of fields:

```php
use App\Models\Project;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schema;

class ProjectResource extends Resource
{
    protected ?string $model = Project::class;

    public function configureInfolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('name'),
            TextEntry::make('status')
                ->badge(),
        ]);
    }
}
```

On a resource instance, pass the schema to `infolist()`. Use `infolist(null)` to remove it.

## Customizing the schema

Use `schema()` to override the resource schema for one action or `schema(null)` to restore it:

```php
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;

ViewAction::make()
    ->schema([
        TextEntry::make('name'),
        TextEntry::make('notes'),
    ]);
```

<DynamicSetting language="php" methods="schema()" expressions="none" />

Pass fields directly, without a separate `Form` component. If the schema contains fields, Filament disables the form and its actions.

## Customizing the data before displaying it

Use `mutateRecordDataUsing()` to change the displayed values without updating the record:

```php
use Filament\Actions\ViewAction;

ViewAction::make()
    ->mutateRecordDataUsing(static function (array $data): array {
        $data['status'] = strtoupper($data['status']);

        return $data;
    });
```

Use `mutateRecordDataUsing(null)` to remove the callback. You may use `fillForm()` instead to supply the values yourself, or `fillForm(null)` to restore the normal fill.

Without an explicit `attributes()` list, you may add computed values under new keys such as `summary`. Neither method can restore excluded attributes.

## Offering an edit action

Register the [edit action](edit) as `edit` on the same resource to show it in the default modal footer. Filament checks the resource's [edit access](../resources/overview#checking-edit-access) and the action's own authorization.

```php
use App\Models\Project;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->actions([
        ViewAction::make(),
        EditAction::make(),
    ]);
```

On the resource list, **Edit** links to the [edit page](../resources/editing-records) if you registered one. Filament hides the link if the user can't access the page.

Without an edit page, **Edit** opens a second modal. Saving closes both dialogs. Cancelling **Edit** returns to **View**.

For a custom link, [customize the modal footer](modals#customizing-the-footer) and authorize the update at the destination too.
