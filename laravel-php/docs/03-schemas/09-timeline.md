---
title: Timeline
---

## Showing activity

Add a `Timeline` to a page or modal schema. Pass one or more sources to `sources()`. Filament shows the newest entries first, breaking ties by source key and then entry ID.

To show changes to a saved record, use the [record history](record-history) source. Its source key for [links to entries](../../../ui/docs/02-pages-and-schemas.md#rendering-a-timeline) is `history`.

```php
use App\Filament\ProjectUpdates;
use Filament\Schemas\Components\Timeline;

Timeline::make()
    ->sources([app(ProjectUpdates::class)]);
```

The default component key is `timeline`. Use `key('projectActivity')` to distinguish two timelines in the same schema.

## Defining a source

Implement `TimelineSource` to return a page of entries. Application sources use the `text` renderer, which displays `data.text` as plain text. For example, you can show when the current project opened:

```php
namespace App\Filament;

use App\Models\Project;
use Filament\Context;
use Filament\Schemas\Contracts\TimelineSource;
use Filament\Schemas\TimelinePage;

class ProjectUpdates implements TimelineSource
{
    public function getKey(): string
    {
        return 'projects';
    }

    public function getType(): string
    {
        return 'text';
    }

    public function getMethods(): array
    {
        return [];
    }

    public function getPage(Context $context, ?string $cursor, ?string $focus): ?TimelinePage
    {
        $project = $context->getSubject();

        if (! $project instanceof Project || ! $context->request->user()?->can('view', $project)) {
            return null;
        }

        return new TimelinePage([
            [
                'id' => 'opened',
                'occurredAt' => $project->getAttribute('created_at')->toISOString(),
                'data' => ['text' => 'Project opened'],
            ],
        ]);
    }
}
```

Each source must check the current viewer's access to its [subject](../forms/subjects) and every value it returns. Return `null` to omit a source or `new TimelinePage([])` to show an empty one.

Give each source a unique nonempty key without colons. Use a stable string ID within each source and UTC timestamps with six fractional digits and a trailing `Z`.

## Loading older entries

Pass `nextCursor` to `TimelinePage` when more entries are available. Filament passes it back as `$cursor` when the viewer requests older activity. A link to an entry passes its ID as `$focus` to that source. Treat both as untrusted input and look up entries only within the viewer's current scope.

If the record or the viewer's access can change between requests, pass a stable string identifying that scope in `props: ['scope' => $scope]`. When it changes, Filament discards previously loaded entries and requests the first page again.

## Adding server methods

Return [component methods](custom-components#adding-server-methods) from `getMethods()` using `Method::make()` for reads and `Method::write()` for writes. Filament prefixes each name with the source key, so a method named `details` on the `projects` source is called as `projects:details` on the timeline.

Disabling the timeline or a component around it blocks write methods but still allows reads, including loading older entries.

Authorize each method separately, even when `getPage()` omits the source.
