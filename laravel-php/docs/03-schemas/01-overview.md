---
title: Overview
---

## Introduction

A schema is a list of components that make up a page's content, or the content of another component:

```php
use Filament\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Page::make('dashboard')
    ->schema([
        Section::make('Welcome')
            ->schema([
                Text::make('Choose a page from the navigation to get started.'),
            ]),
    ]);
```

Filament provides these components:

- [Sections](02-sections.md) group components under a heading.
- [Actions](../06-actions/01-overview.md) navigate, run server methods or open modal editors.
- [Infolist entries](../05-infolists/01-overview.md) display labelled, read-only values.
- [Text](03-primes.md) shows a paragraph, with `Text::make('...')`. Change it with `content()`. It has the `key()`, `hidden()` and `visible()` methods a section has.
- [Unordered lists](03-primes.md#showing-an-unordered-list) show components as bulleted items.
- [Forms](../04-forms/01-overview.md) hold fields, such as a [text input](../04-forms/02-text-input.md) or a [select](../04-forms/03-select.md).

You may also build your own [custom components](04-custom-components.md).

Schema components live in `Filament\Schemas\Components`; forms and fields live in `Filament\Forms\Components`.

## Setting columns

Call `columns()` and `gap()` on a section, unordered list, form, repeater or custom component to arrange its immediate children. For example, `columns(2)` puts these fields side by side at viewport widths of 64rem and above. On narrower screens they stack in one column:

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

Each schema starts with one column and the usual spacing. Nested schemas and named slots have independent layouts. On a repeater, these methods arrange the fields inside each item, not the list of items. `Text`, `TextInput` and `Select` don't accept a child layout.

You can also set `columns()` and `gap()` on a `Filament\Schema` and pass it to `schema()`, such as `Schema::make()->columns(2)->components([...])`. Use this approach for a page's layout or to reuse a layout. A schema doesn't add a key or state path. It inherits its [subject](../04-forms/07-subjects.md) unless you set `subject()` on it. Each form still owns its state and persistence independently.

Each setting on the component overrides only the matching setting on the `Schema`, even if you call `schema()` later or return the `Schema` from a callback. For example, calling `columns(1)` on a section forces one column but keeps the schema's gap. The last call to each method wins.

### Spanning columns at different widths

Use `columnSpan()` on a component to set how many columns it occupies in its parent schema. You can set both counts and spans at specific breakpoints. This contact form has one column by default, two from 48rem and four from 80rem:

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

At `md` the email field fills its own row. At `xl` it shares a row with both names. `columnSpanFull()` gives the street address a full row at every width. You can also call these methods on the form itself to set its width in the surrounding schema.

Each setting starts at one and applies from the specified viewport width until you override it at a larger breakpoint. Use `default` for all widths, `sm` for 40rem, `md` for 48rem, `lg` for 64rem, `xl` for 80rem or `2xl` for 96rem. A single number, such as `columnSpan(2)`, applies from `lg`. A component never spans more columns than its parent has.

Each call replaces the previous setting, including all its breakpoints. Use `columns(1)` or `columnSpan(1)` to reset it, or specify one at a breakpoint to switch back to a single column from that width. Both methods reject zero counts and empty breakpoint arrays.

### Adjusting the gap

Use `dense()` to halve the usual spacing between rows and columns, or `gap(false)` to remove it. `dense(false)` and `gap()` undo them. The gap applies even in a single column.

Columns, spans and gaps take fixed values. To change the layout with form state, return a `Schema` from a [schema callback](#working-out-components-from-the-forms-state).

## Setting component keys

A component's key addresses it on its page: the browser uses it to call the component's [methods](04-custom-components.md) and to [render it again on its own](../04-forms/05-live-updates.md#rendering-only-some-components-again). Keys nest. A component's absolute key is the keys of the keyed components around it, each followed by a `.`, and then its own:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

// The text input's absolute key is `settings.billing.city`.
Form::make('settings')
    ->schema([
        Section::make('Billing')
            ->key('billing')
            ->schema([
                TextInput::make('city'),
            ]),
    ]);
```

- A form's key is the one you pass to `Form::make()`.
- A field's key is its name, unless you set another with `key()`.
- Components without a key, such as most sections, add nothing to the keys inside them.
- The page is the root, with no key.

Two components with the same absolute key couldn't be told apart, so Filament rejects them.

## Nesting state

A field's state path says where its value lives in its form's state. It's the field's name, after the state paths of the components around it, and starts again at each form:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

// The text input's state path is `address.city`.
Form::make('settings')
    ->schema([
        Section::make('Address')
            ->statePath('address')
            ->schema([
                TextInput::make('city'),
            ]),
    ]);
```

The form's values, the values your submit handler receives, the values your callbacks read, and the validation errors all use state paths. With `statePath('address')`, the submit handler receives `['address' => ['city' => 'York']]`. A field's state path is its name, so fields and forms reject `statePath()`.

The same section also nests [read-only entries](../05-infolists/01-overview.md#sharing-a-subject-and-nesting-entries). A `city` entry reads `address.city` from an inherited subject, even outside a form. Binding a new subject on the section or its schema makes the entry read `city` from that subject instead, without changing the field's path.

Keys and state paths are separate on purpose: a section can nest the state of its fields without changing their keys, or have a key without nesting their state.

Keys and state paths are fixed configuration, not callbacks or expressions.

### Sharing a state path between fields

Two fields may share a state path when their keys differ, such as variants of a field shown one at a time:

```php
use Filament\Expression;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;

[
    TextInput::make('contact')
        ->key('contact_email')
        ->email()
        ->visible(Expression::state('method')->is('email')),
    Select::make('contact')
        ->key('contact_team')
        ->options(['sales' => 'Sales', 'support' => 'Support'])
        ->visible(Expression::state('method')->is('team')),
];
```

Each field runs its own hook.

## Hiding components

You may hide a section, text or a custom component using the `hidden()` method:

```php
use Filament\Schemas\Components\Section;

Section::make('Advanced')
    ->hidden();
```

A hidden component keeps its place in the schema. Filament skips its content and child-schema callbacks when rendering, and you can't call its methods while it's hidden.

By default, hidden fields don't submit. A [repeater](../04-forms/04-repeater.md) that opts in with `submittedWhenHidden()` is an exception: Filament resolves its item schemas even while hidden, including nested items. This lets server callbacks read the same protected values when filling, editing and submitting the form. A conditional opt-in also needs these values to evaluate the condition. Filament still withholds the hidden items from the browser.

<DynamicSetting language="php" methods="hidden() visible()" expressions="browser" />

For example, choose visibility from the current account type:

```php
use Filament\Forms\Get;
use Filament\Schemas\Components\Section;

Section::make('Company')
    ->visible(static fn (Get $get): bool => $get('billing_type') === 'company');
```

A custom component has the same methods, as the [custom components documentation](04-custom-components.md) explains.

> [!WARNING]
> The form's state comes from the browser, so decide what a user may see or change from the request, as [authorizing users](../07-security/01-authorizing-users.md) explains.

## Disabling components

You may disable every field inside a section, or a custom component, using the `disabled()` method:

```php
use Filament\Schemas\Components\Section;

Section::make('Billing')
    ->disabled();
```

Its fields keep their values, and their writing methods, such as a repeater's `add`, fail with a `403`.

<DynamicSetting language="php" methods="disabled()" expressions="browser" />

A form nested inside an expression-disabled section does not follow that outer expression in the browser. The server still refuses its submission. Put the expression on fields inside the form, or use a callback on the outer section.

## Working out components from the form's state

The same `schema()` method on a section, unordered list or custom component accepts an array, a `Schema`, or a callback that returns either. It doesn't accept expressions. Use a callback to work out the components from the form's state, such as different fields for each type of account:

```php
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Schemas\Components\Section;

Section::make('Billing')
    ->key('billing')
    ->schema(static fn (Get $get): array => [
        Select::make('billing_type')
            ->options(['person' => 'Person', 'company' => 'Company'])
            ->live(),
        ...($get('billing_type') === 'company' ? [
            TextInput::make('company_name')
                ->required(),
        ] : []),
    ]);
```

Make the fields it reads [`live()`](../04-forms/05-live-updates.md) to show the change at once.

To vary the [layout](#setting-columns) with the form's state, return a `Schema` instead of the array. Leave the setting you want to vary off the section itself.

The last `schema()` call replaces the previous configuration. Page and form schemas accept fixed arrays or `Schema` objects only; use a section inside them for request-dependent children.

<DynamicSetting language="php" methods="schema()" expressions="none" />

[Repeater item schemas](../04-forms/04-repeater.md#choosing-each-items-fields) also accept callbacks, resolved inside each item.

A field that appears uses its default only if it has no value to fill. When editing a [persisted record](../04-forms/08-persistence.md#mapping-allowed-attributes), Filament checks the stored attribute before using the default. A field that disappears leaves the form's state, validation and submission.

Two components with the same key in a callback's result fail the request.
