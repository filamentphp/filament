//! Application rules from `rules()`, and `validation_attribute()`, `validation_messages()` and
//! `validated()`, which change how a field validates and what its messages say.

use crate::common;

use std::collections::BTreeMap;
use std::future;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::Context;
use filament::forms::{
    BoxFuture, Field, FieldBase, Form, Repeater, ResolvedField, Select, TextInput,
};
use filament::props::Props;
use filament::schemas::Section;
use laravel::testing::prelude::*;
use laravel::time::civil::date;
use laravel::validation::{Field as RuleField, InvalidInput, Rule, RuleError, ValidationRule};
use serde_json::Value;

use crate::common::{METHODS, Submission, Submitted};

/// The validation messages of a submission of `form` with `state`, by state path, or `null`
/// once it submitted.
async fn errors(form: Form, state: Value) -> Value {
    common::form_app(form)
        .post(METHODS)
        .json(common::submit(state))
        .await
        .assert_ok()
        .json()["errors"]
        .clone()
}

fn username() -> TextInput {
    TextInput::new("username")
        .required(true)
        .max_length(20)
        .rules([Rule::alpha_dash().message("Use letters, numbers, dashes or underscores.")])
        .validation_attribute("login name")
}

#[laravel::test]
async fn a_rule_runs_after_the_built_in_validation_passes() {
    let form = || Submitted::default().form().schema([username()]);

    assert_eq!(
        errors(form(), json!({ "username": "a b!" })).await,
        json!({ "username": "Use letters, numbers, dashes or underscores." })
    );
    // The built-in limit fails first, so the rule doesn't run, and its message names the attribute.
    assert_eq!(
        errors(
            form(),
            json!({ "username": "far too long for a login name" })
        )
        .await,
        json!({ "username": "The login name field must not be greater than 20 characters." })
    );
    assert_eq!(
        errors(form(), json!({ "username": "" })).await,
        json!({ "username": "The login name field is required." })
    );

    let submitted = Submitted::default();
    common::form_app(submitted.form().schema([username()]))
        .post(METHODS)
        .json(common::submit(json!({ "username": "taylor-otwell" })))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "username": "taylor-otwell" }))
    );
}

#[laravel::test]
async fn validation_messages_replace_built_in_messages_without_changing_the_label() {
    let form = || {
        Submitted::default().form().schema((
            TextInput::new("nickname")
                .required(true)
                .max_length(3)
                .validation_attribute("handle")
                .validation_messages([
                    ("required", "We need your :attribute."),
                    ("max", "Keep your :attribute to :max characters."),
                ]),
            Select::new("country")
                .options([("fr", "France")])
                .validation_attribute("home country"),
            TextInput::new("website")
                .url()
                .validation_messages([("url", "Link to a website.")]),
            TextInput::new("price")
                .numeric()
                .min_value(5)
                .step(0.5)
                .validation_messages([("multiple_of", "Charge :min plus steps of :step.")]),
        ))
    };

    assert_eq!(
        errors(
            form(),
            json!({ "nickname": "", "country": "xx", "website": "nope", "price": 5.2 })
        )
        .await,
        json!({
            "nickname": "We need your handle.",
            "country": "The selected home country is invalid.",
            "website": "Link to a website.",
            "price": "Charge 5 plus steps of 0.5.",
        })
    );
    assert_eq!(
        errors(form(), json!({ "nickname": "Taylor" })).await["nickname"],
        "Keep your handle to 3 characters."
    );

    let page = common::form_app(form()).get(common::PAGE).await;
    assert!(
        page.text().contains(r#""label":"Nickname""#),
        "the label changed: {}",
        page.text()
    );
}

#[laravel::test]
async fn a_rules_callback_reads_the_forms_state() {
    let form = || {
        Submitted::default().form().schema([
            TextInput::new("plan"),
            TextInput::new("seats").rules(|context: Context| async move {
                Ok(if context.get_string("plan").as_deref() == Some("team") {
                    vec![Rule::required()]
                } else {
                    Vec::new()
                })
            }),
        ])
    };

    assert_eq!(
        errors(form(), json!({ "plan": "team", "seats": "" })).await,
        json!({ "seats": "The seats field is required." })
    );
    assert_eq!(
        errors(form(), json!({ "plan": "solo", "seats": "" })).await,
        Value::Null
    );
}

#[laravel::test]
async fn shortcut_paths_resolve_relative_to_the_container_up_a_level_and_from_the_form() {
    let form = || {
        Submitted::default().form().schema((
            TextInput::new("type"),
            TextInput::new("email"),
            TextInput::new("backupEmail"),
            Section::new("Billing")
                .key("billing")
                .state_path("billing")
                .schema(vec![
                    TextInput::new("email"),
                    TextInput::new("company").required_if("../type", "business"),
                    TextInput::new("contact_email").different("/email"),
                    TextInput::new("confirmation").same("email"),
                    TextInput::new("reply_to").same("../backupEmail"),
                ]),
        ))
    };

    // The root's and the section's emails differ, so each rule fails only when it reads the
    // right one.
    assert_eq!(
        errors(
            form(),
            json!({
                "type": "business", "email": "root@example.com",
                "billing.email": "billing@example.com", "billing.company": "",
                "billing.contact_email": "root@example.com",
                "billing.confirmation": "root@example.com",
                "backupEmail": "backup@example.com", "billing.reply_to": "other@example.com",
            }),
        )
        .await,
        json!({
            "billing.company": "The company field is required when type is business.",
            "billing.contact_email": "The contact email field and email must be different.",
            "billing.confirmation": "The confirmation field must match email.",
            "billing.reply_to": "The reply to field must match backup email.",
        })
    );
    assert_eq!(
        errors(
            form(),
            json!({
                "type": "personal", "email": "root@example.com",
                "billing.email": "billing@example.com", "billing.company": "",
                "billing.contact_email": "billing@example.com",
                "billing.confirmation": "billing@example.com",
                "backupEmail": "backup@example.com", "billing.reply_to": "backup@example.com",
            }),
        )
        .await,
        Value::Null
    );
}

#[laravel::test]
async fn validation_messages_replace_a_shortcuts_message_by_its_rule_name() {
    let form = Submitted::default()
        .form()
        .schema([TextInput::new("username")
            .alpha_dash()
            .starts_with(["user_"])
            .validation_messages([("starts_with", "Start :attribute with user_.")])]);

    assert_eq!(
        errors(form, json!({ "username": "admin" })).await,
        json!({ "username": "Start username with user_." })
    );
}

#[laravel::test]
async fn date_shortcuts_compare_with_a_field_or_a_fixed_date() {
    let form = || {
        Submitted::default().form().schema([
            TextInput::new("starts_on").after_or_equal(date(2027, 1, 1)),
            TextInput::new("ends_on").after("starts_on"),
            TextInput::new("paid_at").before(date(2027, 1, 1)),
        ])
    };

    assert_eq!(
        errors(
            form(),
            json!({ "starts_on": "2026-12-31", "ends_on": "2026-12-30", "paid_at": "2027-01-01T00:00:00Z" }),
        )
        .await,
        json!({
            "starts_on": "The starts on field must be a date after or equal to 2027-01-01.",
            "ends_on": "The ends on field must be a date after starts on.",
            "paid_at": "The paid at field must be a date before 2027-01-01.",
        })
    );
    // A value that isn't a date fails the rule, with its own message.
    assert_eq!(
        errors(
            form(),
            json!({ "starts_on": "soon", "paid_at": "yesterday" })
        )
        .await,
        json!({
            "starts_on": "The starts on field must be a date after or equal to 2027-01-01.",
            "paid_at": "The paid at field must be a date before 2027-01-01.",
        })
    );
    assert_eq!(
        errors(
            form(),
            json!({ "starts_on": "2027-01-01", "ends_on": "2027-01-02", "paid_at": "2026-12-31T23:59:59Z" }),
        )
        .await,
        Value::Null
    );
}

#[laravel::test]
async fn date_shortcuts_compare_with_a_date_a_closure_works_out() {
    let form = || {
        Submitted::default().form().schema([
            TextInput::new("plan"),
            TextInput::new("starts_on").after(|context: Context| async move {
                Ok(if context.get("plan") == "early" {
                    date(2026, 1, 1)
                } else {
                    date(2027, 1, 1)
                })
            }),
        ])
    };

    assert_eq!(
        errors(
            form(),
            json!({ "plan": "standard", "starts_on": "2026-06-01" })
        )
        .await,
        json!({ "starts_on": "The starts on field must be a date after 2027-01-01." })
    );
    assert_eq!(
        errors(
            form(),
            json!({ "plan": "early", "starts_on": "2026-06-01" })
        )
        .await,
        Value::Null
    );
}

#[laravel::test]
async fn one_multiple_of_message_words_the_step_check_and_the_shortcut() {
    let message = [("multiple_of", "Use steps of :value.")];
    let form = Submitted::default().form().schema([
        TextInput::new("price")
            .numeric()
            .step(0.5)
            .validation_messages(message),
        TextInput::new("seats")
            .multiple_of(4)
            .validation_messages(message),
    ]);

    assert_eq!(
        errors(form, json!({ "price": 1.2, "seats": "6" })).await,
        json!({ "price": "Use steps of 0.5.", "seats": "Use steps of 4." })
    );
}

#[laravel::test]
async fn one_of_and_not_one_of_check_each_value_of_a_multiple_select() {
    let form = || {
        let options = [("a", "A"), ("b", "B"), ("c", "C")];
        Submitted::default().form().schema([
            Select::new("tags")
                .multiple(true)
                .options(options)
                .one_of(["a", "b"]),
            Select::new("labels")
                .multiple(true)
                .options(options)
                .not_one_of(["c"]),
        ])
    };

    assert_eq!(
        errors(form(), json!({ "tags": ["a", "c"], "labels": ["a", "c"] })).await,
        json!({
            "tags": "The selected tags is invalid.",
            "labels": "The selected labels is invalid.",
        })
    );
    assert_eq!(
        errors(form(), json!({ "tags": ["a", "b"], "labels": ["a", "b"] })).await,
        Value::Null
    );
    assert_eq!(
        errors(form(), json!({ "tags": [], "labels": [] })).await,
        Value::Null
    );

    // A blank item is a value: `one_of()` rejects it, as Laravel's `in` does, even when the
    // select offers it.
    let blank_option = || {
        Submitted::default().form().schema([Select::new("kinds")
            .multiple(true)
            .options([("", "None"), ("a", "A")])
            .one_of(["a"])])
    };
    assert_eq!(
        errors(blank_option(), json!({ "kinds": ["a", ""] })).await,
        json!({ "kinds": "The selected kinds is invalid." })
    );
}

#[laravel::test]
async fn one_of_and_regex_replace_earlier_calls_and_run_before_other_rules() {
    let form = || {
        Submitted::default().form().schema([
            TextInput::new("code")
                .alpha_dash()
                .regex("^x")
                .regex("^[a-z]+$"),
            TextInput::new("status")
                .one_of(["draft"])
                .one_of(["published"]),
        ])
    };

    // The rules bail at the first failure, so the regex runs before `alpha_dash()`.
    assert_eq!(
        errors(form(), json!({ "code": "a b!", "status": "draft" })).await,
        json!({
            "code": "The code field format is invalid.",
            "status": "The selected status is invalid.",
        })
    );
    assert_eq!(
        errors(form(), json!({ "code": "abc", "status": "published" })).await,
        Value::Null
    );
}

#[laravel::test]
async fn distinct_compares_the_same_field_in_the_repeaters_other_items() {
    let form = || {
        Submitted::default().form().schema((
            TextInput::new("email").distinct(),
            Repeater::new("members").schema((
                Section::new("Contact")
                    .state_path("contact")
                    .schema([TextInput::new("email").distinct()]),
                Select::new("roles")
                    .multiple(true)
                    .options([
                        ("admin", "Admin"),
                        ("editor", "Editor"),
                        ("viewer", "Viewer"),
                    ])
                    .distinct()
                    .validation_messages([("distinct", "Each role belongs to one member.")]),
            )),
        ))
    };

    assert_eq!(
        errors(
            form(),
            json!({
                "email": "a@example.com",
                "members": ["k1", "k2", "k3"],
                "members.k1.contact.email": "a@example.com", "members.k1.roles": ["admin", "editor"],
                "members.k2.contact.email": "b@example.com", "members.k2.roles": ["viewer"],
                "members.k3.contact.email": "a@example.com", "members.k3.roles": ["editor"],
            }),
        )
        .await,
        json!({
            "members.k1.contact.email": "The email field has a duplicate value.",
            "members.k1.roles": "Each role belongs to one member.",
            "members.k3.contact.email": "The email field has a duplicate value.",
            "members.k3.roles": "Each role belongs to one member.",
        })
    );
    assert_eq!(
        errors(
            form(),
            json!({
                "email": "a@example.com",
                "members": ["k1", "k2"],
                "members.k1.contact.email": "a@example.com", "members.k1.roles": ["admin"],
                "members.k2.contact.email": "", "members.k2.roles": [],
            }),
        )
        .await,
        Value::Null
    );
}

#[laravel::test]
async fn a_rule_inside_a_repeater_item_reads_the_items_siblings() {
    let form = || {
        Submitted::default().form().schema((
            TextInput::new("email"),
            Repeater::new("members").schema([
                TextInput::new("email"),
                TextInput::new("confirm_email")
                    .rules([Rule::same("email").message("The emails must match.")]),
            ]),
        ))
    };

    // The root's email differs from both items', so a rule reading the root would fail both.
    assert_eq!(
        errors(
            form(),
            json!({
                "email": "root@example.com",
                "members": ["k1", "k2"],
                "members.k1.email": "a@example.com", "members.k1.confirm_email": "a@example.com",
                "members.k2.email": "b@example.com", "members.k2.confirm_email": "root@example.com",
            }),
        )
        .await,
        json!({ "members.k2.confirm_email": "The emails must match." })
    );
}

#[laravel::test]
async fn a_typed_handlers_list_indexes_follow_nested_simple_items_but_rules_already_use_keys() {
    let app =
        common::form_app(
            Form::new("settings")
                .schema([Repeater::new("rows").simple(
                    Repeater::new("meta.cells").simple(
                        TextInput::new("contact.name")
                            .rules([Rule::min_length(2).message("Too short.")]),
                    ),
                )])
                .submit_using(|_, rows: BTreeMap<String, Vec<Vec<String>>>| async move {
                    assert_eq!(rows["rows"][0][1], "Second");
                    Err::<(), _>(InvalidInput::new().with("rows.0.1", "Taken.").into())
                }),
        );
    let mut state = json!({
        "rows":["row"], "rows.row.meta.cells":["1", "0"],
        "rows.row.meta.cells.1.contact.name":"X", "rows.row.meta.cells.0.contact.name":"Second"
    });
    app.post(METHODS)
        .json(common::submit(state.clone()))
        .await
        .assert_ok()
        .assert_json_path(
            "errors",
            json!({"rows.row.meta.cells.1.contact.name":"Too short."}),
        );
    state["rows.row.meta.cells.1.contact.name"] = json!("First");
    app.post(METHODS)
        .json(common::submit(state))
        .await
        .assert_ok()
        .assert_json_path(
            "errors",
            json!({"rows.row.meta.cells.0.contact.name":"Taken."}),
        );
}

#[laravel::test]
async fn two_repeaters_sharing_a_path_submit_the_same_rows_and_keep_their_browser_keys() {
    let app = common::form_app(
        Form::new("settings")
            .schema([
                Repeater::new("members")
                    .key("names")
                    .schema([TextInput::new("name")]),
                Repeater::new("members")
                    .key("emails")
                    .schema([TextInput::new("email")]),
            ])
            .submit_using(|_, values: Value| async move {
                assert_eq!(
                    values,
                    json!({"members":[
                        {"name":"Bob", "email":"bob@example.com"},
                        {"name":"Ann", "email":"ann@example.com"}
                    ]})
                );
                Err::<(), _>(InvalidInput::new().with("members.0.name", "Taken.").into())
            }),
    );
    app.post(METHODS)
        .json(common::submit(json!({
            "members":["1", "0"], "members.1.name":"Bob", "members.0.name":"Ann",
            "members.1.email":"bob@example.com", "members.0.email":"ann@example.com"
        })))
        .await
        .assert_ok()
        .assert_json_path("errors", json!({"members.1.name":"Taken."}));
}

#[laravel::test]
async fn excluded_lists_and_noncanonical_positions_never_target_matching_browser_keys() {
    for (submitted, position) in [(false, "0"), (true, "00"), (true, "+0")] {
        let app = common::form_app(
            Form::new("settings")
                .schema([Repeater::new("members")
                    .submitted(submitted)
                    .schema([TextInput::new("name")])])
                .submit_using(move |_, values: Value| async move {
                    assert_eq!(values.get("members").is_some(), submitted);
                    Err::<(), _>(
                        InvalidInput::new()
                            .with(format!("members.{position}.name"), "Taken.")
                            .into(),
                    )
                }),
        );
        app.post(METHODS)
            .json(common::submit(json!({
                "members":["second","0"], "members.second.name":"Grace", "members.0.name":"Ada"
            })))
            .await
            .assert_ok()
            .assert_exact_json(json!({"result":null,"formErrors":["Taken."]}));
    }
}

#[laravel::test]
async fn a_list_transform_that_changes_order_keeps_handler_errors_off_unrelated_rows() {
    for reverse in [false, true] {
        let app = common::form_app(
            Form::new("settings")
                .schema([Repeater::new("members")
                    .schema([TextInput::new("name")])
                    .submit_using(move |_, mut items: Value| async move {
                        if reverse {
                            items.as_array_mut().expect("list").reverse();
                        }
                        Ok(items)
                    })])
                .submit_using(|_, _: Value| async {
                    Err::<(), _>(InvalidInput::new().with("members.0.name", "Taken.").into())
                }),
        );
        let body = app
            .post(METHODS)
            .json(common::submit(json!({
                "members":["second","0"], "members.second.name":"Grace", "members.0.name":"Ada"
            })))
            .await
            .assert_ok()
            .json();
        if reverse {
            assert_eq!(body["formErrors"], json!(["Taken."]));
            assert!(body.get("errors").is_none());
        } else {
            assert_eq!(body["errors"], json!({"members.second.name":"Taken."}));
            assert!(body.get("formErrors").is_none());
        }
    }
}

/// Rejects the value `admin`.
struct NotAdmin;

impl ValidationRule for NotAdmin {
    fn validate(
        &self,
        field: &RuleField<'_>,
    ) -> impl Future<Output = Result<(), RuleError>> + Send {
        future::ready(match field.value.and_then(|value| value.as_str()) {
            Some("admin") => Err(field.reject(":attribute can't be admin.")),
            _ => Ok(()),
        })
    }
}

#[laravel::test]
async fn a_custom_rule_names_the_field_by_its_validation_label() {
    let form = || {
        Submitted::default()
            .form()
            .schema([Repeater::new("members").schema([TextInput::new("code")
                .label("Code")
                .rules([Rule::custom(NotAdmin)])])])
    };

    assert_eq!(
        errors(
            form(),
            json!({ "members": ["k1"], "members.k1.code": "admin" })
        )
        .await,
        json!({ "members.k1.code": "code can't be admin." })
    );
}

#[laravel::test]
async fn validated_false_skips_validation_of_a_field_left_out_of_the_submission() {
    let form = || {
        Submitted::default().form().schema([
            TextInput::new("token")
                .submitted(false)
                .validated(false)
                .required(true)
                .rules([Rule::min_length(10)]),
            TextInput::new("pin")
                .submitted(false)
                .rules([Rule::min_length(4)]),
            TextInput::new("name").validated(false).required(true),
        ])
    };

    assert_eq!(
        errors(form(), json!({ "token": "", "pin": "12", "name": "" })).await,
        json!({
            "pin": "The pin field must be at least 4 characters.",
            "name": "The name field is required.",
        })
    );
}

#[laravel::test]
async fn scalar_fields_exclude_their_slot_fields_even_at_sibling_paths() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema(vec![
            TextInput::new("locked")
                .disabled(true)
                .after_label(TextInput::new("code").submitted_when_disabled(true)),
            TextInput::new("hidden")
                .hidden(true)
                .above_content(TextInput::new("secret").submitted_when_hidden(true)),
            TextInput::new("skipped")
                .submitted(false)
                .validated(false)
                .below_content(TextInput::new("required").required(true)),
            TextInput::new("name"),
        ]));

    app.post(METHODS)
        .json(common::submit(json!({
            "locked": "", "code": "123", "hidden": "", "secret": "private",
            "skipped": "", "required": "", "name": "Ada"
        })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({"name": "Ada"})));
}

#[laravel::test]
async fn an_empty_validation_message_keeps_the_default() {
    for (label, message, expected) in [
        ("Role", "", "The selected role is invalid."),
        ("Role", "  ", "The selected role is invalid."),
        ("", ":attribute", "The selected  is invalid."),
        ("", " :attribute ", "The selected  is invalid."),
    ] {
        let submitted = Submitted::default();
        let app = common::form_app(
            submitted.form().schema([Select::new("role")
                .label(label)
                .options([("member", "Member")])
                .validation_messages([("in", message)])]),
        );

        app.post(METHODS)
            .json(common::submit(json!({ "role": "admin" })))
            .await
            .assert_ok()
            .assert_json_path("errors", json!({ "role": expected }));
        assert_eq!(submitted.get(), None);

        app.post(METHODS)
            .json(common::submit(json!({ "role": "member" })))
            .await
            .assert_submitted();
        assert_eq!(submitted.get(), Some(json!({ "role": "member" })));
    }
}

/// A custom field that validates through `ResolvedField`'s message lookup.
#[derive(Clone, Debug)]
struct Rating(FieldBase);

filament::field_builders!(Rating);

impl Field for Rating {
    fn base(&self) -> &FieldBase {
        &self.0
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.0
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }

    fn validate_state<'a>(
        &'a self,
        _: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            if value.is_null() {
                return Ok(field.required_error(value));
            }

            Ok((!value.is_u64()).then(|| {
                field.validation_message("integer", "The :attribute field must be a number.")
            }))
        })
    }
}

#[laravel::test]
async fn a_custom_field_gets_rules_and_the_validation_attribute() {
    let form = || {
        Submitted::default()
            .form()
            .schema([Rating(FieldBase::new("rating", "rating"))
                .required(true)
                .validation_attribute("score")
                .validation_messages([("integer", "Rate the :attribute with a number.")])
                .rules([Rule::max_value(5)])])
    };

    assert_eq!(
        errors(form(), json!({ "rating": null })).await,
        json!({ "rating": "The score field is required." })
    );
    assert_eq!(
        errors(form(), json!({ "rating": "five" })).await,
        json!({ "rating": "Rate the score with a number." })
    );
    assert_eq!(
        errors(form(), json!({ "rating": 9 })).await,
        json!({ "rating": "The score field must not be greater than 5." })
    );
}

/// A custom field that counts its `submitted_state()` conversions, which trim the value.
#[derive(Clone, Debug)]
struct Counted(FieldBase, Arc<AtomicUsize>);

filament::field_builders!(Counted);

impl Field for Counted {
    fn base(&self) -> &FieldBase {
        &self.0
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.0
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }

    fn submitted_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        self.1.fetch_add(1, Ordering::SeqCst);
        Box::pin(async move { Ok(Value::from(value.as_str().unwrap_or_default().trim())) })
    }
}

#[laravel::test]
async fn rules_and_the_submit_handler_share_one_submitted_state_conversion() {
    let conversions = Arc::new(AtomicUsize::new(0));
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema([Counted(
            FieldBase::new("code", "code"),
            Arc::clone(&conversions),
        )
        .rules([Rule::max_length(3)])]),
    );

    // The rule reads the trimmed value.
    app.post(METHODS)
        .json(common::submit(json!({ "code": " abc " })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "code": "abc" })));
    assert_eq!(conversions.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn a_rule_that_needs_the_request_fails_the_submission() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema([TextInput::new("password").rules([Rule::current_password()])]),
    );

    app.post(METHODS)
        .json(common::submit(json!({ "password": "secret" })))
        .await
        .assert_status(500);
}

#[cfg(feature = "database")]
mod database {
    use filament::forms::{Form, TextInput};
    use filament::{Context, Page, Panel, Subject};
    use laravel::db;
    use laravel::model::model;
    use laravel::testing::prelude::*;
    use laravel::validation::{DatabaseRules, Rule};

    use super::common::{self, METHODS, Submission};

    db::migrations!(fn migrations = "tests/fixtures/persistence");

    #[model(table = "persisted_articles")]
    struct Article {
        id: u64,
        title: String,
        owner: String,
    }

    #[laravel::test]
    async fn a_unique_rule_ignores_the_bound_record_from_the_server() {
        let app =
            common::configure([Panel::new("admin").pages([Page::new("settings").content([
                Form::new("settings")
                    .subject(Subject::of::<Article>().resolve_using(|_| async {
                        Article::query()
                            .filter(Article::title.eq("Edited"))
                            .first_or_fail()
                            .await
                    }))
                    .schema([
                        TextInput::new("title").rules(|context: Context| async move {
                            let id = context.subject::<Article>()?.map(|article| article.id);
                            Ok(vec![Rule::unique(Article::title).ignore(id).into()])
                        }),
                    ])
                    .submit_using(|_, _: serde_json::Value| async { Ok(()) }),
            ])])])
            .with_migrations(migrations())
            .create();

        app.scope(async || {
            for title in ["Edited", "Taken"] {
                Article::query()
                    .create()
                    .title(title)
                    .owner("server")
                    .await
                    .expect("article");
            }

            app.post(METHODS)
                .json(common::submit(json!({ "title": "Edited" })))
                .await
                .assert_submitted();
            let body = app
                .post(METHODS)
                .json(common::submit(json!({ "title": "Taken" })))
                .await
                .assert_ok()
                .json();
            assert_eq!(
                body["errors"],
                json!({ "title": "The title has already been taken." })
            );
        })
        .await;
    }
}
