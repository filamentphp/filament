---
title: Nested resources
---

## Nesting a resource under its parent

When lessons are too complex to create and edit in a modal, give them their own resource nested under courses. Its pages, data and [API](api) routes then sit under each course, such as `/admin/courses/5/lessons/12/edit`, and only ever read or write that course's lessons.

Set `$parentResource` on the nested resource and register both resources on the panel:

```php
namespace App\Filament\Resources\Lessons;

use App\Filament\Resources\Courses\CourseResource;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;

class LessonResource extends Resource
{
    protected ?string $parentResource = CourseResource::class;

    public function getPages(): array
    {
        return [
            'index' => ListRecords::route('/'),
            'create' => CreateRecord::route('/create'),
            'edit' => EditRecord::route('/{record}/edit'),
        ];
    }
}
```

Filament infers the `lessons` relationship on the course model and the `course` relationship on the lesson model, and names the route parameter `{course}`. The relationship must be has-many or many-to-many, with that return type declared on the method. Through a many-to-many relationship, the API can also [send](../actions/relationships#sending-pivot-attributes-through-the-api) and [read](../actions/relationships#reading-pivot-attributes-through-the-api) pivot values, such as a member's role.

[Agent resource tools](../panels/agents#offering-resource-tools) on lessons take the course's key as their `course` argument and read and write only that course's lessons.

A nested resource doesn't appear in the navigation. New lessons, including imported ones, are saved through the course's `lessons` relationship. A lesson stays in its course whatever course the submitted data names, and a save that moves it elsewhere, such as from an `after()` hook, is refused.

## Linking to nested pages

Pass the parent record to `getUrl()` as a parameter named after the route parameter. For example, link to a course's lessons from its edit page:

```php
use App\Models\Course;
use App\Models\Lesson;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;

$courses = Resource::make(Course::class);

$lessons = Resource::make(Lesson::class)
    ->parentResource($courses)
    ->pages([
        'index' => ListRecords::route('/'),
    ]);

$courses->pages([
    'edit' => EditRecord::route('/{record}/edit')
        ->headerActions([
            Action::make('lessons')
                ->url(static fn (Course $record): string => $lessons->getUrl(parameters: ['course' => $record])),
        ]),
]);
```

On a nested page, Filament fills in the current parent, so `getUrl('edit', ['record' => $lesson])` links to a lesson under the same course.

The breadcrumbs and redirects lead to the nested list. Without access to it, they lead to the parent's relation page. Redirects then fall back to the parent's view or edit page, then its list.

## Authorizing nested resources

Filament checks [resource access](overview#authorizing-resource-access) and `view()` on every ancestor record before each request, then authorizes the nested record separately. Access to a course grants nothing on its lessons, and access to a lesson requires access to its course.

A missing course, or a lesson that belongs to another course, returns a 404 response. A course the user can't view returns a 403 response.

Read the verified course in a callback with `$lessons->getParentRecord()`. On a nested request without one, it returns a 404 response.

## Customizing the relationship names

Override `getParentResourceRegistration()` instead of setting `$parentResource` when the relationships don't follow the naming convention:

```php
use App\Filament\Resources\Courses\CourseResource;
use Filament\Resources\ParentResourceRegistration;

public function getParentResourceRegistration(): ?ParentResourceRegistration
{
    return ParentResourceRegistration::make(CourseResource::class)
        ->relationship('units')
        ->inverseRelationship('syllabus');
}
```

The inverse relationship also names the route parameter, `{syllabus}` here. You may omit either call to keep its default.

For a resource [defined inline](overview#defining-a-resource-inline), pass the parent resource or its registration to `parentResource()`:

```php
use App\Models\Course;
use App\Models\Lesson;
use Filament\Resources\Resource;

$courses = Resource::make(Course::class);

$lessons = Resource::make(Lesson::class)
    ->parentResource($courses->asParent()->relationship('units'));
```

## Linking to a relation page

The parent's relation page is the page registered under the kebab-cased relationship name, such as `lessons`. To link breadcrumbs and redirects to another parent page instead of the nested list, pass its key to `page()`:

```php
use App\Filament\Resources\Courses\CourseResource;
use Filament\Resources\ParentResourceRegistration;

public function getParentResourceRegistration(): ?ParentResourceRegistration
{
    return ParentResourceRegistration::make(CourseResource::class)
        ->page('manageLessons');
}
```

A parent record page can't share the nested list's path. For example, register a `lessons` relation page at `/{record}/lessons` only when the lesson resource has no list page.

## Listing nested records on the parent's page

[Embed](../schemas/embedding) the nested resource's table on a course's record page to list that course's lessons:

```php
use App\Models\Course;
use App\Models\Lesson;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Resource;

$courses = Resource::make(Course::class);

$lessons = Resource::make(Lesson::class)
    ->parentResource($courses);

$courses->pages([
    'edit' => EditRecord::route('/{record}/edit')
        ->content([
            $lessons->getTable(),
        ]),
]);
```

## Nesting a resource in a tenant panel

On a [tenant panel](../panels/tenancy), a nested resource is scoped to the current tenant as well as to its parent. When its model only reaches the tenant through its parent, disable its own tenant scope. The parent's scope still keeps its records in the tenant:

```php
use App\Models\Project;
use App\Models\Task;
use Filament\Resources\Resource;

$projects = Resource::make(Project::class);

$tasks = Resource::make(Task::class)
    ->parentResource($projects)
    ->scopeToTenant(false);
```

## Nesting a data source resource

A resource [backed by a data source](data-sources#using-a-source-as-a-resource) may be nested under a model-backed resource. Request `$parentRecord` in each read and write callback and limit the service request to that parent's records. Filament refuses to register a nested source that doesn't request it in every callback:

```php
use App\Models\Course;
use Filament\Resources\DataSource;
use Filament\Resources\Resource;
use Illuminate\Support\Facades\Http;

$courses = Resource::make(Course::class);

$source = DataSource::make('recordings')
    ->records(static fn (?array $keys, Course $parentRecord): array => Http::get('https://example.com/recordings', [
        'course' => $parentRecord->getKey(),
        'ids' => $keys,
    ])->throw()->json());

$recordings = Resource::fromSource($source)
    ->parentResource($courses);
```

Filament verifies access to the course before calling the source. The route parameter is named after the parent model, `{course}` here.

## Searching nested records

A [globally searchable](global-search) nested resource returns results only on pages under a parent, such as its own pages or the parent's record pages. It searches that parent's records and links to them under it.
