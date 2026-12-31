//! Committed history, attribution and access to older entries.
#![cfg(feature = "database")]

mod common;

use std::any::type_name;
use std::sync::atomic::{AtomicBool, Ordering};

use filament::forms::{Form, TextInput};
use filament::history::{Change, Tracking, report_change};
use filament::persistence::ModelPersistence;
use filament::resources::{Attribute, Resource};
use filament::schemas::Timeline;
use filament::{Actor, History, Page, Panel, Realtime, Subject};
use laravel::auth::{self, RememberToken};
use laravel::broadcast::{self, BroadcastFake};
use laravel::config::broadcasting::Reverb;
use laravel::db::{self, col};
use laravel::hash::PasswordHash;
use laravel::model::{create, model};
use laravel::testing::prelude::*;
use serde_json::Value;

db::migrations!(fn migrations = "tests/fixtures/persistence");
db::migrations!(fn history_migrations = "tests/fixtures/history");

#[model(table = "persisted_articles")]
struct Article {
    id: u64,
    #[column("title")]
    headline: String,
    owner: String,
}

#[derive(Clone, auth::Authenticatable)]
struct User {
    id: u64,
    password: Option<PasswordHash>,
    remember_token: Option<RememberToken>,
}

fn user(id: u64) -> User {
    User {
        id,
        password: None,
        remember_token: None,
    }
}

#[test]
#[should_panic(expected = "unknown history field [titel]")]
fn rejects_unknown_fields_before_any_write() {
    let _ = History::new().observe::<Article>(Tracking::new().fields(["titel"]));
}

fn app() -> Application {
    let resource = Resource::<_, User>::new(Article::query)
        .slug("articles")
        .authorize_resource_using(|viewer: &User| viewer.id != 2)
        .authorize_record_using(|viewer: &User, record: &Article| {
            viewer.id != 3 && record.owner != "sealed"
        })
        .modify_query_using(|_, query| query.filter(Article::owner.ne("excluded")))
        .attributes([
            Attribute::new(Article::headline).readable(|viewer: &User| viewer.id != 4),
            Attribute::new("owner"),
        ]);
    let source = History::record::<Article, User>("articles")
        .authorize_using(|viewer: &User, _: &Article| viewer.id != 5);
    let timeline = Timeline::new().sources([source]).subject(
        Subject::of::<Article>().resolve_using(|_| async { Article::find_or_fail(1).await }),
    );
    let panel = Panel::new("admin")
        .resources([resource])
        .pages([Page::new("settings").content([timeline])]);
    let history = History::new()
        .observe::<Article>(Tracking::new().fields(["owner"]))
        .observe::<Article>(
            Tracking::new()
                .fields((Article::headline, "owner"))
                .without_values([Article::owner])
                .when(|record: &Article| record.headline != "skip"),
        );
    let tracking = history.tracking::<Article>().unwrap();
    assert_eq!(tracking.get_fields(), ["headline", "owner"]);
    assert_eq!(tracking.fields_without_values(), ["owner"]);
    common::configure([panel])
        .with_providers(|providers| {
            providers.add(history);
        })
        .with_migrations(migrations())
        .with_migrations(history_migrations())
        .create()
}

#[derive(db::FromRow)]
struct Entry {
    payload: String,
    occurred_at: String,
}

async fn stored() -> laravel::Result<Vec<Value>> {
    let rows = db::table("filament_history")
        .order_by(col("id").asc())
        .get::<Entry>()
        .await?;
    rows.into_iter()
        .map(|row| {
            assert!(!row.payload.contains("confidential"));
            assert_eq!(row.occurred_at.len(), 27);
            assert!(row.occurred_at.ends_with('Z'));
            Ok(serde_json::from_str(&row.payload)?)
        })
        .collect()
}

#[laravel::test]
async fn observed_changes_capture_metadata_before_commit_without_retaining_private_values()
-> laravel::Result<()> {
    app()
        .scope(async || {
            Box::pin(db::transaction(async |_| {
                let mut article = create!(Article {
                    headline: "First",
                    owner: "confidential"
                })
                .await?;
                let rolled_back = db::transaction(async |_| {
                    article.update().headline("Discarded").await?;
                    Err::<(), _>(laravel::abort(409))
                })
                .await;
                assert_eq!(rolled_back.unwrap_err().status(), 409);
                let buyer = user(7);
                Change::new("import")
                    .requested_by(&buyer)
                    .requested_by_guard("buyers")
                    .performed_by(Actor::agent("assistant"))
                    .group("batch")
                    .reason("Review")
                    .run(async || {
                        Change::new("manual")
                            .requested_by_guard("staff")
                            .requested_by(&buyer)
                            .performed_by(&buyer)
                            .run(async || article.update().headline("Edited").await)
                            .await?;
                        article.update().owner("confidential update").await
                    })
                    .await?;
                let persisted = Article::query()
                    .lock_for_update()
                    .find_or_fail(article.id)
                    .await?;
                let before = json!({"headline": persisted.headline, "owner": persisted.owner});
                article.headline = "confidential unsaved edit".to_owned();
                article.delete().await?;
                report_change(&persisted, before, json!({})).await?;
                assert_eq!(stored().await?, Vec::<Value>::new());
                Ok(())
            }))
            .await?;
            let rows = stored().await?;
            assert_eq!(rows.len(), 4);
            assert_eq!(
                rows[0]["fields"],
                json!([{"name":"headline", "after":"First"}, {"name":"owner"}])
            );
            assert_eq!(
                rows[1]["performedBy"],
                json!({"kind":"user", "name":"7", "type":type_name::<User>(), "guard":"web"})
            );
            assert_eq!(
                rows[1]["fields"],
                json!([{"name":"headline", "before":"First", "after":"Edited"}])
            );
            assert_eq!(rows[1]["requestedBy"]["guard"], "staff");
            assert_eq!(rows[2]["requestedBy"]["guard"], "buyers");
            assert_eq!(rows[2]["performedBy"]["kind"], "agent");
            assert_eq!(rows[2]["fields"], json!([{"name":"owner"}]));
            assert_eq!(rows[3]["source"], "model");
            assert_eq!(rows[3]["performedBy"], Value::Null);
            assert_eq!(
                rows[3]["fields"],
                json!([{"name":"headline", "before":"Edited"}, {"name":"owner"}])
            );
            Ok(())
        })
        .await
}

#[laravel::test]
async fn reports_distinguish_absence_null_and_empty_strings_and_skip_unchanged_fields()
-> laravel::Result<()> {
    app()
        .scope(async || {
            let mut article = create!(Article {
                headline: "skip",
                owner: "confidential"
            })
            .await?;
            report_change(&article, json!({}), json!({"headline":"skip"})).await?;
            let mut dirty = create!(Article {
                headline: "skip",
                owner: "confidential"
            })
            .await?;
            dirty.headline = "would bypass the tracking condition".to_owned();
            dirty.delete().await?;
            article.update().headline("published").quietly().await?;
            report_change(&article, json!({}), json!({"headline":null})).await?;
            report_change(&article, json!({"headline":null}), json!({"headline":""})).await?;
            report_change(&article, json!({"headline":""}), json!({"headline":""})).await?;
            let rows = stored().await?;
            assert_eq!(rows.len(), 2);
            assert_eq!(
                rows[0]["fields"],
                json!([{"name":"headline", "after":null}])
            );
            assert_eq!(
                rows[1]["fields"],
                json!([{"name":"headline", "before":null, "after":""}])
            );
            Ok(())
        })
        .await
}

async fn read(app: &Application, viewer: u64, arguments: Value) -> Value {
    app.post(common::PAGE)
        .acting_as(&user(viewer))
        .json(json!({"component":"timeline", "method":"getTimeline", "arguments":arguments}))
        .await
        .assert_ok()
        .json()["result"]["sources"]
        .clone()
}

#[laravel::test]
async fn older_and_focused_entries_recheck_the_current_scope_and_skip_invisible_changes()
-> laravel::Result<()> {
    let app = app();
    app.scope(async || {
        // The timeline reads article 1, and PostgreSQL and MySQL don't reuse rolled-back keys.
        let article = create!(Article {
            id: 1,
            headline: "First",
            owner: "confidential"
        })
        .await?;
        for index in 1..=101 {
            report_change(&article, json!({}), json!({"headline":index})).await?;
        }
        report_change(&article, json!({}), json!({"owner":"confidential"})).await?;
        db::table("filament_history")
            .update(db::values! { occurred_at: "2001-01-01T00:00:00.000000Z" })
            .await?;
        report_change(&article, json!({}), json!({"headline":"Latest"})).await?;
        Ok::<_, laravel::Error>(())
    })
    .await?;
    let first = read(&app, 1, json!({})).await;
    let cursor = first[0]["nextCursor"].as_str().unwrap();
    assert_eq!(first[0]["entries"].as_array().unwrap().len(), 50);
    assert_eq!(
        first[0]["entries"][0]["data"]["fields"][0]["after"],
        "Latest"
    );
    let older = json!({"cursors":{"history":cursor}});
    let focused = json!({"focus":{"source":"history", "id":first[0]["entries"][49]["id"]}});
    let next = read(&app, 1, older.clone()).await;
    assert_eq!(next[0]["entries"][0]["data"]["fields"][0]["after"], 49);
    let focus = read(&app, 1, focused.clone()).await;
    assert_eq!(focus[0]["entries"], json!([first[0]["entries"][49]]));
    let limited = read(&app, 4, json!({})).await;
    assert_ne!(first[0]["props"]["scope"], limited[0]["props"]["scope"]);
    assert_eq!(limited[0]["entries"].as_array().unwrap().len(), 2);
    assert_eq!(
        limited[0]["entries"][0]["data"]["fields"],
        json!([{"name":"owner"}])
    );
    assert_eq!(
        read(&app, 4, focused.clone()).await[0]["entries"],
        json!([])
    );
    for viewer in [2, 3, 5] {
        assert_eq!(read(&app, viewer, older.clone()).await, json!([]));
        assert_eq!(read(&app, viewer, focused.clone()).await, json!([]));
    }
    for owner in ["sealed", "excluded"] {
        app.scope(async || {
            Article::find_or_fail(1)
                .await?
                .update()
                .owner(owner)
                .await?;
            Ok::<_, laravel::Error>(())
        })
        .await?;
        assert_eq!(read(&app, 1, focused.clone()).await, json!([]));
    }
    Ok(())
}

#[laravel::test]
async fn a_panel_form_save_is_performed_by_the_signed_in_user() -> laravel::Result<()> {
    let form = Form::new("article")
        .subject(
            Subject::of::<Article>().resolve_using(|_| async { Article::find_or_fail(1).await }),
        )
        .persistence(
            ModelPersistence::<Article>::new()
                .authorize_using(|_, _| async { Ok(()) })
                .after_save(|_| async {
                    Article::find_or_fail(1)
                        .await?
                        .update()
                        .headline("After save")
                        .await?;
                    Ok(())
                }),
        )
        .schema([TextInput::new(Article::headline)]);
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(
                Panel::new("editor")
                    .can_access_panel::<User>(true)
                    .pages([Page::new("article").content([form])]),
            );
            providers.add(
                History::new().observe::<Article>(Tracking::new().fields([Article::headline])),
            );
        })
        .with_migrations(migrations())
        .with_migrations(history_migrations())
        .create();
    app.scope(async || {
        // The form reads article 1, and PostgreSQL and MySQL don't reuse rolled-back keys.
        create!(Article {
            id: 1,
            headline: "First",
            owner: "Ada"
        })
        .await
    })
    .await?;
    app.post("/editor/article")
        .acting_as(&user(7))
        .json(common::submit_to("article", json!({"title":"Edited"})))
        .await
        .assert_ok();
    app.scope(async || {
        Article::find_or_fail(1)
            .await?
            .update()
            .headline("Outside")
            .await?;
        Ok::<_, laravel::Error>(())
    })
    .await?;

    let entries = app.scope(stored).await?;
    assert_eq!(entries.len(), 4);
    assert_eq!(entries[1]["source"], "panel");
    assert_eq!(
        entries[1]["performedBy"],
        json!({"kind":"user", "name":"7", "guard":"web", "type":type_name::<User>()})
    );
    assert_eq!(
        entries[1]["fields"],
        json!([{"name":"headline", "before":"First", "after":"Edited"}])
    );
    for entry in &entries[2..] {
        assert_eq!(entry["source"], "model");
        assert_eq!(entry["performedBy"], Value::Null);
    }
    Ok(())
}

fn live_app(access: &'static AtomicBool) -> Application {
    let resource = Resource::<_, User>::new(Article::query)
        .slug("articles")
        .attributes([Attribute::new(Article::headline)]);
    let source = History::record::<Article, User>("articles")
        .realtime(true)
        .authorize_using(move |_: &User, _: &Article| access.load(Ordering::Relaxed));
    let timeline = Timeline::new().sources([source]).subject(
        Subject::of::<Article>().resolve_using(|_| async { Article::find_or_fail(1).await }),
    );
    let panel = Panel::new("admin")
        .resources([resource])
        .pages([Page::new("settings").content([timeline])]);
    common::configure([panel])
        .with_providers(|providers| {
            providers.add(
                History::new().observe::<Article>(Tracking::new().fields([Article::headline])),
            );
            providers.add(Realtime::new().observe::<Article>());
        })
        .with_config(|config, _| {
            config.broadcasting.default = "reverb".to_owned();
            config
                .broadcasting
                .add_connection("reverb", Reverb::new("app", "key", "secret"));
        })
        .with_migrations(migrations())
        .with_migrations(history_migrations())
        .create()
}

#[laravel::test]
async fn a_live_timeline_is_signalled_after_its_entries_are_stored_and_rechecks_the_viewer_on_every_join()
-> laravel::Result<()> {
    static ACCESS: AtomicBool = AtomicBool::new(true);
    let app = live_app(&ACCESS);
    let mut article = app
        .scope(async || {
            // The timeline reads article 1, and PostgreSQL and MySQL don't reuse rolled-back keys.
            create!(Article {
                id: 1,
                headline: "First",
                owner: "Ada"
            })
            .quietly()
            .await
        })
        .await?;
    let page = app
        .get(common::PAGE)
        .acting_as(&user(1))
        .await
        .assert_ok()
        .assert_inertia();
    let subscription = page
        .prop("page.schema.0.props.sources.0.props.realtime")
        .unwrap()
        .clone();
    let channel = subscription["channel"].as_str().unwrap().to_owned();
    let join = |scope: &Value| {
        common::call(
            "timeline",
            "history:authorizeRealtime",
            json!({"scope":scope, "socketId":"12.34"}),
            json!({}),
        )
    };
    app.post(common::PAGE)
        .acting_as(&user(1))
        .json(join(&subscription["scope"]))
        .await
        .assert_ok()
        .assert_json_path_where("result.auth", |auth: String| auth.starts_with("key:"));

    app.scope(async || {
        let signals = |broadcasts: &BroadcastFake| {
            broadcasts
                .broadcast_named("filament.subject.changed")
                .into_iter()
                .filter(|message| message.channels == [channel.as_str()])
                .count()
        };
        let broadcasts = broadcast::fake();
        Box::pin(db::transaction(async |_| {
            article.update().headline("Final").await?;
            broadcasts.assert_nothing_broadcasted();
            Ok(())
        }))
        .await?;
        // The model's own signal may arrive first, but the history signal follows its entry.
        assert_eq!(signals(&broadcasts), 2);
        assert_eq!(stored().await?.len(), 1);
        drop(broadcasts);

        // A manual report has no model event to signal it.
        let broadcasts = broadcast::fake();
        report_change(
            &article,
            json!({"headline":"Final"}),
            json!({"headline":"Imported"}),
        )
        .await?;
        assert_eq!(signals(&broadcasts), 1);
        assert_eq!(
            broadcasts.broadcast_named("filament.subject.changed").len(),
            1
        );
        assert_eq!(stored().await?.len(), 2);
        Ok::<_, laravel::Error>(())
    })
    .await?;

    app.post(common::PAGE)
        .acting_as(&user(2))
        .json(join(&subscription["scope"]))
        .await
        .assert_not_found();
    ACCESS.store(false, Ordering::Relaxed);
    let page = app
        .get(common::PAGE)
        .acting_as(&user(1))
        .await
        .assert_ok()
        .assert_inertia();
    assert_eq!(page.prop("page.schema.0.props.sources.0"), None);
    app.post(common::PAGE)
        .acting_as(&user(1))
        .json(join(&json!("any")))
        .await
        .assert_not_found();
    Ok(())
}
