---
title: Global search
---

## Introduction

Global search allows you to search across all of your resource records, from anywhere in the app.

<AutoScreenshot name="panels/resources/global-search" alt="Global search" />

## Setting global search result titles

To enable global search on your model, you must [set a title attribute](overview#record-titles) for your resource:

```php
protected static ?string $recordTitleAttribute = 'title';
```

This attribute is used to retrieve the search result title for that record.

> [!NOTE]
> Your resource does not need an Edit or View page to appear in global search results. Results can also link to table action modals, as explained in [Customizing global search result URLs](#customizing-global-search-result-urls).

You may customize the title further by overriding `getGlobalSearchResultTitle()` method. It may return a plain text string, or an instance of `Illuminate\Support\HtmlString` or `Illuminate\Contracts\Support\Htmlable`. This allows you to render HTML, or even Markdown, in the search result title:

```php
use Illuminate\Contracts\Support\Htmlable;

public static function getGlobalSearchResultTitle(Model $record): string | Htmlable
{
    return $record->name;
}
```

## Globally searching across multiple columns

If you would like to search across multiple columns of your resource, you may override the `getGloballySearchableAttributes()` method. "Dot notation" allows you to search inside relationships:

```php
public static function getGloballySearchableAttributes(): array
{
    return ['title', 'slug', 'author.name', 'category.name'];
}
```

## Adding extra details to global search results

Search results can display "details" below their title, which gives the user more information about the record. To enable this feature, you must override the `getGlobalSearchResultDetails()` method:

```php
public static function getGlobalSearchResultDetails(Model $record): array
{
    return [
        'Author' => $record->author->name,
        'Category' => $record->category->name,
    ];
}
```

In this example, the category and author of the record will be displayed below its title in the search result.

<AutoScreenshot name="panels/resources/global-search-details" alt="Global search with extra details" />

However, the `category` and `author` relationships will be lazy-loaded, which will result in poor results performance. To [eager-load](https://laravel.com/docs/eloquent-relationships#eager-loading) these relationships, we must override the `getGlobalSearchEloquentQuery()` method:

```php
public static function getGlobalSearchEloquentQuery(): Builder
{
    return parent::getGlobalSearchEloquentQuery()->with(['author', 'category']);
}
```

## Customizing global search result URLs

By default, global search results link to the [View page](viewing-records) if it exists and the user has [view permissions](viewing-records#authorization). Otherwise, they link to the [Edit page](editing-records) if it exists and the user has [edit permissions](editing-records#authorization).

If neither page is available to the user, Filament generates a URL to the resource's List page that targets the `view` table action if the user has view permissions, or the `edit` table action if they only have edit permissions. This default fallback requires a registered List (`index`) page with the corresponding table action configured to open a modal. Otherwise, you must provide a custom result URL. If the user has neither permission, the record is excluded from the results.

To customize this, you may override the `getGlobalSearchResultUrl()` method and return a route of your choice:

```php
public static function getGlobalSearchResultUrl(Model $record): string
{
    return UserResource::getUrl('edit', ['record' => $record]);
}
```

For [nested resources](nesting), you must override this method to provide a URL with the required parent record parameters. Nested resource records are excluded from global search results by default.

### Scoping nested resource results to their parent records

Global search only includes a nested resource if the user can access every parent resource, but it queries nested records using only the nested resource's own `getGlobalSearchEloquentQuery()`. It does not apply the `getRecordRouteBindingEloquentQuery()` that nested resource pages use to resolve each parent record. If a parent resource hides some of its records, results belonging to those parents still appear in global search, but their URLs fail to load. To avoid this, apply the parent resource's query to the nested records:

```php
use App\Filament\Resources\Courses\CourseResource;
use Illuminate\Database\Eloquent\Builder;

public static function getGlobalSearchEloquentQuery(): Builder
{
    return parent::getGlobalSearchEloquentQuery()
        ->whereIn('course_id', CourseResource::getRecordRouteBindingEloquentQuery()->reorder()->select('courses.id'));
}
```

If the parent resource is itself nested, constrain the parent query in the same way using the grandparent resource's query.

## Adding actions to global search results

Global search supports actions, which are buttons that render below each search result. They can open a URL or dispatch a Livewire event.

Actions can be defined as follows:

```php
use Filament\Actions\Action;

public static function getGlobalSearchResultActions(Model $record): array
{
    return [
        Action::make('edit')
            ->url(static::getUrl('edit', ['record' => $record])),
    ];
}
```

You can learn more about how to style action buttons [here](../actions/overview).

<AutoScreenshot name="panels/resources/global-search-actions" alt="Global search with actions" />

### Opening URLs from global search actions

You can open a URL, optionally in a new tab, when clicking on an action:

```php
use Filament\Actions\Action;

Action::make('view')
    ->url(static::getUrl('view', ['record' => $record]), shouldOpenInNewTab: true)
```

### Dispatching Livewire events from global search actions

Sometimes you want to execute additional code when a global search result action is clicked. This can be achieved by setting a Livewire event which should be dispatched on clicking the action. You may optionally pass an array of data, which will be available as parameters in the event listener on your Livewire component:

```php
use Filament\Actions\Action;

Action::make('quickView')
    ->dispatch('quickView', [$record->id])
```

## Limiting the number of global search results

By default, global search will return up to 50 results per resource. You can customize this on the resource class by overriding the `$globalSearchResultsLimit` property:

```php
protected static int $globalSearchResultsLimit = 20;
```

## Sorting global search results

By default, global search results are ordered alphabetically by resource name. You can customize this order by setting the `$globalSearchSort` property on your resource:

```php
protected static ?int $globalSearchSort = 3;
```

Resources with a lower sort value will appear before those with a higher sort value.

## Disabling global search

As [explained above](#setting-global-search-result-titles), global search is automatically enabled once you set a title attribute for your resource. Sometimes you may want to specify the title attribute while not enabling global search.

This can be achieved by disabling global search in the [configuration](../panel-configuration):

```php
use Filament\Panel;

public function panel(Panel $panel): Panel
{
    return $panel
        // ...
        ->globalSearch(false);
}
```

## Requiring resources to opt in to global search

By default, all resources with a [title attribute](#setting-global-search-result-titles) are included in global search results. If you'd prefer resources to explicitly opt in, you can use the `globalSearchResourceOptIn()` method in the [configuration](../panel-configuration):

```php
use Filament\Panel;

public function panel(Panel $panel): Panel
{
    return $panel
        // ...
        ->globalSearchResourceOptIn();
}
```

Now, only resources that explicitly set `$isGloballySearchable` to `true` will be included in global search results:

```php
protected static bool $isGloballySearchable = true;
```

Resources that do not declare this property will be excluded from global search, even if they have a title attribute set.

## Moving the global search to the sidebar

By default, the global search field is positioned in the topbar. If the topbar is disabled, it is added to the sidebar.

You can choose to always move it to the sidebar by passing a `position` argument to the `globalSearch()` method in the [configuration](../panel-configuration):

```php
use Filament\Enums\GlobalSearchPosition;
use Filament\Panel;

public function panel(Panel $panel): Panel
{
    return $panel
        // ...
        ->globalSearch(position: GlobalSearchPosition::Sidebar);
}
```

If the sidebar is [collapsible on desktop](../navigation/overview#collapsible-sidebar-on-desktop) with `sidebarCollapsibleOnDesktop()`, a search button is shown while it is collapsed. The button opens the sidebar to search, and the sidebar collapses again once the user leaves it. The [key bindings](#registering-global-search-key-bindings) do the same, including when the sidebar is fully collapsed with `sidebarFullyCollapsibleOnDesktop()`.

## Registering global search key bindings

The global search field can be opened using keyboard shortcuts. To configure these, pass the `globalSearchKeyBindings()` method to the [configuration](../panel-configuration):

```php
use Filament\Panel;

public function panel(Panel $panel): Panel
{
    return $panel
        // ...
        ->globalSearchKeyBindings(['command+k', 'ctrl+k']);
}
```

## Configuring the global search debounce

Global search has a default debounce time of 500ms, to limit the number of requests that are made while the user is typing. You can alter this by using the `globalSearchDebounce()` method in the [configuration](../panel-configuration):

```php
use Filament\Panel;

public function panel(Panel $panel): Panel
{
    return $panel
        // ...
        ->globalSearchDebounce('750ms');
}
```

## Configuring the global search field suffix

Global search field by default doesn't include any suffix. You may customize it using the `globalSearchFieldSuffix()` method in the [configuration](../panel-configuration).

If you want to display the currently configured [global search key bindings](#registering-global-search-key-bindings) in the suffix, you can use the `globalSearchFieldKeyBindingSuffix()` method, which will display the first registered key binding as the suffix of the global search field:

```php
use Filament\Panel;

public function panel(Panel $panel): Panel
{
    return $panel
        // ...
        ->globalSearchFieldKeyBindingSuffix();
}
```

<AutoScreenshot name="panels/resources/global-search-key-binding" alt="Global search field with key binding suffix" />

To customize the suffix yourself, you can pass a string or function to the `globalSearchFieldSuffix()` method. For example, to provide a custom key binding suffix for each platform manually:

```php
use Filament\Panel;
use Filament\Support\Enums\Platform;

public function panel(Panel $panel): Panel
{
    return $panel
        // ...
        ->globalSearchFieldSuffix(fn (): ?string => match (Platform::detect()) {
            Platform::Windows, Platform::Linux => 'CTRL+K',
            Platform::Mac => '⌘K',
            default => null,
        });
}
```

## Disabling search term splitting

By default, the global search will split the search term into individual words and search for each word separately. This allows for more flexible search queries. However, it can have a negative impact on performance when large datasets are involved. You can disable this behavior by setting the `$shouldSplitGlobalSearchTerms` property to `false` on the resource:

```php
protected static ?bool $shouldSplitGlobalSearchTerms = false;
```
