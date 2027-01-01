---
title: Ternary filters
---

## Introduction

Ternary filters let users choose between true, false and all records. To filter a boolean attribute named `is_featured`, use `TernaryFilter`:

```rust
use filament::resources::filters::TernaryFilter;
use filament::tables::Table;

Table::new()
    .filters([TernaryFilter::new("is_featured")])
```

True matches records where the attribute is `true`, and false matches records where it is `false`. Records with a `NULL` value match neither. Choosing all removes the filter.

## Using a ternary filter with a nullable attribute

To filter by whether a nullable attribute is filled, use `nullable()`. For example, unverified users have a `NULL` `email_verified_at` timestamp:

```rust
use filament::resources::filters::TernaryFilter;
use filament::tables::Table;

Table::new()
    .filters([TernaryFilter::new("email_verified_at")
        .nullable()])
```

True matches filled values, including `false`, and false matches `NULL` values. Use `boolean()` to compare stored booleans again.

## Customizing the attribute used by a ternary filter

The filter uses the attribute with the same name as the filter. To use another attribute, call `attribute()` with its name or model column:

```rust
use filament::resources::filters::TernaryFilter;
use filament::tables::Table;

use crate::models::User;

Table::new()
    .filters([TernaryFilter::new("verified")
        .nullable()
        .attribute(User::email_verified_at)])
```

## Customizing the ternary filter option labels

Use `true_label()` and `false_label()` to change the true and false options, and `placeholder()` to change the option that shows all records. The filter indicator uses the filter's label and the chosen option's label:

```rust
use filament::resources::filters::TernaryFilter;
use filament::tables::Table;

Table::new()
    .filters([TernaryFilter::new("email_verified_at")
        .label("Email verification")
        .nullable()
        .placeholder("All users")
        .true_label("Verified users")
        .false_label("Not verified users")])
```

<DynamicSetting language="rust" methods="label() placeholder() true_label() false_label()" expressions="none" />

## Customizing how a ternary filter modifies the query

Use `queries()` to pass a query callback for each choice, true first. Filament groups each callback's conditions so that an OR condition stays inside the filter. The `blank_query()` callback runs when no choice is selected. It runs only with `queries()`:

```rust
use filament::resources::filters::TernaryFilter;
use laravel::db::Builder;

use crate::models::User;

fn email_verification() -> TernaryFilter<User> {
    TernaryFilter::new("email_verified_at")
        .label("Email verification")
        .placeholder("All users")
        .true_label("Verified users")
        .false_label("Not verified users")
        .queries(
            |_, query: Builder<User>| query.filter(User::email_verified_at.is_not_null()),
            |_, query: Builder<User>| query.filter(User::email_verified_at.is_null()),
        )
        .blank_query(|_, query: Builder<User>| query)
}
```

Each callback receives the caller and the scoped builder.

Custom queries make a named condition that doesn't depend on a readable attribute, so only register the filter for callers who may filter by it. Calling `nullable()` or `boolean()` afterwards replaces the custom queries.

## Modifying the base query of a ternary filter

Use `base_query()` to modify the builder before the filters' grouped conditions. For example, join the `organizations` table so that the custom queries can filter by it:

```rust
use filament::resources::filters::TernaryFilter;
use laravel::db::{self, Builder};

use crate::models::{Project, User};

fn active_organization() -> TernaryFilter<User> {
    TernaryFilter::new("active_organization")
        .label("Active organization")
        .base_query(|_, query: Builder<Project>| query.join(
            "organizations",
            db::col("organizations.id").eq(db::col("projects.organization_id")),
        ))
        .queries(
            |_, query: Builder<Project>| query.filter(db::col("organizations.is_active").eq(true)),
            |_, query: Builder<Project>| query.filter(db::col("organizations.is_active").eq(false)),
        )
}
```

The base query runs with the filter's condition: when users choose true or false, or when they choose all and the filter has a `blank_query()`. It receives the caller and the scoped builder.

The resource, list and tenant restrictions still apply. Never rely on an optional filter to restrict access to records.

## Building a ternary filter from an attribute

Use `from_attribute()` to build the filter from a [resource attribute](../resources/attributes). The filter takes the attribute's name and fixed label, and lists leave it out for callers who may not view the attribute:

```rust
use filament::resources::filters::TernaryFilter;
use filament::tables::Table;

use crate::models::UserAttribute;

Table::new()
    .filters([TernaryFilter::from_attribute(UserAttribute::EmailVerifiedAt)
        .nullable()])
```

## Applying a ternary filter by default

Use `default(true)` to select true when the table first loads, or `default(false)` to select false. Use `without_default()` to remove a previously configured default:

```rust
use filament::resources::filters::TernaryFilter;
use filament::tables::Table;

Table::new()
    .filters([TernaryFilter::new("is_featured")
        .default(true)])
```

You may also pass a closure to `default()`. It receives the caller by reference and returns `Some(true)`, `Some(false)` or `None` to leave the filter unselected.

## Using a ternary filter with your own records or the API

When you [supply your own records](overview#supplying-your-own-records), `options.filters` contains `true` or `false` for a chosen ternary filter, and leaves it out when users choose all. With `nullable()`, `true` means the attribute is filled.

Declare the filter on the [resource list](../resources/overview#filtering-and-sorting-a-list) to share it with the [resource API](../resources/api#filtering-records). Call `.filter("is_featured", true)` after `paginate()` or use `?filter[is_featured]=true` on the API. The API also accepts `1` and `0`, and rejects any other value.
