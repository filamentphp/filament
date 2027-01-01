//! Typed action input and isolated form contexts.

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::IconSize;
use filament::actions::{Action, ActionFormModal, ActionGroup, ActionGroupItem};
use filament::expression::{state, when};
use filament::forms::{
    Form, KeyValue, Repeater, RichContentRenderer, RichEditor, Select, TextInput,
};
use filament::schemas::{
    Badge, Breakpoint, Button, Component, CustomComponent, Dropdown, DropdownItem, IconButton,
    Link, Method, Modal, Section, Text, Trigger,
};
use filament::{Color, Context, Heroicon, Page, Panel, Schema, Size, Subject, Upload, Width};
#[cfg(feature = "database")]
use laravel::db;
#[cfg(feature = "database")]
use laravel::http::{Next, Request, Response, middleware};
use laravel::rate_limit::Limit;
use laravel::testing::prelude::*;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde::de::IgnoredAny;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission, Submitted};

#[cfg(feature = "database")]
use crate::migrations::persistence as migrations;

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
async fn actions_reject_sizes_and_breakpoints_the_ui_cannot_draw() {
    for action in [
        Action::new("filter")
            .icon("heroicon-funnel")
            .trigger(Button::new().icon_size(IconSize::ExtraLarge)),
        Action::new("filter").trigger(Button::new().labeled_from(when(
            state("compact").is(true),
            Breakpoint::Default,
            Breakpoint::Md,
        ))),
        Action::new("filter").trigger(Button::new().labeled_from(Breakpoint::ContainerMd)),
        Action::new("filter")
            .trigger(Button::new().labeled_from(|_| async { Ok(Breakpoint::FallbackMd) })),
        Action::new("filter").trigger(Button::new().labeled_from(when(
            state("compact").is(true),
            Breakpoint::ContainerSm,
            Breakpoint::Md,
        ))),
        Action::new("filter")
            .icon("heroicon-funnel")
            .trigger(|trigger: Trigger| trigger.icon_size(IconSize::ExtraLarge)),
    ] {
        let app = common::form_app(Form::new("form").schema([action]));
        app.get(PAGE).await.assert_status(500);
    }
}

#[laravel::test]
async fn action_groups_reject_dropdown_heights_the_browser_cannot_apply_safely() {
    let group = || ActionGroup::new("tools").actions([Action::new("edit").url("/edit")]);
    // `DropdownPlacement` can't name an unsupported placement, so only the height can be wrong.
    for height in ["1px; background: red", "20"] {
        let app = common::form_app(
            Form::new("form").schema([group().dropdown(Dropdown::new().max_height(height))]),
        );
        app.get(PAGE).await.assert_status(500);
    }

    // The height must reach the browser as a fixed value, even when both branches are valid.
    let dropdown = Dropdown::new().max_height(when(state("compact").is(true), "10rem", "20rem"));
    let app = common::form_app(Form::new("form").schema([group().dropdown(dropdown)]));
    app.get(PAGE).await.assert_status(500);

    let app = common::form_app(
        Form::new("form").schema([group()
            .dropdown(|dropdown: Dropdown| dropdown.auto_placement())
            .dropdown(|dropdown: Dropdown| {
                dropdown.max_height(|_: Context| async { Ok("50vh".to_owned()) })
            })]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let group = page.prop("page.schema.0.schema.0").unwrap();
    let props = &group["props"];
    assert_eq!(props["trigger"], "iconButton");
    assert_eq!(props["dropdownPlacement"], "auto");
    assert_eq!(props["dropdownMaxHeight"], "50vh");
    assert!(props.get("dropdown").is_none());
    assert!(group["expressions"].get("dropdownMaxHeight").is_none());
}

#[laravel::test]
async fn only_a_group_with_a_menu_or_inside_one_draws_its_actions_as_dropdown_items() {
    let app = common::form_app(
        Form::new("form").schema([
            ActionGroup::new("list")
                .without_dropdown()
                .actions([Action::new("edit").link().url("/edit")]),
            ActionGroup::new("menu").actions([
                ActionGroupItem::from(
                    ActionGroup::new("row")
                        .button_group(true)
                        .actions([Action::new("edit").link().url("/edit")]),
                ),
                ActionGroup::new("section")
                    .without_dropdown()
                    .actions([Action::new("share").link().url("/share")])
                    .into(),
            ]),
        ]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let schema = page.prop("page.schema.0.schema").unwrap();
    assert_eq!(schema[0]["props"]["dropdown"], false);
    assert!(schema[0]["props"].get("buttonGroup").is_none());
    assert_eq!(schema[0]["schema"][0]["props"]["trigger"], "link");
    let menu = &schema[1]["schema"];
    for nested in [&menu[0], &menu[1]] {
        assert_eq!(nested["props"]["trigger"], "dropdownItem");
        assert_eq!(nested["schema"][0]["props"]["trigger"], "dropdownItem");
    }
    assert_eq!(menu[0]["props"]["buttonGroup"], true);
}

#[laravel::test]
async fn an_explicit_trigger_wins_over_a_default_in_any_order_using_its_size_then_callbacks_run() {
    let mut count = 0;
    let mut action = || {
        count += 1;
        Action::new(format!("edit{count}")).icon(Heroicon::Pencil)
    };
    let app = common::form_app(
        Form::new("form").schema([
            Component::from(action()),
            action()
                .link()
                .default_trigger(IconButton::new().size(Size::Small))
                .into(),
            action()
                .default_trigger(Link::new().size(Size::Small))
                .into(),
            action()
                .trigger(|trigger: Trigger| trigger.tooltip("First"))
                .default_trigger(Link::new().size(Size::Small))
                .trigger(|link: Link| link.tooltip("Second").size(Size::Large))
                .into(),
            action()
                .trigger(|trigger: Trigger| trigger.tooltip("Dropped"))
                .badge()
                .trigger(Badge::new())
                .into(),
            ActionGroup::new("more")
                .color(|_: Context| async { panic!("removed group color ran") })
                .without_color()
                .actions([action()
                    .link()
                    .trigger(|trigger: Trigger| trigger.tooltip("Edit it"))])
                .into(),
            ActionGroup::new("row")
                .button_group(true)
                .actions([action().link()])
                .into(),
            ActionGroup::new("menu")
                .actions([action().default_trigger(DropdownItem::new().badge("1"))])
                .into(),
            ActionGroup::new("list")
                .without_dropdown()
                .actions([action()])
                .into(),
            action()
                .trigger(Link::new().size(Size::Large))
                .default_trigger(IconButton::new().size(Size::Small))
                .into(),
        ]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let schema = page.prop("page.schema.0.schema").unwrap();
    let props = |index: usize| schema[index]["props"].clone();
    assert_eq!(props(0)["trigger"], "button");
    assert!(props(0).get("size").is_none());
    assert_eq!(props(1)["trigger"], "link");
    assert_eq!(props(1)["size"], "sm");
    assert_eq!(props(2)["trigger"], "link");
    assert_eq!(props(2)["size"], "sm");
    assert_eq!(props(3)["trigger"], "link");
    assert_eq!(props(3)["size"], "lg");
    assert_eq!(props(3)["tooltip"], "Second");
    assert_eq!(props(4)["trigger"], "badge");
    assert!(props(4).get("tooltip").is_none());
    assert_eq!(props(5)["trigger"], "iconButton");
    assert!(props(5).get("color").is_none());
    let item = &schema[5]["schema"][0]["props"];
    assert_eq!(item["trigger"], "dropdownItem");
    assert_eq!(item["tooltip"], "Edit it");
    assert_eq!(schema[6]["props"]["buttonGroup"], true);
    assert_eq!(schema[6]["schema"][0]["props"]["trigger"], "link");
    let item = &schema[7]["schema"][0]["props"];
    assert_eq!(item["trigger"], "dropdownItem");
    assert_eq!(item["badge"], "1");
    assert_eq!(schema[8]["props"]["dropdown"], false);
    assert_eq!(schema[8]["schema"][0]["props"]["trigger"], "button");
    assert_eq!(props(9)["trigger"], "link");
    assert_eq!(props(9)["size"], "lg");
}

#[laravel::test]
async fn dropdown_item_triggers_belong_only_in_a_dropdown_menu() {
    for component in [
        Component::from(Action::new("edit").trigger(DropdownItem::new())),
        ActionGroup::new("more")
            .actions([Action::new("edit").trigger(|_: Trigger| Button::new().into())])
            .into(),
        ActionGroup::new("more")
            .actions([Action::new("edit").trigger(|link: Link| link.size(Size::Small))])
            .into(),
        Action::new("edit")
            .icon_button()
            .trigger(|trigger: Trigger| trigger.tooltip("Edit"))
            .into(),
    ] {
        let app = common::form_app(Form::new("form").schema([component]));
        app.get(PAGE).await.assert_status(500);
    }
}

#[laravel::test]
async fn actions_groups_and_dialogs_accept_heroicons_and_icon_expressions() {
    let icon = when(
        state("title").is("Draft"),
        Heroicon::Trash,
        Heroicon::OutlinedTrash,
    );
    let app = common::form_app(
        Form::new("settings").schema([ActionGroup::new("tools").icon(Heroicon::Plus).actions([
            Action::new("remove")
                .icon(icon.clone())
                .modal(Modal::new().icon(icon)),
            Action::new("copy")
                .icon(Heroicon::DocumentDuplicate)
                .modal(Modal::new().icon(Heroicon::Envelope)),
        ])]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let group = page.prop("page.schema.0.schema.0").unwrap();
    assert_eq!(group["props"]["icon"], "heroicon-plus");
    let remove = &group["schema"][0];
    for component in [remove, &remove["surfaces"]["modal"]] {
        assert_eq!(component["props"]["icon"], "heroicon-o-trash");
        assert_eq!(
            component["expressions"]["icon"]["if"][1]["value"],
            "heroicon-trash"
        );
    }
    let copy = &group["schema"][1];
    assert_eq!(copy["props"]["icon"], "heroicon-document-duplicate");
    assert_eq!(
        copy["surfaces"]["modal"]["props"]["icon"],
        "heroicon-envelope"
    );
}

#[laravel::test]
async fn nested_groups_render_optional_settings_and_address_their_actions() {
    let action = Action::new("invite")
        .arguments([("another", false)])
        .open_from_url(true)
        .icon("heroicon-plus")
        .trigger(|item: DropdownItem| {
            item.badge(|_: Context| async { Ok("New".to_owned()) })
                .tooltip("Add member")
        })
        .success_notification_title("Prepared")
        .key_bindings(["mod+i"])
        .extra_attributes([("data-flag", "yes")])
        .modal(
            Modal::new()
                .lazy(false)
                .sticky_footer(true)
                .width(Width::TwoExtraLarge)
                .close_button(false)
                .extra_footer_actions([Action::new("another")
                    .submit()
                    .reset_form_after_submit([])
                    .arguments([("another", true)])]),
        )
        .schema([TextInput::new("title").required(true)])
        .action(Method::write(|context, _: Rename| async move {
            Ok(context.arguments().clone())
        }));
    let app = common::form_app(
        Form::new("form").schema([ActionGroup::new("tools").actions([ActionGroup::new("more")
            .button_group(true)
            .actions([action])])]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let group = page.prop("page.schema.0.schema.0").unwrap();
    assert_eq!(group["type"], "action-group");
    assert!(group["props"].get("buttonGroup").is_none());
    let nested = &group["schema"][0];
    assert_eq!(nested["props"]["buttonGroup"], true);
    let invite = &nested["schema"][0];
    assert_eq!(invite["key"], "form.tools.more.invite");
    let props = &invite["props"];
    assert_eq!(props["arguments"], json!({"another":false}));
    assert_eq!(props["trigger"], "dropdownItem");
    assert_eq!(props["badge"], "New");
    assert_eq!(props["tooltip"], "Add member");
    assert_eq!(props["openFromUrl"], true);
    assert_eq!(props["keyBindings"], json!(["mod+i"]));
    assert_eq!(props["extraAttributes"], json!({"data-flag":"yes"}));
    let modal = &invite["surfaces"]["modal"];
    assert_eq!(modal["props"]["width"], "2xl");
    assert_eq!(modal["props"]["stickyFooter"], true);
    assert_eq!(modal["props"]["closeButton"], false);
    assert!(modal["props"].get("stickyHeader").is_none());
    let another = &modal["content"]["schema"][1]["schema"][1]["props"];
    assert_eq!(another["resetFormAfterSubmit"], json!([]));
    assert_eq!(another["arguments"], json!({"another":true}));
    let response = app
        .post(METHODS)
        .json(common::call(
            "form.tools.more.invite",
            "applySurface",
            json!({
                "surface":"modal", "key":"modal", "mount":{"another":true},
                "request":common::call("form", "submit", json!({}), json!({"title":"Draft"}))
            }),
            json!({}),
        ))
        .await;
    assert_eq!(
        response.assert_ok().json()["result"]["result"],
        json!({"another":true})
    );
}

#[laravel::test]
async fn confirmation_and_parent_cancellation_settings_can_be_replaced_or_cleared() {
    let app = common::form_app(
        Form::new("settings").schema([
            Action::new("visit")
                .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }))
                .hidden_trigger(true)
                .modal(Modal::new().heading("Keep this heading"))
                .hidden_trigger(false)
                .requires_confirmation(true)
                .cancel_parent_actions("editor")
                .cancel_parent_actions(true)
                .cancel_parent_actions_on_close("editor"),
            Action::new("back")
                .hidden_trigger(true)
                .requires_confirmation(true)
                .requires_confirmation(false)
                .cancel_parent_actions(true)
                .cancel_parent_actions(false)
                .cancel_parent_actions_on_close("editor")
                .cancel_parent_actions_on_close(false),
            Action::new("rename")
                .hidden_trigger(true)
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
    assert!(actions[0]["props"].get("hiddenTrigger").is_none());
    assert_eq!(actions[0]["props"]["cancelParentActions"], true);
    assert_eq!(actions[0]["props"]["cancelParentActionsOnClose"], "editor");
    for name in [
        "hiddenTrigger",
        "surface",
        "actionName",
        "cancelParentActions",
        "cancelParentActionsOnClose",
    ] {
        assert!(actions[1]["props"].get(name).is_none());
    }
    assert_eq!(actions[2]["props"]["actionName"], "rename");
    assert_eq!(actions[2]["props"]["hiddenTrigger"], true);
    assert_eq!(actions[2]["surfaces"]["modal"]["applyForm"], "form");
    assert!(actions[2]["props"].get("requiresConfirmation").is_none());
}

#[laravel::test]
async fn modal_callbacks_edit_the_default_confirmation_once_in_declaration_order() {
    let mut edits = Vec::new();
    let action = Action::new("leave")
        .url("/admin")
        .requires_confirmation(true)
        .modal(|modal: Modal| {
            edits.push("description");
            modal.description("Exit the editor").heading("Old")
        })
        .modal(|modal: Modal| {
            edits.push("heading");
            modal.heading("Leave?")
        });
    assert_eq!(edits, ["description", "heading"]);

    let app = common::form_app(Form::new("settings").schema([action]));
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let action = page.prop("page.schema.0.schema.0").unwrap();
    assert_eq!(action["props"]["requiresConfirmation"], true);
    let modal = &action["surfaces"]["modal"]["props"];
    assert_eq!(modal["heading"], "Leave?");
    assert_eq!(modal["description"], "Exit the editor");
    assert_eq!(modal.get("submitActionLabel"), Some(&json!("Confirm")));
    assert_eq!(modal.get("cancelActionLabel"), Some(&json!("Cancel")));
}

#[laravel::test]
async fn replacing_and_customizing_the_modal_keeps_the_confirmation_condition() {
    let action = Action::new("leave")
        .url("/admin")
        .modal(|modal: Modal| {
            modal
                .lazy(true)
                .description(|_: Context| async { panic!("replaced description") })
        })
        .requires_confirmation(|_: Context| async { Ok(false) })
        .modal(Modal::new().heading("Old").description("Exit the editor"))
        .modal(|modal: Modal| {
            modal
                .heading("Leave?")
                .slide_over(true)
                .submit_action_label("Leave")
                .cancel_action_label("Stay")
                .cancel_action(|action: Action| action.link())
                .extra_footer_actions([Action::new("help").url("/help")])
                .submit_action(false)
        });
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
    assert_eq!(footer[0]["key"], "footer.help");
    assert_eq!(footer[1]["props"]["trigger"], "link");
}

#[laravel::test]
async fn a_callback_can_replace_the_modal_and_clearing_it_keeps_the_operation_and_condition() {
    let app = common::form_app(
        Form::new("settings").schema([
            Action::new("leave")
                .url("/admin")
                .modal(Modal::new().heading("Old").slide_over(true))
                .modal(|_| Modal::new().heading("Leave?")),
            Action::new("direct")
                .url("/admin")
                .modal(|modal: Modal| modal.heading("Old"))
                .without_modal(),
            Action::new("confirm")
                .url("/admin")
                .requires_confirmation(true)
                .modal(|modal: Modal| modal.heading("Old"))
                .without_modal(),
        ]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let actions = page.prop("page.schema.0.schema").unwrap();
    let modal = &actions[0]["surfaces"]["modal"]["props"];
    assert_eq!(modal["heading"], "Leave?");
    assert!(modal.get("slideOver").is_none());
    assert_eq!(actions[1]["props"]["url"], "/admin");
    assert!(actions[1]["props"].get("surface").is_none());
    assert_eq!(actions[2]["props"]["requiresConfirmation"], true);
    assert_eq!(actions[2]["props"]["url"], "/admin");
    assert_eq!(
        actions[2]["surfaces"]["modal"]["props"]["heading"],
        "Confirm"
    );
}

#[laravel::test]
async fn mandatory_modals_never_evaluate_or_advertise_a_confirmation_condition() {
    let unused = |_: Context| async { panic!("unused condition") };
    let app = common::form_app(
        Form::new("settings").schema([
            Action::new("info")
                .column_span(2)
                .column_span_full()
                .schema(|_| async { Ok(Schema::new(["Details", "0"]).columns(2).dense(true)) })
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
                .modal(Modal::new().heading("Help"))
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
    assert_eq!(actions[0]["columnSpan"], json!({"default":"full","lg":2}));
    assert_eq!(
        info["content"]["schemaLayout"],
        json!({"columns":{"lg":2}, "gap":"compact"})
    );
    assert_eq!(info["action"], false);
    assert!(info["applyForm"].is_null());
    assert_eq!(info["content"]["schema"][0]["props"]["content"], "Details");
    assert_eq!(info["content"]["schema"][1]["props"]["content"], "0");
}

#[laravel::test]
async fn fields_can_distinguish_unavailable_immediate_confirmed_and_editable_actions() {
    let app = common::form_app(Form::new("post").schema([Text::new(
        |context: Context| async move {
            let action = Action::new("insert")
                .action(Method::write(|_, data: Value| async move { Ok(data) }))
                .requires_confirmation(|_: Context| async { Ok(true) });
            assert!(matches!(
                action.action_form_modal(&context).await?,
                ActionFormModal::Dialog { name, .. } if name == "insert"
            ));
            assert!(!action.has_action_schema());
            let action = action.requires_confirmation(false);
            assert!(matches!(
                action.action_form_modal(&context).await?,
                ActionFormModal::Immediate
            ));
            for unavailable in [
                action.clone().authorize(false),
                action.clone().hidden(true),
                action.clone().disabled(true),
            ] {
                assert!(matches!(
                    unavailable.action_form_modal(&context).await?,
                    ActionFormModal::Unavailable
                ));
            }
            let action = action.schema(Schema::default());
            assert!(action.has_action_schema());
            assert!(matches!(
                action.action_form_modal(&context).await?,
                ActionFormModal::Dialog { .. }
            ));
            let error = action
                .validate_parent_form(true)
                .action_form_modal(&context)
                .await
                .unwrap_err();
            assert!(error.to_string().contains("validate_parent_form()"));
            let error = Action::new("read")
                .schema(Schema::default())
                .action_form_modal(&context)
                .await
                .unwrap_err();
            assert!(error.to_string().contains("writing action"));
            Ok("Checked".to_owned())
        },
    )]));
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.content", "Checked");
}

#[laravel::test]
async fn opening_arguments_are_nested_edits_not_trusted_form_fills() {
    let action = Action::new("edit")
        .fill_form::<(_, ())>(|_: Context| async { panic!("replaced loader") })
        .fill_form_from_argument("config")
        .modal(Modal::new().lazy(false))
        .schema((
            TextInput::new("heading")
                .required(true)
                .fill_using(|_, value| async move {
                    assert_eq!(value, "");
                    Ok(value)
                }),
            TextInput::new("owner")
                .default("staff")
                .disabled(true)
                .submitted_when_disabled(true),
            TextInput::new("secret")
                .default("private")
                .hidden(true)
                .submitted_when_hidden(true),
            Repeater::new("links")
                .default_items(0)
                .max_items_for_processing(1)
                .schema((
                    TextInput::new("label"),
                    TextInput::new("source")
                        .disabled(true)
                        .default("site")
                        .submitted_when_disabled(true),
                    Repeater::new("tags").simple(TextInput::new("tag")),
                )),
            KeyValue::new("attributes"),
            RichEditor::new("intro"),
        ))
        .action(Method::write(|_, data: Value| async move { Ok(data) }));
    let app = common::form_app(Form::new("post").schema([action]));
    let prepare = |config: Value| {
        common::call(
            "post.edit",
            "prepareSurface",
            json!({"surface":"modal", "mount":{"config": config}}),
            json!({}),
        )
    };
    let config = json!({"heading":"Old", "owner":"forged", "secret":"forged", "other":"unknown",
        "links":[{"label":"Shop", "source":"forged", "tags":["new"]}], "attributes":{"title":"Home"}, "intro":"<p>Hello</p>"});
    let response = app.post(METHODS).json(prepare(config.clone())).await;
    let mut state = response.assert_ok().json()["result"]["schema"][0]["props"]["state"].clone();
    assert_eq!(state["heading"], "Old");
    assert_eq!(state["owner"], "staff");
    assert!(state.get("secret").is_none() && state.get("other").is_none());
    assert_eq!(state["links.0.label"], "Shop");
    assert_eq!(state["links.0.source"], "site");
    assert_eq!(state["links.0.tags.0.tag"], "new");
    assert_eq!(state["attributes.0.key"], "title");
    assert!(state["intro"]["document"].is_string());
    state["heading"] = json!("Edited");
    state["links.0.source"] = json!("forged");
    state["secret"] = json!("forged");
    let response = app
        .post(METHODS)
        .json(common::call(
            "post.edit",
            "applySurface",
            json!({"surface":"modal", "key":"modal", "mount":{"config":config},
        "request":{"component":"form", "method":"submit", "state":state, "arguments":{}}}),
            json!({}),
        ))
        .await;
    assert_eq!(
        response.assert_ok().json()["result"]["result"],
        json!({"heading":"Edited", "owner":"staff", "secret":"private",
        "links":[{"label":"Shop", "source":"site", "tags":["new"]}], "attributes":{"title":"Home"}, "intro":"<p>Hello</p>"})
    );
    for invalid in [
        json!("invalid"),
        json!({"links":[{},{}]}),
        json!({"links":[false]}),
        json!({"links":{"forged":{}}}),
    ] {
        app.post(METHODS)
            .json(prepare(invalid))
            .await
            .assert_status(422);
    }
}

#[laravel::test]
async fn opening_argument_rows_expose_only_their_keys_to_an_earlier_default() {
    let action = Action::new("edit")
        .fill_form_from_argument("config")
        .schema((
            TextInput::new("summary")
                .default(|context: Context| async move { Ok(context.get("links").to_string()) }),
            Repeater::new("links")
                .default_items(0)
                .schema([TextInput::new("source").disabled(true).default("site")]),
        ))
        .action(Method::write(|_, data: Value| async move { Ok(data) }));
    let app = common::form_app(Form::new("post").schema([action]));
    let config = json!({"links":[{"source":"forged", "unknown":"secret"}]});
    let response = app
        .post(METHODS)
        .json(common::call(
            "post.edit",
            "prepareSurface",
            json!({"surface":"modal", "mount":{"config":config}}),
            json!({}),
        ))
        .await;
    let state = &response.assert_ok().json()["result"]["schema"][0]["props"]["state"];
    assert_eq!(state["summary"], r#"{"0":{}}"#);
    assert_eq!(state["links.0.source"], "site");
}

#[laravel::test]
async fn opening_arguments_use_the_field_selected_by_the_draft() {
    let action = Action::new("edit")
        .fill_form_from_argument("config")
        .schema((
            TextInput::new("format"),
            Section::new("Post").schema(|context: Context| async move {
                let body: Component = if context.get("format") == "rich" {
                    RichEditor::new("body").into()
                } else {
                    TextInput::new("body").into()
                };
                Ok([
                    body,
                    Select::new("tags")
                        .options([("a", "A"), ("b", "B")])
                        .multiple(context.get("format") == "multi")
                        .into(),
                ])
            }),
        ))
        .action(Method::write(|_, data: Value| async move { Ok(data) }));
    let app = common::form_app(Form::new("post").schema([action]));
    for (path, config) in [
        ("body", json!({"format":"rich", "body":"<p>Draft</p>"})),
        ("tags", json!({"format":"multi", "tags":["a", "b"]})),
    ] {
        let mut arguments = json!({"surface":"modal", "key":"modal", "mount":{"config":config}});
        let response = app
            .post(METHODS)
            .json(common::call(
                "post.edit",
                "prepareSurface",
                arguments.clone(),
                json!({}),
            ))
            .await;
        let state = &response.assert_ok().json()["result"]["schema"][0]["props"]["state"];
        if path == "body" {
            assert!(state["body"]["document"].is_string());
            assert_eq!(
                RichContentRenderer::new(state["body"].clone()).to_text(),
                "Draft"
            );
        } else {
            assert_eq!(state["tags"], config["tags"]);
        }
        arguments["request"] =
            json!({"component":"form","method":"submit","arguments":{},"state":state});
        let response = app
            .post(METHODS)
            .json(common::call(
                "post.edit",
                "applySurface",
                arguments,
                json!({}),
            ))
            .await;
        assert_eq!(
            response.assert_ok().json()["result"]["result"][path],
            config[path]
        );
    }
}

#[laravel::test]
async fn opening_arguments_keep_the_original_list_when_the_collection_schema_changes() {
    let action = Action::new("edit")
        .fill_form_from_argument("config")
        .schema((
            TextInput::new("format"),
            Section::new("Post").schema(|context: Context| async move {
                let tags: Component = match context.get_string("format").as_deref() {
                    Some("select") => Select::new("tags")
                        .options([("one", "One"), ("two", "Two")])
                        .multiple(true)
                        .into(),
                    Some("alt") => Repeater::new("tags").simple(TextInput::new("name")).into(),
                    Some("short") => Repeater::new("tags")
                        .max_items_for_processing(1)
                        .simple(TextInput::new("tag"))
                        .into(),
                    _ => Repeater::new("tags").simple(TextInput::new("tag")).into(),
                };
                Ok([tags])
            }),
        ))
        .action(Method::write(|_, data: Value| async move { Ok(data) }));
    let app = common::form_app(Form::new("post").schema([action]));
    for format in ["plain", "alt", "select", "short"] {
        let config = json!({"format":format,"tags":["two","one"]});
        let mut arguments = json!({"surface":"modal", "key":"modal", "mount":{"config":config}});
        let response = app
            .post(METHODS)
            .json(common::call(
                "post.edit",
                "prepareSurface",
                arguments.clone(),
                json!({}),
            ))
            .await;
        if format == "short" {
            response.assert_status(422);
            arguments["request"] = json!({"component":"form","method":"submit","arguments":{},
                "state":{"format":"short","tags":["0","1"],"tags.0.tag":"two","tags.1.tag":"one"}});
            app.post(METHODS)
                .json(common::call(
                    "post.edit",
                    "applySurface",
                    arguments,
                    json!({}),
                ))
                .await
                .assert_status(422)
                .assert_invalid(&["tags"]);
            continue;
        }
        let state = &response.assert_ok().json()["result"]["schema"][0]["props"]["state"];
        match format {
            "select" => assert_eq!(state["tags"], config["tags"]),
            "alt" => assert_eq!(state["tags.0.name"], "two"),
            _ => assert_eq!(state["tags.0.tag"], "two"),
        }
        arguments["request"] =
            json!({"component":"form","method":"submit","arguments":{},"state":state});
        app.post(METHODS)
            .json(common::call(
                "post.edit",
                "applySurface",
                arguments.clone(),
                json!({}),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.result", config);
        if format == "select" {
            arguments["request"]["state"]["tags"] = json!(["unknown"]);
            let response = app
                .post(METHODS)
                .json(common::call(
                    "post.edit",
                    "applySurface",
                    arguments,
                    json!({}),
                ))
                .await;
            assert!(response.assert_ok().json()["result"]["errors"]["tags"].is_string());
        }
    }
}

#[laravel::test]
async fn a_tighter_repeater_never_resolves_its_over_budget_item_schemas() {
    for select in [false, true] {
        let calls = Arc::new(AtomicUsize::new(0));
        let counter = calls.clone();
        let submissions = Arc::new(AtomicUsize::new(0));
        let writes = submissions.clone();
        let action = Action::new("edit")
            .fill_form_from_argument("config")
            .schema((
                TextInput::new("format"),
                Section::new("Post").schema(move |context: Context| {
                    let counter = counter.clone();
                    async move {
                        let tags = Repeater::new("tags").default_items(0);
                        let field: Component = if context.get("format") == "short" {
                            tags.max_items_for_processing(1)
                                .schema(move |_: Context| {
                                    counter.fetch_add(1, Ordering::Relaxed);
                                    async { Ok([TextInput::new("name")]) }
                                })
                                .into()
                        } else if select {
                            Select::new("tags").multiple(true).into()
                        } else {
                            tags.schema([TextInput::new("name")]).into()
                        };
                        Ok([field])
                    }
                }),
            ))
            .action(Method::write(move |_, data: Value| {
                writes.fetch_add(1, Ordering::Relaxed);
                async move { Ok(data) }
            }));
        let app = common::form_app(Form::new("post").schema([action]));
        let config = json!({"format":"short","tags":[{"name":"two"},{"name":"one"}]});
        let mut arguments = json!({"surface":"modal", "key":"modal", "mount":{"config":config}});
        let open = app
            .post(METHODS)
            .json(common::call(
                "post.edit",
                "prepareSurface",
                arguments.clone(),
                json!({}),
            ))
            .await;
        let opening_calls = calls.swap(0, Ordering::Relaxed);
        arguments["request"] = json!({"component":"form","method":"submit","arguments":{},
        "state":{"format":"short","tags":["0","1"],"tags.0.name":"two","tags.1.name":"one"}});
        let apply = app
            .post(METHODS)
            .json(common::call(
                "post.edit",
                "applySurface",
                arguments,
                json!({}),
            ))
            .await;
        assert_eq!((opening_calls, calls.load(Ordering::Relaxed)), (0, 0));
        open.assert_status(422).assert_invalid(&["tags"]);
        apply.assert_status(422).assert_invalid(&["tags"]);
        assert_eq!(submissions.load(Ordering::Relaxed), 0);

        let config = json!({"format":"short","tags":[{"name":"one"}]});
        let mut arguments = json!({"surface":"modal", "key":"modal", "mount":{"config":config}});
        let response = app
            .post(METHODS)
            .json(common::call(
                "post.edit",
                "prepareSurface",
                arguments.clone(),
                json!({}),
            ))
            .await;
        let state = &response.assert_ok().json()["result"]["schema"][0]["props"]["state"];
        assert!(calls.load(Ordering::Relaxed) > 0);
        arguments["request"] =
            json!({"component":"form","method":"submit","arguments":{},"state":state});
        app.post(METHODS)
            .json(common::call(
                "post.edit",
                "applySurface",
                arguments,
                json!({}),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.result", config);
        assert_eq!(submissions.load(Ordering::Relaxed), 1);
    }
}

#[laravel::test]
async fn a_replaced_repeater_does_not_limit_an_opened_or_submitted_multiple_select() {
    let action = Action::new("edit")
        .fill_form_from_argument("config")
        .schema((
            TextInput::new("kind"),
            Section::new("Format").schema(|context: Context| async move {
                Ok((context.get("kind") == "post")
                    .then(|| TextInput::new("format"))
                    .into_iter()
                    .collect::<Vec<_>>())
            }),
            Section::new("Post").schema(|context: Context| async move {
                let tags: Component = if context.get("format") == "select" {
                    Select::new("tags")
                        .options([("one", "One"), ("two", "Two")])
                        .multiple(true)
                        .into()
                } else {
                    Repeater::new("tags")
                        .max_items_for_processing(1)
                        .default_items(0)
                        .simple(
                            TextInput::new("tag")
                                .hidden(|_: Context| async { panic!("over-budget row expanded") }),
                        )
                        .into()
                };
                Ok([tags])
            }),
        ))
        .action(Method::write(|_, data: Value| async move { Ok(data) }));
    let app = common::form_app(Form::new("post").schema([action]));
    for format in ["select", "rows"] {
        let config = json!({"kind":"post","format":format, "tags":["two","one"]});
        let mut arguments = json!({"surface":"modal", "key":"modal", "mount":{"config":config}});
        let response = app
            .post(METHODS)
            .json(common::call(
                "post.edit",
                "prepareSurface",
                arguments.clone(),
                json!({}),
            ))
            .await;
        let state = if format == "rows" {
            response.assert_status(422);
            config.clone()
        } else {
            let state = &response.assert_ok().json()["result"]["schema"][0]["props"]["state"];
            assert_eq!(state["tags"], config["tags"]);
            state.clone()
        };
        arguments["request"] =
            json!({"component":"form","method":"submit","arguments":{},"state":state});
        let result = app
            .post(METHODS)
            .json(common::call(
                "post.edit",
                "applySurface",
                arguments,
                json!({}),
            ))
            .await;
        if format == "rows" {
            result.assert_status(422);
        } else {
            result.assert_ok().assert_json_path("result.result", config);
        }
    }
}

#[laravel::test]
async fn an_initial_repeater_checks_the_argument_shape_only_if_it_survives_the_draft() {
    let action = Action::new("edit")
        .fill_form_from_argument("config")
        .schema((
            TextInput::new("format"),
            Section::new("Post").schema(|context: Context| async move {
                let tags: Component = match context.get_string("format").as_deref() {
                    Some("select") => Select::new("tags")
                        .options([("one", "One"), ("two", "Two")])
                        .multiple(true)
                        .into(),
                    Some("text") => TextInput::new("tags").into(),
                    _ => Repeater::new("tags")
                        .schema([TextInput::new("name")])
                        .into(),
                };
                Ok([tags])
            }),
        ))
        .action(Method::write(|_, data: Value| async move { Ok(data) }));
    let app = common::form_app(Form::new("post").schema([action]));
    for (format, tags) in [
        ("select", json!(["two", "one"])),
        ("text", json!("two, one")),
        ("rows", json!(["two", "one"])),
        ("rows", json!("two, one")),
    ] {
        let config = json!({"format":format, "tags":tags});
        let mut arguments = json!({"surface":"modal", "key":"modal", "mount":{"config":config}});
        let response = app
            .post(METHODS)
            .json(common::call(
                "post.edit",
                "prepareSurface",
                arguments.clone(),
                json!({}),
            ))
            .await;
        if format == "rows" {
            response.assert_status(422);
            continue;
        }
        let state = &response.assert_ok().json()["result"]["schema"][0]["props"]["state"];
        assert_eq!(state["tags"], tags);
        arguments["request"] =
            json!({"component":"form","method":"submit","arguments":{},"state":state});
        app.post(METHODS)
            .json(common::call(
                "post.edit",
                "applySurface",
                arguments,
                json!({}),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.result", config);
    }
}

#[laravel::test]
async fn an_opening_argument_never_authorizes_a_file_reference() {
    let action = Action::new("edit")
        .fill_form_from_argument("config")
        .schema([RichEditor::new("body")
            .upload(Upload::new("photos").resolve_existing_using(|_, _| async { Ok(None) }))])
        .action(Method::write(|_, _: Value| async { Ok(()) }));
    let app = common::form_app(Form::new("post").schema([action]));
    let mount = json!({"config":{"body":"<img data-id=\"private.png\">"}});
    let response = app
        .post(METHODS)
        .json(common::call(
            "post.edit",
            "prepareSurface",
            json!({"surface":"modal", "mount":mount}),
            json!({}),
        ))
        .await;
    response
        .assert_ok()
        .assert_json_missing_path("result.schema.0.schema.0.props.fileAttachments.previews");
    let state = &response.json()["result"]["schema"][0]["props"]["state"];
    assert!(
        state["body"]["document"]
            .as_str()
            .unwrap()
            .contains("private.png")
    );
    app.post(METHODS)
        .json(common::call(
            "post.edit",
            "applySurface",
            json!({"surface":"modal", "key":"modal", "mount":mount,
        "request":{"component":"form", "method":"submit", "state":state, "arguments":{}}}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path(
            "result.errors.body",
            "An image is unavailable. Remove or replace it and try again.",
        );
}

#[laravel::test]
async fn an_action_form_loads_from_the_opening_owner_before_field_transforms() {
    let action = Action::new("rename")
        .fill_form_from_argument("config")
        .fill_form([("other", state("title"))])
        .fill_form(|context: Context| async move {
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
        .fill_form::<(_, ())>(|_: Context| async { panic!("replaced loader") })
        .fill_form([("title", state("title"))])
        .modal(Modal::new().lazy(false))
        .action(Method::write(|_, _: Rename| async { Ok(()) }));
    let app =
        common::form_app(Form::new("settings").schema((TextInput::new("title"), action, browser)));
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
async fn a_custom_submit_action_reads_live_form_state_and_keeps_the_form_handler() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .schema([TextInput::new("name").default("Asha").live(true)])
            .submit_action(|_: Action| -> Action { panic!("replaced customization") })
            .submit_action(|action: Action| {
                action
                    .label(|context: Context| async move {
                        Ok(format!("Save {}", context.get_string("name").unwrap()))
                    })
                    .requires_confirmation(true)
            })
            .submit_action_label("Save profile"),
    );

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let action = page.prop("page.schema.0.schema.1.schema.0").unwrap();
    assert_eq!(action["props"]["label"], "Save Asha");
    assert_eq!(action["props"]["submit"], true);
    assert_eq!(action["props"]["requiresConfirmation"], true);
    assert_eq!(action["surfaces"]["modal"]["props"]["heading"], "Save Asha");

    let state = json!({"name":"Ben"});
    let updated = app
        .post(METHODS)
        .json(common::update("name", &state))
        .await
        .assert_ok()
        .json();
    let action = &updated["schema"][1]["schema"][0];
    assert_eq!(action["props"]["label"], "Save Ben");
    assert_eq!(action["surfaces"]["modal"]["props"]["heading"], "Save Ben");

    app.post(METHODS)
        .json(common::submit(state.clone()))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(state));
}

#[laravel::test]
async fn removing_resetting_or_hiding_the_submit_action_skips_its_customization() {
    let form = Form::new("settings")
        .schema([TextInput::new("name")])
        .submit_action_label("Save profile")
        .submit_action(|_: Action| -> Action { panic!("unused customization") });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([
        form.clone().submit_action(false),
        form.clone()
            .key("reset")
            .submit_action(false)
            .submit_action(true),
        form.key("hidden").submit_action_label(""),
    ])])]);

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let forms = page.prop("page.schema").unwrap();
    assert_eq!(forms[0]["props"]["submitActionLabel"], json!(null));
    assert_eq!(forms[1]["props"]["submitActionLabel"], "Save profile");
    assert_eq!(forms[2]["props"]["submitActionLabel"], json!(null));
    for form in forms.as_array().unwrap() {
        assert_eq!(form["schema"].as_array().unwrap().len(), 1);
    }
}

#[laravel::test]
async fn default_footer_customizations_keep_local_keys_and_skip_unused_callbacks() {
    let app = common::form_app(
        Form::new("settings").schema([
            Action::new("visit").url("/admin").modal(
                Modal::new()
                    .cancel_action(|_: Action| -> Action { panic!("replaced callback") })
                    .cancel_action(false)
                    .submit_action(|action: Action| action.label("Leave").link())
                    .extra_footer_actions([Action::new("help").url("/help")]),
            ),
            Action::new("details").modal(
                Modal::new()
                    .submit_action(|_: Action| -> Action { panic!("no operation") })
                    .cancel_action(|_: Action| Action::new("back").close())
                    .extra_footer_actions([Action::new("help").url("/help")]),
            ),
            Action::new("save").submit().modal(
                Modal::new()
                    .submit_action(|_: Action| -> Action { panic!("custom footer") })
                    .footer_actions([Action::new("finish").submit()])
                    .extra_footer_actions([Action::new("finish")])
                    .cancel_action(|_: Action| -> Action { panic!("custom footer") }),
            ),
            Action::new("restore")
                .url("/admin")
                .modal(Modal::new().cancel_action(false).cancel_action(true)),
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
    assert_eq!(footer(0).len(), 2);
    assert_eq!(footer(0)[0]["key"], "footer.submit");
    assert_eq!(footer(0)[0]["props"]["label"], "Leave");
    assert!(footer(0)[0]["props"].get("modalLabel").is_none());
    assert_eq!(footer(0)[1]["key"], "footer.help");
    assert_eq!(footer(1).len(), 2);
    assert_eq!(footer(1)[0]["key"], "footer.help");
    assert_eq!(footer(1)[1]["key"], "footer.cancel");
    assert_eq!(footer(2).len(), 1);
    assert_eq!(footer(2)[0]["key"], "footer.finish");
    assert_eq!(footer(3).len(), 2);
    assert_eq!(footer(3)[0]["key"], "footer.submit");
    assert_eq!(footer(3)[1]["key"], "footer.cancel");
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "each footer action and group submits its own selection of drafts"
)]
async fn default_footer_actions_and_groups_share_only_their_selected_drafts() {
    let editor = Form::new("editor").schema([TextInput::new("title").default("Draft")]);
    let tools = ActionGroup::new("tools")
        .parent_form(false)
        .parent_form("details.editor")
        .column_span_full()
        .hidden(state("title").is("Hidden"))
        .disabled(state("title").is("Locked"))
        .actions([Action::new("reset")
            .parent_form(false)
            .label(|context: Context| async move { Ok(context.get_string("title").unwrap()) })
            .action(Method::write(|context, _: IgnoredAny| async move {
                let previous = context.get("title");
                context.set("title", "Reset");
                context.replace_action("preview", json!({}))?;
                Ok(previous)
            }))]);
    let details = Section::new("Details")
        .key("details")
        .schema(|_: Context| async {
            Ok([Form::new("editor").schema([TextInput::new("title").default("Other")])])
        });
    let edit = Action::new("edit").modal(
        Modal::new()
            .lazy(false)
            .schema((
                editor.clone().submit_action(|action: Action| action.link()),
                details,
            ))
            .apply_using("editor", |_, _: Rename| async { Ok(()) })
            .extra_footer_actions([
                ActionGroupItem::from(
                    Action::new("check")
                        .column_span_full()
                        .column_start(|context: Context| async move {
                            Ok(if context.get("title") == "Draft" {
                                2
                            } else {
                                1
                            })
                        })
                        .parent_form("missing")
                        .parent_form(true),
                ),
                tools.into(),
                Action::new("another").submit_form("editor").into(),
            ]),
    );
    let app = common::form_app(
        Form::new("settings").schema([
            edit,
            Action::new("view").modal(
                Modal::new()
                    .lazy(false)
                    .schema([editor])
                    .footer_actions([Action::new("check")]),
            ),
        ]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let actions = page.prop("page.schema.0.schema").unwrap();
    let body = &actions[0]["surfaces"]["modal"]["content"]["schema"];
    let editor = &body[0]["schema"];
    assert_eq!(editor[1]["schema"][0]["key"], "editor.submitAction.submit");
    assert_eq!(editor[2]["schema"][0]["key"], "editor.modalFooter.check");
    assert_eq!(editor[2]["schema"][0]["columnStart"], json!({"lg":2}));
    let group = &body[1]["schema"][0]["schema"][1]["schema"][0];
    assert_eq!(group["type"], "action-group");
    assert_eq!(group["schema"][0]["props"]["label"], "Other");
    let footer = &body[2]["schema"];
    assert_eq!(footer[0]["props"]["submit"], true);
    assert_eq!(footer[1]["props"]["form"], "editor");
    assert!(footer[1].get("columnSpan").is_none());
    assert!(footer[1].get("columnStart").is_none());
    assert_eq!(
        footer[2]["props"]["action"],
        "details.editor.modalFooter.tools"
    );
    assert_eq!(footer[2]["columnSpan"], json!({"default":"full"}));
    assert_eq!(footer[3]["props"]["submit"], "editor");
    assert_eq!(footer[4]["props"]["close"], true);
    let view = &actions[1]["surfaces"]["modal"]["content"]["schema"];
    assert_eq!(view[0]["schema"].as_array().unwrap().len(), 1);
    assert_eq!(view[1]["schema"][0]["type"], "button");

    let reset = |title: &str| {
        common::call(
            "settings.edit",
            "surface",
            json!({
                "surface":"modal", "key":"modal",
                "request":common::call("details.editor.modalFooter.tools.reset", "action", json!({}), json!({"title":title}))
            }),
            json!({}),
        )
    };
    for (title, status) in [("Locked", 403), ("Hidden", 404)] {
        app.post(METHODS)
            .json(reset(title))
            .await
            .assert_status(status);
    }
    let response = app.post(METHODS).json(reset("Edited")).await;
    let result = &response.assert_ok().json()["result"];
    assert_eq!(result["result"], "Edited");
    assert_eq!(result["state"], json!({"title":"Reset"}));
    assert_eq!(result["replacement"], json!({"action":"preview"}));
}

#[laravel::test]
async fn groups_scope_their_actions_and_own_independent_surfaces() {
    let inspect = |key| {
        Action::new(key).label(|context: Context| async move {
            Ok(context
                .subject::<usize>()?
                .map_or_else(|| "None".to_owned(), |id| id.to_string()))
        })
    };
    let replace = Action::new("replace")
        .subject(Subject::of::<usize>().resolve_using(|_| async { Ok(17_usize) }))
        .action(Method::write(|context, _: IgnoredAny| async move {
            let initial = *context.subject::<usize>()?.expect("action subject");
            context.replace_subject(initial + 1)?;
            Ok(*context.subject::<usize>()?.expect("replacement"))
        }));
    let group = ActionGroup::new("tools")
        .subject(Subject::of::<usize>().resolve_using(|_| async { Ok(9_usize) }))
        .actions([inspect("inherited"), inspect("cleared").without_subject()])
        .surface("details", Modal::new().schema([replace]))
        .surface("removed", Modal::new())
        .without_surface("removed");
    let other = ActionGroup::new("other")
        .without_subject()
        .actions([inspect("nested")]);
    let app = common::form_app(
        Form::new("settings")
            .subject(Subject::of::<usize>().resolve_using(|_| async { Ok(3_usize) }))
            .schema([group, other]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    page.equals("page.schema.0.schema.0.schema.0.props.label", "9")
        .equals("page.schema.0.schema.0.schema.1.props.label", "None")
        .equals("page.schema.0.schema.1.schema.0.props.label", "None");
    assert!(
        page.prop("page.schema.0.schema.0.surfaces.removed")
            .is_none()
    );
    let response = app.post(METHODS).json(common::call(
        "settings.tools", "surface",
        json!({"surface":"details", "key":"details", "request": common::call("replace", "action", json!({}), json!({}))}),
        json!({}),
    )).await;
    assert_eq!(response.assert_ok().json()["result"]["result"], 18);
}

#[laravel::test]
async fn forms_and_fields_remove_only_the_named_surface() {
    let app = common::form_app(
        Form::new("settings")
            .surface("details", Modal::new())
            .surface("edit", Modal::new())
            .without_surface("edit")
            .schema([TextInput::new("owner")
                .surface("details", Modal::new())
                .surface("edit", Modal::new())
                .without_surface("details")]),
    );
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .has("page.schema.0.surfaces.details")
        .missing("page.schema.0.surfaces.edit")
        .has("page.schema.0.schema.0.surfaces.edit")
        .missing("page.schema.0.schema.0.surfaces.details");
}

#[laravel::test]
async fn only_the_primary_form_closes_a_modal_with_a_handoff() {
    let editor = Form::new("editor").schema([TextInput::new("title")]);
    let other = Form::new("other").schema([TextInput::new("title")]);
    let app = common::form_app(
        Form::new("settings")
            .surface(
                "edit",
                Modal::new()
                    .schema([editor, other.clone()])
                    .apply_using("editor", |_, _: Rename| async { Ok(()) }),
            )
            .surface("standalone", Modal::new().schema([other])),
    );
    for (surface, form, method, close) in [
        ("edit", "other", "surface", false),
        ("edit", "editor", "applySurface", true),
        ("standalone", "other", "surface", true),
    ] {
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings",
                method,
                json!({
                    "surface":surface, "key":surface,
                    "request":common::call(form, "submit", json!({}), json!({"title":"Edited"}))
                }),
                json!({}),
            ))
            .await;
        let result = &response.assert_ok().json()["result"];
        assert_eq!(result["submitted"]["state"]["title"], "Edited");
        assert_eq!(result["completion"]["close"], close);
    }
}

#[laravel::test]
async fn an_action_decodes_transformed_input_separately_from_mount_and_method_arguments() {
    let action = Action::new("rename")
        .schema([TextInput::new("previous")])
        .modal(Modal::new().heading("Replaced"))
        .schema(|context: Context| async move {
            assert_eq!(context.arguments()["title"], "mount");
            Ok((
                "Choose a new title",
                TextInput::new("title")
                    .required(true)
                    .submit_using(|_, value| async move {
                        Ok(json!(value.as_str().unwrap_or_default().to_uppercase()))
                    }),
            ))
        })
        .without_modal()
        .action(Method::write(|context: Context, data: Rename| async move {
            context.set("title", data.title);
            Ok(context.arguments().get("title").cloned())
        }));
    let app = common::form_app(Form::new("form").schema((action, TextInput::new("title"))));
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
async fn only_the_isolated_forms_submit_handler_merges_submitter_and_opening_arguments() {
    let editor = Form::new("editor")
        .schema([TextInput::new("title")
            .required(|context: Context| async move {
                assert_eq!(context.arguments()["title"], "Opening");
                Ok(true)
            })
            .label(|context: Context| async move {
                Ok(context.arguments()["title"].as_str().unwrap().to_owned())
            })])
        .submit_using(|context, data: Rename| async move {
            assert_eq!(data.title, "Edited");
            assert_eq!(context.get("title"), "Edited");
            Ok(context.arguments().clone())
        });
    let app =
        common::form_app(Form::new("settings").surface("edit", Modal::new().schema([editor])));
    let submit = common::call(
        "editor",
        "submit",
        json!({"title":"Submit", "publish":true}),
        json!({"title":"Edited"}),
    );
    let response = app
        .post(METHODS)
        .json(common::call(
            "settings",
            "surface",
            json!({
                "surface":"edit", "key":"edit", "mount":{"title":"Opening", "id":7},
                "request":submit
            }),
            json!({}),
        ))
        .await;
    let result = &response.assert_ok().json()["result"];
    assert_eq!(
        result["result"],
        json!({"title":"Submit", "id":7, "publish":true})
    );
    assert_eq!(result["submitted"]["state"], json!({"title":"Edited"}));
    assert_eq!(
        result["submitted"]["schema"][0]["props"]["label"],
        "Opening"
    );
}

#[laravel::test]
async fn actions_validate_without_saving_the_parent_and_limit_executions_after_validation() {
    let submitted = common::Submitted::default();
    let action = Action::new("preview")
        .validate_parent_form(true)
        .rate_limit("preview", Limit::per_minute(1))
        .before(|context| async move {
            context.set("title", "before");
            Ok(())
        })
        .action(Method::write(|context, _: IgnoredAny| async move {
            assert_eq!(context.get("title"), "before");
            assert_eq!(context.arguments()["from"], "browser");
            context.set("title", "action");
            Ok(context.parent_data().cloned())
        }))
        .after(|context| async move {
            assert_eq!(context.get("title"), "action");
            context.set("title", "after");
            Ok(())
        });
    let app = common::form_app(
        submitted
            .form()
            .schema((TextInput::new("title").required(true), action)),
    );
    let preview = |title: &str| {
        common::call(
            "settings.preview",
            "action",
            json!({"from":"browser"}),
            json!({"title":title}),
        )
    };
    let invalid = app.post(METHODS).json(preview("")).await;
    let body = invalid.assert_ok().json();
    assert_eq!(body["outcome"], "halt");
    assert!(body["errors"]["title"].is_string());
    let response = app.post(METHODS).json(preview("Draft")).await;
    let body = response.assert_ok().json();
    assert_eq!(body["errors"], json!({}));
    assert_eq!(body["result"], json!({"title":"Draft"}));
    assert_eq!(body["state"]["title"], "after");
    app.post(METHODS)
        .json(preview("Draft"))
        .await
        .assert_status(429);
    assert!(submitted.get().is_none());
}

#[laravel::test]
async fn opening_an_action_form_validates_pending_changes_without_executing_the_action() {
    let submitted = common::Submitted::default();
    let edit = Action::new("edit")
        .validate_parent_form(true)
        .rate_limit("edit", Limit::per_minute(1))
        .schema([TextInput::new("title").required(true)])
        .before(|context| async move { context.replace_action("preview", json!({})) })
        .action(Method::write(|context, data: Rename| async move {
            context.set("title", data.title);
            Ok(context.parent_data().unwrap()["title"].clone())
        }));
    let app = common::form_app(submitted.form().schema((
        TextInput::new("title").required(true),
        TextInput::new("name").after_state_updated(|context| async move {
            context.set("title", context.get("name"));
            Ok(())
        }),
        edit,
    )));
    let open = |name: &str| {
        json!({
            "component":"settings.edit", "method":"validateParentForm", "arguments":{},
            "state":{"title":"Old", "name":name}, "updated":["name"]
        })
    };
    let invalid = app.post(METHODS).json(open("")).await;
    let body = invalid.assert_ok().json();
    assert_eq!(body["outcome"], "halt");
    assert!(body["errors"]["title"].is_string());
    let valid = app.post(METHODS).json(open("Draft")).await;
    let body = valid.assert_ok().json();
    assert_eq!(body["errors"], json!({}));
    assert_eq!(body["state"], json!({"title":"Draft"}));
    assert_eq!(body["schema"][2]["props"]["validateParentForm"], true);
    assert!(body["result"].is_null());
    assert!(body.get("replacement").is_none());
    let response = app
        .post(METHODS)
        .json(common::call(
            "settings.edit",
            "applySurface",
            json!({
                "surface":"modal", "key":"modal",
                "request":common::call("form", "submit", json!({}), json!({"title":"Final"}))
            }),
            json!({"title":"Changed"}),
        ))
        .await;
    let body = response.assert_ok().json();
    assert_eq!(body["result"]["result"], "Changed");
    assert_eq!(body["state"]["title"], "Final");
    assert!(submitted.get().is_none());
}

#[laravel::test]
async fn nested_actions_read_ancestor_drafts_outermost_first() {
    let probe = Action::new("probe").action(Method::write(|context, _: IgnoredAny| async move {
        Ok(context.ancestor_drafts())
    }));
    let inspect = Action::new("inspect")
        .schema((TextInput::new("comment"), probe))
        .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }));
    let edit = Action::new("edit")
        .schema((TextInput::new("note"), inspect))
        .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }));
    let app = common::form_app(Form::new("settings").schema((TextInput::new("title"), edit)));
    let surface =
        |request: serde_json::Value| json!({"surface":"modal", "key":"modal", "request":request});
    let probe = common::call(
        "form.probe",
        "action",
        json!({}),
        json!({"comment":"Draft"}),
    );
    let inspect = common::call(
        "form.inspect",
        "surface",
        surface(probe),
        json!({"note":"Inner"}),
    );
    let response = app
        .post(METHODS)
        .json(common::call(
            "settings.edit",
            "surface",
            surface(inspect),
            json!({"title":"Outer"}),
        ))
        .await;
    let body = response.assert_ok().json();
    assert_eq!(
        body["result"]["result"]["result"],
        json!([{"title":"Outer"}, {"note":"Inner"}])
    );
}

#[laravel::test]
async fn validating_actions_resolve_after_pending_ancestor_hooks_and_bubble_only_once() {
    let review = Action::new("review")
        .requires_confirmation(true)
        .validate_parent_form(true)
        .disabled(state("city").is("Locked"))
        .action(Method::write(|context, _: IgnoredAny| async move {
            let city = context.parent_data().unwrap()["city"].clone();
            context.set("city", "Reviewed");
            Ok(city)
        }));
    let app = common::form_app(
        Form::new("settings").schema([Section::new("Location")
            .schema((
                TextInput::new("country"),
                TextInput::new("city").required(true),
                Section::new("Tools")
                    .disabled(state("status").is("Locked"))
                    .schema([review])
                    .after_state_updated(|context| async move {
                        context.set("status", "Done");
                        Ok(())
                    }),
                TextInput::new("status")
                    .default("Locked")
                    .disabled(state("city").is("Protected")),
            ))
            .after_state_updated(|context| async move {
                context.set("city", context.get("country"));
                Ok(())
            })]),
    );
    let request = |method: &str, country: &str| {
        json!({
            "component":"settings.review", "method":method, "arguments":{},
            "state":{"city":"Old", "country":country, "status":""}, "updated":["country"]
        })
    };
    for method in ["validateParentForm", "action"] {
        let response = app.post(METHODS).json(request(method, "")).await;
        let body = response.assert_ok().json();
        assert_eq!(body["outcome"], "halt");
        assert!(body["errors"]["city"].is_string());
        assert_eq!(body["state"], json!({"city":""}));
        app.post(METHODS)
            .json(request(method, "Locked"))
            .await
            .assert_status(403);
        app.post(METHODS)
            .json(request(method, "Protected"))
            .await
            .assert_status(403);
    }
    let response = app.post(METHODS).json(request("action", "New")).await;
    let body = response.assert_ok().json();
    assert_eq!(body["result"], "New");
    assert_eq!(body["state"], json!({"city":"Reviewed", "status":"Done"}));
}

fn company_details() -> Section {
    Section::new("Details").schema(|context: Context| async move {
        if context.get("choice") == json!(["a"]) {
            return Ok(vec![Component::from(
                TextInput::new("company").required(true).default("Acme"),
            )]);
        }
        Ok(Vec::new())
    })
}

#[laravel::test]
async fn actions_normalize_fields_when_their_mode_changes_even_after_pending_hooks() {
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("mode").after_state_updated(|context| async move {
                context.set("mode", "one");
                Ok(())
            }),
            Section::new("Options").schema(|context: Context| async move {
                if context.get("mode") == "none" {
                    return Ok(Vec::new());
                }
                Ok(vec![Component::from(
                    Select::new("choice")
                        .options([("a", "A")])
                        .default("a")
                        .multiple(state("mode").is("many")),
                )])
            }),
            company_details(),
            Action::new("expandDraft").action(Method::write(|context, _: IgnoredAny| async move {
                context.set("mode", "many");
                Ok(context.get("choice"))
            })),
            Action::new("expand")
                .validate_parent_form(true)
                .action(Method::write(|context, _: IgnoredAny| async move {
                    context.set("mode", "many");
                    Ok(context.parent_data().unwrap()["choice"].clone())
                })),
        )),
    );

    for request in [
        json!({
            "component":"settings.expand", "method":"action", "arguments":{},
            "state":{"mode":"none"}, "updated":["mode"]
        }),
        common::call(
            "settings.expandDraft",
            "action",
            json!({}),
            json!({"mode":"one", "choice":"a"}),
        ),
    ] {
        let response = app.post(METHODS).json(request).await;
        let body = response.assert_ok().json();
        assert_eq!(body["result"], "a");
        assert_eq!(
            body["state"],
            json!({"mode":"many", "choice":["a"], "company":"Acme"})
        );
    }
}

#[laravel::test]
async fn actions_can_change_the_select_mode_by_replacing_only_the_subject() {
    let expand = |name, validate| {
        Action::new(name)
            .validate_parent_form(validate)
            .action(Method::write(|context, _: IgnoredAny| async move {
                context.replace_subject(true)?;
                if context.arguments().get("cancel") == Some(&json!(true)) {
                    return Err(context.cancel());
                }
                Ok(context.get("choice"))
            }))
    };
    let app =
        common::form_app(
            Form::new("settings")
                .subject(Subject::of::<bool>().resolve_using(|_| async { Ok(false) }))
                .schema(
                    (
                        Select::new("choice").options([("a", "A")]).multiple(
                            |context: Context| async move {
                                Ok(*context.subject::<bool>()?.expect("mode"))
                            },
                        ),
                        company_details(),
                        Section::new("Tools")
                            .schema([expand("expand", true), expand("expandDraft", false)])
                            .after_state_updated(|_| async {
                                panic!("replacing the subject is not a field edit")
                            }),
                    ),
                ),
        );
    for component in ["settings.expand", "settings.expandDraft"] {
        let request = |cancel: bool| {
            common::call(
                component,
                "action",
                json!({"cancel":cancel}),
                json!({"choice":"a"}),
            )
        };
        let response = app.post(METHODS).json(request(true)).await;
        let body = response.assert_ok().json();
        assert_eq!(body["outcome"], "cancel");
        assert!(body.get("state").is_none());

        let response = app.post(METHODS).json(request(false)).await;
        let body = response.assert_ok().json();
        assert_eq!(body["result"], "a");
        assert_eq!(body["state"], json!({"choice":["a"], "company":"Acme"}));
    }
}

#[laravel::test]
async fn read_only_actions_can_require_an_enabled_owner() {
    let read = |name| {
        Action::new(name)
            .requires_enabled_owner(true)
            .action(Method::new(|_, _: IgnoredAny| async { Ok(()) }))
    };
    let app = common::form_app(Form::new("form").disabled(true).schema([
        read("restricted"),
        read("available").requires_enabled_owner(false),
    ]));
    for (component, status) in [("form.restricted", 404), ("form.available", 200)] {
        app.post(METHODS)
            .json(common::call(component, "action", json!({}), json!({})))
            .await
            .assert_status(status);
    }
}

#[laravel::test]
async fn denied_actions_are_hidden_and_cannot_be_opened_or_called() {
    let app = common::form_app(
        Form::new("form").schema([Action::new("remove")
            .authorize(|_: Context| async { Ok(false) })
            .visible(true)
            .requires_confirmation(true)
            .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }))]),
    );
    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.hidden", true);
    for method in ["action", "prepareSurface"] {
        app.post(METHODS)
            .json(common::call(
                "form.remove",
                method,
                json!({"surface":"modal"}),
                json!({}),
            ))
            .await
            .assert_status(404);
    }
}

#[laravel::test]
async fn a_nested_editor_only_replaces_the_action_that_succeeded() {
    let editor = Action::new("rename")
        .schema([TextInput::new("title").required(true)])
        .action(Method::write(|context, data: Rename| async move {
            if data.title != "Skip" {
                context.replace_action("review", json!({"title":data.title}))?;
            }
            if data.title == "Taken" {
                return Err(InvalidInput::new().with("title", "Unavailable").into());
            }
            Ok(false)
        }));
    let app =
        common::form_app(Form::new("settings").surface("details", Modal::new().schema([editor])));
    for title in ["Draft", "Skip", "Taken"] {
        let apply = common::call(
            "rename",
            "applySurface",
            json!({
                "surface":"modal", "key":"modal",
                "request":common::call("form", "submit", json!({}), json!({"title":title}))
            }),
            json!({}),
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
        let body = response.assert_ok().json();
        assert!(body.get("replacement").is_none());
        assert!(body["result"].get("replacement").is_none());
        let submitted = &body["result"]["result"];
        if title == "Draft" {
            assert_eq!(
                submitted["replacement"],
                json!({"action":"review", "arguments":{"title":"Draft"}})
            );
        } else {
            assert!(submitted.get("replacement").is_none());
        }
        if title == "Taken" {
            assert_eq!(submitted["errors"]["title"], "Unavailable");
            assert!(submitted.get("completion").is_none());
        } else {
            assert_eq!(submitted["result"], false);
            assert_eq!(submitted["completion"], json!({"close":true}));
        }
    }
}

#[laravel::test]
async fn stopped_actions_discard_changes_and_signal_the_executing_surface_only() {
    let app = common::form_app(
        Form::new("form").schema((
            TextInput::new("title").required(true),
            Action::new("stop")
                .before(|context| async move {
                    context.replace_action("review", json!({}))?;
                    Err(context.halt())
                })
                .action(Method::write::<_, (), _, _>(|_, _: IgnoredAny| async {
                    panic!("halted action ran")
                })),
            Action::new("rename")
                .schema([TextInput::new("title").required(true)])
                .validate_parent_form(true)
                .action(Method::write(|context, data: Rename| async move {
                    assert_eq!(context.parent_data().unwrap()["title"], "Draft");
                    context.set("title", data.title);
                    context.replace_action("review", json!({}))
                }))
                .after(|context| async move { Err(context.cancel()) }),
        )),
    );
    let response = app
        .post(METHODS)
        .json(common::call(
            "form.stop",
            "action",
            json!({}),
            json!({"title":"Draft"}),
        ))
        .await;
    let body = response.assert_ok().json();
    assert_eq!(body["outcome"], "halt");
    assert!(body.get("replacement").is_none());
    assert!(body["result"].is_null());
    assert!(body["schema"].is_array());
    assert!(body.get("state").is_none());
    let rename = |title: &str| {
        common::call(
            "form.rename",
            "applySurface",
            json!({
                "surface":"modal", "key":"modal",
                "request":common::call("form", "submit", json!({}), json!({"title":"Changed"}))
            }),
            json!({"title":title}),
        )
    };
    let invalid = app.post(METHODS).json(rename("")).await;
    let body = invalid.assert_ok().json();
    assert_eq!(body["result"], json!({"outcome":"halt","result":null}));
    assert!(body["errors"]["title"].is_string());
    let response = app.post(METHODS).json(rename("Draft")).await;
    let body = response.assert_ok().json();
    assert_eq!(body["errors"], json!({}));
    assert_eq!(body["result"], json!({"outcome":"cancel","result":null}));
    assert!(body.get("state").is_none());
}

#[cfg(feature = "database")]
#[laravel::test]
async fn a_transaction_commits_the_action_and_hooks_together_unless_stopped() {
    let publish = Action::new("publish")
        .requires_confirmation(true)
        .database_transaction(true)
        .before(|_| async {
            db::query!("INSERT INTO persisted_articles (title, owner) VALUES ('Before', 'server')")
                .insert()
                .await?;
            Ok(())
        })
        .action(Method::write(|context, _: IgnoredAny| async move {
            db::query!("INSERT INTO persisted_articles (title, owner) VALUES ('Action', 'server')")
                .insert()
                .await?;
            context.replace_action("review", json!({"id":42}))?;
            Ok("published")
        }))
        .after(|context| async move {
            if context.arguments()["cancel"] == true {
                return Err(context.cancel());
            }
            context.replace_action("summary", json!({}))
        });
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([publish])])])
            .with_migrations(migrations())
            .create();
    let request =
        |cancel: bool| common::call("publish", "action", json!({"cancel":cancel}), json!({}));
    let cancelled = app.post(METHODS).json(request(true)).await;
    assert_eq!(
        cancelled.assert_ok().json(),
        json!({"result":null, "outcome":"cancel"})
    );
    app.assert_database_count("persisted_articles", 0).await;
    let published = app.post(METHODS).json(request(false)).await;
    assert_eq!(
        published.assert_ok().json(),
        json!({"result":"published", "replacement":{"action":"summary"}})
    );
    app.assert_database_count("persisted_articles", 2).await;
}

#[laravel::test]
async fn malformed_arguments_are_distinct_from_errors_on_a_field_named_arguments() {
    let action = Action::new("rename")
        .validate_parent_form(true)
        .action(Method::write(|context, data: Rename| async move {
            context.set("arguments", data.title);
            Ok(())
        }))
        .after(|_| async {
            Err(InvalidInput::new()
                .with("arguments", "Check the arguments.")
                .with("arguments", "Another message.")
                .into())
        });
    let app = common::form_app(Form::new("form").schema((TextInput::new("arguments"), action)));
    let request = |arguments| {
        common::call(
            "form.rename",
            "action",
            arguments,
            json!({"arguments":"Draft"}),
        )
    };
    app.post(METHODS)
        .json(request(json!({})))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments"]);

    let response = app
        .post(METHODS)
        .json(request(json!({"title":"Changed"})))
        .await;
    let body = response.assert_ok().json();
    assert_eq!(body["errors"], json!({"arguments":"Check the arguments."}));
    assert!(body.get("state").is_none());
    assert!(body.get("outcome").is_none());
}

#[laravel::test]
async fn an_explicit_conflict_is_not_an_editable_input_error() {
    let action =
        Action::new("publish").action(Method::write::<_, (), _, _>(|_, _: IgnoredAny| async {
            Err(laravel::Error::new(
                409,
                InvalidInput::new().with("title", "Conflict."),
            ))
        }));
    let app = common::form_app(Form::new("form").schema((TextInput::new("title"), action)));
    app.post(METHODS)
        .json(common::call(
            "form.publish",
            "action",
            json!({}),
            json!({"title":"Draft"}),
        ))
        .await
        .assert_status(409);
}

#[cfg(feature = "database")]
#[laravel::test]
async fn a_modal_action_does_not_report_a_save_when_serialization_rolls_back_its_transaction() {
    let action = Action::new("publish")
        .schema([TextInput::new("title")])
        .database_transaction(true)
        .action(Method::write(|_, _: Rename| async {
            db::query!("INSERT INTO persisted_articles (title, owner) VALUES ('Post', 'server')")
                .insert()
                .await?;
            Ok(u128::MAX)
        }));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([action])])])
            .with_migrations(migrations())
            .create();
    app.post(METHODS)
        .json(common::call(
            "publish",
            "applySurface",
            json!({
                "surface":"modal", "key":"modal",
                "request":common::call("form", "submit", json!({}), json!({"title":"Draft"}))
            }),
            json!({}),
        ))
        .await
        .assert_status(500);
    app.assert_database_count("persisted_articles", 0).await;
}

#[cfg(feature = "database")]
#[laravel::test]
async fn action_feedback_waits_for_commit_and_input_errors_roll_back_the_draft_and_database() {
    let publish = Action::new("publish")
        .database_transaction(true)
        .before(|context| async move {
            context.replace_action("review", json!({}))?;
            context.failure("Publication pending.")
        })
        .action(Method::write(|context, _: IgnoredAny| async move {
            db::query!("INSERT INTO persisted_articles (title, owner) VALUES ('Post', 'server')")
                .insert()
                .await?;
            context.set("title", "Published");
            if context.arguments()["delivery"] == "blocked" {
                return Ok(u128::MAX);
            }
            context.partial_success("Published. Email not sent.")?;
            match context.arguments()["delivery"].as_str().unwrap() {
                "rejected" => context.failure("Not published.")?,
                "invalid" => {
                    return Err(InvalidInput::new().with("title", "Already taken.").into());
                }
                "halt" => return Err(context.halt()),
                "timeout" => context.unknown("Published. Delivery unknown.")?,
                "refused" | "cancel" | "unencodable" => (),
                "withdrawn" => context.success()?,
                "sent" => return Ok(42),
                _ => unreachable!(),
            }
            Ok(u128::MAX)
        }))
        .after(|context| async move {
            db::query!("INSERT INTO persisted_articles (title, owner) VALUES ('After', 'server')")
                .insert()
                .await?;
            match context.arguments()["delivery"].as_str().unwrap() {
                "withdrawn" => context.failure("Not published."),
                "sent" | "unencodable" => context.success(),
                "cancel" => Err(context.cancel()),
                _ => Ok(()),
            }
        });
    let form = Form::new("form").schema((TextInput::new("title"), publish));
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([form])])])
            .with_migrations(migrations())
            .create();
    let request = |delivery: &str| {
        common::call(
            "form.publish",
            "action",
            json!({"delivery":delivery}),
            json!({"title":"Draft"}),
        )
    };

    let failure = json!({"outcome":"failure", "message":"Not published."});
    for (delivery, mut expected, count) in [
        ("invalid", json!({"errors":{"title":"Already taken."}}), 0),
        ("halt", json!({"outcome":"halt"}), 0),
        ("cancel", json!({"outcome":"cancel"}), 0),
        (
            "blocked",
            json!({"outcome":"failure", "message":"Publication pending."}),
            2,
        ),
        ("rejected", failure.clone(), 4),
        ("withdrawn", failure, 6),
        (
            "timeout",
            json!({"outcome":"unknown", "message":"Published. Delivery unknown."}),
            8,
        ),
        (
            "refused",
            json!({"outcome":"partialSuccess", "message":"Published. Email not sent."}),
            10,
        ),
    ] {
        let response = app.post(METHODS).json(request(delivery)).await;
        let mut body = response.assert_ok().json();
        assert!(body["schema"].is_array());
        body.as_object_mut().unwrap().remove("schema");
        expected["result"] = json!(null);
        assert_eq!(body, expected);
        app.assert_database_count("persisted_articles", count).await;
    }

    app.post(METHODS)
        .json(request("unencodable"))
        .await
        .assert_status(500);
    app.assert_database_count("persisted_articles", 10).await;

    let response = app.post(METHODS).json(request("sent")).await;
    let body = response.assert_ok().json();
    assert_eq!(body["state"]["title"], "Published");
    assert_eq!(body["result"], 42);
    assert_eq!(body["replacement"], json!({"action":"review"}));
    app.assert_database_count("persisted_articles", 12).await;
}

#[cfg(feature = "database")]
#[middleware]
async fn enclose_action(request: Request, next: Next) -> laravel::Result<Response> {
    db::transaction(async |_| Ok(next.run(request).await)).await
}

#[cfg(feature = "database")]
#[laravel::test]
async fn an_enclosing_transaction_withholds_feedback_even_without_an_action_transaction() {
    for transaction in [false, true] {
        let publish = Action::new("publish")
            .database_transaction(transaction)
            .action(Method::write(|context, _: IgnoredAny| async move {
                if context.arguments()["timeout"] == true {
                    return context.unknown("Published. Delivery unknown.");
                }
                context.partial_success("Published. Email not sent.")
            }));
        let app = common::app([Panel::new("admin")
            .middleware(enclose_action)
            .pages([Page::new("settings").content([publish])])]);
        for timeout in [false, true] {
            app.post(METHODS)
                .json(common::call("publish", "action", json!({"timeout":timeout}), json!({})))
                .await
                .assert_ok()
                .assert_exact_json(json!({
                    "result":null, "outcome":"unknown",
                    "message":"The transaction has not committed yet. Check the result before continuing."
                }));
        }
    }
}

#[cfg(feature = "database")]
#[laravel::test]
async fn a_late_form_error_preserves_terminal_feedback_at_the_executing_depth() {
    let publish = Method::write(|context, _: IgnoredAny| async move {
        db::query!("INSERT INTO persisted_articles (title, owner) VALUES ('Post', 'server')")
            .insert()
            .await?;
        context.replace_action("review", json!({}))?;
        match context.arguments()["outcome"].as_str().unwrap() {
            "partial" => context.partial_success("Published. Email not sent."),
            "explicit" => context.success(),
            "implicit" => Ok(()),
            _ => unreachable!(),
        }
    });
    let form = Form::new("editor")
        .schema((
            TextInput::new("title"),
            Action::new("publish")
                .database_transaction(true)
                .action(publish),
            Action::new("send")
                .schema([TextInput::new("email")])
                .action(Method::write(|context, _: IgnoredAny| async move {
                    context.unknown("Delivery unknown.")
                })),
        ))
        .after_state_updated(|_| async {
            Err(InvalidInput::new().with("title", "Invalid draft.").into())
        });
    let tools = Section::new("Tools")
        .key("tools")
        .surface("edit", Modal::new().schema([form.clone()]));
    let app = common::configure([
        Panel::new("admin").pages([Page::new("settings").content((form, tools))])
    ])
    .with_migrations(migrations())
    .create();
    let nested = |request| {
        common::call(
            "tools",
            "surface",
            json!({"surface":"edit", "key":"edit", "request":request}),
            json!({}),
        )
    };
    let mut request = json!({
        "component":"editor.publish", "method":"action", "arguments":{"outcome":"partial"},
        "state":{"title":"Draft"}, "updated":["title"], "old":{"title":"Old"}
    });
    app.post(METHODS)
        .json(request.clone())
        .await
        .assert_ok()
        .assert_exact_json(json!({
            "result":null, "outcome":"partialSuccess", "message":"Published. Email not sent."
        }));
    app.assert_database_count("persisted_articles", 1).await;

    let unknown = json!({
        "result":null, "outcome":"unknown", "message":"Check the result before continuing."
    });
    request["arguments"]["outcome"] = json!("implicit");
    app.post(METHODS)
        .json(request.clone())
        .await
        .assert_ok()
        .assert_exact_json(unknown.clone());
    app.assert_database_count("persisted_articles", 2).await;

    request["arguments"]["outcome"] = json!("explicit");
    app.post(METHODS)
        .json(nested(request.clone()))
        .await
        .assert_ok()
        .assert_exact_json(json!({"result":unknown}));
    app.assert_database_count("persisted_articles", 3).await;

    request["component"] = json!("editor.send");
    request["method"] = json!("applySurface");
    request["arguments"] = json!({
        "surface":"modal", "key":"modal",
        "request":common::call("form", "submit", json!({}), json!({"email":"buyer@example.com"}))
    });
    app.post(METHODS)
        .json(nested(request))
        .await
        .assert_ok()
        .assert_exact_json(json!({
            "result":{"result":{"result":null, "outcome":"unknown", "message":"Delivery unknown."}}
        }));
}

#[cfg(feature = "database")]
#[laravel::test]
async fn a_failed_after_commit_callback_overrides_success_and_reported_feedback() {
    let publish = Method::write(|context, _: IgnoredAny| async move {
        db::query!("INSERT INTO persisted_articles (title, owner) VALUES ('Post', 'server')")
            .insert()
            .await?;
        if context.arguments()["partial"] == true {
            context.partial_success("Published. Email not sent.")?;
        }
        db::after_commit(|| async {
            Err(InvalidInput::new().with("title", "Invalid draft.").into())
        })
        .await
    });
    let page = Page::new("settings").content([
        Action::new("publish")
            .database_transaction(true)
            .action(publish.clone()),
        Action::new("edit")
            .database_transaction(true)
            .schema([TextInput::new("title")])
            .action(publish),
    ]);
    let app = common::configure([Panel::new("admin").pages([page])])
        .with_migrations(migrations())
        .create();
    let unknown = json!({
        "result":null, "outcome":"unknown", "message":"Check the result before continuing."
    });
    for partial in [true, false] {
        app.post(METHODS)
            .json(common::call(
                "publish",
                "action",
                json!({"partial":partial}),
                json!({}),
            ))
            .await
            .assert_ok()
            .assert_exact_json(unknown.clone())
            .assert_reported::<db::AfterCommitError>();
        app.post(METHODS)
            .json(common::call(
                "edit",
                "applySurface",
                json!({
                    "surface":"modal", "key":"modal", "mount":{"partial":partial},
                    "request":common::call("form", "submit", json!({}), json!({"title":"Draft"}))
                }),
                json!({}),
            ))
            .await
            .assert_ok()
            .assert_exact_json(json!({"result":unknown}))
            .assert_reported::<db::AfterCommitError>();
    }
    app.assert_database_count("persisted_articles", 4).await;
}

#[laravel::test]
async fn a_failed_render_or_result_encoding_only_blocks_retries_for_writing_actions() {
    let app = common::form_app(Form::new("editor").schema((
        TextInput::new("title"),
        Text::new(|context: Context| async move {
            if context.get("title") == "Published" {
                return Err(InvalidInput::new().with("title", "Invalid draft.").into());
            }
            Ok("Draft".to_owned())
        }),
        Action::new("publish").action(Method::write(|context, _: IgnoredAny| async move {
            context.set("title", "Published");
            Ok(())
        })),
        Action::new("encode").action(Method::write(|_, _: IgnoredAny| async { Ok(u128::MAX) })),
        Action::new("read").action(Method::new(|_, _: IgnoredAny| async { Ok(u128::MAX) })),
    )));
    let request =
        |component| common::call(component, "action", json!({}), json!({"title":"Draft"}));
    for component in ["editor.publish", "editor.encode"] {
        app.post(METHODS)
            .json(request(component))
            .await
            .assert_ok()
            .assert_exact_json(json!({
                "result":null, "outcome":"unknown", "message":"Check the result before continuing."
            }));
    }
    app.post(METHODS)
        .json(request("editor.read"))
        .await
        .assert_status(500);
}

#[laravel::test]
async fn same_key_forms_have_distinct_subjects_and_failed_handoffs_discard_owner_changes() {
    let editor = Form::new("settings")
        .subject(Subject::of::<usize>().resolve_using(|_| async { Ok(7_usize) }))
        .schema([TextInput::new("title").required(true)]);
    let modal = Modal::new().apply_using("settings", |context: Context, data: Rename| async move {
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
    });
    let saving = editor
        .clone()
        .submit_using(|context: Context, data: Rename| async move {
            assert_eq!(context.subject::<usize>()?.as_deref(), Some(&7));
            Ok(format!("Saved {}", data.title))
        });
    let app = common::form_app(
        Form::new("settings")
            .subject(Subject::of::<String>().resolve_using(|_| async { Ok("owner".to_owned()) }))
            .surface("draft", modal.clone().schema([editor]))
            .surface("editor", modal.schema([saving]))
            .schema((
                TextInput::new("title"),
                Text::new(|context: Context| async move {
                    Ok(context
                        .subject::<String>()?
                        .as_deref()
                        .cloned()
                        .unwrap_or_default())
                }),
            )),
    );
    for (surface, title) in [
        ("draft", "Rejected"),
        ("editor", "Rejected"),
        ("editor", "Accepted"),
    ] {
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings",
                "applySurface",
                json!({
                    "surface":surface, "key":surface,
                    "request":common::call("settings","submit",json!({}),json!({"title":title}))
                }),
                json!({"title":"Draft"}),
            ))
            .await;
        let body = response.assert_ok().json();
        if surface == "draft" {
            assert_eq!(body["result"]["errors"]["title"], "Choose another title.");
            assert!(body.get("state").is_none());
            assert_eq!(body["schema"][1]["props"]["content"], "owner");
        } else if title == "Rejected" {
            assert_eq!(
                body,
                json!({"result":{"result":null,"savedWithoutReload":true}})
            );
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
        .submit_using(|_, data: Rename| async move {
            Ok(if data.title == "Submit" { u128::MAX } else { 1 })
        });
    let modal = Modal::new().schema([editor]).apply_using(
        "editor",
        |context: Context, data: Rename| async move {
            context.set("title", data.title.as_str());
            match data.title.as_str() {
                "Denied" => Err(laravel::abort(403)),
                "Halt" => Err(context.halt()),
                "Cancel" => Err(context.cancel()),
                "Apply" => Ok(u128::MAX),
                _ => panic!("a failed submission must not run the handoff"),
            }
        },
    );
    let app = common::form_app(
        Form::new("settings")
            .surface("editor", modal)
            .schema([TextInput::new("title")]),
    );
    for title in ["Submit", "Apply", "Denied", "Halt", "Cancel"] {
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
async fn an_owner_max_items_for_processing_rejection_allows_retry_only_for_a_draft_handoff() {
    let editor = Form::new("editor").schema([TextInput::new("title")]);
    let modal = Modal::new().apply_using("editor", |context, _: Rename| async move {
        context.set("members", json!({"first":{}, "second":{}}));
        Ok(())
    });
    let app = common::form_app(
        Form::new("settings")
            .max_items_for_processing(1)
            .schema([Repeater::new("members").schema([TextInput::new("name")])])
            .surface("draft", modal.clone().schema([editor.clone()]))
            .surface(
                "save",
                modal.schema([editor.submit_using(|_, _: Rename| async { Ok(()) })]),
            ),
    );
    for surface in ["draft", "save"] {
        let response = app
            .post(METHODS)
            .json(common::call(
                "settings",
                "applySurface",
                json!({
                    "surface":surface, "key":surface,
                    "request":common::call("editor", "submit", json!({}), json!({"title":"Edited"}))
                }),
                json!({"members":[]}),
            ))
            .await;
        let body = response.assert_ok().json();
        if surface == "save" {
            assert_eq!(
                body,
                json!({"result":{"result":null,"savedWithoutReload":true}})
            );
        } else {
            assert!(body["result"]["formErrors"][0].is_string());
            assert!(body["result"].get("submitted").is_none());
            assert!(body["result"].get("savedWithoutReload").is_none());
            assert!(body.get("state").is_none());
        }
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
    let owner = Form::new("owner").schema((
        editor,
        TextInput::new("title"),
        Text::new(|context: Context| async move {
            if context.get("title") == "Updated" {
                return Err(laravel::abort(403));
            }
            Ok("Draft".to_owned())
        }),
    ));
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
    let app = common::form_app(Form::new("settings").schema((
        TextInput::new("owner").surface("details", editor),
        TextInput::new("title"),
        Text::new(
            |context: Context| async move { Ok(context.get_string("title").unwrap_or_default()) },
        ),
    )));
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
        .add_action(|context: Context, action: Action| async move {
            Ok(action.label(context.get_string("../title").unwrap_or_default()))
        })
        .schema([TextInput::new("name")]);
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({"team":{"title":"Add a teammate"}})) })
            .schema([Section::new("Team")
                .state_path("team")
                .schema((TextInput::new("title"), members))]),
    );
    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.0.schema.1.schema.0.schema.0.props.label",
        "Add a teammate",
    );
}

#[laravel::test]
async fn startup_checks_fixed_affix_groups_alongside_dynamic_actions() {
    let email = TextInput::new("email")
        .suffix_action(|_: Context| async {
            Err::<Action, _>(laravel::Error::msg("dynamic action evaluated"))
        })
        .suffix_action(
            ActionGroup::new("tools").actions([Action::new("edit"), Action::new("edit")]),
        );
    let app = common::form_app(Form::new("settings").schema([email]));
    let error = app.boot().await.expect_err("duplicate action key");
    assert!(
        error
            .to_string()
            .contains("settings.email.@suffixActions.tools.edit")
    );
}

#[laravel::test]
async fn a_repeater_keeps_protected_slot_fields_outside_the_add_buttons_collection_scope() {
    let members = Repeater::new("members")
        .record_identity(true)
        .schema([TextInput::new("name")])
        .below_content(TextInput::new("code").disabled(true))
        .hint_action(Action::new("inspect").action(Method::new(
            |context: Context, _: IgnoredAny| async move { Ok(context.get("code")) },
        )))
        .add_action(|context: Context, action: Action| async move {
            let name = context.get_string("first.name").unwrap_or_default();
            Ok(action
                .label(format!("Add after {name}"))
                .trigger(|button: Button| {
                    button.badge(|context: Context| async move {
                        Ok(context.get_string("first.name").unwrap_or_default())
                    })
                }))
        });
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async {
                Ok(json!({"team": {
                    "code": "Server", "members": {"first": {"name": "Ada", "_record": 17}}
                }}))
            })
            .schema([Section::new("Team").state_path("team").schema([members])]),
    );
    let response = app.get(PAGE).await;
    let page = response.assert_ok().assert_inertia();
    let form = page.prop("page.schema.0").unwrap();
    let button = &form["schema"][0]["schema"][0]["schema"][2]["schema"][0]["props"];
    assert_eq!(button["label"], "Add after Ada");
    assert_eq!(button["badge"], "Ada");
    let mut state = form["props"]["state"].clone();
    assert_eq!(state["team.code"], "Server");
    state["team.code"] = json!("Edited");
    app.post(METHODS)
        .json(common::call(
            "settings.members.@hintActions.inspect",
            "action",
            json!({}),
            state,
        ))
        .await
        .assert_ok()
        .assert_json_path("result", "Server");
}

#[laravel::test]
async fn a_pending_edit_and_a_slot_action_are_separate_changes_to_the_owner() {
    let name = TextInput::new("name")
        .after_state_updated(|context: Context| async move {
            let log = context.get_string("log").unwrap_or_default();
            let name = context.get_string("name").unwrap_or_default();
            context.set("log", format!("{log}{name};"));
            Ok(())
        })
        .after_label(Action::new("reset").action(Method::write(
            |context: Context, _: IgnoredAny| async move {
                context.set("name", "Reset");
                Ok(())
            },
        )));
    let app = common::form_app(Form::new("settings").schema([name, TextInput::new("log")]));
    app.post(METHODS)
        .json(json!({
            "component": "settings.name.@afterLabel.reset", "method": "action",
            "state": {"name": "Ada", "log": ""}, "updated": ["name"], "old": {"name": ""}
        }))
        .await
        .assert_ok()
        .assert_json_path("state.log", "Ada;Reset;");
}

#[laravel::test]
async fn replacing_the_row_identity_in_a_pending_slot_hook_rejects_slot_writes() {
    let copy = |context: Context, _: IgnoredAny| async move {
        context.set("name", context.get("alias"));
        Ok(())
    };
    let members = Repeater::new("members")
        .record_identity(true)
        .schema([TextInput::new("name").below_content((
            TextInput::new("alias").after_state_updated(|context: Context| async move {
                context.set("_record", 42);
                Ok(())
            }),
            CustomComponent::new("tool", ())
                .key("tool")
                .write_method("copy", copy),
            Action::new("copy").action(Method::write(copy)),
        ))]);
    let app = common::form_app(Form::new("settings").schema([members]));
    for (component, method) in [("tool", "copy"), ("copy", "action")] {
        let response = app
            .post(METHODS)
            .json(json!({
                "component": format!("settings.members.same.name.@belowContent.{component}"),
                "method": method,
                "state": {
                    "members": ["same"], "members.same._record": 17,
                    "members.same.name": "Ada", "members.same.alias": "A"
                },
                "updated": ["members.same.alias"], "old": {"members.same.alias": ""}
            }))
            .await;
        assert!(response.assert_status(422).json()["errors"]["arguments"].is_array());
    }
}

#[laravel::test]
async fn repeater_callbacks_replace_each_other_and_run_in_the_bound_item_scope() {
    let members = Repeater::new("members")
        .add_between(true)
        .cloneable(true)
        .add_action(|action: Action| action.label("unused"))
        .add_action(true)
        .add_action(|action: Action| action.icon("heroicon-plus"))
        .move_up_action(|action: Action| action.icon_button().icon("heroicon-arrow-up"))
        .move_down_action(|action: Action| action.link())
        .add_between_action(|action: Action| action.button())
        .clone_action(|action: Action| action.requires_confirmation(true))
        .delete_action(|_: Context, _: Action| async {
            Err::<Action, _>(laravel::Error::msg("replaced"))
        })
        .delete_action(|context: Context, action: Action| async move {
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
    for (index, operation) in ["moveUp", "moveDown", "clone", "delete", "addBetween"]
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
        ("first.@cloneButton", vec!["first", "new", "second"]),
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
        .add_action(|action: Action| {
            action.action(Method::write(|_, _: IgnoredAny| async { Ok(false) }))
        })
        .delete_action(|action: Action| action.schema([TextInput::new("reason")]))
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
        .cloneable(allowed)
        .add_action(|action: Action| action.requires_confirmation(true))
        .delete_action(|action: Action| action.requires_confirmation(true))
        .clone_action(|action: Action| action.requires_confirmation(true))
        .schema([TextInput::new("name")]);
    let app = common::form_app(Form::new("settings").schema([members]));
    for (operation, count) in [("delete", 1), ("clone", 3)] {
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
async fn a_direct_delete_action_rejects_a_stale_record_identity_as_invalid_arguments() {
    let members = Repeater::new("members")
        .record_identity(true)
        .delete_action(|action: Action| action.requires_confirmation(true))
        .schema([TextInput::new("name")]);
    let app = common::form_app(Form::new("settings").schema([members]));
    app.post(METHODS)
        .json(common::call(
            "settings.members.ada.@deleteButton.button",
            "action",
            json!({"identity":"previous"}),
            json!({"members":["ada"], "members.ada._record":"current", "members.ada.name":"Ada"}),
        ))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments"]);
}

#[laravel::test]
async fn a_delete_form_cannot_override_the_opening_record_identity() {
    let members = Repeater::new("members")
        .record_identity(true)
        .delete_action(|action: Action| action.schema([TextInput::new("identity")]))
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
async fn action_hooks_require_a_handler_after_operation_replacement() {
    for action in [
        Action::new("bad").before(|_| async { Ok(()) }),
        Action::new("bad").after(|_| async { Ok(()) }).submit(),
        Action::new("bad")
            .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }))
            .before(|_| async { Ok(()) })
            .url("/"),
    ] {
        let app = common::form_app(Form::new("settings").schema([action]));
        let error = app.boot().await.expect_err("missing action handler");
        assert!(error.to_string().contains("action handler"));
    }
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test checks each invalid configuration in turn"
)]
async fn invalid_actions_and_fixed_surface_schemas_fail_startup() {
    for component in [
        Component::from(Action::new("bad").schema([TextInput::new("name")]).url("/")),
        Form::new("settings")
            .schema([Action::new("bad")
                .validate_parent_form(true)
                .action(Method::new(|_, _: IgnoredAny| async { Ok(()) }))])
            .into(),
        Action::new("bad")
            .submit()
            .validate_parent_form(true)
            .into(),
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
            .modal(Modal::new().fill("form", [("title", state("title"))]))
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
            .fill_form(|_: Context| async { Ok(()) })
            .into(),
        Action::new("bad")
            .fill_form_from_argument("config")
            .schema([TextInput::new("heading")])
            .into(),
        Action::new("bad")
            .fill_form_from_argument("config")
            .action(Method::write(|_, _: Value| async { Ok(()) }))
            .into(),
        Action::new("bad")
            .fill_form_from_argument(" ")
            .schema([TextInput::new("heading")])
            .action(Method::write(|_, _: Value| async { Ok(()) }))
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
            .submit()
            .modal(
                Modal::new()
                    .submit_action(false)
                    .extra_footer_actions([Action::new("submit").submit()]),
            )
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
                    .footer_actions([Action::new("cancel").close()]),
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
            common::app([Panel::new("admin").pages([Page::new("settings").content([component])])]);
        let _ = app.boot().await.expect_err("invalid configuration");
    }
}

#[laravel::test]
async fn mounted_surfaces_reject_direct_forms_at_startup_and_when_resolving_callbacks() {
    let modal = Modal::new().schema([Form::new("draft").submit_directly(true)]);
    let app = common::form_app(Form::new("settings").surface("editor", modal));
    let error = app.boot().await.expect_err("direct form in a surface");
    assert!(error.to_string().contains("submit_directly()"));

    let modal = Modal::new().schema(|context: Context| async move {
        Ok([Form::new("draft").submit_directly(context.arguments().contains_key("direct"))])
    });
    let app = common::form_app(Form::new("settings").surface("editor", modal));
    app.boot().await.expect("dynamic surface");
    let prepare = |mount| {
        common::call(
            "settings",
            "prepareSurface",
            json!({"surface":"editor", "mount":mount}),
            json!({}),
        )
    };
    app.post(METHODS).json(prepare(json!({}))).await.assert_ok();
    app.post(METHODS)
        .json(prepare(json!({"direct":true})))
        .await
        .assert_server_error();
}

#[laravel::test]
async fn footer_targets_must_resolve_to_local_forms() {
    for key in ["", "settings", "heading"] {
        let modal = Modal::new()
            .schema([Section::new("Heading").key("heading")])
            .footer_actions([ActionGroup::new("tools").parent_form(key)]);
        let app = common::form_app(Form::new("settings").surface("editor", modal));
        let error = app.boot().await.expect_err("invalid footer target");
        assert!(error.to_string().contains("parent_form()"));
    }

    let modal = Modal::new()
        .schema(|context: Context| async move {
            if context.arguments().contains_key("edit") {
                return Ok(vec![Component::from(Form::new("draft"))]);
            }
            Ok(vec![])
        })
        .footer_actions([Action::new("reset").parent_form("draft")]);
    let app = common::form_app(Form::new("settings").surface("editor", modal));
    let prepare = |mount| {
        common::call(
            "settings",
            "prepareSurface",
            json!({"surface":"editor", "mount":mount}),
            json!({}),
        )
    };
    let response = app.post(METHODS).json(prepare(json!({"edit":true}))).await;
    assert_eq!(
        response.assert_ok().json()["result"]["schema"][0]["schema"][0]["key"],
        "draft.modalFooter"
    );
    app.post(METHODS)
        .json(prepare(json!({})))
        .await
        .assert_server_error();
}

#[laravel::test]
async fn validating_footer_actions_need_a_form_even_in_groups_and_dynamic_layouts() {
    let review = Action::new("review")
        .validate_parent_form(true)
        .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }));
    let modal = Modal::new()
        .schema([Form::new("editor")])
        .apply_using("editor", |_, _: IgnoredAny| async { Ok(()) });
    for invalid in [
        Modal::new().footer_actions([review.clone()]),
        modal
            .clone()
            .footer_actions([review.clone().parent_form(false)]),
        modal
            .clone()
            .extra_footer_actions([ActionGroup::new("tools")
                .parent_form(false)
                .actions([review.clone()])]),
    ] {
        let app = common::form_app(Form::new("settings").surface("edit", invalid));
        let error = app.boot().await.expect_err("missing footer form");
        assert!(error.to_string().contains("validate_parent_form()"));
    }
    let dynamic = modal.footer_actions([Section::new("Tools").schema(move |_: Context| {
        let review = review.clone();
        async move { Ok(vec![Component::from(review)]) }
    })]);
    let app = common::form_app(Form::new("settings").surface("edit", dynamic));
    app.boot().await.expect("dynamic footer");
    app.post(METHODS)
        .json(common::call(
            "settings",
            "prepareSurface",
            json!({"surface":"edit"}),
            json!({}),
        ))
        .await
        .assert_server_error();
}

#[laravel::test]
async fn startup_does_not_invoke_surface_schema_callbacks() {
    let modal = Modal::new().schema(|_: Context| async {
        Err::<Vec<Component>, _>(laravel::Error::msg("must not run"))
    });
    common::form_app(Form::new("settings").surface("editor", modal))
        .boot()
        .await
        .expect("lazy schema");
}
