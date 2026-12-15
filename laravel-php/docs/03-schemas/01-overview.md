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
    ->content([
        Section::make('Welcome')
            ->schema([
                Text::make('Choose a page from the navigation to get started.'),
            ]),
    ]);
```

Filament provides these components:

- [Sections](sections) group components under a heading.
- [Actions](../actions/overview) navigate, run server methods or open modal editors.
- [Infolist entries](../infolists/overview) display labelled, read-only values.
- [Text](primes) shows a paragraph.
- [Unordered lists](primes#showing-an-unordered-list) show components as bulleted items.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components).

Schema components live in `Filament\Schemas\Components`; forms and fields live in `Filament\Forms\Components`.

## Setting columns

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

Nested schemas and named slots have their own layouts. On a repeater, `columns()` arranges the fields inside each item, not the items.

To set a page's layout, or reuse one, set `columns()` and `gap()` on a `Filament\Schema`, such as `Schema::make()->columns(2)->components([...])`, and pass it to `content()` or `schema()`. A schema doesn't add a key or state path, and it inherits its [subject](../forms/subjects) unless you set `subject()` on it.

A setting on the component overrides the same setting on its `Schema`, so `columns(1)` on a section forces one column but keeps the schema's gap.

### Spanning columns at different widths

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

`columnSpanFull()` spans every column at every width. You may also call these methods on the form itself to set its width in the schema around it.

The breakpoints are `default` for all widths, `sm` for 40rem, `md` for 48rem, `lg` for 64rem, `xl` for 80rem and `2xl` for 96rem, and each value applies until a larger breakpoint overrides it. A single number, such as `columnSpan(2)`, applies from `lg`, with one column below it.

Each call replaces the previous setting, including all its breakpoints.

### Adjusting the gap

To halve the spacing between components, use `dense()`. To remove it, use `gap(false)`.

Columns, spans and gaps take fixed values. To change them with the form's state, return a `Schema` from a [schema callback](#working-out-components-from-the-forms-state).

## Setting component keys

The browser uses a component's key to call its [methods](custom-components) and to [render it again on its own](../forms/live-updates#rendering-only-some-components-again). Its absolute key joins the keys of the keyed components around it and its own key with `.`:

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

Filament rejects two components with the same absolute key.

## Nesting state

A field's state path is where its value lives in its form's state. It's the field's name, after the state paths of the components around it:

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

The form's values, callbacks and validation errors all use state paths, so with `statePath('address')` the submit handler receives `['address' => ['city' => 'York']]`. Fields and forms reject `statePath()`.

The section also nests [read-only entries](../infolists/overview#sharing-a-subject-and-nesting-entries), so a `city` entry reads `address.city` from an inherited subject, even outside a form. If you bind a new subject on the section or its schema, the entry reads `city` from that subject instead.

Keys and state paths are independent of each other, and take fixed values, not callbacks or expressions.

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

Filament doesn't render a hidden component's content, and you can't call its methods while it's hidden.

<DynamicSetting language="php" methods="hidden() visible()" expressions="browser" />

For example, to show a section only for companies:

```php
use Filament\Forms\Get;
use Filament\Schemas\Components\Section;

Section::make('Company')
    ->visible(static fn (Get $get): bool => $get('billing_type') === 'company');
```

A custom component has the same methods, as the [custom components documentation](custom-components) explains.

> [!WARNING]
> The form's state comes from the browser, so decide what a user may see or change from the request, as [authorizing users](../security/authorizing-users) explains.

## Disabling components

You may disable every field inside a section, or a custom component, using the `disabled()` method:

```php
use Filament\Schemas\Components\Section;

Section::make('Billing')
    ->disabled();
```

Its fields keep their values, and their writing methods, such as a repeater's `add`, fail with a `403`.

<DynamicSetting language="php" methods="disabled()" expressions="browser" />

## Working out components from the form's state

To work out the components of a section, unordered list or custom component from the form's state, pass a callback to `schema()`. It returns an array or a `Schema`:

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

Make the fields it reads [`live()`](../forms/live-updates) to show the change at once.

To vary the [layout](#setting-columns) with the form's state, return a `Schema` instead of the array. Leave the setting you want to vary off the section itself.

Page and form schemas take fixed components only, so put a section inside them for components that change.

<DynamicSetting language="php" methods="schema()" expressions="none" />

A field that appears starts with its [default](../forms/overview#setting-the-default-value-of-a-field), or its stored attribute when editing a [persisted record](../forms/persistence#mapping-allowed-attributes), and a field that disappears leaves the form's state, validation and submission. [Repeater item schemas](../forms/repeater#choosing-each-items-fields) also accept callbacks, resolved inside each item.
