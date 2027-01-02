//! Feature tests through the page test client.

use crate::common;

use filament::expression::{case, state, switch, when};
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::TextEntry;
use filament::persistence::EditConflict;
use filament::schemas::Section;
use filament::testing::page;
use filament::{Context, Page, Panel, Subject};
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::common::{PAGE, Submitted};

#[laravel::test]
async fn live_updates_keep_the_query_original_values_and_partial_renders() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema((
            TextInput::new("name")
                .default("Draft")
                .live(true)
                .after_state_updated(|context: Context| async move {
                    assert!(context.request().full_url().ends_with("?mode=project"));
                    context.set("previous", context.old().clone());
                    Ok(())
                })
                .partially_render_components_after_state_updated(["previous"]),
            Section::new("History").schema([TextInput::new("previous").label(
                |context: Context| async move {
                    Ok(format!(
                        "Before {}",
                        context.get_string("name").unwrap_or_default()
                    ))
                },
            )]),
            TextInput::new("notes"),
        )),
    );
    let project = page(&app, format!("{PAGE}?mode=project"))
        .await
        .fill_form(json!({"name":"Launch"}))
        .await
        .assert_ok()
        .assert_schema_component_state_set("previous", "Draft")
        .assert_form_field_exists_using("previous", |props| props["label"] == "Before Launch");
    assert_eq!(
        project.response.json()["nodes"]["settings.previous"]["props"]["label"],
        "Before Launch"
    );
    project
        .fill_form(json!({"name":"Ship", "notes":"Today"}))
        .await
        .submit_form()
        .await
        .assert_has_no_form_errors();
    assert_eq!(
        submitted.get(),
        Some(json!({"name":"Ship", "previous":"Launch", "notes":"Today"}))
    );
}

#[laravel::test]
async fn expressions_follow_local_edits_for_fields_layouts_and_keyed_entries() {
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("mode"),
            Section::new("Details")
                .key("details")
                .visible(state("mode").is_filled())
                .schema([
                    TextInput::new("name").disabled(state("mode").is_not("edit")),
                    TextInput::new("secret").hidden(true),
                ]),
            Section::new("Brief")
                .state_path("brief")
                .schema([TextInput::new("summary").hidden(true)]),
            TextEntry::new("status")
                .key("preview")
                .state(when(state("mode").is("edit"), "Editing", "Draft"))
                .label(switch(
                    state("mode"),
                    "Status",
                    [case("edit", "Current status")],
                )),
            TextEntry::new("budget")
                .key("total")
                .state(json!(1200))
                .numeric(),
        )),
    );
    page(&app, PAGE)
        .await
        .assert_ok()
        .assert_schema_component_exists("details")
        .assert_schema_component_hidden("details")
        .assert_form_field_does_not_exist("details")
        .assert_form_field_hidden("name")
        .assert_form_field_hidden("secret")
        .assert_form_field_hidden("brief.summary")
        .assert_form_field_does_not_exist("notes.summary")
        .assert_form_field_disabled("name")
        .assert_form_field_does_not_exist("preview")
        .assert_schema_component_does_not_exist("missing")
        .assert_schema_component_state_set("preview", "Draft")
        .assert_schema_component_state_set("total", "1,200")
        .fill_form(json!({"mode":"edit", "name":"Launch"}))
        .await
        .assert_schema_component_visible("details")
        .assert_form_field_visible("name")
        .assert_form_field_enabled("name")
        .assert_schema_component_exists_using("preview", |props| props["label"] == "Current status")
        .assert_schema_state_set(json!({"preview":"Editing", "name":"Launch"}));
}

#[laravel::test]
async fn forms_keep_their_own_validation_messages_and_state() {
    let form = |key| {
        Form::new(key).schema([TextInput::new("name")
            .required(true)
            .validation_messages([("required", "Choose a name.")])])
    };
    let app =
        common::app([Panel::new("admin")
            .pages([Page::new("settings").content([form("project"), form("team")])])]);
    page(&app, PAGE)
        .await
        .form("project")
        .submit_form()
        .await
        .assert_has_form_errors(json!({"name": "Choose a name."}))
        .form("team")
        .fill_form(json!({"name":"Engineering"}))
        .await
        .submit_form()
        .await
        .assert_has_no_form_errors()
        .form("project")
        .assert_has_form_errors(json!(["name"]))
        .assert_schema_component_state_not_set("name", "Engineering");
}

#[laravel::test]
async fn pending_hooks_run_in_last_edit_order_without_reverted_edits() {
    let field = |name: &'static str| {
        TextInput::new(name)
            .default("original")
            .after_state_updated(move |context: Context| async move {
                assert_eq!(context.old(), "original");
                let order = context.get_string("order").unwrap_or_default();
                context.set("order", format!("{order}{name}"));
                Ok(())
            })
    };
    let app = common::form_app(
        Form::new("settings").schema((
            field("first"),
            field("second"),
            field("third"),
            TextInput::new("order"),
            Repeater::new("tasks")
                .default_items(1_usize)
                .schema([TextInput::new("name")]),
        )),
    );
    page(&app, PAGE)
        .await
        .fill_form(json!({"first":"a", "second":"b", "third":"c", "tasks.0.name":"Draft"}))
        .await
        .fill_form(json!({"first":"d", "third":"original"}))
        .await
        .remove_repeater_item("tasks", 0)
        .await
        .assert_schema_state_set_using(|state| {
            assert!(
                state
                    .as_object()
                    .unwrap()
                    .keys()
                    .all(|path| !path.starts_with("tasks."))
            );
            json!({"order":"secondfirst", "tasks":[]})
        });
}

#[laravel::test]
#[should_panic(expected = "form has not returned a submission result")]
async fn a_conflicted_submission_cannot_pass_a_no_errors_assertion() {
    let app = common::form_app(
        Form::new("settings")
            .subject(Subject::of::<Value>().resolve_using(|_| async { Ok(json!({"id":7})) }))
            .subject_key("project.7")
            .protect_against_conflicts(true)
            .fill_using(|_| async { Ok(json!({"name":"Draft"})) })
            .schema([TextInput::new("name")])
            .submit_using(|_, _: Value| async { Err::<(), _>(EditConflict.into()) }),
    );
    let result = page(&app, PAGE)
        .await
        .fill_form(json!({"name":"Launch"}))
        .await
        .submit_form()
        .await;
    assert!(result.response.assert_ok().json()["conflict"].is_object());
    result.assert_has_no_form_errors();
}

#[laravel::test]
#[should_panic(expected = "field [owner] is disabled")]
async fn disabled_fields_cannot_be_filled() {
    let app =
        common::form_app(Form::new("settings").schema([TextInput::new("owner").disabled(true)]));
    page(&app, PAGE)
        .await
        .fill_form(json!({"owner":"Grace"}))
        .await;
}

#[laravel::test]
#[should_panic(expected = "field [owner] is read-only")]
async fn read_only_fields_cannot_be_filled() {
    let app =
        common::form_app(Form::new("settings").schema([TextInput::new("owner").read_only(true)]));
    page(&app, PAGE)
        .await
        .assert_form_field_read_only("owner")
        .fill_form(json!({"owner":"Grace"}))
        .await;
}

#[laravel::test]
#[should_panic(expected = "field [owner] is hidden")]
async fn hidden_fields_cannot_be_filled() {
    let app =
        common::form_app(Form::new("settings").schema([TextInput::new("owner").hidden(true)]));
    page(&app, PAGE)
        .await
        .assert_form_field_hidden("owner")
        .fill_form(json!({"owner":"Grace"}))
        .await;
}

#[laravel::test]
#[should_panic(expected = "[tasks] is full")]
async fn adding_items_respects_the_rendered_repeater_limit() {
    let app = common::form_app(
        Form::new("settings").schema([Repeater::new("tasks")
            .default_items(1_usize)
            .max_items(1)
            .schema([TextInput::new("name")])]),
    );
    page(&app, PAGE).await.add_repeater_item("tasks").await;
}

#[laravel::test]
#[should_panic(expected = "cannot remove [tasks.0]")]
async fn removing_items_respects_per_item_permissions() {
    let app = common::form_app(
        Form::new("settings").schema([Repeater::new("tasks")
            .default_items(1_usize)
            .deletable(false)
            .schema([TextInput::new("name")])]),
    );
    page(&app, PAGE)
        .await
        .remove_repeater_item("tasks", 0)
        .await;
}

#[laravel::test]
#[should_panic(expected = "the last form request failed with HTTP 413")]
async fn a_failed_live_update_stops_later_steps_but_keeps_its_response() {
    let app = common::form_app(
        Form::new("settings").schema([TextInput::new("code").live(true), TextInput::new("name")]),
    );
    let page = page(&app, PAGE)
        .await
        .fill_form(json!({"code":"a".repeat(525_000), "name":"Ada"}))
        .await;
    page.response.assert_status(413);
    page.assert_schema_component_state_set("name", "Ada");
}

#[laravel::test]
#[should_panic(expected = "the request failed with HTTP 500: the mail server is offline")]
async fn a_server_error_fails_the_submission_with_its_message() {
    submit_to_offline_mail_server(false).await;
}

#[laravel::test]
#[should_panic(expected = "the request failed with HTTP 500: the mail server is offline")]
async fn a_server_error_fails_the_direct_submission_with_its_message() {
    submit_to_offline_mail_server(true).await;
}

async fn submit_to_offline_mail_server(direct: bool) {
    let app = common::form_app(
        Form::new("settings")
            .submit_directly(direct)
            .schema([TextInput::new("name")])
            .submit_using(|_, _: Value| async {
                Err::<(), _>(laravel::Error::msg("the mail server is offline"))
            }),
    );
    page(&app, PAGE)
        .await
        .fill_form(json!({"name":"Ada"}))
        .await
        .submit_form()
        .await;
}
