//! Panel notifications over HTTP, including shared method cases.
#![cfg(feature = "database")]

mod common;

use std::future::ready;
use std::time::Duration;

use filament::actions::Action;
use filament::notifications::Notification;
use filament::pages::tenancy::EditTenantProfile;
use filament::schemas::{CustomComponent, Text};
use filament::{Context, HasTenants, Page, Panel, Schema};
use laravel::axum::http::Method;
use laravel::config::broadcasting::Reverb;
use laravel::db::{self, values};
use laravel::hash::PasswordHash;
use laravel::model::model;
use laravel::str::{Uuid, uuid};
use laravel::testing::prelude::*;
use laravel::{auth, broadcast};
use serde_json::Value;

db::migrations!(fn migrations = "tests/fixtures/notifications");
db::migrations!(fn tenancy = "tests/fixtures/tenancy");

const DASHBOARD: &str = "/admin/dashboard";

#[derive(Clone, auth::Authenticatable)]
struct User {
    id: u64,
    password: Option<PasswordHash>,
    remember_token: Option<auth::RememberToken>,
}

fn user(id: u64) -> User {
    User {
        id,
        password: None,
        remember_token: None,
    }
}

#[derive(Clone, auth::Authenticatable)]
struct Customer {
    id: u64,
    password: Option<PasswordHash>,
    remember_token: Option<auth::RememberToken>,
}

fn panel(id: &str) -> Panel<User> {
    Panel::new(id)
        .login::<User>()
        .can_access_panel(true)
        .database_notifications(true)
}

fn call(method: &str, scope: &Value, id: &Value) -> Value {
    common::call(
        "filament:databaseNotifications",
        method,
        json!({"scope": scope, "id": id}),
        json!({}),
    )
}

fn fetch(scope: &Value, id: &Value) -> Value {
    common::call(
        "filament:broadcastNotifications",
        "getBroadcastNotification",
        json!({"scope": scope, "id": id}),
        json!({}),
    )
}

#[laravel::test]
#[expect(
    clippy::large_futures,
    reason = "nested transactions run once in a test"
)]
async fn only_committed_deliveries_signal_the_recipient_in_the_shared_broadcast_cases()
-> laravel::Result<()> {
    let app = common::configure([])
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(panel("admin"));
        })
        .create();
    app.scope(async || {
        let cases: Value = serde_json::from_str(include_str!(
            "../../../conformance/broadcast-notifications.json"
        ))?;
        let page = app
            .get(DASHBOARD)
            .acting_as(&user(1))
            .await
            .assert_inertia();
        let live = page.prop("panel.broadcastNotifications").unwrap();
        let scope = page.prop("panel.databaseNotifications.scope").unwrap();
        assert_eq!(&live["scope"], scope);
        let notification = Notification::new()
            .id("assignment")
            .title("Project assigned")
            .info()
            .persistent(true);

        let broadcasts = broadcast::fake();
        notification.send_to_database(&user(2), "admin").await?;
        let rollback = db::transaction(async |_| {
            notification.broadcast(&user(1), "admin").await?;
            notification
                .send_to_database_and_dispatch(&user(1), "admin")
                .await?;
            Err::<(), _>(laravel::abort(409))
        })
        .await;
        assert_eq!(rollback.unwrap_err().status(), 409);
        broadcasts.assert_nothing_broadcasted();

        for delivery in cases["deliveries"].as_array().unwrap() {
            let broadcasts = broadcast::fake();
            db::transaction(async |_| {
                db::transaction(async |_| {
                    if delivery["popup"] == true {
                        notification.broadcast(&[user(1)], "admin").await?;
                    }
                    if delivery["store"] == true {
                        notification
                            .send_to_database_and_dispatch(&user(1), "admin")
                            .await?;
                    }
                    Ok(())
                })
                .await?;
                broadcasts.assert_nothing_broadcasted();
                Ok(())
            })
            .await?;
            let signals = broadcasts.broadcast_named("filament.subject.changed");
            assert_eq!(json!(signals.len()), delivery["signals"]);
            let popups = signals
                .iter()
                .filter(|signal| signal.payload.get("popup").is_some())
                .count();
            assert_eq!(popups, usize::from(delivery["popup"] == true));
            for signal in signals {
                assert_eq!(signal.channels, [live["channel"].as_str().unwrap()]);
                assert!(!signal.queued);
                if let Some(id) = signal.payload.get("popup") {
                    assert_eq!(signal.payload, json!({"popup":id}));
                    id.as_str().unwrap().parse::<Uuid>()?;
                    let response = app
                        .post(DASHBOARD)
                        .acting_as(&user(1))
                        .json(fetch(scope, id))
                        .await;
                    assert_eq!(
                        response.assert_ok().json(),
                        json!({"result":cases["popup"]})
                    );
                } else {
                    assert_eq!(signal.payload, json!({}));
                }
            }
            let response = app
                .post(DASHBOARD)
                .acting_as(&user(1))
                .json(call("getUnreadCount", scope, &Value::Null))
                .await;
            assert_eq!(
                response.assert_ok().json(),
                json!({"result":{"unreadCount":delivery["unreadCount"]}})
            );
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn stored_notifications_keep_the_buttons_they_were_sent_with() -> laravel::Result<()> {
    let app = common::configure([])
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(panel("admin"));
        })
        .create();
    app.scope(async || {
        Notification::new()
            .title("New order")
            .actions([Action::new("view")
                .url("/admin/orders/5")
                .mark_as_read(true)])
            .send_to_database(&user(1), "admin")
            .await
    })
    .await?;
    let page = app
        .get(DASHBOARD)
        .acting_as(&user(1))
        .await
        .assert_inertia();
    let scope = page.prop("panel.databaseNotifications.scope").unwrap();

    app.post(DASHBOARD)
        .acting_as(&user(1))
        .json(call("getNotifications", scope, &Value::Null))
        .await
        .assert_ok()
        .assert_json_path(
            "result.items.0.content.actions",
            json!([{"name": "view", "label": "View", "disabled": false, "trigger": "link", "size": "sm", "url": "/admin/orders/5", "markAsRead": true}]),
        );
    Ok(())
}

#[laravel::test]
async fn the_popup_cache_is_private_to_each_recipient_and_expires_after_one_minute()
-> laravel::Result<()> {
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(Panel::new("admin").can_access_panel::<User>(true));
        })
        .create();
    app.scope(async || {
        let broadcasts = broadcast::fake();
        app.freeze_second();
        Notification::new()
            .title("Ready")
            .broadcast(&[user(1), user(2)], "admin")
            .await?;
        let signals = broadcasts.broadcast_named("filament.subject.changed");
        assert_eq!(signals.len(), 2);
        for (index, recipient) in [user(1), user(2)].iter().enumerate() {
            let page = app
                .get(DASHBOARD)
                .acting_as(recipient)
                .await
                .assert_inertia();
            page.missing("panel.databaseNotifications")
                .missing_flash("filamentNotifications");
            let live = page.prop("panel.broadcastNotifications").unwrap();
            assert_eq!(signals[index].channels, [live["channel"].as_str().unwrap()]);
            let id = &signals[index].payload["popup"];
            let other = &signals[1 - index].payload["popup"];
            let read = |id| {
                app.post(DASHBOARD)
                    .acting_as(recipient)
                    .json(fetch(&live["scope"], id))
            };
            read(other)
                .await
                .assert_ok()
                .assert_json_path("result", Value::Null);
            for _ in 0..2 {
                read(id)
                    .await
                    .assert_ok()
                    .assert_json_path("result", json!({"title":"Ready", "id":id}));
            }
        }
        let page = app
            .get(DASHBOARD)
            .acting_as(&user(1))
            .await
            .assert_inertia();
        let scope = page.prop("panel.broadcastNotifications.scope").unwrap();
        let request = fetch(scope, &signals[0].payload["popup"]);
        app.travel(Duration::from_secs(59));
        app.post(DASHBOARD)
            .acting_as(&user(1))
            .json(&request)
            .await
            .assert_ok()
            .assert_json_path("result.title", "Ready");
        app.travel(Duration::from_secs(1));
        app.post(DASHBOARD)
            .acting_as(&user(1))
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("result", Value::Null);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn joining_and_fetching_recheck_the_recipient_page_and_panel_condition() {
    let app = common::configure([Panel::new("public")])
        .with_config(|config, _| {
            config.broadcasting.default = "reverb".to_owned();
            config
                .broadcasting
                .add_connection("reverb", Reverb::new("app", "key", "secret"));
        })
        .with_providers(|providers| {
            providers.add(
                Panel::new("admin")
                    .can_access_panel::<User>(true)
                    .broadcasting(false)
                    .broadcasting(|context: Context| async move {
                        Ok(context.request().header("disabled").is_none())
                    })
                    .embeddable_schemas([Schema::new([Text::new("Summary")]).name("report")])
                    .pages([
                        Page::new("dashboard").authorize_access(|context: Context| async move {
                            Ok((context.request().header("revoked").is_none()).into())
                        }),
                        Page::simple("simple"),
                    ]),
            );
            providers.add(
                Panel::new("off")
                    .can_access_panel::<User>(true)
                    .broadcasting(false),
            );
        })
        .create();
    for path in ["/public/dashboard", "/off/dashboard", "/admin/simple"] {
        app.get(path)
            .acting_as(&user(1))
            .await
            .assert_ok()
            .assert_inertia()
            .missing("panel.broadcastNotifications");
    }
    let page = app
        .get(DASHBOARD)
        .acting_as(&user(1))
        .await
        .assert_inertia();
    let scope = page.prop("panel.broadcastNotifications.scope").unwrap();
    let join = common::call(
        "filament:broadcastNotifications",
        "filament:authorizeRealtime",
        json!({"scope":scope, "socketId":"12.34"}),
        json!({}),
    );
    app.post(DASHBOARD)
        .acting_as(&user(1))
        .json(&join)
        .await
        .assert_ok()
        .assert_json_path_where("result.auth", |auth: String| auth.starts_with("key:"));
    app.post(DASHBOARD)
        .acting_as(&user(1))
        .json(fetch(scope, &json!("invalid")))
        .await
        .assert_not_found();
    for request in [join, fetch(scope, &json!(uuid()))] {
        let post = |path, id| app.post(path).acting_as(&user(id)).json(&request);
        post(DASHBOARD, 2).await.assert_not_found();
        post(DASHBOARD, 1)
            .header("disabled", "1")
            .await
            .assert_not_found();
        post(DASHBOARD, 1)
            .header("revoked", "1")
            .await
            .assert_forbidden();
        post("/admin/simple", 1).await.assert_not_found();
        post("/admin/_schemas/report", 1).await.assert_not_found();
    }
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "each isolation check needs the deliveries made at the start"
)]
async fn database_notification_methods_follow_the_shared_cases_and_isolate_other_destinations()
-> laravel::Result<()> {
    let app = common::configure([])
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(
                panel("admin")
                    .embeddable_schemas([Schema::new([Text::new("Summary")]).name("report")])
                    .database_notifications(false)
                    .database_notifications(|context: Context| async move {
                        Ok(context.request().header("disabled").is_none())
                    }),
            );
            providers.add(panel("staff"));
        })
        .create();
    app.scope(|| async {
        for title in ["Import finished", "Export ready"] {
            Notification::new()
                .title(title)
                .send_to_database(&user(1), "admin")
                .await?;
        }
        let private = Notification::new().title("Private");
        private
            .send_to_database(&[user(2), user(3)], "admin")
            .await?;
        private.send_to_database(&user(1), "staff").await?;
        let customer = Customer {
            id: 1,
            password: None,
            remember_token: None,
        };
        assert!(private.send_to_database(&customer, "admin").await.is_err());
        assert!(private.broadcast(&customer, "admin").await.is_err());
        assert!(
            private
                .send_on_next_visit(&customer, "admin")
                .await
                .is_err()
        );
        Ok::<_, laravel::Error>(())
    })
    .await?;
    let response = app.get(DASHBOARD).acting_as(&user(1)).await;
    response.assert_ok().assert_dont_see("Import finished");
    let page = response.assert_inertia();
    page.equals("panel.databaseNotifications.unreadCount", 2);
    let scope = page.prop("panel.databaseNotifications.scope").unwrap();
    let clear = call("clearNotifications", scope, &Value::Null);
    app.get("/admin/_schemas/report")
        .acting_as(&user(1))
        .await
        .assert_ok();
    app.post("/admin/_schemas/report")
        .acting_as(&user(1))
        .json(clear.clone())
        .await
        .assert_not_found();
    app.post(DASHBOARD)
        .acting_as(&user(2))
        .json(clear.clone())
        .await
        .assert_not_found();
    app.post("/staff/dashboard")
        .acting_as(&user(1))
        .json(clear.clone())
        .await
        .assert_not_found();
    app.post(DASHBOARD)
        .acting_as(&user(1))
        .header("disabled", "1")
        .json(clear)
        .await
        .assert_not_found();
    let other = app
        .get(DASHBOARD)
        .acting_as(&user(2))
        .await
        .assert_inertia();
    let other_scope = other.prop("panel.databaseNotifications.scope").unwrap();
    app.get(DASHBOARD)
        .acting_as(&user(3))
        .await
        .assert_inertia()
        .equals("panel.databaseNotifications.unreadCount", 1);
    let other_list = app
        .post(DASHBOARD)
        .acting_as(&user(2))
        .json(call("getNotifications", other_scope, &Value::Null))
        .await;
    let foreign = &other_list.json()["result"]["items"][0]["id"];
    app.post(DASHBOARD)
        .acting_as(&user(1))
        .json(call("removeNotification", scope, foreign))
        .await
        .assert_ok()
        .assert_json_path("result.unreadCount", 2);

    run_shared_cases(&app, scope).await?;
    assert_eq!(
        app.scope(|| async { db::table("filament_notifications").count().await })
            .await?,
        3
    );
    Ok(())
}

async fn run_shared_cases(app: &Application, scope: &Value) -> laravel::Result<()> {
    let cases: Vec<Value> = serde_json::from_str(include_str!(
        "../../../conformance/database-notifications.json"
    ))?;
    let mut items = Vec::<Value>::new();
    for case in cases {
        let id = case.get("title").map_or(Value::Null, |title| {
            items
                .iter()
                .find(|item| item["content"]["title"] == *title)
                .unwrap()["id"]
                .clone()
        });
        let response = app
            .post(DASHBOARD)
            .acting_as(&user(1))
            .json(call(case["method"].as_str().unwrap(), scope, &id))
            .await;
        let result = &response.assert_ok().json()["result"];
        assert_eq!(result["unreadCount"], case["unreadCount"]);
        items = result["items"].as_array().unwrap().clone();
        assert_eq!(json!(items.len()), case["items"]);
        assert_eq!(result["hasMore"], false);
        if let Some(read) = case.get("read") {
            assert_eq!(
                &items.iter().find(|item| item["id"] == id).unwrap()["read"],
                read
            );
        }
    }
    Ok(())
}

#[laravel::test]
async fn pagination_counts_all_unread_rows_and_rejects_invalid_mutations() -> laravel::Result<()> {
    let app = common::configure([])
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(panel("admin"));
        })
        .create();
    app.scope(|| async {
        for index in 1..=51 {
            Notification::new()
                .title(format!("Report {index}"))
                .send_to_database(&user(1), "admin")
                .await?;
        }
        Ok::<_, laravel::Error>(())
    })
    .await?;
    let page = app
        .get(DASHBOARD)
        .acting_as(&user(1))
        .await
        .assert_inertia();
    let scope = page.prop("panel.databaseNotifications.scope").unwrap();
    let post = |method: &str, page: Value| {
        app.post(DASHBOARD).acting_as(&user(1)).json(common::call(
            "filament:databaseNotifications",
            method,
            json!({"scope": scope, "page": page, "id": "bad"}),
            json!({}),
        ))
    };
    post("removeNotification", json!(1))
        .await
        .assert_status(422);
    post("clearNotifications", json!(0))
        .await
        .assert_status(422);
    post("clearNotifications", json!(1.5))
        .await
        .assert_status(422);
    post("clearNotifications", json!(1_000_001))
        .await
        .assert_status(422);
    let first = post("getNotifications", json!(1)).await;
    first
        .assert_ok()
        .assert_json_path("result.hasMore", true)
        .assert_json_path("result.unreadCount", 51);
    let second = post("getNotifications", json!(2)).await;
    second
        .assert_ok()
        .assert_json_path("result.hasMore", false)
        .assert_json_path("result.unreadCount", 51);
    let first = first.json();
    let second = second.json();
    let items = first["result"]["items"].as_array().unwrap();
    assert_eq!(items.len(), 50);
    assert_eq!(second["result"]["items"].as_array().unwrap().len(), 1);
    assert!(
        items
            .iter()
            .all(|item| item["id"] != second["result"]["items"][0]["id"])
    );
    Ok(())
}

#[model]
struct Organization {
    id: u64,
    handle: String,
}

#[model(table = "organizations")]
struct OtherOrganization {
    id: u64,
    handle: String,
}

impl HasTenants<Organization> for User {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Organization>> {
        Organization::query().get().await
    }

    fn can_access_tenant(
        &self,
        tenant: &Organization,
    ) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(tenant.id <= 2))
    }
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the tenant visits continue from the background deliveries"
)]
async fn background_and_request_deliveries_share_the_verified_tenant_but_popups_drain_separately()
-> laravel::Result<()> {
    let mut schema = migrations();
    schema.add(tenancy());
    let app = common::configure([])
        .with_migrations(schema)
        .with_providers(|providers| {
            providers.add(
                panel("app")
                    .tenant::<Organization>()
                    .tenant_slug_attribute(Organization::handle)
                    .tenant_profile(EditTenantProfile::new(Organization::handle))
                    .authorize_tenant_update_using(|_: &User, _: &Organization| true)
                    .pages([
                        Page::new("dashboard").content([CustomComponent::new("sender", ())
                            .key("sender")
                            .write_method("send", |context: Context, _: Value| async move {
                                let notification = Notification::new().title("Saved").id("saved");
                                notification
                                    .send_to_database_and_dispatch(&user(1), &context)
                                    .await?;
                                notification.send(context.request()).await
                            })]),
                    ]),
            );
        })
        .create();
    let broadcasts = app.scope(async || broadcast::fake()).await;
    app.scope(|| async {
        let cases: Value = serde_json::from_str(include_str!("../../../conformance/tenancy.json"))?;
        for team in cases["organizations"].as_array().unwrap() {
            db::table("organizations").insert(values! { id: team["id"].as_u64().unwrap(), handle: team["slug"].as_str().unwrap() }).await?;
        }
        let north = Organization::find(1).await?.unwrap();
        let other = OtherOrganization::find(1).await?.unwrap();
        let notification = Notification::new().title("Export ready").id("export").persistent(true);
        assert!(notification.send_to_database(&user(1), "app").await.is_err());
        assert!(notification.send_to_database(&user(1), ("app", &other)).await.is_err());
        assert!(notification.broadcast(&user(1), ("app", &other)).await.is_err());
        notification.broadcast(&user(1), ("app", &north)).await?;
        notification.send_to_database(&user(1), ("app", &north)).await?;
        notification.send_on_next_visit(&user(1), ("app", &north)).await
    }).await?;
    let visit = |path| app.get(path).acting_as(&user(1));
    visit("/app/west/dashboard").await.assert_not_found();
    let south = visit("/app/south/dashboard")
        .await
        .assert_ok()
        .assert_inertia();
    south
        .equals("panel.databaseNotifications.unreadCount", 0)
        .missing_flash("filamentNotifications");
    app.request(Method::HEAD, "/app/north/dashboard")
        .acting_as(&user(1))
        .await
        .assert_ok();
    for (key, value) in [
        ("purpose", "prefetch"),
        ("x-inertia-partial-component", "filament/Page"),
    ] {
        visit("/app/north/dashboard")
            .header(key, value)
            .await
            .assert_ok()
            .assert_inertia()
            .missing_flash("filamentNotifications");
    }
    let page = visit("/app/north/dashboard")
        .await
        .assert_ok()
        .assert_inertia();
    page.equals("panel.databaseNotifications.unreadCount", 1)
        .flash(
            "filamentNotifications",
            json!([{"id":"export", "title":"Export ready", "persistent":true}]),
        );
    let scope = page.prop("panel.databaseNotifications.scope").unwrap();
    let south_url = south.prop("page.methodsUrl").unwrap().as_str().unwrap();
    app.post(south_url)
        .acting_as(&user(1))
        .json(call("clearNotifications", scope, &Value::Null))
        .await
        .assert_not_found();
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    app.post(url)
        .acting_as(&user(1))
        .json(common::call("sender", "send", json!({}), json!({})))
        .await
        .assert_ok()
        .assert_json_path("notifications.0.id", "saved");
    let signals = broadcasts.broadcast_named("filament.subject.changed");
    assert_eq!(signals.len(), 2);
    let channel = page.prop("panel.broadcastNotifications.channel").unwrap();
    assert_eq!(signals[0].channels, [channel.as_str().unwrap()]);
    assert_eq!(signals[1].channels, signals[0].channels);
    let id = &signals[0].payload["popup"];
    let profile = visit("/app/north/profile")
        .await
        .assert_ok()
        .assert_inertia();
    profile
        .missing("page.simple")
        .missing("panel.broadcastNotifications");
    app.post(profile.prop("page.methodsUrl").unwrap().as_str().unwrap())
        .acting_as(&user(1))
        .json(fetch(scope, id))
        .await
        .assert_not_found();
    let south_scope = south.prop("panel.broadcastNotifications.scope").unwrap();
    app.post(south_url)
        .acting_as(&user(1))
        .json(fetch(south_scope, id))
        .await
        .assert_ok()
        .assert_json_path("result", Value::Null);
    app.post(url)
        .acting_as(&user(1))
        .json(fetch(scope, id))
        .await
        .assert_ok()
        .assert_json_path("result.id", "export");
    let result = app
        .post(url)
        .acting_as(&user(1))
        .json(call("getNotifications", scope, &Value::Null))
        .await;
    let result = result.assert_ok().json();
    let items = result["result"]["items"].as_array().unwrap();
    assert_eq!(items.len(), 2);
    for item in items {
        assert_ne!(item["id"], "export");
        assert_ne!(item["id"], "saved");
        assert!(item["content"].get("id").is_none());
        assert!(item["content"].get("persistent").is_none());
    }
    visit("/app/north/dashboard")
        .await
        .assert_inertia()
        .missing_flash("filamentNotifications");
    Ok(())
}
