use filament::expression::{state, when};
use filament::forms::{Form, TextInput};
use filament::infolists::TextEntry;
use filament::schemas::{Component, Section};
use filament::{Page, Schema};
use laravel::prelude::Str;
use laravel::validation::{InvalidInput, Rule};
use serde_json::{Value, json};

pub fn page() -> Page {
    let form = Form::new("settings")
        .submit_action_label("Save settings")
        .fill_using(|context| async move {
            let session = context.request().session()?;
            let setting = |key: &str, default: &str| {
                session.get::<Value>(key).unwrap_or_else(|| json!(default))
            };

            Ok(json!({
                "site_name": setting("site-settings.site_name", "Acme Studio"),
                "slug": setting("site-settings.slug", "acme-studio"),
                "support_email": setting("site-settings.support_email", "hello@example.com"),
                "support_phone": setting("site-settings.support_phone", ""),
            }))
        })
        .submit_using(|context, data: Value| async move {
            if data["site_name"] == "admin" {
                return Err(InvalidInput::new()
                    .with("site_name", "Choose a name other than admin.")
                    .into());
            }

            context.request().session()?.put("site-settings", data);
            Ok(())
        })
        .columns(2)
        .schema(
            Schema::new([
                Component::from(
                    TextInput::new("site_name")
                        .required(true)
                        .max_length(80)
                        .live_on_blur(true)
                        .helper_text("The name your customers see.")
                        .after_state_updated(|context| async move {
                            let old_slug =
                                context.old().as_str().unwrap_or_default().ascii().slug();
                            if context.get_string("slug") == Some(old_slug) {
                                context.set(
                                    "slug",
                                    context
                                        .get_string("site_name")
                                        .unwrap_or_default()
                                        .ascii()
                                        .slug(),
                                );
                            }
                            Ok(())
                        }),
                ),
                TextInput::new("slug")
                    .label("Site address")
                    .required(true)
                    .rules([Rule::regex("^[a-z0-9]+(?:-[a-z0-9]+)*$")
                        .expect("valid slug pattern")
                        .message("Use lowercase letters, numbers and single dashes.")])
                    .prefix("https://")
                    .suffix(".example.com")
                    .into(),
                TextInput::new("support_email")
                    .email()
                    .label("Support email")
                    .helper_text("Leave empty to use a support phone number.")
                    .into(),
                TextEntry::new("site_name")
                    .label("Preview")
                    .placeholder("Your site")
                    .into(),
                TextEntry::new("contact_method")
                    .hidden_label(true)
                    .state(when(
                        state("support_email").is_filled(),
                        json!("Customers can contact you by email."),
                        Value::Null,
                    ))
                    .placeholder(when(
                        state("support_phone").is_filled(),
                        "Customers can contact you by phone.",
                        "Add a phone number so customers can reach you.",
                    ))
                    .into(),
                TextInput::new("support_phone")
                    .tel()
                    .label("Support phone")
                    .required(true)
                    .visible(state("support_email").is_blank())
                    .into(),
            ])
            .from_state(true),
        );

    Page::new("site")
        .title("Site settings")
        .content([Section::new("Site settings")
            .description("Configuration for your workspace.")
            .schema([form])])
}
