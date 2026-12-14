use filament::expression::{case, state, switch, when};
use filament::forms::{Form, Repeater, Select, TextInput};
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::schemas::{
    Action, ActionGroup, ActionGroupItem, ActionSize, Component, IconPosition, Method, Modal,
    ModalWidth, Section, TableColumn, Text,
};
use filament::{Color, Context, Heroicon, Page, Schema};
use serde::Deserialize;
use serde::de::IgnoredAny;
use serde_json::{Value, json};

const SESSION_KEY: &str = "workspace-teams";

#[derive(Deserialize)]
struct Invitation {
    email: String,
}

#[derive(Deserialize)]
struct Member {
    name: String,
    role: String,
}

#[derive(Deserialize)]
struct MemberName {
    name: String,
}

pub fn page() -> Page {
    let directory = RepeatableEntry::new("teams")
        .hidden_label(true)
        .grid(2)
        .placeholder("No teams")
        .schema([
            Component::from(
                TextEntry::new("name")
                    .label("Team")
                    .placeholder("Untitled team"),
            ),
            RepeatableEntry::new("members")
                .placeholder("No members")
                .table([TableColumn::new("Member"), TableColumn::new("Role")])
                .schema([
                    TextEntry::new("name")
                        .label("Member")
                        .placeholder("Unnamed member"),
                    TextEntry::new("role").state(switch(
                        state("role"),
                        "",
                        [case("member", "Member"), case("lead", "Team lead")],
                    )),
                ])
                .into(),
        ]);

    let form = Form::new("teams")
        .submit_action_label("Save teams")
        .fill_using(|context| async move {
            let workspace = context.request().session()?.get::<Value>(SESSION_KEY);
            Ok(workspace.unwrap_or_else(|| {
                json!({
                    "teams": [{
                        "name": "Engineering",
                        "members": [{"name": "Ada Lovelace", "role": "lead"}],
                    }],
                })
            }))
        })
        .submit_using(|context, workspace: Value| async move {
            context.request().session()?.put(SESSION_KEY, workspace);
            Ok(())
        })
        .schema([
            Component::from(
                Repeater::new("teams")
                    .add_action_label("Add team")
                    .item_limit(10)
                    .schema([
                        Component::from(
                            TextInput::new("name")
                                .label("Team name")
                                .required(true)
                                .max_length(80),
                        ),
                        members().into(),
                    ]),
            ),
            Section::new("Directory preview")
                .schema(Schema::new([directory]).from_state(true))
                .into(),
        ]);

    let buttons = Section::new("Demo controls").columns(3).schema([
        Action::new("reset-teams")
            .label("Reset demo")
            .requires_confirmation(true)
            .modal(|modal: Modal| {
                modal.heading("Reset the demo?").description(
                    "Discard saved demo teams and reload this page to see the defaults.",
                )
            })
            .action(Method::write(
                |context: Context, _: IgnoredAny| async move {
                    context.request().session()?.forget(SESSION_KEY);
                    Ok(())
                },
            )),
        Action::new("view-projects").link().url("/admin/projects"),
        Action::new("open-dashboard")
            .icon_button()
            .icon(Heroicon::ArrowRight)
            .url("/admin/dashboard"),
    ]);

    let help = Action::new("team-drafts-help").label("How team drafts work")
        .open_from_url(true)
        .modal(Modal::new().heading("Working with team drafts").lazy(false))
        .schema([
            Text::new("Member editors update only your unsaved team draft. The nested name editor updates only the member editor."),
            Text::new("Apply the member changes, then choose Save teams to keep them. Cancel an editor to leave its owner draft unchanged."),
        ]);

    Page::new("teams").title("Teams").schema([Component::from(
        Section::new("Workspace teams")
            .description("Organize your teams and the people in each one.")
            .schema([
                Component::from(form),
                shortcuts().into(),
                buttons.into(),
                help.into(),
            ]),
    )])
}

fn tools() -> ActionGroup {
    let invite = Action::new("invite")
        .label("Invite member")
        .icon(Heroicon::Plus)
        .open_from_url(true)
        .schema([TextInput::new("email")
            .label("Email")
            .email()
            .required(true)])
        .modal(
            Modal::new()
                .heading("Invite member")
                .description("Preview an invitation without sending an email.")
                .width(ModalWidth::Lg)
                .sticky_footer(true)
                .close_button(true)
                .eyebrow("Team access")
                .submit_action_label("Invite")
                .extra_footer_actions([Action::new("another")
                    .label("Invite and add another")
                    .submit()
                    .reset_form_after_submit([])]),
        )
        .action(Method::write(|context, data: Invitation| async move {
            context.replace_action("review", json!({"email": data.email}))
        }))
        .success_notification_title("Invitation prepared");
    let review = Action::new("review").hidden_trigger(true).modal(
        Modal::new()
            .heading("Invitation preview")
            .icon(Heroicon::Envelope)
            .schema(|context: Context| async move {
                let email = context
                    .arguments()
                    .get("email")
                    .and_then(Value::as_str)
                    .unwrap_or_default();
                Ok(vec![Text::new(format!("Prepared for {email}")).into()])
            }),
    );
    let more = ActionGroup::new("more")
        .label("More")
        .schema([Action::new("guide")
            .label("Team guide")
            .link()
            .url("/admin/teams?action=team-drafts-help")
            .open_url_in_new_tab(true)]);

    ActionGroup::new("tools").label("Team tools").schema([
        ActionGroupItem::from(invite),
        review.into(),
        more.into(),
    ])
}

fn shortcuts() -> ActionGroup {
    ActionGroup::new("shortcuts")
        .label("Shortcuts")
        .button_group(true)
        .schema([
            ActionGroupItem::from(tools()),
            Action::new("help")
                .label("Help")
                .outlined(true)
                .size(ActionSize::Sm)
                .badge("New")
                .icon(Heroicon::ArrowRight)
                .icon_position(IconPosition::After)
                .tooltip("View team help")
                .modal(Modal::new().heading("View help?"))
                .url("/admin/teams?action=team-drafts-help")
                .open_url_in_new_tab(true)
                .into(),
            Action::new("home")
                .label("Home")
                .link()
                .url("/admin/dashboard")
                .into(),
        ])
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
        .link()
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
                .lazy(false)
                .extra_footer_actions([rename]),
        )
        .fill_form([("name", state("name")), ("role", state("role"))])
        .schema([Component::from(name.clone()), role.clone().into()])
        .action(Method::write(|context: Context, data: Member| async move {
            context.set("name", data.name);
            context.set("role", data.role);
            Ok(())
        }));

    Repeater::new("members")
        .add_action_label("Add member")
        .add_between(true)
        .item_limit(20)
        .modify_add_action_using(|_, action| async move {
            Ok(action
                .icon(Heroicon::Plus)
                .modal(Modal::new().heading("Add a member?")))
        })
        .modify_add_between_action_using(|_, action| async move {
            Ok(action
                .label("Insert member")
                .icon(Heroicon::Plus)
                .modal(Modal::new().heading("Insert a member here?")))
        })
        .modify_move_up_action_using(|_, action| async move {
            Ok(action
                .icon_button()
                .icon(Heroicon::ArrowUp)
                .modal(Modal::new().heading("Move this member up?")))
        })
        .modify_move_down_action_using(|_, action| async move {
            Ok(action
                .icon_button()
                .icon(Heroicon::ArrowDown)
                .modal(Modal::new().heading("Move this member down?")))
        })
        .modify_duplicate_action_using(|_, action| async move {
            Ok(action
                .icon(Heroicon::DocumentDuplicate)
                .modal(Modal::new().heading("Duplicate this member?")))
        })
        .modify_delete_action_using(|_, action| async move {
            Ok(action
                .label("Remove")
                .color(Color::Danger)
                .modal(removal_confirmation()))
        })
        .table([
            TableColumn::new("Member").mark_as_required(true),
            TableColumn::new("Role").mark_as_required(true),
            TableColumn::new("Edit"),
        ])
        .schema([Component::from(name), role.into(), editor.into()])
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
        .modify_cancel_action_using(|action| Some(action.link()))
        .submit_action_label("Remove member")
}
