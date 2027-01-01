//! Lists of tags, typed and removed one at a time.

use crate::common;

use filament::forms::{Form, TagsInput};
use filament::{Context, HtmlString};
use laravel::testing::prelude::*;
use laravel::validation::{InvalidInput, Rule};
use serde_json::Value;

use common::{METHODS, PAGE, form_app, submit};

#[laravel::test]
async fn settings_resolve_from_fixed_values_and_callbacks() {
    let form = Form::new("settings")
        .schema((
            TagsInput::new("topics")
                .separator(";")
                .suggestions(|context: Context| async move {
                    Ok(if context.get("keywords") == json!([]) {
                        vec!["php".to_owned(), "go".to_owned()]
                    } else {
                        vec!["none".to_owned()]
                    })
                }),
            TagsInput::new("keywords")
                .separator(",")
                .separator("")
                .suggestions(["news", "guides"])
                .loading_placeholder(HtmlString::new("<span>Loading tags…</span>")),
            TagsInput::new("sizes"),
        ))
        .fill_using(|_| async {
            Ok(json!({ "topics": "php;laravel", "keywords": "a,b", "sizes": [12, "large", 1.5, null, true] }))
        });

    let response = form_app(form)
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let form = &response["props"]["page"]["schema"][0];

    assert_eq!(
        form["props"]["state"],
        json!({ "topics": ["php", "laravel"], "keywords": [], "sizes": ["12", "large", "1.5"] })
    );
    assert_eq!(
        form["schema"][0]["props"]["suggestions"],
        json!(["php", "go"])
    );
    assert_eq!(
        form["schema"][1]["props"]["suggestions"],
        json!(["news", "guides"])
    );
    assert_eq!(
        form["schema"][1]["props"]["loadingPlaceholder"],
        "<span>Loading tags…</span>"
    );
}

#[laravel::test]
async fn every_failing_tag_rule_shows_with_show_all_validation_messages() {
    let form = Form::new("settings").schema([TagsInput::new("topics")
        .rule(Rule::max_items(1))
        .nested_recursive_rules([Rule::min_length(3), Rule::alpha()])
        .show_all_validation_messages(true)]);

    form_app(form)
        .post(METHODS)
        .json(submit(json!({ "topics": ["a1", "ok"] })))
        .await
        .assert_ok()
        .assert_json_path(
            "errors.topics",
            json!([
                "The topics field must not have more than 1 items.",
                "The topics field must be at least 3 characters.",
                "The topics field must only contain letters.",
            ]),
        );
}

#[laravel::test]
async fn tags_that_clean_to_nothing_are_left_out() {
    let form = Form::new("settings")
        .schema([TagsInput::new("topics")
            .strip_characters("#")
            .trim(true)
            .nested_recursive_rule(Rule::max_length(5))])
        .submit_using(|_, values: Value| async move {
            Err::<(), _>(
                InvalidInput::new()
                    .with("topics", values["topics"].to_string())
                    .into(),
            )
        });

    form_app(form)
        .post(METHODS)
        .json(submit(json!({ "topics": [" # ", "php"] })))
        .await
        .assert_ok()
        .assert_json_path("errors.topics", r#"["php"]"#);
}
