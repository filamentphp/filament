use filament::actions::Action;
use filament::forms::{Form, TextInput};
use filament::schemas::{Method, Step, Wizard};
use filament::{Context, Page, Schema};
use serde::de::IgnoredAny;

pub(super) fn page() -> Page {
    Page::new("wizard").register_navigation(false).content((
        Form::new("editor").schema((
            Wizard::new([
                Step::new("Project")
                    .key("project")
                    .description("Name your project")
                    .icon("folder")
                    .completed_icon("check")
                    .columns(2)
                    .schema(|context: Context| async move {
                        let mut fields = vec![TextInput::new("name").required(true)];
                        if context.get("mode") == "7" {
                            fields.push(TextInput::new("code").required(true));
                            fields.push(TextInput::new("region").required(true).default("West"));
                        }
                        Ok(fields)
                    })
                    .before_validation(|context| async move {
                        if context.get("mode") == "paused" {
                            return Err(context.halt());
                        }
                        if context.get("mode") == "verify" {
                            context.set("mode", 7);
                        }
                        Ok(())
                    })
                    .after_validation(|context| async move {
                        if context.get("name") == "Reserved" {
                            return Err(context.halt());
                        }
                        context.set("mode", "checked");
                        Ok(())
                    }),
                Step::new("Access").key("access").schema(
                    Schema::new([TextInput::new("owner").required(true)]).lazy_loaded(true),
                ),
            ])
            .key("setup")
            .start_on_step(2)
            .persist_step_in_query_string_key("stage")
            .skippable(|context: Context| async move { Ok(context.get("mode") == "draft") })
            .next_action(|action: Action| action.label("Continue")),
            TextInput::new("mode").required(true),
        )),
        Action::new("invite")
            .steps([
                Step::new("Contact")
                    .key("contact")
                    .schema([TextInput::new("email").required(true)]),
                Step::new("Access")
                    .key("access")
                    .schema([TextInput::new("role").required(true)]),
            ])
            .action(Method::write(|_, _: IgnoredAny| async { Ok("Invited") })),
    ))
}
