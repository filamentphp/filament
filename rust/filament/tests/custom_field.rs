//! A custom field built only from the crate's public API, as an app's or a third-party crate's
//! would be, gets every field's powers: shared props, hiding, validation, value
//! conversion, hooks, live updates, methods and startup checks.

mod common;

use std::collections::BTreeMap;

use common::{METHODS, PAGE, Submission, Submitted};
use filament::forms::{BoxFuture, Field, FieldBase, Prop, ResolvedField, Select, TextInput};
use filament::schema::{Component, Method};
use filament::{Context, Page, Panel};
use laravel::testing::prelude::*;
use serde::Deserialize;
use serde_json::Value;

/// A field that holds a number of stars.
#[derive(Clone, Debug)]
struct Rating {
    field: FieldBase,
    stars: Prop<u64>,
}

filament::field_builders!(Rating);

impl Rating {
    fn new(name: &str) -> Self {
        Self {
            field: FieldBase::new("rating", name),
            stars: Prop::fixed(5),
        }
    }

    fn stars(mut self, stars: u64) -> Self {
        self.stars = Prop::fixed(stars);
        self
    }

    fn stars_using<F, Fut>(mut self, stars: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<u64>> + Send + 'static,
    {
        self.stars = Prop::using(stars);
        self
    }
}

/// `value` as a whole number, however JSON holds it, such as `4.0`.
fn whole(value: &Value) -> Option<u64> {
    value.as_u64().or_else(|| {
        value
            .as_f64()
            .filter(|number| number.fract() == 0.0)
            .and_then(|number| format!("{number:.0}").parse().ok())
    })
}

impl Field for Rating {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(json!({ "stars": self.stars.resolve(context).await? })) })
    }

    fn browser_state(&self, value: Value) -> Value {
        whole(&value).map_or(value, Value::from)
    }

    fn submitted_state(&self, value: Value) -> Value {
        whole(&value).map_or(Value::Null, Value::from)
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            if value.is_null() {
                return Ok(field.required_error(value));
            }

            let stars = self.stars.resolve(context).await?;

            Ok(match whole(value) {
                Some(number) if (1..=stars).contains(&number) => None,
                _ => Some(format!(
                    "The {} field must be between 1 and {stars} stars.",
                    field.validation_label()
                )),
            })
        })
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        #[derive(Deserialize)]
        struct Describe {
            value: u64,
        }

        let stars = self.stars.clone();

        BTreeMap::from([(
            "describe".to_owned(),
            Method::new(move |context: Context, Describe { value }: Describe| {
                let stars = stars.clone();
                async move { Ok(json!({ "text": format!("{value} of {} stars", stars.resolve(&context).await?) })) }
            }),
        )])
    }

    fn problems(&self) -> Vec<String> {
        match self.stars.value() {
            Some(0) => vec!["it has stars(0), which shows no stars".to_owned()],
            _ => Vec::new(),
        }
    }
}

fn form(submitted: &Submitted) -> filament::forms::Form {
    submitted.form().schema([
        Component::from(
            Select::new("scale")
                .options([("5", "Five"), ("10", "Ten")])
                .default("5")
                .live(),
        ),
        Component::from(
            Rating::new("score")
                .required()
                .label("Score")
                .live_on_blur()
                .stars_using(|context: Context| async move {
                    Ok(if context.get_string("scale").as_deref() == Some("10") {
                        10
                    } else {
                        5
                    })
                })
                .after_state_updated(|context: Context| async move {
                    context.set("summary", format!("Rated {}", context.get("score")));
                    Ok(())
                }),
        ),
        Component::from(TextInput::new("summary")),
        Component::from(
            Rating::new("bonus").hidden_using(|context: Context| async move {
                Ok(context.get_string("scale").as_deref() != Some("10"))
            }),
        ),
    ])
}

fn state(values: Value) -> Value {
    common::holding(
        json!({ "scale": "5", "score": null, "summary": "", "bonus": null }),
        values,
    )
}

#[laravel::test]
async fn a_custom_field_renders_with_every_fields_props_and_its_own() {
    let app = common::form_app(form(&Submitted::default()));

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.1.type", "rating")
        .equals("page.schema.0.schema.1.key", "settings.score")
        .equals(
            "page.schema.0.schema.1.props",
            json!({
                "name": "score",
                "label": "Score",
                "helperText": null,
                "required": true,
                "disabled": false,
                "afterStateUpdated": true,
                "live": { "onBlur": true, "debounce": null },
                "stars": 5,
            }),
        )
        // Hidden like any field: in its place, without props.
        .equals("page.schema.0.schema.3.hidden", true)
        .equals("page.schema.0.schema.3.props", json!({}));

    // Its own props follow the form's state, as Filament's fields' do.
    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": state(json!({ "scale": "10" })), "updated": ["scale"] }))
        .await
        .assert_ok()
        .assert_json_path("schema.1.props.stars", 10);
}

#[laravel::test]
async fn a_custom_field_validates_and_converts_its_value() {
    let submitted = Submitted::default();
    let app = common::form_app(form(&submitted));

    app.post(METHODS)
        .json(common::submit(state(json!({}))))
        .await
        .assert_json_path("errors.score", "The score field is required.");
    app.post(METHODS)
        .json(common::submit(state(json!({ "score": 7 }))))
        .await
        .assert_json_path("errors.score", "The score field must be between 1 and 5 stars.");

    // The shown rating follows the scale, and the hidden one isn't validated.
    app.post(METHODS)
        .json(common::submit(state(json!({ "scale": "10", "score": 7, "bonus": 2 }))))
        .await
        .assert_submitted();
    app.post(METHODS)
        .json(common::submit(state(json!({ "score": 3, "bonus": 99 }))))
        .await
        .assert_submitted();
    app.post(METHODS)
        .json(common::submit(state(json!({ "score": 7.5 }))))
        .await
        .assert_errors(&["score"]);

    app.post(METHODS)
        .json(common::submit(state(json!({ "score": 4.0 }))))
        .await
        .assert_submitted();
    assert_eq!(submitted.get().expect("submitted")["score"], json!(4));
}

#[laravel::test]
async fn a_custom_field_runs_its_hook_and_its_methods() {
    let app = common::form_app(form(&Submitted::default()));

    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "state": state(json!({ "score": 3 })), "updated": ["score"] }))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "summary": "Rated 3" }));
    app.post(METHODS)
        .json(json!({
            "component": "settings.score",
            "method": "describe",
            "arguments": { "value": 3 },
            "state": state(json!({ "scale": "10", "score": 3 })),
        }))
        .await
        .assert_ok()
        .assert_json_path("result", json!({ "text": "3 of 10 stars" }));
}

#[laravel::test]
async fn a_custom_fields_problems_stop_the_app() {
    let error = common::configure([Panel::new("admin")
        .pages([Page::new("settings")
            .schema([filament::forms::Form::new("settings").schema([Rating::new("score").stars(0)])])])])
    .create()
    .boot()
    .await
    .expect_err("booting fails")
    .to_string();

    assert!(
        error.ends_with(
            r#"panel "admin", page "settings", form "settings", field "score": it has stars(0), which shows no stars"#
        ),
        "{error}"
    );
}
