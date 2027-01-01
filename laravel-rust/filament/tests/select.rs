//! Selects: their options, labels, and rules.

use crate::common;

use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::{
    Field, Form, Select, SelectOption, SelectOptionPage, SelectOptions, TextInput,
};
use filament::schemas::{CustomComponent, Modal, Section};
use filament::{Color, Context, HasLabel, HtmlString, Page, Panel, Schema};
use laravel::Enum as _;
use laravel::db::{self, values};
use laravel::model::model;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};

use crate::common::{METHODS, PAGE, Submission, Submitted};

#[laravel::test]
async fn a_select_sends_its_props_and_options() {
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "status": "draft" })) })
            .schema([Select::new("status")
                .placeholder("Pick one")
                .helper_text("")
                .searchable(true)
                .required(true)
                .prefix("Status")
                .suffix_icon("heroicon-m-flag")
                .suffix_icon_color(Color::Success)
                .options([
                    SelectOption::new("draft", "Draft"),
                    SelectOption::new("archived", "Archived").disabled(true),
                ])]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.0",
        json!({
            "type": "select",
            "key": "settings.status",
            "props": {
                "name": "status",
                "live": null,
                "label": "Status",
                "placeholder": "Pick one",
                "helperText": null,
                "required": true,
                "disabled": false,
                "native": true,
                "loadingPlaceholder": null,
                "multiple": false,
                "searchable": true,
                "searchesServer": false,
                "options": [
                    { "value": "draft", "label": "Draft" },
                    { "value": "archived", "label": "Archived", "disabled": true },
                ],
                "optionLabels": { "draft": "Draft" },
                "selectablePlaceholder": true,
                "noOptionsMessage": "No options available.",
                "noSearchResultsMessage": "No options match your search.",
                "searchPrompt": "Start typing to search",
                "searchingMessage": "Searching...",
                "searchDebounce": 1000,
                "optionsLimit": 50,
                "searchLabels": true,
                "searchValues": false,
                "wrapOptionLabels": true,
                "minItems": null,
                "maxItems": null,
                "maxItemsMessage": "Only :count can be selected.",
                "prefix": "Status",
                "suffix": null,
                "prefixIcon": null,
                "suffixIcon": "heroicon-m-flag",
                "prefixIconColor": "gray",
                "suffixIconColor": "success",
                "inlinePrefix": false,
                "inlineSuffix": false,
            },
        }),
    );
}

#[laravel::test]
async fn grouped_html_labels_survive_expression_round_trips_without_changing_the_ids() {
    let label = HtmlString::new("<b>Zoë &amp; Ada</b><br>Editors");
    let option = SelectOption::from(("007", label));
    assert_eq!(option.label(), "Zoë & Ada Editors");
    let options = vec![SelectOption::group("Staff", [option])];
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema((
        TextInput::new("role").default("staff"),
        Select::new("owner").default("007").options(when(
            state("role").is("staff"),
            options,
            Vec::new(),
        )),
    )));
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let props = page.prop("page.schema.0.schema.1.props").unwrap();
    let expected = json!({"html":"<b>Zoë &amp; Ada</b><br>Editors", "plain":"Zoë & Ada Editors"});
    assert_eq!(props["options"][0]["options"][0]["label"], expected);
    assert_eq!(props["optionLabels"]["007"], expected);
    app.post(METHODS)
        .json(common::submit(json!({"role":"staff", "owner":"007"})))
        .await
        .assert_submitted();
    app.post(METHODS)
        .json(common::submit(json!({"role":"staff", "owner":"7"})))
        .await
        .assert_errors(&["owner"]);
}

#[laravel::test]
async fn presentation_settings_follow_expressions_and_can_be_reset_independently() {
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("mode").default("simple"),
            Select::new("status")
                .native(|_: Context| async { panic!("replaced") })
                .native(state("mode").is("simple"))
                .loading_placeholder(when(state("mode").is("simple"), "Loading…", "Wait…")),
            Select::new("topic")
                .native(|context: Context| async move { Ok(context.get("mode") != "simple") })
                .loading_placeholder(|_: Context| async { panic!("cleared") })
                .without_loading_placeholder()
                .searching_message("Looking…"),
        )),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let status = page.prop("page.schema.0.schema.1").unwrap();
    assert_eq!(status["props"]["native"], true);
    assert_eq!(status["props"]["loadingPlaceholder"], "Loading…");
    assert_eq!(status["expressions"]["native"]["eq"][0]["state"], "mode");
    assert_eq!(
        status["expressions"]["loadingPlaceholder"]["if"][2]["value"],
        "Wait…"
    );
    page.equals("page.schema.0.schema.2.props.native", false)
        .equals(
            "page.schema.0.schema.2.props.loadingPlaceholder",
            json!(null),
        )
        .equals("page.schema.0.schema.2.props.searchingMessage", "Looking…");
}

#[laravel::test]
async fn startup_checks_fixed_option_forms_without_resolving_actions_or_callbacks() {
    let duplicate = [TextInput::new("name"), TextInput::new("name")];
    let owner = Select::new("owner")
        .disabled(|_: Context| async { panic!("disabled at startup") })
        .options(|_: Context| async { panic!("options at startup") })
        .manage_option_actions(|_: Action| -> Action { panic!("customized at startup") });
    for (select, problem) in [
        (
            owner.clone().create_option_form(duplicate.clone()),
            "form.name",
        ),
        (
            owner.clone().edit_option_form(duplicate.clone()),
            "form.name",
        ),
        (
            owner
                .clone()
                .manage_option_form([Select::new("role").options_limit(0)]),
            "options_limit() must be a positive integer",
        ),
    ] {
        let error = common::form_app(Form::new("form").schema([select]))
            .boot()
            .await
            .expect_err("invalid fixed option form")
            .to_string();
        assert!(error.contains(problem), "{error}");
    }

    let select = owner
        .manage_option_form(duplicate)
        .without_edit_option_form()
        .create_option_form(|_: Context| async {
            Err::<Schema, _>(laravel::Error::msg("resolved form at startup"))
        });
    common::form_app(Form::new("form").schema([select]))
        .boot()
        .await
        .expect("only the final, dynamic declaration remains");
}

#[laravel::test]
async fn option_actions_follow_later_fields_and_require_an_enabled_owner_to_open_or_apply() {
    let select = Select::new("owner")
        .default("0")
        .disabled(state("title").is("locked"))
        .options(when(
            state("title").is_filled(),
            vec![SelectOption::new("0", "Ada")],
            Vec::new(),
        ))
        .manage_option_form([TextInput::new("name")])
        .create_option_modal_heading(when(state("title").is("locked"), "Add owner", "Create"))
        .edit_option_modal_heading(when(state("title").is("locked"), "Rename owner", "Edit"));
    let app = common::form_app(
        Form::new("form").schema((select, TextInput::new("title").default("locked"))),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let owner = page.prop("page.schema.0.schema.0").unwrap();
    assert_eq!(owner["props"]["disabled"], true);
    let actions = &owner["schema"][0]["schema"];
    for (index, name, key, heading) in [
        (0, "createOption", "modal", "Add owner"),
        (1, "editOption", "editOption:0", "Rename owner"),
    ] {
        let component = format!("form.owner.@suffixActions.{name}");
        let action = &actions[index];
        assert_eq!(action["key"], component);
        assert_eq!(action["props"]["disabled"], true);
        assert_eq!(action["expressions"]["disabled"]["eq"][0]["state"], "title");
        assert_eq!(action["surfaces"]["modal"]["props"]["heading"], heading);
        let request = |method, title| {
            common::call(
                &component,
                method,
                json!({
                    "surface":"modal", "key":key,
                    "request":common::call("form", "submit", json!({}), json!({"name":"Ada"})),
                }),
                json!({"owner":"0", "title":title}),
            )
        };
        for method in ["prepareSurface", "applySurface"] {
            app.post(METHODS)
                .json(request(method, "locked"))
                .await
                .assert_not_found();
        }
        app.post(METHODS)
            .json(request("prepareSurface", "open"))
            .await
            .assert_ok();
    }
}

#[laravel::test]
async fn multiple_creation_treats_an_empty_scalar_as_no_selection_but_keeps_zero() {
    let select = Select::new("members")
        .multiple(true)
        .options([("0", "Ada"), ("1", "Grace")])
        .create_option_form([TextInput::new("name")])
        .create_option_using(|_, data: Name| async move {
            assert_eq!(data.name, "Grace");
            Ok(1)
        });
    for (previous, limit, expected) in [("", 1, json!(["1"])), ("0", 2, json!(["0", "1"]))] {
        let app = common::form_app(Form::new("form").schema([select.clone().max_items(limit)]));
        let response = app
            .post(METHODS)
            .json(common::call(
                "form.members.@suffixActions.createOption",
                "applySurface",
                json!({
                    "surface":"modal", "key":"modal",
                    "request":common::call("form", "submit", json!({}), json!({"name":"Grace"})),
                }),
                json!({"members":previous}),
            ))
            .await;
        assert_eq!(response.assert_ok().json()["state"]["members"], expected);
    }
}

#[laravel::test]
async fn option_actions_follow_custom_suffix_actions_and_keep_the_selected_modal_key() {
    let managed = Select::new("owner")
        .options([("0", "Ada"), ("1", "Grace")])
        .default("0")
        .manage_option_form([TextInput::new("name")])
        .live(false)
        .create_option_modal_heading("Unused")
        .without_create_option_modal_heading()
        .edit_option_modal_heading(|context: Context| async move {
            Ok(format!("Edit {}", context.get_string("owner").unwrap()))
        })
        .edit_option_action(|action: Action| {
            action
                .label("Rename")
                .modal(|modal: Modal| modal.key("wrong").submit_action_label("Rename"))
        })
        .manage_option_actions(|action: Action| action.color(Color::Success).label("Manage"))
        .create_option_action(|_: Action| -> Action { panic!("cleared") })
        .without_create_option_action()
        .suffix_action(Action::new("help").icon("heroicon-m-plus").url("/help"));
    let app = common::form_app(Form::new("form").schema([managed]));
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let owner = page.prop("page.schema.0.schema.0").unwrap();
    assert!(owner["props"]["live"].is_object());
    let actions = &owner["schema"][0]["schema"];
    assert_eq!(actions[0]["key"], "form.owner.@suffixActions.help");
    assert_eq!(actions[1]["props"]["label"], "Manage");
    assert_eq!(actions[1]["props"]["trigger"], "iconButton");
    assert_eq!(
        actions[1]["surfaces"]["modal"]["props"]["heading"],
        "Create"
    );
    assert_eq!(actions[2]["props"]["label"], "Rename");
    assert_eq!(actions[2]["props"]["color"], "success");
    let modal = &actions[2]["surfaces"]["modal"];
    assert_eq!(modal["key"], "editOption:0");
    assert_eq!(modal["props"]["heading"], "Edit 0");
    assert_eq!(modal["props"]["submitActionLabel"], "Rename");
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Name {
    name: String,
}

#[laravel::test]
async fn editing_rechecks_the_enabled_choice_and_authorization_before_applying_typed_data() {
    let app = common::form_app(
        Form::new("form").schema((
            Select::new("owner")
                .options([("0", "Ada"), ("1", "Grace"), ("2", "Lin")])
                .edit_option_form([TextInput::new("name").required(true)])
                .disable_option_when(|_, value, _| async move { Ok(value == "2") })
                .edit_option_action(
                    |context: Context, action: Action, value: String| async move {
                        Ok(action.authorize(value == "0" || context.get("mode") == "admin"))
                    },
                )
                .fill_edit_option_action_form_using(|_, value| async move {
                    assert_eq!(value, "0");
                    Ok(json!({"name":"Ada"}))
                })
                .update_option_using(|context, value, data: Name| async move {
                    assert_eq!(value, "0");
                    context.set("title", data.name);
                    Ok(())
                }),
            TextInput::new("mode"),
            TextInput::new("title"),
        )),
    );
    let component = "form.owner.@suffixActions.editOption";
    let response = app
        .post(METHODS)
        .json(common::call(
            component,
            "prepareSurface",
            json!({"surface":"modal", "key":"editOption:0"}),
            json!({"owner":"0"}),
        ))
        .await;
    assert_eq!(
        response.assert_ok().json()["result"]["schema"][0]["props"]["state"]["name"],
        "Ada"
    );
    let apply = |value: &str, key: &str, mode: &str, name: &str| {
        common::call(
            component,
            "applySurface",
            json!({
                "surface":"modal", "key":format!("editOption:{key}"), "mount":{"value":"1"},
                "request":common::call("form", "submit", json!({}), json!({"name":name})),
            }),
            json!({"owner":value,"mode":mode,"title":"Draft"}),
        )
    };
    for (value, key, mode) in [
        ("1", "0", "admin"),
        ("1", "1", "guest"),
        ("2", "2", "admin"),
        ("00", "00", "admin"),
    ] {
        app.post(METHODS)
            .json(apply(value, key, mode, "Changed"))
            .await
            .assert_not_found();
    }
    let response = app.post(METHODS).json(apply("0", "0", "guest", "")).await;
    let invalid = response.assert_ok().json();
    assert!(invalid["result"]["errors"]["name"].is_string());
    assert!(invalid.get("state").is_none());
    let response = app
        .post(METHODS)
        .json(apply("0", "0", "guest", "Ada Lovelace"))
        .await;
    assert_eq!(
        response.assert_ok().json()["state"],
        json!({"title":"Ada Lovelace"})
    );
}

#[laravel::test]
async fn create_resolves_the_form_on_open_and_applies_typed_data_in_the_field_scope() {
    let calls = Arc::new(AtomicUsize::new(0));
    let schemas = Arc::clone(&calls);
    let select = Select::new("owners")
        .options([("0", "Ada"), ("1", "Grace")])
        .multiple(true)
        .max_items(2)
        .manage_option_form([TextInput::new("unused")])
        .without_edit_option_form()
        .create_option_form(move |context: Context| {
            schemas.fetch_add(1, Ordering::SeqCst);
            async move {
                assert_eq!(context.get("title"), "Draft");
                context.set("title", "isolated");
                Ok(Schema::new([TextInput::new("name").required(true)]))
            }
        })
        .create_option_using(|context, data: Name| async move {
            assert_eq!(data.name, "Grace");
            assert_eq!(context.get("title"), "Draft");
            Ok(1)
        })
        .after_state_updated(|context| async move {
            assert_eq!(context.get("owners"), json!(["0", "1"]));
            context.set("title", "Changed");
            Ok(())
        });
    let app = common::form_app(
        Form::new("form").schema([Section::new("Team")
            .state_path("team")
            .schema((select, TextInput::new("title")))]),
    );
    let component = "form.owners.@suffixActions.createOption";
    let state = json!({"team.owners":["0"], "team.title":"Draft"});
    app.get(PAGE).await.assert_ok();
    assert_eq!(calls.load(Ordering::SeqCst), 0);
    let response = app
        .post(METHODS)
        .json(common::call(
            component,
            "prepareSurface",
            json!({"surface":"modal"}),
            state.clone(),
        ))
        .await;
    let prepared = response.assert_ok().json();
    assert_eq!(calls.load(Ordering::SeqCst), 1);
    let another = &prepared["result"]["schema"][1]["schema"][1]["props"];
    assert_eq!(another["label"], "Create & create another");
    assert_eq!(another["resetFormAfterSubmit"], json!([]));

    let request = common::call(
        "form",
        "submit",
        json!({}),
        json!({"name":"Grace", "extra":"ignored"}),
    );
    let response = app
        .post(METHODS)
        .json(common::call(
            component,
            "applySurface",
            json!({"surface":"modal", "key":"modal", "request":request}),
            state,
        ))
        .await;
    assert_eq!(
        response.assert_ok().json()["state"],
        json!({"team.owners":["0", "1"], "team.title":"Changed"})
    );
}

#[laravel::test]
async fn disabled_and_reset_forms_never_mount_and_remote_creations_respect_the_label_limit() {
    let form = [TextInput::new("name")];
    let app = common::form_app(Form::new("form").schema(vec![
            Select::new("locked")
                .manage_option_form(form.clone())
                .disabled(true),
            Select::new("removed")
                .manage_option_form(form.clone())
                .without_manage_option_form(),
            Select::new("many")
                .searchable(true)
                .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))
                .get_option_labels_using(|_, _| async { Ok(Vec::new()) })
                .create_option_form(form.clone())
                .multiple(true),
            Select::new("restricted")
                .manage_option_form(form)
                .disabled(|_: Context| async { Ok(true) }),
        ]));
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    for index in [0, 3] {
        let owner = page.prop(&format!("page.schema.0.schema.{index}")).unwrap();
        assert!(owner["schema"][0].get("schema").is_none());
    }
    let removed = page.prop("page.schema.0.schema.1").unwrap();
    assert!(removed["props"].get("managesOptions").is_none());
    assert!(removed["props"]["live"].is_null());
    let many = page.prop("page.schema.0.schema.2").unwrap();
    assert!(many["props"]["live"].is_object());
    for name in ["locked", "restricted", "removed", "many"] {
        app.post(METHODS)
            .json(common::call(
                &format!("form.{name}.@suffixActions.createOption"),
                "prepareSurface",
                json!({"surface":"modal"}),
                json!({"many": vec!["a"; 100]}),
            ))
            .await
            .assert_not_found();
    }
}

#[laravel::test]
async fn a_disabled_select_has_no_default_placeholder() {
    let app = common::form_app(
        Form::new("settings").schema([
            Select::new("status").options([("draft", "Draft")]),
            Select::new("locked")
                .disabled(true)
                .options([("draft", "Draft")]),
            Select::new("named").disabled(true).placeholder("Locked"),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.props.placeholder",
            json!("Select an option"),
        )
        .equals("page.schema.0.schema.1.props.placeholder", json!(null))
        .equals("page.schema.0.schema.2.props.placeholder", json!("Locked"));
}

#[laravel::test]
async fn a_selects_multiple_searchable_and_default_can_come_from_callbacks() {
    let submitted = Submitted::default();
    let team =
        |context: Context| async move { Ok(context.get_string("plan").as_deref() == Some("team")) };
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "plan": "team", "tags": "a" })) })
            .schema((
                TextInput::new("plan").live(true),
                Select::new("tags")
                    .options([("a", "A"), ("b", "B")])
                    .multiple(team)
                    .searchable(team),
                Select::new("role")
                    .options([("editor", "Editor"), ("viewer", "Viewer")])
                    .default(|_| async { Ok("editor".to_owned()) }),
            )),
    );

    // A filled value of the other shape becomes this one's.
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.tags", json!(["a"]))
        .equals("page.schema.0.props.state.role", json!("editor"))
        .equals("page.schema.0.schema.1.props.multiple", json!(true))
        .equals("page.schema.0.schema.1.props.searchable", json!(true));

    // When the plan changes, the browser gets the value in the new shape and the new props.
    let response = app
        .post(METHODS)
        .json(common::update(
            "plan",
            &json!({ "plan": "solo", "tags": ["b", "a"], "role": "viewer" }),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["state"], json!({ "tags": "b" }));
    assert_eq!(response["schema"][1]["props"]["multiple"], json!(false));
    assert_eq!(response["schema"][1]["props"]["searchable"], json!(false));

    app.post(METHODS)
        .json(common::submit(
            json!({ "plan": "team", "tags": "a", "role": "viewer" }),
        ))
        .await
        .assert_errors(&["tags"]);
    app.post(METHODS)
        .json(common::submit(
            json!({ "plan": "solo", "tags": "a", "role": "viewer" }),
        ))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "plan": "solo", "tags": "a", "role": "viewer" }))
    );
}

#[laravel::test]
async fn a_multiple_select_with_local_options_is_searchable_until_searchable_is_false() {
    let options = [("a", "A"), ("b", "B")];
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("mode"),
            Select::new("tags").multiple(true).options(options),
            Select::new("browsed")
                .multiple(true)
                .searchable(false)
                .options(options),
            Select::new("following")
                .multiple(state("mode").is("many"))
                .options(options),
            Select::new("paged")
                .multiple(true)
                .options(SelectOptions::paginated(|_, _, _, _| async {
                    Ok(SelectOptionPage::new([("a", "A")], false))
                }))
                .get_option_labels_using(|_, _| async { Ok(Vec::new()) }),
            Select::new("remote")
                .multiple(true)
                .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))
                .get_option_labels_using(|_, _| async { Ok(Vec::new()) }),
        )),
    );

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let fields = page.prop("page.schema.0.schema").unwrap();
    let searchable: Vec<_> = fields.as_array().unwrap()[1..]
        .iter()
        .map(|field| field["props"]["searchable"].clone())
        .collect();
    assert_eq!(json!(searchable), json!([true, false, false, false, false]));
    assert_eq!(
        fields[3]["expressions"]["searchable"],
        fields[3]["expressions"]["multiple"]
    );
    app.post(METHODS)
        .json(common::call(
            "settings.paged",
            "optionsPage",
            json!({"search":"a", "page":1}),
            json!({}),
        ))
        .await
        .assert_status(422);
}

#[laravel::test]
async fn a_select_rejects_a_positive_search_debounce_below_one_millisecond() {
    let field =
        Select::new("owner").search_debounce(|_: Context| async { Ok(Duration::from_nanos(1)) });
    let app = common::form_app(Form::new("settings").schema([field]));

    app.get(PAGE).await.assert_status(500);
}

#[laravel::test]
async fn a_select_rejects_an_options_limit_below_one_from_a_closure() {
    let field = Select::new("owner").options_limit(|_: Context| async { Ok(0_u32) });
    let app = common::form_app(Form::new("settings").schema([field]));

    app.get(PAGE).await.assert_status(500);
}

#[laravel::test]
async fn an_empty_scalar_default_means_no_selection_in_the_current_mode() {
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "loaded": "" })) })
            .schema(vec![
                Select::new("fixed").default(""),
                Select::new("derived").default(|_| async { Ok(String::new()) }),
                Select::new("multiple").multiple(true).default(""),
                Select::new("loaded").default("draft"),
                Select::new("transformed")
                    .default("")
                    .fill_using(|_, value| async move {
                        Ok(if value == "" { json!("draft") } else { value })
                    }),
            ]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.props.state",
        json!({ "fixed": null, "derived": null, "multiple": [], "loaded": "", "transformed": "draft" }),
    );
}

#[laravel::test]
async fn a_selects_conversion_and_default_read_earlier_fields_as_converted_or_defaulted() {
    let multiple =
        |context: Context| async move { Ok(context.get_string("plan").as_deref() == Some("1")) };
    let features = || {
        Select::new("features")
            .options([("a", "A"), ("b", "B")])
            .multiple(multiple)
    };
    let plan = || Select::new("plan").options([("1", "Pro"), ("2", "Solo")]);

    // A default the plan gets is what the features see.
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema((plan().default("1"), features())));
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.features", json!([]))
        .equals("page.schema.0.schema.1.props.multiple", json!(true));

    // A browser that still holds a multiple select as `null` submits it empty.
    app.post(METHODS)
        .json(common::submit(json!({ "plan": "1", "features": null })))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "plan": "1", "features": [] }))
    );

    // A filled number the plan converts to text is what the features see, so they keep both.
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "plan": 1, "features": ["a", "b"] })) })
            .schema((plan(), features())),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.plan", json!("1"))
        .equals("page.schema.0.props.state.features", json!(["a", "b"]));
}

#[laravel::test]
async fn a_select_accepts_only_its_enabled_options() {
    let submitted = Submitted::default();
    let app = common::form_app(submitted.form().schema([Select::new("owner_id").options([
        SelectOption::new("draft", "Draft"),
        SelectOption::new("archived", "Archived").disabled(true),
    ])]));

    for value in [json!("archived"), json!("other")] {
        app.post(METHODS)
            .json(common::submit(json!({ "owner_id": value })))
            .await
            .assert_ok()
            .assert_json_path("errors.owner_id", "The selected owner id is invalid.");
    }

    app.post(METHODS)
        .json(common::submit(json!({ "owner_id": "draft" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "owner_id": "draft" })));
}

#[laravel::test]
async fn a_select_sends_option_groups_and_validates_their_options_like_any_other() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema((
            Select::new("nested")
                .options([
                    SelectOption::new("top", "Top"),
                    SelectOption::group("In process", [("draft", "Draft"), ("review", "Review")]),
                ])
                .disable_option_when(|_, value: String, _| async move { Ok(value == "review") }),
            Select::new("grouped").options([SelectOption::group(
                "Reviewed",
                [
                    SelectOption::new("published", "Published"),
                    SelectOption::new("rejected", "Rejected").disabled(true),
                ],
            )]),
        )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.props.options",
            json!([
                { "value": "top", "label": "Top" },
                {
                    "label": "In process",
                    "options": [
                        { "value": "draft", "label": "Draft" },
                        { "value": "review", "label": "Review", "disabled": true },
                    ],
                },
            ]),
        )
        .equals(
            "page.schema.0.schema.1.props.options.0.options.1",
            json!({ "value": "rejected", "label": "Rejected", "disabled": true }),
        );

    for invalid in ["review", "In process"] {
        app.post(METHODS)
            .json(common::submit(
                json!({ "nested": invalid, "grouped": "published" }),
            ))
            .await
            .assert_ok()
            .assert_json_path("errors.nested", "The selected nested is invalid.");
    }

    app.post(METHODS)
        .json(common::submit(
            json!({ "nested": "draft", "grouped": "rejected" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("errors.grouped", "The selected grouped is invalid.");

    app.post(METHODS)
        .json(common::submit(
            json!({ "nested": "draft", "grouped": "published" }),
        ))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "nested": "draft", "grouped": "published" }))
    );
}

#[test]
fn select_options_round_trip_through_json_as_options_and_groups() {
    let options = vec![
        SelectOption::new("top", "Top").disabled(true),
        SelectOption::group("Group", [("a", "A")]),
    ];
    let encoded = json!([
        { "value": "top", "label": "Top", "disabled": true },
        { "label": "Group", "options": [{ "value": "a", "label": "A" }] },
    ]);

    assert_eq!(serde_json::to_value(&options).expect("serializes"), encoded);
    assert_eq!(
        serde_json::from_value::<Vec<SelectOption>>(encoded).expect("deserializes"),
        options
    );
    assert!(serde_json::from_value::<SelectOption>(json!({ "label": "No value" })).is_err());
}

#[laravel::test]
async fn a_select_fails_to_render_options_from_a_closure_with_a_group_inside_a_group() {
    let field = Select::new("status").options(|_: Context| async {
        Ok(vec![SelectOption::group(
            "Outer",
            [SelectOption::group("Inner", [("a", "A")])],
        )])
    });
    let app = common::form_app(Form::new("settings").schema([field]));

    app.get(PAGE).await.assert_status(500);
}

#[laravel::test]
async fn a_select_rejects_values_of_the_wrong_shape() {
    let app = common::form_app(Form::new("settings").schema((
        Select::new("status").options([("1", "One")]),
        Select::new("tags").multiple(true).options([("1", "One")]),
    )));

    for (status, tags, invalid, valid) in [
        (json!(1), json!([]), "status", "tags"),
        (json!(["1"]), json!([]), "status", "tags"),
        (json!(null), json!("1"), "tags", "status"),
        (json!(null), json!([1]), "tags", "status"),
    ] {
        app.post(METHODS)
            .json(common::submit(json!({ "status": status, "tags": tags })))
            .await
            .assert_errors(&[invalid])
            .assert_no_errors(&[valid]);
    }
}

#[laravel::test]
async fn a_required_select_needs_a_choice() {
    let app = common::form_app(
        Form::new("settings").schema((
            Select::new("status").required(true).options([("1", "One")]),
            Select::new("tags")
                .required(true)
                .multiple(true)
                .options([("1", "One")]),
        )),
    );

    app.post(METHODS)
        .json(common::submit(json!({ "status": null, "tags": [] })))
        .await
        .assert_ok()
        .assert_json_path("errors.status", "The status field is required.")
        .assert_json_path("errors.tags", "The tags field is required.");
    app.post(METHODS)
        .json(common::submit(json!({ "status": "1", "tags": ["1"] })))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn a_dependent_select_is_checked_against_a_disabled_fields_filled_value() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "country": "fr" })) })
            .schema((
                Select::new("country")
                    .options([("fr", "France"), ("us", "United States")])
                    .disabled(true),
                Select::new("city")
                    .options(|context: Context| async move { Ok(common::cities(&context)) }),
            )),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.1.props.options",
        json!([{ "value": "paris", "label": "Paris" }]),
    );

    // The request claims another country, which the user can't choose.
    app.post(METHODS)
        .json(common::submit(json!({ "country": "us", "city": "nyc" })))
        .await
        .assert_errors(&["city"]);
    assert_eq!(submitted.get(), None);

    app.post(METHODS)
        .json(common::submit(json!({ "country": "us", "city": "paris" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "city": "paris" })));
}

#[test]
fn only_the_last_options_source_is_registered_and_remote_sources_require_a_label_resolver() {
    let select = Select::new("owner")
        .options(SelectOptions::remote(|_, _| async {
            panic!("early search")
        }))
        .options(SelectOptions::paginated(|_, _, _, _| async {
            panic!("early search")
        }));
    assert_eq!(
        select.methods().into_keys().collect::<Vec<_>>(),
        ["optionsPage"]
    );
    assert!(select.validate().unwrap_err()[0].contains("remote options()"));

    let paginated = select.get_option_labels_using(|_, _| async { panic!("early lookup") });
    let ordinary = paginated
        .clone()
        .options(SelectOptions::remote(|_, _| async {
            panic!("early search")
        }));
    assert_eq!(
        ordinary.methods().into_keys().collect::<Vec<_>>(),
        ["search"]
    );

    for select in [paginated, ordinary] {
        select.validate().expect("paired callbacks");
        let local = select.options([(1, "Ada")]);
        assert!(local.methods().is_empty());
        assert!(local.validate().is_err());
        local
            .without_option_labels_using()
            .validate()
            .expect("local options");
    }
}

#[laravel::test]
async fn a_paginated_select_browses_without_search_and_rejects_typed_text_by_default() {
    let app = common::form_app(
        Form::new("settings").schema([Select::new("owner")
            .options(SelectOptions::paginated(|_, search, page, _| async move {
                assert_eq!(search, None);
                assert_eq!(page, 2);
                Ok(SelectOptionPage::new([(2, "Grace")], false))
            }))
            .get_option_labels_using(|_, _| async { panic!("no selection") })]),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.searchable", false)
        .equals("page.schema.0.schema.0.props.searchesServer", true)
        .equals("page.schema.0.schema.0.props.searchesPages", true)
        .equals("page.schema.0.schema.0.props.options", json!([]));
    let request = |search| {
        common::call(
            "settings.owner",
            "optionsPage",
            json!({"search":search, "page":2}),
            json!({}),
        )
    };
    app.post(METHODS)
        .json(request(json!(null)))
        .await
        .assert_ok()
        .assert_json_path("result.options.0.label", "Grace");
    for search in [json!("G"), json!(""), json!(false)] {
        app.post(METHODS)
            .json(request(search))
            .await
            .assert_status(422);
    }
}

#[laravel::test]
async fn remote_options_check_dynamic_searchability_before_running_a_query() {
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("country"),
            Select::new("owner")
                .searchable(state("country").is("fr"))
                .options(SelectOptions::remote(|_, search| async move {
                    Ok(vec![SelectOption::new(
                        1,
                        search.unwrap_or_else(|| "Initial".to_owned()),
                    )])
                }))
                .get_option_labels_using(|_, _| async { Ok(Vec::new()) }),
            Select::new("project")
                .searchable(|context: Context| async move {
                    Ok(context.get_string("country").as_deref() == Some("fr"))
                })
                .options(SelectOptions::paginated(|_, search, _, _| async move {
                    Ok(SelectOptionPage::new(
                        [(1, search.unwrap_or_default())],
                        false,
                    ))
                }))
                .get_option_labels_using(|_, _| async { Ok(Vec::new()) }),
        )),
    );
    for (field, method, path) in [
        ("settings.owner", "search", "result.0.label"),
        ("settings.project", "optionsPage", "result.options.0.label"),
    ] {
        let request = |country| {
            common::call(
                field,
                method,
                json!({"search":"Ada", "page":1}),
                json!({"country":country}),
            )
        };
        app.post(METHODS)
            .json(request("us"))
            .await
            .assert_status(422)
            .assert_invalid(&["arguments.search"]);
        app.post(METHODS)
            .json(request("fr"))
            .await
            .assert_ok()
            .assert_json_path(path, "Ada");
    }
}

#[laravel::test]
async fn a_search_page_uses_the_scoped_limit_and_isolates_writes_from_option_disabling() {
    let app = common::form_app(
        Form::new("settings").schema([Section::new("Team").key("team").state_path("team").schema(
            (
                TextInput::new("country").default("fr").disabled(true),
                Select::new("owner")
                    .options_limit(|context: Context| async move {
                        Ok(if context.get_string("country").as_deref() == Some("fr") {
                            2_u32
                        } else {
                            1
                        })
                    })
                    .searchable(true)
                    .options(SelectOptions::paginated(
                        |context, search, page, per_page| async move {
                            let search = search.expect("typed search");
                            context.set("country", "changed");
                            Ok(SelectOptionPage::new(
                                [(1, format!("{search}:{page}:{per_page}"))],
                                false,
                            ))
                        },
                    ))
                    .disable_option_when(|context, _, _| async move {
                        Ok(context.get_string("country").as_deref() == Some("fr"))
                    })
                    .get_option_labels_using(|_, _| async { panic!("search resolved labels") }),
            ),
        )]),
    );
    let request = |arguments| {
        common::call(
            "settings.team.owner",
            "optionsPage",
            arguments,
            json!({"team.country":"forged", "team.owner":"1"}),
        )
    };
    app.post(METHODS)
        .json(request(
            json!({"search":"Ada", "page":u32::MAX, "perPage":999}),
        ))
        .await
        .assert_ok()
        .assert_json_path(
            "result",
            json!({
                "options":[{"value":"1", "label":"Ada:4294967295:2", "disabled":true}],
                "hasMore":false
            }),
        );

    for arguments in [
        json!({"search":"Ada"}),
        json!({"page":1}),
        json!({"search":"Ada", "page":-1}),
        json!({"search":"Ada", "page":"1"}),
        json!({"search":"Ada", "page":1.5}),
        json!({"search":"Ada", "page":4_294_967_296_u64}),
    ] {
        app.post(METHODS)
            .json(request(arguments))
            .await
            .assert_status(422);
    }
}

#[laravel::test]
async fn a_search_page_cannot_exceed_the_limit_inside_a_group() {
    let app = common::form_app(
        Form::new("settings").schema([Select::new("owner")
            .options_limit(1)
            .searchable(true)
            .options(SelectOptions::paginated(|_, _, _, _| async {
                Ok(SelectOptionPage::new(
                    [SelectOption::group("Authors", [(1, "Ada"), (2, "Adam")])],
                    false,
                ))
            }))
            .get_option_labels_using(|_, _| async { Ok(Vec::new()) })]),
    );
    app.post(METHODS)
        .json(common::call(
            "settings.owner",
            "optionsPage",
            json!({"search":"Ada", "page":1}),
            json!({}),
        ))
        .await
        .assert_status(500);
}

db::migrations!(fn migrations = "tests/fixtures/resources");

#[model]
struct Project {
    id: u64,
    name: String,
}

#[laravel::test]
async fn a_paginated_select_batches_chosen_labels_and_queries_once_per_page() {
    let select = Select::new("projects")
        .multiple(true)
        .default(["1", "10000"])
        .searchable(true)
        .options(SelectOptions::paginated(
            |_, search, page, per_page| async move {
                let projects = Project::query()
                    .filter(Project::name.contains(search.unwrap_or_default()))
                    .order_by(Project::name.asc())
                    .order_by(Project::id.asc())
                    .simple_paginate(per_page)
                    .page(page)
                    .await?;
                let has_more = projects.has_more_pages();
                Ok(SelectOptionPage::new(
                    projects
                        .into_items()
                        .into_iter()
                        .map(|project| (project.id, project.name)),
                    has_more,
                ))
            },
        ))
        .get_option_labels_using(|_, values| async move {
            let ids: Vec<u64> = values
                .iter()
                .filter_map(|value| value.parse().ok())
                .collect();
            let projects = Project::query()
                .filter(Project::id.is_in(ids))
                .get()
                .await?;
            Ok(projects
                .into_iter()
                .map(|project| SelectOption::new(project.id, project.name))
                .collect())
        });
    let form = Form::new("settings").schema([select]);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    app.scope(async || {
        for start in (1..=10_000).step_by(100) {
            let rows = (start..start + 100).map(|id| values! {
                id: id, organization_id: 1, active: true, name: "Oak", status: "open", budget: 123,
            }).collect::<Vec<_>>();
            db::table("projects").insert(rows).await?;
        }
        let queries = Arc::new(Mutex::new(Vec::new()));
        let log = Arc::clone(&queries);
        db::listen(move |query| {
            log.lock().expect("query log").push(query.sql.clone());
        });
        app.get(PAGE).await.assert_inertia().equals(
            "page.schema.0.schema.0.props.optionLabels",
            json!({"1":"Oak", "10000":"Oak"}),
        );
        assert_eq!(queries.lock().expect("query log").len(), 1);

        for page in [1, 2, 200] {
            queries.lock().expect("query log").clear();
            app.post(METHODS)
                .json(common::call(
                    "settings.projects",
                    "optionsPage",
                    json!({"search":"Oak", "page":page}),
                    json!({"projects":["1", "10000"]}),
                ))
                .await
                .assert_ok()
                .assert_json_path("result.options.0.value", ((page - 1) * 50 + 1).to_string())
                .assert_json_path("result.options.49.value", (page * 50).to_string())
                .assert_json_path("result.hasMore", page < 200);
            let queries = queries.lock().expect("query log");
            assert_eq!(queries.len(), 1);
            let mut sql = queries[0].split_whitespace();
            assert_eq!(
                sql.find(|word| word.eq_ignore_ascii_case("limit"))
                    .and_then(|_| sql.next()),
                Some("51")
            );
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("paginated search");
}

/// A select of people that searches the server, counting its label lookups.
fn people(lookups: &Arc<AtomicUsize>) -> Select {
    let lookups = Arc::clone(lookups);

    Select::new("owners")
        .multiple(true)
        .searchable(true)
        .options(SelectOptions::remote(|context, search| async move {
            Ok(match search {
                Some(search) => vec![SelectOption::new("1", format!("Person {search}"))],
                None if context
                    .get("owners")
                    .as_array()
                    .is_some_and(|owners| !owners.is_empty()) =>
                {
                    vec![
                        SelectOption::new("3", "Suggested"),
                        SelectOption::new("5000", "Unavailable"),
                    ]
                }
                None => Vec::new(),
            })
        }))
        .get_option_labels_using(move |_, values: Vec<String>| {
            lookups.fetch_add(1, Ordering::SeqCst);
            async move {
                Ok(values
                    .into_iter()
                    .filter(|value| value.parse::<u32>().is_ok_and(|id| id < 1000))
                    .map(|value| SelectOption::new(value.clone(), format!("Person {value}")))
                    .collect())
            }
        })
}

#[laravel::test]
async fn a_remote_select_uses_its_resolver_even_for_values_in_its_initial_options() {
    let lookups = Arc::new(AtomicUsize::new(0));
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "owners": [3, "nope"] })) })
            .schema([people(&lookups)]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.searchesServer", true)
        .equals("page.schema.0.schema.0.props.searchable", true)
        .equals(
            "page.schema.0.schema.0.props.options",
            json!([
                { "value": "3", "label": "Suggested" },
                { "value": "5000", "label": "Unavailable" },
            ]),
        )
        .equals(
            "page.schema.0.schema.0.props.optionLabels",
            json!({ "3": "Person 3", "nope": "nope" }),
        );

    app.post(METHODS)
        .json(common::submit(json!({ "owners": ["1", "2"] })))
        .await
        .assert_submitted();
    app.post(METHODS)
        .json(common::submit(json!({ "owners": ["1", "5000"] })))
        .await
        .assert_ok()
        .assert_json_path("errors.owners", "The selected owners is invalid.");
}

#[laravel::test]
async fn a_multiple_select_rejects_duplicates_and_bounds_resolution_batches() {
    let lookups = Arc::new(AtomicUsize::new(0));
    let app = common::form_app(Form::new("settings").schema([people(&lookups)]));

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.options", json!([]));
    app.post(METHODS)
        .json(common::submit(json!({ "owners": [] })))
        .await
        .assert_submitted();
    assert_eq!(lookups.load(Ordering::SeqCst), 0);

    app.post(METHODS)
        .json(common::submit(json!({ "owners": vec!["1"; 900] })))
        .await
        .assert_errors(&["owners"]);
    assert_eq!(lookups.load(Ordering::SeqCst), 0);

    let mut owners = vec![json!("1"), json!("5000")];
    owners.extend((2..100).map(|id| json!(id.to_string())));
    app.post(METHODS)
        .json(common::submit(json!({ "owners": owners })))
        .await
        .assert_errors(&["owners"]);
    assert_eq!(lookups.load(Ordering::SeqCst), 1);

    // It accepts as many values as it labels when it renders, and more fail without a lookup.
    lookups.store(0, Ordering::SeqCst);
    let owners: Vec<String> = (1..=101).map(|id| id.to_string()).collect();
    app.post(METHODS)
        .json(common::submit(json!({ "owners": owners[..100] })))
        .await
        .assert_submitted();
    app.post(METHODS)
        .json(common::submit(json!({ "owners": owners })))
        .await
        .assert_errors(&["owners"]);
    assert_eq!(lookups.load(Ordering::SeqCst), 1);

    // Rendering labels each value the browser holds once, and only the first ones.
    lookups.store(0, Ordering::SeqCst);
    let mut owners = vec![json!("1"); 500];
    owners.extend((2..400).map(|id| json!(id.to_string())));
    app.post(METHODS)
        .json(common::update("owners", &json!({ "owners": owners })))
        .await
        .assert_ok();
    assert_eq!(lookups.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn an_empty_single_select_submits_null() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .schema([Select::new("status").options([("draft", "Draft")])]),
    );

    app.post(METHODS)
        .json(common::submit(json!({ "status": "" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "status": null })));
}

#[laravel::test]
async fn each_callback_gets_its_own_copy_of_the_state() {
    let seen = Arc::new(Mutex::new(Vec::<String>::new()));
    let vandal = |seen: Arc<Mutex<Vec<String>>>| {
        move |context: Context| {
            seen.lock()
                .expect("lock")
                .push(context.get_string("country").unwrap_or_default());
            context.set("country", "changed");
            async { Ok(vec![SelectOption::new("a", "A")]) }
        }
    };
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "country": "fr", "first": "a", "second": "a" })) })
            .schema((
                TextInput::new("country"),
                CustomComponent::new("vandal", |context: Context| async move {
                    context.set("country", "changed");
                    Ok(())
                }),
                Select::new("first").options(vandal(Arc::clone(&seen))),
                Select::new("second").options(vandal(Arc::clone(&seen))),
            )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.country", json!("fr"));
    app.post(METHODS)
        .json(common::submit(
            json!({ "country": "fr", "first": "a", "second": "a" }),
        ))
        .await
        .assert_submitted();
    assert_eq!(submitted.get().expect("submitted")["country"], "fr");

    let seen = seen.lock().expect("lock");
    assert!(
        !seen.is_empty() && seen.iter().all(|country| country == "fr"),
        "{seen:?}"
    );
}

#[derive(Clone, Copy, Debug, PartialEq, Serialize, Deserialize, laravel::Enum)]
#[serde(rename_all = "snake_case")]
enum OrderStatus {
    Pending,
    Shipped,
}

impl HasLabel for OrderStatus {
    fn label(&self) -> String {
        format!("{self:?}")
    }
}

#[laravel::test]
async fn remote_choices_compare_the_resolved_enum_label_for_duplicate_values() {
    let app = common::form_app(
        Form::new("settings").schema([Select::new("status")
            .default("shipped")
            .searchable(true)
            .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))
            .get_option_labels_using(|_, _| async {
                Ok(vec![
                    OrderStatus::Shipped.into(),
                    SelectOption::new(OrderStatus::Shipped, "Shipped"),
                ])
            })]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.0.props.optionLabels.shipped",
        "Shipped",
    );
}

#[laravel::test]
async fn typed_choices_deserialize_into_a_typed_submit_handler() {
    #[derive(Debug, PartialEq, Deserialize)]
    struct Order {
        status: OrderStatus,
        priority: u8,
        public: Option<bool>,
        statuses: Vec<OrderStatus>,
    }

    let submitted = Arc::new(Mutex::new(None));
    let received = Arc::clone(&submitted);
    let app = common::form_app(
        Form::new("settings")
            .schema((
                Select::new("status").options(OrderStatus::VARIANTS),
                Select::new("priority").options([(1, "Low"), (2, "High")]),
                Select::new("public").boolean(),
                Select::new("statuses")
                    .multiple(true)
                    .options(&OrderStatus::VARIANTS[..1]),
            ))
            .submit_using(move |_, order: Order| {
                *received.lock().expect("lock") = Some(order);
                async { Ok(()) }
            }),
    );

    for (public, expected) in [("0", Some(false)), ("", None)] {
        app.post(METHODS)
            .json(common::submit(json!({
                "status": "shipped",
                "priority": "2",
                "public": public,
                "statuses": ["pending"],
            })))
            .await
            .assert_submitted();
        assert_eq!(
            submitted.lock().expect("lock").take(),
            Some(Order {
                status: OrderStatus::Shipped,
                priority: 2,
                public: expected,
                statuses: vec![OrderStatus::Pending],
            })
        );
    }

    // Only the variants passed are options.
    app.post(METHODS)
        .json(common::submit(json!({
            "status": "shipped",
            "priority": "2",
            "public": "1",
            "statuses": ["shipped"],
        })))
        .await
        .assert_errors(&["statuses"]);
}

#[laravel::test]
async fn later_options_replace_a_boolean_select() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .schema([Select::new("level").boolean().options([(1, "High")])]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.0.props.options",
        json!([{ "value": "1", "label": "High" }]),
    );
    app.post(METHODS)
        .json(common::submit(json!({ "level": "1" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "level": 1 })));
    app.post(METHODS)
        .json(common::submit(json!({ "level": "0" })))
        .await
        .assert_errors(&["level"]);
}

#[laravel::test]
async fn a_remote_select_submits_typed_values_from_one_label_lookup() {
    let lookups = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&lookups);
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema([Select::new("owners")
            .multiple(true)
            .searchable(true)
            .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))
            .get_option_labels_using(move |_, values: Vec<String>| {
                counted.fetch_add(1, Ordering::SeqCst);
                async move {
                    Ok(values
                        .into_iter()
                        .filter_map(|value| value.parse::<u32>().ok())
                        .map(|id| SelectOption::new(id, format!("Person {id}")))
                        .collect())
                }
            })]),
    );

    app.post(METHODS)
        .json(common::submit(json!({ "owners": ["3", "1"] })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "owners": [3, 1] })));
    assert_eq!(lookups.load(Ordering::SeqCst), 1);
}
