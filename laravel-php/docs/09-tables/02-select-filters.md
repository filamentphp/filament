---
title: Select filters
---

## Introduction

Use `SelectFilter` to filter a table by a set of options. By default, it matches the attribute with the same name:

```php
use Filament\Resources\Filters\SelectFilter;

SelectFilter::make('status')
    ->options([
        'draft' => 'Draft',
        'reviewing' => 'Reviewing',
        'published' => 'Published',
    ]);
```

You may also pass a collection, an [enum class](../resources/enums) or a callback to `options()`. Filament rejects a value that isn't one of the options, in the table, `paginate()` and the [API](../resources/api).

## Customizing the attribute used by a select filter

Use `attribute()` to match a different attribute:

```php
use Filament\Resources\Filters\SelectFilter;

SelectFilter::make('status')
    ->options([
        'draft' => 'Draft',
        'reviewing' => 'Reviewing',
        'published' => 'Published',
    ])
    ->attribute('status_id');
```

## Multi-select filters

Use `multiple()` to let users choose several options. A record matches if it matches any chosen option:

```php
use Filament\Resources\Filters\SelectFilter;

SelectFilter::make('status')
    ->multiple()
    ->options([
        'draft' => 'Draft',
        'reviewing' => 'Reviewing',
        'published' => 'Published',
    ]);
```

Pass several values to the API by repeating the parameter, as in `?filter[status][]=draft&filter[status][]=reviewing`. When you [supply your own records](overview#supplying-your-own-records), `$filters['status']` holds the list of chosen values.

<DynamicSetting language="php" methods="multiple()" expressions="none" />

## Relationship select filters

Use `relationship()` to load the options from a `BelongsTo` or `BelongsToMany` relationship of the table's model. The second argument names the attribute that labels each option. `authorizeOptionUsing()` is required: return `true` or an allowed authorization response for each related `$record` the user may choose:

```php
use App\Models\User;
use Filament\Resources\Filters\SelectFilter;
use Illuminate\Support\Facades\Gate;

SelectFilter::make('author')
    ->relationship('author', 'name')
    ->authorizeOptionUsing(static fn (User $record): bool => Gate::allows('view', $record));
```

Filament checks each option when listing it and checks every chosen record again before filtering. A relationship filter isn't one attribute, so register it only for users who may filter by the relationship. Filament loads the options a page at a time as the user scrolls.

### Searching select filter options

Use `searchable()` to let users search the options. To search other attributes of the related model, pass their names:

```php
use Filament\Resources\Filters\SelectFilter;

SelectFilter::make('author')
    ->relationship('author', 'name')
    ->authorizeOptionUsing(static fn (): bool => true)
    ->searchable(['name', 'email']);
```

A multiple relationship filter is searchable unless you call `searchable(false)`. Filament labels chosen records even when they're outside the current results.

### Preloading the select filter relationship options

A searchable relationship filter starts without options. Use `preload()` to list them before the user searches:

```php
use Filament\Resources\Filters\SelectFilter;

SelectFilter::make('author')
    ->relationship('author', 'name')
    ->authorizeOptionUsing(static fn (): bool => true)
    ->searchable()
    ->preload();
```

<DynamicSetting language="php" methods="searchable() preload()" expressions="none" />

### Filtering empty relationships

By default, a chosen option only matches records with a related record. Pass `hasEmptyOption: true` to add a "None" option that matches records without one:

```php
use Filament\Resources\Filters\SelectFilter;

SelectFilter::make('author')
    ->relationship('author', 'name', hasEmptyOption: true)
    ->authorizeOptionUsing(static fn (): bool => true);
```

Use `emptyRelationshipOptionLabel()` to rename the option:

```php
use Filament\Resources\Filters\SelectFilter;

SelectFilter::make('author')
    ->relationship('author', 'name', hasEmptyOption: true)
    ->authorizeOptionUsing(static fn (): bool => true)
    ->emptyRelationshipOptionLabel('No author');
```

The empty option has the value `__empty`, as in `?filter[author]=__empty`.

<DynamicSetting language="php" methods="emptyRelationshipOptionLabel()" expressions="none" />

### Customizing relationship option labels

Use `getOptionLabelFromRecordUsing()` to label each option from its related record. The filter indicator uses the same labels:

```php
use App\Models\User;
use Filament\Resources\Filters\SelectFilter;

SelectFilter::make('author')
    ->relationship('author')
    ->authorizeOptionUsing(static fn (): bool => true)
    ->getOptionLabelFromRecordUsing(static fn (User $record): string => "{$record->name} ({$record->email})");
```

### Customizing the select filter relationship query

Pass a callback as the third argument of `relationship()` to modify the query that retrieves the options. Filament only accepts chosen records that this query returns:

```php
use Filament\Resources\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;

SelectFilter::make('author')
    ->relationship('author', 'name', static fn (Builder $query) => $query->whereNotNull('email_verified_at'))
    ->authorizeOptionUsing(static fn (): bool => true);
```

Group any `orWhere()` conditions inside a `where()` callback so the query's other conditions still apply.

## Disabling placeholder selection

Use `selectablePlaceholder(false)` to stop users from choosing the placeholder to clear the filter. Users can still clear it by removing its indicator or choosing **Reset**:

```php
use Filament\Resources\Filters\SelectFilter;

SelectFilter::make('status')
    ->options([
        'draft' => 'Draft',
        'reviewing' => 'Reviewing',
        'published' => 'Published',
    ])
    ->default('draft')
    ->selectablePlaceholder(false);
```

## Using the JavaScript select

A single select filter with fixed options uses the browser's native control unless it's searchable. Use `native(false)` to use the JavaScript select instead:

```php
use Filament\Resources\Filters\SelectFilter;

SelectFilter::make('status')
    ->options([
        'draft' => 'Draft',
        'reviewing' => 'Reviewing',
        'published' => 'Published',
    ])
    ->native(false);
```

<DynamicSetting language="php" methods="native()" expressions="none" />

## Limiting the number of options

Use `optionsLimit()` to change how many options a searchable filter displays, or how many options a relationship filter loads at a time. The default is 50:

```php
use Filament\Resources\Filters\SelectFilter;

SelectFilter::make('author')
    ->relationship('author', 'name')
    ->authorizeOptionUsing(static fn (): bool => true)
    ->searchable()
    ->optionsLimit(20);
```

<DynamicSetting language="php" methods="selectablePlaceholder() optionsLimit()" expressions="none" />
