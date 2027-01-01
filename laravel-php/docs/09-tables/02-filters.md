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

To match an attribute exactly, use [a `TextFilter`](../resources/overview#filtering-and-sorting-a-list) or a [`SelectFilter`](select-filters) instead. To choose between true, false and all records, use a [ternary filter](ternary-filters). A named condition doesn't depend on a readable attribute, so only register it for callers who may filter by it.

To let users combine conditions with AND and OR, add a [query builder](query-builder) to the table.

## Applying a filter by default

Use `default()` on a `SelectFilter` or `TextFilter` to filter the table when it first loads. Users can remove the filter and choose **Reset** to restore the default:

```php
use Filament\Resources\Filters\SelectFilter;

SelectFilter::make('status')
    ->options(['open' => 'Open', 'closed' => 'Closed'])
    ->default('open');
```

Filament ignores a default that isn't in the select's options. Use `default(null)` to remove a previously configured default.

You may also pass a closure to `default()`. It can request the current `$filter` or `$user` and return `null` for no default.

## Applying filters as users edit

By default, changes take effect when users choose **Apply filters**. Use `deferFilters(false)` to apply changes as users edit, after a short pause for text input:

```php
use Filament\Tables\Table;

Table::make()
    ->deferFilters(false);
```

<DynamicSetting language="php" methods="deferFilters()" expressions="none" />

## Positioning filters

By default, filters open in a dropdown. To display them above the table, pass `FiltersLayout::AboveContent` to the `layout` argument of `filters()`:

```php
use Filament\Resources\Filters\TextFilter;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;

Table::make()
    ->filters([
        TextFilter::make('customer'),
        TextFilter::make('reference'),
        TextFilter::make('country'),
    ], layout: FiltersLayout::AboveContent)
    ->filtersFormColumns(3);
```

You may also set the layout independently with `filtersLayout()`:

```php
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;

Table::make()
    ->filtersLayout(FiltersLayout::Modal);
```

Omitting `layout` in `filters()` keeps the current layout. Use `filtersLayout(null)` to restore the dropdown.

<DynamicSetting language="php" methods="filtersLayout()" expressions="none" />

### Displaying filters above or below the table

Use `AboveContentCollapsible` for a panel above the table that starts collapsed, or `BelowContent` to display filters below pagination.

### Displaying filters beside the table

`BeforeContent` and `AfterContent` place filters beside the table. Use `BeforeContentCollapsible` or `AfterContentCollapsible` for a side panel that starts collapsed. When the table is narrow, the filters open in a dropdown instead.

### Hiding the filter controls

Use `Hidden` to hide the default controls. Filters you place in the header or footer stay visible. Users can still remove applied filters using their indicators.

### Arranging filters in columns

Above and below the table, filters use one column by default, two at `sm`, three at `lg`, four at `xl` and five at `2xl`. Other layouts use one column.

Pass an integer to `filtersFormColumns()` to set the number of columns from the `lg` breakpoint up. To use different counts at different breakpoints, pass an array:

```php
use Filament\Tables\Table;

Table::make()
    ->filtersFormColumns(['md' => 2, 'xl' => 3]);
```

Use `filtersFormColumns(null)` to restore the default columns for the current layout.

<DynamicSetting language="php" methods="filtersFormColumns()" expressions="none" />

## Customizing the filters trigger action

Use `filtersTriggerAction()` to customize the button that opens the filters. You may also use the action's [modal](../actions/modals) to open the filters in a slide-over:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;
use Filament\Tables\Table;

Table::make()
    ->filtersTriggerAction(
        static fn (Action $action): Action => $action
            ->button()
            ->label('Refine')
            ->modal(Modal::make()->slideOver()),
    );
```

The trigger action controls how the button and modal look. The table supplies the filter fields and footer actions, so you can't add custom modal content or extra footer actions here.

Use `filtersTriggerAction(null)` to restore the default icon button.

## Displaying filters in multiple places

Define the filters once on the table. In the [header or footer](overview#replacing-the-header-and-footer), pass their names to `Filters::make()` to display just those filters. For example, display the [query builder](query-builder) inline, the status in a dropdown and the remaining filters in a modal:

```php
use Filament\Actions\Action;
use Filament\Tables\Components\FilterIndicators;
use Filament\Tables\Components\Filters;
use Filament\Tables\Components\Toolbar;
use Filament\Tables\Table;

Table::make()
    ->filtersTriggerAction(static fn (Action $action): Action => $action->button())
    ->header([
        Filters::make(['queryBuilder'])
            ->columns(1),
        Toolbar::make([
            Filters::make(['status'])
                ->dropdown()
                ->triggerAction(static fn (Action $action): Action => $action->label('Status')),
            Filters::make()
                ->modal()
                ->columns(2)
                ->triggerAction(static fn (Action $action): Action => $action->label('More filters')),
        ]),
        FilterIndicators::make(),
    ]);
```

Filters display inline unless you call `dropdown()` or `modal()`. Each filter appears in the first visible panel that names it. The first visible panel without names shows the rest.

**Apply filters**, **Reset** and the trigger's badge apply only to that panel. Unsaved edits in other panels stay in place. `deferFilters()` and `FilterIndicators` apply to the whole table.

### Overriding the table's settings

Each panel uses its own `columns()`, then the table's `filtersFormColumns()`, then the default for that panel's layout. `triggerAction()` customizes the action after the table's `filtersTriggerAction()` runs.

Use `columns(null)` or `triggerAction(null)` to inherit the table's settings again. Use `dropdown(false)` or `modal(false)` to turn off that layout.

Replacing the header removes its default controls. Replacing the footer removes the `BelowContent` panel. Side panels keep any filters you haven't placed elsewhere.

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

Set `default()` on individual fields to fill them when the table first loads and when users choose **Reset**. If the defaults don't pass validation, Filament shows them in the form without applying the condition.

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

### Hiding the filter indicators

Use `hiddenFilterIndicators()` to hide the filter and search indicators above the table. The conditions still apply:

```php
use Filament\Tables\Table;

Table::make()
    ->hiddenFilterIndicators();
```

<DynamicSetting language="php" methods="hiddenFilterIndicators()" expressions="none" />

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
