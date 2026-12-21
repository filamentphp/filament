//! Record metadata, independent of resource selection and form persistence.

mod common;

use std::any::TypeId;

use filament::forms::{Form, SelectOption};
use filament::props::Prop;
use filament::{Attribute, Attributes, Context, HasLabel};
#[cfg(feature = "database")]
use filament::{Subject, forms::TextInput, persistence::ModelPersistence};
use laravel::Enum;
use laravel::auth::Access;
use laravel::model::model;
use laravel::str::Uuid;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::validation::Rule;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use common::PAGE;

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
    let total = OrderAttribute::Total.attribute();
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
            .schema([TextInput::new(total.field_name()).numeric()]),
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
