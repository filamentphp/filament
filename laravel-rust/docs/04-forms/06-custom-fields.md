---
title: Custom fields
---

## Introduction

You may build your own form fields with a Rust type and a React control, including fields that hold a collection of items.

## Building a custom field

A custom field gets the same builders as a built-in field, such as `label()`, `required()` and `live()`. Pair a React component with a Rust type that implements the `Field` trait:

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

Keep each setting that can depend on the form in a `Prop<T>`. `Prop::fixed()` holds a value, and `resolve()` works out the value from the `Context`.

Add a setter taking `impl Into<Prop<T>>` in a second `impl` block for the same `Rating` type:

```rust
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

When one setting depends on the final value of another, override `Field::configure(&mut self)`. Filament calls it once after the builders run, before the field has a form context.

Send each setting from `props()` with `Props::prop()`, so the browser follows its expression as the user changes the form. Add plain values with `Props::insert()`:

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

Calling `insert()` with the same name replaces the value and removes its expression. The value then changes only when the form renders again.

When the React component receives a converted value, add the setting with `Props::prop_map()`. For example, `.prop_map("note", &self.note, context, |note| (!note.is_empty()).then_some(note))` sends an empty text as `null`. The browser receives an expression's result without the conversion, so keep to conversions the React component makes itself.

For a fallback, use `self.note.clone().or_if_blank("No note")`, which applies it in the browser too.

When `props()` already worked out a value from a setting, such as options it loaded, add it with `Props::resolved(name, value, &setting, context)`. The browser then still follows the setting's expression.

### Providing default modals

In `Field::configure()`, call `self.field.default_actions([("help", Modal::new().heading("Rating scale"))])` to offer a [modal](../actions/modals) by name. An explicit `surface("help", modal)` on the field takes precedence.

For modals that depend on form state, pass a callback that takes `Context` and returns a `BTreeMap<String, Modal>`. Filament resolves it when rendering the field and on each modal request.

To embed a writing [action](../actions/overview), call `action.action_form_modal(&context).await?` inside that callback. Match the `filament::actions::ActionFormModal` it returns:

- `Dialog { name, modal }`: register the dialog with `defaults.insert(name, *modal)`.
- `Unavailable`: the action is unauthorized, hidden or disabled. Don't offer it to the user.
- `Immediate`: the field can proceed without a dialog.

For a `Dialog`, `action.has_action_schema()` distinguishes a form from a confirmation. It returns `true` for a declared `schema()`, even an empty one, and `false` for `requires_confirmation(true)` without a schema. For example, the [rich editor](rich-editor#configuring-the-block-form-and-preview) offers an edit button only for blocks with a form.

An embedded action can't use `validate_parent_form(true)` because the field owns the dialog.

### Building the field from an attribute

To build the field from a [record attribute](../resources/attributes), add a `from_attribute()` constructor that passes your `new()` to `filament::forms::from_attribute()`. The field gets the attribute's label and rules, and `base().attribute_case()` returns the attribute:

```rust
impl Rating {
    pub fn from_attribute(case: impl filament::Attributes) -> Self {
        filament::forms::from_attribute(case, Self::new)
    }
}
```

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

Use `field.validation_message()` with a key named after the Laravel rule it mirrors, such as `between`, and a default message, so applications can replace it with `validation_messages()`. Replace placeholders other than `:attribute` yourself. `field.required_error()` uses the `required` key.

Custom fields inherit [`strip_characters()` and `trim()`](text-input#stripping-characters). They apply to strings before `validate_state()`, including defaults and values set in code. For a field holding a list, call `self.base().clean_state(context, &mut text).await?` on each string item in `submitted_state()`. The form runs the field's `rules()` after `validate_state()` passes.

If the value is a list, return rules for each of its items from `nested_recursive_validation_rules(&self) -> &[Prop<Vec<Rule>>]` in the `Field` implementation. Filament resolves them with the field's `Context` and shows their first failure on the field, as the [tags input](tags-input#tags-validation) does. Check the items' types in `validate_state()`, since the rules run after it passes.

In `validate_state()`, `field.initial_value()` returns a future you can await to read the server fill or default, not opening arguments or previous browser edits. It returns `None` in a Builder dialog that edits a draft, so defer that comparison until the parent form validates the field.

In new repeater items and action dialogs, a default counts only if both the value and the schema are fixed. In a dialog, load authorized values with `fill_form()`. Filament ignores field transformations for this comparison because they can read the user's opening arguments.

Use `self.base().has_state_cleanup()` in `props()` to tell your control when to defer length checks or number conversion to the server. It returns `true` for a configured callback without running it.

A hidden or disabled field that opts into submission skips validation of its protected server value. To validate it too, such as for [file uploads](file-upload) whose authorization can change, return `true` from `validates_protected_state()`.

To receive files or look up file metadata, return a reference to your [upload policy](upload-policies#enabling-uploads-on-a-custom-field) from `upload_policy(&self) -> Option<&filament::Upload>`. During validation, use `context.current_upload()?` to check references for this field.

### Saving images embedded in a field

If your field stores image IDs inside a document, like the [rich editor](rich-editor#attaching-images), use `policy.for_attachments()` to restrict the policy to image types. Return a reference to that policy from `upload_policy()`. Override `Field::can_upload()` to control new uploads independently of access to saved images.

In `props()`, use `context.current_upload()?.definition()` to read the filtered policy. Send `file_types()`, `size_minimum()`, `size_limit()`, `is_direct()` and `chunk_size_kilobytes()` to your control. Sizes are in kilobytes.

In `validate_state()`, check each ID with `context.current_upload()?.inspect(id).await`. Filament checks temporary references and calls `resolve_existing_using()` for every permanent ID, including IDs in a document the server filled. Modals allow existing images but reject temporary references. Never accept a path or preview URL from the document.

Override `save_file_attachments(&self, context: &Context, value: Value) -> BoxFuture<Value>` to store each distinct temporary upload once and return the value with permanent IDs. Filament calls it after validation and `submit_value()`, before the field's `submit_using()` callback, only when the page form submits to a handler or saves through persistence. Validating a parent form for an action leaves its temporary uploads available for a later save.

### Converting the value

The `Field` trait's other methods have defaults that suit a field holding one value. You may override them to hold or convert something else:

- `default_state()` returns the value the field starts with when the form fills none, in its browser representation. `null` by default.
- `filled_state()` converts a loaded value or default after `fill_using()`. It calls `browser_state()` by default. Override it for conversions that should run only on fill, such as changing a stored time to the user's time zone.
- `browser_state()` converts values written by hooks or methods and a hook's old value to the type the React component sends back, such as a number to the text a text input holds.
- `browser_state_format(&self) -> Option<&'static str>` names a distinct browser state format. Fields sharing a state path must return the same format. The default is `None`.
- `validate_browser_state(&self, path: &str, value: &Value) -> laravel::Result<()>` can reject malformed browser input with `InvalidInput` before conversion. This also checks the previous value before passing it to an update hook.
- `submitted_state()` converts the cleaned value after `validate_state()` and before additional validation rules, such as empty text to `null`.
- `submit_value(&self, context: &Context, value: Value) -> BoxFuture<Value>` converts a scalar field's value after validation and before `submit_using()`. For example, a [boolean radio group](radio#setting-boolean-options) validates `"0"` and `"1"` and submits `false` and `true`, and a [select](select#using-typed-values) submits its chosen option's typed value.

When validating one repeater item, [`distinct()`](repeater#distinct-state-validation) also calls `submitted_state()` on the matching fields in other items without running their `validate_state()` or `submit_using()`.

Make `browser_state()` idempotent, since Filament also runs it on values already in that type.

### Supporting local repeater edits

By default, a custom field needs the server to [create or clone a repeater item](repeater#editing-items-without-a-request). Return `true` from `supports_local_items()` only when the browser can reuse your field's rendering for any item without application callbacks or server-only data. For a scalar field, also return `true` from `has_fixed_default()` only when `default_state()` returns a constant browser value without running application code. Filament can then send that value to the browser even when no items exist.

If adding, cloning or deleting a sibling item changes how your field renders, return `true` from `depends_on_sibling_items()`.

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

## Linking existing records

Assign the `association()` of a [relationship select](select#integrating-with-a-model-relationship) or a [relationship checkbox list](checkbox-list#integrating-with-a-model-relationship) to your `FieldBase` to reuse its options, authorization, loading and saving rules. Map the typed foreign key on the custom field itself, even when the state path differs:

```rust
use crate::models::{Post, User};
use filament::forms::{Field, Select};

fn configure_author(field: &mut impl Field) {
    let source = Select::new("author")
        .relationship(Post::author, User::name)
        .authorize_option_using(|_, record: User| async move { Ok(record.editor) });

    field.base_mut().attribute(Post::author_id);
    field.base_mut().association = source.association();
}
```

Use the same association in your field's callbacks to load authorized choices:

- `association.options_page(&context, search, page).await?` returns a `SelectOptionPage`, starting at page `1`. Pass `None` to browse or `Some(search)` to search.
- `association.option_labels(&context, &["1", "2"]).await?` looks up selected options together as a `Vec<SelectOption>`.

For a `BelongsToMany` relationship, keep `null` distinct from `[]`. Filament disables the field and sends `null` when the user can manage more than 100 links. It checks the limit again before syncing and leaves the links and pivot data untouched if they're still over the limit.

## Building collection fields

A field whose value is a list of items, as a [repeater](repeater)'s is, stores a `Prop<filament::Schema>` and returns a reference from `fn item_schema(&self) -> Option<&Prop<Schema>>`. `None`, the default, means a scalar field, and `Some` of an empty schema still means a collection, whose [columns](../schemas/layouts#grid-system) apply inside each item.

Use `Prop::fixed(schema)` for fixed components or `Prop::from(|context: Context| async move { Ok(schema) })` for a callback, which resolves inside each item with its values, subject, `item_key()` and zero-based `item_index()`. The form gives the items keys and submits them as a list.

To start with empty items, return the count from `fn default_item_count(&self) -> Option<&Prop<usize>>` instead of allocating a list in `default_state()`. Filament checks the count against the [processing limits](repeater#limiting-item-processing) before creating the items.

When your field [supports local edits](#supporting-local-repeater-edits) inside another repeater, `local_default_item_count()` returns the fixed count or `Some(0)` if you haven't configured one. If you use a dynamic count, `default()` or `fill_using()`, it returns `None` so the server builds the starting items.

The server also builds [simple items](repeater#simple-repeaters-with-one-field) when the count is positive, since each starts with `null` rather than the child field's default. Override `local_default_item_count()` to return `None` if your field needs the server for another reason.

A collection holds at most `DEFAULT_MAX_ITEMS_FOR_PROCESSING` items. You may change that using `max_items_for_processing()`, such as in the field's constructor. Its closure doesn't receive the form's state, so the user can't raise the limit.

<DynamicSetting language="rust" methods="max_items_for_processing()" expressions="none" />

Each item renders as a `collection-item` with its key in the `item` prop. To use your own [React renderer](../../../ui/docs/03-custom-components.md#rendering-a-component), override `fn item_kind(&self) -> &'static str` with its registered type, and return more props from `item_props()`, where `context.get()` reads the item's fields.

A custom field with `item_identity()` must enforce its own copying rules in its methods, since neither a browser item key nor a record selector grants access to a record.

Override `validate_item_schema()` to return an error when your renderer needs a different number of immediate children. It receives the count, including hidden components, and the field's resolved props, or `None` when checking a fixed schema at startup.

By default, [targeting an item](live-updates#rendering-only-some-components-again) refreshes only that item unless a `schema()` callback builds the collection field. Return `true` from `should_render_with_item()` to always refresh the whole collection field instead.

If each item holds one field, return its name from `simple_item()`, and the collection fills from and submits a flat list of that field's values, as a [simple repeater](repeater#simple-repeaters-with-one-field) does.

If the field fills from a value that isn't a list of items, convert it in `filled_items()`, which runs after `fill_using()` and when a hook sets an object or list with an entry that isn't an item. To submit an object instead of a list, return the names of the two fields that hold each item's key and value from `map_item()`, such as `Some(("key", "value"))`. `context.get()` and the field's `rules()` read the items by their keys unless you convert them in `callback_state()`.

To leave an item out of the submitted value, return `false` for it from `should_submit_item()`, as the [key-value field](key-value#key-value-validation) does for blank rows. It receives the values the item's fields submit.

## Shipping a custom field in a package

You may ship a custom field in its own crate, for other apps to use. Put its React half in a `ui` directory beside the crate's `Cargo.toml`, as the [UI documentation](../../../ui/docs/03-custom-components.md#shipping-components-in-a-package) explains. An app then lists the crate's name in its Vite plugin's `packages` option. To add the field with resources and pages to chosen panels, bundle them in a [plugin](../panels/plugins).
