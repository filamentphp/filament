---
title: Key-value
---

## Introduction

The key-value field edits named values, such as metadata or product details, as rows of a key and its value:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
```

You may fill it with a JSON object of keys and values, or with a list of rows with `key` and `value`. It submits an object of keys to values, such as `{ "og:type": "website" }`. A `HashMap` has no stable order, so use rows to choose one.

A [hook](live-updates#running-a-hook-when-a-field-changes) may set the field in the same shapes, such as `context.set("meta", json!({ "og:type": "website" }))`. `context.get("meta")` returns an object of keys to values, without rows that have a blank key. `context.state().get("meta")` returns the rows by item key instead.

A number, `bool` or `null` that the user doesn't edit keeps its type, except that an integer beyond 9,007,199,254,740,991 becomes text, since browsers can't hold it exactly. An edited value is submitted as text, and an emptied value as `null`. Values can't be nested objects or lists.

Use a [key-value entry](../infolists/key-value-entry) to display the same rows without editing them.

### Saving to a model

If you save the values in a model, use a JSON column and declare its field as an object:

```rust
use laravel::db::Json;
use laravel::model::model;
use serde_json::{Map, Value};

#[model]
pub struct Product {
    pub id: u64,
    pub meta: Json<Map<String, Value>>,
}
```

## Setting default values

The field starts with one blank row. To start with other rows, pass them to `default()`:

```rust
use filament::forms::KeyValue;
use serde_json::json;

KeyValue::new("meta")
    .default(json!({
        "og:type": "website",
        "og:site_name": "Filament"
    }))
```

<DynamicSetting language="rust" methods="default()" expressions="server" />

## Adding rows

An action button is displayed below the rows to allow the user to add a new row.

### Setting the add action button's label

You may change the button's label using the `add_action_label()` method:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .add_action_label("Add property")
```

<DynamicSetting language="rust" methods="add_action_label()" expressions="browser" />

### Preventing the user from adding rows

You may prevent the user from adding rows using the `addable(false)` method:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .addable(false)
```

<DynamicSetting language="rust" methods="addable()" expressions="browser" />

`addable()`, `deletable()`, `reorderable()`, `editable_keys()` and `editable_values()` control the field's interface, not what a request may submit. To protect saved values, check the submitted values before saving them.

## Deleting rows

An action button is displayed on each row to allow the user to delete it. You may change its label using the `delete_action_label()` method:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .delete_action_label("Remove property")
```

<DynamicSetting language="rust" methods="delete_action_label()" expressions="browser" />

### Preventing the user from deleting rows

You may prevent the user from deleting rows using the `deletable(false)` method:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .deletable(false)
```

<DynamicSetting language="rust" methods="deletable()" expressions="browser" />

`deletable()` is evaluated for each row, so `context.get()` reads that row's `key` and `value`:

```rust
use filament::Context;
use filament::forms::KeyValue;

KeyValue::new("meta")
    .deletable(|context: Context| async move { Ok(context.get("key") != "og:type") })
```

## Reordering rows

You may allow the user to reorder rows using the `reorderable()` method. The handle on each row also works with the keyboard:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .reorderable(true)
    .reorder_action_label("Move property")
```

<DynamicSetting language="rust" methods="reorderable() reorder_action_label()" expressions="browser" />

A `HashMap`, a `BTreeMap`, and MySQL `JSON` and PostgreSQL `jsonb` columns don't keep the order of keys, so a saved order can be lost. To keep it, [submit a list of rows](#submitting-a-list-of-rows).

### Submitting a list of rows

You may submit a list of rows with `key` and `value` in their current order using the `submit_as_list(true)` method:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .reorderable(true)
    .submit_as_list(true)
```

Callbacks still read `context.get("meta")` as an object of keys to values. `context.state().get("meta")` returns the rows in their order.

The submit handler and the model may then hold the rows as a list of structs:

```rust
use laravel::db::Json;
use laravel::model::model;
use serde::{Deserialize, Serialize};
use serde_json::Value;

#[derive(Clone, Debug, Deserialize, PartialEq, Serialize)]
pub struct Property {
    pub key: String,
    pub value: Value,
}

#[model]
pub struct Product {
    pub id: u64,
    pub meta: Json<Vec<Property>>,
}
```

## Editing keys

### Customizing the key inputs' label

You may change the label of the key inputs using the `key_label()` method:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .key_label("Property name")
```

<DynamicSetting language="rust" methods="key_label()" expressions="browser" />

### Adding key input placeholders

You may add a placeholder to the key inputs using the `key_placeholder()` method:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .key_placeholder("og:title")
```

<DynamicSetting language="rust" methods="key_placeholder()" expressions="browser" />

### Preventing the user from editing keys

You may make the key inputs read-only using the `editable_keys(false)` method. New rows have read-only keys too, so prevent adding rows as well:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .editable_keys(false)
    .addable(false)
```

<DynamicSetting language="rust" methods="editable_keys()" expressions="browser" />

## Editing values

### Customizing the value inputs' label

You may change the label of the value inputs using the `value_label()` method:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .value_label("Property value")
```

<DynamicSetting language="rust" methods="value_label()" expressions="browser" />

### Adding value input placeholders

You may add a placeholder to the value inputs using the `value_placeholder()` method:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .value_placeholder("My website")
```

<DynamicSetting language="rust" methods="value_placeholder()" expressions="browser" />

### Preventing the user from editing values

You may make the value inputs read-only using the `editable_values(false)` method:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .editable_values(false)
```

<DynamicSetting language="rust" methods="editable_values()" expressions="browser" />

## Key-value validation

Rows with a blank key and value aren't submitted. A row with a value needs a key, and each key must be unique. Keys are compared as exact text, so `1` and `01` are different keys.

If your submit handler [returns a validation error](overview#returning-validation-errors-from-the-submit-handler) for a key, such as `meta.og:type`, the message shows on that row's value.

Use `required()` to require at least one row with a key:

```rust
use filament::forms::KeyValue;

KeyValue::new("meta")
    .required(true)
```

Rules you add with `rules()` check the object of keys to values that `context.get("meta")` returns.

The field processes at most 100 rows, which count towards the form's [processing limit](repeater#limiting-item-processing). You may change the field's limit using `max_items_for_processing()`.

<DynamicSetting language="rust" methods="max_items_for_processing()" expressions="none" />

## Customizing the row actions

This field uses action objects for customization of its buttons. Pass a closure to an action registration method. It receives the [`Action`](../actions/overview), which you can customize, and returns it. To read the form or return another component, pass an async closure that also receives the `Context`. The delete and reorder actions run inside their row, so `context.get()` reads its `key` and `value`:

- `add_action()`
- `delete_action()`
- `reorder_action()`

For example, you may ask the user to confirm before deleting a row:

```rust
use filament::actions::Action;
use filament::forms::KeyValue;
use filament::schemas::Modal;

KeyValue::new("meta")
    .delete_action(|action: Action| action
        .modal(Modal::new()
            .heading("Delete this property?")))
```

Calling a method again replaces its callback, and passing `true` restores the default button.
