---
title: Overview
---

## Introduction

A schema is a list of components that make up a page's content, or the content of another component:

```php
use Filament\Page;
use Filament\Schemas\Components\Section;

Page::make('dashboard')
    ->content([
        Section::make('Welcome')
            ->schema([
                'Choose a page from the navigation to get started.',
            ]),
    ]);
```

You may mix strings, `HtmlString` instances and components in a schema array, including one returned by a callback. Filament displays strings as plain text and [sanitizes HTML](primes#rendering-html) in an `HtmlString`.

Filament provides these components:

- [Sections](sections) group components under a heading.
- [Tabs](tabs) show one panel of components at a time.
- [Callouts](callouts) highlight instructions or feedback.
- [Empty states](empty-states) explain why there's no content and what to do next.
- [Charts](charts) show values and trends across one or more datasets.
- [Stats](stats) show labelled values with descriptions and small trend charts.
- [Inbox](inbox) shows outstanding work by person or group.
- The [collaboration center](collaboration-center) brings page and record discussions together.
- [Actions](../actions/overview) navigate, run server methods or open modal editors.
- [Infolist entries](../infolists/overview) display labelled, read-only values.
- [Text](primes) shows a paragraph.
- [Icons](primes#showing-an-icon) display a single icon with an optional tooltip.
- [Images](primes#showing-an-image) display a URL with informative or decorative alt text.
- [Unordered lists](primes#showing-an-unordered-list) show components as bulleted items.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components), and arrange components in columns with [layouts](layouts).

Schema components live in `Filament\Schemas\Components`; forms and fields live in `Filament\Forms\Components`.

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

- A form's key is the one you pass to `Form::make()`, unless you replace it with `key()`.
- A field's key is its name, unless you set another with `key()`.
- An entry uses its name when it needs a key, such as for slots, polling or [lazy loading](../infolists/overview#loading-entry-state-lazily).
- Components without a key, such as most sections, add nothing to the keys inside them.
- The page is the root, with no key.

Filament rejects two components with the same absolute key.

## Lazy loading a child schema

By default, Filament renders the whole schema when the page loads. To render a child schema when it comes into view, give its parent a [key](#setting-component-keys) and use `lazyLoaded()` on the child schema:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schema;
use Filament\Schemas\Components\Section;

Section::make('Customer details')
    ->key('customerDetails')
    ->schema(
        Schema::make()
            ->components([
                TextInput::make('name')->required(),
                TextInput::make('email')->email(),
            ])
            ->lazyLoaded(),
    );
```

The heading appears immediately. The body waits until the section is open and the loading indicator enters the viewport. Nested lazy schemas load independently. If loading fails temporarily, the user can retry.

Filament still builds the form's field definitions, fills defaults, validates and submits the fields even if the user never opens the section. A validation error loads the affected schema so the user can correct it. Forms using `submitDirectly()` do not support lazy loading.

If a modal uses `fill()` to populate a field when it opens, Filament renders the schemas containing that field and its form at opening time. Other lazy schemas still wait until they come into view.

### Customizing the loading placeholder

Use `loadingPlaceholder()` to replace the spinner with decorative HTML. Pass `null` to restore the default:

```php
use Filament\Schema;
use Illuminate\Support\HtmlString;

Schema::make()
    ->lazyLoaded()
    ->loadingPlaceholder(new HtmlString('<div class="customer-skeleton"></div>'));
```

Use `div`, `span`, `p`, `strong`, `em` or `br` elements and style them with CSS classes. Filament removes other elements and inline styles, and announces loading separately to screen readers.

## Lazy loading a read-only component

To delay a read-only component's display data, give it a key and use `lazyLoaded()` on the component itself. Filament still resolves the schema structure to find fields and route component methods. Put expensive queries in the callback that supplies the displayed value, outside the callback that builds the schema:

```php
use Filament\Schemas\Components\Text;

Text::make(static fn (): string => now()->format('H:i:s'))
    ->key('updatedTime')
    ->lazyLoaded()
    ->poll('10s');
```

Each load runs the page's middleware. Authorize the data you read in the callback. The component and its descendants must be read-only, as for [polling](polling).

For repeated display items, use `lazyLoaded()` on the collection itself or [load an entry's state lazily](../infolists/overview#loading-entry-state-lazily) inside each item.

Use `lazyLoadingPlaceholder()` on the component to customize its loading indicator. It accepts the same decorative HTML as a child schema's `loadingPlaceholder()`. Pass `null` to restore the default indicator.

On a component or child schema, use `lazyLoaded(false)` to restore eager loading.

<DynamicSetting language="php" methods="lazyLoaded() loadingPlaceholder() lazyLoadingPlaceholder()" expressions="none" />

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

Explicit keys and state paths are independent and take fixed values. A section's state path contributes to its [inferred key](sections#setting-a-sections-key).

### Sharing a state path between fields

Two fields may share a state path when their keys differ and they use the same browser state format, such as variants of a field shown one at a time:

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

To change only the layout, use [dynamic grid settings](layouts#changing-the-grid-with-form-state). If your callback also changes the components, you may return a `Schema` instead of the array. Settings on the section override those on the returned schema.

Page and form schemas take fixed components only, so put a section inside them for components that change.

<DynamicSetting language="php" methods="schema()" expressions="none" />

A field that appears starts with its [default](../forms/overview#setting-the-default-value-of-a-field), or its stored attribute when editing a [persisted record](../forms/persistence#mapping-allowed-attributes), and a field that disappears leaves the form's state, validation and submission. [Repeater item schemas](../forms/repeater#choosing-each-items-fields) also accept callbacks, resolved inside each item.
