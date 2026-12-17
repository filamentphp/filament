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

Use `SimpleHeader` for a centered page heading. You may add a text logo above it with `logo()` and components below it with `schema()`:

```php
use Filament\Schemas\Components\SimpleHeader;
use Filament\Schemas\Components\Text;

SimpleHeader::make('Welcome back')
    ->logo('Workspace')
    ->schema([
        Text::make('Sign in to view your projects.'),
    ]);
```

<DynamicSetting language="php" methods="heading() logo()" expressions="browser" />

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

`columnSpanFull()` only changes `default`. For example, `->columnSpan(2)->columnSpanFull()` spans the whole row below `lg` and two columns from `lg`.

## Controlling spacing between components

To halve the spacing between components, use `dense()`. To remove it, use `gap(false)`.

Columns, spans and gaps take fixed values. To change them with the form's state, return a `Schema` from a [schema callback](overview#working-out-components-from-the-forms-state).
