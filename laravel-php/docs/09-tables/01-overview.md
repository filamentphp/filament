---
title: Overview
---

## Introduction

A table displays records from a [resource](../resources/overview), a [query](#displaying-records-from-a-query) or a [callback](#supplying-your-own-records). Use `columns()` to choose which values to display and in which order:

```php
namespace App\Filament\Resources\Projects;

use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProjectResource extends Resource
{
    public function configureTable(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->sortable(),
                TextColumn::make('status'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(['open' => 'Open', 'closed' => 'Closed']),
            ])
            ->defaultSort('name')
            ->paginated([10, 25]);
    }

    public function getLists(): array
    {
        return [
            'active' => RecordList::make()
                ->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))
                ->defaultPaginationPageOption(25),
        ];
    }
}
```

This example lets every caller read all projects. [Restrict the resource](../resources/overview#restricting-records) to the records the caller may see.

Use a [text column](text-column) to format values, an [icon column](icon-column) to show a status or boolean as an icon, a [color column](color-column) to show color swatches, and an [image column](image-column) to show avatars and thumbnails. To let users change values directly in the table, use a [checkbox column](checkbox-column) for a boolean or a [select column](select-column) to choose from options.

You may [group rows](grouping) by a shared value, such as a status, customer or date.

## Displaying a resource table

[Add a list page](../resources/listing-records) before [registering the resource](../resources/overview#registering-a-resource-on-a-panel), or place its `getTable()` on a [custom page](../panels/pages). To display a [named list](../resources/overview#defining-named-lists), use `getTableForList()`:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Page;

Page::make('overview')
    ->content([
        ProjectResource::make()
            ->getTableForList('active'),
    ]);
```

The resource fills the table's `query()` with the list's records from the resource registered on the current panel, so that panel's restrictions and tenancy apply. If the panel has no resource with the same slug and class, the read fails. Use `$panel->getResource(ProjectResource::class)` to retrieve the registered resource.

Naming a list doesn't add a page or tab. The default list's table uses the resource slug as its key, and a named list's table adds a colon and the list name, such as `projects:active`. Use `key('active-projects')` to set another key, such as to show the same list twice on one page.

The returned table is an ordinary table, so a page may change any of its settings. Replacing its `query()` replaces the resource's records.

### Inferring resource attributes and lists

Unless you declare [attributes](../resources/overview#restricting-attributes), the resource's bound columns supply the readable attributes for both `find()` and `paginate()`. An explicit declaration, even an empty array or a callback, replaces that inference.

The bound column names also supply the default `only()` selection for `paginate()`. If you declare `budget` for individual lookups but leave it out of the table, add it to `only()` to include it in a list. The [HTTP API](../resources/api) uses the resource's declared attributes independently of the table.

On a resource instance, `table()` supplies the table that `configureTable()` receives. `configureList()` receives a fresh copy of the explicit `list()` settings, with table defaults applied only for table and direct reads. Named lists inherit the result.

### Displaying data from relationships

Use dot notation to display a single value from a `BelongsTo` or `HasOne` relationship, or a list of values from a `HasMany`, `BelongsToMany` or `MorphToMany` relationship. On a [query table](#displaying-records-from-a-query), define the columns directly:

```php
use App\Models\Project;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->query(Project::query())
    ->columns([
        TextColumn::make('owner.name')->searchable(),
        TextColumn::make('tasks.title'),
        TextColumn::make('tasks_count')->counts('tasks'),
    ]);
```

Declare each relationship's return type and scope it to the records the caller may see.

A list holds one value per related record, including blank ones, so a [`state()` callback](#loading-attributes-for-a-calculation) can pair fields of the same record. Text columns leave blank items out.

On a resource table, also list the direct relationships the caller may read using `relationships()`. Other related columns stay blank:

```php
use App\Models\Project;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Resource::make(Project::class)
    ->relationships(['owner', 'tasks'])
    ->table(Table::make()
        ->columns([
            TextColumn::make('name'),
            TextColumn::make('owner.name'),
            TextColumn::make('tasks.title'),
            TextColumn::make('tasks_count')
                ->counts('tasks'),
        ]));
```

For example, if `editors()` uses `wherePivot('role', 'editor')`, both `editors.name` and `counts('editors')` include only editors of the current project.

If you set `attributes()` explicitly, include `owner.name`, `tasks.title` and `tasks_count` in the allowed attributes. These display values don't appear in `find()` or `paginate()`.

The HTTP API reads `tasks_count` from the model independently of the table. If it's only a table aggregate, exclude it from lists and lookups with the [API's `only()`](../resources/api#choosing-attributes-and-lists).

<DynamicSetting language="php" methods="relationships()" expressions="none" />

#### Counting relationships

`counts('tasks')` or `counts(['tasks'])` counts tasks without loading them. To count only open tasks, pass a query callback keyed by the relationship name:

```php
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;

TextColumn::make('open_tasks_count')
    ->counts([
        'tasks' => static fn (Builder $query) => $query->where('open', true),
    ]);
```

You can use the same callback with `exists()`, `sum()`, `avg()`, `min()` and `max()`. Its conditions apply in addition to the relationship's own constraints and tenant scope.

#### Determining relationship existence

Use `exists('tasks')` to check whether the project has any tasks.

#### Aggregating relationships

Use `avg()`, `max()`, `min()` or `sum()` to summarize a column. Each column displays one aggregate, and the last call replaces the previous one:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('tasks_sum_hours')
    ->sum('tasks', 'hours');
```

You may allow `tasks_sum_hours` in `attributes()` without listing `tasks.hours`. If you declare `tasks.hours` too, Filament omits the summary when that attribute or its group is unreadable, or the attribute has an `authorizeView()` callback.

<DynamicSetting language="php" methods="counts() exists() avg() max() min() sum()" expressions="none" />

### Filtering and sorting records

`filters()` displays a select for a [`SelectFilter`](select-filters) and a text input for `TextFilter`. Use [a custom filter](filters) for a checkbox, toggle or form. The controls keep their state separate from a surrounding form.

The resource's table settings also define its [filters, sorting](../resources/overview#filtering-and-sorting-a-list) and [page sizes](../resources/overview#setting-the-page-size) for `paginate()`. Changing them on a page's table affects only that table.

By default, users open **Filters** and choose **Apply filters** to update the table. You may [change the layout](filters#positioning-filters) or [apply changes immediately](filters#applying-filters-as-users-edit).

When the table or its surrounding layout refreshes, Filament keeps the current page, page size, sort, applied filters and unfinished filter edits. If the current page disappears, Filament loads the last remaining page, or the first page when there's no total. If the server rejects the table settings, Filament restores the initial settings.

`sortable()` makes the column sortable in the table. Use `sortable(false)` on the column to hide sorting in the table.

### Sorting by related values

Use `sortable()` to order records by a related value or an aggregate:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('owner.name')
    ->sortable();

TextColumn::make('tasks_count')
    ->counts('tasks')
    ->sortable();
```

For a list such as `tasks.title`, Filament uses the lowest readable value in both directions. Related sorts apply to tables and their exports, not to `paginate()` or the HTTP API. Use counted or simple pagination.

On `owner.name`, `sortable(['last_name', 'first_name'])` orders by the owner's last and first names. Allow both `owner.last_name` and `owner.first_name` if you declare resource attributes.

### Customizing how a column sorts

Pass an array to `sortable()` to sort by several database columns in order:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('status')
    ->sortable(['status', 'name']);
```

You may also pass a query to `sortable()`:

```php
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;

TextColumn::make('status')
    ->sortable(query: static fn (Builder $query, string $direction) => $query
        ->orderBy('status', $direction)
        ->orderBy('name'));
```

To reuse an ordering, define a [named sort](../resources/overview#defining-a-named-sort) on the resource list or the table. A matching column uses it unless you give the column its own sort fields or query. If no column matches, users can choose it from **Sort by**.

Use `defaultSort('status_then_name', 'desc')` on the table to apply that ordering until the user selects another sort.

With cursor pagination, you may map a column to one stored model field, such as `sortable(['name'])`. For multiple fields, custom queries or named sorts, use counted or simple pagination instead.

### Using simple pagination

By default, Filament counts the matching records and displays numbered pages. Use `PaginationMode::Simple` to skip the count and show **Previous** and **Next** instead:

```php
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;

Table::make()
    ->paginationMode(PaginationMode::Simple);
```

### Using cursor pagination

Simple pagination still skips the records on earlier pages. To start at the last record you saw, use `PaginationMode::Cursor` and index the sort column and primary key together:

```php
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;

Table::make()
    ->paginationMode(PaginationMode::Cursor);
```

<DynamicSetting language="php" methods="paginationMode()" expressions="none" />

Pass `PaginationMode::Default` to count records or `null` to clear the current setting and restore the [inherited mode](../resources/overview#choosing-a-pagination-mode).

## Reordering records

Use `reorderable()` to let signed-in users drag records into order. Pass the name of an integer column to store the position. To display that order outside reordering mode, use `defaultSort()`:

```php
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->columns([
        TextColumn::make('sort'),
        TextColumn::make('name'),
    ])
    ->reorderable('sort')
    ->defaultSort('sort');
```

Choose **Reorder records** to start. Drag a handle or click it to move a record up or down. With a handle focused, press Space to pick up the record, use the arrow keys to move it, then press Space to drop it or Escape to cancel.

Each move saves immediately. **Finish reordering records** restores the previous sort and grouping.

Filament numbers the full list from 1. Pass `direction: 'desc'` to put the highest position first, or `null` as the column to remove reordering.

### Authorizing reordering

Use the model policy's `reorder()` method to control who can reorder records. You may further restrict access on the resource with `authorizeReorderUsing()`, or on a table with the second argument to `reorderable()` or `authorizeReorder()`:

```php
use App\Models\User;
use Filament\Tables\Table;

Table::make()
    ->reorderable('sort')
    ->authorizeReorder(static fn (User $user): bool => $user->can('prioritize-projects'));
```

<DynamicSetting language="php" methods="reorderable() authorizeReorder()" expressions="none" />

Filament reloads the records in the current scope before saving. It rejects the entire move if the order has changed or the user can't view and update every record in it.

### Enabling pagination while reordering

By default, reordering shows all matching records. Use `paginatedWhileReordering()` to restrict moves to the current page. Cursor pagination switches to simple pagination while reordering:

```php
use Filament\Tables\Table;

Table::make()
    ->reorderable('sort')
    ->paginatedWhileReordering();
```

<DynamicSetting language="php" methods="paginatedWhileReordering()" expressions="none" />

Filters, searches and tabs stay active. When reordering a subset, Filament reuses its positions and leaves other records alone. For example, dragging a record from position 12 to the top of a filtered list with positions 4, 8 and 12 leaves position 6 unchanged. Give each record a distinct integer position.

### Customizing the reorder trigger action

Use `reorderRecordsTriggerAction()` to customize the button that starts and finishes reordering:

```php
use Filament\Actions\Action;
use Filament\Tables\Table;

Table::make()
    ->reorderable('sort')
    ->reorderRecordsTriggerAction(static fn (Action $action, bool $isReordering): Action => $action
        ->button()
        ->label($isReordering ? 'Done' : 'Prioritize'));
```

### Customizing how the order is saved

To replace the default update, register a [shared action without a record](../actions/overview#registering-an-action-without-a-record) on your resource. Give its handler an `__invoke(User $user, array $data)` method, then pass the action to `reorderRecordsUsing()` in `configureTable()`:

```php
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ProjectResource extends Resource
{
    public function configureTable(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('name')])
            ->reorderable('sort')
            ->reorderRecordsUsing($this->getAction('prioritize'));
    }
}
```

The handler receives the displayed keys in `$data['order']` and their new integer positions at the same indexes in `$data['positions']`. You can call the same action outside the table with `$projects->getAction('prioritize')->run(data: ['order' => ['8', '3'], 'positions' => [1, 2]])`. Authorize and validate the input in the handler for callers outside the table.

Use `beforeReordering()` and `afterReordering()` to run code around either save. Both callbacks receive the new list of keys as `array $order`. For model queries, an exception in either hook rolls back the transaction.

Pass `null` to `beforeReordering()`, `afterReordering()`, `reorderRecordsUsing()` or `reorderRecordsTriggerAction()` to remove that customization.

With [custom records](#supplying-your-own-records), supply a save action and restrict the records to those the user can change. When `bool $isReordering` is `true`, return records in the requested order, including their positions for partial lists.

When `bool $isPaginated` is `true`, return a paginator using `$page` and `$recordsPerPage` from your `records()` callback. Otherwise, return all matches.

## Arranging columns

Use a [responsive layout](layout) to stack values on mobile, arrange columns side by side or collapse extra details.

## Searching records

Use `searchable()` on a column to include it in the table search. Pass `isIndividual: true` to add a search field below its heading. Use `isGlobal: false` to search that column only from its own field:

```php
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->columns([
        TextColumn::make('number')
            ->searchable(isIndividual: true),
        TextColumn::make('city')
            ->searchable(),
        TextColumn::make('status')
            ->searchable(isIndividual: true, isGlobal: false),
    ]);
```

<DynamicSetting language="php" methods="searchable()" expressions="none" />

Each search must match, along with any filters. Changing a search returns to the first page in the current order. The table keeps searches when it refreshes. Users can remove each search separately in the toolbar.

Configure [API searches](../resources/api#searching-and-sorting-by-attribute) separately. To prevent searches from revealing a hidden value, [deny access to its attribute](../resources/attributes#restricting-access-to-an-attribute) without a record too.

### Searching related values

Use `searchable()` on a [related column](#displaying-data-from-relationships) to match any readable value in a list or the result of an aggregate:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('tasks.title')
    ->searchable();

TextColumn::make('tasks_count')
    ->counts('tasks')
    ->searchable(isIndividual: true, isGlobal: false);
```

On `owner.name`, `searchable(['email'])` searches `owner.email`. Scope the relationship to records the caller may search.

An `authorizeView()` callback on a related attribute disables built-in search and sorting for that value. For access that depends only on the caller, use `relationships()` or `readable()` instead.

### Searching other database columns

Pass a column name or an array to search different values from the one displayed. Use `searchable()` on the table to include additional columns without displaying them:

```php
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->columns([
        TextColumn::make('name')
            ->searchable(['first_name', 'last_name']),
    ])
    ->searchable(['email']);
```

Use `searchable(false)` on the table to disable the general search while keeping individual searches.

### Searching for a phrase

Each word must match at least one of the searchable values. Users may quote a phrase, such as `"New York"`. `%` and `_` match literally. Each field accepts up to 1,000 characters. With more than 50 words, Filament matches the entire search as one phrase.

Use `splitSearchTerms(false)` to always match the whole phrase. Individual searches inherit this setting unless you use `splitIndividualSearchTerms()` on the column:

```php
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->columns([
        TextColumn::make('name')
            ->searchable(isIndividual: true)
            ->splitIndividualSearchTerms(),
    ])
    ->splitSearchTerms(false);
```

<DynamicSetting language="php" methods="splitSearchTerms() splitIndividualSearchTerms()" expressions="none" />

### Customizing the search query

Use the `query` argument to match each word differently for one column. You may also pass a callback alongside additional columns in the table's `searchable()` array:

```php
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;

TextColumn::make('number')
    ->searchable(query: static fn (Builder $query, string $search) => $query->where('number', $search));
```

To replace the entire general search, use `searchUsing()`. It receives the unsplit search, leaving individual searches and filters in place. For example, with a full-text index on `description`:

```php
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

Table::make()
    ->searchable()
    ->searchUsing(static fn (Builder $query, string $search) => $query->whereFullText('description', $search));
```

Only search values the user may access in your custom query.

### Customizing the search input

Use `searchPlaceholder()` to change the general search placeholder. `searchDebounce()` changes the delay after typing from 500 milliseconds:

```php
use Filament\Tables\Table;

Table::make()
    ->searchPlaceholder('Search orders')
    ->searchDebounce(750);
```

Use `searchOnBlur()` to wait until the user leaves a field instead. Pressing Enter searches immediately.

<DynamicSetting language="php" methods="searchPlaceholder() searchDebounce() searchOnBlur()" expressions="none" />

## Refreshing live lists

[Observe the resource model](../schemas/realtime#observing-model-changes) and enable `realtime()` on each table that should refresh. This example assumes the resource defines `open` and `closed` lists filtered by status. When a project closes, both lists refresh their records and counts, even if the project was on another page or the closed list was empty:

```php
use Filament\Resources\Resource;

function projectLists(Resource $projects): array
{
    return [
        $projects->getTableForList('open')
            ->realtime(),
        $projects->getTableForList('closed')
            ->realtime(),
    ];
}
```

Filament rechecks access to the resource list on subscription and refresh. Subscribers can tell when the model changes within their tenant, even for records they can't see. Shared resources expose model-wide activity.

Automatic tenant routing requires a direct relationship to the tenant's primary key. Load the tenant key before updating or deleting a record so Filament can notify the original tenant.

For [custom records](#supplying-your-own-records), include the tenant ID in the application-wide subject key. Use `subjectKey('shipments.7')` if everyone with access to the page may know when tenant 7's shipments change.

Otherwise, check access in `subjectKey()`. In either case, return only authorized records from `records()`:

```php
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

function shipments(Closure $loadShipments): Table
{
    return Table::make()
        ->key('shipments')
        ->columns([TextColumn::make('status')])
        ->records($loadShipments)
        ->subjectKey(static function (): string {
            Gate::authorize('view-shipments', 7);

            return 'shipments.7';
        })
        ->realtime();
}
```

Once the changes are available, call `FilamentRealtime::broadcastChange('shipments.7')` [with the same key](../schemas/realtime#refreshing-data-from-an-api). A separate count or summary can listen to the same key. For sources without change notifications, use [polling](../schemas/polling) instead.

Filament combines nearby changes and refreshes on reconnect. If the connection drops or a refresh fails temporarily, users see an [out-of-date notice](../schemas/realtime#recovering-missed-updates) and can choose **Try again** without losing the previous results. Filament removes the list if access is refused.

## Adding a heading and description

Use `heading()` to name the table and `description()` to add supporting text. The heading defaults to an `h2`. If the table sits inside a section with an `h2`, use `headingLevel()` to make it an `h3`:

```php
use Filament\Schemas\HeadingLevel;
use Filament\Tables\Table;

Table::make()
    ->heading('Open tasks')
    ->description('Tasks awaiting review.')
    ->headingLevel(HeadingLevel::H3);
```

<DynamicSetting language="php" methods="heading() description() headingLevel()" expressions="browser" />

You may also add [actions to the header or toolbar](actions#adding-actions-to-the-header).

## Replacing the header and footer

Use `header()` to replace everything above the records, or `footer()` to replace the pagination area below them. Each accepts a schema of ordinary components and table controls. Use `Toolbar` to arrange controls in a row:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Text;
use Filament\Tables\Components\HeaderActions;
use Filament\Tables\Components\Heading;
use Filament\Tables\Components\Pagination;
use Filament\Tables\Components\Search;
use Filament\Tables\Components\Toolbar;
use Filament\Tables\Table;

Table::make()
    ->heading('Open tasks')
    ->searchable(['name'])
    ->headerActions([
        Action::make('create')
            ->url('/tasks/create'),
    ])
    ->header([
        Toolbar::make([
            Heading::make(),
            HeaderActions::make(),
        ])->alignBetween(),
        Toolbar::make([Search::make()]),
    ])
    ->footer([
        Text::make('Only open tasks are listed.'),
        Pagination::make(),
    ]);
```

<DynamicSetting language="php" methods="header() footer()" expressions="none" />

If the table is inside a form, use an action with a modal form to collect input. The header and footer can't contain a nested form or fields bound to the surrounding form.

`Heading` includes the description. You may also place `ToolbarActions`, `SelectionIndicator`, `ReorderRecordsTrigger`, `ReorderingIndicator`, `Grouping`, `Sorting`, `FilterIndicators` and `ColumnManager` from `Filament\Tables\Components`. Each control appears only when the table can use it. Pass `[]` to hide an area or `null` to restore its default layout.

## Customizing headings

Filament generates each column heading from its name. For example, `tasks_count` becomes “Tasks count” and `owner.name` uses the relationship name, “Owner”.

Use `label()` to change a column heading and `emptyStateHeading()` to replace the empty state's heading. It defaults to “No records”, or “No” followed by the resource's plural model label, such as “No projects”:

```php
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->columns([
        TextColumn::make('name')
            ->label('Project'),
    ])
    ->emptyStateHeading('No projects found');
```

<DynamicSetting language="php" methods="label()" expressions="server" />

<DynamicSetting language="php" methods="emptyStateHeading()" expressions="none" />

## Adding a header tooltip

Use `headerTooltip()` to explain a column heading on hover and keyboard focus:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('risk')
    ->headerTooltip('From 0 (safe) to 100 (likely to default)');
```

<DynamicSetting language="php" methods="headerTooltip()" expressions="none" />

## Aligning column content

### Horizontally aligning column content

Use `alignStart()`, `alignCenter()` or `alignEnd()` to align a column's heading and cells. Start and end follow the reading direction, so `alignEnd()` aligns right in English and left in Arabic:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('total')
    ->money('EUR')
    ->alignEnd();
```

You may also pass an `Alignment` to `alignment()`. `alignLeft()`, `alignRight()`, `alignJustify()` and `alignBetween()` are available too:

```php
use Filament\Alignment;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('total')
    ->alignment(Alignment::End);
```

<DynamicSetting language="php" methods="alignment()" expressions="none" />

### Vertically aligning column content

Cells are vertically centered by default. Use `verticallyAlignStart()` or `verticallyAlignEnd()` to align them to the top or bottom of their row, or pass a `VerticalAlignment` to `verticalAlignment()`:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('name')
    ->verticallyAlignStart();
```

<DynamicSetting language="php" methods="verticalAlignment()" expressions="none" />

Both alignments apply to the whole column, so their callbacks receive the `$column` and `$table` but not a record.

## Allowing column headings to wrap

Headings stay on one line by default. Use `wrapHeader()` to let a long heading wrap onto several lines:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('risk')
    ->label('Default risk score')
    ->wrapHeader();
```

<DynamicSetting language="php" methods="wrapHeader()" expressions="none" />

## Controlling the width of columns

Columns take as much space as they need by default. Use `grow()` to let a column take the table's spare width:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('notes')
    ->grow();
```

You may also set a column's width with any CSS length. An integer is in pixels:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('status')
    ->width('1%');
```

<DynamicSetting language="php" methods="grow() width()" expressions="none" />

A column with a width doesn't grow. Like the alignment, `width()`, `grow()`, `wrapHeader()` and `headerTooltip()` apply to the whole column here, so their callbacks receive no record.

## Grouping columns

Use a `ColumnGroup` to show several adjacent columns under one heading. The first argument is the group's heading and the second holds its columns:

```php
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->columns([
        TextColumn::make('number'),
        ColumnGroup::make('Amounts', [
            TextColumn::make('subtotal')->money('EUR'),
            TextColumn::make('tax')->money('EUR'),
            TextColumn::make('total')->money('EUR'),
        ]),
        TextColumn::make('status'),
    ]);
```

When users hide some of a group's columns, the heading spans the rest, and it disappears when none are shown.

You may also align the group's heading and let it wrap. To improve the multi-line fluency of the API, you may pass the columns to `columns()` instead:

```php
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\TextColumn;

ColumnGroup::make('Amounts')
    ->columns([
        TextColumn::make('subtotal'),
        TextColumn::make('total'),
    ])
    ->alignCenter()
    ->wrapHeader();
```

<DynamicSetting language="php" methods="label() alignment() wrapHeader()" expressions="none" />

A [responsive layout](layout) and a table [stacked on mobile](layout#stacking-columns-on-mobile) have no headings there, so they list a group's columns without the group and ignore column alignment, widths, heading wrapping and header tooltips.

## Allowing users to manage columns

### Toggling column visibility

Use `toggleable()` to let users show or hide a column from the **Columns** menu. Columns with a blank label don't appear in the menu:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('status')
    ->toggleable();
```

Hiding a column doesn't restrict access to its data. If users hide the column they're sorting by, they can still change or clear that sort.

#### Making toggleable columns hidden by default

Pass `isToggledHiddenByDefault: true` to hide the column by default. You may also call `toggledHiddenByDefault()` after `toggleable()`:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('created_at')
    ->toggleable(isToggledHiddenByDefault: true);
```

<DynamicSetting language="php" methods="toggleable() toggledHiddenByDefault()" expressions="server" />

### Reordering columns

Use `reorderableColumns()` to let users drag columns or move them with the up and down buttons. A [column group](#grouping-columns) moves as one, and its columns move only within it. Each column needs a label, including columns users can't hide:

```php
use Filament\Tables\Table;

Table::make()
    ->reorderableColumns();
```

<DynamicSetting language="php" methods="reorderableColumns()" expressions="none" />

### Live column manager

By default, users confirm their changes with **Apply columns**. Use `deferColumnManager(false)` to apply each change immediately:

```php
use Filament\Tables\Table;

Table::make()
    ->reorderableColumns()
    ->deferColumnManager(false);
```

**Reset** always restores the default visibility and order immediately. Use `columnManager(false)` to hide the menu or `columnManager(null)` to let Filament show it automatically for toggleable or reorderable columns.

<DynamicSetting language="php" methods="deferColumnManager() columnManager()" expressions="none" />

### Disabling column persistence in the user's session

Filament remembers each user's applied changes for that table in their session. To keep changes only for the current visit, use `persistColumnsInSession(false)`:

```php
use Filament\Tables\Table;

Table::make()
    ->reorderableColumns()
    ->persistColumnsInSession(false);
```

<DynamicSetting language="php" methods="persistColumnsInSession()" expressions="none" />

## Customizing the empty state

Use `emptyState()` to customize the [empty state](../schemas/empty-states) shown when the table has no records. The callback receives the table's default `EmptyState`, including the heading set by `emptyStateHeading()`:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Schemas\Components\EmptyState;

ProjectResource::make()
    ->getTable()
    ->emptyState(static fn (EmptyState $emptyState): EmptyState => $emptyState
        ->heading('No matching projects')
        ->description('Try changing the filters.'));
```

To replace the empty state, return another schema component from the callback or pass it directly:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Schemas\Components\Text;

ProjectResource::make()
    ->getTable()
    ->emptyState(Text::make('No matching projects.'));
```

If the table is inside a form, use an action with a modal form to collect input. The empty state can't contain a nested form or fields bound to the surrounding form.

Use `emptyState(null)` to remove a customization and restore the resource or table default.

## Formatting a column

A [text column](text-column) formats dates, numbers and money, shows badges, icons, descriptions and placeholders, limits long text and lets users copy values:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('price')
    ->money('EUR', divideBy: 100);
```

Formatting changes only what the cell displays. Sorting, searching and filtering still use the stored value.

## Calculating column state

Use `state()` to display a fixed value or calculate one from the record. A calculated column doesn't add a resource attribute. The `$record` passed to the callback contains the key and the list's readable attributes:

```php
use Filament\Resources\Record;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('reference')
    ->state(static fn (Record $record): string => 'Project #' . $record->key);
```

### Loading attributes for a calculation

Use `requires()` to read additional attributes in a column without adding them to the table or the resource's response. For example, show whether a project is over budget without displaying either amount:

```php
use Filament\Resources\Record;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('over_budget')
    ->requires(['budget', 'spent'])
    ->state(static fn (Record $record): ?string => isset($record->attributes['budget'], $record->attributes['spent'])
        ? ($record->attributes['spent'] > $record->attributes['budget'] ? 'Yes' : 'No')
        : null);
```

<DynamicSetting language="php" methods="requires()" expressions="none" />

Filament omits attributes excluded by the model, the resource's read rules or an explicit `only()` on the list. Pass `null` to clear the requirements.

## Opening records

By default, a resource row opens its [view page](../resources/viewing-records) if the user can view the record. An explicit row action or URL takes precedence.

`recordUrl()` resolves the URL when the user opens a record. Filament checks that the record still belongs to the selected page. Authorize the destination independently.

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Resources\Record;

ProjectResource::make()
    ->getTable()
    ->recordUrl(static fn (Record $record): string => route('projects.show', $record->key));
```

Use `recordUrl(null)` on a page's table to disable a link inherited from the resource.

You may also [add actions to each row](actions) or [open an action when a row is clicked](actions#opening-an-action-when-a-row-is-clicked).

## Making cells clickable

When a cell is clicked, you may open a URL or run an action for its record. A cell's URL or action replaces the row's for that cell only.

### Opening a URL from a cell

To open a URL, use the `url()` method. Filament resolves the URL again when the user clicks the cell, after checking that the record is still in the table and the column is still shown. Return `null` to leave a record's cell without a link:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Resources\Record;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('project.name')
    ->requires(['project_id'])
    ->url(static fn (Record $record): ?string => isset($record->attributes['project_id'])
        ? ProjectResource::make()->getUrl('edit', ['record' => $record->attributes['project_id']])
        : null);
```

Authorize the destination independently. Filament only opens relative and HTTP(S) URLs, but validate destinations that come from user input.

<DynamicSetting language="php" methods="url() openUrlInNewTab()" expressions="none" />

You may also open the URL in a new tab:

```php
use Filament\Resources\Record;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('website')
    ->url(static fn (Record $record): ?string => $record->attributes['website'])
    ->openUrlInNewTab();
```

### Running an action from a cell

To run an [action](../actions/overview) when a cell is clicked, pass it to the `action()` method. It runs for the cell's record, with the same authorization and modals as [record actions](actions). A `url()` takes precedence:

```php
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('status')
    ->action(Action::make('changeStatus')
        ->fillForm(static fn (Project $record): array => ['status' => $record->status])
        ->schema([Select::make('status')->options(['open' => 'Open', 'closed' => 'Closed'])->required()])
        ->action(static function (Project $record, array $data): void {
            $record->status = $data['status'];
            $record->save();
        })
        ->successNotificationTitle('Status updated'));
```

Give each cell action a name that differs from the table's other actions.

### Preventing cells from being clicked

You may prevent a cell from being clicked by using the `disabledClick()` method. The cell then opens neither its own URL or action nor the row's:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('notes')
    ->disabledClick();
```

<DynamicSetting language="php" methods="disabledClick()" expressions="none" />

Editable columns, such as the [checkbox column](checkbox-column) and [select column](select-column), keep their own click and don't accept `url()`, `action()` or `disabledClick()`.

## Styling table rows

The callbacks in this section receive the record's table attributes, including those of hidden and [toggled-off](#toggling-column-visibility) columns.

### Striped table rows

To enable striped table rows, you can use the `striped()` method:

```php
use Filament\Tables\Table;

Table::make()
    ->striped();
```

<DynamicSetting language="php" methods="striped()" expressions="none" />

### Coloring rows

You may tint a row with one of the panel's [colors](../../../ui/docs/09-colors.md) using the `recordColor()` method. Return `null` to leave a row unstyled:

```php
use Filament\Color;
use Filament\Resources\Record;
use Filament\Tables\Table;

Table::make()
    ->recordColor(static fn (Record $record): ?Color => $record->attributes['status'] === 'overdue' ? Color::Danger : null);
```

Color alone doesn't tell every user why a row stands out, so pair it with visible text, such as a badge column, and a [description](#describing-highlighted-rows).

<DynamicSetting language="php" methods="recordColor()" expressions="none" />

### Describing highlighted rows

Use `recordDescription()` to give a row a description that screen readers announce with it:

```php
use Filament\Resources\Record;
use Filament\Tables\Table;

Table::make()
    ->recordDescription(static fn (Record $record): ?string => $record->attributes['status'] === 'overdue' ? 'Overdue' : null);
```

<DynamicSetting language="php" methods="recordDescription()" expressions="none" />

### Custom row classes

You may want to conditionally style rows based on the record data. This can be achieved by specifying a string or array of CSS classes to be applied to the row using the `recordClasses()` method:

```php
use Filament\Resources\Record;
use Filament\Tables\Table;

Table::make()
    ->recordClasses(static fn (Record $record): ?string => match ($record->attributes['status']) {
        'draft' => 'draft-post-table-row',
        'reviewing' => 'reviewing-post-table-row',
        'published' => 'published-post-table-row',
        default => null,
    });
```

<DynamicSetting language="php" methods="recordClasses()" expressions="none" />

### Adding extra HTML attributes to rows

You may pass extra HTML attributes to each row using the `extraRecordAttributes()` method. The row's own attributes win, except `class`, which joins them, and event handler attributes are ignored:

```php
use Filament\Resources\Record;
use Filament\Tables\Table;

Table::make()
    ->extraRecordAttributes(static fn (Record $record): array => ['data-status' => $record->attributes['status']]);
```

Calling `extraRecordAttributes()` again replaces the previous attributes. Pass `merge: true` to add to them instead.

<DynamicSetting language="php" methods="extraRecordAttributes()" expressions="none" />

## Displaying records from a query

Pass an Eloquent builder to `query()` to display records without registering a resource. Restrict the query to records the caller may see. Filament applies the table's filters, sorting and pagination to that selection:

```php
use App\Models\Task;
use Filament\Resources\Filters\TextFilter;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->query(Task::query()->where('is_public', true))
    ->columns([
        TextColumn::make('name')->sortable(),
        TextColumn::make('status'),
    ])
    ->filters([TextFilter::make('status')])
    ->defaultSort('name')
    ->paginated([10, 25]);
```

<DynamicSetting language="php" methods="query()" expressions="none" />

If the panel scopes the model to a tenant, Filament applies the current tenant's restriction to the query on every request.

For request-specific restrictions, pass a callback. For example, if your middleware verifies project access and sets `project_id` on each request:

```php
use App\Models\Task;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Http\Request;

Table::make()
    ->query(static fn (Request $request) => Task::query()
        ->where('project_id', $request->attributes->get('project_id')))
    ->columns([TextColumn::make('name')]);
```

Use `defaultSort()` instead of ordering the query. Leave limits and offsets to the table and use `records()` for unions or custom pagination.

Calling `query()` again replaces the previous query. Use `query(null)` or `records(null)` to clear an existing source before switching to another.

### Adding tabs to a query table

Use `listTabs()` to split a query into tabs. Each `modifyQueryUsing()` callback narrows the table's query. Use `badge()` to show the number of records in a tab before filters and searches:

```php
use App\Models\Task;
use Filament\Resources\Pages\ListTab;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

Table::make()
    ->query(Task::query()->where('is_public', true))
    ->columns([TextColumn::make('name')])
    ->listTabs([
        'all' => ListTab::make(),
        'open' => ListTab::make()
            ->modifyQueryUsing(static fn (Builder $query) => $query->where('status', 'open'))
            ->badge(),
    ], default: 'all');
```

Only [resource tables](#displaying-a-resource-table) can use `ListTab::list()` to select a named list.

## Supplying your own records

To share a callback's records, list choices and access checks with other views or an API, use a [resource backed by a data source](../resources/data-sources#using-a-source-as-a-resource).

Use `records()` instead of `resource()` or `query()` to supply records from your application. Return authorized attribute arrays indexed by stable record keys, never by their position on the current page. Filament calls the provider again when opening a record.

```php
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->key('recent')
    ->columns([
        TextColumn::make('name'),
        TextColumn::make('status'),
    ])
    ->records(static fn (): array => [
        'p7' => ['name' => 'Oak', 'status' => 'open'],
        'p2' => ['name' => 'Ash', 'status' => 'closed'],
    ]);
```

If you enable search, apply it before paginating. Request `?string $search` and `array $columnSearches` for the trimmed inputs, or `array $searchWords` and `array $columnSearchWords` for the terms after splitting. `$columnSearches` and `$columnSearchWords` use the column names as keys. `$searchColumns` lists the general search's named targets.

If you enable filtering or sorting, apply `$filters`, `$sortColumn` and `$sortDirection` in the callback. For example, `->sort('status_then_name')` passes `status_then_name` as `$sortColumn` when selected. Filament doesn't run sort queries for `records()`.

For a paginated table, use `$page` and `$recordsPerPage` and return a `LengthAwarePaginator` with the keyed rows and total number of matches:

```php
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;

Table::make()
    ->columns([TextColumn::make('name')])
    ->paginated([10, 25])
    ->records(static function (int $page, int $recordsPerPage): LengthAwarePaginator {
        $projects = collect(['p7' => ['name' => 'Oak'], 'p2' => ['name' => 'Ash']]);

        return new LengthAwarePaginator(
            $projects->forPage($page, $recordsPerPage),
            $projects->count(),
            $recordsPerPage,
            $page,
        );
    });
```

If the mode varies, request `PaginationMode $paginationMode` in `records()`. For simple pagination, return a Laravel `Paginator` instead.

For cursor pagination, accept `int | string $page` and return a `CursorPaginator` with keyed rows. `$page` is `1` on the first request and an encoded Laravel cursor on subsequent requests.

Laravel resets the row keys when constructing a `CursorPaginator`. Restore them before returning it with `$paginator->setCollection($paginator->getCollection()->keyBy('id'))`.

## Creating a custom column

Extend `Column` and return the type of your [React renderer](../../../ui/docs/11-custom-columns.md). For example, replace `TextColumn::make('status')` with `StatusColumn::make('status')`:

```php
namespace App\Filament\Tables;

use Filament\Tables\Columns\Column;

class StatusColumn extends Column
{
    public function getType(): string
    {
        return 'status-column';
    }
}
```

Custom columns support the same bindings, labels, sorting, calculated state and formatting as text columns. `StatusColumn::fromAttribute()` builds one from an [attribute](../resources/attributes#building-components-from-attributes). To send extra props alongside `state`, override `getProps(Context $context, mixed $state): array` using `Filament\Context`.
