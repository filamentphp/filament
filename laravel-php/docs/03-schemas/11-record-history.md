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

An [approved action](../actions/approvals#running-an-approved-action) records its requester as the actor, with the source `approval` and the approval request ID as the group. When a [reviewer applies changes](../actions/approvals#letting-the-reviewer-apply-changes), Filament records the reviewer as the actor and the requester separately.

Reuse the group ID for writes from the same import. Everyone who can see any change in an entry can see its source, group, reason and attribution, so keep restricted values out of that information.

## Reporting writes that bypass model events

Filament observes `created`, `updated` and `deleted` events. It records changes after the outer transaction commits on the model's connection. Rolling back a savepoint discards its changes. A failure to store history after commit cannot undo the write.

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
