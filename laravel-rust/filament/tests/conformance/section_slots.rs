use filament::forms::{Repeater, TextInput};
use filament::schemas::{Component, CustomComponent, Section, Text};
use filament::{Context, Page, Schema};
use serde::de::IgnoredAny;
use serde_json::json;

fn tool() -> Component {
    CustomComponent::new("tool", ())
        .key("tool")
        .method("peek", |context: Context, _: IgnoredAny| async move {
            Ok(context.get("note"))
        })
        .into()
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
                .footer([
                    TextInput::new("note")
                        .default("Footer")
                        .required(true)
                        .into(),
                    tool(),
                ])
                .schema([TextInput::new("mode")
                    .default("monthly")
                    .live(true)
                    .partially_render_components_after_state_updated(["afterHeader"])])
                .into(),
            TextInput::new("event").into(),
            Repeater::new("rows")
                .schema([Section::new("Row")
                    .key("card")
                    .after_header([TextInput::new("note").default("Row").into(), tool()])
                    .footer([Text::new("").content(|context: Context| async move {
                        Ok(context.get_string("../label").unwrap_or_default())
                    })])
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
                .slot("header", [Text::new("Custom summary")])
                .into(),
        ],
    )
    .fill_using(|_| async { Ok(json!({"rows": {"i1": {"label": "First"}}})) })])
}
