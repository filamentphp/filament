//! CSV imports through the upload endpoint, mounted action and database worker.
#![cfg(feature = "database")]
use crate::common;
#[path = "imports/relationships.rs"]
mod relationships;
#[path = "imports/tenancy.rs"]
mod tenancy;

use std::future::ready;

use filament::actions::imports::{
    ImportColumn, ImportRecord, ImportRow, Importer, RowImportFailed,
};
use filament::actions::{ActionReceipts, ImportAction};
use filament::forms::SelectOption;
use filament::notifications::Notification;
use filament::resources::Resource;
use filament::{Attribute, Attributes, Context, Page, Panel};
use laravel::auth::{self, Access};
use laravel::db::{self, values};
use laravel::hash::PasswordHash;
use laravel::http::client::Attachment;
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{Users, model};
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel::validation::Rule;
use laravel::{Application, lang, storage};
use serde_json::Value;

const PAGE: &str = "/staff/products";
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
struct Product {
    id: i64,
    #[column("code")]
    sku: String,
    stock: i64,
    secret: String,
    description: Option<String>,
}
#[derive(Clone, Copy, serde::Deserialize, serde::Serialize, laravel::Enum)]
enum ProductAttribute {
    Stock,
}
impl Attributes for ProductAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new(Product::stock)
            .rules([Rule::min_value(0)])
            .authorize_update(|context: Context| async move {
                Ok(Access::from(
                    context
                        .subject::<Product>()?
                        .is_none_or(|product| product.sku != "protected"),
                ))
            })
    }
}
struct ProductImporter;
impl Importer<Product> for ProductImporter {
    type User = User;
    fn columns(&self) -> Vec<ImportColumn> {
        vec![
            ImportColumn::new(Product::sku)
                .guesses(["item_code"])
                .required_mapping(true)
                .rules([Rule::required()])
                .example("=A"),
            ImportColumn::from_attribute(ProductAttribute::Stock)
                .guesses(["units"])
                .required_mapping_for_new_records_only(true),
            ImportColumn::new("secret")
                .sensitive(true)
                .guesses(["Private note"]),
            ImportColumn::new(Product::description).r#enum(vec![
                SelectOption::new("available", "Available"),
                SelectOption::new("unavailable", "Unavailable").disabled(true),
            ]),
            ImportColumn::new(Product::id).integer(true),
        ]
    }
    fn authorize_create(&self, user: &User) -> impl Future<Output = laravel::Result<Access>> {
        ready(Ok(Access::from(user.email != "restricted@example.com")))
    }
    fn authorize_view(
        &self,
        _: &User,
        record: &Product,
    ) -> impl Future<Output = laravel::Result<Access>> {
        ready(Ok(Access::from(record.sku != "invisible")))
    }
    fn authorize_edit(
        &self,
        _: &User,
        record: &Product,
    ) -> impl Future<Output = laravel::Result<Access>> {
        ready(Ok(Access::from(record.sku != "readonly")))
    }
    async fn resolve_record(
        &self,
        row: &ImportRow<Product>,
    ) -> laravel::Result<ImportRecord<Product>> {
        assert_eq!(row.options()["source"], "warehouse");
        if row.original_data().contains_key("error") {
            assert!(row.original_data()["error"].is_string());
            assert_eq!(row.original_data()["Item Code"], row.data["sku"]);
            assert!(!row.data.contains_key("error"));
        }
        if row.data["sku"] == "D" {
            return Ok(ImportRecord::Skip);
        }
        let sku = row.data["sku"].as_str().unwrap_or_default();
        Ok(row
            .query()
            .filter(Product::sku.eq(sku))
            .first()
            .await?
            .map_or(ImportRecord::Create, ImportRecord::Update))
    }
    async fn after_save(&self, row: &mut ImportRow<Product>) -> laravel::Result<()> {
        let record = row.record().unwrap();
        db::table("saved")
            .insert(values! {code:record.sku.clone()})
            .await?;
        if record.sku == "E" {
            return Err(RowImportFailed::new("=deliberate private5").into());
        }
        Ok(())
    }
    fn modify_completed_notification(
        &self,
        notification: Notification,
        rows: usize,
        failed: usize,
        skipped: usize,
    ) -> Notification {
        notification.title(format!("{rows}/{failed}/{skipped}"))
    }
}

#[middleware]
async fn locale(request: Request, next: Next) -> laravel::Result<Response> {
    if let Some(locale) = request.header("x-locale") {
        lang::set_locale(locale);
    }
    Ok(next.run(request).await)
}

fn app(registered: bool) -> laravel::Result<Application> {
    let import = ImportAction::new()
        .importer(ProductImporter)
        .chunk_size(2)
        .max_rows(|_: Context| async { Ok(Some(10)) })
        .options([("source", "warehouse")]);
    let mut panel = Panel::new("staff")
        .can_access_panel(|user: &User| user.active)
        .middleware(locale)
        .database_notifications(true);
    let page = if registered {
        let products = Resource::new(Product::query)
            .actions([&import])
            .pages([(
                "warehouse",
                Page::route("/warehouse").content([import.clone().key("restock")]),
            )])
            .authorize_edit_using(|_: &User, record: &Product| record.sku != "locked");
        let action = products.action("import")?;
        panel = panel.resources([products]);
        Page::new("products").content([action])
    } else {
        Page::new("products").content([import])
    };
    let panel = panel.pages([
        page,
        Page::new("other").content([ImportAction::new()
            .importer(ProductImporter)
            .file_rules(|_: Context| async { Ok(vec![Rule::max_kilobytes(1)]) })]),
    ]);
    Ok(common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| config.queue.default = "database".into())
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create())
}
async fn seed() -> laravel::Result<(Value, User)> {
    storage::fake("local")?;
    let connection = db::default_connection()?;
    connection.transaction(ActionReceipts::migrate).await?;
    for statement in [
        "CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue TEXT, payload TEXT, attempts INTEGER, reserved_at TIMESTAMP, available_at TIMESTAMP, created_at TIMESTAMP)",
        "CREATE TABLE failed_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id TEXT UNIQUE, connection TEXT, queue TEXT, payload TEXT, error TEXT, failed_at TIMESTAMP)",
        "CREATE TABLE filament_notifications (id TEXT PRIMARY KEY, scope TEXT, kind TEXT, data TEXT, created_at TIMESTAMP, read_at TIMESTAMP)",
        "CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, active BOOLEAN, password TEXT, remember_token TEXT)",
        "INSERT INTO users VALUES (1, 'one@example.com', 1, null, null), (2, 'two@example.com', 1, null, null)",
        "CREATE TABLE products (id INTEGER PRIMARY KEY, code TEXT UNIQUE CHECK(code <> 'F'), stock INTEGER, secret TEXT, description TEXT, CHECK(secret <> 'private1' OR stock = 7))",
        "INSERT INTO products VALUES (1,'A',0,'existing','keep')",
        "CREATE TABLE saved (code TEXT)",
    ] {
        connection.query(statement).statement().await?;
    }
    Ok((
        serde_json::from_str(include_str!("../../../conformance/imports.json"))?,
        User::find_or_fail(1).await?,
    ))
}
async fn upload(app: &Application, user: &User, page: &str, csv: &str) -> Value {
    upload_for(app, user, page, "import", csv).await
}
async fn upload_for(app: &Application, user: &User, page: &str, action: &str, csv: &str) -> Value {
    let response = app
        .post(page)
        .acting_as(user)
        .header("x-filament-upload", "upload")
        .form([("component", action)])
        .attach(
            "file",
            Attachment::from_data(csv.as_bytes().to_vec(), "products.csv").mime("text/csv"),
        )
        .await;
    json!({"reference":response.assert_status(201).json()["reference"],"name":"products.csv"})
}
fn submit(file: Value, mapping: &Value) -> Value {
    let mut state = json!({});
    state["file"] = file;
    for (name, header) in mapping.as_object().unwrap() {
        state[format!("columnMap.{name}")] = header.clone();
    }
    json!({"component":"import","method":"applySurface","arguments":{"surface":"modal","key":"modal","request":common::call("form","submit",json!({}),state)}})
}
async fn work(app: &Application) -> laravel::Result<()> {
    assert_eq!(db::table("jobs").count().await?, 1);
    app.command("queue:work --stop-when-empty --max-jobs=1")
        .await
        .assert_successful();
    assert_eq!(
        db::table("failed_jobs").value::<String>("error").await?,
        None
    );
    Ok(())
}
async fn notification() -> laravel::Result<Value> {
    let data = db::table("filament_notifications")
        .value::<String>("data")
        .await?
        .unwrap();
    Ok(serde_json::from_str(&data)?)
}
fn link(notification: &Value) -> &str {
    notification["body"]["html"]
        .as_str()
        .unwrap()
        .split("href=\"")
        .nth(1)
        .unwrap()
        .split('"')
        .next()
        .unwrap()
}
#[laravel::test]
async fn imports_match_the_shared_cases_without_a_table_and_redelivery_does_not_write_again()
-> laravel::Result<()> {
    for registered in [false, true] {
        let app = app(registered)?;
        app.scope(async || check_import(&app).await).await?;
    }
    Ok(())
}

async fn prepare_import(app: &Application, user: &User, fixture: &Value) -> Value {
    let modal = app
        .post(PAGE)
        .acting_as(user)
        .json(common::call(
            "import",
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({}),
        ))
        .await
        .assert_ok()
        .text();
    assert!(modal.contains("\"uploadTarget\":\"import\""), "{modal}");
    assert!(
        modal.contains("available") && !modal.contains("unavailable"),
        "{modal}"
    );
    assert!(
        modal.contains("exampleCsv") && modal.contains("'=A") && modal.contains("withFileNames")
    );
    let file = upload(
        app,
        user,
        PAGE,
        &fixture["csv"]
            .as_str()
            .unwrap()
            .replace("private5", "  private5  "),
    )
    .await;
    let updated = app.post(PAGE).acting_as(user).json(json!({
        "component": "import",
        "method": "surface",
        "arguments": {
            "surface": "modal", "key": "modal",
            "request": {"component":"form", "method":"afterStateUpdated", "updated":["file"], "state":{"file":file}, "arguments":{}}
        }
    })).await.assert_ok().json();
    for (name, header) in fixture["mapping"].as_object().unwrap() {
        assert_eq!(
            updated["result"]["state"][format!("columnMap.{name}")],
            *header,
            "{updated}"
        );
    }
    file
}

async fn check_import(app: &Application) -> laravel::Result<()> {
    let (fixture, user) = seed().await?;
    let file = prepare_import(app, &user, &fixture).await;
    let result = app
        .post(PAGE)
        .acting_as(&user)
        .json(submit(file, &fixture["mapping"]))
        .await
        .assert_ok()
        .json();
    assert_eq!(result["result"]["outcome"], "accepted", "{result}");
    let payload = db::table("jobs").value::<String>("payload").await?.unwrap();
    assert!(!payload.contains("private1"));
    work(app).await?;
    app.post("/staff/other")
        .acting_as(&user)
        .json(common::call(
            "import",
            "actionResult",
            json!({"requestId":result["result"]["requestId"]}),
            json!({}),
        ))
        .await
        .assert_not_found();
    let outcome = app
        .post(PAGE)
        .acting_as(&user)
        .json(common::call(
            "import",
            "actionResult",
            json!({"requestId":result["result"]["requestId"]}),
            json!({}),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        outcome["result"]["outcome"], fixture["outcome"],
        "{outcome}"
    );
    assert_eq!(outcome["result"]["data"], fixture["counts"]);
    let notification = notification().await?;
    assert_eq!(notification["title"], "3/6/1");
    let link = link(&notification);
    app.get(link)
        .acting_as(&User::find_or_fail(2).await?)
        .await
        .assert_not_found();
    let response = app.get(link).acting_as(&user).await;
    let body = response.assert_ok().text();
    assert!(
        !body.contains("private") && !body.contains("Secret") && !body.contains("old"),
        "{body}"
    );
    assert!(
        body.contains("'=1+2") && body.contains("'=note") && body.contains("'=deliberate ***"),
        "{body}"
    );
    let mut csv = csv::Reader::from_reader(body.as_bytes());
    assert_eq!(
        csv.headers()?
            .iter()
            .filter(|name| *name == "error")
            .count(),
        1
    );
    let failed = csv
        .records()
        .map(|row| row.unwrap()[0].to_owned())
        .collect::<Vec<_>>();
    assert_eq!(json!(failed), fixture["failed"]);
    db::default_connection()?.query("INSERT INTO jobs(queue,payload,attempts,available_at,created_at) VALUES ('default',?,0,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)").bind(payload).statement().await?;
    work(app).await?;
    assert_eq!(db::table("saved").count().await?, 3);
    assert_eq!(db::table("filament_notifications").count().await?, 1);
    let mut stocks = json!({});
    for record in Product::query().get().await? {
        stocks[&record.sku] = json!(record.stock);
    }
    assert_eq!(stocks, fixture["stock"]);
    assert_eq!(
        Product::find_or_fail(1).await?.description.as_deref(),
        Some("keep")
    );
    assert_eq!(Product::find_or_fail(1).await?.secret, "private1");
    Ok(())
}

#[laravel::test]
async fn a_rollback_at_commit_removes_the_failed_rows_report() -> laravel::Result<()> {
    let app = app(false)?;
    app.scope(async || {
        let (fixture, user) = seed().await?;
        let connection = db::default_connection()?;
        // Fail only at the outer commit, after the file and notification have been written.
        for statement in [
            "PRAGMA foreign_keys = ON",
            "CREATE TABLE deliveries (recipient INTEGER REFERENCES users(id) DEFERRABLE INITIALLY DEFERRED)",
            "CREATE TRIGGER invalid_recipient AFTER INSERT ON filament_notifications BEGIN INSERT INTO deliveries VALUES (99); END",
        ] {
            connection.query(statement).statement().await?;
        }
        let file = upload(&app, &user, PAGE, fixture["csv"].as_str().unwrap()).await;
        app.post(PAGE)
            .acting_as(&user)
            .json(submit(file, &fixture["mapping"]))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        work(&app).await?;
        assert_eq!(db::table("filament_notifications").count().await?, 0);
        assert_eq!(Product::find_or_fail(1).await?.secret, "existing");
        assert!(storage::disk("local")?.all_files("filament-files").try_next().await?.is_none());
        Ok(())
    })
    .await
}

#[laravel::test]
async fn rejects_invalid_files_and_missing_required_columns_before_dispatch() -> laravel::Result<()>
{
    let app = app(false)?;
    app.scope(async || {
        let (fixture, user) = seed().await?;
        app.post("/staff/other")
            .acting_as(&user)
            .header("x-filament-upload", "upload")
            .header("accept", "application/json")
            .form([("component", "import")])
            .attach(
                "file",
                Attachment::from_data(vec![b'a'; 2048], "products.csv").mime("text/csv"),
            )
            .await
            .assert_status(422);
        for (csv, field) in fixture["invalid"]
            .as_array()
            .unwrap()
            .iter()
            .map(|value| (value.as_str().unwrap(), "file"))
            .chain([
                (
                    "Item Code,Units\nA,1\nB,2\nC,3\nD,4\nE,5\nF,6\nG,7\nH,8\nI,9\nJ,10\nK,11\n",
                    "file",
                ),
                ("Other\nA\n", "columnMap.sku"),
            ])
        {
            let file = upload(&app, &user, PAGE, csv).await;
            let response = app
                .post(PAGE)
                .acting_as(&user)
                .json(submit(file, &json!({"sku":"Item Code","stock":"Units"})))
                .await
                .assert_ok()
                .json();
            assert!(
                response["result"]["errors"][field].is_string(),
                "{csv}: {response}"
            );
        }
        assert_eq!(db::table("jobs").count().await?, 0);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn inline_imports_enforce_the_resource_pages_edit_policy_in_the_worker() -> laravel::Result<()>
{
    let app = app(true)?;
    app.scope(async || {
        let (_, user) = seed().await?;
        db::default_connection()?
            .query("INSERT INTO products VALUES (2,'locked',1,'','')")
            .statement()
            .await?;
        let page = "/staff/products/warehouse";
        let file = upload_for(
            &app,
            &user,
            page,
            "restock",
            "Item Code,Units\nlocked,4\nA,3\n",
        )
        .await;
        let mut request = submit(file, &json!({"sku":"Item Code","stock":"Units"}));
        request["component"] = json!("restock");
        app.post(page)
            .acting_as(&user)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        work(&app).await?;
        assert_eq!(Product::find_or_fail(2).await?.stock, 1);
        assert_eq!(Product::find_or_fail(1).await?.stock, 3);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn redacts_all_sensitive_aliases_even_when_remapped_and_rechecks_record_access()
-> laravel::Result<()> {
    let app = app(true)?;
    app.scope(async || {
        let (fixture, user) = seed().await?;
        let insert = "INSERT INTO products VALUES (2,'locked',1,'',''),(3,'protected',1,'','')";
        db::default_connection()?.query(insert).statement().await?;
        let contents = concat!(
            "\u{feff}Item Code;Units;Secret;Private-Note;Manual;الخطأ\n",
            "locked;4;s1;s2;s3;ليس لديك إذن باستيراد هذا الصف.\n",
            "protected;5;s4;s5;s6;ليس لديك إذن باستيراد هذا الصف.\n"
        );
        let file = upload(&app, &user, PAGE, contents).await;
        let mut mapping = fixture["mapping"].clone();
        mapping["secret"] = json!("Manual");
        app.post(PAGE)
            .acting_as(&user)
            .header("x-locale", "ar")
            .json(submit(file, &mapping))
            .await
            .assert_ok();
        work(&app).await?;
        let notification = notification().await?;
        assert_eq!(notification["title"], "0/2/0");
        let body = app
            .get(link(&notification))
            .acting_as(&user)
            .await
            .assert_ok()
            .text();
        assert!(
            body.matches("الخطأ").count() == 1
                && body.matches("ليس لديك إذن باستيراد هذا الصف.").count() == 2,
            "{body}"
        );
        for secret in [
            "Secret",
            "Private-Note",
            "Manual",
            "s1",
            "s2",
            "s3",
            "s4",
            "s5",
            "s6",
        ] {
            assert!(!body.contains(secret), "{body}");
        }
        assert_eq!(db::table("saved").count().await?, 0);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn allows_only_an_exact_primary_key_match_on_a_locked_update() -> laravel::Result<()> {
    let app = app(false)?;
    app.scope(async || {
        let (_, user) = seed().await?;
        db::default_connection()?
            .query("INSERT INTO products VALUES (9007199254740993,'exact',1,'','')")
            .statement()
            .await?;
        let csv = concat!(
            "ID,Code,Stock\n",
            "9007199254740993,exact,2\n",
            "9007199254740992,exact,3\n"
        );
        let file = upload(&app, &user, PAGE, csv).await;
        let mapping = json!({"id":"ID", "sku":"Code", "stock":"Stock"});
        app.post(PAGE)
            .acting_as(&user)
            .json(submit(file, &mapping))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        work(&app).await?;
        assert_eq!(notification().await?["title"], "1/1/0");
        assert_eq!(
            Product::find_or_fail(9_007_199_254_740_993_i64)
                .await?
                .stock,
            2
        );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn standalone_imports_apply_current_create_view_and_edit_policies() -> laravel::Result<()> {
    let app = app(false)?;
    app.scope(async || {
        let (_, user) = seed().await?;
        let connection = db::default_connection()?;
        connection
            .query("INSERT INTO products VALUES (2,'invisible',1,'',''),(3,'readonly',1,'','')")
            .statement()
            .await?;
        let file = upload(
            &app,
            &user,
            PAGE,
            "Code,Stock,Secret\ninvisible,4,x\nreadonly,5,y\nnew,6,z\nA,10,k\n",
        )
        .await;
        app.post(PAGE)
            .acting_as(&user)
            .json(submit(
                file,
                &json!({"sku":"Code","stock":"Stock","secret":"Secret"}),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        connection
            .query("UPDATE users SET email='restricted@example.com' WHERE id=1")
            .statement()
            .await?;
        work(&app).await?;
        assert_eq!(notification().await?["title"], "1/3/0");
        assert_eq!(Product::find_or_fail(1).await?.stock, 10);
        assert_eq!(db::table("saved").count().await?, 1);
        Ok(())
    })
    .await
}
