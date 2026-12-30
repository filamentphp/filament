---
title: Grouping rows
---

## Introduction

You may group records that share a value under a heading. Define the groupings on the resource's [list](../resources/overview#filtering-and-sorting-a-list) so the table, [API](../resources/api#grouping-records) and [data source](../resources/data-sources) use the same rules:

```php
use Filament\Resources\RecordList;
use Filament\Resources\Resource;

class OrderResource extends Resource
{
    public function configureList(RecordList $list): RecordList
    {
        return $list
            ->defaultGroup('status');
    }
}
```

The caller must be able to read the attribute, but you don't need to display it as a column. Use numbered or simple pagination. Cursor pagination doesn't support grouping.

## Setting the default grouping direction

Groups appear in ascending order by default. To reverse them, pass `desc` as the `direction`:

```php
use Filament\Resources\RecordList;

RecordList::make()
    ->defaultGroup('status', direction: 'desc');
```

## Allowing users to choose between groupings

Use `groups()` to let users choose how to group records. Include the default in the choices to let users switch to another grouping or select **No grouping**:

```php
use Filament\Resources\RecordList;
use Filament\Tables\Grouping\Group;

RecordList::make()
    ->groups([
        Group::make('status')
            ->collapsible(),
        'customer.name',
        Group::make('ordered_at')
            ->date(),
    ])
    ->defaultGroup('status');
```

<DynamicSetting language="php" methods="groups() defaultGroup()" expressions="none" />

The `groups()` callback may request the inherited `$groups`. Use `groups([])` to remove the choices and `defaultGroup(null)` to clear an inherited default.

## Grouping records when paginating a resource

When calling `paginate()` on a resource, pass `grouping: 'status'` and `groupingDirection: 'desc'` to choose a grouping. Pass `grouping: ''` to clear it. Each grouped `Record` includes a `group` array with `id`, `key`, `title` and an optional `description`.

## Grouping by a relationship attribute

Use dot notation for a direct `BelongsTo` or `HasOne` relationship on a [query table](#grouping-a-standalone-table) or resource table. On a resource, allow the relationship and include its attribute if you declare attributes:

```php
use App\Models\Order;
use Filament\Resources\Attribute;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;

Resource::make(Order::class)
    ->relationships(['customer'])
    ->attributes([Attribute::make('number'), Attribute::make('customer.name')])
    ->list(RecordList::make()->groups(['customer.name']));
```

## Setting a grouping label

Use `label()` to replace the label Filament generates from the group ID. To use a different attribute, pass its name to `column()`:

```php
use Filament\Tables\Grouping\Group;

Group::make('delivery')
    ->column('status')
    ->label('Delivery status');
```

<DynamicSetting language="php" methods="label()" expressions="none" />

## Setting a group title

By default, Filament prefixes the title with the grouping label, such as **Status: sent**. Use `titlePrefixedWithLabel(false)` to hide the prefix and `getTitleFromRecordUsing()` to format the title:

```php
use Filament\Resources\Record;
use Filament\Tables\Grouping\Group;

Group::make('status')
    ->titlePrefixedWithLabel(false)
    ->getTitleFromRecordUsing(static fn (Record $record): string => ucfirst($record->attributes['status'] ?? ''));
```

The callbacks receive a `Record` with the attributes the caller may read on that record. Check for a missing grouping value if access varies by record. Return the same plain text for every record in a group.

## Adding a group description

Use `getDescriptionFromRecordUsing()` to show text below the title. Return `null` to omit the description:

```php
use Filament\Tables\Grouping\Group;

Group::make('status')
    ->getDescriptionFromRecordUsing(static fn (string $title): ?string => $title === 'sent' ? 'On the way to the customer' : null);
```

## Grouping by date

Use `date()` to group timestamps by calendar day. The key is `YYYY-MM-DD`. Undated records share a `null` key:

```php
use Filament\Tables\Grouping\Group;

Group::make('ordered_at')
    ->date();
```

## Setting a group key

Filament identifies a group by the grouping ID and the value's string key, independently of its title. Use `getKeyFromRecordUsing()` to change the key, for example to group `gb` and `GB` together.

## Customizing the group order

If you combine values into one key, use `orderQueryUsing()` to keep matching records together before pagination:

```php
use Filament\Resources\Record;
use Filament\Tables\Grouping\Group;
use Illuminate\Database\Eloquent\Builder;

Group::make('country')
    ->getKeyFromRecordUsing(static fn (Record $record): string => strtolower($record->attributes['country'] ?? ''))
    ->getTitleFromRecordUsing(static fn (Record $record): string => strtoupper($record->attributes['country'] ?? ''))
    ->orderQueryUsing(static fn (Builder $query, string $direction) => $query
        ->orderByRaw($direction === 'desc' ? 'lower(country) desc' : 'lower(country) asc'));
```

Only change the ordering. Within each group, Filament applies the list sort and breaks ties with the record key. A group that spans pages has a heading on each page.

## Summarizing groups

A grouped table shows each group's [summaries](summaries#summarizing-groups-of-records) after its records. You may [show them in the group heading](summaries#showing-group-summaries-in-the-group-heading) or [show only group summaries](summaries#showing-only-group-summaries).

## Allowing users to collapse groups

Use `collapsible()` to let users hide a group's rows:

```php
use Filament\Tables\Grouping\Group;

Group::make('status')
    ->collapsible();
```

## Collapsing groups by default

To start with collapsible groups closed, use `collapsedGroupsByDefault()` on the table:

```php
use Filament\Tables\Table;

Table::make()
    ->collapsedGroupsByDefault();
```

## Showing the grouping controls in a dropdown

On narrow screens, users open a dropdown to choose the grouping and direction. Use `groupingSettingsInDropdownOnDesktop()` to show the dropdown on wider screens too.

## Customizing the dropdown trigger

Use `groupRecordsTriggerAction()` to customize the action that opens the dropdown:

```php
use Filament\Actions\Action;
use Filament\Tables\Table;

Table::make()
    ->groupingSettingsInDropdownOnDesktop()
    ->groupRecordsTriggerAction(static fn (Action $action): Action => $action
        ->button()
        ->label('Group orders'));
```

## Hiding the grouping controls

Use `groupingDirectionSettingHidden()` to hide the direction alone, or `groupingSettingsHidden()` to hide both controls.

<DynamicSetting language="php" methods="collapsedGroupsByDefault() groupingSettingsInDropdownOnDesktop() groupingDirectionSettingHidden() groupingSettingsHidden()" expressions="none" />

## Grouping a standalone table

Pass a list to `list()` on a standalone table. Settings you specify on the table, such as `paginated()`, override the list defaults in either order:

```php
use App\Models\Order;
use Filament\Resources\RecordList;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->query(Order::query())
    ->list(RecordList::make()->groups(['status']))
    ->columns([TextColumn::make('number')]);
```

If you [supply your own records](overview#supplying-your-own-records), request `?string $grouping` and `string $groupingDirection` in the callback. Offer only groupings your source can order before pagination, and return the grouping value with each record.
