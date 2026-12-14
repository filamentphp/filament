---
title: Sections
---

## Introduction

A section groups content under a heading and an optional description:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Welcome')
    ->description('Everything you need to run the site.')
    ->schema([
        Text::make('Choose a page from the navigation to get started.'),
    ]);
```

## Configuring section presentation

Sections use an `h2` heading by default. Choose `HeadingLevel::H1` through `HeadingLevel::H6` to match the document hierarchy, independently of typography:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\HeadingLevel;

Section::make('Billing')
    ->headingLevel(HeadingLevel::H3);
```

<DynamicSetting language="php" methods="headingLevel()" expressions="browser" />

Sections do not infer heading levels from nesting. Unsupported expression results raise a configuration error on the server.

Use `aside()` to place the heading and description beside the content card when the section is at least `64rem` wide (1024px at the default root font size). Below that width they stack above the card in reading order. This depends on the section's width, not the viewport:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Billing')
    ->description('Choose where invoices are sent.')
    ->aside()
    ->schema([
        TextInput::make('billing_email')
            ->email(),
    ]);
```

<DynamicSetting language="php" methods="aside()" expressions="browser" />

Use `aside(false)` to restore a standard card. This setting does not configure columns inside the section.

Use `Section::make()` or an empty heading for a card without a heading. The header disappears when its heading, description and header components are all empty, including with `aside()`, unless the section is collapsible and needs a disclosure button. Changing presentation preserves field values.

## Collapsing sections

Use `collapsible()` to let the user expand and collapse a section, and `collapsed()` to start it collapsed:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Billing')
    ->key('billing')
    ->collapsible(true)
    ->collapsed(true)
    ->collapsePersistenceKey('billing-preferences')
    ->schema([TextInput::make('billing_email')->email()]);
```

Both flags default to `false`. Each setter replaces only its own setting: `collapsed(true)` does not enable `collapsible()`, and `collapsible(false)` does not reset the initial collapsed state. `collapsed()` is an initial presentation default, not a command that overrides the user's browser choice on every server response.

<DynamicSetting language="php" methods="collapsible() collapsed() collapsePersistenceKey()" expressions="browser" />

Persistence is opt-in. Give the section an explicit, stable `key()` and a nonempty `collapsePersistenceKey()`. The browser scopes that identity by panel ID, page URL pathname and the section's absolute component key; headings never provide identity. Changing the heading does not reset the preference. Use distinct keys for distinct sections, and change the persistence identity when you intentionally want a fresh preference. A `null` (the default) or empty persistence key means no browser storage.

Inside a repeater, the absolute component key includes the item key. If item keys come from list positions, a different record may inherit the preference after you reorder and reload the list. Only persist a per-record preference when the item key stays with the record.

The browser remembers the user's expansion choice in `localStorage` on a best-effort basis. Storage can be unavailable or cleared; it is not server-side or cross-device state. A remembered choice takes precedence over the initial collapsed default. Do not put secrets in persistence identities.

Collapsing is presentation only, not authorization or lazy loading. The server still builds the children, including header and footer schemas, and their fields still fill, validate and submit. Protect sensitive data with server authorization rather than collapsing it.

## Composing section headers and footers

Use `header()` to add components below the heading and description, and `footer()` to add them below the body:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Billing')
    ->key('billing')
    ->header([
        Text::make('Monthly plan')
            ->key('summary'),
    ])
    ->schema([Text::make('Your current subscription.')])
    ->footer([
        Text::make('Prices exclude tax.')
            ->key('summary'),
    ]);
```

Both methods accept an array, a `Schema` with its own columns, or a server callback returning either. The last call replaces that position without changing the body or other positions; `[]` clears it. Slot callbacks read the owner's child state scope and receive the owning section as `$component`. Callbacks on components inside a slot read the slot's nested scope. Browser expressions belong on those components, not on the schema itself.

Give sections distinct keys when they share slot names under the same keyed ancestor. Use separate state paths too when their fields have the same name; a key alone does not change state paths.

Header and footer components support the same field settings, hooks and methods as body components. The position's name adds a level to keys and state paths: the summaries above have keys `billing.header.summary` and `billing.footer.summary`. Inside a section with `statePath('billing')`, a header field named `note` has state path `billing.header.note`; its callback reads `../mode` to reach a body field named `mode`. Fields still belong to the enclosing form, including inside repeater items.

Custom layout components use `slot('name', $schema)` and render named content through the [shared registry](../../../ui/docs/03-custom-components.md#rendering-named-slots). Names start with an ASCII letter and contain only ASCII letters, digits, underscores or hyphens. Give body components different keys from the slot containers; duplicate absolute keys fail as usual. Built-in fields, forms and `Text` do not accept named slots. Additional section positions are not included. Use [actions](../06-actions/01-overview.md) to add links, buttons and modal editors to any schema.
