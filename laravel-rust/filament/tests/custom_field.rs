//! A custom field built only from the crate's public API, as an app's or a third-party crate's
//! would be, gets every field's powers: shared props, hiding, validation, value
//! conversion, hooks, live updates, methods and startup checks.

use crate::common;

use std::collections::BTreeMap;
use std::sync::{Arc, Mutex};

use filament::expression;
use filament::forms::{
    BoxFuture, Field, FieldBase, FieldName, Form, Repeater, ResolvedField, Select, TextInput,
};
use filament::infolists::TextEntry;
use filament::props::{Prop, Props};
use filament::schemas::{Component, CustomComponent, Method, Modal, Text};
use filament::{Attribute, Attributes, Context, Page, Panel, Schema};
use laravel::Enum;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission, Submitted};

/// A field that holds a number of stars.
#[derive(Clone, Debug)]
struct Rating {
    field: FieldBase,
    stars: Prop<u64>,
}

filament::field_builders!(Rating);

impl Rating {
    fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("rating", name),
            stars: Prop::fixed(5),
        }
    }

    fn stars(mut self, stars: impl Into<Prop<u64>>) -> Self {
        self.stars = stars.into();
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

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(Props::new().prop("stars", &self.stars, context))
    }

    fn browser_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(whole(&value).map_or(value, Value::from)) })
    }

    fn submitted_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(whole(&value).map_or(Value::Null, Value::from)) })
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
                async move {
                    Ok(
                        json!({ "text": format!("{value} of {} stars", stars.resolve(&context).await?) }),
                    )
                }
            }),
        )])
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        match self.stars.value() {
            Some(0) => Err(vec!["it has stars(0), which shows no stars".to_owned()]),
            _ => Ok(()),
        }
    }
}

fn form(submitted: &Submitted) -> Form {
    submitted.form().schema((
        Select::new("scale")
            .options([("5", "Five"), ("10", "Ten")])
            .default("5")
            .live(true),
        Rating::new("score")
            .required(true)
            .label("Score")
            .live_on_blur(true)
            .stars(|context: Context| async move {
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
        TextInput::new("summary"),
        Rating::new("bonus")
            .column_span_full()
            .column_start(2)
            .column_order(|context: Context| async move {
                Ok(if context.get("scale") == "10" { -1 } else { 0 })
            })
            .grid_container(true)
            .hidden(|context: Context| async move {
                Ok(context.get_string("scale").as_deref() != Some("10"))
            }),
    ))
}

fn state(values: Value) -> Value {
    common::holding(
        json!({ "scale": "5", "score": null, "summary": "", "bonus": null }),
        values,
    )
}

#[laravel::test]
async fn a_custom_field_can_supply_fixed_and_contextual_default_actions() {
    let mut fixed = Rating::new("quality").surface("help", Modal::new().heading("Quality scale"));
    fixed
        .base_mut()
        .default_actions(|_| async { Err(laravel::Error::msg("replaced defaults ran")) });
    fixed.base_mut().default_actions([
        ("help", Modal::new().heading("Scale")),
        ("notes", Modal::new().heading("Notes")),
    ]);
    let mut dynamic = Rating::new("price");
    dynamic
        .base_mut()
        .default_actions([("removed", Modal::new())]);
    dynamic
        .base_mut()
        .default_actions(|context: Context| async move {
            let scale = context.get("scale");
            Ok(BTreeMap::from([
                ("help".to_owned(), Modal::new().heading("Scale")),
                (
                    "notes".to_owned(),
                    Modal::new().heading(format!("Out of {scale}")),
                ),
            ]))
        });
    let app = common::form_app(Form::new("settings").schema((
        fixed,
        dynamic.surface("help", Modal::new().heading("Price scale")),
        TextInput::new("scale").integer().default("5"),
    )));
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.surfaces.help.props.heading",
            "Quality scale",
        )
        .equals(
            "page.schema.0.schema.0.surfaces.notes.props.heading",
            "Notes",
        )
        .equals(
            "page.schema.0.schema.1.surfaces.help.props.heading",
            "Price scale",
        )
        .equals(
            "page.schema.0.schema.1.surfaces.notes.props.heading",
            "Out of 5",
        )
        .missing("page.schema.0.schema.1.surfaces.removed");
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
                "live": { "onBlur": true, "debounce": null },
                "stars": 5,
            }),
        )
        .equals("page.schema.0.schema.3.hidden", true)
        .missing("page.schema.0.schema.3.columnSpan")
        .missing("page.schema.0.schema.3.columnStart")
        .missing("page.schema.0.schema.3.columnOrder")
        .missing("page.schema.0.schema.3.gridContainer")
        .equals("page.schema.0.schema.3.props", json!({}));

    // Its own props follow the form's state, as Filament's fields' do.
    app.post(METHODS)
        .json(common::update("scale", &state(json!({ "scale": "10" }))))
        .await
        .assert_ok()
        .assert_json_path("schema.3.columnSpan", json!({ "default": "full" }))
        .assert_json_path("schema.3.columnStart", json!({ "lg": 2 }))
        .assert_json_path("schema.3.columnOrder", json!({ "lg": -1 }))
        .assert_json_path("schema.3.gridContainer", true)
        .assert_json_path("schema.1.props.stars", 10);
}

#[laravel::test]
async fn custom_fields_and_components_replace_and_clear_ids_without_changing_keys() {
    let app = common::form_app(
        Form::new("settings")
            .id("removed")
            .without_id()
            .id("ratings")
            .schema((
                Rating::new("score")
                    .id(|_: Context| async {
                        Err::<String, _>(laravel::Error::msg("replaced id ran"))
                    })
                    .id("<ra>\0\x1f ti\tng\"'`\x7f-é")
                    .extra_input_attributes([("id", "overridden")])
                    .extra_attributes([("id", "outer")]),
                Rating::new("bonus")
                    .extra_input_attributes([("id", "fallback")])
                    .id("removed")
                    .without_id(),
                CustomComponent::new("note", ())
                    .id("old")
                    .id(|_: Context| async { Ok("<new>".to_owned()) }),
                TextEntry::new("summary").id(" \t<>"),
            )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.extraAttributes.id", "ratings")
        .equals("page.schema.0.schema.0.key", "settings.score")
        .equals("page.schema.0.schema.0.props.name", "score")
        .equals(
            "page.schema.0.schema.0.props.extraInputAttributes.id",
            "rating-é",
        )
        .equals("page.schema.0.schema.0.props.extraAttributes.id", "outer")
        .equals(
            "page.schema.0.schema.1.props.extraInputAttributes.id",
            "fallback",
        )
        .equals("page.schema.0.schema.2.props.extraAttributes.id", "new")
        .missing("page.schema.0.schema.3.props.extraAttributes");
}

#[laravel::test]
async fn slot_alignment_accepts_fixed_content_and_preserves_layout_in_a_callback() {
    let app = common::form_app(
        Form::new("settings").schema([Rating::new("score")
            .above_label(Schema::start("Stars"))
            .before_content(Schema::center(Text::new("Your score")))
            .below_content(|_: Context| async {
                Ok(Schema::end(Schema::start(["One", "Two"]).columns(2)))
            })]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.0.schemaLayout.alignment",
            "start",
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schemaLayout.alignment",
            "center",
        )
        .equals(
            "page.schema.0.schema.0.schema.2.schemaLayout",
            json!({"alignment":"end", "columns":{"lg":2}}),
        );
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum ReviewAttribute {
    Stars,
}

impl Attributes for ReviewAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new("stars").label("Review stars")
    }
}

#[laravel::test]
async fn a_custom_field_built_from_an_attribute_keeps_it_and_takes_its_label() {
    let rating = filament::forms::from_attribute(ReviewAttribute::Stars, Rating::new);
    assert_eq!(
        rating.base().attribute_case().map(Attribute::name),
        Some("stars")
    );
    common::form_app(Submitted::default().form().schema([rating]))
        .get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.label", "Review stars");
}

#[laravel::test]
async fn a_custom_field_starts_with_its_default_converted_for_the_browser() {
    let app = common::form_app(Form::new("settings").schema([
        Rating::new("score").default(4.0),
        Rating::new("bonus").default(|context: Context| async move {
            Ok(Value::from(context.get_string("missing").map_or(2, |_| 9)))
        }),
        Rating::new("unset"),
    ]));

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.props.state",
        json!({ "score": 4, "bonus": 2, "unset": null }),
    );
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
        .assert_json_path(
            "errors.score",
            "The score field must be between 1 and 5 stars.",
        );

    // The shown rating follows the scale, and the hidden one isn't validated.
    app.post(METHODS)
        .json(common::submit(state(
            json!({ "scale": "10", "score": 7, "bonus": 2 }),
        )))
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
        .json(common::update("score", &state(json!({ "score": 3 }))))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "summary": "Rated 3" }));
    app.post(METHODS)
        .json(common::call(
            "settings.score",
            "describe",
            json!({ "value": 3 }),
            state(json!({ "scale": "10", "score": 3 })),
        ))
        .await
        .assert_ok()
        .assert_json_path("result", json!({ "text": "3 of 10 stars" }));
}

#[laravel::test]
async fn a_custom_fields_problems_stop_the_app() {
    let error = common::configure([Panel::new("admin").pages([Page::new("settings")
        .content([Form::new("settings").schema([Rating::new("score").stars(0)])])])])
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

/// A field whose `browser_state()` records the value of `qty` it reads.
#[derive(Clone, Debug)]
struct Echo {
    field: FieldBase,
    seen: Arc<Mutex<Vec<Value>>>,
}

filament::field_builders!(Echo);

impl Field for Echo {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let dynamic = Prop::<bool>::from(expression::state("qty").is_blank());
            Props::new()
                .prop("required", &dynamic, context)
                .await?
                .prop("highlight", &dynamic, context)
                .await?
                .insert("highlight", false)
                .prop("compact", &dynamic, context)
                .await?
                .prop("compact", &Prop::fixed(false), context)
                .await?
                .prop("empty", &dynamic, context)
                .await
        })
    }

    fn browser_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        self.seen.lock().expect("lock").push(context.get("qty"));
        Box::pin(async move { Ok(value) })
    }

    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        context.set("qty", "changed during conversion");
        Box::pin(async move { Ok(value) })
    }
}

/// A list field that cleans each item as `strip_characters()` and `trim()` configure.
#[derive(Clone, Debug)]
struct Keywords {
    field: FieldBase,
}

filament::field_builders!(Keywords);

impl Field for Keywords {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }

    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let Value::Array(mut items) = value else {
                return Ok(value);
            };
            for item in &mut items {
                if let Value::String(text) = item {
                    self.base().clean_state(context, text).await?;
                }
            }
            Ok(Value::Array(items))
        })
    }
}

#[laravel::test]
async fn a_custom_list_field_cleans_each_item_like_a_built_in_field() {
    let submitted = Submitted::default();
    let keywords = Keywords {
        field: FieldBase::new("keywords", "keywords"),
    }
    .strip_characters("#")
    .trim(true);

    common::form_app(submitted.form().schema([keywords]))
        .post(METHODS)
        .json(common::submit(json!({"keywords": [" #php ", "go"]})))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({"keywords": ["php", "go"]})));
}

#[laravel::test]
async fn a_required_distinct_boolean_needs_a_selection_only_when_it_has_siblings() {
    let primary = Echo {
        field: FieldBase::new("echo", "primary"),
        seen: Arc::default(),
    }
    .required(true)
    .distinct()
    .validation_messages([("distinct.must_be_selected", "Choose a primary contact.")]);
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema([Repeater::new("contacts").schema([primary])]),
    );

    app.post(METHODS)
        .json(common::submit(
            json!({"contacts": ["a"], "contacts.a.primary": false}),
        ))
        .await
        .assert_submitted();
    app.post(METHODS)
        .json(common::submit(json!({
            "contacts": ["a", "b"], "contacts.a.primary": false, "contacts.b.primary": false,
        })))
        .await
        .assert_ok()
        .assert_json_path(
            "errors",
            json!({
                "contacts.a.primary": "Choose a primary contact.",
                "contacts.b.primary": "Choose a primary contact.",
            }),
        );
}

#[laravel::test]
async fn replacing_custom_props_and_merging_shared_props_drop_only_the_overridden_expressions() {
    let echo = Echo {
        field: FieldBase::new("echo", "echo"),
        seen: Arc::default(),
    };
    let app = common::form_app(Form::new("settings").schema([echo]));
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.required", false)
        .equals("page.schema.0.schema.0.props.highlight", false)
        .equals("page.schema.0.schema.0.props.compact", false)
        .equals("page.schema.0.schema.0.props.empty", true)
        .missing("page.schema.0.schema.0.expressions.required")
        .missing("page.schema.0.schema.0.expressions.highlight")
        .missing("page.schema.0.schema.0.expressions.compact")
        .has("page.schema.0.schema.0.expressions.empty");
}

#[laravel::test]
async fn converting_values_a_hook_set_reads_the_fields_before_already_converted() {
    let seen = Arc::default();
    let echo = Echo {
        field: FieldBase::new("echo", "echo"),
        seen: Arc::clone(&seen),
    };
    let app = common::form_app(Submitted::default().form().schema((
        TextInput::new("seed").after_state_updated(|context: Context| async move {
            context.set("qty", 5);
            context.set("echo", "set");
            Ok(())
        }),
        TextInput::new("qty"),
        echo,
    )));

    app.post(METHODS)
        .json(json!({ "component": "settings", "method": "submit", "state": { "seed": "x", "qty": "", "echo": "" }, "updated": ["seed"] }))
        .await
        .assert_submitted();
    assert_eq!(seen.lock().expect("lock").last(), Some(&json!("5")));
}

#[laravel::test]
async fn a_custom_fields_submission_conversion_cannot_change_the_state_its_submit_callback_reads() {
    let submitted = Submitted::default();
    let echo = Echo {
        field: FieldBase::new("echo", "echo"),
        seen: Arc::default(),
    }
    .submit_using(|context: Context, _| async move { Ok(context.get("qty")) });
    let app = common::form_app(submitted.form().schema((TextInput::new("qty"), echo)));

    app.post(METHODS)
        .json(common::submit(json!({ "qty": "5", "echo": "" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "qty": "5", "echo": "5" })));
}

/// A field whose value is a list of tasks, each holding a `title` and a `done` flag.
#[derive(Clone, Debug)]
struct Tasks {
    field: FieldBase,
    schema: Prop<Schema>,
    identity: Option<&'static str>,
}

filament::field_builders!(Tasks);

impl Field for Tasks {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }

    fn item_schema(&self) -> Option<&Prop<Schema>> {
        Some(&self.schema)
    }

    fn item_identity(&self) -> Option<&str> {
        self.identity
    }

    fn item_props<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            Props::new()
                .insert("done", context.get_string("done").as_deref() == Some("yes"))
                .prop::<bool>(
                    "item",
                    &expression::state("title").is("Write").into(),
                    context,
                )
                .await
        })
    }
}

#[laravel::test]
async fn a_custom_field_with_items_sends_props_for_each_item_read_inside_it() {
    let tasks = Tasks {
        field: FieldBase::new("tasks", "tasks"),
        identity: None,
        schema: Prop::fixed(
            Schema::new([TextInput::new("title"), TextInput::new("done")])
                .columns(2)
                .dense(true),
        ),
    }
    .column_span(2)
    .column_span_full();
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(|_| async {
                Ok(json!({ "tasks": [{ "title": "Write", "done": "yes" }, { "title": "Ship", "done": "no" }] }))
            })
            .schema([tasks]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.columnSpan",
            json!({ "default": "full", "lg": 2 }),
        )
        .equals("page.schema.0.schema.0.schema.0.type", "collection-item")
        .missing("page.schema.0.schema.0.schema.0.expressions.item")
        .equals(
            "page.schema.0.schema.0.schema.0.schemaLayout",
            json!({ "columns": { "lg": 2 }, "gap": "compact" }),
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schemaLayout",
            json!({ "columns": { "lg": 2 }, "gap": "compact" }),
        )
        .equals(
            "page.schema.0.schema.0.schema.0.props",
            json!({ "item": "0", "done": true }),
        )
        .equals(
            "page.schema.0.schema.0.schema.1.props",
            json!({ "item": "1", "done": false }),
        );
}

#[laravel::test]
async fn custom_collections_and_plain_repeaters_refresh_only_the_targeted_items() {
    let tasks = Tasks {
        field: FieldBase::new("tasks", "tasks"),
        identity: None,
        schema: Prop::fixed(Schema::new([TextInput::new("title")])),
    };
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("project")
                .live(true)
                .partially_render_components_after_state_updated(|_: Context| async {
                    Ok(vec!["/tasks.a".to_owned(), "/members.b".to_owned()])
                }),
            tasks,
            Repeater::new("members").schema([TextInput::new("name")]),
        )),
    );
    let values = json!({"project":"Design", "tasks":["a"], "members":["b"]});
    let response = app
        .post(METHODS)
        .json(common::update("project", &values))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["nodes"]["settings.tasks.a"]["type"],
        "collection-item"
    );
    assert_eq!(
        response["nodes"]["settings.members.b"]["type"],
        "repeater-item"
    );
    assert_eq!(common::rendered_keys(&response).len(), 2);
}

#[laravel::test]
async fn a_custom_identity_is_a_literal_item_key_in_browser_state_and_expressions() {
    let tasks = Tasks {
        field: FieldBase::new("tasks", "tasks"),
        identity: Some("@odata.id"),
        schema: Prop::fixed(Schema::new([
            TextEntry::new("saved").state(expression::state("@odata.id").is("Tasks(7)"))
        ])),
    };
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(|_| async { Ok(json!({ "tasks": [{ "@odata.id": "Tasks(7)" }] })) })
            .schema([tasks]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({ "tasks": ["0"], "tasks.0.@odata.id": "Tasks(7)" }),
        )
        .equals(
            "page.schema.0.schema.0.schema.0.props",
            json!({ "item": "0", "done": false }),
        )
        .equals("page.schema.0.schema.0.schema.0.schema.0.props.state", true);
}

#[laravel::test]
async fn an_empty_custom_item_schema_still_submits_a_collection() {
    let submitted = Submitted::default();
    let tasks = Tasks {
        field: FieldBase::new("tasks", "tasks"),
        identity: None,
        schema: Prop::fixed(Schema::default().columns(2)),
    };
    let app = common::form_app(submitted.form().schema((tasks, TextInput::new("note"))));

    app.post(METHODS)
        .json(common::submit(
            json!({ "tasks": ["first", "second"], "note": "Keep" }),
        ))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "tasks": [{}, {}], "note": "Keep" }))
    );
}

/// A field whose items hold one `tag`, optionally as a flat list.
#[derive(Clone, Debug)]
struct Tags {
    field: FieldBase,
    schema: Prop<Schema>,
    count: Option<Prop<usize>>,
    item_slots: Vec<Component>,
    simple: bool,
}

filament::field_builders!(Tags);

impl Field for Tags {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }

    fn item_schema(&self) -> Option<&Prop<Schema>> {
        Some(&self.schema)
    }

    fn item_kind(&self) -> &'static str {
        "tag-item"
    }

    fn slots(&self, _: &Context, item: Option<(&str, usize, usize)>) -> Vec<Component> {
        item.map_or_else(Vec::new, |_| self.item_slots.clone())
    }

    fn supports_local_items(&self) -> bool {
        true
    }

    fn default_item_count(&self) -> Option<&Prop<usize>> {
        self.count.as_ref()
    }

    fn simple_item(&self) -> Option<&str> {
        self.simple.then_some("tag")
    }
}

#[laravel::test]
async fn undeclared_item_slot_collections_in_real_or_template_rows_defer_local_edits() {
    let tags = Tags {
        field: FieldBase::new("tags", "tags"),
        schema: Prop::fixed(Schema::new([TextInput::new("tag")])),
        count: Some(Prop::fixed(0)),
        item_slots: vec![Repeater::new("references").into()],
        simple: false,
    };
    for (field, state) in [
        (tags.clone(), json!({"tags": [], "orders": []})),
        (
            tags.default(json!([{"tag": "news"}]))
                .fill_using(|_, value| async move { Ok(value) }),
            json!({"tags": ["0"], "tags.0.tag": "news", "tags.0.references": ["0"], "orders": []}),
        ),
    ] {
        common::form_app(
            Form::new("settings").schema((field, Repeater::new("orders").default_items(0))),
        )
        .get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state", state)
        .missing("page.schema.0.props.localItems");
    }
}

#[laravel::test]
async fn a_nested_custom_collection_uses_only_fixed_counts_for_local_additions() {
    let tags = Tags {
        field: FieldBase::new("tags", "tags"),
        schema: Prop::fixed(Schema::new([TextInput::new("tag").default("Featured")])),
        count: Some(Prop::fixed(2)),
        item_slots: Vec::new(),
        simple: false,
    };
    for (field, mode, defaults) in [
        (
            Tags {
                count: None,
                ..tags.clone()
            },
            "create",
            None,
        ),
        (tags.clone(), "create", Some(2)),
        (
            Tags {
                count: Some(Prop::from(|_: Context| async { Ok(2) })),
                ..tags.clone()
            },
            "copy",
            None,
        ),
        (tags.clone().default(json!([{"tag": "news"}])), "copy", None),
    ] {
        let app = common::form_app(
            Form::new("settings").schema([Repeater::new("posts").default_items(0).schema([field])]),
        );
        let mut nested = json!({"limit": 100, "mode": "create"});
        if let Some(count) = defaults {
            nested["defaultItems"] = json!(count);
        }
        app.get(PAGE).await.assert_inertia().equals(
            "page.schema.0.props.localItems.fields",
            json!({"posts": {"limit": 100, "mode": mode}, "posts.__fi__.tags": nested}),
        );
    }

    let transformed = tags.clone().fill_using(|_, value| async move { Ok(value) });
    assert_eq!(transformed.local_default_item_count(), None);

    let simple = Tags {
        simple: true,
        ..tags
    };
    for (field, state) in [
        (
            simple.clone().default(json!(["news"])),
            json!({
                "posts": ["0"], "posts.0.tags": ["0"], "posts.0.tags.0.tag": "news"
            }),
        ),
        (
            simple,
            json!({
                "posts": ["0"], "posts.0.tags": ["0", "1"],
                "posts.0.tags.0.tag": null, "posts.0.tags.1.tag": null
            }),
        ),
    ] {
        common::form_app(Form::new("settings").schema([Repeater::new("posts").schema([field])]))
            .get(PAGE)
            .await
            .assert_inertia()
            .equals("page.schema.0.props.localItems.fields.posts.mode", "copy")
            .equals("page.schema.0.props.state", state);
    }
}

#[laravel::test]
async fn a_custom_field_with_simple_items_fills_and_submits_a_flat_list() {
    let tags = Tags {
        field: FieldBase::new("tags", "tags"),
        schema: Prop::fixed(Schema::new([TextInput::new("tag")])),
        count: None,
        item_slots: Vec::new(),
        simple: true,
    };
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "tags": ["news", "rust"] })) })
            .schema([tags]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.0.type", "tag-item")
        .equals(
            "page.schema.0.props.state",
            json!({ "tags": ["0", "1"], "tags.0.tag": "news", "tags.1.tag": "rust" }),
        );
    app.post(METHODS)
        .json(common::submit(
            json!({ "tags": ["1", "0"], "tags.0.tag": "news", "tags.1.tag": "go" }),
        ))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "tags": ["go", "news"] })));
}
