use filament::actions::{Action, ActionGroup, Modal, ModalWidth};
use filament::expression::{state, when};
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::TextEntry;
use filament::schemas::{Breakpoint, Component, Method, Section, Text};
use filament::{Alignment, Color, Context, Page, Schema};
use filament::{IconPosition, IconSize, Size, SlideOverPosition};
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde::de::IgnoredAny;
use serde_json::json;

#[derive(Deserialize)]
struct Rename {
    title: String,
}

fn title_editor() -> Action {
    let rename = Method::write(|context: Context, data: Rename| async move {
        context.set("title", data.title.as_str());
        if data.title == "Cancel" {
            return Err(context.cancel());
        }
        Ok(false)
    });
    Action::new("editTitle")
        .color(when(
            state("title").is("Draft"),
            Color::Success,
            Color::Warning,
        ))
        .modal(
            Modal::new()
                .slide_over(true)
                .alignment(Alignment::Center)
                .slide_over_position(SlideOverPosition::Start)
                .sticky_header(true)
                .sticky_footer(true)
                .close_button(false)
                .close_by_clicking_away(false)
                .close_by_escaping(false)
                .autofocus(false)
                .icon("pencil")
                .eyebrow("Settings")
                .lazy(false)
                .unsaved_changes_alert(true)
                .close_after_submit(false)
                .footer_actions([
                    Action::new("apply").submit(),
                    Action::new("cancel").close(),
                    Action::new("review")
                        .requires_confirmation(true)
                        .validate_parent_form(true)
                        .action(Method::write(|context, _: IgnoredAny| async move {
                            let previous = context.parent_data().unwrap()["title"].clone();
                            context.set("title", "Reviewed");
                            Ok(previous)
                        })),
                    Action::new("independent")
                        .parent_form(false)
                        .action(Method::write(|_, _: IgnoredAny| async { Ok(true) })),
                ]),
        )
        .fill_form([("title", state("title"))])
        .schema([
            Component::from(
                Section::new("Details")
                    .schema(
                        Schema::new([
                            Component::from(TextInput::new("title").required(true).label(
                                |context: Context| async move {
                                    if context.get("title") == "Unrenderable" {
                                        return Err(laravel::abort(403));
                                    }
                                    Ok("Title".to_owned())
                                },
                            )),
                            TextEntry::new("title").into(),
                            Section::new("Organization")
                                .schema(|context: Context| async move {
                                    if context.get("title") == "Business" {
                                        return Ok(vec![Component::from(
                                            TextInput::new("company")
                                                .required(true)
                                                .default("Acme"),
                                        )]);
                                    }
                                    Ok(Vec::new())
                                })
                                .into(),
                        ])
                        .from_state(true),
                    )
                    .after_state_updated(|context| async move {
                        let title = context.get_string("title").unwrap_or_default();
                        context.set("title", title.trim_start_matches('#'));
                        Ok(())
                    }),
            ),
            Action::new("rename")
                .schema([TextInput::new("title").required(true)])
                .action(Method::write(|context: Context, data: Rename| async move {
                    let previous = context.get("title");
                    context.set("title", data.title.as_str());
                    if data.title == "Taken" {
                        return Err(InvalidInput::new().with("title", "Unavailable").into());
                    }
                    Ok(json!({"previous": previous, "mount": context.arguments()}))
                }))
                .into(),
        ])
        .modal(|modal: Modal| modal.width(ModalWidth::Lg))
        .action(rename)
}

fn reset_action() -> Action {
    Action::new("reset")
        .icon_button()
        .icon("heroicon-trash")
        .color(Color::Danger)
        .modal(
            Modal::new()
                .submit_action(|action: Action| action.link())
                .extra_footer_actions([Action::new("delete")
                    .requires_confirmation(true)
                    .cancel_parent_actions("reset")
                    .cancel_parent_actions_on_close(true)
                    .action(Method::write(|_: Context, _: IgnoredAny| async {
                        Ok(true)
                    }))]),
        )
        .requires_confirmation(state("title").is("Draft"))
        .modal(|modal: Modal| modal.heading("Reset title?"))
        .action(Method::write(
            |context: Context, _: IgnoredAny| async move {
                context.set("title", "Reset");
                Ok(true)
            },
        ))
}

fn settings() -> Form {
    Form::new("settings")
        .schema([
            Component::from(TextInput::new("title")),
            TextInput::new("other").required(true).into(),
            reset_action().into(),
            title_editor().into(),
            Repeater::new("members")
                .schema([TextInput::new("name")])
                .after_state_updated(|context: Context| async move {
                    context.set("other", "Changed");
                    Ok(())
                })
                .deletable(|context: Context| async move { Ok(context.item_index() != Some(0)) })
                .duplicable(
                    |context: Context| async move { Ok(context.item_key() != Some("first")) },
                )
                .modify_add_action_using(|_, action| async move {
                    Ok(action.requires_confirmation(true))
                })
                .modify_delete_action_using(|_, action| async move {
                    Ok(action.label("Remove").requires_confirmation(true))
                })
                .into(),
            Section::new("Locked")
                .disabled(true)
                .schema([Action::new("visit")
                    .url("/admin")
                    .disabled(state("title").is("locked"))])
                .into(),
            Section::new("Draft")
                .schema(|context: Context| async move {
                    if context.get("title") == "Done" {
                        return Ok(Vec::new());
                    }
                    Ok(vec![Component::from(Action::new("finish").action(
                        Method::write(|context: Context, _: IgnoredAny| async move {
                            context.set("title", "Done");
                            Ok(())
                        }),
                    ))])
                })
                .after_state_updated(|context: Context| async move {
                    context.set("other", "Finished");
                    Ok(())
                })
                .into(),
            ActionGroup::new("tools")
                .icon("heroicon-plus")
                .color(Color::Warning)
                .disabled(state("title").is("Locked"))
                .actions([ActionGroup::new("reports")
                    .button_group(true)
                    .actions(
                        [Action::new("export").arguments([("format", "csv")]).action(
                            Method::write(|context: Context, _: IgnoredAny| async move {
                                let Some(format) = context.arguments().get("format") else {
                                    context.set("title", "Discarded");
                                    return Err(context.halt());
                                };
                                if format == "review" {
                                    context.replace_action("preview", json!({"format":"csv"}))?;
                                }
                                Ok(format.clone())
                            }),
                        )],
                    )])
                .into(),
        ])
        .submit_using(|context: Context, data: serde_json::Value| async move {
            if context.arguments().get("publish") == Some(&json!(true)) && data["title"] == "Draft"
            {
                return Err(InvalidInput::new()
                    .with("title", "Choose a title before publishing.")
                    .into());
            }
            Ok(())
        })
}

pub(super) fn page() -> Page {
    let history = Section::new("History").key("history").surface(
        "details",
        Modal::new()
            .key("v2")
            .schema(|context: Context| async move {
                let title = context
                    .arguments()
                    .get("title")
                    .and_then(|value| value.as_str())
                    .unwrap_or("Unknown");
                Ok(Schema::new([
                    Component::from(Text::new(title)),
                    TextEntry::new("title").into(),
                    Action::new("peek")
                        .action(Method::new(|_: Context, _: IgnoredAny| async {
                            Ok("Read")
                        }))
                        .into(),
                    Action::new("archive")
                        .action(Method::write(|_: Context, _: IgnoredAny| async {
                            Ok("Archived")
                        }))
                        .into(),
                ])
                .subject(json!({"title": title}))
                .inline_label(true))
            }),
    );

    Page::new("actions").content([
        Component::from(
            Action::new("viewProjects")
                .link()
                .color(|_: Context| async { Ok(Color::named("navy")) })
                .url("/admin/projects"),
        ),
        settings().into(),
        history.into(),
        Action::new("settings.preview")
            .action(Method::new(|_: Context, _: IgnoredAny| async {
                Ok("Preview")
            }))
            .into(),
        Action::new("filter")
            .icon("heroicon-funnel")
            .hidden_label(true)
            .size(Size::Large)
            .icon_size(IconSize::Small)
            .icon_position(IconPosition::After)
            .labeled_from(Breakpoint::Xl)
            .badge("5")
            .badge_color(Color::Success)
            .url("/admin/filters")
            .open_url_in_new_tab(true)
            .failure_redirect_url("/admin/failed")
            .into(),
    ])
}
