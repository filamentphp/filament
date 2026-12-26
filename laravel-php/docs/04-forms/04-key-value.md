---
title: Key-value
---

## Introduction

The key-value field edits named values, such as metadata or product details, as rows of a key and its value:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta');
```

You may fill it with an array of keys and values, or with a list of rows with `key` and `value`. It submits an array of keys and values, such as `['og:type' => 'website']`.

A [hook](live-updates#running-a-hook-when-a-field-changes) may set the field in the same shapes, such as `$set('meta', ['og:type' => 'website'])`. `$get('meta')` returns an array of keys and values, without rows that have a blank key, so add a row with `$set('meta', array_replace($get('meta'), ['og:type' => 'website']))`. `$rawState` in the field's own callbacks is the array of rows by item key.

A number, boolean or `null` that the user doesn't edit keeps its type, except that an integer beyond 9,007,199,254,740,991 becomes text, since browsers can't hold it exactly. An edited value is submitted as text, and an emptied value as `null`. Values can't be nested arrays or objects.

Use a [key-value entry](../infolists/key-value-entry) to display the same rows without editing them.

### Saving to an Eloquent model

If you save the values in an Eloquent model, add an `array` [cast](https://laravel.com/docs/eloquent-mutators#array-and-json-casting) to the attribute:

```php
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'meta' => 'array',
        ];
    }
}
```

## Setting default values

The field starts with one blank row. To start with other rows, pass them to `default()`:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->default([
        'og:type' => 'website',
        'og:site_name' => 'Filament',
    ]);
```

<DynamicSetting language="php" methods="default()" expressions="server" />

## Adding rows

An action button is displayed below the rows to allow the user to add a new row.

### Setting the add action button's label

You may change the button's label using the `addActionLabel()` method:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->addActionLabel('Add property');
```

<DynamicSetting language="php" methods="addActionLabel()" expressions="browser" />

### Preventing the user from adding rows

You may prevent the user from adding rows using the `addable(false)` method:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->addable(false);
```

<DynamicSetting language="php" methods="addable()" expressions="browser" />

`addable()`, `deletable()`, `reorderable()`, `editableKeys()` and `editableValues()` control the field's interface, not what a request may submit. To protect saved values, check the submitted values before saving them.

## Deleting rows

An action button is displayed on each row to allow the user to delete it. You may change its label using the `deleteActionLabel()` method:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->deleteActionLabel('Remove property');
```

<DynamicSetting language="php" methods="deleteActionLabel()" expressions="browser" />

### Preventing the user from deleting rows

You may prevent the user from deleting rows using the `deletable(false)` method:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->deletable(false);
```

<DynamicSetting language="php" methods="deletable()" expressions="browser" />

`deletable()` is evaluated for each row, so `$get()` reads that row's `key` and `value`:

```php
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Get;

KeyValue::make('meta')
    ->deletable(static fn (Get $get): bool => $get('key') !== 'og:type');
```

## Reordering rows

You may allow the user to reorder rows using the `reorderable()` method. The handle on each row also works with the keyboard:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->reorderable()
    ->reorderActionLabel('Move property');
```

<DynamicSetting language="php" methods="reorderable() reorderActionLabel()" expressions="browser" />

MySQL `JSON` and PostgreSQL `jsonb` columns don't keep the order of keys, so a saved order can be lost. To keep it, [submit a list of rows](#submitting-a-list-of-rows).

### Submitting a list of rows

You may submit a list of rows with `key` and `value` in their current order, such as `[['key' => 'og:type', 'value' => 'website']]`, using the `submitAsList()` method:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->reorderable()
    ->submitAsList();
```

Callbacks still read `$get('meta')` as an array of keys and values. `$rawState` in the field's own callbacks holds the rows in their order.

## Editing keys

### Customizing the key inputs' label

You may change the label of the key inputs using the `keyLabel()` method:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->keyLabel('Property name');
```

<DynamicSetting language="php" methods="keyLabel()" expressions="browser" />

### Adding key input placeholders

You may add a placeholder to the key inputs using the `keyPlaceholder()` method:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->keyPlaceholder('og:title');
```

<DynamicSetting language="php" methods="keyPlaceholder()" expressions="browser" />

### Preventing the user from editing keys

You may make the key inputs read-only using the `editableKeys(false)` method. New rows have read-only keys too, so prevent adding rows as well:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->editableKeys(false)
    ->addable(false);
```

<DynamicSetting language="php" methods="editableKeys()" expressions="browser" />

## Editing values

### Customizing the value inputs' label

You may change the label of the value inputs using the `valueLabel()` method:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->valueLabel('Property value');
```

<DynamicSetting language="php" methods="valueLabel()" expressions="browser" />

### Adding value input placeholders

You may add a placeholder to the value inputs using the `valuePlaceholder()` method:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->valuePlaceholder('My website');
```

<DynamicSetting language="php" methods="valuePlaceholder()" expressions="browser" />

### Preventing the user from editing values

You may make the value inputs read-only using the `editableValues(false)` method:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->editableValues(false);
```

<DynamicSetting language="php" methods="editableValues()" expressions="browser" />

## Key-value validation

Rows with a blank key and value aren't submitted. A row with a value needs a key, and each key must be unique. Keys are compared as exact text, so `1` and `01` are different keys. PHP turns a submitted key such as `1` into an integer.

If your submit handler [returns a validation error](overview#returning-validation-errors-from-the-submit-handler) for a key, such as `meta.og:type`, the message shows on that row's value.

Use `required()` to require at least one row with a key:

```php
use Filament\Forms\Components\KeyValue;

KeyValue::make('meta')
    ->required();
```

Rules you add with `rules()` check the array of keys and values that `$get('meta')` returns.

The field processes at most 100 rows, which count towards the form's [processing limit](repeater#limiting-item-processing). You may change the field's limit using `maxItemsForProcessing()`.

<DynamicSetting language="php" methods="maxItemsForProcessing()" expressions="none" />

## Customizing the row actions

This field uses action objects for customization of its buttons. Pass a function to an action registration method. It receives the `$action` object, which you can [customize](../actions/overview), and `$state` with the field's array of keys and values. The delete and reorder actions also read their row through `$get()`:

- `addAction()`
- `deleteAction()`
- `reorderAction()`

For example, you may ask the user to confirm before deleting a row:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\KeyValue;
use Filament\Schemas\Components\Modal;

KeyValue::make('meta')
    ->deleteAction(static fn (Action $action): Action => $action
        ->modal(Modal::make()
            ->heading('Delete this property?')));
```

Calling a method again replaces its callback, and passing `null` restores the default button.
