---
title: Layouts
---

## Introduction

Schemas arrange their components in a responsive grid. You may set the [columns](#grid-system) of a component, how many columns each child [spans](#grid-column-spans), and the [spacing](#controlling-spacing-between-components) between them.

## Centering a schema

Use `Center` to center a schema horizontally and vertically in the available space. By default, the schema uses the available width. You may limit it with `maxWidth()`:

```php
use Filament\Schemas\Components\Center;
use Filament\Schemas\Components\Section;
use Filament\Width;

Center::make()
    ->maxWidth(Width::Large)
    ->schema([
        Section::make('Project brief')
            ->schema(['Describe the goals of your project.']),
    ]);
```

<DynamicSetting language="php" methods="maxWidth()" expressions="browser" />

Use `maxWidth(null)` to remove the limit. To align components in a row instead, use `Schema::center()`.

## Adding a simple header

Use `SimpleHeader` for a centered page heading, with the panel's [logo](../panels/overview#adding-a-logo) above it. You may add components below it with `schema()`:

```php
use Filament\Schemas\Components\SimpleHeader;
use Filament\Schemas\Components\Text;

SimpleHeader::make('Welcome back')
    ->schema([
        Text::make('Sign in to view your projects.'),
    ]);
```

<DynamicSetting language="php" methods="heading()" expressions="browser" />

To hide the logo, pass `false` to `logo()`:

```php
use Filament\Schemas\Components\SimpleHeader;

SimpleHeader::make('Create your team')
    ->logo(false);
```

<DynamicSetting language="php" methods="logo()" expressions="browser" />

## Grouping fields in a fieldset

Use `Fieldset` to group related components under a legend. It has a border and two columns from 64rem wide by default. You may set a different grid with `columns()`:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;

Fieldset::make('Address')
    ->columns(['default' => 1, 'md' => 2])
    ->schema([
        TextInput::make('city'),
        TextInput::make('country'),
    ]);
```

The legend names the group for screen readers. Each field keeps its own label and validation messages. A fieldset may contain fields, read-only entries and nested layouts, and does not submit or save data on its own.

You may replace the legend with `label()`, or remove it with `label(null)`. Keep a meaningful legend when the group needs an accessible name. `columns()` updates only the breakpoints you set, retaining the default two columns at `lg` unless you override it.

<DynamicSetting language="php" methods="label()" expressions="browser" />

### Using HTML in the legend

You may pass an `HtmlString` to `make()` or `label()` for an HTML legend. Filament sanitizes it to inline formatting before rendering:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;
use Illuminate\Support\HtmlString;

Fieldset::make(new HtmlString('<strong>Billing</strong> address'))
    ->schema([
        TextInput::make('city'),
        TextInput::make('country'),
    ]);
```

### Hiding the legend

Use `hiddenLabel()` to visually hide the legend while keeping the group's accessible name:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;

Fieldset::make('Address')
    ->hiddenLabel()
    ->schema([
        TextInput::make('city'),
        TextInput::make('country'),
    ]);
```

Use `hiddenLabel(false)` to show it again. Removing the legend with `label(null)` also removes its accessible name.

Links in a hidden legend render as text so they cannot receive focus.

<DynamicSetting language="php" methods="hiddenLabel()" expressions="browser" />

### Marking the legend as required

Use `markAsRequired()` to show a required mark beside the legend. The group announces the mark to screen readers; it does not make its child fields required or change their validation:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;

Fieldset::make('Address')
    ->markAsRequired()
    ->schema([
        TextInput::make('city')
            ->required(),
        TextInput::make('country')
            ->required(),
    ]);
```

Use `markAsRequired(false)` or `markAsRequired(null)` to remove the mark. Child validation rules do not add a group-level mark automatically.

<DynamicSetting language="php" methods="markAsRequired()" expressions="browser" />

### Removing the border from a fieldset

Use `contained(false)` to remove the border without removing the legend or its association with the fields:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;

Fieldset::make('Address')
    ->contained(false)
    ->schema([
        TextInput::make('city'),
        TextInput::make('country'),
    ]);
```

Use `contained()` or `contained(true)` to restore the border.

<DynamicSetting language="php" methods="contained()" expressions="browser" />

Like other containers, fieldsets support [state paths](overview#nesting-state), visibility, disabling, [schema callbacks](overview#working-out-components-from-the-forms-state) and [relationships](../forms/persistence#saving-owned-relationships).

## Arranging content with flex

Use `Flex` to place ordinary schema components side by side with flexible widths. Set `from()` to stack them below a breakpoint:

```php
use Filament\Breakpoint;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Section;

Flex::make([
    Section::make('Details')
        ->schema([
            TextInput::make('name'),
            TextInput::make('email'),
        ]),
    Section::make('Publishing')
        ->grow(false)
        ->schema([
            TextInput::make('status'),
        ]),
])
    ->from(Breakpoint::Md);
```

The breakpoints are `Breakpoint::Sm` (40rem), `Md` (48rem), `Lg` (64rem), `Xl` (80rem) and `TwoXl` (96rem). You may also pass their string values: `sm`, `md`, `lg`, `xl` and `2xl`. Callbacks and expression results accept both enums and strings.

By default, or with `from(null)`, `from(Breakpoint::Default)` or `from('default')`, the layout is horizontal at every width.

Children grow equally by default, except actions and action groups, which keep their natural width. Use `grow(false)` to keep a child's natural width; `grow()` or `grow(true)` enables growth, and `grow(null)` restores the default. Growth works on fields, entries, actions and custom components too, and only affects immediate children of a flex layout.

<DynamicSetting language="php" methods="from() grow()" expressions="browser" />

Flex accepts a `Schema` or a schema callback, and reuses `gap(false)` and `dense()` for spacing. Its immediate children do not use grid columns or spans; each child's own schema may still use a grid.

`Flex` never creates a form. Child state paths, visibility, validation and server methods work as they do in other layouts.

### Aligning flex children

Children follow schema order in both reading directions. If the row contains only actions, define the primary action first. Filament reverses the row when you align it to the end, so the primary action stays at the outer edge.

Use `alignment()` to position children along the row and `verticalAlignment()` to position them vertically. Alignments apply while the layout is horizontal; stacked children use the available width:

```php
use Filament\Alignment;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Text;
use Filament\VerticalAlignment;

Flex::make([
    Text::make('Draft')
        ->grow(false),
    Text::make('Last saved today')
        ->grow(false),
])
    ->from('sm')
    ->alignment(Alignment::Between)
    ->verticalAlignment(VerticalAlignment::Center);
```

Both default to `Start`. Horizontal alignment supports `Start`, `Center`, `End` and `Between`; `Left` aliases `Start`, `Right` aliases `End`, and `Justify` aliases `Between`. Vertical alignment supports `Start`, `Center` and `End`. Passing `null` restores the corresponding default.

You may also use `alignStart()`, `alignCenter()`, `alignEnd()`, `alignBetween()`, `alignLeft()`, `alignRight()`, `alignJustify()`, `verticallyAlignStart()`, `verticallyAlignCenter()` and `verticallyAlignEnd()`. Each shortcut accepts a boolean or callback condition; `false` restores the default. The last setter or shortcut replaces the previous setting.

<DynamicSetting language="php" methods="alignment() verticalAlignment()" expressions="browser" />

## Grouping components without a box

Use `Group` to apply settings to several components without adding a visible box. For example, use `statePath()` to nest the fields under `address`:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Group;

Group::make([
    TextInput::make('city'),
    TextInput::make('country'),
])
    ->statePath('address');
```

Without `statePath()`, the fields keep their original paths. Neither `Group` nor `Grid` creates a form or saves data on its own.

## Grid system

Sections, unordered lists, forms, repeaters and custom components arrange their children in columns with `columns()`. With `columns(2)`, these fields sit side by side from 64rem wide and stack on narrower screens:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Address')
    ->columns(2)
    ->dense()
    ->schema([
        TextInput::make('city'),
        TextInput::make('country'),
    ]);
```

Calling `columns()` without an argument is the same as calling `columns(2)`.

Nested schemas and named slots have their own layouts. On a repeater, `columns()` arranges the fields inside each item, not the items.

To set a page's layout, or reuse one, set `columns()` and `gap()` on a `Filament\Schema`, such as `Schema::make()->columns(2)->components([...])`, and pass it to `content()` or `schema()`. A schema doesn't add a key or state path, and it inherits its [subject](../forms/subjects) unless you set `subject()` on it.

A setting on the component overrides the same setting on its `Schema`, so `columns(1)` on a section forces one column but keeps the schema's gap.

### Adding a grid without a box

Use `Grid` to arrange components in columns without a section heading or border. `Grid::make()` defaults to two columns from `lg`. Setting columns on the grid or its schema replaces that default:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;

Grid::make(['md' => 2, 'xl' => 3])
    ->schema([
        TextInput::make('city'),
        TextInput::make('region'),
        TextInput::make('country'),
    ]);
```

### Grid column spans

To set how many columns a component spans in its parent, use `columnSpan()`. `columns()` and `columnSpan()` also accept breakpoints, so this form has one column by default, two from 48rem and four from 80rem:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;

Form::make('contact')
    ->columns(['md' => 2, 'xl' => 4])
    ->dense()
    ->schema([
        TextInput::make('first_name'),
        TextInput::make('last_name'),
        TextInput::make('email')
            ->email()
            ->columnSpan(['md' => 'full', 'xl' => 2]),
        TextInput::make('street_address')
            ->columnSpanFull(),
    ]);
```

`columnSpanFull()` spans every column by default. You may also call these methods on the form itself to set its width in the schema around it.

The breakpoints are `default` for all widths, `sm` for 40rem, `md` for 48rem, `lg` for 64rem, `xl` for 80rem and `2xl` for 96rem, and each value applies until a larger breakpoint overrides it. A single number, such as `columnSpan(2)`, applies from `lg`, with one column below it.

Repeated calls on the same component or schema update only the breakpoints you set. `columns(2)` sets `lg`, while `columnSpan(2)` sets `default` to one and `lg` to two.

`columnSpanFull()` only changes `default`. For example, `->columnSpan(2)->columnSpanFull()` spans the whole row below `lg` and two columns from `lg`. To span one column below `lg` and the whole row from `lg`, use `columnSpan('full')`.

### Setting the starting column and visual order

Use `columnStart()` to count columns from the start of the row, beginning at one. Use `columnOrder()` to place lower numbers first. The default order is zero:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;

Grid::make(3)
    ->schema([
        TextInput::make('email')
            ->columnStart(2)
            ->columnSpan(2),
        TextInput::make('name')
            ->columnOrder(['lg' => -1]),
    ]);
```

Keep the schema in a logical reading order. Visual order does not change screen reader or keyboard navigation order.

Starts and spans fit within the available columns. A single number applies from `lg`. Set a breakpoint to `null` to remove its value, for example `columnStart(['md' => null])`.

### Changing the grid with form state

Use an [expression](expressions) to expand a field when its neighbour disappears. Custom fields support the same layout settings as built-in fields:

```php
use Filament\Expression;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;

$emailOnly = Expression::state('email_only')->is(true);

Grid::make()
    ->schema([
        Checkbox::make('email_only')
            ->columnSpanFull(),
        TextInput::make('email')
            ->columnSpan(Expression::when(
                $emailOnly,
                then: ['default' => 'full'],
                otherwise: ['default' => 1],
            )),
        TextInput::make('phone')
            ->hidden($emailOnly),
    ]);
```

Callbacks may return a number or a breakpoint map. You may also use a callback at a single breakpoint, such as `columns(['md' => fn (Get $get): int => $get('email_only') ? 1 : 2])` with `Filament\Forms\Get`. A number uses the same breakpoints as a fixed value.

To clear a breakpoint conditionally, return a map such as `['md' => null]` from a callback or an expression branch.

Make the fields a callback reads `live()` to update the layout immediately. Callbacks for the form's own placement, columns and spacing run on a full form render, not a partial update.

<DynamicSetting language="php" methods="columns() columnSpan() columnStart() columnOrder()" expressions="browser" />

### Using container queries

Use `gridContainer()` to measure the available width of a component instead of the screen. Prefix breakpoints with `@` to use the nearest container:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;

Grid::make(['@md' => 2])
    ->gridContainer()
    ->schema([
        TextInput::make('first_name'),
        TextInput::make('last_name'),
    ]);
```

Container breakpoints are `@3xs` (16rem), `@2xs` (18rem), `@xs` (20rem), `@sm` (24rem), `@md` (28rem), `@lg` (32rem), `@xl` (36rem), `@2xl` (42rem), `@3xl` (48rem), `@4xl` (56rem), `@5xl` (64rem), `@6xl` (72rem) and `@7xl` (80rem). Matching container breakpoints take precedence over screen breakpoints.

Use `!@sm` through `!@2xl` for screen breakpoints that apply only in browsers without container queries. Use `gridContainer(false)` to stop measuring this component.

<DynamicSetting language="php" methods="gridContainer()" expressions="none" />

## Controlling spacing between components

To halve the spacing between components, use `dense()`. To remove it, use `gap(false)`.

Use `dense(false)` to restore normal spacing and `gap()` to restore a removed gap. Passing `null` clears the override.

<DynamicSetting language="php" methods="dense() gap()" expressions="none" />

## Setting the starting heading level

Headings start at `h2`. Use `rootHeadingLevel()` when embedding a schema under another heading:

```php
use Filament\Schema;
use Filament\Schemas\Components\Section;

Schema::make()
    ->rootHeadingLevel(3)
    ->components([
        Section::make('Account')
            ->schema([
                Section::make('Billing')
                    ->schema(['No invoices yet.']),
            ]),
    ]);
```

Here, Account uses `h3` and Billing uses `h4`. Only sections with a heading advance the level. Groups, grids and untitled sections pass it through unchanged. Levels start at one, and headings beyond `h6` render as paragraphs.
