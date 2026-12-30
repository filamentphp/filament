---
title: Viewing records
---

## Registering a view page

Register `ViewRecord` as `view` in `getPages()` on your resource. Clicking a row on the [list page](listing-records) now opens a page such as `/admin/projects/1`:

```php
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ViewRecord;

public function getPages(): array
{
    return [
        'index' => ListRecords::route('/'),
        'view' => ViewRecord::route('/{record}'),
    ];
}
```

Use `recordTitleAttribute('name')` on the resource to show the project name in the title and breadcrumbs. If the name is empty or unreadable, Filament uses the model label.

Use `$projects->getUrl('view', ['record' => $project])` to link to the page. If the model uses a custom route key, include it in the resource's readable attributes so Filament can link to the record.

When you enable [global search](global-search), results open the view page by default. If the user can't access it, Filament tries the [edit page](editing-records).

An explicit [row action](../tables/actions#opening-an-action-when-a-row-is-clicked) or [record URL](../tables/overview#opening-records) takes precedence. Use `recordUrl(null)` to disable row navigation.

## Authorizing access

Filament checks the signed-in user's [resource access](overview#authorizing-resource-access), page access and the policy's `view()` method when opening the page and on every component request. A record outside the resource query or its configured tenant scope, or one the user can't view, returns a 404.

## Defining an infolist

Use `configureInfolist()` on your resource to display [entries](../infolists/overview). The page and the [view action](../actions/view) share this schema and its [attribute restrictions](../actions/view#limiting-the-displayed-attributes):

```php
use Filament\Infolists\Components\TextEntry;
use Filament\Schema;

public function configureInfolist(Schema $schema): Schema
{
    return $schema->components([
        TextEntry::make('name'),
        TextEntry::make('status')
            ->badge(),
    ]);
}
```

The infolist reads the record directly, without form state. Authorize custom actions separately.

On a resource instance, use `infolist()` to set the schema or `infolist(null)` to remove it. Without an infolist, Filament displays the resource form with every field disabled and no submit action.

## Customizing the page content

Override `configureContent()` on `ViewRecord` or call `content()` on a page instance to replace the resource schema on this page only. If the schema includes form fields, even inside a dynamic layout, Filament displays it as a disabled form.

## Creating another view page

You may register as many view pages as you want. Give each its own name and path, and pass its entries to `content()`:

```php
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ViewRecord;

public function getPages(): array
{
    return [
        'index' => ListRecords::route('/'),
        'view' => ViewRecord::route('/{record}'),
        'view-billing' => ViewRecord::route('/{record}/billing')
            ->content([
                TextEntry::make('budget'),
                TextEntry::make('currency'),
            ]),
    ];
}
```

## Customizing data before filling the form

Extend `ViewRecord` and register `ViewProject::route('/{record}')` to change the displayed form data without saving it:

```php
use Filament\Resources\Pages\ViewRecord;

class ViewProject extends ViewRecord
{
    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (isset($data['status'])) {
            $data['status'] = ucfirst($data['status']);
        }

        return $data;
    }
}
```

The hook receives readable data only and can't restore excluded attributes. Filament reapplies the transformation when a lazy or polling component reads the form.

Define `beforeFill()` and `afterFill()` to run code when the form opens. Entry-only schemas skip all form hooks.

For hooks in a trait, append the trait name, such as `afterFillLoadsAuditData()`. Filament runs the page hook first.

## Adding header actions

By default, the header links to the resource's [edit page](editing-records) if it exists and the user can update the record and access the page.

Override `getHeaderActions()` to add an action alongside **Edit**. Use `successRedirectUrl()` to reload the saved record, title and available actions after a change. This resets local page state:

```php
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewProject extends ViewRecord
{
    public function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            Action::make('approve')
                ->authorize(fn (Project $record): bool => $this->getResource()->canEdit($record))
                ->action(static function (Project $record): void {
                    $record->setAttribute('status', 'approved');
                    $record->save();
                })
                ->successRedirectUrl(static fn (): string => request()->fullUrl()),
        ];
    }
}
```

<DynamicSetting language="php" methods="successRedirectUrl()" expressions="browser" />

On a page instance, `headerActions()` replaces the defaults. Pass an empty array to remove all header actions.
