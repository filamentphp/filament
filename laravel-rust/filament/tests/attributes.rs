//! Record metadata, independent of resource selection and form persistence.

use crate::common;

use std::any::TypeId;
use std::collections::BTreeMap;

use filament::expression::{state, when};
use filament::forms::{Field, Form, Radio, Repeater, Select, SelectOption, TextInput, Textarea};
use filament::infolists::{IconEntry, TextEntry};
use filament::props::Prop;
use filament::resources::Record;
use filament::resources::filters::{SelectFilter, TextFilter};
use filament::schemas::Component;
use filament::tables::{Table, TextColumn};
use filament::{Attribute, Attributes, Color, Context, HasLabel, Heroicon, Page, Panel};
#[cfg(feature = "database")]
use filament::{Subject, persistence::ModelPersistence};
use laravel::auth::Access;
use laravel::model::model;
use laravel::str::Uuid;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::validation::Rule;
use laravel::{Application, Enum, lang};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission, Submitted};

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
async fn only_bound_timestamp_columns_get_a_default_date_format() {
    let table = |name: &'static str, column: TextColumn| {
        Table::new()
            .key(name)
            .columns([column])
            .records(|_, _| async {
                let paid: Timestamp = "2026-04-03T12:09:51Z".parse().unwrap();
                Ok(vec![
                    Record::new("paid".to_owned(), [("paid_at", json!(paid))]),
                    Record::new("open".to_owned(), [("paid_at", Value::Null)]),
                ])
            })
    };
    let tables = vec![
        table("typed", TextColumn::new(Order::paid_at)),
        table("named", TextColumn::new("paid_at")),
        table(
            "formatted",
            TextColumn::new(Order::paid_at).format_state_using(|_, state| async move { Ok(state) }),
        ),
        table("replaced", TextColumn::new(Order::paid_at).state("Due")),
    ];
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content(tables)])]);
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.records.0.cells.0.props.state",
            "2026-04-03 12:09:51",
        )
        .equals(
            "page.schema.1.props.records.0.cells.0.props.state",
            "2026-04-03T12:09:51Z",
        )
        .equals(
            "page.schema.2.props.records.0.cells.0.props.state",
            "2026-04-03T12:09:51Z",
        )
        .equals("page.schema.3.props.records.0.cells.0.props.state", "Due")
        .equals(
            "page.schema.0.props.records.1.cells.0.props.state",
            Value::Null,
        );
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
                attribute
                    .view_authorization_response(None::<&Order>)
                    .await?,
                Access::deny_as_not_found()
            );
            assert_eq!(
                attribute
                    .update_authorization_response(None::<&Order>)
                    .await?,
                Access::deny(PAGE)
            );
            let attribute = attribute
                .authorize_view(Access::allow())
                .authorize_update(|_| async { Err(laravel::Error::msg("unavailable")) });
            assert!(
                attribute
                    .view_authorization_response(None::<&Order>)
                    .await?
                    .allowed()
            );
            assert!(
                attribute
                    .update_authorization_response(None::<&Order>)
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

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
enum Delivery {
    AwaitingPickup,
    #[serde(rename = "sent")]
    Shipped,
}

impl HasLabel for Delivery {
    fn label(&self) -> String {
        match self {
            Self::AwaitingPickup => " ",
            Self::Shipped if lang::locale() == "es" => "Enviado",
            Self::Shipped => "Shipped",
        }
        .to_owned()
    }

    fn description(&self) -> Option<String> {
        matches!(self, Self::Shipped).then(|| {
            if lang::locale() == "es" {
                "En camino"
            } else {
                "In transit"
            }
            .to_owned()
        })
    }

    fn color(&self) -> Option<Color> {
        matches!(self, Self::Shipped).then_some(Color::Success)
    }

    fn icon(&self) -> Option<String> {
        matches!(self, Self::Shipped).then(|| Heroicon::Truck.into())
    }
}

#[derive(Serialize, Deserialize, Enum)]
enum DeliveryAttribute {
    Status,
    History,
    Priority,
    Service,
}

impl Attributes for DeliveryAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Status => Attribute::field("status", |status: &Option<Delivery>| status),
            Self::History => Attribute::new("history").options(Delivery::VARIANTS),
            Self::Priority => Attribute::new("priority").options([(0, "Normal")]),
            Self::Service => Attribute::new("service")
                .options(|_| async { panic!("form options loaded for display") }),
        }
    }
}

#[laravel::test]
async fn non_enum_text_ignores_option_pairs_and_form_loaders() {
    struct Parcel;
    let parcels = Attribute::field("parcels", |items: &Vec<Parcel>| items);
    assert!(parcels.option_list().is_none());

    let page = rendered(&invoices(vec![
        Table::new()
            .columns([
                TextColumn::from_attribute(DeliveryAttribute::Priority),
                TextColumn::from_attribute(DeliveryAttribute::Service),
            ])
            .records(|_, _| async {
                Ok(vec![Record::new(
                    "order".to_owned(),
                    [("priority", json!(0)), ("service", json!("local"))],
                )])
            })
            .into(),
        TextEntry::from_attribute(DeliveryAttribute::Priority)
            .state(0)
            .into(),
        TextEntry::from_attribute(DeliveryAttribute::Service)
            .state("local")
            .into(),
    ]))
    .await;
    let cells = &page[0]["props"]["records"][0]["cells"];
    assert_eq!(cells[0]["props"], json!({"state": 0}));
    assert_eq!(cells[1]["props"], json!({"state": "local"}));
    assert_eq!(page[1]["props"]["state"], 0);
    assert_eq!(page[2]["props"]["state"], "local");
}

#[laravel::test]
async fn enum_choices_and_text_follow_each_requests_locale_without_changing_the_keys() {
    let app = invoices(vec![
        Table::new()
            .columns([TextColumn::from_attribute(DeliveryAttribute::Status)])
            .filters([SelectFilter::from_attribute(DeliveryAttribute::Status)])
            .records(|context, _| async move {
                lang::set_locale(context.request().header("X-Locale").unwrap_or("en"));
                Ok(vec![Record::new(
                    "first".to_owned(),
                    [("status", json!(Delivery::Shipped))],
                )])
            })
            .into(),
        TextEntry::from_attribute(DeliveryAttribute::Status)
            .state("sent")
            .into(),
        Form::new("edit")
            .schema((
                Radio::from_attribute(DeliveryAttribute::Status),
                Select::new("delivery").options(Delivery::VARIANTS),
                Radio::new("manual")
                    .options(Delivery::VARIANTS)
                    .descriptions([("awaiting_pickup", "Collect")]),
                Select::new("dynamic")
                    .options(|_: Context| async { Ok(vec![Delivery::Shipped.into()]) }),
                Radio::new("conditional")
                    .options(Delivery::VARIANTS)
                    .descriptions(when(
                        state("manual").is("sent"),
                        BTreeMap::from([("awaiting_pickup".to_owned(), "Collect".into())]),
                        BTreeMap::new(),
                    )),
            ))
            .into(),
    ]);

    for (locale, label, description) in [
        ("es", "Enviado", "En camino"),
        ("en", "Shipped", "In transit"),
    ] {
        let response = app
            .get("/admin/invoices")
            .header("X-Inertia", "true")
            .header("X-Locale", locale)
            .await
            .assert_ok()
            .json();
        let page = &response["props"]["page"]["schema"];
        let table = &page[0]["props"];
        assert_eq!(table["records"][0]["cells"][0]["props"]["state"], label);
        assert_eq!(page[1]["props"]["items"][0]["text"], label);
        let fields = &page[2]["schema"];
        let option = json!({"value": "sent", "label": label, "description": description});
        assert_eq!(table["filters"][0]["props"]["options"][1], option);
        assert_eq!(fields[0]["props"]["options"][1], option);
        assert_eq!(fields[1]["props"]["options"][0]["label"], "Awaiting pickup");
        assert_eq!(fields[1]["props"]["options"][1], option);
        assert_eq!(
            fields[2]["props"]["descriptions"],
            json!({"awaiting_pickup": "Collect"})
        );
        assert_eq!(fields[3]["props"]["options"][0], option);
        assert_eq!(fields[4]["props"]["options"][1], option);
        assert_eq!(fields[4]["props"]["descriptions"], json!({}));
        let branches = &fields[4]["expressions"]["descriptions"]["if"];
        assert_eq!(branches[1]["value"], json!({"awaiting_pickup": "Collect"}));
        assert_eq!(branches[2]["value"], json!({}));
    }
}

#[laravel::test]
async fn icon_entries_prefer_explicit_settings_then_enum_presentation_then_boolean_fallbacks() {
    let status = IconEntry::from_attribute(DeliveryAttribute::Status).state(when(
        state("pending").is_true(),
        "awaiting_pickup",
        "sent",
    ));
    let page = common::render_entries([
        status.clone().icon(Heroicon::Star).color(Color::Info),
        status.without_icon().without_color(),
        IconEntry::from_attribute(DeliveryAttribute::History)
            .state(json!(Delivery::VARIANTS))
            .true_icon(|context: Context| async move {
                assert_eq!(context.entry_state(), "awaiting_pickup");
                Ok(Heroicon::Clock.into())
            })
            .true_color(|context: Context| async move {
                assert_eq!(context.entry_state(), "awaiting_pickup");
                Ok(Color::Warning)
            }),
    ])
    .await;

    assert!(page[0]["expressions"]["state"].is_null());
    assert_eq!(page[0]["props"]["state"], "Shipped");
    assert_eq!(page[0]["props"]["icon"], "heroicon-star");
    assert_eq!(page[0]["props"]["color"], "info");
    assert!(page[1]["props"]["icon"].is_null() && page[1]["props"]["color"].is_null());
    let items = &page[2]["props"]["items"];
    assert_eq!(items[0]["state"], "Awaiting pickup");
    assert_eq!(items[0]["trueIcon"], "heroicon-clock");
    assert_eq!(items[0]["trueColor"], "warning");
    assert_eq!(items[1]["state"], "Shipped");
    assert_eq!(items[1]["icon"], "heroicon-truck");
    assert_eq!(items[1]["color"], "success");
}

#[laravel::test]
async fn enum_presentation_overrides_use_each_raw_item_and_can_suppress_the_defaults() {
    let table = Table::new()
        .columns([
            TextColumn::from_attribute(DeliveryAttribute::Status)
                .badge(true)
                .badge(false)
                .color(Color::Warning)
                .without_color()
                .without_icon(),
            TextColumn::from_attribute(DeliveryAttribute::History)
                .badge(|context: Context| async move { Ok(context.column_state().is_array()) })
                .without_color()
                .color(|context: Context| async move {
                    Ok(if context.column_state() == "sent" {
                        Color::Info
                    } else {
                        Color::Gray
                    })
                })
                .without_icon()
                .icon("check")
                .format_state_using(|context, value| async move {
                    assert_eq!(context.column_state(), &value);
                    Ok(value)
                }),
        ])
        .records(|_, _| async {
            Ok(vec![Record::new(
                "order".to_owned(),
                [
                    ("status", json!("sent")),
                    ("history", json!([null, 0, false, " ", "sent"])),
                ],
            )])
        });
    let page = rendered(&invoices(vec![
        table.into(),
        TextEntry::from_attribute(DeliveryAttribute::Status)
            .state("sent")
            .color(Color::Warning)
            .without_color()
            .without_icon()
            .into(),
        TextEntry::from_attribute(DeliveryAttribute::History)
            .state(json!(["awaiting_pickup", "sent"]))
            .without_color()
            .color(Color::Danger)
            .without_icon()
            .icon(|context: Context| async move {
                Ok(context.entry_state().as_str().unwrap().to_owned())
            })
            .format_state_using(|_, value| async move { Ok(value) })
            .into(),
    ]))
    .await;
    let cells = &page[0]["props"]["records"][0]["cells"];
    assert_eq!(cells[0]["props"], json!({"state": "Shipped"}));
    assert_eq!(
        cells[1]["props"],
        json!({"state": null, "badge": true, "items": [
            {"state": "0", "color": "gray", "icon": "check"},
            {"state": "false", "color": "gray", "icon": "check"},
            {"state": "sent", "color": "info", "icon": "check"},
        ]})
    );
    assert_eq!(page[1]["props"]["items"][0]["text"], "Shipped");
    assert!(page[1]["props"]["color"].is_null() && page[1]["props"]["icon"].is_null());
    let items = &page[2]["props"]["items"];
    assert_eq!(items[0]["text"], "awaiting_pickup");
    assert_eq!(items[1]["color"], "danger");
    assert_eq!(items[1]["icon"], "sent");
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

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum LockedAttribute {
    Lines,
}

impl Attributes for LockedAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new("lines").authorize_update(Access::deny("Locked."))
    }
}

#[laravel::test]
async fn derived_values_cannot_replace_an_attribute_that_denies_updates() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .schema([TextInput::from_attribute(LockedAttribute::Lines)
                .default("stored")
                .disabled(true)
                .submitted_when_disabled(true)
                .derive_using(|_| async {
                    Err::<Value, _>(laravel::Error::msg("denied derivation ran"))
                })]),
    );
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.props.state.lines", "stored");
    app.post(METHODS)
        .json(common::submit(json!({"lines": "stored"})))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({"lines": "stored"})));
    app.post(METHODS)
        .json(common::submit(json!({"lines": "forged"})))
        .await
        .assert_errors(&["lines"]);
}

#[laravel::test]
async fn an_update_denied_repeater_accepts_its_unchanged_item_keys() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({"lines": [{"name": "Gift wrap"}]})) })
            .schema((
                Repeater::from_attribute(LockedAttribute::Lines).schema([TextInput::new("name")]),
                TextInput::new("note"),
            )),
    );

    // The browser holds the repeater as its item keys.
    app.post(METHODS)
        .json(common::submit(
            json!({"lines": ["0"], "lines.0.name": "Gift wrap", "note": "Changed"}),
        ))
        .await
        .assert_submitted();
    let response = app
        .post(METHODS)
        .json(common::submit(json!({
            "lines": ["0", "new"],
            "lines.0.name": "Gift wrap",
            "lines.new.name": "Rush",
            "note": "Added",
        })))
        .await;
    assert_eq!(
        response.assert_ok().json()["errors"],
        json!({"lines": "Locked."})
    );
}

/// The cases in `conformance/attribute-access.json`: forms, an infolist, a table and the resource
/// API built from an attribute apply its view and update decisions.
#[cfg(feature = "database")]
mod access {
    use std::collections::BTreeMap;

    use filament::expression::state;
    use filament::forms::{Form, TextInput};
    use filament::infolists::TextEntry;
    use filament::persistence::ModelPersistence;
    use filament::query_builder::{Constraint, IsFilledOperator, TextConstraint};
    use filament::resources::filters::{QueryBuilder, TextFilter};
    use filament::resources::{Api, Attribute as ResourceAttribute, RecordList, Resource};
    use filament::schemas::{Component, Section};
    use filament::support::state::LazyLoadedStateGroup;
    use filament::tables::TextColumn;
    use filament::{Attribute, Attributes, Context, Page, Panel, Schema, Subject};
    use laravel::auth::{self, Access};
    use laravel::db::{self, values};
    use laravel::hash::PasswordHash;
    use laravel::model::model;
    use laravel::testing::prelude::*;
    use laravel::{Application, Enum};
    use serde::{Deserialize, Serialize};
    use serde_json::Value;
    use url::form_urlencoded;

    use super::{Order, OrderAttribute, common};

    // A migration creates the table before each test's transaction starts, since MySQL commits a transaction that
    // creates a table.
    db::migrations!(fn access_orders = "tests/fixtures/attributes");

    const API: &str = "application/vnd.api+json";

    #[model]
    struct AccessOrder {
        id: u64,
        status: String,
        total: i64,
        note: Option<String>,
    }

    #[derive(Clone, auth::Authenticatable)]
    struct Staff {
        id: u64,
        role: String,
        password: Option<PasswordHash>,
        remember_token: Option<auth::RememberToken>,
    }

    #[derive(Clone, Copy, Serialize, Deserialize, Enum)]
    enum AccessOrderAttribute {
        Total,
        Note,
        Status,
    }

    async fn role(context: &Context) -> laravel::Result<String> {
        let staff = context.request().user::<Staff>().await?;
        Ok(staff.map_or_else(String::new, |staff| staff.role))
    }

    impl Attributes for AccessOrderAttribute {
        fn attribute(self) -> Attribute {
            match self {
                Self::Total => Attribute::new(AccessOrder::total)
                    .sortable(true)
                    .searchable(true)
                    .authorize_view(|context: Context| async move {
                        let role = role(&context).await?;
                        let order = context.subject::<AccessOrder>()?;
                        let disputed = order
                            .as_ref()
                            .is_some_and(|order| order.status == "disputed");
                        Ok(Access::from(
                            role != "guest"
                                && !(role == "auditor" && order.is_none())
                                && (!disputed || role == "finance" || role == "auditor"),
                        ))
                    })
                    .authorize_update(|context: Context| async move {
                        Ok(
                            if role(&context).await? == "finance"
                                && context.panel_id() == Some("admin")
                            {
                                Access::allow()
                            } else {
                                Access::deny("Only finance can change totals.")
                            },
                        )
                    }),
                Self::Note => Attribute::new(AccessOrder::note),
                Self::Status => Attribute::new(AccessOrder::status)
                    .options([("paid", "Paid"), ("disputed", "Disputed")]),
            }
        }
    }

    fn editor(key: &str, id: u64) -> Component {
        Form::new(key)
            .subject(
                Subject::of::<AccessOrder>()
                    .resolve_using(move |_| async move { AccessOrder::find_or_fail(id).await }),
            )
            .persistence(
                ModelPersistence::<AccessOrder>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema([
                TextInput::from_attribute(AccessOrderAttribute::Total)
                    .disabled(false)
                    .visible(state("note").is_filled()),
                TextInput::from_attribute(AccessOrderAttribute::Note),
            ])
            .into()
    }

    fn app() -> Application {
        let orders = Resource::<AccessOrder, Staff>::new(AccessOrder::query)
            .slug("orders")
            .attributes(AccessOrderAttribute::VARIANTS)
            .list(
                RecordList::new()
                    .default_sort(AccessOrder::total)
                    .filters([TextFilter::from_attribute(AccessOrderAttribute::Total)
                        .attribute(AccessOrder::note)]),
            )
            .table(|table| {
                table.columns([
                    TextColumn::from_attribute(AccessOrderAttribute::Total).sortable(true),
                    TextColumn::new(AccessOrder::note),
                ])
            })
            .api(Api::new().only((AccessOrder::total, AccessOrder::note)));
        let content = vec![
            editor("order1", 1),
            editor("order2", 2),
            Section::new("Disputed")
                .schema(
                    Schema::new((
                        TextEntry::from_attribute(AccessOrderAttribute::Total),
                        TextEntry::new("note"),
                    ))
                    .subject(orders.get_record_subject(2)),
                )
                .into(),
            orders.get_table().key("orders").into(),
        ];
        common::configure([Panel::new("admin")
            .open_api(true)
            .pages([Page::new("orders").content(content)])
            .resources([orders])])
        .with_migrations(access_orders())
        .create()
    }

    #[laravel::test]
    async fn open_api_uses_nullable_enum_values_and_typed_columns_unless_overridden() {
        let orders = Resource::<Order, Staff>::new(Order::query)
            .attributes(OrderAttribute::VARIANTS)
            .api(
                Api::new()
                    .attribute_schema(Order::total, json!({"minimum": 0}))
                    .attribute_schema(Order::status, json!(false))
                    .without_attribute_schema(Order::status),
            );
        let app =
            common::configure([Panel::new("admin").open_api(true).resources([orders])]).create();
        let staff = Staff {
            id: 1,
            role: "finance".to_owned(),
            password: None,
            remember_token: None,
        };
        let document = app
            .get("/api/admin/openapi.json")
            .acting_as(&staff)
            .await
            .assert_ok()
            .json();
        let operation = &document["paths"]["/api/admin/orders/{key}"]["get"];
        let record = &operation["responses"]["200"]["content"][API]["schema"]["properties"]["data"];
        assert_eq!(
            record["properties"]["attributes"]["properties"],
            json!({
                "total": {"minimum": 0},
                "status": {"type": ["string", "null"], "enum": ["pending", "paid", null]},
                "country": {"type": "string"},
            })
        );
    }

    async fn seed(orders: &Value) -> laravel::Result<()> {
        for order in orders.as_array().unwrap() {
            db::table("access_orders")
                .insert(values! {
                    id: order["id"].as_u64().unwrap(),
                    status: order["status"].as_str().unwrap(),
                    total: order["total"].as_i64().unwrap(),
                    note: order["note"].as_str().unwrap(),
                })
                .await?;
        }
        Ok(())
    }

    #[laravel::test]
    #[expect(
        clippy::too_many_lines,
        reason = "compare the same caller’s table, OpenAPI parameters and list requests"
    )]
    async fn query_builder_checks_the_callers_list_and_the_constraints_own_case()
    -> laravel::Result<()> {
        let orders = Resource::<AccessOrder, Staff>::new(AccessOrder::query)
            .slug("orders")
            .attributes(AccessOrderAttribute::VARIANTS)
            .table(|table| {
                table.columns([
                    TextColumn::from_attribute(AccessOrderAttribute::Total),
                    TextColumn::from_attribute(AccessOrderAttribute::Status),
                    TextColumn::new(AccessOrder::note),
                ])
            })
            .list(
                RecordList::new().filters([
                    QueryBuilder::new(),
                    QueryBuilder::named("custom").constraints([
                        TextConstraint::new("message").attribute(AccessOrder::note),
                        TextConstraint::new("amount").attribute(AccessOrder::total),
                        TextConstraint::from_attribute(AccessOrderAttribute::Total)
                            .attribute(AccessOrder::note),
                        TextConstraint::new("state").attribute(AccessOrder::status),
                    ]),
                ]),
            )
            .api(Api::new().only((AccessOrder::note, AccessOrder::total)));
        let app = common::configure([Panel::new("admin")
            .open_api(true)
            .pages([Page::new("orders").content([orders.get_table()])])
            .resources([orders])])
        .with_migrations(access_orders())
        .create();
        let cases: Value =
            serde_json::from_str(include_str!("../../../conformance/attribute-access.json"))?;
        app.scope(|| seed(&cases["orders"])).await?;
        for caller in cases["queryBuilder"].as_array().unwrap() {
            let role = caller["role"].as_str().unwrap();
            let staff = Staff {
                id: 1,
                role: role.to_owned(),
                password: None,
                remember_token: None,
            };
            let page = app
                .get("/admin/orders")
                .header("X-Inertia", "true")
                .acting_as(&staff)
                .await
                .assert_ok()
                .json();
            let filters = &page["props"]["page"]["schema"][0]["props"]["filters"];
            let names = |index: usize| {
                filters[index]["props"]["constraints"]
                    .as_array()
                    .unwrap()
                    .iter()
                    .map(|item| item["name"].as_str().unwrap())
                    .collect::<Vec<_>>()
            };
            // The integer total also infers a number constraint for callers who may view it.
            let mut inferred = vec![];
            if caller["table"]
                .as_array()
                .unwrap()
                .contains(&json!("total"))
            {
                inferred.push("total");
            }
            inferred.push("note");
            assert_eq!(names(0), inferred, "{role}");
            assert_eq!(json!(names(1)), caller["table"], "{role}");

            let document = app
                .get("/api/admin/openapi.json")
                .acting_as(&staff)
                .await
                .assert_ok()
                .json();
            let parameter = document["paths"]["/api/admin/orders"]["get"]["parameters"]
                .as_array()
                .unwrap()
                .iter()
                .find(|parameter| parameter["name"] == "filter[custom]")
                .unwrap();
            assert_eq!(
                parameter["content"]["application/json"]["schema"]["type"],
                "object"
            );
            assert_eq!(parameter["x-constraints"], caller["api"], "{role}");

            for read in caller["reads"].as_array().unwrap() {
                let group = json!({"boolean":"and","rules":[{
                    "constraint": read["constraint"],
                    "operator": "equals",
                    "settings": {"text": read["text"]}
                }]});
                let query = form_urlencoded::Serializer::new(String::new())
                    .append_pair("fields[orders]", "")
                    .append_pair("filter[custom]", &group.to_string())
                    .finish();
                let response = app
                    .get(format!("/api/admin/orders?{query}"))
                    .header("Accept", API)
                    .acting_as(&staff)
                    .await;
                assert_eq!(response.status().as_u16(), read["status"], "{role}: {read}");
                if let Some(id) = read["id"].as_str() {
                    response
                        .assert_json_path("meta.total", 1)
                        .assert_json_path("data.0.id", id)
                        .assert_json_path("data.0.attributes", json!({}));
                } else {
                    response.assert_json_path("errors.0.source.parameter", "filter[custom]");
                }
            }
        }
        Ok(())
    }

    #[laravel::test]
    async fn query_builder_infers_nullable_strings_and_matches_literal_text() -> laravel::Result<()>
    {
        let app = common::configure([])
            .with_migrations(access_orders())
            .create();
        app.scope(async || {
            let notes = [
                None,
                Some(""),
                Some("0"),
                Some("Save 20%!_\\"),
                Some("Save 200!a\\"),
            ];
            for (index, note) in notes.into_iter().enumerate() {
                db::table("access_orders")
                    .insert(values! { id: index as u64 + 1, status: "paid", total: 0, note: note })
                    .await?;
            }
            let orders = Resource::new(AccessOrder::query)
                .attributes([
                    ResourceAttribute::new(AccessOrder::note),
                    ResourceAttribute::new(AccessOrder::total),
                ])
                .list(
                    RecordList::new().filters([
                        QueryBuilder::new(),
                        QueryBuilder::named("amount")
                            .constraints([Constraint::new(AccessOrder::total)
                                .operators([IsFilledOperator::new().cast_to_string(true)])]),
                    ]),
                );
            let filled =
                json!({"boolean":"and","rules":[{"constraint":"total","operator":"isFilled"}]});
            assert_eq!(
                orders.paginate(&()).filter("amount", filled).await?.total(),
                Some(5)
            );

            for (operator, settings, expected) in [
                ("isFilled.inverse", json!({}), vec![1, 2]),
                ("isFilled", json!({}), vec![3, 4, 5]),
                ("equals", json!({"text":"0"}), vec![3]),
                ("contains", json!({"text":" %!_\\ "}), vec![4]),
                ("equals", json!({"text":"Save 20%!_\\"}), vec![4]),
            ] {
                let group = json!({"boolean":"and","rules":[
                    {"constraint":"note","operator":operator,"settings":settings}
                ]});
                let page = orders.paginate(&()).filter("queryBuilder", group).await?;
                let keys = page
                    .items()
                    .iter()
                    .map(|record| record.key)
                    .collect::<Vec<_>>();
                assert_eq!(keys, expected);
            }
            for (constraint, text) in [("total", "0"), ("note", "  ")] {
                let group = json!({"boolean":"and","rules":[
                    {"constraint":constraint,"operator":"equals","settings":{"text":text}}
                ]});
                assert!(
                    orders
                        .paginate(&())
                        .filter("queryBuilder", group)
                        .await
                        .is_err()
                );
            }
            Ok(())
        })
        .await
    }

    #[laravel::test]
    #[expect(
        clippy::too_many_lines,
        reason = "each caller visits every component and API route of one seeded app"
    )]
    async fn an_attributes_decisions_apply_to_components_and_the_resource_api()
    -> laravel::Result<()> {
        let cases: Value =
            serde_json::from_str(include_str!("../../../conformance/attribute-access.json"))?;
        for caller in cases["callers"].as_array().unwrap() {
            let role = caller["role"].as_str().unwrap();
            let staff = Staff {
                id: 1,
                role: role.to_owned(),
                password: None,
                remember_token: None,
            };
            let app = app();
            app.scope(|| seed(&cases["orders"])).await?;

            let page = app
                .get("/admin/orders")
                .header("X-Inertia", "true")
                .acting_as(&staff)
                .await
                .assert_ok()
                .json();
            let schema = &page["props"]["page"]["schema"];
            for (index, expected) in caller["fields"].as_array().unwrap().iter().enumerate() {
                let total = &schema[index]["schema"][0];
                let actual = json!({
                    "order": expected["order"],
                    "visible": total["hidden"] != true,
                    "disabled": total["props"]["disabled"].as_bool().unwrap_or(true),
                });
                assert_eq!(actual, *expected, "{role}");
                let state = &schema[index]["props"]["state"];
                assert_eq!(
                    state.get("total").is_some(),
                    expected["visible"] == true,
                    "{role}"
                );
            }

            // The infolist shows the disputed order.
            let disputed = &schema[2]["schema"];
            assert_eq!(
                disputed[0]["hidden"] != true,
                caller["fields"][1]["visible"] == true,
                "{role}"
            );
            let total = if caller["fields"][1]["visible"] == true {
                cases["orders"][1]["total"].clone()
            } else {
                Value::Null
            };
            assert_eq!(disputed[0]["props"]["state"], total, "{role}");
            assert_eq!(disputed[1]["props"]["state"], "Late", "{role}");
            if caller["fields"][1]["visible"] != true {
                assert!(!page.to_string().contains("900"), "{role}");
            }

            let table = app
                .post("/admin/orders")
                .acting_as(&staff)
                .json(common::call("orders", "getRecords", json!({}), json!({})))
                .await
                .assert_ok()
                .json()["result"]
                .clone();
            let columns: Vec<&Value> = table["columns"]
                .as_array()
                .unwrap()
                .iter()
                .map(|column| &column["name"])
                .collect();
            assert_eq!(json!(columns), caller["columns"], "{role}");
            let position = columns.iter().position(|name| *name == "total");
            let cells: Vec<Value> = table["records"]
                .as_array()
                .unwrap()
                .iter()
                .map(|record| {
                    position.map_or(Value::Null, |position| {
                        record["cells"][position]["props"]["state"].clone()
                    })
                })
                .collect();
            assert_eq!(json!(cells), caller["cells"], "{role}");

            for record in caller["records"].as_array().unwrap() {
                let attributes = app
                    .get(format!("/api/admin/orders/{}", record["order"]))
                    .header("Accept", API)
                    .acting_as(&staff)
                    .await
                    .assert_ok()
                    .json()["data"]["attributes"]
                    .clone();
                assert_eq!(attributes, record["attributes"], "{role}");
            }
            // The filter matches notes, so only the attribute's view decision can refuse it.
            for query in ["sort=total", "filter[total]=Gift", "searchTerm=1250"] {
                app.get(format!("/api/admin/orders?{query}"))
                    .header("Accept", API)
                    .acting_as(&staff)
                    .await
                    .assert_status(
                        u16::try_from(caller["selectionStatus"].as_u64().unwrap()).unwrap(),
                    );
            }
            let paths = app
                .get("/api/admin/openapi.json")
                .acting_as(&staff)
                .await
                .assert_ok()
                .json()["paths"]
                .clone();
            for path in ["/api/admin/orders/{key}", "/api/admin/orders"] {
                let data = &paths[path]["get"]["responses"]["200"]["content"][API]["schema"]["properties"]
                    ["data"];
                let data = if data["items"].is_null() {
                    data
                } else {
                    &data["items"]
                };
                let names: Vec<&String> = data["properties"]["attributes"]["properties"]
                    .as_object()
                    .unwrap()
                    .keys()
                    .collect();
                assert_eq!(json!(names), caller["openApi"], "{role} {path}");
            }

            for submission in caller["submissions"].as_array().unwrap() {
                let id = submission["order"].as_u64().unwrap();
                let index = usize::try_from(id - 1).unwrap();
                let sent = &schema[index]["props"]["state"]["total"];
                // Send the total in the representation the browser received, as a disabled
                // field does.
                let total = match &submission["total"] {
                    Value::Null => sent.clone(),
                    total if sent.is_string() => json!(total.to_string()),
                    total => total.clone(),
                };
                let response = app
                    .post("/admin/orders")
                    .acting_as(&staff)
                    .json(common::submit_to(
                        &format!("order{id}"),
                        json!({"total": total, "note": "Changed"}),
                    ))
                    .await
                    .assert_ok()
                    .json();
                assert_eq!(response["errors"]["total"], submission["error"], "{role}");
                let stored = app
                    .scope(|| async move { AccessOrder::find_or_fail(id).await })
                    .await?;
                let note = if submission["error"].is_null() {
                    "Changed"
                } else {
                    cases["orders"][index]["note"].as_str().unwrap()
                };
                assert_eq!(
                    (json!(stored.total), stored.note.as_deref()),
                    (submission["stored"].clone(), Some(note)),
                    "{role}"
                );
            }
        }
        Ok(())
    }

    #[laravel::test]
    async fn a_record_groups_lazy_entries_through_the_attributes_they_require()
    -> laravel::Result<()> {
        let orders = Resource::<AccessOrder, Staff>::new(AccessOrder::query)
            .slug("orders")
            .attributes(AccessOrderAttribute::VARIANTS);
        let group = LazyLoadedStateGroup::new("order").state(
            |_, records: BTreeMap<String, Context>| async move {
                let mut values = serde_json::Map::new();
                for (key, record) in records {
                    let order = record.subject::<Value>()?.unwrap_or_default();
                    let mut names: Vec<_> = order
                        .as_object()
                        .expect("order attributes")
                        .keys()
                        .map(String::as_str)
                        .collect();
                    names.sort_unstable();
                    values.insert(key, json!(names.join(",")));
                }
                Ok(values)
            },
        );
        let status = |context: Context| async move {
            let order = context.subject::<Value>()?.unwrap_or_default();
            Ok::<_, laravel::Error>(order["status"].as_str().unwrap_or("unknown").to_owned())
        };
        let page = Page::new("orders").content([Section::new("Order").schema(
            Schema::new((
                TextEntry::new("total")
                    .requires([AccessOrder::status])
                    .label(move |context: Context| async move {
                        Ok(format!("Total ({})", status(context).await?))
                    })
                    .tooltip(move |context: Context| async move {
                        Ok(format!("Order {}", status(context).await?))
                    })
                    .lazy_loaded_state_group(group.clone()),
                TextEntry::new("note").lazy_loaded_state_group(group),
            ))
            .subject(orders.get_record_subject(1)),
        )]);
        let app = common::configure([Panel::new("admin").pages([page]).resources([orders])])
            .with_migrations(access_orders())
            .create();
        let seeded = json!([{"id": 1, "status": "paid", "total": 100, "note": "Rush"}]);
        app.scope(|| seed(&seeded)).await?;
        let staff = Staff {
            id: 1,
            role: "finance".to_owned(),
            password: None,
            remember_token: None,
        };

        let page = app
            .get("/admin/orders")
            .header("X-Inertia", "true")
            .acting_as(&staff)
            .await
            .assert_ok()
            .json();
        let schema = &page["props"]["page"]["schema"][0]["schema"];
        assert_eq!(schema[0]["lazyLoaded"]["entry"]["label"], "Total (paid)");
        assert_eq!(schema[1]["lazyLoaded"]["entry"]["label"], "Note");
        let loaded = app
            .post("/admin/orders")
            .acting_as(&staff)
            .json(json!({
                "component": "total", "form": "", "method": "filament:load",
                "arguments": {
                    "components": ["total", "note"],
                    "group": schema[0]["lazyLoaded"]["group"],
                },
            }))
            .await
            .assert_ok()
            .json();
        let total = &loaded["result"][0]["props"];
        assert_eq!(total["state"], "status", "{total}");
        assert_eq!(total["tooltip"], "Order paid", "{total}");
        let note = loaded["result"][1]["props"]["state"]
            .as_str()
            .unwrap_or_default();
        assert!(note.contains("note") && note.contains("total"), "{note}");
        Ok(())
    }
}
