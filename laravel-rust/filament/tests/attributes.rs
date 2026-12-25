//! Record metadata, independent of resource selection and form persistence.

mod common;

use std::any::TypeId;

use filament::forms::{Field, Form, Select, SelectOption, TextInput, Textarea};
use filament::infolists::TextEntry;
use filament::props::Prop;
use filament::resources::filters::{SelectFilter, TextFilter};
use filament::schemas::Component;
use filament::tables::{Table, TextColumn};
use filament::{Attribute, Attributes, Context, HasLabel, Page, Panel};
#[cfg(feature = "database")]
use filament::{Subject, persistence::ModelPersistence};
use laravel::auth::Access;
use laravel::model::model;
use laravel::str::Uuid;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::validation::Rule;
use laravel::{Application, Enum};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use common::{PAGE, Submission, Submitted};

#[derive(Clone, Copy, Debug, PartialEq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
enum Status {
    Pending,
    Paid,
}

impl HasLabel for Status {
    fn label(&self) -> String {
        match self {
            Self::Pending => "Awaiting payment",
            Self::Paid => "Paid",
        }
        .to_owned()
    }
}

#[model]
#[derive(Default)]
struct Order {
    id: Uuid,
    #[column("total_cents")]
    total: i64,
    status: Option<Status>,
    country: String,
    paid_at: Option<Timestamp>,
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum OrderAttribute {
    Total,
    Status,
    Country,
}

impl Attributes for OrderAttribute {
    fn attribute(self) -> Attribute {
        #[cfg(feature = "database")]
        let attribute = match self {
            Self::Total => Attribute::new(Order::total),
            Self::Status => Attribute::new(Order::status).depends_on([Order::country]),
            Self::Country => Attribute::new(Order::country),
        };
        #[cfg(not(feature = "database"))]
        let attribute = match self {
            Self::Total => Attribute::field("total", |order: &Order| &order.total),
            Self::Status => {
                Attribute::field("status", |order: &Order| &order.status).depends_on(["country"])
            }
            Self::Country => Attribute::field("country", |order: &Order| &order.country),
        };
        match self {
            Self::Total => attribute
                .label("Order total")
                .rules([Rule::required()])
                .rules([Rule::min_value(0)])
                .sortable(true)
                .description("Amount in cents"),
            Self::Status => attribute.searchable(true),
            Self::Country => attribute,
        }
    }
}

#[test]
fn variants_describe_the_order_in_declaration_order() {
    let mut actual = Vec::new();
    for variant in OrderAttribute::VARIANTS {
        let attribute = variant.attribute();
        let rule_count: usize = attribute
            .rules
            .iter()
            .map(|(group, condition)| {
                assert_eq!(condition.value(), Some(&true));
                group.value().unwrap().len()
            })
            .sum();
        let options: Vec<_> = attribute
            .option_list()
            .into_iter()
            .flat_map(|options| options.value().unwrap())
            .map(SelectOption::value)
            .collect();
        actual.push(json!({
            "name": attribute.name(),
            "label": attribute.label.as_ref().and_then(Prop::value),
            "ruleCount": rule_count,
            "sortable": attribute.sortable.value(),
            "searchable": attribute.searchable.value(),
            "dependencies": attribute.dependencies,
            "description": attribute.description.as_ref().and_then(Prop::value),
            "nullable": attribute.is_nullable(),
            "options": options,
        }));
    }
    let expected: Vec<Value> =
        serde_json::from_str(include_str!("../../../conformance/attributes.json")).unwrap();
    assert_eq!(actual, expected);
    assert_eq!(
        OrderAttribute::Total.attribute().value_type(),
        Some(TypeId::of::<i64>())
    );
}

#[cfg(feature = "database")]
#[test]
fn dependencies_accept_mixed_columns_and_names_and_can_be_cleared() {
    let attribute =
        OrderAttribute::Status
            .attribute()
            .depends_on((Order::country, Order::total, "another"));
    assert_eq!(attribute.dependencies, ["country", "total", "another"]);
    assert_eq!(attribute.depends_on([]).dependencies, Vec::<String>::new());
}

#[cfg(feature = "database")]
#[test]
fn native_identifier_and_timestamp_columns_retain_their_types() {
    let id = Attribute::new(Order::id);
    assert_eq!(id.value_type(), Some(TypeId::of::<Uuid>()));
    assert_eq!(id.is_nullable(), Some(false));
    let paid_at = Attribute::new(Order::paid_at);
    assert_eq!(paid_at.value_type(), Some(TypeId::of::<Timestamp>()));
    assert_eq!(paid_at.is_nullable(), Some(true));
}

#[cfg(feature = "database")]
#[laravel::test]
async fn a_renamed_column_keeps_its_persistence_binding_under_the_rust_field_name() {
    assert_eq!(Order::total.name(), "total_cents");
    let app = common::form_app(
        Form::new("settings")
            .subject(Subject::of::<Order>().resolve_using(|_| async {
                Ok(Order {
                    total: 1250,
                    ..Order::default()
                })
            }))
            .persistence(ModelPersistence::<Order>::new().authorize_using(|_, _| async { Ok(()) }))
            .schema([TextInput::from_attribute(OrderAttribute::Total).numeric()]),
    );
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.props.state", json!({"total": 1250}));
}

#[test]
fn settings_infer_labeled_choices_unless_overridden() {
    struct Settings {
        status: Option<Status>,
    }
    let attribute = Attribute::field("status", |settings: &Settings| &settings.status)
        .options([("paid", "Completed")])
        .options(Vec::<SelectOption>::new());
    assert_eq!(
        attribute.option_list().unwrap().value().unwrap().as_slice(),
        []
    );
    let attribute = attribute.without_options();
    assert_eq!(attribute.value_type(), Some(TypeId::of::<Status>()));
    assert_eq!(attribute.is_nullable(), Some(true));
    assert_eq!(
        attribute.option_list().unwrap().value().unwrap()[0].label(),
        "Awaiting payment"
    );
    let unknown = Attribute::new("status");
    assert!(unknown.is_nullable().is_none());
    assert!(unknown.value_type().is_none());
    assert!(unknown.option_list().is_none());
}

#[test]
fn a_custom_type_can_supply_just_its_identity() {
    #[derive(Clone, Serialize, Deserialize, Enum)]
    enum Priority {
        Low,
        High,
    }
    impl filament::AttributeType for Priority {}
    struct Settings {
        priority: Option<Priority>,
    }
    let attribute = Attribute::field("priority", |settings: &Settings| &settings.priority);
    assert_eq!(attribute.value_type(), Some(TypeId::of::<Priority>()));
    assert_eq!(attribute.is_nullable(), Some(true));
    assert!(attribute.option_list().is_none());
}

#[laravel::test]
async fn callbacks_are_lazy_and_authorization_distinguishes_denials_from_errors() {
    let app = common::form_app(
        Form::new("settings").fill_using(|context: Context| async move {
            let attribute = OrderAttribute::Status
                .attribute()
                .label(|context: Context| async move { Ok(context.request().path().to_owned()) })
                .options(|_| async { panic!("options evaluated eagerly") })
                .authorize_view(Access::deny_as_not_found())
                .authorize_update(|context: Context| async move {
                    Ok(Access::deny(context.request().path()))
                })
                .rules_when(|_| async { panic!("inactive rules ran") }, false)
                .rules_when(
                    |_| async { Ok(vec![Rule::required()]) },
                    |context: Context| async move { Ok(context.request().path() == PAGE) },
                )
                .sortable(|_| async { Ok(true) })
                .searchable(false);
            assert_eq!(
                attribute.label.as_ref().unwrap().resolve(&context).await?,
                PAGE
            );
            assert!(attribute.option_list().unwrap().value().is_none());
            assert_eq!(attribute.resolve_rules(&context).await?.len(), 1);
            assert!(attribute.sortable.resolve(&context).await?);
            assert!(!attribute.searchable.resolve(&context).await?);
            assert_eq!(
                attribute.view_authorization_response(&context).await?,
                Access::deny_as_not_found()
            );
            assert_eq!(
                attribute.update_authorization_response(&context).await?,
                Access::deny(PAGE)
            );
            let attribute = attribute
                .authorize_view(Access::allow())
                .authorize_update(|_| async { Err(laravel::Error::msg("unavailable")) });
            assert!(
                attribute
                    .view_authorization_response(&context)
                    .await?
                    .allowed()
            );
            assert!(
                attribute
                    .update_authorization_response(&context)
                    .await
                    .is_err()
            );
            Ok(json!({}))
        }),
    );
    app.get(PAGE).await.assert_ok();
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum InvoiceAttribute {
    Total,
    Status,
    Notes,
    Country,
}

impl Attributes for InvoiceAttribute {
    fn attribute(self) -> Attribute {
        match self {
            // Laravel Rust has no `numeric` or `integer` rule. `decimal_between()` also accepts
            // only numbers, and `decimal(0)` accepts only whole numbers.
            Self::Total => Attribute::new("total")
                .label("Invoice total")
                .rules([Rule::decimal_between(0, 2)])
                .rules([Rule::min_value(0)])
                .rules_when([Rule::max_value(1000)], |_: Context| async { Ok(true) })
                .rules_when([Rule::decimal(0)], false)
                .sortable(true),
            Self::Status => Attribute::new("status")
                .label("Payment status")
                .options([("pending", "Pending"), ("paid", "Paid")]),
            Self::Notes => Attribute::new("notes")
                .label("Payment notes")
                .rules([Rule::min_length(3)]),
            Self::Country => Attribute::new("country"),
        }
    }
}

/// The section of `conformance/attribute-components.json` that lists components of one kind.
fn expected(kind: &str) -> Value {
    let expected: Value = serde_json::from_str(include_str!(
        "../../../conformance/attribute-components.json"
    ))
    .unwrap();
    expected[kind].clone()
}

fn case(attribute: Option<&Attribute>) -> Value {
    json!(attribute.map(Attribute::name))
}

/// An app with one page, `/admin/invoices`, holding `content`.
fn invoices(content: Vec<Component>) -> Application {
    common::app([Panel::new("admin").pages([Page::new("invoices").content(content)])])
}

async fn rendered(app: &Application) -> Value {
    app.get("/admin/invoices")
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]["schema"]
        .clone()
}

/// The result of loading the records of the table `table` on `/admin/invoices`.
async fn records(app: &Application, table: &str) -> Value {
    app.post("/admin/invoices")
        .json(common::call(table, "getRecords", json!({}), json!({})))
        .await
        .assert_ok()
        .json()["result"]
        .clone()
}

fn table(key: &str) -> Table {
    Table::new()
        .key(key)
        .records(|_, _| async { Ok(Vec::new()) })
}

#[laravel::test]
async fn fields_built_from_an_attribute_take_its_label_rules_and_options_unless_overridden() {
    let expected = expected("fields");
    let fields: [(&str, Value, Component); 5] = [
        {
            let field = TextInput::from_attribute(InvoiceAttribute::Total);
            ("create", case(field.base().attribute_case()), field.into())
        },
        {
            let field = TextInput::from_attribute(InvoiceAttribute::Total)
                .label("Refund amount")
                .rules([Rule::max_value(100)]);
            ("refund", case(field.base().attribute_case()), field.into())
        },
        {
            let field = TextInput::new("total");
            ("plain", case(field.base().attribute_case()), field.into())
        },
        {
            let field = Select::from_attribute(InvoiceAttribute::Status);
            ("status", case(field.base().attribute_case()), field.into())
        },
        {
            let field = Textarea::from_attribute(InvoiceAttribute::Notes).max_length(12);
            ("notes", case(field.base().attribute_case()), field.into())
        },
    ];
    let mut cases = Vec::new();
    let mut forms = Vec::new();
    for (form, case, field) in fields {
        cases.push((form, case));
        forms.push(
            Form::new(form)
                .schema([field])
                .submit_using(|_, _: Value| async { Ok(()) })
                .into(),
        );
    }
    let app = invoices(forms);
    let page = rendered(&app).await;

    let mut actual = Vec::new();
    for (index, (form, case)) in cases.into_iter().enumerate() {
        let field = &page[index]["schema"][0];
        let name = field["props"]["name"].as_str().unwrap();
        let (mut valid, mut invalid) = (Vec::new(), Vec::new());
        for value in [&expected[index]["valid"], &expected[index]["invalid"]]
            .into_iter()
            .flat_map(|values| values.as_array().unwrap())
        {
            let errors = app
                .post("/admin/invoices")
                .json(common::submit_to(form, json!({ name: value })))
                .await
                .assert_ok()
                .json()["errors"]
                .clone();
            if errors.is_null() {
                valid.push(value.clone());
            } else {
                invalid.push(value.clone());
            }
        }
        actual.push(json!({
            "form": form,
            "description": expected[index]["description"],
            "case": case,
            "label": field["props"]["label"],
            "valid": valid,
            "invalid": invalid,
        }));
    }
    assert_eq!(Value::Array(actual), expected);
}

#[laravel::test]
async fn columns_built_from_an_attribute_take_its_label_and_fixed_sortability() {
    let expected = expected("columns");
    let columns = [
        TextColumn::from_attribute(InvoiceAttribute::Total),
        TextColumn::from_attribute(InvoiceAttribute::Total).label("Amount"),
        TextColumn::new("total"),
    ];
    let cases: Vec<Value> = columns
        .iter()
        .map(|column| case(column.attribute_case()))
        .collect();
    // Each column has its own table, since a table sorts by a field name.
    let app = invoices(
        columns
            .into_iter()
            .enumerate()
            .map(|(index, column)| table(&format!("column{index}")).columns([column]).into())
            .collect(),
    );

    let mut actual = Vec::new();
    for (index, case) in cases.into_iter().enumerate() {
        let column = &records(&app, &format!("column{index}")).await["columns"][0];
        actual.push(json!({
            "description": expected[index]["description"],
            "case": case,
            "label": column["label"],
            "sortable": column["sortable"],
        }));
    }
    assert_eq!(Value::Array(actual), expected);
}

#[laravel::test]
async fn entries_built_from_an_attribute_take_its_label() {
    let expected = expected("entries");
    let entry = TextEntry::from_attribute(InvoiceAttribute::Status);
    let case = case(entry.attribute_case());
    let page = rendered(&invoices(vec![entry.into()])).await;

    assert_eq!(
        json!([{
            "description": expected[0]["description"],
            "case": case,
            "label": page[0]["props"]["label"],
        }]),
        expected
    );
}

#[laravel::test]
async fn filters_built_from_an_attribute_keep_it_and_take_its_fixed_options() {
    let expected = expected("filters");
    let select_filter = SelectFilter::from_attribute(InvoiceAttribute::Status);
    let text_filter = TextFilter::from_attribute(InvoiceAttribute::Country);
    // Inherited filters reach a list as clones.
    let cases = [
        case(select_filter.clone().attribute_case()),
        case(text_filter.clone().attribute_case()),
    ];
    let app = invoices(vec![
        // A table filters only the fields its columns bind.
        table("filters")
            .columns((TextColumn::new("status"), TextColumn::new("country")))
            .filters((select_filter, text_filter))
            .into(),
    ]);
    let controls = records(&app, "filters").await["filters"].clone();
    assert_eq!(
        controls
            .as_array()
            .unwrap()
            .iter()
            .map(|control| control["type"].clone())
            .collect::<Vec<_>>(),
        ["select", "text-input"]
    );

    let actual: Vec<Value> = cases
        .into_iter()
        .enumerate()
        .map(|(index, case)| {
            let control = &controls[index];
            let options = (control["type"] == "select").then(|| {
                control["props"]["options"]
                    .as_array()
                    .unwrap()
                    .iter()
                    .map(|option| option["value"].clone())
                    .collect::<Vec<_>>()
            });
            json!({
                "description": expected[index]["description"],
                "case": case,
                "options": options,
            })
        })
        .collect();
    assert_eq!(Value::Array(actual), expected);
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum PaymentAttribute {
    Method,
    Region,
}

impl Attributes for PaymentAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Method => Attribute::new("method").options([
                SelectOption::new("card", "Card"),
                SelectOption::new("cash", "Cash").disabled(true),
            ]),
            Self::Region => Attribute::new("region")
                .options(|_| async { Ok(vec![SelectOption::new("north", "North")]) }),
        }
    }
}

#[laravel::test]
async fn select_filters_from_an_attribute_leave_out_disabled_options_and_uncopied_callbacks() {
    let app = invoices(vec![
        table("payments")
            .columns((TextColumn::new("method"), TextColumn::new("region")))
            .filters((
                SelectFilter::from_attribute(PaymentAttribute::Method),
                SelectFilter::from_attribute(PaymentAttribute::Region),
            ))
            .into(),
    ]);
    let controls = records(&app, "payments").await["filters"].clone();
    assert_eq!(
        controls[0]["props"]["options"],
        json!([{"value": "card", "label": "Card"}])
    );
    assert_eq!(controls[1]["type"], "select");
    assert_eq!(controls[1]["props"]["options"], json!([]));

    app.post("/admin/invoices")
        .json(common::call(
            "payments",
            "getRecords",
            json!({"filters": {"region": "north"}}),
            json!({}),
        ))
        .await
        .assert_status(422);
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum ShippingAttribute {
    Cost,
}

impl Attributes for ShippingAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new("cost")
            .label(|context: Context| async move {
                let currency = context.request().header("X-Currency").unwrap_or("GBP");
                Ok(format!("Cost in {currency}"))
            })
            .rules(|context: Context| async move {
                let limit: u64 = context
                    .request()
                    .header("X-Limit")
                    .map_or(Ok(10), str::parse)?;
                Ok(vec![Rule::max_value(limit)])
            })
    }
}

#[laravel::test]
async fn an_attributes_callbacks_run_again_for_each_request() {
    let field = TextInput::from_attribute(ShippingAttribute::Cost);
    let attribute = field.base().attribute_case().unwrap();
    assert_eq!(attribute.name(), "cost");
    assert!(attribute.label.as_ref().unwrap().value().is_none());
    let app = common::form_app(Submitted::default().form().schema([field]));

    for (currency, label) in [(Some("EUR"), "Cost in EUR"), (None, "Cost in GBP")] {
        let mut request = app.get(PAGE);
        if let Some(currency) = currency {
            request = request.header("X-Currency", currency);
        }
        request
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.schema.0.props.label", label);
    }
    app.post(PAGE)
        .header("X-Limit", "20")
        .json(common::submit(json!({"cost": "15"})))
        .await
        .assert_submitted();
    app.post(PAGE)
        .json(common::submit(json!({"cost": "15"})))
        .await
        .assert_errors(&["cost"]);
}
