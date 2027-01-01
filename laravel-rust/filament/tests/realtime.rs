//! Subject change signals, viewer scopes and private grants.
#![cfg(feature = "database")]

use crate::common;

use std::fmt;
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::actions::Action;
use filament::forms::{Form, TextInput};
use filament::persistence::ModelPersistence;
use filament::realtime;
use filament::resources::{DataSource, Record, RecordList, Resource};
use filament::schemas::{Component, CustomComponent, Section, Text};
use filament::tables::TextColumn;
use filament::{Context, Page, Panel, Realtime, Subject};
use laravel::auth::Authenticatable;
use laravel::config::broadcasting::Reverb;
use laravel::config::database::ConnectionConfig;
use laravel::foundation::ApplicationBuilder;
use laravel::hash::PasswordHash;
use laravel::http::client;
use laravel::model::{create, model, update};
use laravel::testing::prelude::*;
use laravel::{broadcast, db};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::common::PAGE;

db::migrations!(fn migrations = "tests/fixtures/persistence");

#[model(table = "persisted_articles")]
struct Article {
    id: u64,
    title: String,
    owner: String,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize, laravel::Newtype)]
struct PrivateId(u64);

impl fmt::Display for PrivateId {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("hidden")
    }
}

#[model(table = "persisted_articles")]
struct PrivateArticle {
    id: PrivateId,
    title: String,
    owner: String,
}

#[derive(Clone)]
struct User(i64);

impl Authenticatable for User {
    type Id = i64;

    fn auth_id(&self) -> i64 {
        self.0
    }

    fn auth_password(&self) -> Option<&PasswordHash> {
        None
    }

    fn remember_token(&self) -> Option<&str> {
        None
    }
}

fn configure(pages: impl IntoIterator<Item = Page>) -> ApplicationBuilder {
    configure_panel(Panel::new("admin").pages(pages))
}

fn configure_panel(panel: Panel) -> ApplicationBuilder {
    with_realtime(common::configure([panel]))
}

fn with_realtime(app: ApplicationBuilder) -> ApplicationBuilder {
    app.with_providers(|providers| {
        providers.add(
            Realtime::new()
                .observe::<Article>()
                .observe::<Article>()
                .observe::<PrivateArticle>(),
        );
    })
    .with_config(|config, _| {
        config.broadcasting.default = "reverb".to_owned();
        config
            .broadcasting
            .add_connection("reverb", Reverb::new("app", "key", "secret"));
    })
    .with_migrations(migrations())
}

fn article_lists() -> Application {
    let articles = Resource::<_, User>::new(Article::query)
        .authorize_resource_using(|user: &User| user.0 == 1)
        .lists([
            ("ada", RecordList::new().filter(Article::owner.eq("Ada"))),
            (
                "grace",
                RecordList::new().filter(Article::owner.eq("Grace")),
            ),
        ])
        .table(|table| {
            table
                .columns([TextColumn::new(Article::title).sortable(true)])
                .default_sort(Article::title)
                .paginated([1])
                .record_url("/article")
                .realtime(true)
        });
    let page = Page::new("settings").content(vec![
        articles.get_table_for_list("ada").key("ada"),
        articles.get_table_for_list("grace").key("grace"),
        articles.get_table().key("manual").subject_key("articles.7"),
    ]);
    configure_panel(Panel::new("admin").resources([articles]).pages([page])).create()
}

#[laravel::test]
async fn committed_signals_refresh_both_resource_lists() -> laravel::Result<()> {
    let app = article_lists();
    app.scope(async || {
        create!(Article {
            title: "Ash",
            owner: "Ada"
        })
        .quietly()
        .await?;
        let mut article = create!(Article {
            title: "Oak",
            owner: "Ada"
        })
        .quietly()
        .await?;
        let broadcasts = broadcast::fake();
        let viewer = User(1);
        let page = app
            .get(PAGE)
            .acting_as(&viewer)
            .await
            .assert_ok()
            .assert_inertia();
        let schema = page.prop("page.schema").unwrap();
        assert_eq!(schema[0]["props"]["total"], 2);
        assert_eq!(schema[1]["props"]["total"], 0);
        let channel = &schema[0]["realtime"]["channel"];
        assert_eq!(channel, &schema[1]["realtime"]["channel"]);
        assert_ne!(channel, &schema[2]["realtime"]["channel"]);
        let rollback = db::transaction(async |_| {
            create!(Article {
                title: "Discarded",
                owner: "Ada"
            })
            .await?;
            Err::<(), _>(laravel::abort(409))
        })
        .await;
        assert_eq!(rollback.unwrap_err().status(), 409);
        db::transaction(async |_| {
            update!(article { owner: "Grace" }).await?;
            broadcasts.assert_nothing_broadcasted();
            Ok(())
        })
        .await?;
        let read = |component: &str, method: &str, arguments| {
            app.post(PAGE).acting_as(&viewer).json(common::call(
                component,
                method,
                arguments,
                json!({}),
            ))
        };
        let arguments =
            |index: usize| json!({"scope":schema[index]["realtime"]["scope"],"socketId":"41.2"});
        for (index, key, title) in [(0, "ada", "Ash"), (1, "grace", "Oak")] {
            read(key, "filament:refreshSubject", arguments(index))
                .await
                .assert_ok()
                .assert_json_path("result.props.total", 1)
                .assert_json_path("result.props.records.0.cells.0.props.state", title);
        }
        read(
            "grace",
            "openRecord",
            json!({"page":3,"key":article.id.to_string()}),
        )
        .await
        .assert_not_found();
        create!(Article {
            title: "Alder",
            owner: "Ada"
        })
        .await?;
        article.delete().await?;
        let messages = broadcasts.broadcast_named("filament.subject.changed");
        assert_eq!(messages.len(), 6);
        assert_eq!(
            messages
                .iter()
                .filter(|message| message.channels[0] == channel.as_str().unwrap())
                .count(),
            3
        );
        read("grace", "getRecords", json!({"page":3}))
            .await
            .assert_ok()
            .assert_json_path("result.page", 1);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn rejoining_and_refreshing_a_list_rechecks_access_even_with_an_explicit_key() {
    let app = article_lists();
    let viewer = User(1);
    let page = app
        .get(PAGE)
        .acting_as(&viewer)
        .await
        .assert_ok()
        .assert_inertia();
    let schema = page.prop("page.schema").unwrap();
    let read = |index: usize, key: &str, method: &str| {
        app.post(PAGE).json(common::call(
            key,
            method,
            json!({"scope":schema[index]["realtime"]["scope"],"socketId":"41.2"}),
            json!({}),
        ))
    };
    read(0, "ada", "filament:authorizeRealtime")
        .acting_as(&viewer)
        .await
        .assert_ok();
    for (index, key) in [(0, "ada"), (2, "manual")] {
        for method in [
            "filament:authorizeRealtime",
            "filament:refreshSubject",
            "getRecords",
        ] {
            read(index, key, method)
                .acting_as(&User(2))
                .await
                .assert_forbidden();
        }
    }
}

#[laravel::test]
async fn record_channels_distinguish_keys_with_the_same_display_text() -> laravel::Result<()> {
    let app = configure([Page::new("settings")]).create();
    app.scope(async || {
        let broadcasts = broadcast::fake();
        for title in ["First", "Second"] {
            create!(PrivateArticle {
                title: title,
                owner: "Ada"
            })
            .await?;
        }
        let messages = broadcasts.broadcast_named("filament.subject.changed");
        assert_ne!(messages[0].channels, messages[1].channels);
        Ok(())
    })
    .await
}

#[laravel::test]
#[expect(
    clippy::large_futures,
    reason = "nested transactions run once in a test"
)]
async fn model_and_manual_signals_wait_for_the_outer_commit_and_skip_rollbacks()
-> laravel::Result<()> {
    let app = configure([Page::new("settings")]).create();
    app.scope(async || {
        let broadcasts = broadcast::fake();
        let rolled_back = db::transaction(async |_| {
            db::transaction(async |_| {
                let article = create!(Article {
                    title: "First",
                    owner: "Ada"
                })
                .await?;
                realtime::broadcast_change(&article).await
            })
            .await?;
            broadcasts.assert_nothing_broadcasted();
            Err::<(), _>(laravel::abort(409))
        })
        .await;
        assert_eq!(rolled_back.unwrap_err().status(), 409);
        broadcasts.assert_nothing_broadcasted();

        db::transaction(async |_| {
            let mut article = create!(Article {
                title: "Published",
                owner: "Ada"
            })
            .await?;
            let reverted = db::transaction(async |_| {
                realtime::broadcast_change(&article).await?;
                article.clone().delete().await?;
                Err::<(), _>(laravel::abort(409))
            })
            .await;
            assert_eq!(reverted.unwrap_err().status(), 409);
            db::transaction(async |_| {
                update!(article { title: "Edited" }).await?;
                update!(article { title: "Quiet" }).quietly().await?;
                realtime::broadcast_change(&article).await
            })
            .await?;
            article.delete().await?;
            broadcasts.assert_nothing_broadcasted();
            Ok(())
        })
        .await?;

        let signals = broadcasts.broadcast_named("filament.subject.changed");
        assert_eq!(signals.len(), 4);
        let channel = &signals[0].channels[0];
        assert!(channel.starts_with("private-filament.subject."));
        for signal in &signals {
            assert_eq!(signal.channels, [channel.as_str()]);
            assert_eq!(signal.payload, json!({}));
        }
        Ok(())
    })
    .await
}

#[laravel::test]
#[expect(
    clippy::large_futures,
    reason = "nested transactions run once in a test"
)]
async fn each_signal_follows_only_its_models_connection() -> laravel::Result<()> {
    let app = configure([Page::new("settings")])
        .with_config(|config, _| {
            config
                .database
                .connections
                .insert("other".to_owned(), ConnectionConfig::new("sqlite::memory:"));
        })
        .create();
    app.scope(async || {
        let other = db::connection("other")?;
        other
            .schema()
            .create("persisted_articles", |table| {
                table.id();
                table.string("title");
                table.string("owner");
            })
            .await?;
        let broadcasts = broadcast::fake();
        let first = create!(Article {
            title: "First",
            owner: "Ada"
        })
        .await?;
        let second = Article::query()
            .connection("other")
            .create()
            .title("Second")
            .owner("Ada")
            .await?;
        let created = broadcasts.broadcast_named("filament.subject.changed");
        assert_ne!(created[0].channels, created[1].channels);
        drop(broadcasts);

        for rollback_outer in [true, false] {
            let broadcasts = broadcast::fake();
            let outer = db::transaction(async |_| {
                let inner = other
                    .transaction(async |_| {
                        for mut article in [first.clone(), second.clone()] {
                            update!(article { title: "Changed" }).await?;
                            realtime::broadcast_change(&article).await?;
                        }
                        broadcasts.assert_nothing_broadcasted();
                        if !rollback_outer {
                            return Err(laravel::abort(409));
                        }
                        Ok(())
                    })
                    .await;
                if rollback_outer {
                    inner?;
                    assert_eq!(
                        broadcasts.broadcast_named("filament.subject.changed").len(),
                        2
                    );
                    return Err(laravel::abort(409));
                }
                assert_eq!(inner.unwrap_err().status(), 409);
                broadcasts.assert_nothing_broadcasted();
                Ok(())
            })
            .await;
            if rollback_outer {
                assert_eq!(outer.unwrap_err().status(), 409);
            } else {
                outer?;
            }
            let signals = broadcasts.broadcast_named("filament.subject.changed");
            assert_eq!(signals.len(), 2);
            for signal in signals {
                assert_eq!(
                    signal.channels,
                    created[usize::from(rollback_outer)].channels
                );
            }
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn delivery_errors_are_reported_without_failing_a_save() -> laravel::Result<()> {
    let reports = Arc::new(AtomicUsize::new(0));
    let count = Arc::clone(&reports);
    let app = configure([Page::new("settings")])
        .with_errors(move |errors, _| {
            errors.report_all(move |_| {
                count.fetch_add(1, Ordering::Relaxed);
            });
        })
        .create();
    app.scope(async || {
        let http = client::fake().with("*", 503).prevent_stray_requests();
        db::transaction(async |_| {
            let article = create!(Article {
                title: "Saved",
                owner: "Ada"
            })
            .await?;
            realtime::broadcast_change(&article).await
        })
        .await?;
        assert_eq!(Article::query().count().await?, 1);
        http.assert_sent_count(2);
        assert_eq!(reports.load(Ordering::Relaxed), 2);
        Ok(())
    })
    .await
}

fn article_summary() -> CustomComponent {
    CustomComponent::new("summary", |context: Context| async move {
        Ok(json!({"title": context.subject::<Article>()?.expect("article").title}))
    })
    .key("summary")
    .method("read", |_, _: Value| async { Ok(()) })
    .realtime(true)
    .subject(
        Subject::of::<Article>().resolve_using(|context| async move {
            if context.request().header("x-denied").is_some() {
                return Err(laravel::abort(403));
            }
            Article::query()
                .order_by(Article::id.desc())
                .first_or_fail()
                .await
        }),
    )
}

#[laravel::test]
async fn joining_and_refreshing_a_form_recheck_the_reader_and_the_record() -> laravel::Result<()> {
    let form = Form::new("edit")
        .subject(
            Subject::of::<Article>()
                .resolve_using(|_| async { Article::query().first_or_fail().await }),
        )
        .persistence(
            ModelPersistence::<Article>::new().authorize_using(|context, _| async move {
                if context.request().header("x-denied").is_some() {
                    return Err(laravel::abort(403));
                }
                Ok(())
            }),
        )
        .protect_against_conflicts(true)
        .realtime(|context: Context| async move { Ok(context.request().header("x-off").is_none()) })
        .schema([TextInput::new(Article::title)]);
    let app = configure([Page::new("settings").content([form])]).create();
    app.scope(async || {
        let _broadcasts = broadcast::fake();
        let mut article = create!(Article {
            title: "First",
            owner: "Ada"
        })
        .await?;
        let viewer = User(1);
        let page = app
            .get(PAGE)
            .acting_as(&viewer)
            .await
            .assert_ok()
            .assert_inertia();
        page.missing("page.schema.0.realtime");
        let props = page.prop("page.schema.0.props").expect("edit props");
        let read = |method: &str| {
            let mut request = common::call(
                "edit",
                method,
                json!({
                    "scope":props["realtime"]["scope"], "socketId":"41.2"
                }),
                props["state"].clone(),
            );
            if method == "filament:refreshForm" {
                request["editBaseline"] = props["editBaseline"].clone();
            }
            app.post(PAGE).json(request)
        };
        read("filament:authorizeForm")
            .acting_as(&viewer)
            .await
            .assert_ok()
            .assert_json_path_where("result.auth", |auth: String| auth.starts_with("key:"));
        update!(article { title: "Changed" }).await?;
        read("filament:refreshForm")
            .acting_as(&viewer)
            .await
            .assert_ok()
            .assert_json_path("state.title", "Changed");
        for method in ["filament:authorizeForm", "filament:refreshForm"] {
            read(method).acting_as(&User(2)).await.assert_status(404);
            read(method)
                .acting_as(&viewer)
                .header("x-off", "1")
                .await
                .assert_status(404);
            read(method)
                .acting_as(&viewer)
                .header("x-denied", "1")
                .await
                .assert_status(403);
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn grants_and_refreshes_recheck_the_viewer_and_subject_without_filling_forms()
-> laravel::Result<()> {
    let fills = Arc::new(AtomicUsize::new(0));
    let count = Arc::clone(&fills);
    let form = Form::new("edit").fill_using(move |_| {
        count.fetch_add(1, Ordering::Relaxed);
        async { Ok(json!({})) }
    });
    let app =
        configure([Page::new("settings").content((
            Section::new("Details")
                .hidden(|context: Context| async move {
                    Ok(context.request().header("x-hidden").is_some())
                })
                .schema([article_summary()]),
            form,
        ))])
        .create();
    app.scope(async || {
        let broadcasts = broadcast::fake();
        let mut article = create!(Article {
            title: "First",
            owner: "Ada"
        })
        .await?;
        let viewer = User(1);
        app.get(PAGE).await.assert_status(403);
        let page = app
            .get(PAGE)
            .header("X-Inertia", "true")
            .acting_as(&viewer)
            .await
            .assert_ok()
            .json();
        let updates = &page["props"]["page"]["schema"][0]["schema"][0]["realtime"];
        let channel = &broadcasts.broadcast_named("filament.subject.changed")[0].channels[0];
        assert_eq!(updates["channel"], *channel);
        let read = |method: &str| {
            app.post(PAGE).json(common::call(
                "summary",
                method,
                json!({
                    "scope":updates["scope"], "socketId":"41.2", "channel":"private-other"
                }),
                json!({"title":"Browser"}),
            ))
        };

        let grant = read("filament:authorizeRealtime")
            .acting_as(&viewer)
            .await
            .assert_ok()
            .json();
        assert_eq!(
            grant["result"],
            laravel_http::broadcast::grant(
                &Reverb::new("app", "key", "secret"),
                "41.2",
                channel,
                None
            )
        );
        update!(article { title: "Changed" }).await?;
        let fresh = read("filament:refreshSubject")
            .acting_as(&viewer)
            .await
            .assert_ok()
            .json();
        assert_eq!(fresh["result"]["props"], json!({"title":"Changed"}));
        assert_eq!(&fresh["result"]["realtime"], updates);
        for method in ["filament:refreshSubject", "filament:authorizeRealtime"] {
            read(method).acting_as(&User(2)).await.assert_status(404);
            read(method)
                .acting_as(&viewer)
                .header("x-hidden", "1")
                .await
                .assert_status(404);
            read(method)
                .acting_as(&viewer)
                .header("x-denied", "1")
                .await
                .assert_status(403);
        }

        create!(Article {
            title: "Another",
            owner: "Ada"
        })
        .await?;
        read("filament:refreshSubject")
            .acting_as(&viewer)
            .await
            .assert_status(404);
        assert_ne!(
            &broadcasts.broadcast_named("filament.subject.changed")[2].channels[0],
            channel
        );
        assert_eq!(fills.load(Ordering::Relaxed), 1);
        Ok(())
    })
    .await
}

#[derive(Clone)]
struct Shipment {
    id: u64,
    status: &'static str,
}

#[laravel::test]
async fn keyed_updates_follow_commits_and_reread_the_service_subject() -> laravel::Result<()> {
    let shipment = Arc::new(Mutex::new(Shipment {
        id: 7,
        status: "In transit",
    }));
    let current = Arc::clone(&shipment);
    let status = Text::new(|context: Context| async move {
        Ok(context
            .subject::<Shipment>()?
            .expect("shipment")
            .status
            .to_owned())
    })
    .key("status")
    .subject(Subject::of::<Shipment>().resolve_using(move |_| {
        let shipment = current.lock().unwrap().clone();
        async move { Ok(shipment) }
    }))
    .subject_key("unused")
    .subject_key(|context: Context| async move {
        let shipment = context.subject::<Shipment>()?.expect("shipment");
        Ok(format!("shipments.{}", shipment.id))
    })
    .realtime(true);
    let app =
        common::configure([Panel::new("admin").pages([Page::new("settings").content([status])])])
            .with_providers(|providers| {
                providers.add(Realtime::new());
            })
            .create();
    app.scope(async || {
        let viewer = User(1);
        let page = app
            .get(PAGE)
            .header("X-Inertia", "true")
            .acting_as(&viewer)
            .await
            .assert_ok()
            .json();
        let status = &page["props"]["page"]["schema"][0];
        assert_eq!(status["props"]["content"], "In transit");
        let subscription = &status["realtime"];
        let channel = subscription["channel"].as_str().expect("channel");
        assert!(channel.starts_with("private-filament.subject."));
        assert!(!channel.contains("shipments.7"));

        let broadcasts = broadcast::fake();
        assert!(realtime::broadcast_change_for_key(" ").await.is_err());
        let rolled_back = db::transaction(async |_| {
            realtime::broadcast_change_for_key("shipments.8").await?;
            Err::<(), _>(laravel::abort(409))
        })
        .await;
        assert_eq!(rolled_back.unwrap_err().status(), 409);
        shipment.lock().unwrap().status = "Delivered";
        db::transaction(async |_| {
            db::transaction(async |_| realtime::broadcast_change_for_key("shipments.7").await)
                .await?;
            broadcasts.assert_nothing_broadcasted();
            Ok(())
        })
        .await?;
        let signals = broadcasts.broadcast_named("filament.subject.changed");
        assert_eq!(signals.len(), 1);
        assert_eq!(signals[0].channels, [channel]);
        assert_eq!(signals[0].payload, json!({}));

        let read = |method: &str| {
            app.post(PAGE).acting_as(&viewer).json(common::call(
                "status",
                method,
                json!({"scope": subscription["scope"], "socketId": "41.2"}),
                json!({}),
            ))
        };
        let fresh = read("filament:refreshSubject").await.assert_ok().json();
        assert_eq!(fresh["result"]["props"]["content"], "Delivered");
        shipment.lock().unwrap().id = 8;
        read("filament:refreshSubject").await.assert_status(404);
        read("filament:authorizeRealtime").await.assert_status(404);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn an_explicit_key_overrides_model_identity_until_removed() -> laravel::Result<()> {
    let summary = article_summary().subject_key("articles.featured");
    let app = configure([Page::new("settings")
        .content([summary.clone(), summary.key("record").without_subject_key()])])
    .create();
    app.scope(async || {
        let broadcasts = broadcast::fake();
        create!(Article {
            title: "Featured",
            owner: "Ada"
        })
        .await?;
        realtime::broadcast_change_for_key("articles.featured").await?;
        let signals = broadcasts.broadcast_named("filament.subject.changed");
        assert_ne!(signals[0].channels, signals[1].channels);
        let page = app
            .get(PAGE)
            .header("X-Inertia", "true")
            .acting_as(&User(1))
            .await
            .assert_ok()
            .json();
        let schema = &page["props"]["page"]["schema"];
        assert_eq!(schema[0]["realtime"]["channel"], signals[1].channels[0]);
        assert_eq!(schema[1]["realtime"]["channel"], signals[0].channels[0]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn read_only_collections_need_a_nonblank_key_instead_of_a_subject() -> laravel::Result<()> {
    let summary = Text::new("Summary")
        .key("summary")
        .subject_key("summary")
        .realtime(true);
    let app = configure([Page::new("settings").content([summary.clone()])]).create();
    app.scope(async || {
        let broadcasts = broadcast::fake();
        realtime::broadcast_change_for_key("summary").await?;
        let page = app
            .get(PAGE)
            .acting_as(&User(1))
            .await
            .assert_ok()
            .assert_inertia();
        let messages = broadcasts.broadcast_named("filament.subject.changed");
        assert_eq!(
            page.prop("page.schema.0.realtime.channel").unwrap(),
            &messages[0].channels[0]
        );
        Ok::<_, laravel::Error>(())
    })
    .await?;
    for invalid in [
        summary.clone().without_subject_key(),
        summary
            .clone()
            .subject(Subject::of::<Shipment>())
            .without_subject_key(),
        summary.clone().subject(Value::Null).without_subject_key(),
        summary.subject(json!({"id": 7})).subject_key(" "),
    ] {
        let app = configure([Page::new("settings").content([invalid])]).create();
        app.get(PAGE).acting_as(&User(1)).await.assert_status(500);
    }
    Ok(())
}

#[laravel::test]
async fn viewer_scope_changes_are_isolated_and_removing_the_scope_requires_a_user() {
    let build = |provider: Realtime| {
        let status = Text::new(|context: Context| async move {
            Ok(context
                .get_string("status")
                .unwrap_or_else(|| "Public".to_owned()))
        })
        .key("status")
        .subject(json!({"id": 7}))
        .subject_key("shipments.7")
        .realtime(true);
        let page = Page::new("settings").content([status]);
        common::configure([Panel::new("admin").pages([page])])
            .with_providers(|providers| {
                providers.add(provider);
            })
            .create()
    };
    let provider = Realtime::new().scope_using(|context| async move {
        context.set("status", "Private");
        Ok("reader".to_owned())
    });
    let app = build(provider.clone());
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let status = &page["props"]["page"]["schema"][0];
    assert_eq!(status["props"]["content"], "Public");
    let fresh = app
        .post(PAGE)
        .json(common::call(
            "status",
            "filament:refreshSubject",
            json!({"scope": status["realtime"]["scope"]}),
            json!({}),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(fresh["result"]["props"]["content"], "Public");

    let app = build(provider.without_scope());
    app.get(PAGE).await.assert_status(403);
    app.get(PAGE).acting_as(&User(1)).await.assert_ok();
}

#[laravel::test]
async fn dynamic_targets_are_checked_before_their_update_conditions_run() {
    let section = Section::new("Details").schema(|_| async {
        Ok([Text::new("No key").realtime(|_: Context| async { Err(laravel::abort(418)) })])
    });
    let app = configure([Page::new("settings").content([section])]).create();
    app.get(PAGE).await.assert_status(500);
}

#[laravel::test]
async fn updates_need_a_key_and_a_read_only_branch() {
    let summary = Section::new("Summary").key("summary").realtime(true);
    let write = CustomComponent::new("editor", json!({}))
        .key("editor")
        .write_method("save", |_, _: Value| async { Ok(()) });
    let invalid: [Component; 7] = [
        Text::new("No key").realtime(true).into(),
        Text::new("No key")
            .realtime(|_: Context| async { panic!("evaluated at startup") })
            .into(),
        Form::new("edit").schema([summary.clone()]).into(),
        summary.clone().schema([Form::new("edit")]).into(),
        summary.clone().schema([Action::new("save")]).into(),
        summary.clone().schema([write.clone()]).into(),
        write.schema([summary]).into(),
    ];
    for component in invalid {
        let app = configure([Page::new("settings").content([component])]).create();
        let error = app.boot().await.expect_err("invalid subscription");
        assert!(
            error
                .to_string()
                .contains("keyed, read-only page component"),
            "{error}"
        );
    }
}

fn navigation_app(access: &'static AtomicBool, realtime: bool) -> Application {
    let articles = Resource::<_, User>::new(Article::query)
        .authorize_resource_using(move |_: &User| access.load(Ordering::Relaxed))
        .table(|table| table.columns([TextColumn::new(Article::title)]));
    let orders = Page::new("orders").navigation_badge(|context: Context| async move {
        let user = context.request().user::<User>().await?.expect("viewer");
        Ok((Article::query().count().await? * user.0.unsigned_abs()).to_string())
    });
    let mut panel = Panel::new("admin")
        .can_access_panel::<User>(true)
        .resources([articles])
        .pages([orders]);
    if realtime {
        panel = panel.realtime_navigation_badges(["articles"]);
    }
    with_realtime(common::configure([]).with_providers(move |providers| {
        providers.add(panel.clone());
    }))
    .create()
}

#[laravel::test]
async fn committed_changes_to_a_live_list_refresh_each_viewers_navigation_badges()
-> laravel::Result<()> {
    static ACCESS: AtomicBool = AtomicBool::new(true);
    let app = navigation_app(&ACCESS, true);
    let owner = User(1);
    let page = app
        .get("/admin/orders")
        .acting_as(&owner)
        .await
        .assert_ok()
        .assert_inertia();
    assert_eq!(
        page.prop("panel.navigation.0.items.0.badge"),
        Some(&json!("0"))
    );
    let subscriptions = page.prop("panel.realtimeNavigationBadges").unwrap().clone();
    assert_eq!(subscriptions.as_array().map(Vec::len), Some(1));
    let channel = subscriptions[0]["channel"].as_str().unwrap().to_owned();
    let read = json!({"component":"filament:navigation", "method":"getNavigation"});
    let join = common::call(
        "filament:navigation",
        "filament:authorizeRealtime",
        json!({"scope":subscriptions[0]["scope"], "socketId":"12.34"}),
        json!({}),
    );
    app.post("/admin/orders")
        .acting_as(&owner)
        .json(join.clone())
        .await
        .assert_ok()
        .assert_json_path_where("result.auth", |auth: String| auth.starts_with("key:"));

    app.scope(async || {
        let broadcasts = broadcast::fake();
        db::transaction(async |_| {
            create!(Article {
                title: "Ash",
                owner: "Ada"
            })
            .await?;
            broadcasts.assert_nothing_broadcasted();
            Ok(())
        })
        .await?;
        let messages = broadcasts.broadcast_named("filament.subject.changed");
        assert!(
            messages
                .iter()
                .any(|message| message.channels == [channel.as_str()])
        );
        Ok::<_, laravel::Error>(())
    })
    .await?;
    app.post("/admin/orders")
        .acting_as(&owner)
        .json(read.clone())
        .await
        .assert_ok()
        .assert_json_path("result.0.items.0.badge", "1")
        .assert_json_path("result.0.items.0.active", true);

    // Another viewer joins its own subscription and reads its own counts.
    let other = User(3);
    app.post("/admin/orders")
        .acting_as(&other)
        .json(join)
        .await
        .assert_not_found();
    app.post("/admin/orders")
        .acting_as(&other)
        .json(read.clone())
        .await
        .assert_ok()
        .assert_json_path("result.0.items.0.badge", "3");

    ACCESS.store(false, Ordering::Relaxed);
    let page = app
        .get("/admin/orders")
        .acting_as(&owner)
        .await
        .assert_ok()
        .assert_inertia();
    assert_eq!(page.prop("panel.realtimeNavigationBadges"), None);
    app.post("/admin/orders")
        .acting_as(&owner)
        .json(read)
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test]
async fn the_navigation_stays_static_without_realtime_navigation_badges() {
    static ACCESS: AtomicBool = AtomicBool::new(true);
    let app = navigation_app(&ACCESS, false);
    let owner = User(1);
    let page = app
        .get("/admin/orders")
        .acting_as(&owner)
        .await
        .assert_ok()
        .assert_inertia();
    assert_eq!(page.prop("panel.realtimeNavigationBadges"), None);
    app.post("/admin/orders")
        .acting_as(&owner)
        .json(json!({"component":"filament:navigation", "method":"getNavigation"}))
        .await
        .assert_not_found();
}

fn list_app(access: &'static AtomicBool) -> Application {
    let articles = Resource::<_, User>::new(Article::query)
        .authorize_resource_using(move |_: &User| access.load(Ordering::Relaxed))
        .table(|table| table.columns([TextColumn::new(Article::title)]));
    let open = Text::new(|context: Context| async move {
        let user = context.request().user::<User>().await?.expect("viewer");
        Ok((Article::query().count().await? * user.0.unsigned_abs()).to_string())
    })
    .key("open")
    .realtime_list("articles");
    let panel = Panel::new("admin")
        .can_access_panel::<User>(true)
        .resources([articles])
        .pages([Page::new("settings").content([open])]);
    with_realtime(common::configure([]).with_providers(move |providers| {
        providers.add(panel.clone());
    }))
    .create()
}

#[laravel::test]
async fn committed_changes_to_a_resource_refresh_a_realtime_list_component_for_each_viewer()
-> laravel::Result<()> {
    static ACCESS: AtomicBool = AtomicBool::new(true);
    let app = list_app(&ACCESS);
    let owner = User(1);
    let page = app
        .get(PAGE)
        .acting_as(&owner)
        .await
        .assert_ok()
        .assert_inertia();
    let open = page.prop("page.schema.0").unwrap().clone();
    assert_eq!(open["props"]["content"], "0");
    let channel = open["realtime"]["channel"].as_str().unwrap().to_owned();
    let refresh = common::call(
        "open",
        "filament:refreshSubject",
        json!({"scope": open["realtime"]["scope"]}),
        json!({}),
    );
    app.post(PAGE)
        .acting_as(&owner)
        .json(common::call(
            "open",
            "filament:authorizeRealtime",
            json!({"scope": open["realtime"]["scope"], "socketId": "12.34"}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path_where("result.auth", |auth: String| auth.starts_with("key:"));

    app.scope(async || {
        let broadcasts = broadcast::fake();
        db::transaction(async |_| {
            create!(Article {
                title: "Ash",
                owner: "Ada"
            })
            .await?;
            broadcasts.assert_nothing_broadcasted();
            Ok(())
        })
        .await?;
        let messages = broadcasts.broadcast_named("filament.subject.changed");
        assert!(
            messages
                .iter()
                .any(|message| message.channels == [channel.as_str()])
        );
        Ok::<_, laravel::Error>(())
    })
    .await?;
    app.post(PAGE)
        .acting_as(&owner)
        .json(refresh.clone())
        .await
        .assert_ok()
        .assert_json_path("result.props.content", "1");

    // Another viewer reads its own count through its own subscription.
    let other = User(3);
    app.post(PAGE)
        .acting_as(&other)
        .json(refresh.clone())
        .await
        .assert_not_found();
    let page = app
        .get(PAGE)
        .acting_as(&other)
        .await
        .assert_ok()
        .assert_inertia();
    assert_eq!(page.prop("page.schema.0.props.content"), Some(&json!("3")));

    ACCESS.store(false, Ordering::Relaxed);
    let page = app
        .get(PAGE)
        .acting_as(&owner)
        .await
        .assert_ok()
        .assert_inertia();
    assert_eq!(page.prop("page.schema.0.props.content"), Some(&json!("1")));
    assert_eq!(page.prop("page.schema.0.realtime"), None);
    app.post(PAGE)
        .acting_as(&owner)
        .json(refresh)
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test]
async fn realtime_list_needs_a_read_only_component_and_a_model_backed_resource_table() {
    let articles = || {
        Resource::<_, User>::new(Article::query)
            .table(|table| table.columns([TextColumn::new(Article::title)]))
    };
    let invalid: [Component; 2] = [
        articles()
            .get_table()
            .key("articles")
            .realtime_list("articles")
            .into(),
        Text::new("Open")
            .key("open")
            .subject_key("articles")
            .realtime_list("articles")
            .into(),
    ];
    for component in invalid {
        let panel = Panel::new("admin")
            .resources([articles()])
            .pages([Page::new("settings").content([component])]);
        let error = configure_panel(panel)
            .create()
            .boot()
            .await
            .expect_err("invalid list subscription");
        assert!(
            error.to_string().contains("realtime_list() requires"),
            "{error}"
        );
    }

    // The same panel renders with the table's slug, so only the slug fails the others.
    for (slug, status) in [
        ("articles", 200),
        ("missing", 500),
        ("drafts", 500),
        ("countries", 500),
    ] {
        let drafts = Resource::<_, User>::new(Article::query).slug("drafts");
        let panel = Panel::new("admin")
            .can_access_panel::<User>(true)
            .resources([articles()])
            .resources([drafts])
            .resources([Resource::from_source(
                DataSource::new("countries")
                    .records(|_, _| async { Ok(Vec::<Record<String>>::new()) }),
            )])
            .pages([
                Page::new("settings").content([Text::new("Open").key("open").realtime_list(slug)])
            ]);
        let app = with_realtime(common::configure([]).with_providers(move |providers| {
            providers.add(panel.clone());
        }))
        .create();
        app.get(PAGE)
            .acting_as(&User(1))
            .await
            .assert_status(status);
    }
}

#[laravel::test]
async fn without_realtime_list_removes_the_subscription() {
    let articles = Resource::<_, User>::new(Article::query)
        .table(|table| table.columns([TextColumn::new(Article::title)]));
    let panel = Panel::new("admin")
        .can_access_panel::<User>(true)
        .resources([articles])
        .pages([Page::new("settings").content([Text::new("Open")
            .key("open")
            .realtime_list("articles")
            .without_realtime_list()])]);
    let app = with_realtime(common::configure([]).with_providers(move |providers| {
        providers.add(panel.clone());
    }))
    .create();
    let page = app
        .get(PAGE)
        .acting_as(&User(1))
        .await
        .assert_ok()
        .assert_inertia();
    assert_eq!(page.prop("page.schema.0.realtime"), None);
}
