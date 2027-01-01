//! Page and table exports over HTTP and through the database queue.
#![cfg(feature = "database")]

use crate::common;

use std::io::{Cursor, Read};
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};

use filament::actions::exports::{ExportColumn, Exporter};
use filament::actions::{ActionGroup, ActionReceipts, ExportAction, ExportBulkAction};
use filament::expression::state;
use filament::resources::filters::SelectFilter;
use filament::resources::pages::ListTab;
use filament::resources::{Attribute as ResourceAttribute, Record, RecordList, Resource};
use filament::schemas::{Modal, Section};
use filament::tables::{Direction, Stack, Table, TextColumn};
use filament::{Attribute, Attributes, Context, HasTenants, Page, Panel, Width};
use laravel::auth::{self, Access};
use laravel::db::{self, col, values};
use laravel::hash::PasswordHash;
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{BelongsTo, HasMany, Model, Users, model};
use laravel::testing::prelude::*;
use laravel::{Application, OrAbort, lang, storage};
use serde_json::Value;
use zip::ZipArchive;

const PAGE: &str = "/staff/reports";

#[model]
#[derive(Default, auth::Authenticatable)]
struct User {
    id: i64,
    email: String,
    active: bool,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<auth::RememberToken>,
}

#[model]
struct Order {
    id: i64,
    number: String,
    status: String,
    notes: String,
    #[has_many]
    items: HasMany<Item>,
}

#[model]
struct Item {
    id: i64,
    order_id: i64,
    #[belongs_to]
    order: BelongsTo<Order>,
}

impl HasTenants<Order> for User {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Order>> {
        Order::query().get().await
    }

    fn can_access_tenant(&self, _: &Order) -> impl Future<Output = laravel::Result<bool>> {
        std::future::ready(Ok(true))
    }
}

struct IdExporter;

impl<M: Model> Exporter<M> for IdExporter {
    fn columns(&self) -> Vec<ExportColumn> {
        vec![ExportColumn::new("id")]
    }
}

#[derive(Clone, Copy, serde::Deserialize, serde::Serialize, laravel::Enum)]
enum OrderAttribute {
    Number,
    Status,
    Notes,
    Secret,
}

impl Attributes for OrderAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Number => {
                Attribute::new(Order::number).authorize_view(Access::deny_as_not_found())
            }
            Self::Status => Attribute::new(Order::status)
                .label("Order status")
                .options([("sent", "Shipped"), ("draft", "Draft")]),
            Self::Notes => {
                Attribute::new(Order::notes).authorize_view(|context: Context| async move {
                    Ok(Access::from(
                        context
                            .subject::<Order>()?
                            .is_none_or(|order| order.id != 1),
                    ))
                })
            }
            Self::Secret => Attribute::new("secret").authorize_view(Access::deny_as_not_found()),
        }
    }
}

struct OrderExporter;

impl Exporter<Order> for OrderExporter {
    fn columns(&self) -> Vec<ExportColumn> {
        vec![
            ExportColumn::new(Order::number).format_state_using(|_, state| async move {
                Ok(json!(state.as_str().unwrap().to_lowercase()))
            }),
            ExportColumn::from_attribute(OrderAttribute::Status),
            ExportColumn::from_attribute(OrderAttribute::Notes).format_state_using(
                |_, state| async move {
                    assert_ne!(state, "hidden");
                    Ok(state)
                },
            ),
            ExportColumn::new("items_count").counts(Order::items),
            ExportColumn::new("reference").state(|context: Context| async move {
                let order = context.subject::<Order>()?.or_abort(404)?;
                assert_ne!(order.id, 3);
                Ok(json!(format!("#{}", order.id)))
            }),
            ExportColumn::new(Order::id).enabled_by_default(false),
            ExportColumn::from_attribute(OrderAttribute::Secret)
                .label(|_: Context| async { panic!("denied heading") }),
        ]
    }
}

struct MachineOrderExporter;

impl Exporter<Order> for MachineOrderExporter {
    fn columns(&self) -> Vec<ExportColumn> {
        vec![
            ExportColumn::new(Order::id),
            ExportColumn::new("reference")
                .state("+44 1234")
                .prevent_formula_injection(false),
            ExportColumn::new(Order::number)
                .prefix("@")
                .prevent_formula_injection(false)
                .prevent_formula_injection(true),
            ExportColumn::new(Order::notes)
                .state("@support")
                .prevent_formula_injection(|context: Context| async move {
                    Ok(context.subject::<Order>()?.or_abort(404)?.id == 1)
                }),
        ]
    }
}

fn app() -> laravel::Result<Application> {
    export_app(OrderExporter, false)
}

fn export_app(exporter: impl Exporter<Order>, restricted: bool) -> laravel::Result<Application> {
    let export = ExportAction::new()
        .exporter(exporter)
        .column_mapping(!restricted)
        .column_mapping_columns(4)
        .chunk_size(1)
        .max_rows(3);
    let export = if restricted {
        export.without_max_rows()
    } else {
        export
    };
    let selected = ExportBulkAction::new().exporter(OrderExporter);
    let orders = Resource::new(Order::query)
        .relationships([Order::items])
        .read_identifier_using(|order| order.notes.clone())
        .authorize_record_using(|_: &User, order: &Order| order.id != 3)
        .actions([&export, &selected])
        .table(|table| {
            table
                .columns([
                    TextColumn::new(Order::number)
                        .sortable(true)
                        .searchable(|user: &User| user.email == "one@example.com"),
                    TextColumn::new(Order::status)
                        .searchable_is_individual(true)
                        .searchable_is_global(false),
                ])
                .filters([SelectFilter::new(Order::status)
                    .options([("sent", "Shipped"), ("draft", "Draft")])])
                .paginated([1])
                .deselect_all_records_when_filtered(false)
        });
    let table = orders.get_table();
    let orders = if restricted {
        orders
            .attributes([
                ResourceAttribute::from_attribute(OrderAttribute::Number),
                ResourceAttribute::new(Order::status),
                ResourceAttribute::new(Order::notes).readable(false),
            ])
            .list(RecordList::new().only(["number", "notes"]))
    } else {
        orders
    };
    let table = table.toolbar_actions([orders.action("export")?, orders.action("exportSelected")?]);
    Ok(panel_app(orders, Page::new("reports").content([table])))
}

#[middleware]
async fn locale(request: Request, next: Next) -> laravel::Result<Response> {
    if let Some(locale) = request.header("x-locale") {
        lang::set_locale(locale);
    }
    Ok(next.run(request).await)
}

fn panel_app(orders: Resource<Order, User>, page: Page) -> Application {
    reports_app(Panel::new("staff").resources([orders]).pages([page]))
}

fn reports_app(panel: Panel) -> Application {
    let panel = panel
        .middleware(locale)
        .can_access_panel(|user: &User| user.active)
        .database_notifications(true);
    queued_app(panel)
}

fn queued_app<T: Clone + Send + Sync + 'static>(panel: Panel<User, T>) -> Application {
    common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| config.queue.default = "database".into())
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create()
}

async fn seed() -> laravel::Result<(Value, User)> {
    let fixture: Value = serde_json::from_str(include_str!("../../../conformance/exports.json"))?;
    storage::fake("local")?;
    let connection = db::default_connection()?;
    connection.transaction(ActionReceipts::migrate).await?;
    for statement in [
        "CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue TEXT, payload TEXT, attempts INTEGER, reserved_at TIMESTAMP, available_at TIMESTAMP, created_at TIMESTAMP)",
        "CREATE TABLE failed_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id TEXT UNIQUE, connection TEXT, queue TEXT, payload TEXT, error TEXT, failed_at TIMESTAMP)",
        "CREATE TABLE filament_notifications (id TEXT PRIMARY KEY, scope TEXT, kind TEXT, data TEXT, created_at TIMESTAMP, read_at TIMESTAMP)",
        "CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, active BOOLEAN, password TEXT, remember_token TEXT)",
        "INSERT INTO users VALUES (1, 'one@example.com', 1, null, null), (2, 'two@example.com', 1, null, null)",
        "CREATE TABLE orders (id INTEGER PRIMARY KEY, number TEXT, status TEXT, notes TEXT)",
        "CREATE TABLE items (id INTEGER PRIMARY KEY, order_id INTEGER)",
        "INSERT INTO items VALUES (1,4), (2,4), (3,3)",
    ] {
        connection.query(statement).statement().await?;
    }
    for order in fixture["orders"].as_array().unwrap() {
        db::table("orders")
            .insert(values! {
                id:order["id"].as_i64().unwrap(), number:order["number"].as_str().unwrap(),
                status:order["status"].as_str().unwrap(), notes:order["notes"].as_str().unwrap(),
            })
            .await?;
    }
    Ok((fixture, User::find_or_fail(1).await?))
}

fn prepare(fixture: &Value) -> Value {
    let mut request = common::call(
        "orders.toolbarActions.export",
        "prepareSurface",
        json!({"surface":"modal"}),
        json!({}),
    );
    request["table"] = fixture["table"].clone();
    request
}

fn submit(fixture: &Value, name: &str) -> Value {
    json!({ "component":format!("orders.toolbarActions.{name}"), "method":"applySurface", "table":fixture["table"],
        "arguments":{"surface":"modal", "key":"modal", "request":common::call("form", "submit", json!({}), fixture["state"].clone())} })
}

async fn work(app: &Application) -> laravel::Result<()> {
    assert_eq!(db::table("jobs").count().await?, 1);
    assert_eq!(db::table("filament_notifications").count().await?, 0);
    app.command("queue:work --stop-when-empty --max-jobs=1")
        .await
        .assert_successful();
    assert_eq!(db::table("jobs").count().await?, 0);
    Ok(())
}

async fn notification() -> laravel::Result<Value> {
    assert_eq!(
        db::table("failed_jobs").value::<String>("error").await?,
        None
    );
    assert_eq!(db::table("filament_notifications").count().await?, 1);
    let data = db::table("filament_notifications")
        .value::<String>("data")
        .await?
        .unwrap();
    Ok(serde_json::from_str(&data)?)
}

async fn link() -> laravel::Result<String> {
    let notification = notification().await?;
    let html = notification["body"]["html"].as_str().unwrap();
    Ok(html
        .split("href=\"")
        .nth(1)
        .unwrap()
        .split('"')
        .next()
        .unwrap()
        .to_owned())
}

fn page_request() -> Value {
    let mut request = submit(&json!({"state":{"format":"csv"}}), "export");
    request["component"] = json!("export");
    request.as_object_mut().unwrap().remove("table");
    request
}

#[laravel::test]
async fn page_and_inline_table_exports_keep_resource_record_and_attribute_limits()
-> laravel::Result<()> {
    for (on_table, registered) in [(true, false), (false, false), (false, true)] {
        let export = ExportAction::new()
            .exporter(OrderExporter)
            .column_mapping(false);
        let orders = Resource::<_, User>::new(Order::query)
            .modify_query_using(|_, query| query.filter(Order::id.ne(1)))
            .authorize_record_using(|_: &User, order: &Order| order.id != 3)
            .attributes([
                ResourceAttribute::new(Order::number),
                ResourceAttribute::new(Order::notes).readable(false),
            ])
            .list(RecordList::new().only(["number", "notes"]))
            .table(|table| table.columns([TextColumn::new(Order::number).searchable(true)]));
        let page = Page::new("reports");
        let (app, path) = if on_table {
            let table = orders
                .get_table()
                .toolbar_actions([export.for_user::<User>()?]);
            (panel_app(orders, page.content([table])), PAGE)
        } else if registered {
            let orders = orders.actions([&export]);
            let page = page.content([orders.action("export")?]);
            (panel_app(orders, page), PAGE)
        } else {
            let page = Page::route("/reports").content([export.for_user::<User>()?]);
            let orders = orders
                .without_list()
                .lists([("open", RecordList::new())])
                .pages([("reports", page)]);
            (
                reports_app(Panel::new("staff").resources([orders])),
                "/staff/orders/reports",
            )
        };
        app.scope(async || {
            let (_, user) = seed().await?;
            let request = if on_table {
                submit(
                    &json!({"state":{"format":"csv"},"table":{"component":"orders","search":"A-"}}),
                    "export",
                )
            } else {
                page_request()
            };
            app.post(path)
                .acting_as(&user)
                .json(request)
                .await
                .assert_ok()
                .assert_json_path("result.outcome", "accepted");
            work(&app).await?;
            let file = app
                .get(link().await?)
                .acting_as(&user)
                .await
                .assert_ok()
                .text();
            let expected = if on_table {
                vec!["Number", "a-01"]
            } else if registered {
                vec!["Number", "c-02", "a-01"]
            } else {
                // Without the default list's `only()`, the computed column is available too.
                vec!["Number,Reference", "c-02,#2", "a-01,#4"]
            };
            let csv = file.strip_prefix('\u{feff}').unwrap();
            assert_eq!(csv.lines().collect::<Vec<_>>(), expected);
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}

#[laravel::test]
async fn standalone_exports_bind_the_receipt_and_download_to_the_authorized_mount()
-> laravel::Result<()> {
    let allowed = Arc::new(AtomicBool::new(true));
    let gate = allowed.clone();
    let export = ExportAction::new()
        .exporter(OrderExporter)
        .column_mapping(false)
        .modify_query_using(|_, query| query.filter(Order::id.eq(4)))
        .for_user::<User>()?
        .authorize(move |_: Context| {
            let allowed = gate.load(Ordering::Relaxed);
            async move { Ok(allowed) }
        });
    let app = reports_app(Panel::new("staff").pages([
        Page::new("reports").content((
            export.clone(),
            ActionGroup::new("more").actions([export.clone()]),
        )),
        Page::new("other").content([export]),
    ]));
    app.scope(async || {
        let (_, user) = seed().await?;
        let url = "/staff/reports?region=north";
        let mut forged = page_request();
        forged["table"] = json!({"component":"orders"});
        app.post(url)
            .acting_as(&user)
            .json(forged)
            .await
            .assert_not_found();
        let accepted = app
            .post(url)
            .acting_as(&user)
            .json(page_request())
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted")
            .json();
        let poll = |key| {
            common::call(
                key,
                "actionResult",
                json!({"requestId":accepted["result"]["requestId"]}),
                json!({}),
            )
        };
        app.post(url)
            .acting_as(&user)
            .json(poll("export"))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        for (path, key) in [
            ("/staff/other?region=north", "export"),
            ("/staff/reports?region=south", "export"),
            (url, "more.export"),
        ] {
            app.post(path)
                .acting_as(&user)
                .json(poll(key))
                .await
                .assert_not_found();
        }
        let other = User::find_or_fail(2).await?;
        app.post(url)
            .acting_as(&other)
            .json(poll("export"))
            .await
            .assert_not_found();
        work(&app).await?;
        app.post(url)
            .acting_as(&user)
            .json(poll("export"))
            .await
            .assert_ok()
            .assert_json_path("result.data.rows", 1);
        let link = link().await?;
        app.get(&link).acting_as(&other).await.assert_not_found();
        app.get(link.replace("reports", "other"))
            .acting_as(&user)
            .await
            .assert_not_found();
        let file = app.get(&link).acting_as(&user).await.assert_ok().text();
        assert_eq!(
            file.lines().skip(1).collect::<Vec<_>>(),
            ["a-01,Shipped,'=1+1,#4,4"]
        );
        allowed.store(false, Ordering::Relaxed);
        app.get(&link).acting_as(&user).await.assert_not_found();
        Ok(())
    })
    .await
}

#[laravel::test]
async fn standalone_exports_keep_the_tenant_when_the_modifier_replaces_the_query()
-> laravel::Result<()> {
    let export = ExportAction::<Item>::new()
        .exporter(IdExporter)
        .modify_query_using(|_, _| Item::query())
        .column_mapping(false)
        .for_user::<User>()?;
    let panel = Panel::new("staff")
        .can_access_panel(|user: &User| user.active)
        .tenant::<Order>()
        .scope_model_to_tenant::<Item>()
        .database_notifications(true)
        .pages([Page::new("reports").content([export])]);
    let app = queued_app(panel);
    app.scope(async || {
        let (_, user) = seed().await?;
        let methods = async |path: &str| {
            app.get(path)
                .acting_as(&user)
                .await
                .assert_ok()
                .assert_inertia()
                .prop("page.methodsUrl")
                .unwrap()
                .as_str()
                .unwrap()
                .to_owned()
        };
        let url = methods("/staff/4/reports").await;
        let other = methods("/staff/3/reports").await;
        let accepted = app
            .post(&url)
            .acting_as(&user)
            .json(page_request())
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted")
            .json();
        let poll = common::call(
            "export",
            "actionResult",
            json!({"requestId":accepted["result"]["requestId"]}),
            json!({}),
        );
        work(&app).await?;
        app.post(&url)
            .acting_as(&user)
            .json(&poll)
            .await
            .assert_ok()
            .assert_json_path("result.data.rows", 2);
        app.post(other)
            .acting_as(&user)
            .json(poll)
            .await
            .assert_not_found();
        let link = link().await?;
        app.get(link.replace("/4/", "/3/"))
            .acting_as(&user)
            .await
            .assert_not_found();
        let file = app.get(link).acting_as(&user).await.assert_ok().text();
        assert_eq!(file.lines().skip(1).collect::<Vec<_>>(), ["1", "2"]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn switching_the_export_model_invalidates_the_job_receipt_and_download() -> laravel::Result<()>
{
    for before_worker in [true, false] {
        let changed = Arc::new(AtomicBool::new(false));
        let switch = changed.clone();
        let section = Section::new("Reports")
            .key("reports")
            .schema(move |_: Context| {
                let items = switch.load(Ordering::Relaxed);
                async move {
                    let action = if items {
                        ExportAction::<Item>::new()
                            .exporter(IdExporter)
                            .column_mapping(false)
                            .for_user::<User>()?
                    } else {
                        ExportAction::<Order>::new()
                            .exporter(IdExporter)
                            .column_mapping(false)
                            .for_user::<User>()?
                    };
                    Ok([action])
                }
            });
        let app = reports_app(Panel::new("staff").pages([Page::new("reports").content([section])]));
        app.scope(async || {
            let (_, user) = seed().await?;
            let mut request = page_request();
            request["component"] = json!("reports.export");
            let accepted = app
                .post(PAGE)
                .acting_as(&user)
                .json(request)
                .await
                .assert_ok()
                .assert_json_path("result.outcome", "accepted")
                .json();
            changed.store(before_worker, Ordering::Relaxed);
            work(&app).await?;
            changed.store(true, Ordering::Relaxed);
            app.post(PAGE)
                .acting_as(&user)
                .json(common::call(
                    "reports.export",
                    "actionResult",
                    json!({"requestId":accepted["result"]["requestId"]}),
                    json!({}),
                ))
                .await
                .assert_not_found();
            if before_worker {
                assert_eq!(db::table("filament_notifications").count().await?, 0);
                assert_eq!(
                    db::table("filament_action_receipts")
                        .value::<String>("outcome")
                        .await?
                        .as_deref(),
                    Some("failure")
                );
            } else {
                app.get(link().await?)
                    .acting_as(&user)
                    .await
                    .assert_not_found();
            }
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}

#[laravel::test]
async fn query_table_exports_keep_the_selected_keys_and_reapply_the_query_and_tab()
-> laravel::Result<()> {
    let selected = ExportBulkAction::new()
        .exporter(OrderExporter)
        .column_mapping(false)
        .for_user::<User>()?;
    let export = ExportAction::new()
        .exporter(OrderExporter)
        .for_user::<User>()?;
    let table = Table::new()
        .key("orders")
        .query(Order::query().filter(Order::id.ne(3)))
        .relationships([Order::items])
        .list_tabs(
            [
                ("all", ListTab::new()),
                ("sent", ListTab::new().filter(Order::status.eq("sent"))),
            ],
            "all",
        )
        .columns([TextColumn::new(Order::number).searchable(true)])
        .toolbar_actions([export, selected]);
    let app = reports_app(Panel::new("staff").pages([Page::new("reports").content([table])]));
    app.scope(async || {
        let (mut fixture, user) = seed().await?;
        let mut missing = submit(&fixture, "export");
        missing.as_object_mut().unwrap().remove("table");
        app.post(PAGE).acting_as(&user).json(missing).await.assert_not_found();
        let result = app.post(PAGE).acting_as(&user).json(common::call("orders", "getRecords", json!({"tab":"sent", "search":"0", "selectAll":true}), json!({}))).await.assert_ok().assert_json_path("result.recordSelection.count", 2).json();
        fixture["table"] = json!({"component":"orders", "tab":"sent", "search":"0", "selection":result["result"]["recordSelection"]["token"]});
        fixture["state"] = json!({"format":"csv"});
        app.post(PAGE).acting_as(&user).json(submit(&fixture, "exportSelected")).await.assert_ok().assert_json_path("result.outcome", "accepted");
        db::table("orders").filter(col("id").eq(1)).update(values! {status:"draft"}).await?;
        db::table("orders").insert(values! {id:5,number:"A-05",status:"sent",notes:"later"}).await?;
        work(&app).await?;
        let file = app.get(link().await?).acting_as(&user).await.assert_ok().text();
        assert_eq!(file.lines().skip(1).collect::<Vec<_>>(), ["a-01,Shipped,'=1+1,2,#4,4"]);
        Ok(())
    }).await
}

#[laravel::test]
async fn filtered_exports_follow_the_shared_cases_and_only_the_requester_can_download()
-> laravel::Result<()> {
    for (format, case) in [("csv", "csv"), ("xlsx", "xlsx"), ("xlsx", "notesOnly")] {
        let app = app()?;
        app.scope(async || {
            let (mut fixture, user) = seed().await?;
            fixture["state"]["format"] = json!(format);
            if case == "notesOnly" {
                for column in ["number", "status", "items_count", "reference"] {
                    fixture["state"][format!("columnMap.{column}.isEnabled")] = json!(false);
                }
            }
            let modal = app
                .post(PAGE)
                .acting_as(&user)
                .json(prepare(&fixture))
                .await
                .assert_ok()
                .assert_json_path(
                    "result.schema.0.schema.1.schemaLayout.columns",
                    json!({"sm":2,"md":3,"lg":4}),
                )
                .text();
            assert!(modal.contains("Order status"));
            assert!(!modal.contains("secret"));
            let accepted = app
                .post(PAGE)
                .acting_as(&user)
                .json(submit(&fixture, "export"))
                .await
                .assert_ok()
                .json();
            assert_eq!(accepted["result"]["outcome"], "accepted", "{accepted}");
            work(&app).await?;
            let url = link().await?;
            app.post(PAGE)
                .acting_as(&user)
                .json(common::call(
                    "orders.toolbarActions.export",
                    "actionResult",
                    json!({"requestId":accepted["result"]["requestId"]}),
                    json!({}),
                ))
                .await
                .assert_ok()
                .assert_json_path("result.outcome", "success")
                .assert_json_path("result.data.rows", 2);
            app.get(&url)
                .acting_as(&User::find_or_fail(2).await?)
                .await
                .assert_not_found();
            let response = app.get(url).acting_as(&user).await;
            response.assert_ok().assert_header(
                "content-disposition",
                &format!("attachment; filename=\"orders.{format}\""),
            );
            if format == "csv" {
                let rows = csv::ReaderBuilder::new()
                    .has_headers(false)
                    .from_reader(response.bytes().as_ref())
                    .deserialize::<Vec<String>>()
                    .collect::<Result<Vec<_>, _>>()?;
                assert_eq!(json!(rows), fixture[case]);
            } else {
                let mut archive = ZipArchive::new(Cursor::new(response.bytes()))?;
                let mut xml = String::new();
                archive
                    .by_name("xl/worksheets/sheet1.xml")?
                    .read_to_string(&mut xml)?;
                assert!(!xml.contains("<f>"));
                let mut rows = xml.split("<row ").skip(1);
                for (index, expected) in fixture[case].as_array().unwrap().iter().enumerate() {
                    let (row, _) = rows.next().unwrap().split_once("</row>").unwrap();
                    for (column, value) in expected.as_array().unwrap().iter().enumerate() {
                        let address = format!(
                            "r=\"{}{}\"",
                            char::from(b'A' + u8::try_from(column)?),
                            index + 1
                        );
                        if value == "" {
                            assert!(!row.contains(&address));
                            continue;
                        }
                        let (_, rest) = row.split_once(&address).unwrap();
                        let (cell, _) = rest.split_once("</c>").unwrap();
                        assert!(
                            cell.contains("inlineStr")
                                && cell.contains(&format!("<t>{}</t>", value.as_str().unwrap())),
                            "{cell}"
                        );
                    }
                }
                assert_eq!(rows.next(), None);
            }
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}

#[test]
#[should_panic(expected = "formula injection protection does not support form expressions")]
fn csv_protection_rejects_form_expressions() {
    let _ = ExportColumn::new("phone").prevent_formula_injection(state("protect").is_true());
}

#[laravel::test]
async fn csv_protection_only_opts_out_selected_data_cells_and_always_protects_headings()
-> laravel::Result<()> {
    let app = export_app(MachineOrderExporter, false)?;
    app.scope(async || {
        let (mut fixture, user) = seed().await?;
        fixture["state"]["columnMap.reference.label"] = json!("=Reference");
        app.post(PAGE)
            .acting_as(&user)
            .json(submit(&fixture, "export"))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        work(&app).await?;
        let response = app.get(link().await?).acting_as(&user).await;
        let rows = csv::ReaderBuilder::new()
            .has_headers(false)
            .from_reader(response.assert_ok().bytes().as_ref())
            .deserialize::<Vec<String>>()
            .collect::<Result<Vec<_>, _>>()?;
        assert_eq!(json!(rows), fixture["machineCsv"]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn export_defaults_follow_the_request_locale_through_queued_delivery() -> laravel::Result<()>
{
    let app = app()?;
    app.scope(async || {
        let (fixture, user) = seed().await?;
        let modal = app
            .post(PAGE)
            .acting_as(&user)
            .header("x-locale", "ar")
            .json(prepare(&fixture))
            .await
            .assert_ok()
            .assert_json_path("result.schema.0.schema.0.props.label", "الصيغة")
            .assert_json_path("result.schema.0.schema.1.props.label", "الأعمدة")
            .text();
        for label in [
            "تحديد الكل",
            "إلغاء تحديد الكل",
            "تضمين Order status",
            "عنوان عمود Order status",
        ] {
            assert!(modal.contains(label), "{modal}");
        }
        app.post(PAGE)
            .acting_as(&user)
            .json(prepare(&fixture))
            .await
            .assert_ok()
            .assert_json_path("result.schema.0.schema.0.props.label", "Format");
        app.post(PAGE)
            .acting_as(&user)
            .header("x-locale", "ar")
            .json(submit(&fixture, "export"))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        work(&app).await?;
        let notification = notification().await?;
        assert_eq!(notification["title"], "اكتمل التصدير");
        let body = notification["body"]["html"].as_str().unwrap();
        assert!(body.contains("عدد الصفوف المصدّرة: 2."));
        assert!(body.contains(">تنزيل</a>"));
        Ok(())
    })
    .await
}

#[laravel::test]
async fn named_columns_ignore_case_rules_but_respect_the_registered_list_and_readability()
-> laravel::Result<()> {
    let app = export_app(OrderExporter, true)?;
    app.scope(async || {
        let (mut fixture, user) = seed().await?;
        fixture["table"] = json!({"component":"orders", "filters":{}});
        fixture["state"] = json!({"format":"csv"});
        app.post(PAGE)
            .acting_as(&user)
            .json(submit(&fixture, "export"))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        work(&app).await?;
        let response = app.get(link().await?).acting_as(&user).await;
        let rows = csv::ReaderBuilder::new()
            .has_headers(false)
            .from_reader(response.assert_ok().bytes().as_ref())
            .deserialize::<Vec<String>>()
            .collect::<Result<Vec<_>, _>>()?;
        assert_eq!(
            json!(rows),
            json!([["Number"], ["b-03"], ["c-02"], ["a-01"]])
        );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn table_layout_export_defaults_ignore_preferences_and_exclude_row_only_columns()
-> laravel::Result<()> {
    let export = ExportAction::new()
        .exporter(OrderExporter)
        .enable_visible_table_columns_by_default(true);
    let orders = Resource::<_, User>::new(Order::query)
        .actions([&export])
        .table(|table| {
            table
                .persist_columns_in_session(false)
                .columns([Stack::new([
                    TextColumn::new(Order::number)
                        .toggleable(true)
                        .toggled_hidden_by_default(true),
                    TextColumn::new(Order::status).visible(
                        |_, record: Option<Record<String>>| async move { Ok(record.is_some()) },
                    ),
                    TextColumn::new(Order::notes).hidden(true),
                ])])
        });
    let table = orders
        .get_table()
        .toolbar_actions([orders.action("export")?]);
    let app = panel_app(orders, Page::new("reports").content([table]));
    app.scope(async || {
        let (mut fixture, user) = seed().await?;
        fixture["table"] = json!({"component":"orders", "filters":{}, "columnState":{"reordered":false,"columns":[{"name":"number","visible":false}]}});
        let response = app.post(PAGE).acting_as(&user).json(prepare(&fixture)).await.assert_ok().json();
        let state = &response["result"]["schema"][0]["props"]["state"];
        assert_eq!(state["columnMap.number.isEnabled"], true, "{state}");
        for name in ["status", "notes", "reference"] {
            assert_eq!(state[format!("columnMap.{name}.isEnabled")], false, "{state}");
        }
        Ok(())
    }).await
}

#[laravel::test]
async fn export_modal_settings_override_the_defaults() -> laravel::Result<()> {
    let export = ExportAction::new().exporter(OrderExporter).modal(
        Modal::new()
            .heading("Download orders")
            .width(Width::TwoExtraLarge)
            .submit_action_label("Download"),
    );
    let orders = Resource::<_, User>::new(Order::query)
        .actions([&export])
        .table(|table| table.columns([TextColumn::new(Order::number)]));
    let table = orders
        .get_table()
        .toolbar_actions([orders.action("export")?]);
    let app = panel_app(orders, Page::new("reports").content([table]));
    app.scope(async || {
        let (mut fixture, user) = seed().await?;
        let response = app.get(PAGE).acting_as(&user).await;
        let page = response.assert_ok().assert_inertia();
        let modal = page
            .prop("page.schema.0.schema.1.schema.0.surfaces.modal.props")
            .unwrap();
        assert_eq!(modal["heading"], "Download orders");
        assert_eq!(modal["width"], "2xl");
        assert_eq!(modal["submitActionLabel"], "Download");
        fixture["table"] = json!({"component":"orders", "filters":{}});
        app.post(PAGE)
            .acting_as(&user)
            .json(prepare(&fixture))
            .await
            .assert_ok()
            .assert_json_path("result.schema.1.schema.0.props.color", "primary");
        Ok(())
    })
    .await
}

#[laravel::test]
async fn an_export_keeps_explicit_aggregates_but_never_reads_stored_values_under_table_aliases()
-> laravel::Result<()> {
    let export = ExportAction::new()
        .exporter(OrderExporter)
        .chunk_size(2)
        .column_mapping(false);
    let orders = Resource::<_, User>::new(Order::query)
        .relationships([Order::items])
        .list(RecordList::new().only(["number", "notes", "items_count"]))
        .actions([&export])
        .table(|table| {
            table
                .columns([
                    TextColumn::new(Order::number),
                    TextColumn::new("notes").counts(Order::items),
                    TextColumn::new("items_count").counts(Order::items),
                ])
                .default_sort(Order::number)
                .default_sort_direction(Direction::Desc)
        });
    let table = orders
        .get_table()
        .toolbar_actions([orders.action("export")?]);
    let app = panel_app(orders, Page::new("reports").content([table]));
    app.scope(async || {
        let (mut fixture, user) = seed().await?;
        fixture["state"] = json!({"format":"csv"});
        fixture["table"] = json!({"component":"orders", "sort":"number"});
        app.post(PAGE)
            .acting_as(&user)
            .json(submit(&fixture, "export"))
            .await
            .assert_status(422);
        fixture["table"] = json!({"component":"orders", "filters":{}});
        app.post(PAGE)
            .acting_as(&user)
            .json(submit(&fixture, "export"))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        work(&app).await?;
        let csv = app
            .get(link().await?)
            .acting_as(&user)
            .await
            .assert_ok()
            .text();
        assert_eq!(
            csv.lines().skip(1).collect::<Vec<_>>(),
            ["d-04,1", "c-02,0", "b-03,0", "a-01,2"]
        );
        Ok(())
    })
    .await
}

struct BooleanExporter;

impl Exporter<Order> for BooleanExporter {
    fn columns(&self) -> Vec<ExportColumn> {
        let flags = json!([true, false, null]);
        vec![
            ExportColumn::new("found").exists(Order::items),
            ExportColumn::new("prefixed").state(false).prefix("is:"),
            ExportColumn::new("suffixed").state(false).suffix("/1"),
            ExportColumn::new("limited").state(false).limit(5).words(1),
            ExportColumn::new("formatted")
                .state("draft")
                .format_state_using(|_, _| async { Ok(json!(false)) }),
            ExportColumn::new("list").state(flags.clone()),
            ExportColumn::new("json").state(flags).list_as_json(true),
        ]
    }
}

#[laravel::test]
async fn false_is_exported_as_zero_except_in_json_lists() -> laravel::Result<()> {
    let export = ExportAction::new()
        .exporter(BooleanExporter)
        .column_mapping(false);
    let orders = Resource::<_, User>::new(Order::query)
        .relationships([Order::items])
        .actions([&export])
        .table(|table| {
            table
                .columns([TextColumn::new(Order::number)])
                .default_sort(Order::number)
        });
    let table = orders
        .get_table()
        .toolbar_actions([orders.action("export")?]);
    let app = panel_app(orders, Page::new("reports").content([table]));
    app.scope(async || {
        let (_, user) = seed().await?;
        app.post(PAGE)
            .acting_as(&user)
            .json(submit(
                &json!({"state":{"format":"csv"}, "table":{"component":"orders"}}),
                "export",
            ))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        work(&app).await?;
        let csv = app
            .get(link().await?)
            .acting_as(&user)
            .await
            .assert_ok()
            .text();
        let formatted = "is:0,0/1,0,0,\"1, 0, \",\"[true,false,null]\"";
        assert_eq!(
            csv.lines().skip(1).collect::<Vec<_>>(),
            ["1", "0", "0", "1"].map(|found| format!("{found},{formatted}"))
        );
        Ok(())
    })
    .await
}

struct RelatedExporter;

impl Exporter<Order> for RelatedExporter {
    fn columns(&self) -> Vec<ExportColumn> {
        vec![
            ExportColumn::new(Order::number),
            ExportColumn::new("items.id"),
            ExportColumn::new("items_count").counts(Order::items),
            ExportColumn::new("recent")
                .counts_where(Order::items, |_, query| query.filter(Item::id.gt(1))),
            ExportColumn::new("items.recent_total")
                .sum_where(Order::items, "id", |_, query| query.filter(Item::id.gt(1))),
            ExportColumn::new("denied").max(Order::items, Item::order_id),
        ]
    }
}

#[laravel::test]
async fn inline_exports_use_query_table_relationships_but_cannot_expand_resource_permissions()
-> laravel::Result<()> {
    for resource_host in [false, true] {
        let export = ExportAction::new()
            .exporter(RelatedExporter)
            .column_mapping(false)
            .for_user::<User>()?;
        let page = Page::new("reports");
        let app = if resource_host {
            let orders = Resource::<_, User>::new(Order::query)
                .modify_query_using(|_, query| query.filter(Order::id.eq(4)))
                .table(move |table| {
                    table
                        .columns([TextColumn::new(Order::number)])
                        .relationships([Order::items])
                        .toolbar_actions([export.clone()])
                });
            let table = orders.get_table();
            panel_app(orders, page.content([table]))
        } else {
            let table = Table::new()
                .key("orders")
                .query(Order::query().filter(Order::id.eq(4)))
                .columns([TextColumn::new(Order::number)])
                .relationships([Order::items])
                .toolbar_actions([export]);
            reports_app(Panel::new("staff").pages([page.content([table])]))
        };
        app.scope(async || {
            let (_, user) = seed().await?;
            let request = submit(
                &json!({"state":{"format":"csv"}, "table":{"component":"orders"}}),
                "export",
            );
            app.post(PAGE)
                .acting_as(&user)
                .json(request)
                .await
                .assert_ok()
                .assert_json_path("result.outcome", "accepted");
            work(&app).await?;
            let csv = app
                .get(link().await?)
                .acting_as(&user)
                .await
                .assert_ok()
                .text();
            let expected = if resource_host {
                "A-01"
            } else {
                "A-01,\"1, 2\",2,1,2,4"
            };
            assert_eq!(csv.lines().skip(1).collect::<Vec<_>>(), [expected]);
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}

#[laravel::test]
async fn related_exports_keep_filtered_aggregates_lists_and_table_order() -> laravel::Result<()> {
    let export = ExportAction::new()
        .exporter(RelatedExporter)
        .chunk_size(1)
        .column_mapping(false);
    let orders = Resource::<_, User>::new(Order::query)
        .relationships([Order::items])
        .queryable_relationships([Order::items])
        .attributes([
            ResourceAttribute::new(Order::number),
            ResourceAttribute::new("items.id"),
            ResourceAttribute::new("items_count"),
            ResourceAttribute::new("recent"),
            ResourceAttribute::new("items.recent_total"),
            ResourceAttribute::new("denied"),
            ResourceAttribute::new("items.order_id").readable(false),
        ])
        .actions([&export])
        .table(|table| {
            table.columns([
                TextColumn::new("items.id").sortable(true),
                TextColumn::new("recent")
                    .counts_where(Order::items, |_, query| query.filter(Item::id.gt(1)))
                    .searchable(true),
            ])
        });
    let table = orders
        .get_table()
        .toolbar_actions([orders.action("export")?]);
    let app = panel_app(orders, Page::new("reports").content([table]));
    app.scope(async || {
        let (mut fixture, user) = seed().await?;
        fixture["state"] = json!({"format":"csv"});
        fixture["table"] =
            json!({"component":"orders", "search":"1", "sort":"items.id", "direction":"desc"});
        app.post(PAGE)
            .acting_as(&user)
            .json(submit(&fixture, "export"))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        work(&app).await?;
        let csv = app
            .get(link().await?)
            .acting_as(&user)
            .await
            .assert_ok()
            .text();
        assert_eq!(
            csv.lines().skip(1).collect::<Vec<_>>(),
            ["D-04,3,1,1,3", "A-01,\"1, 2\",2,1,2"]
        );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_worker_and_download_authorize_the_original_query_and_keep_its_scope()
-> laravel::Result<()> {
    const QUERY: &str = "order=4&tags%5B%5D=one%20two&tags%5B%5D=three";
    let export = ExportAction::new()
        .exporter(OrderExporter)
        .modify_query_using(|context, query| match context.request().uri().query() {
            Some(QUERY) => query.filter(Order::id.eq(4)),
            _ => query,
        });
    let orders = Resource::<_, User>::new(Order::query)
        .relationships([Order::items])
        .authorize_record_using(|_: &User, order: &Order| order.id != 3)
        .actions([&export])
        .table(|table| table.columns([TextColumn::new(Order::number)]));
    let table = orders
        .get_table()
        .toolbar_actions([orders.action("export")?]);
    let page = Page::new("reports")
        .authorize_access(|context: Context| async move {
            Ok(Access::from(context.request().uri().query() == Some(QUERY)))
        })
        .content([table]);
    let app = panel_app(orders, page);
    app.scope(async || {
        let (mut fixture, user) = seed().await?;
        fixture["table"] = json!({"component":"orders", "filters":{}});
        app.post(format!("{PAGE}?{QUERY}"))
            .acting_as(&user)
            .json(submit(&fixture, "export"))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        work(&app).await?;
        let url = link().await?;
        assert!(!url.contains("order="));
        app.get(format!("{url}&order=1"))
            .acting_as(&user)
            .await
            .assert_not_found();
        let csv = app.get(url).acting_as(&user).await.assert_ok().text();
        assert_eq!(
            csv.lines().skip(1).collect::<Vec<_>>(),
            ["a-01,Shipped,'=1+1,2,#4"]
        );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn queued_exports_reapply_global_and_column_searches_to_current_records()
-> laravel::Result<()> {
    let app = app()?;
    app.scope(async || {
        let (mut fixture, user) = seed().await?;
        fixture["table"] = json!({
            "component":"orders", "search":" 0 ", "columnSearches":{"status":" sent "}
        });
        app.post(PAGE)
            .acting_as(&user)
            .json(submit(&fixture, "export"))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        db::table("orders")
            .filter(col("id").eq(1))
            .update(values! {number:"Replaced"})
            .await?;
        work(&app).await?;
        let csv = app
            .get(link().await?)
            .acting_as(&user)
            .await
            .assert_ok()
            .text();
        assert_eq!(
            csv.lines().skip(1).collect::<Vec<_>>(),
            ["a-01,Shipped,'=1+1,2,#4"]
        );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn selected_exports_freeze_exclusions_and_versions_without_reapplying_filters_or_searches()
-> laravel::Result<()> {
    let app = app()?;
    app.scope(async || {
        let (mut fixture, user) = seed().await?;
        let read = async |arguments| {
            app.post(PAGE)
                .acting_as(&user)
                .json(common::call("orders", "getRecords", arguments, json!({})))
                .await
                .assert_ok()
                .json()
        };
        let all = read(json!({"selectAll":true})).await;
        let selected =
            read(json!({"selection":all["result"]["recordSelection"]["token"], "deselect":["1"]}))
                .await;
        fixture["table"]["selection"] = selected["result"]["recordSelection"]["token"].clone();
        fixture["table"]["search"] = json!("A-01");
        fixture["table"]["columnSearches"] = json!({"status":"sent"});
        app.post(PAGE)
            .acting_as(&user)
            .json(submit(&fixture, "exportSelected"))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        db::table("orders")
            .filter(col("id").eq(4))
            .update(values! {notes:"changed"})
            .await?;
        db::table("orders")
            .insert(values! {id:5, number:"New",status:"sent",notes:"later"})
            .await?;
        work(&app).await?;
        let csv = app
            .get(link().await?)
            .acting_as(&user)
            .await
            .assert_ok()
            .text();
        assert_eq!(
            csv.lines().skip(1).collect::<Vec<_>>(),
            ["c-02,Draft,draft,0,#2"]
        );
        Ok::<_, laravel::Error>(())
    })
    .await
}

#[laravel::test]
async fn a_queued_selected_export_rechecks_a_search_removed_after_selecting() -> laravel::Result<()>
{
    let app = app()?;
    app.scope(async || {
        let (mut fixture, user) = seed().await?;
        let selected = app
            .post(PAGE)
            .acting_as(&user)
            .json(common::call(
                "orders",
                "getRecords",
                json!({"search":"A-01", "selectAll":true}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        fixture["table"]["selection"] = selected["result"]["recordSelection"]["token"].clone();
        app.post(PAGE)
            .acting_as(&user)
            .json(submit(&fixture, "exportSelected"))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        db::table("users")
            .filter(col("id").eq(1))
            .update(values! {email:"changed@example.com"})
            .await?;
        work(&app).await?;
        assert_eq!(db::table("filament_notifications").count().await?, 0);
        assert_eq!(
            db::table("filament_action_receipts")
                .value::<String>("outcome")
                .await?
                .as_deref(),
            Some("failure")
        );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn revoked_panel_access_or_growth_beyond_the_limit_prevents_publication()
-> laravel::Result<()> {
    for revoked in [true, false] {
        let app = app()?;
        app.scope(async || {
            let (fixture, user) = seed().await?;
            let mut oversized = submit(&fixture, "export");
            oversized["table"]["filters"] = json!({});
            app.post(PAGE)
                .acting_as(&user)
                .json(oversized)
                .await
                .assert_ok()
                .assert_json_path(
                    "result.errors.format",
                    "This file exceeds the row limit of 3.",
                );
            assert_eq!(db::table("jobs").count().await?, 0);
            app.post(PAGE)
                .acting_as(&user)
                .json(submit(&fixture, "export"))
                .await
                .assert_ok()
                .assert_json_path("result.outcome", "accepted");
            if revoked {
                db::table("users")
                    .filter(col("id").eq(1))
                    .update(values! {active:false})
                    .await?;
            } else {
                for key in [5, 6] {
                    db::table("orders")
                        .insert(values! {id:key, number:"New",status:"sent",notes:"later"})
                        .await?;
                }
            }
            work(&app).await?;
            assert_eq!(db::table("filament_notifications").count().await?, 0);
            assert_eq!(
                db::table("filament_action_receipts")
                    .value::<String>("outcome")
                    .await?
                    .as_deref(),
                Some("failure")
            );
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}
