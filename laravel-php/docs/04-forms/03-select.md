---
title: Select
---

## Introduction

The select component allows you to select from a list of predefined options:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->options([
        'draft' => 'Draft',
        'reviewing' => 'Reviewing',
        'published' => 'Published',
    ]);
```

<DynamicSetting language="php" methods="options()" expressions="browser" />

The form submits the chosen value as a string, or `null` when nothing is chosen. To submit an integer, an enum case or a boolean instead, see [using typed values](#using-typed-values).

## Enabling the JavaScript select

By default, a single select uses the browser's native control. Use `native(false)` to use the JavaScript select instead. Searching, pagination, multiple selection, HTML option labels and option descriptions enable it automatically.

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->options(['draft' => 'Draft', 'review' => 'In review'])
    ->native(false);
```

<DynamicSetting language="php" methods="native()" expressions="browser" />

### Customizing the loading placeholder

Use `loadingPlaceholder()` to show text in place of the chosen option or placeholder while the JavaScript select loads. Pass `null` to show the chosen option again. To change the message while searching for options, use [`searchingMessage()`](#setting-a-custom-searching-message).

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->searchable()
    ->loadingPlaceholder('Loading authors…');
```

<DynamicSetting language="php" methods="loadingPlaceholder()" expressions="browser" />

## Searching options

You may enable a search input to allow easier access to many options, using the `searchable()` method:

```php
use App\Models\User;
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->label('Author')
    ->options(User::query()->pluck('name', 'id'))
    ->searchable();
```

<DynamicSetting language="php" methods="searchable()" expressions="browser" />

By default, search matches option labels, ignoring case and accents. Use `searchValues()` to match option values too, or `searchLabels(false)` to match only values:

```php
use Filament\Forms\Components\Select;

Select::make('currency')
    ->options(['usd' => 'US dollar', 'eur' => 'Euro'])
    ->searchable()
    ->searchValues();
```

<DynamicSetting language="php" methods="searchLabels() searchValues()" expressions="browser" />

### Returning custom search results

To search a database instead of filtering options in the browser, use `searchable()` and accept `?string $search` in your `options()` callback. Filament passes `null` when rendering the initial options and the user's search text when searching.

You must also use `getOptionLabelsUsing()` to look up the chosen options. It receives the chosen `$values` as a list of strings, for a single select as well as a multiple one:

```php
use App\Models\User;
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->searchable()
    ->options(fn (?string $search): array => User::query()
        ->when($search !== null, fn ($query) => $query->where('name', 'like', "%{$search}%"))
        ->latest()
        ->limit(50)
        ->pluck('name', 'id')
        ->all())
    ->getOptionLabelsUsing(fn (array $values): array => User::query()
        ->whereKey($values)
        ->pluck('name', 'id')
        ->all());
```

<DynamicSetting language="php" methods="options() getOptionLabelsUsing()" expressions="none" />

Filament rejects a submitted value whose label `getOptionLabelsUsing()` doesn't return, so return only the options the user may choose. It may return `SelectOption` instances that are [disabled](#disabling-specific-options). Apply the same authorization to both queries. A select that searches the server accepts at most 100 values.

This example shows the newest users before the user types. To wait until the user searches before querying the database, return `[]` when `$search` is `null`.

### Paginating options

Accept `int $page` or `int $perPage` in your `options()` callback to load the first page when the select opens and more options as users scroll or move through the list with the arrow keys. Pages start at `1`, and [`optionsLimit()`](#limiting-the-number-of-options) sets the page size (50 by default).

Pagination works without `searchable()`. To let users search as well, add `searchable()` and accept `?string $search`. It is `null` while users browse without searching:

```php
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\SelectOption;
use Illuminate\Contracts\Pagination\Paginator;

Select::make('author_id')
    ->searchable()
    ->optionsLimit(25)
    ->options(fn (?string $search, int $page, int $perPage): Paginator => User::query()
        ->where('is_active', true)
        ->when($search !== null, fn ($query) => $query->where('name', 'like', "%{$search}%"))
        ->orderBy('name')
        ->orderBy('id')
        ->simplePaginate($perPage, page: $page)
        ->through(fn (User $user): SelectOption => SelectOption::make($user->getKey(), $user->name)))
    ->getOptionLabelsUsing(fn (array $values): array => User::query()
        ->where('is_active', true)
        ->whereKey($values)
        ->pluck('name', 'id')
        ->all());
```

<DynamicSetting language="php" methods="options() getOptionLabelsUsing()" expressions="none" />

Use a stable order, such as `name` followed by `id` when names can repeat. Use `simplePaginate()` to avoid counting all matches.

Instead of a paginator, you may return `Filament\Forms\SelectOptionPage::make($options, hasMore: $hasMore)`. Return at most `$perPage` options. [Group headings](#grouping-options) don't count towards the limit, and a group may span pages.

`getOptionLabelsUsing()` is still required. Look up all chosen values in one query with the same eligibility restrictions, regardless of the current search or page.

The last call to `options()` replaces the previous one. When switching back to local options, clear the label callback with `getOptionLabelsUsing(null)`.

### Setting a custom no search results message

You may change the message shown when no options match the search, using the `noSearchResultsMessage()` method:

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->searchable()
    ->noSearchResultsMessage('No authors found.');
```

### Setting a custom no options message

Use `noOptionsMessage()` to change the message shown when the JavaScript select has no options:

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->native(false)
    ->noOptionsMessage('No authors available.');
```

### Setting a custom search prompt

You may change the message shown before the user types into a select that searches the server and has no initial options, using the `searchPrompt()` method:

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->searchPrompt('Search authors by their name');
```

### Setting a custom searching message

You may change the message shown while options load during browsing or searching, using the `searchingMessage()` method:

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->searchingMessage('Searching authors...');
```

<DynamicSetting language="php" methods="noSearchResultsMessage() noOptionsMessage() searchPrompt() searchingMessage()" expressions="browser" />

### Tweaking the search debounce

By default, Filament waits 1000 milliseconds (1 second) after the user stops typing before it searches the server. You can change this using the `searchDebounce()` method:

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->searchable()
    ->options(fn (?string $search): array => [/* ... */])
    ->getOptionLabelsUsing(fn (array $values): array => [/* ... */])
    ->searchDebounce(500);
```

<DynamicSetting language="php" methods="searchDebounce()" expressions="none" />

## Multi-select

The `multiple()` method on the `Select` component allows you to select multiple values from the list of options:

```php
use Filament\Forms\Components\Select;

Select::make('technologies')
    ->multiple()
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ]);
```

<DynamicSetting language="php" methods="multiple()" expressions="browser" />

The form submits a list of the chosen options' values, or an empty list when nothing is chosen.

A multi-select is searchable by default. Use `searchable(false)` to show the options without a search input. Selects with [remote options](#returning-custom-search-results) or [paginated options](#paginating-options) search only when you call `searchable()`.

## Using typed values

Array keys submit strings, unless you [set an enum](#using-an-enum-for-the-options) with `enum()`. To submit an integer, float, boolean or enum case, pass `SelectOption` instances with typed values, an enum, or use [`boolean()`](#setting-boolean-options). The form converts the chosen value after validation, so validation rules, and callbacks and expressions that read the field before submission, see text such as `'2'`.

This select submits the integer `2` when **High** is chosen:

```php
use Filament\Forms\Components\Select;
use Filament\Forms\SelectOption;

Select::make('priority')
    ->options([
        SelectOption::make(1, 'Low'),
        SelectOption::make(2, 'High'),
    ]);
```

`SelectOption::make()` accepts a string, integer, float, boolean or backed enum value. A value that isn't one of the options fails validation.

Pass an [enum](#using-an-enum-for-the-options) class, or a list of its cases, to submit the chosen case:

```php
use App\Enums\Status;
use Filament\Forms\Components\Select;

Select::make('status')
    ->options([
        Status::Draft,
        Status::Reviewing,
    ]);
```

A select that [searches the server](#returning-custom-search-results) submits the typed values of the `SelectOption` instances that `getOptionLabelsUsing()` returns.

### Setting boolean options

Use `boolean()` for **Yes** and **No** options. The form submits `true`, `false`, or `null` when nothing is chosen. When reading the field in a callback or expression before submission, use `'1'` for **Yes** and `'0'` for **No**.

```php
use Filament\Forms\Components\Select;

Select::make('is_public')
    ->boolean();
```

You may customize either label with `trueLabel` or `falseLabel`:

```php
use Filament\Forms\Components\Select;

Select::make('is_public')
    ->boolean(trueLabel: 'Public', falseLabel: 'Private');
```

Calling `options()` afterwards replaces the boolean options.

## Grouping options

You can group options together under a label, to organize them better. To do this, pass an array of groups to `options()`. The keys of the array are used as group labels, and the values are arrays of options in that group:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->searchable()
    ->options([
        'In Process' => [
            'draft' => 'Draft',
            'reviewing' => 'Reviewing',
        ],
        'Reviewed' => [
            'published' => 'Published',
            'rejected' => 'Rejected',
        ],
    ]);
```

When you use `SelectOption` instances, such as in an [expression](#changing-the-options-in-the-browser), use `SelectOption::group()`:

```php
use Filament\Forms\Components\Select;
use Filament\Forms\SelectOption;

Select::make('status')
    ->options([
        SelectOption::group('In Process', [
            SelectOption::make('draft', 'Draft'),
            SelectOption::make('reviewing', 'Reviewing'),
        ]),
    ]);
```

## Using an enum for the options

You may pass an enum class to `options()`. Each case uses its [label and description](../resources/enums#defining-an-enum), falling back to a readable version of the case name when there's no label:

```php
use App\Enums\Status;
use Filament\Forms\Components\Select;

Select::make('status')
    ->options(Status::class);
```

The form submits the chosen case. To offer only some cases, pass a list of them to `options()`, as in [using typed values](#using-typed-values). You may also pass the enum to `enum()` and an array of case values and labels to `options()`. The form then rejects any value that isn't a case and submits the chosen case:

```php
use App\Enums\Status;
use Filament\Forms\Components\Select;

Select::make('status')
    ->enum(Status::class)
    ->options([
        Status::Draft->value => 'Draft',
        Status::Reviewing->value => 'Reviewing',
    ]);
```

## Changing the options based on other fields

Use `Get` in an `options()` callback to read another field, and make that field [live](live-updates):

```php
use Filament\Forms\Components\Select;
use Filament\Forms\Get;

Select::make('city')
    ->options(fn (Get $get): array => match ($get('country')) {
        'fr' => ['paris' => 'Paris', 'lyon' => 'Lyon'],
        'gb' => ['london' => 'London', 'edinburgh' => 'Edinburgh'],
        default => [],
    });
```

When the options change, the select drops chosen values that aren't among them.

### Changing the options in the browser

An [expression](../schemas/expressions) changes the options without a request. Its branches are lists of `SelectOption` instances:

```php
use Filament\Expression;
use Filament\Forms\Components\Select;
use Filament\Forms\SelectOption;

Select::make('city')
    ->options(Expression::when(
        Expression::state('country')->is('fr'),
        then: [SelectOption::make('paris', 'Paris')],
        otherwise: [SelectOption::make('london', 'London')],
    ));
```

Every branch reaches the browser, so don't put options the user mustn't see in an expression.

## Integrating with an Eloquent relationship

Use `relationship()` to get options from a `BelongsTo` relationship on the form's [subject](subjects). The `titleAttribute` supplies each option's label:

```php
use App\Models\User;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Gate;

Select::make('author_id')
    ->relationship(name: 'author', titleAttribute: 'name')
    ->authorizeOptionUsing(static fn (User $record): bool => Gate::allows('assign', $record));
```

The model method must declare its relationship return type. `authorizeOptionUsing()` is required. Return `true` or an allowed authorization response for each record the user may choose. Filament checks this when displaying options and looks up the selected records again when saving. Filament loads the options a page at a time as the user scrolls, using the JavaScript select. [`optionsLimit()`](#limiting-the-number-of-options) sets the page size.

With [model persistence](persistence), Filament loads the current selection and saves the foreign key when creating or updating the parent. Use a nullable foreign key to allow clearing the link without deleting the related record. Use `submitted(false)` to leave the relationship unchanged.

If the current record falls outside the options query or the user may not choose it, the select appears empty. Submitting the form cannot clear or replace that link.

You may use callbacks for `name` and `titleAttribute`. Only return trusted relationship and column names, never raw form values.

When the model method declares a `BelongsToMany` return type, Filament makes the select multiple. If you omit `name`, Filament uses the field name:

```php
use App\Models\Tag;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Gate;

Select::make('tags')
    ->relationship(titleAttribute: 'name')
    ->authorizeOptionUsing(static fn (Tag $record): bool => Gate::allows('attach', $record));
```

Filament only changes links within the query that the user may manage. To clear those links, submit `[]`. When editing an existing record, `null` leaves the links unchanged.

You can select up to 100 records, even when search is off. If the user can manage more than 100 existing links, Filament disables the select and explains why instead of sending the selected IDs to the browser. Saving other changes leaves all links and their pivot data untouched.

### Searching relationship options across multiple columns

`searchable()` searches the title column. Pass an array to search other columns instead:

```php
use App\Models\User;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Gate;

Select::make('author_id')
    ->relationship(name: 'author', titleAttribute: 'name')
    ->authorizeOptionUsing(static fn (User $record): bool => Gate::allows('assign', $record))
    ->searchable(['name', 'email']);
```

Multiple relationship selects are searchable by default. Use `searchable(false)` to browse every option instead. Filament looks up selected labels together, including records outside the search results.

Filament evaluates `searchable()` on the server with the starting options. Use `live()` on any field it depends on.

Searches ignore case by default. Use `forceSearchCaseInsensitive(false)` to follow your database's `LIKE` behavior.

<DynamicSetting language="php" methods="forceSearchCaseInsensitive()" expressions="none" />

### Preloading relationship options

A searchable relationship select starts without options. Use `preload()` to list them before the user searches and when they clear the search:

```php
use App\Models\User;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Gate;

Select::make('author_id')
    ->relationship(name: 'author', titleAttribute: 'name')
    ->authorizeOptionUsing(static fn (User $record): bool => Gate::allows('assign', $record))
    ->searchable()
    ->preload()
    ->optionsLimit(20);
```

<DynamicSetting language="php" methods="preload()" expressions="none" />

For [custom search results](#returning-custom-search-results), use `options()` to provide the starting list directly.

### Excluding the current record

Pass `ignoreRecord: true` to exclude the record being edited from its own parent choices:

```php
use App\Models\Category;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Gate;

Select::make('parent_id')
    ->relationship(name: 'parent', titleAttribute: 'name', ignoreRecord: true)
    ->authorizeOptionUsing(static fn (Category $record): bool => Gate::allows('useAsParent', $record));
```

### Customizing the relationship query

Use `modifyQueryUsing` to filter or order the options. It receives the query and, during a search, the search text as `$search`:

```php
use App\Models\User;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

Select::make('author_id')
    ->relationship(
        name: 'author',
        titleAttribute: 'name',
        modifyQueryUsing: static fn (Builder $query) => $query->where('active', true)->orderBy('email'),
    )
    ->authorizeOptionUsing(static fn (User $record): bool => Gate::allows('assign', $record));
```

If your query uses `offset()` or `limit()`, Filament pages and searches only within those rows, in the query's order. Use `optionsLimit()` instead to set the page size without restricting which records you can select.

### Customizing the relationship option labels

Use `getOptionLabelFromRecordUsing()` to build each label from the related record. You may then omit `titleAttribute` and specify the columns to search:

```php
use App\Models\User;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Gate;

Select::make('author_id')
    ->relationship(name: 'author')
    ->authorizeOptionUsing(static fn (User $record): bool => Gate::allows('assign', $record))
    ->getOptionLabelFromRecordUsing(static fn (User $record): string => "{$record->name} ({$record->email})")
    ->searchable(['name', 'email']);
```

### Saving pivot data to the relationship

Use `pivotData()` to set extra columns on each selected link, including existing links:

```php
use App\Models\User;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Gate;

Select::make('members')
    ->relationship(titleAttribute: 'name')
    ->authorizeOptionUsing(static fn (User $record): bool => Gate::allows('invite', $record))
    ->pivotData(['role' => 'editor']);
```

<DynamicSetting language="php" methods="pivotData()" expressions="none" />

If your relationship allows several pivot values, group the alternatives in a `wherePivot()` closure. Filament rejects ungrouped `orWherePivot()` conditions because they can affect links on another parent.

## Selecting records from a table in a modal

Use `ModalTableSelect` when you need more than a label to choose a record. Pass a [table](../09-tables/01-overview) configuration class to `tableConfiguration()`:

```php
use App\Filament\Tables\UsersTable;
use App\Models\User;
use Filament\Forms\Components\ModalTableSelect;
use Illuminate\Support\Facades\Gate;

ModalTableSelect::make('author_id')
    ->relationship('author', 'name')
    ->authorizeOptionUsing(static fn (User $record): bool => Gate::allows('assign', $record))
    ->tableConfiguration(UsersTable::class)
    ->getOptionLabelFromRecordUsing(static fn (User $record): string => "{$record->name} ({$record->email})");
```

The table uses the related model's primary key. Table restrictions only affect browsing. On save, Filament checks every submitted value against the field's [relationship query](#customizing-the-relationship-query) (`modifyQueryUsing`) and `authorizeOptionUsing()`.

Define the columns, filters, sorting and pagination in the configuration class:

```php
namespace App\Filament\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->searchable(),
            ])
            ->paginated([10, 25]);
    }
}
```

<DynamicSetting language="php" methods="tableConfiguration()" expressions="none" />

Numbered pages require checking every matching record to count the choices. For large tables, use [simple pagination](../09-tables/01-overview#using-simple-pagination) to skip the count.

### Passing arguments to the table

You may pass values to the configuration class with `tableArguments(['department' => 'Support'])` and read them with `$table->getArguments()`.

<DynamicSetting language="php" methods="tableArguments()" expressions="none" />

### Reusing a resource table

You may pass a registered resource's table directly. The modal keeps the resource's query restrictions and displays a read-only table without record or bulk actions:

```php
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Project;
use Filament\Forms\Components\ModalTableSelect;
use Illuminate\Support\Facades\Gate;

ModalTableSelect::make('project_id')
    ->relationship('project', 'name')
    ->authorizeOptionUsing(static fn (Project $record): bool => Gate::allows('assign', $record))
    ->tableConfiguration(ProjectResource::make()->getTable());
```

### Selecting multiple records

A `BelongsToMany` relationship allows multiple choices. Users can review and remove choices across pages, searches and filters before confirming. Canceling leaves the field unchanged.

```php
use App\Filament\Tables\UsersTable;
use App\Models\User;
use Filament\Forms\Components\ModalTableSelect;
use Illuminate\Support\Facades\Gate;

ModalTableSelect::make('members')
    ->relationship(titleAttribute: 'name')
    ->authorizeOptionUsing(static fn (User $record): bool => Gate::allows('invite', $record))
    ->tableConfiguration(UsersTable::class)
    ->maxItems(5)
    ->badgeColor('success');
```

By default, the field displays multiple choices as badges and a single choice as text. Use `badge(false)` for comma-separated labels or `badge()` for a single badge.

<DynamicSetting language="php" methods="badge()" expressions="browser" />
<DynamicSetting language="php" methods="badgeColor()" expressions="none" />

### Customizing the selection action

Use `selectAction()` to change the button label or customize the modal:

```php
use App\Filament\Tables\UsersTable;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\ModalTableSelect;
use Filament\Schemas\Components\Modal;
use Illuminate\Support\Facades\Gate;

ModalTableSelect::make('author_id')
    ->relationship('author', 'name')
    ->authorizeOptionUsing(static fn (User $record): bool => Gate::allows('assign', $record))
    ->tableConfiguration(UsersTable::class)
    ->selectAction(static fn (Action $action) => $action
        ->label('Choose author')
        ->modal(static fn (Modal $modal) => $modal
            ->heading('Choose the author of this post')
            ->slideOver(false)));
```

## Creating a new option in a modal

Use `createOptionForm()` to add a button beside the select that opens a modal. With `relationship()`, Filament creates the related record and selects it without submitting the parent form. Use `manageOptionForm()` to also fill and save edits on a single select using the same fields:

```php
use App\Models\Category;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Gate;

Select::make('category_id')
    ->relationship('category', 'name')
    ->authorizeOptionUsing(static fn (Category $record) => Gate::allows('assign', $record))
    ->manageOptionForm([
        TextInput::make('name')
            ->required(),
    ]);
```

Filament rolls back an automatic save if the record is no longer an eligible option in the scoped relationship or an edit changes its key.

Filament checks the related model's `create` or `update` policy method when defined. A missing method allows the action. Use `createOptionAction()` or `editOptionAction()` to [restrict access further](../actions/overview#authorizing-and-controlling-execution).

You may override creation, filling or updating independently with `createOptionUsing()`, `fillEditOptionActionFormUsing()` or `updateOptionUsing()`. If the relationship inherits a different database connection from its parent, use custom write callbacks so the writes run on that connection.

### Customizing option creation

To override creation or create an option without `relationship()`, return the new option's key from `createOptionUsing()` as a non-empty string or an integer.

[Authorize](../actions/overview#authorizing-and-controlling-execution) option creation and updates separately from the parent form.

```php
use App\Models\Category;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Gate;

Select::make('category_id')
    ->options(fn () => Category::query()->pluck('name', 'id'))
    ->createOptionForm([
        TextInput::make('name')
            ->required(),
    ])
    ->createOptionAction(fn (Action $action) => $action
        ->authorize(fn () => Gate::allows('create', Category::class))
        ->label('Add category'))
    ->createOptionUsing(fn (array $data) => Category::query()->create($data)->getKey());
```

<DynamicSetting language="php" methods="createOptionForm() createOptionUsing()" expressions="none" />

Filament selects the new option or appends it to a multiple select. Return it from `options()` or `getOptionLabelsUsing()` so Filament can display and validate it.

On a multiple select, **Create & create another** resets the modal for the next option.

## Editing the selected option in a modal

Use `editOptionForm()` on a single select. With `relationship()`, Filament fills the fields from the selected record and saves the submitted attributes automatically.

### Customizing option editing

Use `fillEditOptionActionFormUsing()` to override the initial values for the selected `$value` and `updateOptionUsing()` to save that key's validated `$data`. Without a relationship, supply the update callback yourself.

```php
use App\Models\Category;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Modal;
use Illuminate\Support\Facades\Gate;

Select::make('category_id')
    ->options(fn () => Category::query()->pluck('name', 'id'))
    ->editOptionForm([
        TextInput::make('name')
            ->required(),
    ])
    ->editOptionAction(fn (Action $action, string $value) => $action
        ->authorize(fn () => Gate::allows('update', Category::query()->findOrFail($value)))
        ->label('Rename category')
        ->modal(fn (Modal $modal) => $modal->submitActionLabel('Rename')))
    ->fillEditOptionActionFormUsing(fn (string $value) => Category::query()->findOrFail($value)->only('name'))
    ->updateOptionUsing(fn (string $value, array $data) => Category::query()->findOrFail($value)->update($data));
```

<DynamicSetting language="php" methods="editOptionForm() fillEditOptionActionFormUsing() updateOptionUsing()" expressions="none" />

Only enabled choices returned by `options()` or `getOptionLabelsUsing()` can be edited. Restrict those queries to records the user may see. Filament checks authorization for the selected record again when the user saves.

Use `manageOptionForm()` to set both forms at once. The callbacks that build and save either form may request its `Schema` as `$schema` or `$form`.

An edit form, or a create form on a multiple select, makes the field [live](live-updates) even if you call `live(false)`. Filament also sends pending changes to refresh the buttons when a browser expression switches between single and multiple selection, changes the item limit on a multiple select, or enables or disables the selected option on a single select.

Pass `null` to either form method to remove its button, or to `manageOptionForm()` to remove both. To clear a fill or save callback, pass `null` to its method instead.

### Customizing the select action objects

Customize each button and its modal in the same callback that authorizes the action, as shown above. Calling `createOptionAction()` or `editOptionAction()` again replaces that method's previous callback.

On a select with option forms, `manageOptionActions()` runs before each action's own callback:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\Select;

function customizeCategorySelect(Select $select): Select
{
    return $select
        ->createOptionModalHeading('Add category')
        ->editOptionModalHeading('Rename category')
        ->manageOptionActions(fn (Action $action) => $action->color('primary'));
}
```

<DynamicSetting language="php" methods="createOptionModalHeading() editOptionModalHeading()" expressions="server" />
<DynamicSetting language="php" methods="manageOptionForm() manageOptionActions() createOptionAction() editOptionAction()" expressions="none" />

Pass `null` to an action method to clear its callback. Pass `null` to `createOptionModalHeading()` or `editOptionModalHeading()` to restore **Create** or **Edit**.

## Using HTML in option labels

Strings display as plain text. Pass an `HtmlString` or another `Htmlable` to format an option, including in custom search results and selected labels:

```php
use Filament\Forms\Components\Select;
use Illuminate\Support\HtmlString;

Select::make('author_id')
    ->options([
        '1' => new HtmlString('<strong>Ada</strong> · Owner'),
        '2' => 'Grace',
    ]);
```

Filament keeps inline formatting and CSS classes but removes links. Escape user input with `e()` before including it in HTML. Local search, screen readers and `disableOptionWhen()` use the text without markup.

## Wrap or truncate option labels

In the JavaScript select, long option labels wrap by default. You may truncate them instead:

```php
use Filament\Forms\Components\Select;

Select::make('truncate')
    ->native(false)
    ->wrapOptionLabels(false);
```

<DynamicSetting language="php" methods="wrapOptionLabels()" expressions="browser" />

## Disable placeholder selection

You can prevent the user from clearing a single select back to nothing chosen using the `selectablePlaceholder(false)` method:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->options([
        'draft' => 'Draft',
        'reviewing' => 'Reviewing',
        'published' => 'Published',
    ])
    ->default('draft')
    ->selectablePlaceholder(false);
```

<DynamicSetting language="php" methods="selectablePlaceholder()" expressions="browser" />

## Setting a placeholder

By default, a select shows "Select an option" when nothing is chosen. You may change this text using the `placeholder()` method:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->placeholder('Choose a status');
```

<DynamicSetting language="php" methods="placeholder()" expressions="browser" />

## Disabling specific options

You can disable specific options using the `disableOptionWhen()` method. It accepts a closure, in which you can check if the option with a specific `$value` should be disabled:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->options([
        'draft' => 'Draft',
        'reviewing' => 'Reviewing',
        'published' => 'Published',
    ])
    ->default('draft')
    ->disableOptionWhen(fn (string $value): bool => $value === 'published');
```

<DynamicSetting language="php" methods="disableOptionWhen()" expressions="none" />

The callback also receives the option's `$label`. A disabled option shows but can't be chosen, and the form rejects it. You may also disable an option with `SelectOption::make('published', 'Published')->disabled()`.

## Adding affix text aside the field

You may place text before and after the select using the `prefix()` and `suffix()` methods:

```php
use Filament\Forms\Components\Select;

Select::make('domain')
    ->options([
        'example' => 'example',
        'filamentphp' => 'filamentphp',
    ])
    ->prefix('https://')
    ->suffix('.com');
```

<DynamicSetting language="php" methods="prefix() suffix()" expressions="browser" />

Pass `true` as the second argument, or use `inlinePrefix()` and `inlineSuffix()`, to show an affix inside the select without a divider.

### Using icons as affixes

You may place an icon before and after the select using the `prefixIcon()` and `suffixIcon()` methods:

```php
use Filament\Forms\Components\Select;
use Filament\Heroicon;

Select::make('domain')
    ->options([
        'example.com' => 'example.com',
        'filamentphp.com' => 'filamentphp.com',
    ])
    ->suffixIcon(Heroicon::GlobeAlt);
```

<DynamicSetting language="php" methods="prefixIcon() suffixIcon()" expressions="browser" />

Affix icons use the input's icon size and are decorative. If the icon conveys information, include it in the label, helper text or visible affix text.

#### Setting the affix icon's color

Affix icons are gray by default, but you may set a different color using the `prefixIconColor()` and `suffixIconColor()` methods:

```php
use Filament\Forms\Components\Select;
use Filament\Heroicon;

Select::make('domain')
    ->options([
        'example.com' => 'example.com',
        'filamentphp.com' => 'filamentphp.com',
    ])
    ->suffixIcon(Heroicon::CheckCircle)
    ->suffixIconColor('success');
```

<DynamicSetting language="php" methods="prefixIconColor() suffixIconColor()" expressions="browser" />

### Using actions as affixes

Prefix and suffix actions default to small icon buttons. Give each action an icon or choose another trigger. Pass an `ActionGroup` to show several actions in a menu.

Use `prefixAction()` or `suffixAction()` to place an [action](../actions/overview) before or after the select. Each call adds another action. Use `prefixActions()` or `suffixActions()` to add several at once:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Heroicon;

Select::make('category_id')
    ->suffixAction(
        Action::make('createCategory')
            ->icon(Heroicon::Plus)
            ->url('/admin/categories/create'),
    );
```

<DynamicSetting language="php" methods="prefixAction() suffixAction()" expressions="none" />

## Limiting the number of options

You can limit the number of options that are displayed in a searchable select or multi-select using the `optionsLimit()` method. The default is 50. For [paginated options](#paginating-options) and relationships, this limit applies to each page:

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->searchable()
    ->optionsLimit(20);
```

<DynamicSetting language="php" methods="optionsLimit()" expressions="browser" />

## Select validation

As well as all rules listed on the [forms](overview#validating-fields) page, there are additional rules that are specific to selects.

### Valid options validation

Filament always validates that the chosen value is one of the enabled options. For a select that [searches the server](#returning-custom-search-results), it asks `getOptionLabelsUsing()` for the chosen values again on submission.

### Number of selected items validation

You can validate the minimum and maximum number of items that you can select in a [multi-select](#multi-select) by setting the `minItems()` and `maxItems()` methods:

```php
use Filament\Forms\Components\Select;

Select::make('technologies')
    ->multiple()
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ])
    ->minItems(1)
    ->maxItems(3);
```

<DynamicSetting language="php" methods="minItems() maxItems()" expressions="browser" />

Once the user chooses `maxItems()` options, the others can't be chosen, and the list shows "Only :count can be selected." You may change that text using `maxItemsMessage()`, in which `:count` is the maximum.

<DynamicSetting language="php" methods="maxItemsMessage()" expressions="browser" />
