---
title: Proposals
---

## Storing suggested changes

Call `proposals()` on the handle of a [shared action](overview#sharing-an-action-across-interfaces) to let people suggest new values for someone else to review and apply. Suggesting stores the changes without running the handler or changing the record.

Pass the [attribute](../resources/attributes) variants people may suggest. The action's `schema()` must hold one field for each of them and nothing else, and the handler must take the record. Call `proposals()` after `handler()`, which gives the handle the handler's types:

```rust
use std::sync::Arc;

use filament::actions::Action;
use filament::forms::TextInput;
use filament::proposals::{Operation, Proposals};
use filament::resources::Resource;
use filament::schemas::Section;
use filament::{Attribute, Attributes};
use laravel::model::model;
use serde::Deserialize;

use crate::models::User;

#[model]
struct Product {
    id: u64,
    price: i64,
    stock: i64,
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum ProductAttribute {
    Price,
    Stock,
}

impl Attributes for ProductAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Price => Attribute::new(Product::price),
            Self::Stock => Attribute::new(Product::stock),
        }
    }
}

#[derive(Deserialize)]
struct Correction {
    price: String,
    stock: String,
}

async fn correct_product(user: &User, mut product: Product, input: Correction) -> laravel::Result<()> {
    if !user.editor {
        return Err(laravel::abort(403));
    }

    product.update()
        .price(input.price.parse::<i64>()?)
        .stock(input.stock.parse::<i64>()?)
        .await?;
    Ok(())
}

let correct = Action::new("correct")
    .schema([
        TextInput::new("price")
            .required(true)
            .prefix("£"),
        TextInput::new("stock")
            .required(true),
    ])
    .handler(correct_product)
    .proposals(Proposals::new([ProductAttribute::Price, ProductAttribute::Stock])
        .authorize_using(|user: &User, operation: Operation, _: &Product| match operation {
            Operation::Suggest | Operation::View => true,
            Operation::Dismiss | Operation::Apply => user.editor,
        }));

let products = Arc::new(Resource::new(Product::query)
    .actions([&correct]));

let product_details = || -> laravel::Result<Section> {
    Ok(Section::new("Product")
        .schema([
            correct.for_subject(&products)?.suggest(),
        ]))
};
```

Enable Filament's `database` feature and use an `Authenticatable` user model whose authentication ID is its primary key as the resource's access type. Create a migration in `database/migrations` and run it with `cargo run -- migrate` on each database that holds records with proposals:

```rust
use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    filament::proposals::migrate_proposals(transaction).await
}
```

Proposals follow the record across pages in the same panel, tenant and resource. Keep the model's morph name, connection name, database name and table stable.

## Authorizing proposals

`authorize_using()` is required. Filament calls it with the user, the `Operation` and the record: `Suggest`, `View`, `Dismiss` or `Apply`. You may return a `bool` or a `laravel::auth::Access`, or pass a policy method.

Filament also checks the resource's [resource and record access](../resources/overview#authorizing-resource-access) for every operation. Suggesting doesn't require permission to run the handler. Applying runs the handler, so it still authorizes the write.

Suggesting and applying also require permission to view every attribute passed to `Proposals::new()`, as decided by `authorize_view()`. Other viewers see only the suggested values of attributes they may view.

You can't combine proposals with `requires_read_identifier()`.

## Suggesting changes

Use `suggest()` on `correct.for_subject(&products)?` to place a **Suggest changes** button in a schema whose [subject](../forms/subjects) is the record, as `product_details` does in the [first example](#storing-suggested-changes). It opens a form with the proposal attributes' fields and saved values, and stores only the values the user changed. If someone saves the record while the form is open, Filament asks the user to choose a value before it stores the suggestion, so a suggestion never reverts their save. The copy's key is the action's name followed by `Suggestion`, such as `correctSuggestion`, so the action and its copy can share a schema.

After the suggestion is stored, Filament reloads the page. Use `success_redirect_url()` on the copy to go elsewhere.

## Reviewing proposals

Add `Proposals::for_record()` to a [timeline](../schemas/timeline) whose subject is the record. Each entry shows who suggested the change, the saved value and the suggested value. When the saved value changed after the suggestion, the entry marks it.

```rust
use std::sync::Arc;

use filament::proposals::Proposals;
use filament::resources::Resource;
use filament::schemas::Timeline;
use laravel::model::model;

use crate::models::User;

#[model]
struct Product {
    id: u64,
    price: i64,
    stock: i64,
}

fn product_timeline(products: &Arc<Resource<Product, User>>) -> Timeline {
    Timeline::new()
        .sources([
            Proposals::for_record(products),
        ])
}
```

**Review and apply** opens the action's form with the suggested values. Other fields show their latest saved values. If someone saved a different value for a suggested field since the suggestion was made, Filament asks the reviewer to choose a value, as in [resolving concurrent edits](../forms/persistence#resolving-concurrent-edits).

Applying runs the handler as the reviewer, with the reviewed values, and then reloads the page. **Dismiss** asks for confirmation, then closes the suggestion without changing the record. Each suggestion can be applied or dismissed once.

[Record history](../schemas/record-history) shows an applied suggestion as a change with the source `proposal`, requested by the person who suggested it and performed by the reviewer.
