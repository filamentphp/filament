---
title: Select column
---

## Introduction

A select column saves the chosen option as soon as you change it. Filament refreshes just that row, keeping your page, sort order and filters:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('status')
    ->options([
        'open' => 'Open',
        'pending' => 'Pending',
        'closed' => 'Closed',
    ]);
```

Resource tables check the resource's edit permission for each record. On a [standalone query](overview#displaying-records-from-a-query), use `authorize()` to check the model's `update` policy. The column accepts only an option the user may currently choose, including when the browser sends another value.

The column takes the same options as a [select field](../forms/select): an array, an enum class, `SelectOption` objects or groups of options. Filament loads a list of options once for the whole column, unless its callback accepts `$record` or `$state`.

<DynamicSetting language="php" methods="options()" expressions="none" />

## Enabling the JavaScript select

The column uses the browser's native select. You may use the JavaScript select instead:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('status')
    ->options([
        'open' => 'Open',
        'pending' => 'Pending',
        'closed' => 'Closed',
    ])
    ->native(false);
```

<DynamicSetting language="php" methods="native()" expressions="none" />

## Searching options

You may let users filter the options by typing, using `searchableOptions()`:

```php
use App\Models\User;
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('assignee_id')
    ->label('Assignee')
    ->options(User::query()->pluck('name', 'id'))
    ->searchableOptions();
```

Search matches option labels, ignoring case and accents. Use `searchOptionValues()` to match option values too, or `searchOptionLabels(false)` to match only values.

<DynamicSetting language="php" methods="searchableOptions() searchOptionLabels() searchOptionValues()" expressions="none" />

### Returning custom search results

To search a database instead of filtering options in the browser, accept `?string $search` in your `options()` callback, and use `getOptionLabelsUsing()` to look up the chosen options:

```php
use App\Models\User;
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('assignee_id')
    ->searchableOptions()
    ->options(fn (?string $search): array => User::query()
        ->when($search !== null, fn ($query) => $query->where('name', 'like', "%{$search}%"))
        ->orderBy('name')
        ->limit(50)
        ->pluck('name', 'id')
        ->all())
    ->getOptionLabelsUsing(fn (array $values): array => User::query()
        ->whereKey($values)
        ->pluck('name', 'id')
        ->all());
```

Filament rejects a value whose label `getOptionLabelsUsing()` doesn't return, so return only the options the user may choose. The callbacks may also accept `$record` for the row being edited. [Paginating options](../forms/select#paginating-options) works as it does for the select field.

### Customizing the search messages

Use `noOptionsMessage()`, `noOptionsSearchResultsMessage()`, `optionsSearchPrompt()` and `optionsSearchingMessage()` to change the messages the JavaScript select shows:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('assignee_id')
    // ...
    ->noOptionsSearchResultsMessage('No agents found.')
    ->optionsSearchPrompt('Search agents by name')
    ->optionsSearchingMessage('Searching agents…');
```

<DynamicSetting language="php" methods="noOptionsMessage() noOptionsSearchResultsMessage() optionsSearchPrompt() optionsSearchingMessage()" expressions="none" />

### Tweaking the search debounce

Filament waits 1000 milliseconds after the user stops typing before it searches the server. You can change this using `optionsSearchDebounce()`:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('assignee_id')
    // ...
    ->optionsSearchDebounce(500);
```

## Integrating with an Eloquent relationship

Use `optionsRelationship()` to get options from a `BelongsTo` relationship on each record. The `titleAttribute` supplies each option's label:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('assignee_id')
    ->optionsRelationship(name: 'assignee', titleAttribute: 'name')
    ->searchableOptions();
```

The model method must declare its relationship return type. Users may choose any record in the relationship query unless you [restrict the options](#restricting-which-records-users-may-choose). Filament loads the options a page at a time when the user opens the select, and looks up the chosen record again when saving.

### Restricting which records users may choose

Use `authorizeOptionUsing()` to decide which related records each user may choose. Return `true` or an allowed authorization response for the `$record`. Filament leaves out other records when listing options and rejects them when saving:

```php
use App\Models\User;
use Filament\Tables\Columns\SelectColumn;
use Illuminate\Support\Facades\Gate;

SelectColumn::make('assignee_id')
    ->optionsRelationship(name: 'assignee', titleAttribute: 'name')
    ->authorizeOptionUsing(static fn (User $record): bool => Gate::allows('assign', $record));
```

The callback may also receive the row's record as `$ownerRecord`. Pass `null` to remove the restriction.

### Searching relationship options across multiple columns

Pass a list of columns to `searchableOptions()` to search them instead of the title attribute:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('assignee_id')
    ->optionsRelationship(name: 'assignee', titleAttribute: 'name')
    // ...
    ->searchableOptions(['name', 'email']);
```

Search ignores case by default. Use `forceOptionsSearchCaseInsensitive(false)` to compare text exactly as your database does.

### Preloading relationship options

A searchable relationship select waits for the user to type. Use `preloadOptions()` to show the first page of options as soon as the user opens it:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('assignee_id')
    ->optionsRelationship(name: 'assignee', titleAttribute: 'name')
    // ...
    ->searchableOptions()
    ->preloadOptions();
```

### Customizing the relationship query

You may customize the query that retrieves options using the third argument of `optionsRelationship()`:

```php
use Filament\Tables\Columns\SelectColumn;
use Illuminate\Database\Eloquent\Builder;

SelectColumn::make('assignee_id')
    // ...
    ->optionsRelationship(
        name: 'assignee',
        titleAttribute: 'name',
        modifyQueryUsing: fn (Builder $query) => $query->where('is_active', true),
    );
```

### Customizing the relationship option labels

Use `getOptionLabelFromRecordUsing()` to build each option's label from its model:

```php
use App\Models\User;
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('assignee_id')
    ->optionsRelationship(name: 'assignee')
    // ...
    ->getOptionLabelFromRecordUsing(fn (User $record): string => "{$record->name} ({$record->email})")
    ->searchableOptions(['name', 'email']);
```

## Remembering options

Filament loads a list of options once for the whole column and reuses it for every row. A callback that searches the server loads its starting options once and runs again for each search, and the rows' chosen labels load together, with one `getOptionLabelsUsing()` call or relationship query for the page. An options callback that accepts `$record` or the cell's `$state` runs for each row instead. So do the labels when `getOptionLabelsUsing()` accepts anything but `$values`, or a relationship callback accepts the row, such as `$ownerRecord` in `authorizeOptionUsing()`. If your callback reads the row another way, such as through `Context`, `$get()` or a relationship method that reads its parent record, use `rememberOptions(false)` to run it for each row:

```php
use App\Models\Project;
use Filament\Context;
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('owner_id')
    ->options(fn (Context $context): array => $context->getSubject(Project::class)?->members->pluck('name', 'id')->all() ?? [])
    ->rememberOptions(false);
```

## Disabling specific options

Use `disableOptionWhen()` to disable options. The column rejects a disabled option on save:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('status')
    ->options([
        'open' => 'Open',
        'pending' => 'Pending',
        'closed' => 'Closed',
    ])
    ->disableOptionWhen(fn (string $value, $record): bool => $value === 'closed' && $record->has_open_tasks);
```

## Disabling placeholder selection

You can prevent users from returning the select to nothing chosen using `selectablePlaceholder(false)`:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('status')
    ->options([
        'open' => 'Open',
        'pending' => 'Pending',
        'closed' => 'Closed',
    ])
    ->selectablePlaceholder(false);
```

Use `placeholder()` to change the text shown when nothing is chosen.

<DynamicSetting language="php" methods="selectablePlaceholder()" expressions="none" />
<DynamicSetting language="php" methods="placeholder()" expressions="server" />

## Wrap or truncate option labels

In the JavaScript select, long option labels wrap by default. You may truncate them instead:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('assignee_id')
    // ...
    ->wrapOptionLabels(false);
```

## Limiting the number of options

The JavaScript select shows at most 50 matching options, or loads 50 per page. You can change this using `optionsLimit()`:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('assignee_id')
    // ...
    ->optionsLimit(20);
```

## Authorizing updates

Use `authorize()` with an ability or callback to require additional permission. Filament disables the select when access is denied and checks again before saving:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('status')
    // ...
    ->authorize('triage')
    ->disabled(static fn ($record): bool => $record->locked);
```

`authorize(null)` removes only the column's own check.

<DynamicSetting language="php" methods="disabled()" expressions="server" />

## Building a column from an attribute

Use `fromAttribute()` to inherit an [attribute](../resources/attributes)'s name, label, options, validation rules and access checks. Filament disables the select for records the user may not update. Calling `options()` on the column replaces the attribute's options:

```php
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Tables\Columns\SelectColumn;
use Illuminate\Auth\Access\Response;

enum TicketAttribute: string implements HasAttribute
{
    case Status = 'status';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this)
            ->label('Ticket status')
            ->options(['open' => 'Open', 'pending' => 'Pending', 'closed' => 'Closed'])
            ->authorizeUpdate(static fn ($record): Response => $record?->locked ? Response::deny() : Response::allow());
    }
}

SelectColumn::fromAttribute(TicketAttribute::Status);
```

When the attribute's options depend on other fields with `dependsOn()`, the column reads those fields from the record. Options load once for each combination of those values.

## Validating changes

Use `rules()` to add [form validation rules](../forms/validation). If validation fails, the select returns to its previous value and shows the error:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('status')
    // ...
    ->rules(['required'])
    ->validationAttribute('ticket status');
```

## Customizing how the value is saved

Use `updateStateUsing()` to replace the default write, for example for [custom records](overview#supplying-your-own-records):

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('status')
    // ...
    ->updateStateUsing(static function ($record, ?string $state): void {
        $record->changeStatus($state);
    });
```

Throw a `ValidationException` or return `['error' => 'Close the open tasks first.']` to reject the change.

## Running code before and after saving

`beforeStateUpdated()` runs after validation. `afterStateUpdated()` runs only when the save succeeds:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('status')
    // ...
    ->beforeStateUpdated(static function ($record, ?string $state): void {
        // Runs before the state is saved.
    })
    ->afterStateUpdated(static function ($record, ?string $state): void {
        $record->notifyRequester();
    });
```

## Adding a tooltip and HTML attributes

Use `tooltip()` for help text, `extraAttributes()` for the wrapper and `extraInputAttributes()` for the select:

```php
use Filament\Tables\Columns\SelectColumn;

SelectColumn::make('status')
    // ...
    ->tooltip('Change the ticket status')
    ->extraInputAttributes(['data-test' => 'status']);
```

<DynamicSetting language="php" methods="tooltip() extraAttributes() extraInputAttributes()" expressions="none" />
