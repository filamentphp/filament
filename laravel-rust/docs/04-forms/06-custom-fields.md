---
title: Custom fields
---

## Introduction

You may build your own form fields with a Rust type and a React control, including fields that hold a collection of items.

## Building a custom field

A custom field works exactly as Filament's own do: it gets the same builders, such as `label()`, `required()`, `live()` and `after_state_updated()`, and the form handles what they set. Like a [custom component](../schemas/custom-components), it has two halves: a React component that renders it, and a Rust type that implements the `Field` trait:

```rust
use filament::Context;
use filament::forms::{BoxFuture, Field, FieldBase, FieldName, ResolvedField};
use filament::props::{Prop, Props};
use serde_json::Value;

#[derive(Clone, Debug)]
pub struct Rating {
    field: FieldBase,
    stars: Prop<u64>,
}

impl Rating {
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("rating", name),
            stars: Prop::fixed(5),
        }
    }
}

impl Field for Rating {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(Props::new()
            .prop("stars", &self.stars, context))
    }
}

filament::field_builders!(Rating);
```

- `FieldBase::new()` takes the `type` of the field's React component and the field's name. The field keeps it and returns it from `base()` and `base_mut()`.
- `filament::field_builders!()` gives the type the builders every field has.
- `props()` returns the props of the React component, besides those every field sends, built with `Props`, as [adding settings](#adding-settings) explains.

Then register the React half under the same `type` and connect it to the form with `useField()`, as the [UI documentation](../../../ui/docs/04-custom-fields.md#binding-a-field-to-its-state) explains.

Keep each custom field in its own file. With several panels, keep the ones they share directly in `src/filament/`.

### Adding settings

Keep each setting that can depend on the form in a `Prop<T>`, and give it one setter taking `impl Into<Prop<T>>`. `Prop::fixed()` holds a value, and `resolve()` works out the value from the `Context`:

```rust
use filament::forms::FieldBase;
use filament::props::Prop;

#[derive(Clone, Debug)]
pub struct Rating {
    field: FieldBase,
    stars: Prop<u64>,
}

impl Rating {
    #[must_use]
    pub fn stars(mut self, stars: impl Into<Prop<u64>>) -> Self {
        self.stars = stars.into();
        self
    }
}
```

An app then calls `stars(10)`, `stars(|context: Context| async move { Ok(10) })` or `stars(when(state("plan").is("pro"), 10_u64, 5))`. A setting of your own type converts with `impl From<MyType> for Prop<MyType>`, using `Prop::fixed()`.

<DynamicSetting language="rust" methods="stars()" expressions="browser" />

Send each setting from `props()` with `Props::prop()`, which adds its value for the form's state. For an expression, it also adds the expression, which the browser follows as the user changes the form. Add plain values with `Props::insert()`:

```rust
fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
    Box::pin(async move {
        Props::new()
            .insert("half", false)
            .prop("stars", &self.stars, context)
            .await
    })
}
```

A setting sent with `insert()`, or resolved and inserted yourself, follows the form only when the form renders again.

When the React component receives a converted value, add the setting with `Props::prop_map()`. For example, `.prop_map("note", &self.note, context, |note| (!note.is_empty()).then_some(note))` sends an empty text as `null`. The browser receives an expression's result without the conversion, so keep to conversions the React component makes itself.

For a fallback, use `self.note.clone().or_if_blank("No note")`, which applies it in the browser too.

When `props()` already worked out a value from a setting, such as options it loaded, add it with `Props::resolved(name, value, &setting, context)`. The browser then still follows the setting's expression.

### Validating the value

Override `validate_state()` in the `Field` implementation to return a validation message, or `None` for a valid value. This replaces the default required check, so call `field.required_error()` yourself. Check the value's type as well as its contents, since it comes from the browser:

```rust
fn validate_state<'a>(
    &'a self,
    context: &'a Context,
    value: &'a Value,
    field: &'a ResolvedField,
) -> BoxFuture<'a, Option<String>> {
    Box::pin(async move {
        if value.is_null() {
            return Ok(field.required_error(value));
        }

        let stars = self.stars.resolve(context).await?;

        Ok(match value.as_u64() {
            Some(number) if (1..=stars).contains(&number) => None,
            _ => Some(
                field
                    .validation_message("between", "The :attribute field must be between 1 and :max stars.")
                    .replace(":max", &stars.to_string()),
            ),
        })
    })
}
```

Use `field.validation_message()` with a constraint key and default message so applications can customize it with `validation_messages()`. Name keys after the Laravel rule they mirror, such as `between`. `:attribute` uses `validation_attribute()` or the field label; replace other placeholders yourself. `field.required_error()` uses the `required` key.

The field gets `rules()`, `validation_attribute()`, `validation_messages()` and `validated()` from `field_builders!`. The form runs `rules()` after `validate_state()` passes.

By default a hidden or disabled field that opts into submission skips validation of its protected server value. To check it before submission too, return `true` from `validates_protected_state()`. Use this for values whose authorization can change, such as [file uploads](file-upload).

To receive files or look up file metadata, return a reference to your [upload policy](upload-policies#enabling-uploads-on-a-custom-field) from `upload_policy(&self) -> Option<&filament::Upload>`. During validation, use `context.current_upload()?` to check references for this field.

### Converting the value

The `Field` trait's other methods have defaults that suit a field holding one value. You may override them to hold or convert something else. Each receives the [`Context`](overview#field-callbacks), so it can resolve the field's settings. While the form fills, the default and browser conversions read the fields before this one as already converted. The submitted conversion reads the state as it was validated:

- `default_state()` returns the value the field starts with when the form fills none, in its browser representation. `null` by default. If an app configures `fill_using()`, `browser_state()` normalizes the callback's result.
- `browser_state()` converts a filled value, or one a hook set, to the type the React component sends back, such as a number to the text a text input holds. It also normalizes outgoing browser state. An app's `fill_using()` runs before it for loaded values and defaults, but not for hook-written or old values.
- `submitted_state()` converts the valid value to the one the submit handler receives, such as an empty text to `null`. An app's `submit_using()` runs after it.

Make `browser_state()` idempotent: a value already in browser representation must remain unchanged when converted again. Put application-specific transformations that should run only while filling in `fill_using()` instead.

### Supporting local repeater edits

By default, a custom field needs the server to [create or clone a repeater item](repeater#editing-items-without-a-request). Return `true` from `supports_local_items()` only when the browser can reuse your field's rendering for any item without application callbacks or server-only data. For a scalar field, also return `true` from `has_fixed_default()` only when `default_state()` returns a constant browser value without running application code. Filament can then send that value to the browser even when no items exist.

### Adding server methods

You may give the field methods its React component calls by overriding `methods()`, which returns them by name. `Method::new()` makes one that only reads, and `Method::write()` one that changes the form's state, as the [custom components documentation](../schemas/custom-components#adding-server-methods) explains.

### Validating custom configuration

You may reject invalid configuration of the field by overriding `validate()`, which returns each problem as a sentence about the field. The panel lists them when the app starts, and a request fails when a field that a `schema()` callback returns has one. Read fixed settings with `Prop::value()`, which is `None` for a closure or an expression:

```rust
fn validate(&self) -> Result<(), Vec<String>> {
    match self.stars.value() {
        Some(0) => Err(vec!["it has stars(0), which shows no stars".to_owned()]),
        _ => Ok(()),
    }
}
```

## Building collection fields

A field whose value is a list of items, as a [repeater](repeater)'s is, stores a `Prop<filament::Schema>` and returns a reference from `fn item_schema(&self) -> Option<&Prop<Schema>>`. Use `Prop::fixed(schema)` for fixed components or `Prop::from(|context: Context| async move { Ok(schema) })` for a callback. The callback resolves inside each item with its current values, subject, stable `item_key()` and zero-based `item_index()`. Startup checks inspect only fixed schemas. Return `Some(&self.schema)` even when the schema has no components: a present empty schema still means a collection. `None`, the default, means a scalar field.

The schema configures the components and [columns](../schemas/overview#setting-columns) inside each item, not the list of items. It holds no request-local parent or state. The form then holds its items, gives them keys, and submits them as a list, as it does for the repeater. It holds at most `DEFAULT_MAX_ITEMS_FOR_PROCESSING` items. You may change that using the `max_items_for_processing()` method every field has, such as in its constructor. It accepts a fixed number too. Its closure doesn't receive the form's state, so the user can't raise the limit.

<DynamicSetting language="rust" methods="max_items_for_processing()" expressions="none" />

Each item renders as a `collection-item` node. To use your own [React renderer](../../../ui/docs/03-custom-components.md#rendering-a-component), override `fn item_kind(&self) -> &'static str` with its registered type. Filament supplies the `item` prop with the item's key. Return additional props from `item_props()`, where `context.get()` reads the item's fields. Settings among them follow their expressions in the browser, as a field's own props do.

The built-in repeater uses `repeater-item` and supplies its own `deletable` and `cloneable` settings. A custom field with `item_identity()` must enforce its own copying rules in its methods. Neither a browser item key nor a record selector grants access to a record.

Override `validate_item_schema()` if your renderer needs a particular number of immediate children. Filament passes the count, including hidden components, and `None` for the props when checking a fixed schema at startup. At render time it supplies the field's resolved props, once for a fixed schema even when the collection is empty, or for each dynamically resolved item schema. Return an error for an invalid configuration.

By default, [targeting an item](live-updates#rendering-only-some-components-again) refreshes only that item unless a `schema()` callback builds the collection field. Return `true` from `should_render_with_item()` to always refresh the whole collection field instead, for example when you need to check the item schema against the field's current props.

When each item holds one field and the field's value should be a flat list of that field's values, as a [simple repeater](repeater#simple-repeaters-with-one-field)'s is, return the field's name from `simple_item()` too. The form then fills each item from one value, held under that name, and submits each item as its value.

## Shipping a custom field in a package

You may ship a custom field in its own crate, for other apps to use. Put its React half in a `ui` directory beside the crate's `Cargo.toml`, as the [UI documentation](../../../ui/docs/03-custom-components.md#shipping-components-in-a-package) explains. An app then lists the crate's name in its Vite plugin's `packages` option.
