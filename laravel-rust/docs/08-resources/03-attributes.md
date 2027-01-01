---
title: Record attributes
---

## Defining attributes

You can describe the fields of a model, settings struct or data object in a separate enum. Derive `laravel::Enum` and implement `filament::Attributes`. To use model columns, enable Filament's `database` feature and a Laravel database driver:

```rust
use filament::{Attribute, Attributes};
use laravel::auth::Access;
use laravel::model::model;
use laravel::validation::Rule;

#[model]
pub struct Order {
    pub id: u64,
    pub total: i64,
    pub status: String,
    pub notes: String,
    pub country: String,
    pub city: String,
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
pub enum OrderAttribute {
    Total,
    Status,
    Notes,
    Country,
    City,
}

impl Attributes for OrderAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Total => Attribute::new(Order::total)
                .label("Order total")
                .rules([Rule::required(), Rule::min_value(0)])
                .authorize_update(Access::deny("Change the line items instead."))
                .sortable(true)
                .description("Amount in cents"),
            Self::Status => Attribute::new(Order::status)
                .options([("pending", "Pending"), ("paid", "Paid")]),
            Self::Notes => Attribute::new(Order::notes)
                .label("Delivery notes")
                .rules([Rule::max_length(500)]),
            Self::Country => Attribute::new(Order::country),
            Self::City => Attribute::new(Order::city)
                .depends_on([Order::country])
                .searchable(true),
        }
    }
}
```

With `laravel::Enum` in scope, use `OrderAttribute::VARIANTS` to list the fields. Each `rules()` call adds rules. [`authorize_view()` and `authorize_update()`](#restricting-access-to-an-attribute) decide who may see and change the field.

<DynamicSetting language="rust" methods="label() options()" expressions="server" />

<DynamicSetting language="rust" methods="rules() sortable() searchable() description()" expressions="none" />

## Using attributes on a resource

Pass `OrderAttribute::VARIANTS` to [`attributes()`](overview#registering-an-attribute-enum) to register all the variants on a resource:

```rust
use filament::resources::Resource;
use laravel::Enum;

use crate::attributes::{Order, OrderAttribute};
use crate::models::User;

Resource::<_, User>::new(Order::query)
    .attributes(OrderAttribute::VARIANTS)
    .api(true)
```

To select individual variants or mix them with manual declarations, use `filament::resources::Attribute::from_attribute()`. You can restrict a variant with `readable()` or override its search and sorting settings:

```rust
use filament::resources::{Attribute, Resource};

use crate::attributes::{Order, OrderAttribute};
use crate::models::User;

Resource::<_, User>::new(Order::query)
    .attributes([
        Attribute::from_attribute(OrderAttribute::Total)
            .readable(false),
        Attribute::from_attribute(OrderAttribute::Status)
            .sortable(true),
        Attribute::from_attribute(OrderAttribute::City)
            .searchable(false),
        Attribute::new(Order::country)
            .searchable(true),
    ])
```

Each `attributes()` call replaces the whole declaration. A manual `Attribute::new()` doesn't use a variant's settings or access rules, even if the names match.

## Inferring field types and options

A model column preserves its typed persistence binding, even when the database column has another name. For settings and data objects, pass a field reference instead:

```rust
use filament::Attribute;

struct Settings {
    default_country: Option<String>,
}

fn default_country() -> Attribute {
    Attribute::field("default_country", |settings: &Settings| &settings.default_country)
}
```

Use `value_type()` and `is_nullable()` to inspect the field. Passing just a name, such as `Attribute::new("total")`, leaves the type unknown.

Filament infers [labels, descriptions, colors and icons](enums) for cloneable, serializable Laravel enums that implement `filament::HasLabel`. For a custom field type or an enum without labels, implement `filament::AttributeType`, for example `impl filament::AttributeType for Priority {}`.

Use `options()` to override inferred choices or `without_options()` to restore inference.

## Building components from attributes

Pass a variant to `from_attribute()` to build a field, table column, infolist entry, text filter or select filter with the attribute's field name and settings:

```rust
use filament::forms::{TextInput, Textarea};
use filament::infolists::TextEntry;
use filament::resources::filters::SelectFilter;
use filament::tables::{Table, TextColumn};

use crate::attributes::OrderAttribute;

TextInput::from_attribute(OrderAttribute::Total);

Textarea::from_attribute(OrderAttribute::Notes)
    .autosize(true);

Table::new()
    .columns([TextColumn::from_attribute(OrderAttribute::Total)])
    .filters([SelectFilter::from_attribute(OrderAttribute::Status)]);

TextEntry::from_attribute(OrderAttribute::Total);
```

Fields get the attribute's label and rules, and selects, radios, checkbox lists and toggle buttons get its options, including inferred ones. Callbacks run for each request, as they do when you pass them to the component yourself.

Columns and entries get the attribute's label, and columns are sortable when the attribute's `sortable()` is `true`. A sorting callback isn't copied, so call `sortable()` on the column instead. [Select columns](../tables/select-column) also use the attribute's options, reading the fields in `depends_on()` from each record.

Text columns and text entries use the attribute's [enum variants](enums#displaying-enum-values) to label each value. For a list, set `.options(ShippingStatus::VARIANTS)` on the attribute.

Text, select and [ternary](../tables/ternary-filters) filters get the attribute's field name and fixed label, and select filters also get its options when they're a fixed list of string or integer values without groups, leaving out disabled options. Options callbacks and expressions aren't copied, so call `options()` on the filter instead.

A [named condition](../tables/filters) isn't one attribute, so `Filter` has no `from_attribute()`. A model column keeps its typed binding, as it does when you pass it to `new()`, and `new()` never reads an attribute, even one with the same name.

### Overriding an attribute for one component

Methods you call after `from_attribute()` replace the attribute's setting for that component only. `rules()` and rule methods such as `max_value()` add to the attribute's rules:

```rust
use filament::actions::Action;
use filament::forms::TextInput;
use filament::tables::{Table, TextColumn};

use crate::attributes::OrderAttribute;

Action::new("refund")
    .schema([
        TextInput::from_attribute(OrderAttribute::Total)
            .label("Refund amount")
            .max_value(100),
    ]);

Table::new()
    .columns([
        TextColumn::from_attribute(OrderAttribute::Total)
            .label("Amount"),
    ]);
```

### Finding the attribute a component was built from

`attribute_case()` returns the attribute that `from_attribute()` built from the variant, or `None` for a component built with `new()`. A field returns it from `base()`:

```rust
use filament::Attribute;
use filament::forms::{Field, TextInput};

use crate::attributes::OrderAttribute;

let total = TextInput::from_attribute(OrderAttribute::Total);

total.base().attribute_case().map(Attribute::name); // Some("total")
```

## Restricting access to an attribute

Use `authorize_view()` and `authorize_update()` to decide who may see and change an attribute. Each takes an `Access`, or an async callback that returns one, and allows access by default. For example, only finance staff may change an order's total, and nobody may change it after a refund:

```rust
use filament::{Attribute, Context};
use laravel::auth::Access;

use crate::attributes::Order;
use crate::models::User;

fn total() -> Attribute {
    Attribute::new(Order::total)
        .authorize_view(|context: Context| async move {
            let user = context.request().user::<User>().await?;

            Ok(Access::from(user.is_some_and(|user| user.can_view_orders)))
        })
        .authorize_update(|context: Context| async move {
            let user = context.request().user::<User>().await?;
            let order = context.subject::<Order>()?;

            Ok(
                if user.is_some_and(|user| user.can_change_totals)
                    && order.is_none_or(|order| order.status != "refunded")
                {
                    Access::allow()
                } else {
                    Access::deny("Only finance staff can change totals.")
                },
            )
        })
}
```

The callback reads the user from `context.request()`, the record with `context.subject()` and the panel with `context.panel_id()`. Filament also runs it without a record, such as for a new record, sorting a list or describing the API, so `context.subject()` returns `None` then. Outside a panel request, such as in a background job, `context.panel_id()` returns `None`.

**Only components built with `from_attribute()` apply these decisions.** A component built with `new()` ignores them. Calling `hidden(false)` or `disabled(false)` on a component doesn't lift them.

Use the model's policy to restrict operations across interfaces. The resource's [`readable()`](overview#restricting-attributes) rules restrict reads only. [API writes](api#restricting-writable-attributes) check update access without a record on create and against the current record on update.

A field the caller may not view isn't sent to the browser. A field they may not update is disabled, and a request that changes it anyway fails with the denial's message as the field's error. An entry the caller may not view isn't sent either.

A table column leaves out the value of each record the caller may not view. When the decision denies access without a record, the table leaves out the column and its sorting, and lists leave out filters built from the attribute.

A [checkbox column](../tables/checkbox-column) or [select column](../tables/select-column) also checks update access before enabling its control and again before saving. With `records()`, its view and update checks can read the row with `context.subject::<Record<String>>()`. Read-only columns check access without a record for this source.

The [resource API](api) checks the declared variant without a record before including it in reads, search, sorts, exact-match filters or OpenAPI. It also checks each record before returning the value. A denial for one record omits that value, not the record.

[Data sources](data-sources) check the view decision for each variant they return.

### Checking access yourself

Check the decision before you read or write the value somewhere else, such as in an import. `view_authorization_response()` and `update_authorization_response()` take the record, or `None` without one:

```rust
use filament::Attributes;

use crate::attributes::{Order, OrderAttribute};

async fn import_total(mut order: Order, total: i64) -> laravel::Result<()> {
    OrderAttribute::Total
        .attribute()
        .update_authorization_response(Some(&order))
        .await?
        .authorize()?;

    order.update().total(total).await?;

    Ok(())
}
```

Without a record, name the model type, as in `view_authorization_response(None::<&Order>)`.
