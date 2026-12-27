---
title: Actions
---

## Running bulk actions

Use `toolbarActions()` to place a `BulkAction` on a [resource table](overview#displaying-a-resource-table). Give it the name of a [record action](../actions/overview#running-an-action-on-selected-records) registered on the resource:

```php
namespace App\Filament\Resources\Projects;

use App\Models\Project;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class ArchiveProject
{
    public function __invoke(Project $project): void
    {
        Gate::authorize('archive', $project);

        $project->setAttribute('status', 'archived');
        $project->saveOrFail();
    }
}

class ProjectResource extends Resource
{
    public function getActions(): array
    {
        return [
            Action::make('archive')
                ->action(ArchiveProject::class),
        ];
    }

    public function configureTable(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name'),
                TextColumn::make('status'),
            ])
            ->toolbarActions([
                BulkAction::make('archive'),
            ]);
    }
}
```

The action appears when the user selects records. Filament calls the handler once per record and shows each result, including records it couldn't process. Authorize the operation in the handler.

Configure the confirmation and form on the bulk action itself. The user's input applies to every selected record.

Users can select individual rows, the current page or every matching record, then uncheck exceptions. Filament stores the selected keys in Laravel's cache for one hour. Use a cache shared by all application servers. New matches don't join the selection.

### Grouping bulk actions

Pass an `ActionGroup` to `toolbarActions()` to display several bulk actions in a dropdown:

```php
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Tables\Table;

Table::make()
    ->toolbarActions(
        ActionGroup::make('bulk')
            ->actions([
                BulkAction::make('archive'),
                BulkAction::make('restore'),
            ]),
    );
```

### Disabling bulk actions for some rows

Use `checkIfRecordIsSelectableUsing()` to decide which rows users may select. The callback receives the record's readable table attributes. Filament checks it again before running the action:

```php
use Filament\Resources\Record;
use Filament\Tables\Table;

Table::make()
    ->checkIfRecordIsSelectableUsing(static fn (Record $record): bool => ($record->attributes['status'] ?? null) === 'open');
```

### Limiting the number of selectable records

Use `maxSelectableRecords()` to set a limit across pages. With a limit of `1`, selecting a different record replaces the previous selection:

```php
use Filament\Tables\Table;

Table::make()
    ->maxSelectableRecords(10);
```

<DynamicSetting language="php" methods="maxSelectableRecords()" expressions="none" />

Selecting all matching records checks each record and caches every selected key. On large tables, set a limit so Filament can stop as soon as the selection exceeds it.

### Selecting records on the current page only

By default, users can select records across pages. Use `selectCurrentPageOnly()` to clear the selection when the page or page size changes:

```php
use Filament\Tables\Table;

Table::make()
    ->selectCurrentPageOnly();
```

<DynamicSetting language="php" methods="selectCurrentPageOnly()" expressions="none" />

### Keeping selected records when filtering

Applying different filters clears the selection by default. To keep the same records, including those outside the new results, use `deselectAllRecordsWhenFiltered(false)`:

```php
use Filament\Tables\Table;

Table::make()
    ->deselectAllRecordsWhenFiltered(false);
```

<DynamicSetting language="php" methods="deselectAllRecordsWhenFiltered()" expressions="none" />

If you also use `selectCurrentPageOnly()`, only records still on the displayed page stay selected. Switching list tabs always clears the selection.

### Keeping selected records after a bulk action

Filament clears the selection after a bulk action finishes, even if some records failed. To keep it, use `deselectRecordsAfterCompletion(false)`:

```php
use Filament\Actions\BulkAction;

BulkAction::make('archive')
    ->deselectRecordsAfterCompletion(false);
```

<DynamicSetting language="php" methods="deselectRecordsAfterCompletion()" expressions="none" />
