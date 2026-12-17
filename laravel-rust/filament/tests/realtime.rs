//! Subject change signals, viewer scopes and private grants.
#![cfg(feature = "database")]

mod common;

use std::fmt;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::actions::Action;
use filament::forms::{Form, TextInput};
use filament::persistence::ModelPersistence;
use filament::realtime;
use filament::schemas::{Component, CustomComponent, Section, Text};
use filament::tables::{Table, TextColumn};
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

use common::PAGE;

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
    common::configure([Panel::new("admin").pages(pages)])
        .with_providers(|providers| {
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
async fn explicit_keys_must_be_nonblank_and_have_a_resolved_subject() {
    let summary = Text::new("Summary")
        .key("summary")
        .subject_key("summary")
        .realtime(true);
    for invalid in [
        summary.clone(),
        summary.clone().subject(Subject::of::<Shipment>()),
        summary.clone().subject(Value::Null),
        summary.subject(json!({"id": 7})).subject_key(" "),
    ] {
        let app = configure([Page::new("settings").content([invalid])]).create();
        app.get(PAGE).acting_as(&User(1)).await.assert_status(500);
    }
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
    let table = || {
        Table::new()
            .key("projects")
            .columns([TextColumn::new("name")])
            .records(|_, _| async { Ok(Vec::new()) })
    };
    let invalid: [Component; 9] = [
        Text::new("No key").realtime(true).into(),
        Text::new("No key")
            .realtime(|_: Context| async { panic!("evaluated at startup") })
            .into(),
        table().empty_state(summary.clone()).into(),
        summary.clone().schema([table()]).into(),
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
