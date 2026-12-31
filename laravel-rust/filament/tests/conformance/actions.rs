use filament::actions::{Action, ActionGroup};
use filament::expression::{state, when};
use filament::forms::{Form, Repeater, TextInput};
use filament::infolists::TextEntry;
use filament::notifications::Notification;
use filament::schemas::{
    Breakpoint, Button, Component, Dropdown, DropdownPlacement, Method, Modal, Section, Text,
};
use filament::{Alignment, Color, Context, Page, Schema};
use filament::{IconPosition, IconSize, Size, SlideOverPosition, Width};
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde::de::IgnoredAny;
use serde_json::json;

#[derive(Deserialize)]
struct Rename {
    title: String,
}

#[derive(Deserialize)]
struct Recipient {
    email: String,
}

pub(super) fn notifications() -> Page {
    Page::new("notifications").content([Action::new("publish")
        .success_notification_title("Old")
        .success_notification(
            Notification::new()
                .id("post")
                .title("Published")
                .body(filament::HtmlString::new("<strong>Ready</strong>"))
                .info()
                .persistent(true),
        )
        .failure_notification(Notification::new().title("Old"))
        .failure_notification_title("Failed")
        .action(Method::write(|context, _: IgnoredAny| async move {
            Notification::new()
                .id("first")
                .title("Saved")
                .success()
                .send(context.request())
                .await?;
            Notification::new()
                .id("second")
                .title("Check")
                .warning()
                .icon("heroicon-bell")
                .icon_color(Color::Primary)
                .color(Color::Info)
                .send(context.request())
                .await?;
            Ok(true)
        }))])
}

pub(super) fn notification_buttons() -> Page {
    Page::new("notification-buttons")
        .header_actions([
            Action::new("unship")
                .action(Method::write(|_, _: IgnoredAny| async { Ok("Unshipped") }))
                .success_notification_title("Order unshipped")
                .success_redirect_url("/admin/orders/5"),
            Action::new("cancel")
                .requires_confirmation(true)
                .action(Method::write(|_, _: IgnoredAny| async { Ok(()) })),
            Action::new("restricted")
                .hidden(true)
                .action(Method::write(|_, _: IgnoredAny| async { Ok(()) })),
        ])
        .content((
            Action::new("archive")
                .hidden_trigger(true)
                .action(Method::write(|_, _: IgnoredAny| async { Ok("Archived") })),
            Form::new("order").schema([Action::new("refund")
                .action(Method::write(|_, _: IgnoredAny| async { Ok("Refunded") }))]),
            Action::new("ship").action(Method::write(|context, _: IgnoredAny| async move {
                Notification::new()
                    .title("Order shipped")
                    .actions([
                        Action::new("view")
                            .label("View order")
                            .button()
                            .url("/admin/orders/5")
                            .open_url_in_new_tab(true)
                            .mark_as_read(true),
                        Action::new("unship")
                            .color(Color::Gray)
                            .page("/admin/notification-buttons")
                            .close(),
                        Action::new("track")
                            .dispatch("trackOrder")
                            .dispatch_data(json!({"order": 5}))
                            .close(),
                        Action::new("audit").url("/admin/audit").hidden(true),
                    ])
                    .send(context.request())
                    .await
            })),
        ))
}

pub(super) fn outcomes() -> Page {
    Page::new("outcomes").content((
        Action::new("checkout")
            .action(Method::write(|_, _: IgnoredAny| async { Ok(42) }))
            .after(
                |context| async move { context.partial_success("Order saved. Receipt not sent.") },
            ),
        Action::new("deliver")
            .action(Method::write(|context, _: IgnoredAny| async move {
                context.partial_success("Order saved. Receipt not sent.")?;
                Ok(42)
            }))
            .after(|context| async move { context.success() }),
        Action::new("refuse").action(Method::write(|context, _: IgnoredAny| async move {
            context.failure("Order not saved.")
        })),
        Action::new("send")
            .schema([TextInput::new("email")])
            .action(Method::write(|context, data: Recipient| async move {
                if data.email == "invalid" {
                    return Err(InvalidInput::new()
                        .with("email", "Choose a recipient.")
                        .into());
                }
                context.unknown("Order saved. Receipt delivery unknown.")
            })),
        Form::new("order").schema((
            TextInput::new("email"),
            Action::new("check").action(Method::write::<_, (), _, _>(|_, _: IgnoredAny| async {
                Err(InvalidInput::new()
                    .with("email", "Choose a recipient.")
                    .with("delivery", "Check delivery.")
                    .with("order", "Review the order.")
                    .into())
            })),
        )),
    ))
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
                .slide_over_position(when(
                    state("title").is("Draft"),
                    SlideOverPosition::Start,
                    SlideOverPosition::End,
                ))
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
        .schema((
            Section::new("Details")
                .schema(
                    Schema::new((
                        TextInput::new("title").required(true).label(
                            |context: Context| async move {
                                if context.get("title") == "Unrenderable" {
                                    return Err(laravel::abort(403));
                                }
                                Ok("Title".to_owned())
                            },
                        ),
                        TextEntry::new("title"),
                        Section::new("Organization").schema(|context: Context| async move {
                            if context.get("title") == "Business" {
                                return Ok(vec![Component::from(
                                    TextInput::new("company").required(true).default("Acme"),
                                )]);
                            }
                            Ok(Vec::new())
                        }),
                    ))
                    .from_state(true),
                )
                .after_state_updated(|context| async move {
                    let title = context.get_string("title").unwrap_or_default();
                    context.set("title", title.trim_start_matches('#'));
                    Ok(())
                }),
            Action::new("rename")
                .schema([TextInput::new("title").required(true)])
                .action(Method::write(|context: Context, data: Rename| async move {
                    let previous = context.get("title");
                    context.set("title", data.title.as_str());
                    if data.title == "Taken" {
                        return Err(InvalidInput::new().with("title", "Unavailable").into());
                    }
                    Ok(json!({"previous": previous, "mount": context.arguments()}))
                })),
        ))
        .modal(|modal: Modal| {
            modal.width(when(
                state("title").is("Draft"),
                Width::FiveExtraLarge,
                Width::Large,
            ))
        })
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
        .schema((
            TextInput::new("title"),
            TextInput::new("other").required(true),
            reset_action(),
            title_editor(),
            Repeater::new("members")
                .default_items(0)
                .schema([TextInput::new("name")])
                .after_state_updated(|context: Context| async move {
                    context.set("other", "Changed");
                    Ok(())
                })
                .deletable(|context: Context| async move { Ok(context.item_index() != Some(0)) })
                .cloneable(
                    |context: Context| async move { Ok(context.item_key() != Some("first")) },
                )
                .add_action(|action: Action| action.requires_confirmation(true))
                .delete_action(|action: Action| action.label("Remove").requires_confirmation(true)),
            Section::new("Locked")
                .disabled(true)
                .schema([Action::new("visit")
                    .url("/admin")
                    .disabled(state("title").is("locked"))]),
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
                }),
            ActionGroup::new("tools")
                .icon("heroicon-plus")
                .color(Color::Warning)
                .trigger(Button::new().badge("3"))
                .dropdown(|dropdown: Dropdown| {
                    dropdown
                        .placement(DropdownPlacement::BottomEnd)
                        .width(Width::ExtraSmall)
                        .max_height("20rem")
                })
                .disabled(state("title").is("Locked"))
                .actions([ActionGroup::new("reports")
                    .button_group(true)
                    .without_dropdown()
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
                    )]),
        ))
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
                Ok(Schema::new((
                    Text::new(title),
                    TextEntry::new("title"),
                    Action::new("peek").action(Method::new(|_: Context, _: IgnoredAny| async {
                        Ok("Read")
                    })),
                    Action::new("archive").action(Method::write(
                        |_: Context, _: IgnoredAny| async { Ok("Archived") },
                    )),
                ))
                .subject(json!({"title": title}))
                .inline_label(true))
            }),
    );

    Page::new("actions").content((
        Action::new("viewProjects")
            .link()
            .color(|_: Context| async { Ok(Color::named("navy")) })
            .url("/admin/projects"),
        settings(),
        history,
        Action::new("settings.preview").action(Method::new(|_: Context, _: IgnoredAny| async {
            Ok("Preview")
        })),
        Action::new("filter")
            .icon("heroicon-funnel")
            .trigger(
                Button::new()
                    .hidden_label(true)
                    .size(Size::Large)
                    .icon_size(IconSize::Small)
                    .icon_position(IconPosition::After)
                    .labeled_from(Breakpoint::Xl)
                    .badge("5")
                    .badge_color(Color::Success),
            )
            .url("/admin/filters")
            .open_url_in_new_tab(true)
            .failure_redirect_url("/admin/failed"),
    ))
}
