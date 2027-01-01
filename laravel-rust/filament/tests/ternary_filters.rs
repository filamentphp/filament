//! Ternary filters choose between true, false and all records.

use crate::common;

use std::sync::{Arc, Mutex};

use filament::resources::filters::TernaryFilter;
use filament::resources::{
    Api, Attribute as ResourceAttribute, DataSource, Record, RecordList, Resource,
};
use filament::tables::{Table, TextColumn};
use filament::testing::{acting_as, page};
use filament::{Attribute, Attributes, Context, Page, Panel};
use laravel::Application;
use laravel::Enum;
use laravel::auth::{Access, Authenticatable, RememberToken};
use laravel::db::{self, Builder, values};
use laravel::hash::PasswordHash;
use laravel::model::{Users, model};
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

db::migrations!(fn migrations = "tests/fixtures/ternary_filters");

#[model]
struct Product {
    id: u64,
    category_id: u64,
    is_featured: Option<bool>,
    verified_at: Option<Timestamp>,
}

#[model]
#[derive(Default, Authenticatable)]
struct User {
    id: i64,
    email: String,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum ProductAttribute {
    IsFeatured,
    VerifiedAt,
}

impl Attributes for ProductAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::IsFeatured => Attribute::new(Product::is_featured)
                .label("Featured")
                .authorize_view(|context: Context| async move {
                    Ok(if context.request().header("Private").is_some() {
                        Access::deny("Private")
                    } else {
                        Access::allow()
                    })
                }),
            Self::VerifiedAt => Attribute::new(Product::verified_at),
        }
    }
}

fn app(panel: Panel, source: Option<DataSource>) -> Application {
    common::configure([panel])
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_routing(move |routing, _| {
            if let Some(source) = source {
                routing.web(|route| source.register(route));
            }
        })
        .with_migrations(migrations())
        .create()
}

async fn seed() -> laravel::Result<()> {
    for (id, is_featured) in [(1, true), (2, false)] {
        db::table("categories")
            .insert(values! { id: id, is_featured: is_featured })
            .await?;
    }
    let now = Timestamp::now();
    for (id, category_id, is_featured, verified_at) in [
        (1, 2, Some(true), Some(now)),
        (2, 1, Some(false), None),
        (3, 1, None, Some(now)),
    ] {
        db::table("products")
            .insert(values! {
                id: id,
                category_id: category_id,
                is_featured: is_featured,
                verified_at: verified_at,
            })
            .await?;
    }
    Ok(())
}

fn member() -> User {
    User {
        id: 1,
        ..User::default()
    }
}

fn options(props: &Value) -> Vec<(&str, &str)> {
    props["options"]
        .as_array()
        .into_iter()
        .flatten()
        .map(|option| {
            (
                option["value"].as_str().unwrap_or_default(),
                option["label"].as_str().unwrap_or_default(),
            )
        })
        .collect()
}

#[laravel::test]
async fn ternary_filters_match_stored_booleans_and_filled_values_on_a_joined_query() {
    // Both tables have `is_featured`; the filters match the product's own column.
    let query = Product::query().join(
        "categories",
        db::col("categories.id").eq(db::col("products.category_id")),
    );
    let table = Table::new()
        .query(query)
        .columns([
            TextColumn::new(Product::id),
            TextColumn::new(Product::is_featured),
            TextColumn::new(Product::verified_at),
        ])
        .filters([
            TernaryFilter::new(Product::is_featured),
            TernaryFilter::new("verified")
                .attribute(Product::verified_at)
                .nullable()
                .label("Email verification")
                .placeholder("All users")
                .true_label("Verified users")
                .false_label("Not verified users"),
        ]);
    let app = app(
        Panel::new("admin").pages([Page::new("products").content([table])]),
        None,
    );
    app.scope(seed).await.expect("seed products");
    let member = member();
    let client = acting_as(&app, &member);

    let page = page(&client, "/admin/products")
        .await
        .assert_table_filter_exists_using("is_featured", |props| {
            props["label"] == "Is featured"
                && props["placeholder"] == "All"
                && options(props) == [("1", "Yes"), ("0", "No")]
        })
        .assert_table_filter_exists_using("verified", |props| {
            props["label"] == "Email verification"
                && props["placeholder"] == "All users"
                && options(props) == [("1", "Verified users"), ("0", "Not verified users")]
        })
        .assert_count_table_records(3);

    // A null value matches neither choice of a boolean filter.
    let page = page
        .filter_table("is_featured", "1")
        .await
        .assert_can_see_table_records([1])
        .assert_count_table_records(1);
    assert_eq!(
        page.response.json()["result"]["appliedFilters"]["is_featured"],
        "1"
    );
    let page = page
        .filter_table("is_featured", "0")
        .await
        .assert_can_see_table_records([2])
        .assert_count_table_records(1)
        .reset_table_filters()
        .await
        .assert_count_table_records(3);

    // A nullable filter treats a stored `false` as filled.
    let page = page
        .remove_table_filters()
        .await
        .filter_table("verified", "1")
        .await
        .assert_can_see_table_records([1, 3])
        .assert_count_table_records(2)
        .filter_table("verified", "0")
        .await
        .assert_can_see_table_records([2])
        .assert_count_table_records(1)
        .filter_table("verified", true)
        .await
        .assert_count_table_records(2);
    assert_eq!(
        page.response.json()["result"]["appliedFilters"]["verified"],
        "1"
    );

    app.post("/admin/products")
        .acting_as(&member)
        .json(common::call(
            "table",
            "getRecords",
            json!({"filters": {"is_featured": "maybe"}}),
            json!({}),
        ))
        .await
        .assert_invalid(&["arguments.filters.is_featured"]);
}

#[laravel::test]
async fn a_default_choice_applies_on_the_first_load_and_after_resetting() {
    for default in [Some(true), Some(false), None] {
        let table = Table::new()
            .query(Product::query())
            .columns([
                TextColumn::new(Product::id),
                TextColumn::new(Product::is_featured),
            ])
            .filters(
                [TernaryFilter::new(Product::is_featured).default(move |_: &Context| default)],
            );
        let app = app(
            Panel::new("admin").pages([Page::new("products").content([table])]),
            None,
        );
        app.scope(seed).await.expect("seed products");
        let member = member();
        let client = acting_as(&app, &member);

        let Some(default) = default else {
            // A callback can decline to choose.
            page(&client, "/admin/products")
                .await
                .assert_count_table_records(3);
            continue;
        };
        page(&client, "/admin/products")
            .await
            .assert_can_see_table_records([if default { 1 } else { 2 }])
            .assert_count_table_records(1)
            .reset_table_filters()
            .await
            .assert_count_table_records(1)
            .remove_table_filter("is_featured")
            .await
            .assert_count_table_records(3);
    }

    let table = Table::new()
        .query(Product::query())
        .columns([
            TextColumn::new(Product::id),
            TextColumn::new(Product::is_featured),
        ])
        .filters([TernaryFilter::new(Product::is_featured)
            .default(true)
            .without_default()]);
    let app = app(
        Panel::new("admin").pages([Page::new("products").content([table])]),
        None,
    );
    app.scope(seed).await.expect("seed products");
    let member = member();
    page(&acting_as(&app, &member), "/admin/products")
        .await
        .assert_count_table_records(3);
}

#[laravel::test]
async fn a_base_query_joins_a_table_for_the_chosen_and_blank_queries() {
    let table = Table::new()
        .query(Product::query())
        .columns([TextColumn::new(Product::id)])
        .filters([TernaryFilter::new("category")
            .base_query(|_, query: Builder<Product>| {
                query.join(
                    "categories",
                    db::col("categories.id").eq(db::col("products.category_id")),
                )
            })
            .queries(
                |_, query: Builder<Product>| {
                    query.filter(db::col("categories.is_featured").eq(true))
                },
                |_, query: Builder<Product>| {
                    query.filter(db::col("categories.is_featured").eq(false))
                },
            )
            // Reading the joined table fails unless the base query also runs for the blank choice.
            .blank_query(|_, query: Builder<Product>| {
                query.filter(db::col("categories.is_featured").eq(false))
            })]);
    let app = app(
        Panel::new("admin").pages([Page::new("products").content([table])]),
        None,
    );
    app.scope(seed).await.expect("seed products");
    let member = member();
    let client = acting_as(&app, &member);

    page(&client, "/admin/products")
        .await
        .assert_can_see_table_records([1])
        .assert_count_table_records(1)
        .filter_table("category", "1")
        .await
        .assert_can_see_table_records([2, 3])
        .assert_count_table_records(2)
        .filter_table("category", "0")
        .await
        .assert_can_see_table_records([1])
        .assert_count_table_records(1);
}

#[laravel::test]
async fn custom_queries_run_the_chosen_query_as_a_named_filter_including_the_blank_choice() {
    let products = Resource::<_, User>::new(Product::query)
        .slug("products")
        .attributes([ResourceAttribute::new(Product::id)])
        .table(|table| table.columns([TextColumn::new(Product::id)]))
        .list(
            RecordList::new().filters([TernaryFilter::new("verified")
                .queries(
                    |_, query: Builder<Product>| {
                        query.filter(
                            Product::verified_at.is_not_null() & Product::is_featured.eq(true),
                        )
                    },
                    |_, query: Builder<Product>| {
                        query
                            .filter(Product::verified_at.is_null() | Product::is_featured.eq(false))
                    },
                )
                .blank_query(|_, query: Builder<Product>| query.filter(Product::id.ne(3)))]),
        )
        .api(Api::new());
    let table = products.get_table();
    let app = app(
        Panel::new("staff")
            .resources([products])
            .pages([Page::new("overview").content([table])]),
        None,
    );
    app.scope(seed).await.expect("seed products");
    let member = member();
    let get = async |query: &str| {
        app.get(format!("/api/staff/products{query}"))
            .acting_as(&member)
            .await
            .assert_ok()
            .json()
    };

    // The filter isn't one attribute, so it's available without a readable `verified` attribute.
    assert_eq!(get("?filter[verified]=true").await["meta"]["total"], 1);
    let unverified = get("?filter[verified]=0").await;
    assert_eq!(unverified["meta"]["total"], 1);
    assert_eq!(unverified["data"][0]["id"], "2");
    assert_eq!(get("").await["meta"]["total"], 2);
    page(&acting_as(&app, &member), "/staff/overview")
        .await
        .assert_can_see_table_records([1, 2])
        .assert_count_table_records(2);
}

#[laravel::test]
async fn an_attribute_filter_shares_the_api_and_the_callers_view_access() {
    for custom in [false, true] {
        let mut filter = TernaryFilter::from_attribute(ProductAttribute::IsFeatured);
        if custom {
            // Custom queries still check the attribute's view access.
            filter = filter.queries(
                |_, query: Builder<Product>| query.filter(Product::is_featured.eq(true)),
                |_, query: Builder<Product>| query.filter(Product::is_featured.eq(false)),
            );
        }
        let products = Resource::<_, User>::new(Product::query)
            .slug("products")
            .attributes([
                ResourceAttribute::new(Product::id),
                ResourceAttribute::from_attribute(ProductAttribute::IsFeatured),
            ])
            .table(|table| {
                table.columns([
                    TextColumn::new(Product::id),
                    TextColumn::new(Product::is_featured),
                ])
            })
            .list(RecordList::new().filters([filter]))
            .api(Api::new());
        let table = products.get_table();
        let app = app(
            Panel::new("staff")
                .open_api(true)
                .resources([products])
                .pages([Page::new("overview").content([table])]),
            None,
        );
        app.scope(seed).await.expect("seed products");
        let member = member();
        let get = |query: &str| {
            app.get(format!("/api/staff/products{query}"))
                .acting_as(&member)
        };

        get("?filter[is_featured]=true")
            .await
            .assert_ok()
            .assert_json_path("meta.total", 1);
        get("?filter[is_featured]=false")
            .await
            .assert_ok()
            .assert_json_path("meta.total", 1);
        get("?filter[is_featured]=maybe").await.assert_status(400);
        get("?filter[is_featured]=true")
            .header("Private", "1")
            .await
            .assert_status(400);
        let document = app
            .get("/api/staff/openapi.json")
            .acting_as(&member)
            .await
            .assert_ok()
            .json();
        let parameter = document["paths"]["/api/staff/products"]["get"]["parameters"]
            .as_array()
            .expect("parameters")
            .iter()
            .find(|parameter| parameter["name"] == "filter[is_featured]")
            .expect("ternary filter parameter");
        assert_eq!(parameter["schema"], json!({"type": "boolean"}));
        page(&acting_as(&app, &member), "/staff/overview")
            .await
            .assert_table_filter_exists_using("is_featured", |props| props["label"] == "Featured");
    }
}

#[laravel::test]
async fn a_data_source_receives_the_chosen_boolean() {
    let received = Arc::new(Mutex::new(Vec::<Map<String, Value>>::new()));
    let receiving = Arc::clone(&received);
    let source = DataSource::new("products")
        .attributes(ProductAttribute::VARIANTS)
        .list(RecordList::new().filters([TernaryFilter::new("verified_at").nullable()]))
        .records(move |_, options| {
            receiving
                .lock()
                .expect("lock")
                .push(options.list.filters.clone());
            async { Ok(Vec::<Record<String>>::new()) }
        });
    let app = app(Panel::new("admin"), Some(source));
    let member = member();
    let read = async |filters: Value| {
        app.post("/_data/products")
            .acting_as(&member)
            .json(json!({"filters": filters}))
            .await
    };

    read(json!({"verified_at": "0"})).await.assert_ok();
    read(json!({"verified_at": "maybe"}))
        .await
        .assert_status(422);
    assert_eq!(
        *received.lock().expect("lock"),
        [Map::from_iter([("verified_at".to_owned(), json!(false))])]
    );
}

#[laravel::test]
async fn a_list_narrows_the_resource_lists_ternary_filter_only_with_the_same_mode() {
    for nullable in [true, false] {
        let narrowed = TernaryFilter::new("verified").attribute(Product::verified_at);
        let products = Resource::<_, User>::new(Product::query)
            .slug("products")
            .attributes([
                ResourceAttribute::new(Product::id),
                ResourceAttribute::new(Product::verified_at),
            ])
            .list(
                RecordList::new().filters([TernaryFilter::new("verified")
                    .attribute(Product::verified_at)
                    .nullable()]),
            )
            .api(
                Api::new().default_list(RecordList::new().filters([if nullable {
                    narrowed.nullable()
                } else {
                    narrowed
                }])),
            );
        let app = app(Panel::new("staff").resources([products]), None);
        app.scope(seed).await.expect("seed products");

        let response = app
            .get("/api/staff/products?filter[verified]=0")
            .acting_as(&member())
            .await;

        if nullable {
            response
                .assert_ok()
                .assert_json_path("meta.total", 1)
                .assert_json_path("data.0.id", "2");
        } else {
            response.assert_status(400);
        }
    }
}
