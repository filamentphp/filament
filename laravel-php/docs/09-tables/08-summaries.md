---
title: Summaries
---

## Introduction

You may show summaries, such as sums, averages, counts and ranges, below a table's records. Define them on the resource's [list](../resources/overview#filtering-and-sorting-a-list), so the table, the [API](../resources/api#summarizing-records) and your own code read the same figures. Each summary appears under the column with the same name:

```php
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\Summarizers\Average;
use Filament\Tables\Columns\Summarizers\Sum;

class OrderResource extends Resource
{
    public function configureList(RecordList $list): RecordList
    {
        return $list
            ->summarize('total', [
                Sum::make(),
                Average::make(),
            ]);
    }
}
```

Filament calculates summaries in the database over the records the list matches, after tenancy, the list's query, filters and searches. A table only shows summaries of visible columns.

[Data sources](../resources/data-sources) don't support summaries, so adding one to a source's list, or to a resource or table that reads a source, raises a configuration error.

By default, a table with numbered pagination shows a summary of the current page and of all matching records. When every record fits on one page, it shows one summary. Simple and cursor pagination only summarize the current page, unless you [summarize all records](#choosing-which-summaries-to-show).

## Available summarizers

Filament ships with four summarizers: [average](#average), [count](#count), [range](#range) and [sum](#sum). You may also [create your own](#custom-summaries).

Each summary has an ID, which defaults to the attribute and the summarizer's name, such as `total_sum` or `total_average`. Pass an ID to `make()` to use another one. A summary with the same ID replaces an earlier one:

```php
use Filament\Tables\Columns\Summarizers\Sum;

Sum::make('revenue');
```

## Average

`Average` calculates the average of the non-null values:

```php
use Filament\Resources\RecordList;
use Filament\Tables\Columns\Summarizers\Average;

RecordList::make()
    ->summarize('rating', Average::make());
```

## Count

`Count` counts the records. To count only some of them, [scope the dataset](#scoping-the-dataset):

```php
use Filament\Resources\RecordList;
use Filament\Tables\Columns\Summarizers\Count;
use Illuminate\Database\Query\Builder;

RecordList::make()
    ->summarize('is_published', Count::make()
        ->label('Published')
        ->query(static fn (Builder $query) => $query->where('is_published', true)));
```

## Range

`Range` finds the lowest and highest values:

```php
use Filament\Resources\RecordList;
use Filament\Tables\Columns\Summarizers\Range;

RecordList::make()
    ->summarize('price', Range::make());
```

A range over a single value shows it once.

### Date range

Use `minimalDateTimeDifference()` to show dates when they fall on different days, and dates with times on the same day. Identical dates and times appear once:

```php
use Filament\Tables\Columns\Summarizers\Range;

Range::make()
    ->minimalDateTimeDifference();
```

Timestamps use the application's timezone, unless you pass a `timezone`. Date-only values never move to another day.

### Text range

Use `minimalTextualDifference()` to show only the beginning of each text, up to the first character that differs:

```php
use Filament\Tables\Columns\Summarizers\Range;

Range::make()
    ->minimalTextualDifference();
```

### Including null values in the range

A range leaves out `null` values by default. Use `excludeNull(false)` to treat `null` as the lowest value.

## Sum

`Sum` adds up the values:

```php
use Filament\Resources\RecordList;
use Filament\Tables\Columns\Summarizers\Sum;

RecordList::make()
    ->summarize('total', Sum::make());
```

The sum and average of no values are empty, while the count is zero. Use a [placeholder](#adding-a-placeholder) to show text instead.

## Setting a label

Use `label()` to replace the default label, or pass an empty string to remove it:

```php
use Filament\Tables\Columns\Summarizers\Sum;

Sum::make()
    ->label('Revenue');
```

### Hiding a summary's label

Use `hiddenLabel()` to hide the label visually while keeping it for assistive technology.

## Scoping the dataset

Use `query()` to narrow the records a summary covers. The callback receives a database query of the summarized records:

```php
use Filament\Tables\Columns\Summarizers\Sum;
use Illuminate\Database\Query\Builder;

Sum::make('paid')
    ->query(static fn (Builder $query) => $query->where('status', 'paid'));
```

## Formatting

Summaries have their own formatting, like [text entries](../infolists/text-entry). `Average`, `Count` and `Sum` format numbers in the application's locale by default.

### Number formatting

Use `numeric()` to set the decimal places, separators or locale:

```php
use Filament\Tables\Columns\Summarizers\Average;

Average::make()
    ->numeric(decimalPlaces: 1);
```

### Currency formatting

Use `money()` to format the value as a currency:

```php
use Filament\Tables\Columns\Summarizers\Sum;

Sum::make()
    ->money('EUR', divideBy: 100);
```

### Limiting text length

Use `limit()` to shorten long values.

### Adding a prefix or suffix

Use `prefix()` and `suffix()` to add text around the value. A range adds them to both ends.

### Adding a placeholder

Use `placeholder()` to show text when the summary is empty.

### Rendering HTML and Markdown

Use `html()` or `markdown()` to render the formatted value as HTML or Markdown, which the browser sanitizes:

```php
use Filament\Tables\Columns\Summarizers\Sum;

Sum::make()
    ->formatStateUsing(static fn (?int $state): string => "<strong>{$state}</strong>")
    ->html();
```

<DynamicSetting language="php" methods="label() numeric() money() limit() prefix() suffix() placeholder() html() markdown()" expressions="none" />

## Summarizing related values

A table may summarize a related value it displays, such as `customer.credit`, through a readable to-one relationship.

On a many-to-many relationship table, [allow duplicate records](../resources/managing-relationships#allowing-duplicate-records) to include the related record's value once for each link. To summarize a column on the pivot table itself, base the list on a pivot model with its own key.

## Custom summaries

Use `using()` to calculate a summary yourself. The callback receives the database query of the summarized records and the attribute's column in it. A related attribute such as `customer.credit` arrives as an internal alias of its value:

```php
use Filament\Tables\Columns\Summarizers\Summarizer;
use Illuminate\Database\Query\Builder;

Summarizer::make('first_name')
    ->label('First name')
    ->using(static fn (Builder $query, string $attribute): ?string => $query->min($attribute));
```

## Conditionally hiding a summary

Use `hidden()` or `visible()` to hide a summary from the table, the API and your own code.

## Restricting summaries to readable attributes

A summary needs an attribute the caller may view without a specific record. Filament leaves out a summary whose attribute has a per-record view rule, because the rule can't apply to a total. For the same reason, a table grouped by such an attribute has no group summaries.

## Choosing which summaries to show

Use `summaries()` to choose whether the table shows the current page and all matching records. Pass `allTableCondition: true` to summarize all records with simple or cursor pagination:

```php
use Filament\Resources\RecordList;
use Filament\Tables\Enums\PaginationMode;

RecordList::make()
    ->paginationMode(PaginationMode::Simple)
    ->summaries(allTableCondition: true);
```

A standalone table also has `summaries()`. On a resource table, it applies when the list doesn't set it.

## Summarizing groups of records

A [grouped](grouping) table also summarizes each group. A group's summary covers all its records and appears after its last one, so a group that continues on the next page shows its summary there. Cursor pagination doesn't summarize groups.

### Showing group summaries in the group heading

Use `summariesInHeader()` to show a group's summary in its heading instead. It stays visible on every page and when the group is collapsed:

```php
use Filament\Tables\Grouping\Group;

Group::make('status')
    ->summariesInHeader();
```

### Showing only group summaries

Use `groupsOnly()` on the table to hide the records and show one row per group. Pagination then counts groups:

```php
use Filament\Tables\Table;

Table::make()
    ->groupsOnly();
```

Groups-only tables need numbered or simple pagination and a query, not [your own records](overview#supplying-your-own-records). They order groups by their keys and ignore `orderQueryUsing()`. When the current grouping can't be summarized, for example because the caller hid every summarized column, the table shows its records instead.

### Summarizing groups with a custom key

When a group uses [`getKeyFromRecordUsing()`](grouping#setting-a-group-key), use `groupQueryUsing()` to group the summary query by the same key. Without it, the group has no summaries:

```php
use Filament\Resources\Record;
use Filament\Tables\Grouping\Group;
use Illuminate\Database\Query\Builder;

Group::make('country')
    ->getKeyFromRecordUsing(static fn (Record $record): string => strtolower($record->attributes['country'] ?? ''))
    ->groupQueryUsing(static fn (Builder $query) => $query->groupByRaw('lower(country)'));
```

Group by one column or one raw expression without bindings, such as `lower(country)`.

## Summarizing records in your own code

Use `summarize()` on the [resource registered on your panel](../resources/overview#finding-a-record-and-listing-records) to read summaries of all matching records, for example in a widget. Pass the list, filters and searches the table would use:

```php
use Filament\Panel;

function paidRevenue(Panel $panel): mixed
{
    return $panel->getResource('orders')->summarize('revenue', filters: ['status' => 'paid']);
}
```

Pass several IDs to receive their values keyed by ID. The values are raw, such as a number or `null`, or the lowest and highest values of a range. Filament throws `InvalidArgumentException` for an unknown or unavailable summary, list, filter or search.

## Summarizing a standalone table

Pass a list with summaries to `list()` on a standalone table:

```php
use App\Models\Order;
use Filament\Resources\RecordList;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->query(Order::query())
    ->list(RecordList::make()->summarize('total', Sum::make()))
    ->columns([
        TextColumn::make('number'),
        TextColumn::make('total'),
    ]);
```

If you [supply your own records](overview#supplying-your-own-records), only summaries with `using()` apply, and groups have no summaries. The callback receives the same arguments as your records callback, plus `$scope`, which is `page` or `all`, and the current page's `$records`.
