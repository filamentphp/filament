//! Icon entry type inference, callback selection and browser expressions.

mod common;

use filament::expression::{state, when};
use filament::forms::{Checkbox, Form};
use filament::infolists::IconEntry;
use filament::schemas::CustomComponent;
use filament::{Attribute, Attributes, Color, Context, Heroicon, IconSize, Schema};
use laravel::Enum;
use laravel::model::model;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use common::{PAGE, render_entries as render};

#[model]
struct Order {
    id: i64,
    #[column("is_paid")]
    paid: bool,
    delivered: Option<bool>,
}

#[derive(Serialize, Deserialize, Enum)]
enum OrderAttribute {
    Delivered,
}

impl Attributes for OrderAttribute {
    fn attribute(self) -> Attribute {
        Attribute::field("delivered", |order: &Order| &order.delivered).label("Received")
    }
}

#[laravel::test]
async fn only_typed_boolean_fields_enable_boolean_display_by_default() {
    let delivered = IconEntry::from_attribute(OrderAttribute::Delivered);
    let schema = render(
        Schema::new([
            IconEntry::new("paid"),
            delivered.clone(),
            delivered.boolean(false),
            #[cfg(feature = "database")]
            IconEntry::new(Order::paid),
            #[cfg(feature = "database")]
            IconEntry::new(Order::delivered),
            #[cfg(feature = "database")]
            IconEntry::new(Order::id),
        ])
        .subject(json!({"paid": false, "delivered": true, "id": 1})),
    )
    .await;

    assert_eq!(schema[0]["props"]["boolean"], false);
    assert_eq!(schema[1]["props"]["label"], "Received");
    assert_eq!(schema[1]["props"]["boolean"], true);
    assert_eq!(schema[2]["props"]["boolean"], false);
    #[cfg(feature = "database")]
    {
        assert_eq!(schema[3]["props"]["state"], false);
        assert_eq!(schema[3]["props"]["boolean"], true);
        assert_eq!(schema[4]["props"]["boolean"], true);
        assert_eq!(schema[5]["props"]["boolean"], false);
    }
}

#[laravel::test]
async fn fixed_values_skip_unused_overridden_and_disabled_callbacks() {
    let checks = IconEntry::new("checks")
        .true_icon(|_| async { panic!("unused icon") })
        .true_color(|_| async { panic!("unused color") });
    let schema = render([
        checks.clone().state("0").false_icon(Heroicon::Clock),
        checks.clone().state(true).boolean(false),
        checks
            .clone()
            .state(true)
            .icon(Heroicon::Star)
            .color(Color::Info),
        checks
            .clone()
            .state(true)
            .without_true_color()
            .without_true_icon(),
        checks
            .clone()
            .state(json!([null, " "]))
            .default(false)
            .without_false_icon(),
        checks
            .icon(|_| async { panic!("empty icon") })
            .size(|_| async { panic!("empty size") })
            .tooltip(|_| async { panic!("empty tooltip") })
            .empty_tooltip("Unknown")
            .url("/check"),
    ])
    .await;

    assert_eq!(schema[0]["props"]["falseIcon"], "heroicon-clock");
    assert_eq!(schema[1]["props"]["boolean"], false);
    assert_eq!(schema[2]["props"]["icon"], "heroicon-star");
    assert_eq!(schema[2]["props"]["color"], "info");
    assert_eq!(schema[3]["props"]["trueIcon"], false);
    assert!(schema[3]["props"]["trueColor"].is_null());
    assert_eq!(schema[4]["props"]["state"], false);
    assert_eq!(schema[4]["props"]["falseIcon"], false);
    assert_eq!(schema[5]["props"]["url"], "/check");
    assert_eq!(schema[5]["props"]["emptyTooltip"], "Unknown");
    assert!(schema[5]["props"]["tooltip"].is_null());
}

#[laravel::test]
async fn custom_icons_keep_list_settings_and_resolve_boolean_callbacks_per_item() {
    let entry = IconEntry::custom(
        "checks",
        CustomComponent::new("checks", json!({"compact": true})),
    )
    .state(json!([null, 0, " ", true, u64::MAX]))
    .wrap(|context: Context| async move {
        assert_eq!(context.entry_state(), &json!([0, true, u64::MAX]));
        Ok(false)
    })
    .empty_tooltip(|_| async { panic!("unused placeholder") })
    .false_color(|context: Context| async move {
        assert_eq!(context.entry_state(), 0);
        Ok(Color::Warning)
    })
    .without_true_icon()
    .true_icon(Heroicon::CheckBadge)
    .boolean(
        |context: Context| async move { Ok(context.entry_state().as_u64() != Some(u64::MAX)) },
    );
    let schema = render([entry]).await;
    let props = &schema[0]["props"];
    assert_eq!(schema[0]["type"], "checks");
    assert_eq!(props["compact"], true);
    assert_eq!(props["wrap"], false);
    assert_eq!(props["items"][0]["falseColor"], "warning");
    assert_eq!(props["items"][1]["trueIcon"], "heroicon-check-badge");
    assert_eq!(props["items"][2]["state"], u64::MAX.to_string());
    assert_eq!(props["items"][2]["boolean"], false);
}

#[laravel::test]
async fn scalar_expressions_keep_both_boolean_branches_even_when_initially_empty() {
    let approved = state("approved").is_true();
    let app = common::form_app(
        Form::new("settings").schema((
            Checkbox::new("approved"),
            IconEntry::new("status")
                .state(when(approved.clone(), json!(true), Value::Null))
                .true_icon(when(approved.clone(), Heroicon::Truck, Heroicon::Clock))
                .without_false_icon()
                .true_color(Color::Info)
                .false_color(Color::Warning)
                .boolean(approved.clone())
                .size(when(
                    approved.clone(),
                    IconSize::ExtraSmall,
                    IconSize::TwoExtraLarge,
                )),
            IconEntry::new("checks")
                .state(when(approved, json!(true), Value::Null))
                .default(json!([true, false]))
                .boolean(true),
        )),
    );

    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.1.props.state", Value::Null)
        .equals("page.schema.0.schema.1.props.boolean", false)
        .equals("page.schema.0.schema.1.props.trueIcon", "heroicon-clock")
        .equals("page.schema.0.schema.1.props.falseIcon", false)
        .equals("page.schema.0.schema.1.props.trueColor", "info")
        .equals("page.schema.0.schema.1.props.falseColor", "warning")
        .equals("page.schema.0.schema.1.props.size", "2xl")
        .has("page.schema.0.schema.1.expressions.state.entryState")
        .has("page.schema.0.schema.1.expressions.boolean")
        .has("page.schema.0.schema.1.expressions.trueIcon")
        .has("page.schema.0.schema.1.expressions.size")
        .equals("page.schema.0.schema.2.props.items.1.state", false)
        .missing("page.schema.0.schema.2.expressions.state");
}
