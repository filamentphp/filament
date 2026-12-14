use filament::expression::{case, state, switch};
use filament::forms::{Form, Repeater, Select, TextInput};
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::schemas::{Component, Section, TableColumn};
use filament::{Page, Schema};
use serde_json::{Value, json};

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

    Page::new("teams")
        .title("Teams")
        .schema([Section::new("Workspace teams")
            .description("Organize your teams and the people in each one.")
            .schema([Form::new("teams")
                .submit_action_label("Save teams")
                .fill_using(|context| async move {
                    let workspace = context.request().session()?.get::<Value>("workspace-teams");
                    Ok(workspace.unwrap_or_else(|| {
                        json!({
                            "teams": [{
                                "name": "Engineering",
                                "members": [{"name": "Ada Lovelace", "role": "lead"}],
                            }],
                        })
                    }))
                })
                .submit_using(|context, data: Value| async move {
                    context.request().session()?.put("workspace-teams", data);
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
                                Repeater::new("members")
                                    .add_action_label("Add member")
                                    .item_limit(20)
                                    .table([
                                        TableColumn::new("Member").mark_as_required(true),
                                        TableColumn::new("Role").mark_as_required(true),
                                    ])
                                    .schema([
                                        Component::from(
                                            TextInput::new("name")
                                                .label("Member name")
                                                .required(true)
                                                .max_length(80),
                                        ),
                                        Select::new("role")
                                            .required(true)
                                            .default("member")
                                            .options([("member", "Member"), ("lead", "Team lead")])
                                            .into(),
                                    ])
                                    .into(),
                            ]),
                    ),
                    Section::new("Directory preview")
                        .schema(Schema::new([directory]).from_state(true))
                        .into(),
                ])])])
}
