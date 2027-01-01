---
title: Actions
---

## Introduction

Use `recordActions()` to add [actions](../actions/overview) to each row. On a resource or query table, you may inject the row's model into the action's callbacks:

```php
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

Table::make()
    ->query(Project::query())
    ->columns([TextColumn::make('name')])
    ->recordActions([
        Action::make('edit')
            ->authorize(static fn (Project $record): bool => Gate::allows('update', $record))
            ->disabled(static fn (Project $record): bool => $record->getAttribute('status') === 'archived')
            ->fillForm(static fn (Project $record): array => ['name' => $record->name])
            ->schema([TextInput::make('name')->required()])
            ->action(static function (Project $record, array $data): void {
                $record->name = $data['name'];
                $record->save();
            })
            ->successNotificationTitle('Project updated'),
    ]);
```

Scope the table's source to records the user may see. Resource tables also require permission to view the individual record before showing its actions.

The row's record takes precedence over any `subject()` set on the action or its group.

When loading a [modal](../actions/modals) from the server or running an action, Filament looks up the record by key on the current page and checks access and the action's rules again.

Registered record actions require the table and resource to use the same database connection. If only the table uses `Project::on('archive')`, use a custom action that saves the injected record.

After a successful write, Filament refreshes the table and any tab counts. It keeps the active tab, sort order, applied filters, unfinished filter edits and, where possible, the current page.

Use `pushRecordActions()` to append actions. Calling `recordActions()` again replaces the previous actions.

## Grouping actions

Use an [action group](../actions/grouping-actions) to put less common actions in a dropdown. You may include actions [registered on the resource](../actions/delete):

```php
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

$projects = Resource::make(Project::class)
    ->actions([DeleteAction::make()]);

$projects->table(Table::make()
    ->columns([TextColumn::make('name')])
    ->recordActions([
        ActionGroup::make('more')
            ->actions([
                Action::make('archive')
                    ->hidden(static fn (Project $record): bool => $record->getAttribute('status') === 'archived')
                    ->authorize(static fn (Project $record): bool => Gate::allows('archive', $record))
                    ->requiresConfirmation()
                    ->action(static function (Project $record): void {
                        $record->setAttribute('status', 'archived');
                        $record->save();
                    }),
                $projects->getAction('delete'),
            ]),
    ]));
```

## Positioning actions

Actions appear after the columns by default. Use `recordActionsPosition()` to place them before the columns, `recordActionsColumnLabel()` to set a heading and `recordActionsAlignment()` to align the controls:

```php
use Filament\Alignment;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;

Table::make()
    ->recordActionsPosition(RecordActionsPosition::BeforeColumns)
    ->recordActionsColumnLabel('Actions')
    ->recordActionsAlignment(Alignment::Start);
```

You may also pass `position: RecordActionsPosition::BeforeColumns` to `recordActions()`. Pass `null` to any of the three setters above to restore its default.

<DynamicSetting language="php" methods="recordActionsPosition()" expressions="none" />

<DynamicSetting language="php" methods="recordActionsColumnLabel() recordActionsAlignment()" expressions="server" />

## Customizing ungrouped actions

Ungrouped actions appear as small links by default. Call `modifyUngroupedRecordActionsUsing()` before adding actions to customize them together:

```php
use Filament\Actions\Action;
use Filament\Tables\Table;

Table::make()
    ->modifyUngroupedRecordActionsUsing(static fn (Action $action): Action => $action->button());
```

## Opening an action when a row is clicked

Pass the name of a record action to `recordAction()` to run it when the user clicks the row or presses Enter on its button. A [record URL](overview#opening-records) takes precedence, so remove an inherited URL first:

```php
use Filament\Actions\Action;
use Filament\Tables\Table;

function projectTable(Table $table, Action $edit): Table
{
    return $table
        ->recordUrl(null)
        ->recordActions([$edit])
        ->recordAction('edit');
}
```

The action may be inside a group. To choose an action for each record, pass a callback and return `null` for rows that shouldn't open an action:

```php
use App\Models\Project;
use Filament\Tables\Table;

Table::make()
    ->recordAction(static fn (Project $record): ?string => $record->getAttribute('status') === 'archived' ? null : 'edit');
```

Use `recordAction(null)` to remove the setting, including a [resource list page's default](../resources/listing-records#managing-records-in-dialogs). Action keyboard shortcuts apply only to the row with focus.

<DynamicSetting language="php" methods="recordAction()" expressions="server" />

## Using custom records

When you [supply your own records](overview#supplying-your-own-records), use stable keys and request a `Record` instead of a model:

```php
use Filament\Actions\Action;
use Filament\Resources\Record;
use Filament\Tables\Table;

Table::make()
    ->recordActions([
        Action::make('view')
            ->url(static fn (Record $record): string => route('projects.show', $record->key)),
    ]);
```

Authorize the destination independently.

## Adding actions to the header

Use `headerActions()` to put actions or [action groups](#grouping-actions) beside the [table heading](overview#adding-a-heading-and-description). These actions run without a row. After a successful write, Filament refreshes the current page with its sort order and applied filters.

```php
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

Table::make()
    ->heading('Projects')
    ->headerActions([
        Action::make('create')
            ->label('New project')
            ->authorize(static fn (): bool => Gate::allows('create', Project::class))
            ->schema([TextInput::make('name')->required()])
            ->action(static function (array $data): void {
                $project = new Project;
                $project->name = $data['name'];
                $project->save();
            }),
    ]);
```

On narrow tables, actions wrap below the heading. Use `headerActionsPosition()` to keep them below it at every width:

```php
use Filament\Tables\Actions\HeaderActionsPosition;
use Filament\Tables\Table;

Table::make()
    ->headerActionsPosition(HeaderActionsPosition::Bottom);
```

<DynamicSetting language="php" methods="headerActionsPosition()" expressions="none" />

## Adding actions to the toolbar

Use `toolbarActions()` to put actions or groups alongside the table controls. To use the validated, applied filters in an action that runs without a record or selection, call `accessTableFilters()` and inject `$tableFilters`. Unapplied edits don't affect the action:

```php
use Filament\Actions\Action;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Cache;

Table::make()
    ->toolbarActions([
        Action::make('refreshTotals')
            ->accessTableFilters()
            ->action(static function (array $tableFilters): void {
                $status = $tableFilters['status'] ?? 'all';
                Cache::forget("project-totals:{$status}");
            }),
    ]);
```

<DynamicSetting language="php" methods="accessTableFilters()" expressions="none" />

Calling `headerActions()` or `toolbarActions()` again replaces that list. Use `pushHeaderActions()` or `pushToolbarActions()` to append actions instead.

## Running bulk actions

Use `toolbarActions()` or `headerActions()` to add a `BulkAction` to a [query](overview#displaying-records-from-a-query) or [resource](overview#displaying-a-resource-table) table. Inject `$records` into `action()` to receive the selected Eloquent models as a collection:

```php
use App\Models\Project;
use Filament\Actions\BulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

Table::make()
    ->query(Project::query()->where('status', 'closed'))
    ->columns([TextColumn::make('name')])
    ->toolbarActions([
        BulkAction::make('archive')
            ->requiresConfirmation()
            ->action(static function (Collection $records): void {
                foreach ($records as $project) {
                    Gate::authorize('archive', $project);
                }

                foreach ($records as $project) {
                    $project->setAttribute('status', 'archived');
                    $project->saveOrFail();
                }
            }),
    ]);
```

Filament rechecks the query, view permissions and selectability before calling the callback once with the remaining records. Authorize the operation itself in the callback, or with [`authorizeIndividualRecords()`](#authorizing-each-selected-record).

To delete, restore or permanently delete the selected records, use the [prebuilt bulk actions](../actions/delete#deleting-selected-records).

On a resource table, give the inline bulk action a key that isn't already registered on the resource.

Users can select individual rows, the current page or every matching record, then uncheck exceptions. Filament stores the selected keys in Laravel's cache for one hour. Use a cache shared by all application servers. New matches don't join the selection.

### Authorizing each selected record

Use `authorizeIndividualRecords()` to check a Gate ability for each selected record. Records the user may not act on are reported as rejected and left out of `$records`:

```php
use Filament\Actions\BulkAction;
use Illuminate\Database\Eloquent\Collection;

BulkAction::make('archive')
    ->authorizeIndividualRecords('archive')
    ->action(static function (Collection $records): void {
        // ...
    });
```

You may also pass a callback that returns a `bool` or `Response`. It may receive the `$record`.

### Improving the performance of bulk actions

By default, Filament loads every selected record before calling `action()`. Use `chunkSelectedRecords()` to load them a few at a time and receive a `LazyCollection` instead:

```php
use Filament\Actions\BulkAction;
use Illuminate\Support\LazyCollection;

BulkAction::make('archive')
    ->chunkSelectedRecords(250)
    ->action(static function (LazyCollection $records): void {
        // ...
    });
```

The `LazyCollection` can only be read once. Call `$records->collect()` once if you need multiple passes over the records. Records the callback doesn't reach are reported as unattempted.

### Running a registered record action

On a resource table, give `BulkAction` the name of a [record action](../actions/overview#running-an-action-on-selected-records) registered on the resource instead of passing a callback:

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

The action appears when the user selects records. By default, Filament calls the handler once per record and shows each result, including records it couldn't process. Authorize the operation in the handler.

To process the selection in one transaction, register a [whole-selection handler](../actions/overview#running-one-handler-for-the-whole-selection) on the resource instead. Use [`maxSelectableRecords()`](#limiting-the-number-of-selectable-records) to limit the table selection to 250 records or fewer.

Configure the confirmation and form on the bulk action itself. The user's input applies to every selected record.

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

Changing the filters, general search or an individual column search clears the selection by default. To keep the same records, including those outside the new results, use `deselectAllRecordsWhenFiltered(false)`:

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
