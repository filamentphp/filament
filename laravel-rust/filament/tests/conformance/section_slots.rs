use filament::actions::{Action, ActionGroup};
use filament::expression::{state, when};
use filament::forms::{Repeater, TextInput};
use filament::schemas::{Component, CustomComponent, Method, Section, Text};
use filament::{Context, Page, Schema};
use serde::de::IgnoredAny;
use serde_json::{Value, json};

fn tool() -> Component {
    CustomComponent::new("tool", ())
        .key("tool")
        .method("peek", |context: Context, _: IgnoredAny| async move {
            Ok(context.get("note"))
        })
        .into()
}

pub(super) fn labels() -> Page {
    Page::new("section-labels").content([super::recording(
        "labels",
        vec![
            TextInput::new("mode").into(),
            Section::new("Absent")
                .key("absent")
                .after_label(TextInput::new("missing").required(true))
                .before_label(
                    TextInput::new("kept")
                        .default("Server")
                        .submitted_when_hidden(true),
                )
                .into(),
            Section::new("Blank")
                .key("blank")
                .label("   ")
                .before_label(TextInput::new("blank").required(true))
                .above_content(TextInput::new("other").required(true))
                .into(),
            Section::new("Callback")
                .key("callback")
                .state_path("details")
                .before_label(TextInput::new("name").required(true))
                .label(|context: Context| async move {
                    Ok(if context.get_string("mode").as_deref() == Some("show") {
                        "Name"
                    } else {
                        ""
                    }
                    .to_owned())
                })
                .into(),
            Section::new("Expression")
                .key("expression")
                .state_path("shipping")
                .label(when(state("mode").is("show"), "Address", " "))
                .after_label(TextInput::new("street").required(true))
                .into(),
            Section::new("Visible")
                .key("visible")
                .label("0")
                .after_label(TextInput::new("code").required(true))
                .into(),
        ],
    )])
}

pub(super) fn save() -> Page {
    Page::new("section-save")
        .register_navigation(false)
        .content([super::recording(
            "order",
            vec![
                Section::new("Delivery")
                    .key("delivery")
                    .schema((
                        TextInput::new("city")
                            .required(true)
                            .same("destination")
                            .submit_using(|_, value: Value| async move {
                                Ok(json!(value.as_str().unwrap_or_default().to_uppercase()))
                            }),
                        TextInput::new("check").required(true).submitted(false),
                        TextInput::new("locked").disabled(true),
                    ))
                    .footer(Action::new("save").save_form_component_only("delivery"))
                    .into(),
                TextInput::new("destination").into(),
                TextInput::new("note").required(true).into(),
                Action::new("saveNote")
                    .before(
                        |context| async move { context.validate_schema("order.destination").await },
                    )
                    .save_form_component_only("note")
                    .into(),
                Action::new("denied")
                    .save_form_component_only("note")
                    .authorize(false)
                    .into(),
            ],
        )])
}

pub(super) fn page() -> Page {
    Page::new("section-slots").content([super::recording(
        "slots",
        vec![
            Section::new("Billing")
                .key("billing")
                .state_path("billing")
                .after_state_updated(|context: Context| async move {
                    context.set("event", context.get("billing.afterHeader.echo"));
                    Ok(())
                })
                .after_header(|_| async {
                    Err::<Vec<Component>, _>(laravel::Error::msg("replaced slot evaluated"))
                })
                .after_header(|context: Context| async move {
                    let children = if context.get_string("mode").as_deref() == Some("empty") {
                        vec![]
                    } else {
                        vec![
                            TextInput::new("note")
                                .default("Header")
                                .required(true)
                                .live(true)
                                .partially_render_after_state_updated(true)
                                .after_state_updated(|context: Context| async move {
                                    context.set(
                                        "echo",
                                        format!(
                                            "Seen {}",
                                            context.get_string("note").unwrap_or_default()
                                        ),
                                    );
                                    Ok(())
                                })
                                .into(),
                            TextInput::new("echo").into(),
                            tool(),
                            Text::new("Plan")
                                .content(|context: Context| async move {
                                    Ok(format!(
                                        "Plan: {}",
                                        context.get_string("../mode").unwrap_or_default()
                                    ))
                                })
                                .key("status")
                                .into(),
                        ]
                    };
                    Ok(Schema::new(children).columns(2))
                })
                .footer((
                    TextInput::new("note").default("Footer").required(true),
                    tool(),
                ))
                .schema([TextInput::new("mode")
                    .default("monthly")
                    .live(true)
                    .partially_render_components_after_state_updated(["afterHeader"])])
                .into(),
            TextInput::new("event").into(),
            Repeater::new("rows")
                .default_items(0)
                .schema([Section::new("Row")
                    .key("card")
                    .after_header(Schema::start((
                        TextInput::new("note").default("Row"),
                        tool(),
                        Action::new("save").submit(),
                    )))
                    .footer(Schema::between((
                        Text::new(|context: Context| async move {
                            Ok(context.get_string("../label").unwrap_or_default())
                        }),
                        ActionGroup::new("tools").actions([Action::new("inspect").action(
                            Method::new(|context: Context, _: IgnoredAny| async move {
                                Ok(context.get("../label"))
                            }),
                        )]),
                    )))
                    .schema([TextInput::new("label")])])
                .into(),
            Section::new("Hidden")
                .key("secret")
                .hidden(true)
                .after_header(|_| async {
                    Err::<Vec<Component>, _>(laravel::Error::msg("hidden slot evaluated"))
                })
                .footer([tool()])
                .into(),
            CustomComponent::new("section", json!({"heading": "Custom", "description": null}))
                .key("custom")
                .slot("header", Schema::center([Text::new("Custom summary")]))
                .into(),
        ],
    )
    .fill_using(|_| async { Ok(json!({"rows": {"i1": {"label": "First"}}})) })])
}
