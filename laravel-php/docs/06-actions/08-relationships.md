---
title: Relationship actions
---

## Attaching and detaching records

Use `AttachAction` and `DetachAction` to add and remove existing records on a `BelongsToMany` relationship. Register the actions on the parent resource and add them to a record page:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Actions\AttachAction;
use Filament\Actions\DetachAction;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Illuminate\Support\Facades\Gate;

$projects = Resource::make(Project::class)
    ->actions([
        AttachAction::make()
            ->relationship('members', 'name')
            ->authorizeOptionUsing(static fn (Project $subject, User $record) => Gate::inspect('attachMember', [$subject, $record])),
        DetachAction::make()
            ->relationship('members', 'name')
            ->authorizeOptionUsing(static fn (Project $subject, User $record) => Gate::inspect('detachMember', [$subject, $record])),
    ]);

$projects->pages([
    'view' => Page::route('/{record}')
        ->headerActions([
            $projects->getAction('attach'),
            $projects->getAction('detach'),
        ]),
]);
```

`relationship()` takes the relationship name and the attribute to show in the searchable select. Declare the return type on the model's relationship method.

Filament uses the relationship name to build the modal heading. To translate the name or use a different label, [customize the modal](modals#customizing-a-modal) with `heading()`.

The caller must be able to view the project. Use `authorizeOptionUsing()` on each action to decide which users they may attach or detach. For example, you may allow someone to view a user but prevent them from attaching that user to a project.

Filament checks each option before showing it and checks every selected record again when the action runs, including [shared actions](overview#sharing-an-action-across-interfaces) called outside the panel.

If a change would remove the current tenant's ownership of the parent or a selected record, Filament rolls it back.

Detaching removes only the link. It doesn't require permission to delete the user. If the user no longer belongs to the project, the action reports that the record is no longer related.

## Associating and dissociating records

Use `AssociateAction` and `DissociateAction` for a `HasMany` relationship. Associating sets the foreign key on the related record. Dissociating sets it to `null`, so the column must be nullable:

```php
use App\Models\Project;
use App\Models\Task;
use Filament\Actions\AssociateAction;
use Filament\Actions\DissociateAction;
use Illuminate\Support\Facades\Gate;

AssociateAction::make()
    ->relationship('tasks', 'title')
    ->authorizeOptionUsing(static fn (Project $subject, Task $record) => Gate::inspect('associateTask', [$subject, $record]));

DissociateAction::make()
    ->relationship('tasks', 'title')
    ->authorizeOptionUsing(static fn (Project $subject, Task $record) => Gate::inspect('dissociateTask', [$subject, $record]));
```

A task may already belong to another project. Check whether the user may move it in `authorizeOptionUsing()`.

## Selecting multiple records

Use `multiple()` to attach or associate several records at once. If any selection is invalid or a write fails, Filament rolls back the whole batch:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Actions\AttachAction;
use Illuminate\Support\Facades\Gate;

AttachAction::make()
    ->relationship('members', 'name')
    ->authorizeOptionUsing(static fn (Project $subject, User $record) => Gate::inspect('attachMember', [$subject, $record]))
    ->multiple();
```

<DynamicSetting language="php" methods="multiple()" expressions="none" />

## Preloading the record select

By default, the select loads results when the user searches. Call `preloadRecordSelect()` on an attach or associate action to load the first page when the select opens.

<DynamicSetting language="php" methods="preloadRecordSelect()" expressions="none" />

## Scoping the options

If the relationship filters pivot rows, use `withPivotValue('role', 'editor')` to set the value when attaching. `wherePivot()` only filters existing links. Filament rolls back an attachment if the new pivot row doesn't match the filter.

Use `recordSelectOptionsQuery()` to restrict the records available to attach or associate. The callback may also receive `?string $search`. Filament passes `null` when resolving selected labels and checking a submission:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Actions\AttachAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

AttachAction::make()
    ->relationship('members', 'name')
    ->authorizeOptionUsing(static fn (Project $subject, User $record) => Gate::inspect('attachMember', [$subject, $record]))
    ->recordSelectOptionsQuery(static fn (Builder $query) => $query->where('active', true))
    ->preloadRecordSelect();
```

## Searching multiple columns

By default, Filament searches the title attribute. Use `recordSelectSearchColumns()` to search other columns. Pass `false` to `forceSearchCaseInsensitive()` to use your database's `LIKE` behavior, which may still ignore case:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Actions\AttachAction;
use Illuminate\Support\Facades\Gate;

AttachAction::make()
    ->relationship('members', 'name')
    ->authorizeOptionUsing(static fn (Project $subject, User $record) => Gate::inspect('attachMember', [$subject, $record]))
    ->recordSelectSearchColumns(['name', 'email'])
    ->forceSearchCaseInsensitive(false);
```

<DynamicSetting language="php" methods="recordSelectSearchColumns() forceSearchCaseInsensitive()" expressions="none" />

## Customizing the record select

Use `recordTitle()` to change the option labels and `recordSelect()` to configure the [select](../forms/select). When supplying your own `schema()`, include `$action->getRecordSelect()` in it:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Actions\AttachAction;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Gate;

AttachAction::make()
    ->relationship('members', 'name')
    ->authorizeOptionUsing(static fn (Project $subject, User $record) => Gate::inspect('attachMember', [$subject, $record]))
    ->recordTitle(static fn (User $record): string => "{$record->name} ({$record->email})")
    ->recordSelect(static fn (Select $select) => $select->optionsLimit(20));
```

<DynamicSetting language="php" methods="recordTitleAttribute() recordTitle()" expressions="none" />

## Allowing duplicates

By default, you can't attach the same record twice. To allow duplicates, call `allowDuplicates()` on both actions, give the pivot table a unique `id` column, and include `withPivot('id')` on the relationship. The detach action shows the title followed by `#id` and uses the pivot ID instead of the related record's ID to remove only the selected link.

<DynamicSetting language="php" methods="allowDuplicates()" expressions="none" />

## Disabling the option to link another record

Use `attachAnother(false)` or `associateAnother(false)` to hide the button that saves the selection and resets the form for another submission.

<DynamicSetting language="php" methods="attachAnother() associateAnother()" expressions="none" />

## Customizing the write

Use `using()` to replace the write for each authorized record. Both `using()` and `authorizeOptionUsing()` may receive the parent as `$subject` or `$ownerRecord` and the related model as `$record`. The `using()` callback may also receive `$relationship`. Return `false` to reject the batch.

## Running a relationship action outside the panel

Call `$projects->getAction('attach')->run($projectId, ['recordId' => '42'])` on the registered resource. For `multiple()`, pass a list of keys instead. If you [expose the action over HTTP](../resources/api#exposing-a-record-action), send the selection in `meta.input.recordId`.
