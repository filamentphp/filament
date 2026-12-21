---
title: Key-value entry
---

## Introduction

`KeyValueEntry` displays named values, such as metadata or product details, as a table of keys and values:

```php
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Schema;

Schema::make()
    ->subject(['meta' => [
        'description' => 'Filament is a collection of Laravel packages',
        'og:type' => 'website',
        'og:site_name' => 'Filament',
    ]])
    ->components([
        KeyValueEntry::make('meta'),
    ]);
```

The state may be an array, collection or decoded JSON object of keys and values, or a list of rows with `key` and `value`, such as `[['key' => 'og:type', 'value' => 'website']]`. Rows display in the order you give them. If you store the values in an Eloquent model, add an `array` [cast](https://laravel.com/docs/eloquent-mutators#array-and-json-casting) to the attribute.

Keys and values display as plain text. `0` and `false` display as they are, a `null` value displays as an empty cell, and a nested array or object displays as JSON. Any other state, such as a string, fails the render.

## Customizing the column labels

The key column is labelled "Key" and the value column "Value". You may change them with `keyLabel()` and `valueLabel()`:

```php
use Filament\Infolists\Components\KeyValueEntry;

KeyValueEntry::make('meta')
    ->keyLabel('Property name')
    ->valueLabel('Property value');
```

<DynamicSetting language="php" methods="keyLabel() valueLabel()" expressions="browser" />

## Displaying a placeholder

An entry without values shows "No entries". You may change it with `placeholder()`, or use `default()` to display other values instead:

```php
use Filament\Infolists\Components\KeyValueEntry;

KeyValueEntry::make('meta')
    ->placeholder('No metadata');
```

The entry also supports the [shared entry settings](overview#presenting-the-value), such as `label()`, `url()`, `tooltip()` and `action()`, which apply to the whole table.
