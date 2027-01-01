use std::sync::Arc;

use filament::actions::exports::{ExportColumn, Exporter};
use filament::actions::imports::{ImportColumn, ImportRecord, ImportRow, Importer};
use filament::actions::{
    Action, ActionGroupItem, Approval, ApprovalContext, Approvals, DeleteBulkAction, ExportAction,
    ExportBulkAction, ImportAction,
};
use filament::forms::TextInput;
use filament::infolists::TextEntry;
use filament::query_builder::{
    BooleanConstraint, DateConstraint, NumberConstraint, TextConstraint,
};
use filament::resources::filters::{Filter, QueryBuilder, TernaryFilter};
use filament::resources::{Record, Resource};
use filament::schemas::{Breakpoint, Grid, Section, Stat, Timeline};
use filament::tables::TextColumn;
use filament::{Attribute, Attributes, Context, FontWeight, Page, Subject};
use laravel::db::Builder;
use laravel::numeric::Decimal;
use laravel::time::civil::Date;
use laravel::validation::Rule;
use laravel::{Enum, OrAbort, lang};
use serde::{Deserialize, Serialize};
use serde_json::json;

use crate::models::{Product, User};

#[laravel::query]
struct Selection {
    product: Option<String>,
}

#[derive(Clone, Copy, Serialize, Deserialize, laravel::Enum)]
enum ProductAttribute {
    Name,
    Price,
    Stock,
    PublishedAt,
    IsFeatured,
}

impl Attributes for ProductAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Name => Attribute::new(Product::name).sortable(true),
            Self::Price => Attribute::new(Product::price),
            Self::Stock => Attribute::new(Product::stock).label("In stock"),
            Self::PublishedAt => Attribute::new(Product::published_at),
            Self::IsFeatured => Attribute::new(Product::is_featured),
        }
    }
}

struct ProductImporter;

impl Importer<Product> for ProductImporter {
    type User = User;

    fn columns(&self) -> Vec<ImportColumn> {
        vec![
            ImportColumn::new(Product::name)
                .guesses(["Product"])
                .required_mapping(true)
                .rules([Rule::required()])
                .example("Desk lamp"),
            ImportColumn::from_attribute(ProductAttribute::Price)
                .guesses(["Price (£)"])
                .required_mapping(true)
                .numeric(true)
                .numeric_decimal_places(2)
                .rules([Rule::required(), Rule::min_value(0.01)])
                .example("29.95"),
            ImportColumn::from_attribute(ProductAttribute::Stock)
                .required_mapping(true)
                .integer(true)
                .rules([Rule::required(), Rule::min_value(0)])
                .example(12),
        ]
    }

    async fn resolve_record(
        &self,
        row: &ImportRow<Product>,
    ) -> laravel::Result<ImportRecord<Product>> {
        let Some(name) = row.data["name"].as_str() else {
            return Ok(ImportRecord::Create);
        };
        Ok(row
            .query()
            .filter(Product::name.eq(name))
            .first()
            .await?
            .map_or(ImportRecord::Create, ImportRecord::Update))
    }
}

struct ProductExporter;

impl Exporter<Product> for ProductExporter {
    fn columns(&self) -> Vec<ExportColumn> {
        vec![
            ExportColumn::new(Product::name).label("Product"),
            ExportColumn::from_attribute(ProductAttribute::Price)
                .label("Price (£)")
                .format_state_using(|_, state| async move {
                    let price: Decimal = serde_json::from_value(state)?;
                    Ok(json!(format!("{price:.2}")))
                }),
            ExportColumn::from_attribute(ProductAttribute::Stock),
        ]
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
    let import =
        ImportAction::new()
            .importer(ProductImporter)
            .authorize(|context: Context| async move {
                Ok(context
                    .request()
                    .user::<User>()
                    .await?
                    .is_some_and(|user| user.manages_prices))
            });
    let export = ExportAction::new().exporter(ProductExporter);
    let selected = ExportBulkAction::new().exporter(ProductExporter);
    let products = Arc::new(
        Resource::new(Product::query)
            .attributes(ProductAttribute::VARIANTS)
            .globally_searchable(true)
            .record_title_attribute(Product::name)
            .globally_searchable_attributes([Product::name])
            .global_search_result_details([("In stock", Product::stock)])
            .global_search_result_url(|_: &User, record: &Record<u64>| {
                Some(format!("/admin/products?product={}", record.key))
            })
            .actions([&correct, &import, &export, &selected])
            .table(|table| {
                table
                    .heading("Product inventory")
                    .description("Review prices and stock levels.")
                    .columns([
                        TextColumn::new(Product::name)
                            .sortable(true)
                            .weight(FontWeight::Medium),
                        TextColumn::from_attribute(ProductAttribute::Price).money("GBP"),
                        TextColumn::from_attribute(ProductAttribute::Stock).numeric(),
                        TextColumn::new(Product::published_at)
                            .label("Publishing date")
                            .format_state_using(|_, state| async move {
                                let published: Option<Date> = serde_json::from_value(state)?;
                                Ok(json!(
                                    published.map(|date| date.strftime("%b %-d, %Y").to_string())
                                ))
                            }),
                        TextColumn::new(Product::is_featured)
                            .label("Featured")
                            .format_state_using(|_, state| async move {
                                let featured: Option<bool> = serde_json::from_value(state)?;
                                Ok(json!(match featured {
                                    Some(true) => Some("Yes"),
                                    Some(false) => Some("No"),
                                    None => None,
                                }))
                            }),
                    ])
                    .filters((
                        Filter::new("available").label("In stock").query(
                            |_, query: Builder<Product>, _| query.filter(Product::stock.gt(0)),
                        ),
                        TernaryFilter::new(Product::is_featured)
                            .label(|_: Context| async { Ok(lang::get!("Featured")) }),
                        TernaryFilter::new("published")
                            .attribute(Product::published_at)
                            .nullable()
                            .label(|_: Context| async { Ok(lang::get!("Published")) }),
                        QueryBuilder::new().constraints([
                            TextConstraint::new(Product::name),
                            NumberConstraint::from_attribute(ProductAttribute::Price),
                            NumberConstraint::from_attribute(ProductAttribute::Stock).integer(true),
                            DateConstraint::new(Product::published_at)
                                .label("Publishing date")
                                .nullable(true),
                            BooleanConstraint::new(Product::is_featured)
                                .label("Featured")
                                .nullable(true),
                        ]),
                    ))
            }),
    );

    let table = products
        .get_table()
        .header_actions([
            products.action("import").expect("registered import action"),
            products.action("export").expect("registered export action"),
        ])
        .toolbar_actions([
            products
                .action("exportSelected")
                .expect("registered selected export action")
                .into(),
            ActionGroupItem::from(
                DeleteBulkAction::<Product, User>::new()
                    .authorize_individual_records(|_: &User, product: &Product| product.stock == 0),
            ),
        ]);
    let stats = Grid::new().columns([(Breakpoint::Md, 3)]).schema([
        Stat::new("Total products", |context: Context| async move {
            context.page_table_query::<Product>().await?.count().await
        }),
        Stat::new("Units in stock", |context: Context| async move {
            let stock = context
                .page_table_query::<Product>()
                .await?
                .sum::<i64>(Product::stock)
                .await?;
            Ok(stock.unwrap_or_default())
        }),
        Stat::new("Average price", |context: Context| async move {
            context
                .page_table_query::<Product>()
                .await?
                .avg(Product::price)
                .await
        })
        .money("GBP"),
    ]);
    let page = Page::new("products").content((stats, table, Section::new(|context: Context| async move {
        Ok(context.subject::<Product>()?.or_abort(404)?.name.clone())
    })
    .key("product")
    .subject(
        Subject::of::<Product>().resolve_using(|context| async move {
            let products = context.new_query::<Product>()?;
            match context.request().query::<Selection>().await?.product {
                Some(id) => products.find_or_fail(id.parse::<u64>().ok().or_abort(404)?).await,
                None => products.filter(Product::name.eq("Oak desk lamp")).first_or_fail().await,
            }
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
    ))));

    (products, page)
}
