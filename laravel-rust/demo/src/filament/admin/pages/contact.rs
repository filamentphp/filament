use filament::Page;
use filament::forms::{Form, TextInput};
use filament::schemas::{Breakpoint, Flex, Section};
use serde_json::{Value, json};

pub fn page() -> Page {
    Page::new("contact").title("Contact").content([Form::new("contact")
        .submit_action_label("Save contact")
        .fill_using(|context| async move {
            let session = context.request().session()?;
            Ok(json!({
                "first_name": session.get::<String>("contact.first_name").unwrap_or_else(|| "Ada".to_owned()),
                "last_name": session.get::<String>("contact.last_name").unwrap_or_else(|| "Lovelace".to_owned()),
                "email": session.get::<String>("contact.email").unwrap_or_else(|| "ada@example.com".to_owned()),
            }))
        })
        .schema([Section::new("Contact details")
            .description("Who should receive updates about this workspace?")
            .schema((
                Flex::new([
                    TextInput::new("first_name").required(true),
                    TextInput::new("last_name").required(true).grow(false),
                ])
                .from(Breakpoint::Md),
                TextInput::new("email").email().required(true),
            ))])
        .submit_using(|context, data: Value| async move {
            context.request().session()?.put("contact", data);
            Ok(())
        })])
}
