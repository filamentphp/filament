---
title: Layout
---

## Stacking columns on mobile

Use `stackedOnMobile()` to display each value below its label on screens smaller than `sm`. Larger screens keep the usual table headings:

```php
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->columns([
        TextColumn::make('name'),
        TextColumn::make('email'),
    ])
    ->stackedOnMobile();
```

<DynamicSetting language="php" methods="stackedOnMobile()" expressions="none" />

## Hiding columns responsively

Use `visibleFrom()` to show a column at a breakpoint and above, or `hiddenFrom()` to hide it from that breakpoint. You may also apply either method to a layout component:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('phone')
    ->visibleFrom('md')
    ->hiddenFrom('xl');
```

<DynamicSetting language="php" methods="visibleFrom() hiddenFrom()" expressions="none" />

Responsive visibility and collapsed panels leave the values in the browser. Authorize access to sensitive attributes on the server.

## Splitting a row into columns

Use `Split` to place columns side by side. Call `from('md')` to stack them below `md`:

```php
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\TextColumn;

Split::make([
    TextColumn::make('name'),
    TextColumn::make('status'),
])
    ->from('md');
```

<DynamicSetting language="php" methods="from()" expressions="none" />

Custom layouts take precedence over mobile stacking and disable the column manager.

### Controlling column width

By default, columns share the available width. Use `grow(false)` to keep a column at its natural width.

<DynamicSetting language="php" methods="grow()" expressions="none" />

### Stacking columns within a split

Use `Stack` to display the name and email vertically beside the status:

```php
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->columns([
        Split::make([
            Stack::make([
                TextColumn::make('name')
                    ->sortable()
                    ->grow(false),
                TextColumn::make('email')
                    ->grow(false),
            ])
                ->space(1)
                ->alignEnd(),
            TextColumn::make('status')
                ->grow(false),
        ])
            ->from('md'),
    ]);
```

### Aligning stacked content

Stacks align to the start by default. Use `alignEnd()` on the stack and `grow(false)` on its children to align them to the end.

<DynamicSetting language="php" methods="alignment()" expressions="none" />

### Spacing stacked content

Stacks have no gap by default. Pass `1`, `2`, `3` or a CSS class to `space()` to add a gap.

<DynamicSetting language="php" methods="space()" expressions="none" />

## Arranging columns in a grid

Use a `Grid` to line up values across records. A single number sets the count from `lg` upwards. Use `columnSpanFull()` to span the entire grid:

```php
use Filament\Tables\Columns\Layout\Grid;
use Filament\Tables\Columns\TextColumn;

Grid::make(['md' => 3])
    ->schema([
        TextColumn::make('name')
            ->columnSpan(['md' => 2]),
        TextColumn::make('status'),
    ]);
```

## Collapsing extra details

Add one top-level `Panel` alongside the main columns and call `collapsible()` to hide its contents until the user expands the record:

```php
use Filament\Tables\Columns\Layout\Panel;
use Filament\Tables\Columns\TextColumn;

Panel::make([
    TextColumn::make('notes'),
])
    ->collapsible();
```

Only the last collapsible top-level group appears in the details area. Nested groups display inline.

Use `collapsed(false)` to start expanded, or pass a callback to expand urgent records and hide details for closed records:

```php
use Filament\Resources\Record;
use Filament\Tables\Columns\Layout\Panel;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Table::make()
    ->columns([
        TextColumn::make('status'),
        Panel::make([
            TextColumn::make('notes'),
        ])
            ->collapsed(static fn (Record $record): bool => $record->attributes['status'] !== 'urgent')
            ->hidden(static fn (?Record $record): bool => ($record?->attributes['status'] ?? null) === 'closed'),
    ]);
```

## Hiding columns and groups by record

Use `hidden()` or `visible()` to show a column or group for specific records. These callbacks also receive `null` for `$record` when Filament determines which columns can be searched or sorted.

Returning `false` from `hidden()` without a record keeps any configured searches and sorts available. Hiding a value on one row does not filter the query.

Layout callbacks can request `$table` and `$rowLoop`. In a custom layout, `$rowLoop` describes the top-level item and `$rowLoop->parent` describes the record's position on the page. The loop is `null` for table-wide settings and direct edits.

<DynamicSetting language="php" methods="collapsed() hidden() visible() extraAttributes()" expressions="none" />
