use filament::expression::{state, when};
use filament::forms::{Form, Repeater, Select, TextInput};
use filament::schema::{Action, Component, Method, Modal, Section, Text};
use filament::{Color, Context, Page, Schema};
use serde::de::IgnoredAny;
use serde::{Deserialize, Serialize};

const SESSION_KEY: &str = "workspace-teams";

#[derive(Deserialize, Serialize)]
struct Workspace {
    teams: Vec<Team>,
}

impl Default for Workspace {
    fn default() -> Self {
        Self {
            teams: vec![Team {
                name: "Engineering".to_owned(),
                members: vec![Member {
                    name: "Ada Lovelace".to_owned(),
                    role: "lead".to_owned(),
                }],
            }],
        }
    }
}

#[derive(Deserialize, Serialize)]
struct Team {
    name: String,
    members: Vec<Member>,
}

#[derive(Deserialize, Serialize)]
struct Member {
    name: String,
    role: String,
}

#[derive(Deserialize)]
struct MemberName {
    name: String,
}

pub fn page() -> Page {
    let form = Form::new("teams")
        .submit_action_label("Save teams")
        .fill_using(|context| async move {
            Ok(context
                .request()
                .session()?
                .get::<Workspace>(SESSION_KEY)
                .unwrap_or_default())
        })
        .submit_using(|context, workspace: Workspace| async move {
            context.request().session()?.put(SESSION_KEY, workspace);
            Ok(())
        })
        .schema([Repeater::new("teams")
            .add_action_label("Add team")
            .max_items(10)
            .schema([
                Component::from(
                    TextInput::new("name")
                        .label("Team name")
                        .required(true)
                        .max_length(80),
                ),
                members().into(),
            ])]);

    let buttons = Section::new("Schema buttons").schema(
        Schema::new([
            Action::new("reset-teams")
                .label("Reset demo")
                .modal_heading("Reset the demo?")
                .modal_description(
                    "Discard saved demo teams and reload this page to see the defaults.",
                )
                .action(Method::write(
                    |context: Context, _: IgnoredAny| async move {
                        context.request().session()?.forget(SESSION_KEY);
                        Ok(())
                    },
                )),
            Action::new("view-settings").link().url("/admin/settings"),
            Action::new("open-dashboard")
                .icon_button()
                .icon("arrow-right")
                .url("/admin/dashboard"),
        ])
        .columns(3),
    );

    let help = Action::new("team-drafts-help").label("How team drafts work")
        .modal(Modal::new().lazy(false))
        .modal_heading("Working with team drafts")
        .schema([
            Text::new("Member editors update only your unsaved team draft. The nested name editor updates only the member editor."),
            Text::new("Apply the member changes, then choose Save teams to keep them. Cancel an editor to leave its owner draft unchanged."),
        ]);

    Page::new("teams")
        .title("Teams")
        .schema([Section::new("Workspace teams")
            .description("Organize your teams and the people in each one.")
            .schema([Component::from(form), buttons.into(), help.into()])])
}

fn members() -> Repeater {
    let name = TextInput::new("name")
        .label("Member name")
        .required(true)
        .max_length(80);
    let role = Select::new("role")
        .required(true)
        .default("member")
        .options([("member", "Member"), ("lead", "Team lead")]);
    let rename = Action::new("editNameSeparately")
        .modal(
            Modal::new()
                .heading("Edit member name")
                .lazy(false)
                .footer([
                    Action::new("applyName").submit(),
                    Action::new("cancel").close(),
                ]),
        )
        .fill_form([("name", state("name"))])
        .schema([name.clone()])
        .action(Method::write(
            |context: Context, data: MemberName| async move {
                context.set("name", data.name);
                Ok(())
            },
        ));
    let editor = Action::new("editMember")
        .modal(
            Modal::new()
                .slide_over(true)
                .description("Apply changes to this draft, then save the teams form.")
                .unsaved_changes_alert(true)
                .lazy(false),
        )
        .fill_form([("name", state("name")), ("role", state("role"))])
        .schema([
            Component::from(name.clone()),
            role.clone().into(),
            rename.into(),
        ])
        .action(Method::write(|context: Context, data: Member| async move {
            context.set("name", data.name);
            context.set("role", data.role);
            Ok(())
        }));

    Repeater::new("members")
        .add_action_label("Add member")
        .add_between(true)
        .max_items(20)
        .add_action_using(|_, action| async move {
            Ok(action
                .icon("plus")
                .modal(Modal::new().heading("Add a member?")))
        })
        .add_between_action_using(|_, action| async move {
            Ok(action
                .label("Insert member")
                .icon("plus")
                .modal(Modal::new().heading("Insert a member here?")))
        })
        .move_up_action_using(|_, action| async move {
            Ok(action
                .icon_button()
                .icon("arrow-up")
                .modal(Modal::new().heading("Move this member up?")))
        })
        .move_down_action_using(|_, action| async move {
            Ok(action
                .icon_button()
                .icon("arrow-down")
                .modal(Modal::new().heading("Move this member down?")))
        })
        .duplicate_action_using(|_, action| async move {
            Ok(action
                .icon("copy")
                .modal(Modal::new().heading("Duplicate this member?")))
        })
        .delete_action_using(|_, action| async move {
            Ok(action
                .label("Remove")
                .color(Color::Danger)
                .modal(removal_confirmation()))
        })
        .schema(Schema::new([Component::from(name), role.into(), editor.into()]).columns(2))
}

fn removal_confirmation() -> Modal {
    Modal::new()
        .heading("Remove this member?")
        .lazy(false)
        .description(when(
            state("role").is("lead"),
            "This removes a team lead. Save the form to apply the change.",
            "Save the form to apply the change.",
        ))
        .schema([Text::new(
            "Only this member is removed. The rest of your unsaved team draft is kept.",
        )])
        .cancel_action_label("Keep member")
        .cancel_action_using(|action| Some(action.link()))
        .submit_action_label("Remove member")
}
