//! Which interfaces expose a panel's reads and actions, inspected without running an action or
//! reading a record, against the fixture panel that `conformance/inspection.json` describes.
#![cfg(feature = "database")]

use crate::common;

use std::env;
use std::fs;
use std::sync::{Arc, Mutex};

use filament::actions::{
    Action, ActionGroup, Approval, ApprovalContext, BulkAction, DeleteAction, DeleteBulkAction,
    RegisteredAction, ResultContext,
};
use filament::forms::{Select, TextInput};
use filament::history::Tracking;
use filament::resources::pages::{ListRecords, ListTab};
use filament::resources::{Api, Attribute, AttributeGroup, DataSource, RecordList, Resource};
use filament::schemas::Section;
use filament::tables::{Table, TextColumn};
use filament::{Attributes, Context, History, Inspection, Page, Panel, Realtime, Schema};
use laravel::auth::{self, Access, RememberToken};
use laravel::db::{self, values};
use laravel::hash::PasswordHash;
use laravel::http::MiddlewareGroup;
use laravel::http::middleware::PreventRequestForgery;
use laravel::model::{BelongsTo, model};
use laravel::rate_limit::Limit;
use laravel::session::StartSession;
use laravel::testing::prelude::*;
use laravel::{Enum, OrAbort};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

db::migrations!(fn migrations = "tests/fixtures/resources");

#[model]
struct Project {
    id: u64,
    name: String,
    budget: i64,
}

#[model(table = "projects")]
struct OwnedProject {
    id: u64,
    organization_id: i64,
    name: String,
    #[belongs_to]
    organization: BelongsTo<Organization>,
}

#[model]
struct Organization {
    id: i64,
    name: String,
}

#[model]
#[derive(Default, auth::Authenticatable)]
struct User {
    id: u64,
    manager: bool,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

/// The project values the data source offers. Inspection must not run the view decision,
/// which needs a signed-in user.
#[derive(Clone, Copy, Serialize, Deserialize, laravel::Enum)]
enum ProjectAttribute {
    Name,
}

impl Attributes for ProjectAttribute {
    fn attribute(self) -> filament::Attribute {
        match self {
            Self::Name => {
                filament::Attribute::new("name").authorize_view(|context: Context| async move {
                    let user = context.request().user::<User>().await?.or_abort(401)?;
                    Ok(Access::from(user.manager))
                })
            }
        }
    }
}

#[derive(Deserialize, Serialize)]
struct Rename {
    name: String,
}

async fn rename_project(_: &User, mut project: Project, input: Rename) -> laravel::Result<()> {
    project.update().name(input.name).await?;
    Ok(())
}

async fn archive_project(_: &User, project: Project) -> laravel::Result<Project> {
    Ok(project)
}

async fn is_manager(context: Context) -> laravel::Result<bool> {
    Ok(context
        .request()
        .user::<User>()
        .await?
        .is_some_and(|user| user.manager))
}

fn staff(rate_limit: u32, rename_api: bool) -> Panel {
    let rename = Action::new("rename")
        .authorize(is_manager)
        .disabled(|context: Context| async move { Ok(!is_manager(context).await?) })
        .schema((
            TextInput::new("name").required(true),
            Select::new("owner")
                .options([("ana", "Ana"), ("ben", "Ben")])
                .required(|context: Context| async move {
                    Ok(context.get_string("name").as_deref() == Some("x"))
                }),
        ))
        .rate_limit("rename", Limit::per_minute(rate_limit))
        .handler(rename_project)
        .requires_approval(
            Approval::new()
                .shared_across_panels(["old"])
                .shared_across_panels(["staff", "app", "staff"]),
        )
        .requires_read_identifier(true)
        .api(rename_api);
    let archive = Action::new("archive")
        .retryable(true)
        .record_handler(archive_project)
        .requires_approval(
            Approval::new()
                .shared_across_panels(["app", "staff"])
                .without_shared_panels()
                .authorize_direct_run_using(|user: &User, _: ApprovalContext<'_, Project>| {
                    user.manager
                }),
        )
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
        .api(true);
    let delete = DeleteAction::<Project, User>::new();
    let projects = Arc::new(
        Resource::new(Project::query)
            .attributes([
                Attribute::from_attribute(ProjectAttribute::Name).sortable(true),
                Attribute::new("budget").readable(|user: &User| user.manager),
            ])
            .table(|table| table.columns([TextColumn::new("name")]))
            .lists([("active", RecordList::new().only(["name"]))])
            .pages([(
                "index",
                ListRecords::route("/").tabs([
                    ("all", ListTab::new()),
                    ("active", ListTab::new().list("active").badge()),
                ]),
            )])
            .read_identifier_using(|project: &Project| project.name.clone())
            .authorize_delete_using(|_: &User, _: &Project| true)
            .api(|api: Api<User>| api.lists(["active"]))
            .data_source(true)
            .actions([&rename, &archive, &delete]),
    );
    let overview = Page::new("overview").content((
        rename.for_subject(&projects).unwrap(),
        delete.for_subject(&projects).unwrap(),
        projects.get_table(),
    ));

    let panel = Panel::new("staff")
        .resources([Arc::clone(&projects)])
        .pages([overview])
        .open_api(true);
    #[cfg(feature = "agents")]
    let panel = panel.agent(filament::agents::Agent::new(Assistant).resource_tools(
        filament::agents::ResourceTools::new().resource("projects", ["read", "list"]),
    ));
    panel
}

#[cfg(feature = "agents")]
#[derive(Clone)]
struct Assistant;

#[cfg(feature = "agents")]
#[laravel::ai::agent]
impl laravel::ai::Agent for Assistant {
    fn instructions(&self) -> String {
        "Answer questions about projects.".to_owned()
    }
}

fn app(panel: Panel) -> Application {
    common::configure([panel])
        .with_providers(|providers| {
            providers.add(
                History::new().observe::<Project>(
                    Tracking::new().fields(["name"]).without_values(["budget"]),
                ),
            );
            providers.add(Realtime::new().observe::<Project>());
        })
        .with_migrations(migrations())
        .create()
}

fn fixture() -> Value {
    serde_json::from_str(include_str!("../../../conformance/inspection.json")).unwrap()
}

/// Whether a fact matches the fixture's, where `$any` matches any value and `null` an absent one.
fn matches(expected: &Value, actual: Option<&Value>) -> bool {
    match (expected, actual) {
        (Value::Null, actual) => actual.is_none_or(Value::is_null),
        (Value::String(any), actual) if any == "$any" => {
            actual.is_some_and(|value| !value.is_null())
        }
        (Value::Object(expected), Some(Value::Object(actual))) => {
            expected.len() == actual.len()
                && expected
                    .iter()
                    .all(|(key, value)| matches(value, actual.get(key)))
        }
        (Value::Array(expected), Some(Value::Array(actual))) => {
            expected.len() == actual.len()
                && expected
                    .iter()
                    .zip(actual)
                    .all(|(expected, actual)| matches(expected, Some(actual)))
        }
        (expected, actual) => actual == Some(expected),
    }
}

/// The fact or group of facts at a dotted path, such as `interfaces.ui.path`.
fn fact<'a>(inspection: &'a Inspection, path: &str) -> Option<&'a Value> {
    let (first, rest) = path.split_once('.').unwrap_or((path, ""));
    let value = inspection.facts().get(first)?;
    if rest.is_empty() {
        return Some(value);
    }
    value.pointer(&format!("/{}", rest.replace('.', "/")))
}

fn assert_facts(expected: &Map<String, Value>, inspection: &Inspection) {
    for (path, expected) in expected {
        let actual = fact(inspection, path);
        assert!(matches(expected, actual), "[{path}] is {actual:?}");
    }
}

#[laravel::test]
async fn shows_which_interfaces_expose_each_read_and_action_without_reading_or_writing_records() {
    let panel = staff(5, true);
    app(panel.clone())
        .scope(async || {
            db::table("projects")
                .insert(values! {
                    id: 1, organization_id: 1, active: true, name: "Elm", status: "open", budget: 10,
                })
                .await?;
            let queries = Arc::new(Mutex::new(Vec::new()));
            let log = Arc::clone(&queries);
            db::listen(move |query| log.lock().unwrap().push(query.sql.clone()));

            let inspection = panel.inspect().await?;

            assert_facts(fixture()["facts"].as_object().unwrap(), &inspection);
            assert!(fact(&inspection, "resources.projects.actions.archive.approvalPanels").is_none());
            assert_eq!(*queries.lock().unwrap(), Vec::<String>::new());
            assert_eq!(db::table("projects").count().await?, 1);
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
}

#[laravel::test]
async fn page_access_limits_resolved_placements_independently_of_navigation() {
    let rename = Action::new("rename").handler(rename_project);
    let projects = Arc::new(
        Resource::<Project, User>::new(Project::query)
            .table(|table| table.columns([TextColumn::new("name")]))
            .actions([&rename])
            .pages([(
                "view",
                Page::route("/{record}").authorize_access(Access::deny_as_not_found()),
            )]),
    );
    let panel = Panel::new("staff")
        .resources([Arc::clone(&projects)])
        .pages([
            Page::new("reports")
                .register_navigation(false)
                .content([projects.get_table()]),
            Page::new("private")
                .authorize_access(|context: Context| async move {
                    let user = context
                        .request()
                        .user::<User>()
                        .await?
                        .expect("resolved inspection only");
                    Ok(Access::from(user.manager))
                })
                .navigation_badge(|_: Context| async {
                    panic!("inspection should not render navigation")
                })
                .content((projects.get_table(), rename.for_subject(&projects).unwrap())),
            Page::new("dynamic")
                .authorize_access(Access::deny_with_status(403))
                .content([
                    Section::new("Details").schema(|_: Context| async { Ok(Schema::default()) })
                ]),
        ]);
    app(panel.clone())
        .scope(async || {
            let inspection = panel.inspect().await?;
            assert_facts(json!({
                "interfaces.ui.pageAccess.reports": {"state":"none"},
                "interfaces.ui.pageAccess.private": {"state":"dynamic", "source":"authorize_access() callback"},
                "interfaces.ui.pageAccess.dynamic": {"state":"fixed", "value":false},
                "resources.projects.reads.list.ui.pages.state": "unknown",
                "resources.projects.reads.record.ui.pages": ["projects/{record}"],
            }).as_object().unwrap(), &inspection);

            let inspection = panel.inspect().as_user(&User::default()).await?;
            assert_facts(json!({
                "interfaces.ui.pageAccess.private.resolved": false,
                "resources.projects.reads.list.ui.pages": ["reports"],
                "resources.projects.reads.record.ui": null,
                "resources.projects.actions.rename.ui": null,
            }).as_object().unwrap(), &inspection);

            let manager = User { manager: true, ..User::default() };
            let inspection = panel.inspect().as_user(&manager).await?;
            assert_facts(json!({
                "interfaces.ui.pageAccess.private.resolved": true,
                "resources.projects.reads.list.ui.pages": ["reports", "private"],
                "resources.projects.actions.rename.ui.pages": ["private"],
            }).as_object().unwrap(), &inspection);
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
}

#[laravel::test]
async fn resolves_dynamic_settings_for_a_caller_and_form_state() {
    let fixture = &fixture()["resolved"];
    let caller = User {
        id: fixture["caller"]["id"].as_u64().unwrap(),
        manager: fixture["caller"]["manager"] == true,
        ..User::default()
    };
    let panel = staff(5, true);
    app(panel.clone())
        .scope(async || {
            let queries = Arc::new(Mutex::new(Vec::new()));
            let log = Arc::clone(&queries);
            db::listen(move |query| log.lock().unwrap().push(query.sql.clone()));

            let inspection = panel
                .inspect()
                .as_user(&caller)
                .state(fixture["state"].clone())
                .await?;

            assert_facts(fixture["facts"].as_object().unwrap(), &inspection);
            assert_eq!(*queries.lock().unwrap(), Vec::<String>::new());
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
}

#[laravel::test]
async fn lists_a_change_in_exposure_and_a_change_to_a_restriction() {
    let fixture = &fixture()["changes"];
    let before_panel = staff(5, true);
    let before = app(before_panel.clone())
        .scope(async || before_panel.inspect().await)
        .await
        .unwrap();
    let after_panel = staff(
        u32::try_from(fixture["rateLimit"].as_u64().unwrap()).unwrap(),
        fixture["renameApi"] == true,
    );
    let after = app(after_panel.clone())
        .scope(async || after_panel.inspect().await)
        .await
        .unwrap();

    let changes = before.compare(&after);

    let paths: Vec<_> = changes.iter().map(|change| change.path.as_str()).collect();
    assert_eq!(serde_json::to_value(paths).unwrap(), fixture["paths"]);
    let rate_limit =
        |attempts: u32| json!({"state": "fixed", "value": {"attempts": attempts, "seconds": 60}});
    assert_eq!(changes[0].before, Some(rate_limit(5)));
    assert_eq!(changes[0].after, Some(rate_limit(10)));
    assert_eq!(changes[1].after, None);
    assert_eq!(
        Inspection::from(serde_json::to_value(&before).unwrap()).compare(&before),
        []
    );
}

#[laravel::test]
async fn reports_a_bulk_placement_on_its_table_resource_and_different_settings_as_unknown() {
    let archive = Arc::new(
        Action::new("archive")
            .hidden(true)
            .rate_limit("archive", Limit::per_minute(1))
            .retryable(true)
            .record_handler(archive_project)
            .requires_approval(Approval::new())
            .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
            .requires_read_identifier(true),
    );
    let close = Arc::new(
        Action::new("close")
            .hidden(true)
            .rate_limit("close", Limit::per_minute(1))
            .record_handler(archive_project),
    );
    let reopen = Arc::new(Action::new("reopen").record_handler(archive_project));
    let (bulk_archive, bulk_close) = (Arc::clone(&archive), Arc::clone(&close));
    let bulk_reopen = Arc::clone(&reopen);
    let projects = Arc::new(
        Resource::new(Project::query)
            .read_identifier_using(|project: &Project| project.name.clone())
            .actions([&*archive, &*close, &*reopen])
            .table(move |table: Table<User>| {
                table
                    .columns([TextColumn::new("name")])
                    .toolbar_actions([ActionGroup::new("bulk").actions([ActionGroup::new("more")
                        .actions([
                            // Renaming the placement keeps it under the registered action.
                            BulkAction::new(&*bulk_archive)
                                .key("archiveSelected")
                                .authorize(is_manager)
                                .rate_limit("archive-selected", Limit::per_minute(3))
                                .requires_confirmation(true),
                            BulkAction::new(&*bulk_close).requires_confirmation(true),
                        ])])])
                    // Only a table's toolbar runs a bulk action.
                    .empty_state(
                        ActionGroup::new("other").actions([BulkAction::new(&*bulk_reopen)]),
                    )
            }),
    );
    let catalogue = Arc::new(
        Resource::new(Project::query)
            .slug("catalogue")
            .read_identifier_using(|project: &Project| project.name.clone())
            .actions([&*archive]),
    );
    let overview = Page::new("overview")
        .content((close.for_subject(&projects).unwrap(), projects.get_table()));
    let panel = Panel::new("staff")
        .resources([Arc::clone(&projects), catalogue])
        .pages([overview]);
    app(panel.clone())
        .scope(async || {
            let inspection = panel.inspect().await?;

            let archive = "resources.projects.actions.archive.ui";
            let close = "resources.projects.actions.close.ui";
            let expected = json!({
                format!("{archive}.pages"): ["overview"],
                format!("{archive}.hidden"): {"state": "none"},
                format!("{archive}.confirmation"): {"state": "fixed", "value": "dialog"},
                format!("{archive}.approval"): {"state": "fixed", "value": true},
                format!("{archive}.authorize.state"): "dynamic",
                format!("{archive}.rateLimit"): {"state": "fixed", "value": {"attempts": 3, "seconds": 60}},
                "resources.projects.actions.archiveSelected": null,
                format!("{archive}.readIdentifier"): {"state": "fixed", "value": "required"},
                format!("{archive}.retries"): {"state": "none"},
                "resources.projects.actions.archive.api": null,
                "resources.catalogue.actions.archive.ui": null,
                "resources.projects.actions.reopen.ui": null,
                format!("{close}.pages"): ["overview"],
                format!("{close}.hidden.state"): "unknown",
                format!("{close}.disabled"): {"state": "none"},
                format!("{close}.confirmation.state"): "unknown",
                format!("{close}.rateLimit.state"): "unknown",
                format!("{close}.retries"): {"state": "none"},
            });
            assert_facts(expected.as_object().unwrap(), &inspection);
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
}

#[laravel::test]
async fn reports_a_bulk_delete_that_skips_the_registered_delete_as_unknown() {
    let own = "The bulk action runs its own write with `using()`, `before()`, `after()` or `authorize_individual_records()`, without the registered action's hooks or approval.";
    let fast = "without_fetching_selected_records() deletes the selection with one query, without per-record checks or model events: Projects have no observers.";
    let fails =
        "The bulk delete fails because the registered action [delete] isn't a DeleteAction.";
    let bulk = DeleteBulkAction::<Project, User>::new();
    // Each case: whether the resource registers a `DeleteAction`, the bulk action, whether
    // inspection attaches it to the registered `delete`, and the handler it reports.
    let cases = vec![
        (true, bulk.clone(), true, None),
        (true, bulk.clone().key("deleteSelected"), true, None),
        (
            true,
            bulk.clone()
                .before(|_: &User, _: Project| async { Ok::<_, laravel::Error>(()) }),
            true,
            Some(own),
        ),
        (
            true,
            bulk.clone()
                .without_fetching_selected_records("Projects have no observers."),
            true,
            Some(fast),
        ),
        (
            true,
            bulk.clone().action(|_, _: Vec<Project>| async { Ok(()) }),
            false,
            None,
        ),
        (false, bulk.clone(), true, Some(fails)),
    ];
    for (is_delete_action, bulk, attached, reason) in cases {
        let delete = DeleteAction::<Project, User>::new();
        let other = Action::new("delete")
            .record_handler(async |_: &User, _: Project| Ok::<_, laravel::Error>(()));
        let registered: &dyn RegisteredAction<Resource<Project, User>> =
            if is_delete_action { &delete } else { &other };
        let projects = Arc::new(Resource::new(Project::query).actions([registered]).table(
            move |table: Table<User>| {
                table
                    .columns([TextColumn::new("name")])
                    .toolbar_actions([bulk.clone()])
            },
        ));
        let overview = Page::new("overview").content([projects.get_table()]);
        let panel = Panel::new("staff")
            .resources([Arc::clone(&projects)])
            .pages([overview]);
        app(panel.clone())
            .scope(async || {
                let inspection = panel.inspect().await?;
                let ui = "resources.projects.actions.delete.ui";
                let pages = fact(&inspection, &format!("{ui}.pages"));
                if attached {
                    assert_eq!(pages, Some(&json!(["overview"])));
                } else {
                    assert_eq!(pages, None);
                }
                let handler = reason.map(|reason| json!({"state": "unknown", "reason": reason}));
                assert_eq!(
                    fact(&inspection, &format!("{ui}.handler")),
                    handler.as_ref()
                );
                Ok::<_, laravel::Error>(())
            })
            .await
            .unwrap();
    }
}

#[laravel::test]
async fn reports_a_custom_query_and_a_schema_built_in_a_callback_as_unknown() {
    let rename = Action::new("rename").handler(rename_project);
    let projects = Arc::new(
        Resource::<Project, User>::new(|| Project::query().filter(Project::budget.gt(0)))
            .actions([&rename]),
    );
    let panel = Panel::new("staff")
        .resources([Arc::clone(&projects)])
        .pages([
            Page::new("overview").content([
                Section::new("Details").schema(|_: Context| async { Ok(Schema::default()) })
            ]),
            Page::new("archive").content([rename.for_subject(&projects).unwrap()]),
        ]);
    app(panel.clone())
        .scope(async || {
            let inspection = panel.inspect().await?;

            assert_eq!(
                fact(&inspection, "resources.projects.access.query.state"),
                Some(&Value::from("unknown"))
            );
            assert_eq!(
                fact(&inspection, "resources.projects.actions.rename.ui.pages"),
                Some(&json!({
                    "state": "unknown",
                    "reason": "Placed on [archive]. Page [overview] builds part of its content in a callback.",
                }))
            );
            assert_eq!(
                fact(&inspection, "resources.projects.reads.record.ui.pages.reason"),
                Some(&Value::from("Page [overview] builds part of its content in a callback."))
            );
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
}

#[laravel::test]
async fn lists_the_values_a_data_source_read_may_return_without_resolving_relationships() {
    let panel = Panel::new("staff").pages([]).resources([
        Resource::<OwnedProject, User>::new(OwnedProject::query)
            .slug("fixed")
            .relationships([OwnedProject::organization])
            .attributes(ProjectAttribute::VARIANTS)
            .list(RecordList::new())
            .data_source(|source: DataSource<User>| {
                source
                    .only((OwnedProject::name, "organization.name"))
                    .default_list(RecordList::new().only([OwnedProject::name]))
            }),
        Resource::<OwnedProject, User>::new(OwnedProject::query)
            .slug("using")
            .relationships(|_: &User| [OwnedProject::organization])
            .attributes(ProjectAttribute::VARIANTS)
            .data_source(|source: DataSource<User>| source.only(["organization.name"])),
    ]);
    app(panel.clone())
        .scope(async || {
            let inspection = panel.inspect().await?;
            let none = json!({"readable": {"state": "none"}});

            assert_eq!(
                fact(&inspection, "resources.fixed.reads.record.data.attributes"),
                Some(&json!({"name": none, "organization.name": none}))
            );
            // The fixed default list narrows its values, as it does a request's.
            assert_eq!(
                fact(&inspection, "resources.fixed.reads.list.data.attributes"),
                Some(&json!({"name": none}))
            );
            assert_eq!(
                fact(&inspection, "resources.using.reads.record.data.attributes"),
                Some(&json!({
                    "state": "unknown",
                    "reason": "relationships() lists the relationships in a callback.",
                }))
            );
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
}

#[laravel::test]
async fn describes_fields_in_layouts_grouped_attributes_and_embedded_placements() {
    let rename = Action::new("rename")
        .schema((
            Section::new("Owner").schema([Select::new("owner")
                .options([("ana", "Ana")])
                .required(|_: Context| async { Ok(true) })]),
            Section::new("Later").schema(|_: Context| async { Ok(Schema::default()) }),
        ))
        .handler(rename_project);
    let projects = Arc::new(
        Resource::new(Project::query)
            .attributes([AttributeGroup::new("money")
                .readable(|user: &User| user.manager)
                .attributes([Attribute::new("budget").readable(|user: &User| user.id == 1)])])
            .table(|table| {
                table
                    .columns([TextColumn::new("name")])
                    .embeddable(|_: Context| async { Ok(true) })
            })
            .api(true)
            .actions([&rename]),
    );
    let widget = Schema::new([rename.for_subject(&projects).unwrap()]).name("widget");
    let panel = Panel::new("staff")
        .resources([Arc::clone(&projects)])
        .embeddable_schemas([widget]);
    app(panel.clone())
        .scope(async || {
            let inspection = panel.inspect().await?;
            let resolved = panel
                .inspect()
                .as_user(&User {
                    id: 2,
                    manager: true,
                    ..User::default()
                })
                .await?;

            let rename = "resources.projects.actions.rename.ui";
            assert_eq!(
                fact(&inspection, &format!("{rename}.pages")),
                Some(&json!(["_schemas/widget"]))
            );
            assert_eq!(
                fact(&inspection, &format!("{rename}.fields")),
                Some(&json!({
                    "owner": {"required": {"state": "dynamic", "source": "required() callback"}},
                    "*": {
                        "state": "unknown",
                        "reason": "A layout in the form builds its fields in a callback.",
                    },
                }))
            );
            let budget = "resources.projects.reads.record.api.attributes.budget.readable";
            let source = "readable() callback and readable() callback";
            assert_eq!(
                fact(&inspection, budget),
                Some(&json!({"state": "dynamic", "source": source}))
            );
            assert_eq!(
                fact(&resolved, budget),
                Some(&json!({"state": "dynamic", "source": source, "resolved": false}))
            );
            assert_eq!(
                fact(&inspection, "resources.projects.reads.list.ui"),
                Some(&json!({
                    // The rename modal's second layout builds its schema in a callback.
                    "pages": {
                        "state": "unknown",
                        "reason": "Page [_schemas/widget] builds part of its content in a callback.",
                    },
                    "embedded": {
                        "route": "GET /staff/_schemas/resources/projects",
                        "when": {"state": "dynamic", "source": "embeddable() callback"},
                    },
                }))
            );
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
}

#[laravel::test]
async fn keeps_a_page_known_when_only_a_table_empty_state_heading_is_a_callback() {
    let projects = Arc::new(
        Resource::<Project, User>::new(Project::query).table(|table| {
            table
                .columns([TextColumn::new("name")])
                .empty_state_heading(|_: Context| async { Ok("No projects".to_owned()) })
        }),
    );
    let panel = Panel::new("staff")
        .resources([Arc::clone(&projects)])
        .pages([Page::new("overview").content([projects.get_table()])]);
    app(panel.clone())
        .scope(async || {
            let inspection = panel.inspect().await?;

            assert_eq!(
                fact(&inspection, "resources.projects.reads.list.ui.pages"),
                Some(&json!(["overview"]))
            );
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
}

#[laravel::test]
async fn saves_an_inspection_as_json_and_compares_it_from_the_command_line() {
    let app = app(staff(5, true));
    let saved = app.command("filament:inspect staff --json").await;
    saved.assert_successful();
    let path = env::temp_dir().join(format!("filament-inspection-{}.json", std::process::id()));
    fs::write(&path, saved.output()).unwrap();

    app.command(&format!(
        "filament:inspect staff --compare={}",
        path.display()
    ))
    .await
    .assert_successful()
    .assert_output_contains("Nothing changed.");
    app.command("filament:inspect staff")
        .await
        .assert_successful()
        .assert_output_contains("resources.projects.actions.rename.api.readIdentifier  required");
    app.command("filament:inspect missing")
        .await
        .assert_failed();
    app.command(r#"filament:inspect staff --state={"name":"x"}"#)
        .await
        .assert_failed()
        .assert_error_output_contains("Pass --user with --state.");
    app.command(r#"filament:inspect staff --user= --state={"name":"x"}"#)
        .await
        .assert_failed()
        .assert_error_output_contains("Pass --user with --state.");
    app.command("filament:inspect staff --user=999 --state=[]")
        .await
        .assert_failed()
        .assert_error_output_contains("The form state must be a JSON object.");
    fs::remove_file(&path).unwrap();
    app.command(&format!(
        "filament:inspect staff --compare={}",
        path.display()
    ))
    .await
    .assert_failed()
    .assert_error_output_contains(&format!("There is no inspection at [{}].", path.display()));
}

#[laravel::test]
async fn lists_a_custom_middleware_group_before_the_panel_middleware_on_the_ui() {
    let panel = staff(5, true)
        .middleware_group(MiddlewareGroup::new().with(StartSession))
        .middleware(PreventRequestForgery::new());
    app(panel.clone())
        .scope(async || {
            let inspection = panel.inspect().await?;

            let reason = fact(&inspection, "interfaces.ui.middleware.reason")
                .and_then(Value::as_str)
                .unwrap();
            let (session, forgery) = (
                reason.find("StartSession").unwrap(),
                reason.find("PreventRequestForgery").unwrap(),
            );
            assert!(session < forgery, "{reason}");
            assert!(
                !fact(&inspection, "interfaces.api.middleware.reason")
                    .and_then(Value::as_str)
                    .unwrap()
                    .contains("StartSession")
            );
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
}
