use std::collections::BTreeMap;
use std::env;
use std::sync::Arc;
use std::sync::atomic::{AtomicU16, AtomicUsize, Ordering};

use laravel::auth;
use laravel::db;
use laravel::hash::PasswordHash;
use laravel::inertia::{self, RootPage};
use laravel::testing::prelude::*;
use laravel::view::Html;
use serde_json::Value;

use super::{COMPONENT, store_reference};
use crate::forms::BoxFuture;
use crate::notifications::Notification;
use crate::schemas::{Method, Section, Timeline, TimelinePage, TimelineSource};
use crate::{Context, Page, Panel, Subject};

db::migrations!(fn migrations = "tests/fixtures/notifications");

struct HandleInertiaRequests;

impl inertia::Middleware for HandleInertiaRequests {
    fn root_view(&self, page: &RootPage<'_>) -> laravel::Result<Html> {
        Ok(Html::raw(page.body().to_string()))
    }
}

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

#[derive(Debug)]
struct Access {
    status: AtomicU16,
    binds: AtomicUsize,
}

fn panel(id: &str, access: Arc<Access>) -> Panel<User> {
    let required = Arc::clone(&access);
    let project = Subject::of::<Value>().resolve_using(move |context: Context| {
        let code = required.status.load(Ordering::Relaxed);
        if context.request().uri().query().is_none() {
            required.binds.fetch_add(1, Ordering::Relaxed);
        }
        async move {
            if matches!(code, 400 | 422) && context.request().uri().query().is_none() {
                return Err(laravel::abort(code));
            }
            Ok(json!({"project": context.request().route_as::<u64>("record")?}))
        }
    });
    let timeline = Timeline::new().sources([
        Source("discussion", Arc::clone(&access)),
        Source("private", access),
    ]);
    Panel::new(id).can_access_panel::<User>(true).pages([
        Page::new("dashboard"),
        Page::new("projects/{record}/history")
            .register_navigation(false)
            .content([Section::new("Details")
                .key("details")
                .subject(project)
                .schema([timeline])]),
    ])
}

#[derive(Debug)]
struct Source(&'static str, Arc<Access>);

impl TimelineSource for Source {
    fn key(&self) -> &str {
        self.0
    }

    fn kind(&self) -> &'static str {
        "text"
    }

    fn page<'a>(
        &'a self,
        _: &'a Context,
        _: Option<&'a str>,
        _: Option<&'a str>,
    ) -> BoxFuture<'a, Option<TimelinePage>> {
        Box::pin(async { Ok(None) })
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        let notify = Method::write(|context: Context, _: Value| async move {
            for (key, id) in [("discussion", 31), ("private", 32), ("discussion", 33)] {
                store_reference(
                    &context,
                    &user(1),
                    "details.timeline",
                    key,
                    json!({"id": id}),
                )
                .await?;
            }
            Ok(())
        });
        BTreeMap::from([("notify".to_owned(), notify)])
    }

    fn resolve_database_notification<'a>(
        &'a self,
        context: &'a Context,
        reference: &'a Value,
    ) -> BoxFuture<'a, Option<Notification>> {
        let status = self.1.status.load(Ordering::Relaxed);
        let key = self.key();
        Box::pin(async move {
            assert_eq!(context.request().user::<User>().await?.unwrap().id, 1);
            assert_eq!(
                context.request().uri().to_string(),
                "/admin/projects/51/history"
            );
            assert_eq!(context.request().route("record"), Some("51"));
            assert!(context.request().content().is_none());
            assert_eq!(
                *context.subject::<Value>()?.unwrap(),
                json!({"project": 51})
            );
            if key == "private" {
                assert_eq!(reference, &json!({"id": 32}));
                return Err(laravel::abort(403));
            }
            assert_eq!(key, "discussion");
            match status {
                200 => Ok(Some(
                    Notification::new().title(format!("Message {}", reference["id"])),
                )),
                204 => Ok(None),
                status => Err(laravel::abort(status)),
            }
        })
    }
}

fn app(current: Arc<Access>) -> Application {
    Application::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            ("APP_DEBUG", "true"),
            ("SESSION_DRIVER", "memory"),
            ("INERTIA_SSR", "false"),
        ])
        .with_env(
            "DATABASE_URL",
            env::var("DATABASE_URL").unwrap_or_else(|_| "sqlite::memory:".to_owned()),
        )
        .refresh_database()
        .with_migrations(migrations())
        .with_providers(move |providers| {
            providers.add(panel("default", Arc::clone(&current)));
            providers.add(
                panel("off", Arc::clone(&current))
                    .database_notifications(true)
                    .database_notifications(false),
            );
            providers.add(panel("admin", current).database_notifications(
                |context: Context| async move {
                    assert_eq!(context.request().user::<User>().await?.unwrap().id, 1);
                    Ok(true)
                },
            ));
        })
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests));
            });
        })
        .create()
}

#[laravel::test]
async fn each_read_and_mutation_binds_the_source_once_for_the_recipient_and_checks_every_message()
-> laravel::Result<()> {
    let access = Arc::new(Access {
        status: AtomicU16::new(200),
        binds: AtomicUsize::new(0),
    });
    let app = app(Arc::clone(&access));
    for panel in ["default", "off", "admin"] {
        app.post(format!("/{panel}/projects/51/history?draft=secret"))
            .acting_as(&user(2))
            .json(json!({
                "component": "details.timeline", "method": "discussion:notify", "arguments": {}
            }))
            .await
            .assert_ok();
    }
    let rows: Vec<super::Payload> = app.scope(|| async { super::table().get().await }).await?;
    assert_eq!(rows.len(), 3);
    assert!(!rows[0].data.contains("secret"));
    assert!(!rows[0].data.contains("Message"));
    let visit = || {
        app.get("/admin/dashboard?draft=private")
            .acting_as(&user(1))
    };
    let page = visit().await.assert_ok().assert_inertia();
    page.equals("panel.databaseNotifications.unreadCount", 2);
    assert_eq!(access.binds.swap(0, Ordering::Relaxed), 1);
    let scope = page.prop("panel.databaseNotifications.scope").unwrap();
    let call = |method: &str| {
        app.post("/admin/dashboard?draft=private")
            .acting_as(&user(1))
            .json(json!({
                "component": COMPONENT,
                "method": method,
                "arguments": {"scope": scope, "id": rows[0].id},
                "state": {"draft": "private"},
            }))
    };
    let list = call("getNotifications").await.assert_ok().json();
    let mut titles: Vec<_> = list["result"]["items"]
        .as_array()
        .unwrap()
        .iter()
        .map(|item| item["content"]["title"].as_str().unwrap())
        .collect();
    titles.sort_unstable();
    assert_eq!(titles, ["Message 31", "Message 33"]);
    assert_eq!(access.binds.swap(0, Ordering::Relaxed), 1);
    for (code, method) in [
        (400, "getNotifications"),
        (401, "markNotificationAsRead"),
        (403, "markAllNotificationsAsRead"),
        (404, "removeNotification"),
        (422, "clearNotifications"),
        (204, "clearNotifications"),
    ] {
        access.status.store(code, Ordering::Relaxed);
        visit()
            .await
            .assert_ok()
            .assert_inertia()
            .equals("panel.databaseNotifications.unreadCount", 0);
        call(method)
            .await
            .assert_ok()
            .assert_json_path("result.items", json!([]))
            .assert_json_path("result.unreadCount", 0);
        assert_eq!(access.binds.swap(0, Ordering::Relaxed), 2);
    }
    access.status.store(500, Ordering::Relaxed);
    call("clearNotifications").await.assert_status(500);
    access.status.store(200, Ordering::Relaxed);
    call("getNotifications")
        .await
        .assert_ok()
        .assert_json_path("result.unreadCount", 2);
    Ok(())
}
