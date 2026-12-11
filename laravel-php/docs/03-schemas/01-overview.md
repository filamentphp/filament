---
title: Overview
---

## Introduction

A schema is the list of components inside a page or another component. Laravel PHP provides `Section` and `Text`, [forms](../04-forms/01-overview.md), [text inputs](../04-forms/02-text-input.md), [selects](../04-forms/03-select.md) and [repeaters](../04-forms/04-repeater.md), and supports custom components through the same base class. A section can group content such as:

```php
use Filament\Schema\Components\Section;
use Filament\Schema\Components\Text;

Section::make('Welcome')
    ->description('Everything you need to run the site.')
    ->schema([
        Text::make('Choose a page from the navigation to get started.'),
    ]);
```

Sections accept `heading()` and nullable `description()` settings; an empty description is sent as `null`. Text accepts `content()`. Content is plain text and is escaped by React, not rendered as HTML.

Schema components live in `Filament\Schema\Components`; form components and their field base class live in `Filament\Forms\Components`. Non-component helpers keep their own namespaces, such as `Filament\Forms\Get`, `Filament\Forms\State` and `Filament\Forms\SelectOption`.

<DynamicSetting language="php" methods="heading() description() content()" expressions="browser" />

### Configuring section presentation

Sections use an `h2` heading by default. Choose `HeadingLevel::H1` through `HeadingLevel::H6` to match the document hierarchy, independently of typography:

```php
use Filament\Schema\Components\Section;
use Filament\Schema\HeadingLevel;

Section::make('Billing')
    ->headingLevel(HeadingLevel::H3);
```

<DynamicSetting language="php" methods="headingLevel()" expressions="browser" />

Sections do not infer heading levels from nesting. Unsupported expression results raise a configuration error on the server.

Use `aside()` or `aside(true)` to place the heading and description beside the content card when the section's available width is at least `64rem` (1024px at the default root font size). Below that width they stack above the card, preserving reading order. This uses a container query, so a section inside a narrow column stays stacked even on a wide screen:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schema\Components\Section;

Section::make('Billing')
    ->description('Choose where invoices are sent.')
    ->aside()
    ->schema([
        TextInput::make('billing_email')->email(),
    ]);
```

<DynamicSetting language="php" methods="aside()" expressions="browser" />

Use `aside(false)` to restore a standard card. This setting does not configure columns inside the section.

Use `Section::make()` or an empty heading for a headerless card. A description can appear on its own; when heading, description and header schema content are all empty, the header is omitted. The card and its fields remain visible and participate in the form normally. An aside section without header content renders as a headerless card. Changing presentation does not clear child field values.

## Composing section headers and footers

Use `header()` for schema content below the heading and description, and `footer()` for content below the body. Plain text needs no action system:

```php
use Filament\Schema\Components\Section;
use Filament\Schema\Components\Text;

Section::make('Billing')
    ->key('billing')
    ->header([Text::make('Monthly plan')->key('summary')])
    ->schema([Text::make('Your current subscription.')])
    ->footer([Text::make('Prices exclude tax.')->key('summary')]);
```

Both methods accept an array, a `Schema` with its own columns, or a server callback returning either. The last call replaces that position without changing the body or other positions; `[]` clears it. Slot callbacks read the owner's child state scope and receive the owning section as `$component`. Callbacks on components inside a slot read the slot's nested scope. Browser expressions belong on those components, not on the schema itself.

Give sections distinct keys when they share slot names under the same keyed ancestor. Use separate state paths too when their fields have the same name; a key alone does not change state paths.

Named slots are ordinary schema containers: their children participate in defaults, visibility, disabling, validation, update hooks, methods and partial renders. The slot name adds a level to both keys and state paths. The summaries above have keys `billing.header.summary` and `billing.footer.summary`. Inside a section with `statePath('billing')`, a header field named `note` has state path `billing.header.note`; its callback reads `../mode` to reach a body field named `mode`. Repeated items retain their own scope. Form state, validation and submission still belong to the enclosing form.

Custom layout components use `slot('name', $schema)` and render named content through the [shared registry](../../../ui/docs/03-custom-components.md#rendering-named-slots). Names start with an ASCII letter and contain only ASCII letters, digits, underscores or hyphens. Give body components different keys from the slot containers; duplicate absolute keys fail as usual. Built-in fields, forms and `Text` do not accept named slots. Additional section positions and actions are not included.

## Coloring text

You may set a text's semantic color using `color()`:

```php
use Filament\Schema\Components\Text;

Text::make('Published')
    ->color('success');
```

Choose `gray` (the default), `primary`, `success`, `info`, `warning`, or `danger`. Gray keeps the ordinary text color. The other colors use the theme's palettes in light and dark mode. Include meaningful text rather than conveying a status through color alone. If you override the palettes, preserve readable contrast against their backgrounds.

<DynamicSetting language="php" methods="color()" expressions="browser" />

For example, you may change the color when a field's value changes:

```php
use Filament\Expression;
use Filament\Schema\Components\Text;

Text::make('Publication status')
    ->color(Expression::when(
        Expression::state('status')->is('published'),
        then: 'success',
        otherwise: 'warning',
    ));
```

You may also pass a typed `Color::single()`, `Color::pair()` or `Color::palette()` choice to `color()` after registering it on the page. See [registering colors](../../../ui/docs/06-colors.md) for the API, stylesheet variables and contrast boundaries.

## Sizing and weighting text

You may set the font size and weight independently:

```php
use Filament\Schema\Components\Text;

Text::make('Publication summary')
    ->size('lg')
    ->weight('semibold');
```

Sizes are `xs`, `sm`, `md`, `lg`, and `xl`. Weights are `normal`, `medium`, `semibold`, and `bold`. Pass `null` to clear a size or weight override. Without an explicit size or weight, ordinary text uses the theme's body size and normal weight, while badges use its caption size and medium weight.

<DynamicSetting language="php" methods="size() weight()" expressions="browser" />

Unsupported color, size or weight values fail rendering with an error that includes the rejected value. This also applies to values returned by callbacks or expressions.

## Showing text as a badge

You may present text as a noninteractive badge:

```php
use Filament\Schema\Components\Text;

Text::make('Published')
    ->color('success')
    ->badge();
```

Badges use the shared badge typography unless you set `size()` or `weight()`. Gray badges use the theme's neutral badge colors. A badge is not a button or link, adds no keyboard stop, and does not announce updates as a live region. Content remains escaped text. Use an action when the user needs to do something.

The `badge()` setting defaults to `false`. Pass `false` to return to ordinary text. See the [shared UI text props](../../../ui/docs/02-pages-and-schemas.md#receiving-text-props) for the frontend contract.

<DynamicSetting language="php" methods="badge()" expressions="browser" />

## Configuring the layout

Pass a `Schema` instead of an array to configure its components and columns together:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schema;

Form::make('settings')
    ->schema(
        Schema::make()
            ->columns(2)
            ->components([
                TextInput::make('site_name'),
                TextInput::make('support_email')->email(),
            ]),
    );
```

`columns()` takes a positive integer. The schema uses that many columns at viewport widths of 64rem and above, and one column below. The default is one column at every width. Columns arrange only immediate children: a page's columns arrange its sections or forms, a section's columns arrange its content, and a repeater's columns arrange the fields inside each item. Inner schemas have their own layout and do not inherit the outer column count.

Use `Schema` with page, form, repeater, section and custom-component `schema()` setters. Arrays remain shorthand for a default-layout schema. A schema adds no component key, state path, subject or persistence boundary; form initialization, validation and submission still belong to the form. Setters copy the schema's configuration and component list, but do not clone the components themselves, so changing the original schema's columns or list later does not reconfigure its owners.

## Resolving settings from the request

Content, text styling, headings, descriptions, visibility and child schemas may use callbacks. Request only the arguments you need, in any order. Filament injects the current `Context`, native Laravel `Request` and component by type or by the names `$context`, `$request` and `$component`. Other class dependencies resolve through Laravel's container:

```php
use Filament\Context;
use Filament\Schema\Components\Text;

Text::make(static fn (Context $context): string => $context->request->user()->name);
```

You may use `fn (Request $request) => ...` instead when you only need the request. Named injections take precedence over type resolution; use another parameter name if it is an application service rather than a Filament utility. Unresolved parameters use their declared defaults, or fail with a resolution exception when required. Use single class types for type injection; union and intersection types do not select contextual objects or container services.

Protect this example's panel with authentication middleware. Callbacks run when the page renders, not when the panel registers, and their resolved values are not cached between requests. Inside a form, callbacks also read its [current state](../04-forms/01-overview.md#field-callbacks). Settings that depend only on form values can use [expressions](02-expressions.md) to update in the browser without a request.

## Addressing components

Use `key()` to give a component an identity. Keys nest, but components without a key add nothing to their children's keys:

```php
use Filament\Schema\Components\Section;
use Filament\Schema\Components\Text;

Section::make('Settings')
    ->key('settings')
    ->schema([
        Text::make('Site configuration')->key('summary'),
    ]);
```

The text's absolute key is `settings.summary`. Duplicate absolute keys are rejected. Keys identify components; they do not select application records or establish relationships.

Keys and state paths are fixed configuration, not callbacks or expressions.

## Hiding components

Use `hidden(true)` or `visible(false)` to hide a component, or pass a callback to either method. A component hidden this way keeps its place in the schema but sends no props or children. Its content and child-schema callbacks are not evaluated. [Expression-hidden](02-expressions.md) components still send their content so the browser can show them locally; never use expressions to withhold confidential data.

```php
use Filament\Context;
use Filament\Schema\Components\Section;

Section::make('Administration')
    ->visible(static fn (Context $context): bool => $context->request->user()->can('access-admin'));
```

Your application must still authorize any data it loads. A visibility setting is not a general authorization policy.

<DynamicSetting language="php" methods="hidden() visible()" expressions="browser" />

## Disabling components

Use `disabled(true)` on a section or custom component to disable the fields inside it. The fields keep their server values, and writing methods reject changes.

<DynamicSetting language="php" methods="disabled()" expressions="browser" />

A form nested inside an expression-disabled section does not follow that outer expression in the browser. The server still refuses its submission. Put the expression on fields inside the form, or use a callback on the outer section.

## Resolving child schemas

The same `schema()` method accepts an array or a callback that builds a component's children from the current request. The last call replaces the previous configuration, including when you switch between arrays and callbacks:

```php
use Filament\Context;
use Filament\Schema\Components\Section;
use Filament\Schema\Components\Text;

Section::make('Account')
    ->schema(static fn (Context $context): array => [
        Text::make($context->request->user()->name),
    ]);
```

Duplicate keys in a dynamic schema fail the request. Page and form schemas stay fixed; put request-dependent children in sections or custom components. Callbacks should only read data; use form [hooks](../04-forms/05-live-updates.md) to change state and a [submit handler](../04-forms/01-overview.md#submitting-a-form) for side effects.

<DynamicSetting language="php" methods="schema()" expressions="none" />

This support applies to sections and custom components, and [repeater item schemas](../04-forms/04-repeater.md#choosing-each-items-fields) resolve callbacks inside each item. Their callbacks may return a `Schema`, including its layout configuration, or an array. `Schema` itself contains fixed components, not a callback. Page and form schemas accept only fixed arrays or `Schema` objects.

Built-in `Text`, `TextInput` and `Select` components do not accept children: a nonempty fixed schema or any `schema()` callback raises a `LogicException`. Use a section to group components instead.

## Building custom components

Extend `Component`, return the frontend type from `getType()`, and return its props from `getProps()`. Filament owns the key, visibility and child schema for built-in and custom components alike:

```php
use Filament\Context;
use Filament\Schema\Components\Component;

class StatusCard extends Component
{
    public function getType(): string
    {
        return 'status-card';
    }

    public function getProps(Context $context): array
    {
        return ['status' => 'Ready'];
    }
}
```

Resolve your component through Laravel's container, for example `app(StatusCard::class)->key('status')`, then add it to a schema. Register its React renderer through the [shared frontend component registry](../../../ui/docs/03-custom-components.md).

Override `validate(): void` to reject invalid static configuration with a `LogicException`. Filament calls it at startup for fixed schemas and when resolving request-dependent children. Do not evaluate request callbacks in this method.

For a custom collection field, implement `getItemSchema(?Context $context = null): ?Filament\Schema`: `null` means a scalar field, while a `Schema`, including an empty one, describes the components and layout inside each item. With no context, return fixed components or an empty schema without running callbacks. With a context, resolve the schema inside that item, using its current values, subject, stable `getItemKey()` and zero-based `getItemIndex()`. For example, return `$this->getSchema($context)` to use the inherited `schema()` setting. Filament applies columns to the generated item, not to the list of items.

If each item holds one field, return its name from `getSimpleItem(): ?string`. Filament fills the collection from a flat list of that field's values and submits one, while each item still holds the field under its name during a request. Return `null` for ordinary items that hold arrays of fields. Simple items cannot carry record identity or map a relationship.

### Adding server methods

Register named methods with `methods()`. Reading methods get an isolated state copy and return only a result. A writing method runs pending field hooks first, sends its state changes back and renders the form again:

```php
use Filament\Context;
use Filament\Schema\Method;

app(StatusCard::class)
    ->key('status')
    ->methods([
        'preview' => Method::make(static fn (Context $context, array $arguments): string => $context->getString('name')),
        'reset' => Method::write(static function (Context $context, array $arguments): void {
            $context->set('name', 'Untitled');
        }),
    ]);
```

The shared frontend calls these methods through the page's POST methods URL. Hidden components' methods return `404`; disabled components' writing methods return `403`, while reading methods remain available. Methods outside forms have no form state, and writes there do not update other components. Validate arguments with Laravel validation and authorize every action using the request, not browser state. Only registered names are callable; PHP getters and other public methods are not exposed automatically.
