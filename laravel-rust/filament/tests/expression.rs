//! Public expression builders, their results, and the unchanged expression wire format.

mod common;

use filament::Context;
use filament::expression::{Expression, all, any, case, state, switch, value, when};
use filament::forms::{Form, TextInput};
use filament::props::{Prop, Props};
use filament::schemas::{Component, CustomComponent};
use laravel::Application;
use laravel::testing::prelude::*;
use serde::Serialize;
use serde_json::json;

use common::{METHODS, PAGE};

fn app(expressions: Vec<(&'static str, Expression<bool>)>) -> Application {
    common::form_app(
        Form::new("settings")
            .fill_using(|_| async {
                Ok(json!({ "first": "pro", "second": "pro", "other": "free" }))
            })
            .schema([
                TextInput::new("first").into(),
                TextInput::new("second").into(),
                TextInput::new("other").into(),
                Component::from(CustomComponent::new("results", move |context: Context| {
                    let expressions = expressions.clone();

                    async move {
                        let mut props = Props::new();
                        for (name, expression) in expressions {
                            let setting: Prop<bool> = expression.into();
                            props = props.prop(name, &setting, &context).await?;
                        }
                        Ok(props)
                    }
                })),
            ]),
    )
}

#[laravel::test]
async fn equality_accepts_serializable_literals_and_operands_without_changing_the_wire() {
    #[derive(Serialize)]
    struct Plan<'a> {
        name: &'a str,
    }

    let plan = Plan { name: "pro" };
    let app = app(vec![
        ("text", state("first").is("pro")),
        ("owned_text", state("first").is("pro".to_owned())),
        ("state", state("first").is(state("second"))),
        ("different_state", state("first").is(state("other"))),
        ("operand", state("first").is(value("pro"))),
        ("number", value(1).is(1.0)),
        ("typed", value("1").is(1)),
        ("boolean", value(true).is(true)),
        ("null", value(None::<String>).is(json!(null))),
        ("array", value([1, 2]).is(vec![1.0, 2.0])),
        ("object", value(json!({ "name": "pro" })).is(&plan)),
    ]);

    let response = app.get(PAGE).await;
    response.assert_ok().assert_inertia().equals(
        "page.schema.0.schema.3.props",
        json!({
            "text": true, "owned_text": true, "state": true, "different_state": false,
            "operand": true, "number": true, "typed": false, "boolean": true,
            "null": true, "array": true, "object": true,
        }),
    );
    for name in ["text", "operand"] {
        response.assert_inertia().equals(
            &format!("page.schema.0.schema.3.expressions.{name}"),
            json!({ "eq": [{ "state": "first" }, { "value": "pro" }] }),
        );
    }
    response.assert_inertia().equals(
        "page.schema.0.schema.3.expressions.state",
        json!({ "eq": [{ "state": "first" }, { "state": "second" }] }),
    );
}

#[laravel::test]
async fn negative_predicates_negate_equality_and_membership_for_scalars_and_lists() {
    let app = app(vec![
        ("same", state("first").is_not("pro")),
        ("different", state("first").is_not("free")),
        ("same_state", state("first").is_not(state("second"))),
        ("different_state", state("first").is_not(state("other"))),
        ("operand", state("first").is_not(value("pro"))),
        ("member", value("fr").is_not_in(["fr", "gb"])),
        ("nonmember", value("us").is_not_in(["fr", "gb"])),
        (
            "overlapping_list",
            value(["fr", "us"]).is_not_in(["fr", "gb"]),
        ),
        ("disjoint_list", value(["us", "ca"]).is_not_in(["fr", "gb"])),
        (
            "empty_list",
            value(Vec::<String>::new()).is_not_in(["fr", "gb"]),
        ),
        ("empty_options", value("fr").is_not_in(Vec::<String>::new())),
        ("null", value(json!(null)).is_not(json!(null))),
        ("typed", value("1").is_not(1)),
    ]);

    let response = app.get(PAGE).await;
    response.assert_ok().assert_inertia().equals(
        "page.schema.0.schema.3.props",
        json!({
            "same": false, "different": true, "same_state": false, "different_state": true,
            "operand": false, "member": false, "nonmember": true, "overlapping_list": false,
            "disjoint_list": true, "empty_list": true, "empty_options": true,
            "null": false, "typed": true,
        }),
    );
    response.assert_inertia().equals(
        "page.schema.0.schema.3.expressions.same_state",
        json!({
            "not": { "eq": [{ "state": "first" }, { "state": "second" }] },
        }),
    );
    response.assert_inertia().equals(
        "page.schema.0.schema.3.expressions.overlapping_list",
        json!({
            "not": { "in": [{ "value": ["fr", "us"] }, { "value": ["fr", "gb"] }] },
        }),
    );
}

#[laravel::test]
async fn chaining_groups_left_to_right_while_all_and_any_keep_explicit_groups() {
    for first in [false, true] {
        for second in [false, true] {
            for third in [false, true] {
                let first_expression = value(first).is_true();
                let second_expression = value(second).is_true();
                let third_expression = value(third).is_true();
                let app = app(vec![
                    (
                        "or_then_and",
                        first_expression
                            .clone()
                            .or(second_expression.clone())
                            .and(third_expression.clone()),
                    ),
                    (
                        "or_group",
                        first_expression
                            .clone()
                            .or(all([second_expression.clone(), third_expression.clone()])),
                    ),
                    (
                        "and_then_or",
                        first_expression
                            .clone()
                            .and(second_expression.clone())
                            .or(third_expression.clone()),
                    ),
                    (
                        "and_group",
                        first_expression
                            .clone()
                            .and(any([second_expression.clone(), third_expression.clone()])),
                    ),
                    (
                        "negated",
                        !first_expression.and(any([second_expression, third_expression])),
                    ),
                    ("empty_all", all([])),
                    ("empty_any", any([])),
                ]);

                app.get(PAGE).await.assert_inertia().equals(
                    "page.schema.0.schema.3.props",
                    json!({
                        "or_then_and": (first || second) && third,
                        "or_group": first || (second && third),
                        "and_then_or": (first && second) || third,
                        "and_group": first && (second || third),
                        "negated": !(first && (second || third)),
                        "empty_all": true, "empty_any": false,
                    }),
                );
            }
        }
    }
}

#[laravel::test]
async fn chained_copies_leave_the_original_expression_and_repeated_renders_unchanged() {
    let original = state("first").is(state("second"));
    let app = app(vec![
        ("original", original.clone()),
        (
            "and",
            original.clone().and(state("first").is(state("other"))),
        ),
        ("or", original.or(state("first").is(state("other")))),
    ]);

    let original_wire = json!({ "eq": [{ "state": "first" }, { "state": "second" }] });
    let other_wire = json!({ "eq": [{ "state": "first" }, { "state": "other" }] });
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.schema.3.props",
            json!({ "original": true, "and": false, "or": true }),
        )
        .equals(
            "page.schema.0.schema.3.expressions.original",
            original_wire.clone(),
        )
        .equals(
            "page.schema.0.schema.3.expressions.and",
            json!({ "all": [original_wire, other_wire] }),
        )
        .equals(
            "page.schema.0.schema.3.expressions.or",
            json!({ "any": [original_wire, other_wire] }),
        );

    for (first, original, chained_and, chained_or) in [
        ("free", false, false, true),
        ("neither", false, false, false),
        ("pro", true, false, true),
    ] {
        app.post(METHODS)
            .json(common::update(
                "first",
                &json!({ "first": first, "second": "pro", "other": "free" }),
            ))
            .await
            .assert_ok()
            .assert_json_path(
                "schema.3.props",
                json!({ "original": original, "and": chained_and, "or": chained_or }),
            )
            .assert_json_path("schema.3.expressions.original", original_wire.clone());
    }
}

#[laravel::test]
async fn generic_receivers_count_only_boolean_true_in_logic() {
    let text = when(value(true).is_true(), "true", "false");
    let number = switch(value("pro"), 0, [case("pro", 1)]);
    let app = app(vec![
        ("text_and", text.clone().and(value(true).is_true())),
        ("text_or_false", text.clone().or(value(false).is_true())),
        ("text_or_true", text.clone().or(value(true).is_true())),
        ("not_text", !text),
        ("number_and", number.clone().and(value(true).is_true())),
        ("number_or", number.or(value(false).is_true())),
        (
            "boolean_and",
            when(value(true).is_true(), true, false).and(value(true).is_true()),
        ),
    ]);

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.3.props",
        json!({
            "text_and": false, "text_or_false": false, "text_or_true": true,
            "not_text": true, "number_and": false, "number_or": false, "boolean_and": true,
        }),
    );
}
