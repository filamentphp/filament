use std::sync::Arc;

use filament::actions::{Action, Approval, ApprovalContext, Approvals};
use filament::forms::TextInput;
use filament::infolists::TextEntry;
use filament::resources::Resource;
use filament::schemas::{Section, Timeline};
use filament::{Attribute, Attributes, Context, Page, Subject};
use laravel::numeric::Decimal;
use laravel::{Enum, OrAbort};
use serde::{Deserialize, Serialize};
use serde_json::json;

use crate::models::{Product, User};

#[derive(Clone, Copy, Serialize, Deserialize, laravel::Enum)]
enum ProductAttribute {
    Price,
    Stock,
}

impl Attributes for ProductAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Price => Attribute::new(Product::price),
            Self::Stock => Attribute::new(Product::stock).label("In stock"),
        }
    }
}

#[derive(Serialize, Deserialize)]
struct Correction {
    price: String,
    stock: i64,
}

async fn correct_product(
    user: &User,
    mut product: Product,
    input: Correction,
) -> laravel::Result<()> {
    if !user.manages_prices {
        return Err(laravel::abort(403));
    }

    product
        .update()
        .price(input.price.parse::<Decimal>()?)
        .stock(input.stock)
        .await?;
    Ok(())
}

pub fn resource_and_page() -> (Arc<Resource<Product, User>>, Page) {
    let correct = Action::new("correct")
        .label("Correct product details")
        .schema([
            TextInput::from_attribute(ProductAttribute::Price)
                .label("Price (£)")
                .required(true)
                .numeric()
                .min_value(0.01),
            TextInput::from_attribute(ProductAttribute::Stock)
                .required(true)
                .integer()
                .min_value(0),
        ])
        .handler(correct_product)
        .requires_approval(
            Approval::new()
                .applied_by_reviewer(true)
                .authorize_request_using(|user: &User, _: ApprovalContext<'_, Product>| {
                    !user.manages_prices
                })
                .authorize_view_using(|_: &User, _: ApprovalContext<'_, Product>| true)
                .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Product>| {
                    user.manages_prices
                })
                .authorize_direct_run_using(|user: &User, _: ApprovalContext<'_, Product>| {
                    user.manages_prices
                }),
        );
    let products = Arc::new(
        Resource::new(Product::query)
            .attributes(ProductAttribute::VARIANTS)
            .actions([&correct]),
    );

    let page = Page::new("products").content([Section::new(|context: Context| async move {
        Ok(context.subject::<Product>()?.or_abort(404)?.name.clone())
    })
    .key("product")
    .subject(
        Subject::of::<Product>().resolve_using(|context| async move {
            context
                .new_query::<Product>()?
                .filter(Product::name.eq("Oak desk lamp"))
                .first_or_fail()
                .await
        }),
    )
    .description("Staff can request corrections. Price managers can review requests or make corrections directly.")
    .schema((
        TextEntry::new("price")
            .prefix("£")
            .state(|context: Context| async move {
                Ok(json!(context.subject::<Product>()?.or_abort(404)?.price))
            }),
        TextEntry::new("stock")
            .label("In stock")
            .state(|context: Context| async move {
                Ok(json!(context.subject::<Product>()?.or_abort(404)?.stock))
            }),
        correct
            .for_subject(&products)
            .expect("registered correct action"),
        Timeline::new().sources([Approvals::for_record(&products)]),
    ))]);

    (products, page)
}
