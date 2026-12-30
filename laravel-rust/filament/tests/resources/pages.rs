use filament::actions::{CreateAction, EditAction, ViewAction};
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::{CreateRecord, EditRecord, ListRecords, ViewRecord};
use filament::tables::TextColumn;
use filament::{Panel, Schema};
use laravel::Application;
use laravel::db::{self, values};
use laravel::testing::prelude::*;
use serde_json::{Map, Value};

use super::{Project, User, common, editor, table_app};

fn fields(operation: &str) -> Schema {
    Schema::new([
        TextInput::new(Project::name),
        TextInput::new(Project::budget).disabled(operation != "create"),
        TextInput::new(Project::status).hidden(operation == "view"),
    ])
}

fn shared_schema_app(dialogs: bool) -> laravel::Result<Application> {
    let projects = Resource::<_, User>::new(Project::query)
        .form(fields("edit"))
        .infolist(fields("view"))
        .actions([
            &CreateAction::new().schema(fields("create")),
            &EditAction::new(),
            &ViewAction::new(),
        ]);
    let projects = if dialogs {
        let index = ListRecords::route("/").header_actions([projects.action("create")?]);
        let buttons = [projects.action("edit")?, projects.action("view")?];
        projects
            .table(move |table| {
                table
                    .columns([TextColumn::new(Project::name)])
                    .record_actions(buttons.clone())
            })
            .pages([("index", index)])
    } else {
        projects
            .table(|table| table.columns([TextColumn::new(Project::name)]))
            .pages([
                ("index", ListRecords::route("/")),
                ("create", CreateRecord::route("/new")),
                ("edit", EditRecord::route("/{record}/edit")),
                ("view", ViewRecord::route("/{record}")),
            ])
    };
    Ok(table_app(Panel::new("admin").resources([projects])))
}

/// The fields of the page's form, or of the dialog opened from the list page.
async fn form_fields(app: &Application, dialogs: bool, operation: &Value) -> Value {
    let name = operation["operation"].as_str().unwrap();
    if !dialogs {
        return app
            .get(operation["path"].as_str().unwrap())
            .acting_as(&editor())
            .await
            .assert_ok()
            .assert_inertia()
            .prop("page.schema.0.schema")
            .unwrap()
            .clone();
    }
    let mut open = common::call(
        "headerActions.create",
        "prepareSurface",
        json!({"surface":"modal"}),
        json!({}),
    );
    if name != "create" {
        open["component"] = json!(common::record_action_component("projects", "1", name));
        open["table"] = json!({"component":"projects", "key":"1"});
    }
    app.post("/admin/projects")
        .acting_as(&editor())
        .json(open)
        .await
        .assert_ok()
        .json()["result"]["schema"][0]["schema"]
        .clone()
}

fn field_states(names: &Value, components: &Value) -> Value {
    let mut states = Map::new();
    for (index, name) in names.as_array().unwrap().iter().enumerate() {
        let name = name.as_str().unwrap();
        let component = &components[index];
        let key = component["key"].as_str().unwrap_or_default();
        assert!(key.ends_with(&format!(".{name}")), "{key}");
        let state = if component["hidden"] == true {
            "hidden"
        } else if component["props"]["disabled"] == true {
            "disabled"
        } else {
            "editable"
        };
        states.insert(name.to_owned(), state.into());
    }
    Value::Object(states)
}

#[laravel::test]
async fn one_schema_function_varies_the_create_edit_and_view_pages_and_dialogs()
-> laravel::Result<()> {
    let case: Value =
        serde_json::from_str(include_str!("../../../../conformance/shared-schema.json"))?;
    let project = &case["project"];
    for dialogs in [false, true] {
        let app = shared_schema_app(dialogs)?;
        app.scope(async || {
            db::table("projects")
                .insert(values! {
                    id: project["id"].as_u64().unwrap(),
                    organization_id: 7_i64,
                    active: true,
                    name: project["name"].as_str().unwrap(),
                    status: project["status"].as_str().unwrap(),
                    budget: project["budget"].as_i64().unwrap(),
                })
                .await?;
            for operation in case["operations"].as_array().unwrap() {
                let components = form_fields(&app, dialogs, operation).await;
                assert_eq!(
                    field_states(&case["fields"], &components),
                    operation["fields"],
                    "{}, dialogs: {dialogs}",
                    operation["operation"]
                );
            }
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}
