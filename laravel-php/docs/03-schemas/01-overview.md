---
title: Overview
---

## Introduction

A schema arranges components inside a page or another component. You can use sections, text, [unordered lists](03-primes.md#showing-an-unordered-list), [infolist entries](../05-infolists/01-overview.md), [forms and fields](../04-forms/01-overview.md), or your own components. For example, a section groups content under a heading:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Welcome')
    ->description('Everything you need to run the site.')
    ->schema([
        Text::make('Choose a page from the navigation to get started.'),
    ]);
```

Sections accept `heading()` and nullable `description()` settings; an empty description is sent as `null`. Text accepts `content()`. Content is plain text and is escaped by React, not rendered as HTML.

Schema components live in `Filament\Schemas\Components`; form components and their field base class live in `Filament\Forms\Components`. Non-component helpers keep their own namespaces, such as `Filament\Forms\Get`, `Filament\Forms\FormState` and `Filament\Forms\SelectOption`.

<DynamicSetting language="php" methods="heading() description() content()" expressions="browser" />

## Configuring the layout

Call `columns()` and `gap()` directly on a section, unordered list, form, repeater or custom layout component. This section stacks the fields on small screens. From `48rem` wide, the names sit side by side and the email address takes the full row:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Gap;

Section::make('Contact')
    ->columns(['md' => 2])
    ->gap(Gap::Compact)
    ->schema([
        TextInput::make('first_name'),
        TextInput::make('last_name'),
        TextInput::make('email')
            ->email()
            ->columnSpanFull(),
    ]);
```

Each layout arranges only its immediate children. On a repeater or [repeatable entry](../05-infolists/02-repeatable-entry.md#arranging-items-in-a-grid), the layout applies inside each item, not to the list of items. Use `grid()` on a repeatable entry to arrange the items themselves. The default is one column and normal spacing. `Text`, `TextInput`, `Select` and `Action` have no inline children, so they reject child layouts. Use `columnSpan()` to set their width instead. To lay out an action's modal content, pass a `Schema` with its own columns and gap to `Action::schema()`.

You can also pass a `Filament\Schema` instead of an array, for example `Schema::make()->columns(2)->components([...])`. Use this for a page or a named slot, which has its own layout independent of the section body.

A setting on the component overrides just that setting on the schema, even if a callback returns the schema. For example, `->gap(Gap::None)` keeps the schema's columns whether you call it before or after `schema()`.

### Setting responsive columns and spans

Use `columns()` for the number of columns inside a component and `columnSpan()` for how many it occupies in its parent. Both start at one. Each breakpoint applies from its minimum viewport width until the next breakpoint you set: `default` (all widths), `sm` (`40rem`), `md` (`48rem`), `lg` (`64rem`), `xl` (`80rem`) and `2xl` (`96rem`). For example, `columns(['md' => 2, 'xl' => 3])` uses two columns from `48rem` and three from `80rem`.

Use `columnSpan(['md' => 2, 'xl' => 'full'])` to span two columns from `md` and the entire row from `xl`. A span never exceeds the available columns. `columnSpanFull()` is shorthand for `columnSpan(['default' => 'full'])`. Set a form's span on the form itself, independently of the columns inside it. Keep components in reading and keyboard order; spans do not reorder them.

Use positive integers for counts, or `'full'` for a span at a breakpoint. Breakpoint arrays cannot be empty. A single integer starts at `lg`: `columns(2)` and `columnSpan(2)` are shorthand for passing `['lg' => 2]`. Each call replaces the entire setting. Pass `1` to reset it, or specify `1` at a breakpoint to return to one column from that width.

### Adjusting the gap

Use `gap(Gap::Compact)` to halve the space between rows and columns, `gap(Gap::None)` to remove it, or `gap(Gap::Default)` to restore normal spacing. This does not change the column count.

Columns, spans and gaps take fixed values. To vary the layout with form state, return a `Schema` from a [child schema callback](#resolving-child-schemas). Configure the schema before passing it to a component: later changes to its columns, gap or component list do not update that component. Layout does not change keys, state paths, subjects, form boundaries or persistence.

## Addressing components

Use `key()` to give a component an identity. Keys nest, but components without a key add nothing to their children's keys:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Settings')
    ->key('settings')
    ->schema([
        Text::make('Site configuration')
            ->key('summary'),
    ]);
```

The text's absolute key is `settings.summary`. Duplicate absolute keys are rejected. Keys identify components; they do not select application records or establish relationships.

Use `statePath('address')` on a section to nest its fields and [entries](../05-infolists/01-overview.md#sharing-a-subject-and-nesting-entries). A `city` field uses `address.city` in the form. A `city` entry reads `address.city` from the inherited subject, even outside a form. Binding a new subject on the section or its schema makes the entry read `city` from that subject without changing the field's path.

Keys and state paths are fixed configuration, not callbacks or expressions.

## Hiding components

Use `hidden(true)` or `visible(false)` to hide a component, or pass a callback to either method. A component hidden this way keeps its place in the schema but sends no props or children. Filament skips its content and child-schema callbacks when rendering. [Expression-hidden](05-expressions.md) components still send their content so the browser can show them locally; never use expressions to withhold confidential data.

By default, hidden fields don't submit. A [repeater](../04-forms/04-repeater.md) that opts in with `submittedWhenHidden()` is an exception: Filament resolves its item schemas even while hidden, including nested items. This lets server callbacks read the same protected values when filling, editing and submitting the form. A conditional opt-in also needs these values to evaluate the condition. Filament still withholds the hidden items from the browser.

```php
use Filament\Schemas\Components\Section;
use Illuminate\Http\Request;

Section::make('Administration')
    ->visible(static fn (Request $request): bool => $request->user()?->can('access-admin') ?? false);
```

Your application must still authorize any data it loads. A visibility setting is not a general authorization policy.

<DynamicSetting language="php" methods="hidden() visible()" expressions="browser" />

## Disabling components

Use `disabled(true)` on a section or custom component to disable the fields inside it. The fields keep their server values, and writing methods reject changes.

<DynamicSetting language="php" methods="disabled()" expressions="browser" />

A form nested inside an expression-disabled section does not follow that outer expression in the browser. The server still refuses its submission. Put the expression on fields inside the form, or use a callback on the outer section.

## Resolving settings from the request

Content, text styling, headings, descriptions, visibility and child schemas may use callbacks. Request only the arguments you need, in any order. Filament injects the current `Context`, native Laravel `Request` and component by type or by the names `$context`, `$request` and `$component`. Other class dependencies resolve through Laravel's container:

```php
use Filament\Schemas\Components\Text;
use Illuminate\Http\Request;

Text::make(static fn (Request $request): string => $request->user()->name);
```

Named injections take precedence over type resolution; use another parameter name if it is an application service rather than a Filament utility. Unresolved parameters use their declared defaults, or fail with a resolution exception when required. Use single class types for type injection; union and intersection types do not select contextual objects or container services.

Protect this example's panel with authentication middleware. Callbacks run when the page renders, not when the panel registers, and their resolved values are not cached between requests. Inside a form, callbacks also read its [current state](../04-forms/01-overview.md#field-callbacks). Settings that depend only on form values can use [expressions](05-expressions.md) to update in the browser without a request.

## Resolving child schemas

The same `schema()` method accepts an array or a callback that builds a component's children from the current request. The last call replaces the previous configuration, including when you switch between arrays and callbacks:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Http\Request;

Section::make('Account')
    ->schema(static fn (Request $request): array => [
        Text::make($request->user()->name),
    ]);
```

Duplicate keys in a dynamic schema fail the request. Page and form schemas stay fixed; put request-dependent children in sections, unordered lists or custom components. Callbacks should only read data; use form [hooks](../04-forms/05-live-updates.md) to change state and a [submit handler](../04-forms/01-overview.md#submitting-a-form) for side effects.

<DynamicSetting language="php" methods="schema()" expressions="none" />

[Repeater item schemas](../04-forms/04-repeater.md#choosing-each-items-fields) also resolve callbacks inside each item. Child schema callbacks may return a `Schema`, including its layout configuration, or an array. `Schema` itself contains fixed components, not a callback. Page and form schemas accept only fixed arrays or `Schema` objects.

Built-in `Text`, `TextInput` and `Select` components do not accept children: a nonempty fixed schema or any `schema()` callback raises a `LogicException`. Use a section to group components instead.
