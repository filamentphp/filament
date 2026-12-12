//! Typed action input and isolated form contexts.

mod common;

use filament::expression::{state, when};
use filament::forms::{Form, Repeater, RepeaterAction, TextInput};
use filament::schema::{Action, Component, CustomComponent, Gap, Method, Modal, Section, Text};
use filament::{Color, Context, Page, Panel, Schema, Subject};
use laravel::testing::prelude::*;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde::de::IgnoredAny;

use common::{METHODS, PAGE};

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Rename {
    title: String,
}

#[laravel::test]
async fn action_colors_resolve_on_the_opening_action_and_can_be_cleared() {
    let app = common::form_app(
        Form::new("form").schema([
            Action::new("rename")
                .color(Color::Indigo)
                .schema([TextInput::new("title")])
                .action(Method::write(|_: Context, _: Rename| async { Ok(()) })),
            Action::new("view")
                .link()
                .color(|_: Context| async { Ok(Color::named("navy")) }),
            Action::new("publish").color(when(
                state("status").is("draft"),
                Color::Success,
                Color::Warning,
            )),
            Action::new("cancel")
                .color(|_: Context| async { panic!("replaced color ran") })
                .without_color()
                .close(),
        ]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    page.equals("page.schema.0.schema.0.props.color", "indigo")
        .equals("page.schema.0.schema.1.props.color", "navy")
        .equals("page.schema.0.schema.2.props.color", "warning")
        .equals(
            "page.schema.0.schema.2.expressions.color.if.1.value",
            "success",
        );
    assert!(page.prop("page.schema.0.schema.3.props.color").is_none());
}

#[laravel::test]
async fn confirmation_and_parent_cancellation_settings_can_be_replaced_or_cleared() {
    let app = common::form_app(
        Form::new("settings").schema([
            Action::new("visit")
                .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }))
                .modal(Modal::new().heading("Keep this heading"))
                .requires_confirmation(true)
                .cancel_parent_actions("editor")
                .cancel_parent_actions(true)
                .cancel_parent_actions_on_close("editor"),
            Action::new("back")
                .requires_confirmation(true)
                .requires_confirmation(false)
                .cancel_parent_actions(true)
                .cancel_parent_actions(false)
                .cancel_parent_actions_on_close("editor")
                .cancel_parent_actions_on_close(false),
            Action::new("rename")
                .schema([TextInput::new("title")])
                .requires_confirmation(false)
                .action(Method::write(|_, _: Rename| async { Ok(()) })),
        ]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let actions = page.prop("page.schema.0.schema").unwrap();
    assert_eq!(
        actions[0]["surfaces"]["modal"]["props"]["heading"],
        "Keep this heading"
    );
    assert_eq!(actions[0]["props"]["requiresConfirmation"], true);
    assert_eq!(actions[0]["props"]["cancelParentActions"], true);
    assert_eq!(actions[0]["props"]["cancelParentActionsOnClose"], "editor");
    for name in [
        "surface",
        "actionName",
        "cancelParentActions",
        "cancelParentActionsOnClose",
    ] {
        assert!(actions[1]["props"].get(name).is_none());
    }
    assert_eq!(actions[2]["props"]["actionName"], "rename");
    assert_eq!(actions[2]["surfaces"]["modal"]["applyForm"], "form");
    assert!(actions[2]["props"].get("requiresConfirmation").is_none());
}

#[laravel::test]
async fn flat_modal_settings_share_one_modal_without_replacing_the_confirmation_condition() {
    let action = Action::new("leave")
        .url("/admin")
        .modal_description(|_: Context| async { panic!("replaced description") })
        .requires_confirmation(|_: Context| async { Ok(false) })
        .modal(Modal::new().heading("Old").description("Exit the editor"))
        .modal_heading("Leave?")
        .slide_over(true)
        .modal_submit_action_label("Leave")
        .modal_cancel_action_label("Stay")
        .modal_cancel_action_using(|action| Some(action.link()))
        .extra_modal_footer_actions([Action::new("help").url("/help")])
        .modal_submit_action_using(|_| None);
    let app = common::form_app(Form::new("settings").schema([action]));
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let action = page.prop("page.schema.0.schema.0").unwrap();
    assert_eq!(action["props"]["requiresConfirmation"], false);
    let modal = &action["surfaces"]["modal"];
    assert_eq!(modal["props"]["heading"], "Leave?");
    assert_eq!(modal["props"]["description"], "Exit the editor");
    assert_eq!(modal["props"]["slideOver"], true);
    assert_eq!(modal["props"]["submitActionLabel"], "Leave");
    assert_eq!(modal["props"]["cancelActionLabel"], "Stay");
    let footer = modal["content"]["schema"][0]["schema"].as_array().unwrap();
    assert_eq!(footer.len(), 2);
    assert_eq!(footer[0]["props"]["presentation"], "link");
    assert_eq!(footer[1]["key"], "footer.help");
}

#[laravel::test]
async fn mandatory_modals_never_evaluate_or_advertise_a_confirmation_condition() {
    let unused = |_: Context| async { panic!("unused condition") };
    let app = common::form_app(
        Form::new("settings").schema([
            Action::new("info")
                .column_span(2)
                .column_span_full()
                .schema(
                    Schema::new([Text::new("Details")])
                        .columns(2)
                        .gap(Gap::Compact),
                )
                .modal(Modal::new().lazy(false))
                .requires_confirmation(unused),
            Action::new("visit")
                .url("/admin")
                .requires_confirmation(unused)
                .modal(Modal::new().schema([Text::new("Read first")])),
            Action::new("rename")
                .schema([TextInput::new("title")])
                .action(Method::write(|_, _: Rename| async { Ok(()) }))
                .requires_confirmation(unused),
            Action::new("help")
                .modal_heading("Help")
                .requires_confirmation(unused),
            Action::new("apply")
                .modal(
                    Modal::new()
                        .schema([Form::new("form")])
                        .apply_using("form", |_, _: IgnoredAny| async { Ok(()) }),
                )
                .requires_confirmation(unused),
        ]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let actions = page
        .prop("page.schema.0.schema")
        .unwrap()
        .as_array()
        .unwrap();
    for action in actions {
        assert!(action["props"].get("requiresConfirmation").is_none());
        assert_eq!(action["props"]["surface"], "modal");
    }
    let info = &actions[0]["surfaces"]["modal"];
    assert_eq!(actions[0]["columnSpan"], json!({"default":"full"}));
    assert_eq!(
        info["content"]["schemaLayout"],
        json!({"columns":{"lg":2}, "gap":"compact"})
    );
    assert_eq!(info["action"], false);
    assert!(info["applyForm"].is_null());
    assert_eq!(info["content"]["schema"][0]["props"]["content"], "Details");
}

#[laravel::test]
async fn an_action_form_loads_from_the_opening_owner_before_field_transforms() {
    let action = Action::new("rename")
        .fill_form([("other", state("title"))])
        .fill_form_using(|context| async move {
            assert_eq!(context.arguments()["suffix"], "copy");
            let title = context.get_string("title").unwrap();
            context.set("title", "Private");
            Ok(json!({"title":format!("{title} copy")}))
        })
        .schema([
            TextInput::new("title").fill_using(|_, value| async move {
                Ok(json!(value.as_str().unwrap().to_uppercase()))
            }),
            TextInput::new("other"),
        ])
        .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }));
    let browser = Action::new("copy")
        .schema([TextInput::new("title")])
        .fill_form_using::<(), _, _>(|_| async { panic!("replaced loader") })
        .fill_form([("title", state("title"))])
        .modal(Modal::new().lazy(false))
        .action(Method::write(|_, _: Rename| async { Ok(()) }));
    let app = common::form_app(Form::new("settings").schema([
        Component::from(TextInput::new("title")),
        action.into(),
        browser.into(),
    ]));
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    assert!(
        page.prop("page.schema.0.schema.1.surfaces.modal.content")
            .is_none()
    );
    page.equals(
        "page.schema.0.schema.2.surfaces.modal.content.fill.form.title",
        json!({"state":"title"}),
    );
    let response = app
        .post(METHODS)
        .json(common::call(
            "settings.rename",
            "prepareSurface",
            json!({"surface":"modal", "mount":{"suffix":"copy"}}),
            json!({"title":"Draft"}),
        ))
        .await;
    let body = response.assert_ok().json();
    assert_eq!(
        body["result"]["schema"][0]["props"]["state"]["title"],
        "DRAFT COPY"
    );
    assert!(body["result"].get("fill").is_none());
    assert!(body.get("state").is_none());
}

#[laravel::test]
async fn default_footer_customizations_keep_local_keys_and_skip_unused_callbacks() {
    let app = common::form_app(
        Form::new("settings").schema([
            Action::new("visit")
                .url("/admin")
                .requires_confirmation(true)
                .modal(
                    Modal::new()
                        .cancel_action_using(|_| panic!("replaced callback"))
                        .cancel_action_using(|_| None)
                        .submit_action_using(|action| Some(action.label("Leave").link())),
                ),
            Action::new("details").modal(
                Modal::new()
                    .submit_action_using(|_| panic!("no operation"))
                    .cancel_action_using(|_| Some(Action::new("back").close())),
            ),
            Action::new("save").submit().modal(
                Modal::new()
                    .submit_action_using(|_| panic!("custom footer"))
                    .footer([Action::new("finish").submit()])
                    .extra_footer_actions([Action::new("finish")])
                    .cancel_action_using(|_| panic!("custom footer")),
            ),
        ]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let actions = page.prop("page.schema.0.schema").unwrap();
    let footer = |index: usize| {
        actions[index]["surfaces"]["modal"]["content"]["schema"][0]["schema"]
            .as_array()
            .unwrap()
    };
    assert_eq!(footer(0).len(), 1);
    assert_eq!(footer(0)[0]["key"], "footer.submit");
    assert_eq!(footer(0)[0]["props"]["label"], "Leave");
    assert!(footer(0)[0]["props"].get("modalLabel").is_none());
    assert_eq!(footer(1).len(), 1);
    assert_eq!(footer(1)[0]["key"], "footer.cancel");
    assert_eq!(footer(2).len(), 1);
    assert_eq!(footer(2)[0]["key"], "footer.finish");
}

#[laravel::test]
async fn an_action_decodes_transformed_input_separately_from_mount_and_method_arguments() {
    let action = Action::new("rename")
        .schema([TextInput::new("previous")])
        .modal(Modal::new().heading("Replaced"))
        .schema([TextInput::new("title")
            .required(true)
            .submit_using(|_, value| async move {
                Ok(json!(value.as_str().unwrap_or_default().to_uppercase()))
            })])
        .modal(None)
        .action(Method::write(|context: Context, data: Rename| async move {
            context.set("title", data.title);
            Ok(context.arguments().get("title").cloned())
        }));
    let app = common::form_app(
        Form::new("form").schema([Component::from(action), TextInput::new("title").into()]),
    );
    let response = app.post(METHODS).json(common::call("form.rename", "applySurface", json!({
        "surface":"modal", "key":"modal", "mount":{"title":"mount"},
        "request":common::call("form", "submit", json!({"title":"arguments"}), json!({"title":"edited", "extra":"drop"}))
    }),json!({"title":"draft"}))).await;
    let body = response.assert_ok().json();
    assert_eq!(body["state"], json!({"title":"EDITED"}));
    assert_eq!(body["result"]["result"], "mount");
    assert_eq!(
        body["result"]["submitted"]["state"],
        json!({"title":"edited"})
    );
}

#[laravel::test]
async fn same_key_forms_have_distinct_subjects_and_failed_handoffs_discard_owner_changes() {
    let editor = Form::new("settings")
        .subject(Subject::of::<usize>().resolve_using(|_| async { Ok(7_usize) }))
        .schema([TextInput::new("title").required(true)])
        .submit_result_using(|context: Context, data: Rename| async move {
            assert_eq!(context.subject::<usize>()?.as_deref(), Some(&7));
            Ok(format!("Saved {}", data.title))
        });
    let modal = Modal::new().schema([editor]).apply_using(
        "settings",
        |context: Context, data: Rename| async move {
            assert_eq!(
                context.subject::<String>()?.as_deref().map(String::as_str),
                Some("owner")
            );
            context.set("title", data.title.clone());
            context.replace_subject(data.title.clone())?;
            if data.title == "Rejected" {
                return Err(InvalidInput::new()
                    .with("title", "Choose another title.")
                    .into());
            }
            Ok(context.submit_result().clone())
        },
    );
    let app = common::form_app(
        Form::new("settings")
            .subject(Subject::of::<String>().resolve_using(|_| async { Ok("owner".to_owned()) }))
            .surface("editor", modal)
            .schema([
                Component::from(TextInput::new("title")),
                Text::new("")
                    .content(|context: Context| async move {
                        Ok(context
                            .subject::<String>()?
                            .as_deref()
                            .cloned()
                            .unwrap_or_default())
                    })
                    .into(),
            ]),
    );
    for title in ["Rejected", "Accepted"] {
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings",
                "applySurface",
                json!({
                    "surface":"editor", "key":"editor",
                    "request":common::call("settings","submit",json!({}),json!({"title":title}))
                }),
                json!({"title":"Draft"}),
            ))
            .await;
        let body = response.assert_ok().json();
        if title == "Rejected" {
            assert_eq!(body["result"]["errors"]["title"], "Choose another title.");
            assert!(body.get("state").is_none());
            assert_eq!(body["schema"][1]["props"]["content"], "owner");
        } else {
            assert_eq!(body["result"]["result"], "Saved Accepted");
            assert_eq!(body["state"]["title"], "Accepted");
            assert_eq!(body["schema"][1]["props"]["content"], "Accepted");
        }
    }
}

#[laravel::test]
async fn failures_after_a_successful_submission_stop_further_writes_at_the_submitted_depth() {
    let editor = Form::new("editor")
        .schema([TextInput::new("title").required(true)])
        .submit_result_using(|_, data: Rename| async move {
            Ok(if data.title == "Submit" { u128::MAX } else { 1 })
        });
    let modal = Modal::new().schema([editor]).apply_using(
        "editor",
        |context: Context, data: Rename| async move {
            if data.title == "Denied" {
                return Err(laravel::abort(403));
            }
            assert_eq!(data.title, "Apply");
            context.set("title", data.title);
            Ok(u128::MAX)
        },
    );
    let app = common::form_app(
        Form::new("settings")
            .surface("editor", modal)
            .schema([TextInput::new("title")]),
    );
    for title in ["Submit", "Apply", "Denied"] {
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings",
                "applySurface",
                json!({
                    "surface":"editor", "key":"editor",
                    "request":common::call("editor","submit",json!({}),json!({"title":title}))
                }),
                json!({"title":"Draft"}),
            ))
            .await;
        let body = response.assert_ok().json();
        assert_eq!(
            body["result"],
            json!({"result":null,"savedWithoutReload":true})
        );
        assert!(body.get("state").is_none());
    }
}

#[laravel::test]
async fn a_failed_owner_render_after_apply_marks_only_the_nested_editor_as_saved() {
    let editor = Action::new("rename")
        .schema([TextInput::new("title").required(true)])
        .action(Method::write(|context: Context, data: Rename| async move {
            context.set("title", data.title);
            Ok(())
        }));
    let owner = Form::new("owner").schema([
        Component::from(editor),
        TextInput::new("title").into(),
        Text::new("")
            .content(|context: Context| async move {
                if context.get("title") == "Updated" {
                    return Err(laravel::abort(403));
                }
                Ok("Draft".to_owned())
            })
            .into(),
    ]);
    let app =
        common::form_app(Form::new("settings").surface("details", Modal::new().schema([owner])));
    let apply = common::call(
        "owner.rename",
        "applySurface",
        json!({
            "surface":"modal", "key":"modal",
            "request":common::call("form", "submit", json!({}), json!({"title":"Updated"}))
        }),
        json!({"title":"Draft"}),
    );
    let response = app
        .post(METHODS)
        .json(common::call(
            "settings",
            "surface",
            json!({
                "surface":"details", "key":"details", "request":apply
            }),
            json!({}),
        ))
        .await;
    assert_eq!(
        response.assert_ok().json(),
        json!({"result":{"result":{"result":null,"savedWithoutReload":true}}})
    );
}

#[laravel::test]
async fn a_field_owned_handoff_renders_siblings_with_the_changed_draft() {
    let editor = Modal::new()
        .schema([Form::new("editor").schema([TextInput::new("title").required(true)])])
        .apply_using("editor", |context: Context, data: Rename| async move {
            context.set("title", data.title);
            Ok(())
        });
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(TextInput::new("owner").surface("details", editor)),
            TextInput::new("title").into(),
            Text::new("")
                .content(|context: Context| async move {
                    Ok(context.get_string("title").unwrap_or_default())
                })
                .into(),
        ]),
    );
    let response = app
        .post(METHODS)
        .json(common::call(
            "settings.owner",
            "applySurface",
            json!({
                "surface":"details", "key":"details",
                "request":common::call("editor","submit",json!({}),json!({"title":"Updated"}))
            }),
            json!({"owner":"Ada", "title":"Draft"}),
        ))
        .await;
    let body = response.assert_ok().json();
    assert_eq!(body["state"]["title"], "Updated");
    assert_eq!(body["schema"][2]["props"]["content"], "Updated");
}

#[laravel::test]
async fn a_repeater_add_button_reads_its_parent_through_the_collection_scope() {
    let members = Repeater::new("members")
        .add_action_using(|context, action| async move {
            Ok(action.label(context.get_string("../title").unwrap_or_default()))
        })
        .schema([TextInput::new("name")]);
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"team":{"title":"Add a teammate"}})) })
            .schema([Section::new("Team")
                .state_path("team")
                .schema([Component::from(TextInput::new("title")), members.into()])]),
    );
    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.0.schema.1.schema.0.schema.0.props.label",
        "Add a teammate",
    );
}

#[laravel::test]
async fn repeater_callbacks_replace_each_other_and_run_in_the_bound_item_scope() {
    let members = Repeater::new("members")
        .add_between(true)
        .add_action_using(|_, action| async move { Ok(action.label("unused")) })
        .reset_action(RepeaterAction::Add)
        .add_action_using(|_, action| async move { Ok(action.icon("plus")) })
        .move_up_action_using(|_, action| async move { Ok(action.icon_button().icon("arrow-up")) })
        .move_down_action_using(|_, action| async move { Ok(action.link()) })
        .add_between_action_using(|_, action| async move { Ok(action.button()) })
        .duplicate_action_using(|_, action| async move { Ok(action.requires_confirmation(true)) })
        .delete_action_using(|_, _| async { Err::<Action, _>(laravel::Error::msg("replaced")) })
        .delete_action_using(|context, action| async move {
            Ok(action.label(format!(
                "Remove {}",
                context.get_string("name").unwrap_or_default()
            )))
        })
        .schema([TextInput::new("name")]);
    let state = json!({"members":["first","second"], "members.first.name":"Ada", "members.second.name":"Grace"});
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"members":[{"name":"Ada"}]})) })
            .schema([members]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let slots = page.prop("page.schema.0.schema.0.schema").expect("slots");
    assert_eq!(
        slots[0]["schema"][0]["props"]["action"]["repeaterOperation"],
        "add"
    );
    for (index, operation) in ["moveUp", "moveDown", "duplicate", "delete", "addBetween"]
        .into_iter()
        .enumerate()
    {
        assert_eq!(
            slots[1]["schema"][index]["schema"][0]["props"]["action"]["repeaterOperation"],
            operation
        );
    }
    page.equals(
        "page.schema.0.schema.0.schema.1.schema.3.schema.0.props.label",
        "Remove Ada",
    );
    for (key, expected) in [
        ("@addButton", vec!["first", "second", "new"]),
        ("first.@addBetweenButton", vec!["first", "new", "second"]),
        ("first.@moveDownButton", vec!["second", "first"]),
        ("second.@moveUpButton", vec!["second", "first"]),
        ("first.@duplicateButton", vec!["first", "new", "second"]),
        ("second.@deleteButton", vec!["first"]),
    ] {
        let response = app
            .post(METHODS)
            .json(common::call(
                &format!("settings.members.{key}.button"),
                "action",
                json!({"item":"first"}),
                state.clone(),
            ))
            .await;
        let body = response.assert_ok().json();
        assert_eq!(body["result"], true, "{key}");
        let items = body["state"]["members"].as_array().expect("keys");
        let actual: Vec<_> = items
            .iter()
            .map(|item| match item.as_str() {
                Some("first") => "first",
                Some("second") => "second",
                _ => "new",
            })
            .collect();
        assert_eq!(actual, expected, "{key}");
    }
}

#[laravel::test]
async fn replacing_a_repeater_handler_or_mounting_a_form_removes_the_direct_operation() {
    let members = Repeater::new("members")
        .add_action_using(|_, action| async move {
            Ok(action.action(Method::write(|_, _: IgnoredAny| async { Ok(false) })))
        })
        .delete_action_using(
            |_, action| async move { Ok(action.schema([TextInput::new("reason")])) },
        )
        .schema([TextInput::new("name")]);
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"members":[{"name":"Ada"}]})) })
            .schema([members]),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.0.schema.0.props.action",
            json!({"method":"action","writing":true}),
        )
        .equals(
            "page.schema.0.schema.0.schema.1.schema.0.schema.0.props.action",
            json!(null),
        );
}

#[laravel::test]
async fn both_routes_check_the_current_item_key_and_index_even_for_a_slot_named_row() {
    let allowed = |context: Context| async move {
        Ok(context.item_key() == Some("addButton") && context.item_index() == Some(1))
    };
    let members = Repeater::new("members")
        .deletable(allowed)
        .duplicable(allowed)
        .add_action_using(|_, action| async move { Ok(action.requires_confirmation(true)) })
        .delete_action_using(|_, action| async move { Ok(action.requires_confirmation(true)) })
        .duplicate_action_using(|_, action| async move { Ok(action.requires_confirmation(true)) })
        .schema([TextInput::new("name")]);
    let app = common::form_app(Form::new("settings").schema([members]));
    for (operation, count) in [("delete", 1), ("duplicate", 3)] {
        for (component, method) in [
            ("settings.members".to_owned(), operation),
            (
                format!("settings.members.addButton.@{operation}Button.button"),
                "action",
            ),
        ] {
            for (keys, expected) in [(["ada", "addButton"], count), (["addButton", "ada"], 2)] {
                let response = app.post(METHODS).json(common::call(
                    &component,
                    method,
                    json!({"item":"addButton"}),
                    json!({"members":keys, "members.ada.name":"Ada", "members.addButton.name":"Grace"}),
                )).await;
                let body = response.assert_ok().json();
                let actual = body["state"]["members"].as_array().map_or(2, Vec::len);
                assert_eq!(actual, expected, "{component} {method} {keys:?}");
            }
        }
    }
}

#[laravel::test]
async fn a_delete_form_cannot_override_the_opening_record_identity() {
    let members = Repeater::new("members")
        .record_identity(true)
        .delete_action_using(
            |_, action| async move { Ok(action.schema([TextInput::new("identity")])) },
        )
        .schema([TextInput::new("name")]);
    let app = common::form_app(Form::new("settings").schema([members]));
    for (opened, submitted) in [("previous", "current"), ("current", "unrelated")] {
        let response = app.post(METHODS).json(common::call(
            "settings.members.ada.@deleteButton.button", "applySurface", json!({
                "surface":"modal", "key":"modal", "mount":{"identity":opened},
                "request":common::call("form","submit",json!({}),json!({"identity":submitted}))
            }), json!({"members":["ada"], "members.ada._record":"current", "members.ada.name":"Ada"}),
        )).await;
        let body = response.assert_ok().json();
        if opened == "current" {
            assert_eq!(body["state"]["members"], json!([]));
            assert_eq!(body["result"]["result"], true);
        } else {
            assert!(body["result"]["errors"]["arguments"].is_string());
            assert!(body.get("state").is_none());
        }
    }
}

#[laravel::test]
async fn invalid_actions_and_fixed_surface_schemas_fail_startup_without_invoking_callbacks() {
    for component in [
        Component::from(Action::new("bad").schema([TextInput::new("name")]).url("/")),
        Action::new("bad")
            .schema([Text::new("Body")])
            .submit()
            .into(),
        Action::new("bad")
            .schema([Text::new("Body")])
            .close()
            .into(),
        Action::new("bad")
            .schema([Text::new("Body")])
            .modal(Modal::new().schema([Text::new("Conflict")]))
            .into(),
        Action::new("bad")
            .schema([Text::new("Body")])
            .modal(Modal::new().fill([("form", [("title", state("title"))])]))
            .into(),
        Action::new("bad")
            .schema([Text::new("Body")])
            .modal(Modal::new().apply_using("form", |_, _: Rename| async { Ok(()) }))
            .into(),
        Action::new("bad")
            .fill_form([("title", state("title"))])
            .action(Method::write(|_, _: Rename| async { Ok(()) }))
            .into(),
        Action::new("bad")
            .schema([Text::new("Body")])
            .fill_form_using(|_| async { Ok(()) })
            .into(),
        Action::new("bad").cancel_parent_actions("").into(),
        Action::new("bad").cancel_parent_actions_on_close("").into(),
        Action::new("save")
            .requires_confirmation(true)
            .submit_form("editor")
            .cancel_parent_actions(true)
            .into(),
        Action::new("bad")
            .modal(Modal::new().extra_footer_actions([Action::new("cancel")]))
            .into(),
        Action::new("bad")
            .url("/")
            .modal(Modal::new().extra_footer_actions([Action::new("submit")]))
            .into(),
        Action::new("bad")
            .schema([TextInput::new("name")])
            .action(Method::new(|_, _: IgnoredAny| async { Ok(()) }))
            .into(),
        Action::new("bad")
            .modal(Modal::new().schema([Action::new("same"), Action::new("same")]))
            .into(),
        Action::new("bad").modal(Modal::new().key("")).into(),
        Action::new("bad")
            .modal(Modal::new().schema([Action::new("footer")]))
            .into(),
        Action::new("bad")
            .modal(
                Modal::new()
                    .schema([Action::new("footer.cancel")])
                    .footer([Action::new("cancel").close()]),
            )
            .into(),
        CustomComponent::new("test", ())
            .surface("details", Modal::new())
            .into(),
        CustomComponent::new("test", ())
            .key("test")
            .surface("details", Modal::new())
            .method("surface", |_, _: IgnoredAny| async { Ok(()) })
            .into(),
    ] {
        let app =
            common::app([Panel::new("admin").pages([Page::new("settings").schema([component])])]);
        let _ = app.boot().await.expect_err("invalid configuration");
    }
    let modal = Modal::new().schema(|_: Context| async {
        Err::<Vec<Component>, _>(laravel::Error::msg("must not run"))
    });
    common::form_app(Form::new("settings").surface("editor", modal))
        .boot()
        .await
        .expect("lazy schema");
}
