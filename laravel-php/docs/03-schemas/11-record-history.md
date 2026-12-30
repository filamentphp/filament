---
title: Record history
---

## Tracking changes

Record history shows which fields changed, when, who changed them and why. You can use it without real-time updates or discussions.

Publish the history migration and run it on each database where you track records:

```bash
php artisan vendor:publish --tag=filament-history-migrations
php artisan migrate
```

In the `boot()` method of a service provider, register the Eloquent model and the fields to track. Use `withoutValues()` to record that a field changed without keeping either value:

```php
use App\Models\Project;
use Filament\Facades\FilamentHistory;
use Filament\History\Tracking;

FilamentHistory::observe(Project::class, Tracking::make()
    ->fields(['name', 'status'])
    ->withoutValues(['budget']));
```

`fields()` keeps the raw attribute values. `withoutValues()` takes precedence if you list a field in both places. Changing this setting hides previously recorded values from the timeline without erasing them from storage.

`FilamentHistory::getTracking(Project::class)` returns `null` for an unregistered model. On a registration, `getFields()` includes the names returned by `getFieldsWithoutValues()`.

To track only some records, use `when()`. Filament checks the record at the time of each write:

```php
use App\Models\Project;
use Filament\History\Tracking;

Tracking::make()
    ->fields(['name'])
    ->when(static fn (Project $record): bool => $record->getAttribute('status') === 'published');
```

## Showing a record's history

Add `History::record()` to a [timeline](timeline) with an existing `Project` as its [subject](../forms/subjects). Pass the [resource](../resources/overview) registered on the current panel:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\History;
use Filament\Schemas\Components\Timeline;

Timeline::make()
    ->sources([
        History::record(ProjectResource::class),
    ]);
```

If you registered the class twice, pass the resource slug instead, such as `History::record('staff-projects')`. The resource controls access, so different panels can show different fields from the same history.

Filament checks the current tenant, resource, record and readable attributes on every request, including when loading older entries or following a link. An entry with no readable changes disappears, including its actor and reason. A missing value appears as unavailable, distinct from `null` or an empty string.

On a shared database, history follows the record when it moves between tenants. Restrict history access if the new tenant shouldn't see earlier changes, and don't reuse record IDs.

Keep the model's morph alias or class name, connection name, database name, table name and primary key stable. Changing any of them disconnects the record from its earlier history. Moving the database to another server keeps it.

### Showing new entries as they're recorded

Call `realtime()` to add new entries to the top of the timeline after each change commits. [Observe the model](realtime#observing-model-changes) to signal its changes:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\History;
use Filament\Schemas\Components\Timeline;

Timeline::make()
    ->sources([
        History::record(ProjectResource::class)
            ->realtime(),
    ]);
```

Filament reads the new entries for each viewer with the same access checks, and removes the timeline if the viewer loses access. [Reported changes](#reporting-writes-that-bypass-model-events) also refresh the timeline.

<DynamicSetting language="php" methods="realtime()" expressions="none" />

## Restricting access to history

Use `authorizeUsing()` to require additional permission. The callback receives the freshly loaded record:

```php
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Project;
use App\Models\User;
use Filament\History;
use Illuminate\Auth\Access\Response;

History::record(ProjectResource::class)
    ->authorizeUsing(static fn (User $user, Project $record): Response => $user->can('viewHistory', $record)
        ? Response::allow()
        : Response::deny());
```

## Restoring previous values

History is read-only by default. To offer **Restore previous values**, pass the name of a [shared action](../actions/overview#sharing-an-action-across-interfaces) registered on the resource to `recoveryAction()`. Use a handler class:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\History;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Timeline;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class UpdateProject
{
    public function __invoke(Project $project, array $data, User $user): void
    {
        Gate::forUser($user)->authorize('update', $project);
        $data = Validator::make($data, [
            'name' => ['required', 'string', 'max:100'],
        ])->validate();

        $project->name = $data['name'];
        $project->saveOrFail();
    }
}

$projects = Resource::make(Project::class)
    ->attributes([Attribute::make('name')])
    ->actions([
        Action::make('update')
            ->schema([
                TextInput::make('name')
                    ->required()
                    ->maxLength(100),
            ])
            ->action(UpdateProject::class),
    ]);

$timeline = Timeline::make()
    ->sources([
        History::record('projects')
            ->recoveryAction('update'),
    ]);
```

Place `$timeline` on the project subject. Use a fixed schema with one field per scalar attribute. Exclude the record key, layouts, relationships, collections, uploads and passwords. Keep numbers within JavaScript's safe integer range.

The user reviews retained values and chooses which to keep if a field changed again. Every action field must remain readable and editable with both saved and proposed values.

Pass `null` to `recoveryAction()` to make the history read-only again.

### Requiring approval to restore values

If the action [requires approval](../actions/approvals), confirmation requests approval instead of changing the record, unless the user may run the action directly. The request stores only the selected, retained changes. Reviewers need access to both the history and the request.

The requester confirms the approved values in the history. If any input to the action has changed, they need fresh approval. If [the reviewer applies changes](../actions/approvals#letting-the-reviewer-apply-changes), they resolve conflicts and confirm the restore instead. History records both people.

### Saving restored values in the handler

Filament validates the fields and passes the selected previous values and the latest saved values for all other inputs to the handler. As with `run()`, UI hooks and rate limits don't run. Enforce authorization and application rules in the handler.

Update the locked record once and [report writes that bypass model events](#reporting-writes-that-bypass-model-events). Both versions must satisfy `when()`.

Save the confirmed values exactly. Apart from automatic timestamps, changes to other fields cancel the restore. Use the history entry to identify the editor instead of updating `edited_by` in an observer.

The new `recovery` entry records the signed-in user as performer and the original entry's ID as its group. Restoring values doesn't undo external effects such as payments.

## Identifying the requester and the actor

When other writers can edit the same record, load it with `lockForUpdate()` inside the writing transaction so their edits can't appear in your change.

Wrap related writes in `Change::run()`. For example, a buyer may request an import that a background process performs:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Actor;
use Filament\History\Change;

function importProject(Project $project, User $buyer, string $batch, string $name): void
{
    Change::make('import')
        ->requestedBy($buyer)
        ->performedBy(Actor::process('project-import'))
        ->group($batch)
        ->reason('Updated the project from the supplier catalogue.')
        ->run(static function () use ($project, $name): void {
            $project->name = $name;
            $project->save();
        });
}
```

Use `Actor::agent('catalogue-assistant')` for an agent or `Actor::user($user)` for a person. In a worker, pass the original guard to `requestedBy($buyer, 'buyers')` or `Actor::user($user, 'buyers')`.

A panel form save records the signed-in user as the actor, with the source `panel`, unless it runs inside your own `Change`. Writes in `afterSave()` and other work after the commit aren't part of it. Filament never assumes the signed-in user did any other write.

An [approved action](../actions/approvals#running-an-approved-action) records its requester as the actor, with the source `approval` and the approval request ID as the group. [Restoring previous values](#restoring-previous-values) keeps the `recovery` source and original entry ID even after approval. When a [reviewer applies changes](../actions/approvals#letting-the-reviewer-apply-changes), Filament records the reviewer as the actor and the requester separately.

Reuse the group ID for writes from the same import. Everyone who can see any change in an entry can see its source, group, reason and attribution, so keep restricted values out of that information.

## Reporting writes that bypass model events

Filament observes `created`, `updated` and `deleted` events. It normally records changes after the outer transaction commits on the model's connection. Rolling back a savepoint discards its changes. A failure to store history after commit cannot undo the write.

When [restoring previous values](#restoring-previous-values), Filament saves the restored values and their history entry in the same transaction. If either fails, both roll back.

Quiet saves, mass updates and deletes, raw SQL and writes outside the application need an explicit report. For each affected record, pass only the changed attributes, with their values before and after the write:

```php
use App\Models\Project;
use Filament\Facades\FilamentHistory;

function renameProject(Project $project, string $name): void
{
    $before = ['name' => $project->getRawOriginal('name')];
    $project->name = $name;

    if ($project->saveQuietly()) {
        FilamentHistory::reportChange($project, $before, ['name' => $project->getRawOriginal('name')]);
    }
}
```

Report inside the writing transaction or after a successful commit. Omit an unavailable value from the corresponding array. Don't report an observed write a second time.
