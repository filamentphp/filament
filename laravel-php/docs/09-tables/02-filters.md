---
title: Filters
---

## Introduction

Use `Filter` to apply a condition when a user checks a box. Filament groups each `query()` callback's conditions so that an `orWhere()` stays inside that filter:

```php
use Filament\Resources\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

Table::make()
    ->filters([
        Filter::make('featured')
            ->label('Featured only')
            ->query(static fn (Builder $query) => $query->where('featured', true)),
    ]);
```

To match an attribute exactly, use [a `TextFilter` or `SelectFilter`](../resources/overview#filtering-and-sorting-a-list) instead. A named condition doesn't depend on a readable attribute, so only register it for callers who may filter by it.

To let users combine conditions with AND and OR, add a [query builder](query-builder) to the table.

## Using a toggle instead of a checkbox

Use `toggle()` to display a switch. To enable the filter when the table first loads, use `default()`:

```php
use Filament\Resources\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;

Filter::make('featured')
    ->toggle()
    ->default()
    ->query(static fn (Builder $query) => $query->where('featured', true));
```

Use `checkbox()` to restore the checkbox, `formComponent()` to supply a boolean field class or `modifyFormFieldUsing()` to customize the field.

<DynamicSetting language="php" methods="label() default()" expressions="none" />

## Filtering soft-deletable records

If your model uses Laravel's `SoftDeletes` trait, add `TrashedFilter` to let users include deleted records or show only deleted records. Register the filter only for users who may view deleted records:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Resources\Filters\TrashedFilter;
use Filament\Tables\Table;

Table::make()
    ->filters(static fn (User $user): array => $user->can('viewDeleted', Project::class)
        ? [TrashedFilter::make()]
        : []);
```

By default, the table excludes deleted records. Use `default(true)` to include them on the first load or `default(false)` to show only deleted records. Clearing the filter excludes them again.

Use `placeholder()`, `trueLabel()` and `falseLabel()` to change the three choices. The selected option's label also appears in the filter indicator:

```php
use Filament\Resources\Filters\TrashedFilter;

TrashedFilter::make()
    ->label('Projects')
    ->placeholder('Current projects')
    ->trueLabel('Current and deleted projects')
    ->falseLabel('Deleted projects only');
```

<DynamicSetting language="php" methods="label() placeholder() trueLabel() falseLabel() default()" expressions="none" />

For `paginate()` and API reads, register the filter with the same permission check on the resource's [RecordList](../resources/overview#filtering-and-sorting-a-list). The API doesn't use filters registered only on the table.

Pass `filters: ['trashed' => ['value' => '1']]` to `paginate()` or `?filter[trashed][value]=1` to the API to include deleted records. Use `0` instead of `1` to show only deleted records.

## Using a custom filter form

Pass fields to `form()` to collect several values for one condition. Filament validates the fields on the server before passing them to `query()` as `$data`:

```php
use Filament\Forms\Components\TextInput;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\Indicator;
use Illuminate\Database\Eloquent\Builder;

Filter::make('cost')
    ->form([
        TextInput::make('from')
            ->integer(),
        TextInput::make('until')
            ->integer(),
    ])
    ->query(static fn (Builder $query, array $data) => $query
        ->when(filled($data['from']), static fn (Builder $query) => $query->where('budget', '>=', $data['from']))
        ->when(filled($data['until']), static fn (Builder $query) => $query->where('budget', '<=', $data['until'])))
    ->indicateUsing(static fn (array $data) => [
        'from' => filled($data['from']) ? 'From ' . $data['from'] : null,
        'until' => filled($data['until']) ? Indicator::make('Until ' . $data['until']) : null,
    ]);
```

Use fields and layouts that support [direct submission](../panels/pages#submitting-a-form-directly), without uploads, repeaters, polling or lazy loading. Use fixed options for selects.

Set initial values with `default()` on the individual fields. If the defaults don't pass validation, Filament shows them in the form without applying the condition.

<DynamicSetting language="php" methods="form()" expressions="none" />

## Customizing the filter indicators

By default, an active filter displays its label above the table. Use `indicator()` to change it, or `indicateUsing()` to return one indicator for each filled field as shown above.

Use the field name as the array key or call `removeField('from')` to clear just that field when the user removes the indicator. Without a field name, removing the indicator clears the whole filter.

To hide the remove button, use `removable(false)`. Users can still edit or reset the filter:

```php
use Filament\Resources\Filters\Indicator;

Indicator::make('Featured only')
    ->color('success')
    ->removable(false);
```

<DynamicSetting language="php" methods="label() color() removable() removeField()" expressions="none" />

## Modifying the base query

Use `baseQuery()` to modify the builder before Filament groups the filter conditions. For example, you may eager load a relationship for the matching records:

```php
use Filament\Resources\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;

Filter::make('assigned')
    ->baseQuery(static fn (Builder $query) => $query->with('assignee'))
    ->query(static fn (Builder $query) => $query->whereNotNull('assignee_id'));
```

The resource, list and tenant restrictions still apply. Never rely on an optional filter to restrict access to records.

## Filtering other data sources

When you [supply your own records](overview#supplying-your-own-records), apply the validated `$filters` in `records()` yourself. For example, `['featured' => true, 'cost' => ['from' => 0, 'until' => 60]]` enables the condition and sets both bounds.

Declare filters on the [resource list](../resources/overview#filtering-and-sorting-a-list) to share them with the [resource API](../resources/api#reading-a-list). Pass the same values to `paginate()` using `filters:` or use `?filter[featured]=true&filter[cost][from]=0&filter[cost][until]=60` on the API. Neither read applies a table filter's default value.

For a multiple select, repeat the field name with `[]`, as in `?filter[matching][status][]=open&filter[matching][status][]=closed`.
