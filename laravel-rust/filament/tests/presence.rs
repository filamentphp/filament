//! Presence uses fresh account and field permissions, not browser-supplied identities or state.
#![cfg(feature = "database")]

mod common;
#[path = "common/user.rs"]
mod user;

use std::time::Duration;

use filament::forms::{Form, TextInput};
use filament::schemas::Presence;
use filament::{Context, Page, Panel, Subject};
use laravel::auth::Access;
use laravel::config::broadcasting::Reverb;
use laravel::model::{create, update};
use laravel::testing::prelude::*;
use laravel::{broadcast, db};
use serde_json::Value;

use user::User;

db::migrations!(fn migrations = "tests/fixtures/authentication");

const PAGE: &str = "/admin/projects";

fn app(page: Page) -> Application {
    user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(migrations())
        .with_config(|config, _| {
            config.broadcasting.default = "reverb".to_owned();
            config
                .broadcasting
                .add_connection("reverb", Reverb::new("app", "key", "secret"));
        })
        .with_providers(|providers| {
            providers.add(
                Panel::new("admin")
                    .login::<User>()
                    .can_access_panel(true)
                    .pages([page]),
            );
        })
        .create()
}

async fn member(name: &str) -> laravel::Result<User> {
    create!(User {
        name,
        email: format!("{name}@example.com"),
        password: "password"
    })
    .await
}

async fn check(_: Context, participant: User) -> laravel::Result<Access> {
    Ok((participant.membership == "member").into())
}

async fn session(app: &Application, user: &User) -> Value {
    let page = app
        .get(PAGE)
        .acting_as(user)
        .await
        .assert_ok()
        .assert_inertia();
    let subscription = page
        .prop("page.schema.0.schema.0.props.subscription")
        .expect("subscription");
    assert!(
        subscription["channel"]
            .as_str()
            .unwrap()
            .starts_with("private-filament.presence.")
    );
    json!({
        "form": "project", "component": "project.presence", "method": "filament:presence",
        "arguments": {"scope": subscription["scope"], "tab": format!("{:036x}", user.id)}, "state": {}
    })
}

#[laravel::test]
async fn participants_share_only_other_peoples_names_and_current_focus() -> laravel::Result<()> {
    let app = app(Page::new("projects").content([
        Form::new("project").schema((
            Presence::for_page().authorize_using(check),
            TextInput::new("title"),
        )),
        Form::new("create")
            .subject(Subject::of::<User>())
            .schema([TextInput::new("title")]),
    ]));
    app.scope(async || {
        let broadcasts = broadcast::fake();
        let users = [member("Ada").await?, member("Ben").await?];
        let sessions = [
            session(&app, &users[0]).await,
            session(&app, &users[1]).await,
        ];
        let mut grant = sessions[0].clone();
        grant["arguments"]["socketId"] = json!("12.34");
        app.post(PAGE)
            .acting_as(&users[1])
            .json(&grant)
            .await
            .assert_forbidden();
        let response = app.post(PAGE).acting_as(&users[0]).json(grant).await;
        assert!(response.assert_ok().json()["result"]["auth"].is_string());
        broadcasts.assert_nothing_broadcasted();

        let steps: Vec<Value> =
            serde_json::from_str(include_str!("../../../conformance/presence.json"))?;
        for step in steps {
            let index = usize::try_from(step["user"].as_u64().unwrap())? - 1;
            let mut request = sessions[index].clone();
            request["arguments"]["focus"] = step["focus"].clone();
            request["arguments"]["leave"] = step["leave"].clone();
            let response = app.post(PAGE).acting_as(&users[index]).json(request).await;
            assert_eq!(
                response.assert_ok().json(),
                json!({"result": step["expected"]})
            );
        }
        let signals = broadcasts.broadcast_named("filament.subject.changed");
        assert!(!signals.is_empty());
        for signal in signals {
            assert_eq!(signal.payload, json!({}));
            assert!(signal.channels[0].starts_with("private-filament.presence."));
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn page_leases_are_isolated_by_name_and_expire_per_tab() -> laravel::Result<()> {
    let app = app(Page::new("projects").content([
        Presence::for_page().authorize_using(check),
        Presence::for_page()
            .key("staff")
            .name("internal")
            .authorize_using(check),
    ]));
    app.scope(async || {
        let broadcasts = broadcast::fake();
        let ada = member("Ada").await?;
        let ben = member("Ben").await?;
        let request = async |user: &User, component: &str, index: usize| {
            let page = app
                .get(PAGE)
                .acting_as(user)
                .await
                .assert_ok()
                .assert_inertia();
            let scope = page
                .prop(&format!("page.schema.{index}.props.subscription.scope"))
                .unwrap();
            common::call(
                component,
                "filament:presence",
                json!({"scope":scope, "tab":"abcdefabcdefabcdefabcdefabcdefabcdef"}),
                json!({}),
            )
        };
        let join = request(&ada, "presence", 0).await;
        let read = request(&ben, "presence", 0).await;
        let staff = request(&ben, "staff", 1).await;
        app.freeze_second();
        for _ in 0..2 {
            app.post(PAGE).acting_as(&ada).json(&join).await.assert_ok();
        }
        assert_eq!(
            broadcasts.broadcast_named("filament.subject.changed").len(),
            1
        );
        app.post(PAGE)
            .acting_as(&ben)
            .json(staff)
            .await
            .assert_ok()
            .assert_json_path("result", json!([]));
        app.travel(Duration::from_secs(29));
        app.post(PAGE)
            .acting_as(&ben)
            .json(&read)
            .await
            .assert_ok()
            .assert_json_path("result.0.name", "Ada");
        app.travel(Duration::from_secs(1));
        app.post(PAGE)
            .acting_as(&ben)
            .json(read)
            .await
            .assert_ok()
            .assert_json_path("result", json!([]));
        Ok(())
    })
    .await
}

#[laravel::test]
async fn record_presence_rechecks_the_viewers_fields_and_revoked_participants()
-> laravel::Result<()> {
    let subject = |name: &'static str| {
        Subject::of::<User>().resolve_using(move |context| async move {
            context
                .new_query::<User>()?
                .filter(User::name.eq(name))
                .first_or_fail()
                .await
        })
    };
    let app = app(Page::new("projects").content((
        Form::new("project").subject(subject("Ada")).schema((
            Presence::for_record::<User>()
                .name("internal")
                .authorize_using(check),
            TextInput::new("private").hidden(|context: Context| async move {
                Ok(context
                    .request()
                    .user::<User>()
                    .await?
                    .is_some_and(|user| user.name == "Ben"))
            }),
            TextInput::new("title"),
        )),
        Form::new("other")
            .subject(subject("Ben"))
            .schema([TextInput::new("title")]),
    )));
    app.scope(async || {
        let _broadcasts = broadcast::fake();
        let mut ada = member("Ada").await?;
        let ben = member("Ben").await?;
        let mut request = session(&app, &ada).await;
        let read = session(&app, &ben).await;
        for (form, path) in [
            ("project", "private"),
            ("other", "title"),
            ("project", "title"),
        ] {
            let field = json!({"form": form, "path": path});
            request["arguments"]["focus"] = field.clone();
            app.post(PAGE)
                .acting_as(&ada)
                .json(&request)
                .await
                .assert_ok();
            let fields = if form == "project" && path == "title" {
                vec![field]
            } else {
                vec![]
            };
            let response = app.post(PAGE).acting_as(&ben).json(&read).await;
            assert_eq!(
                response.assert_ok().json(),
                json!({"result": [{"name":"Ada", "fields": fields}]})
            );
        }
        update!(ada {
            membership: "inactive"
        })
        .await?;
        app.post(PAGE)
            .acting_as(&ben)
            .json(read)
            .await
            .assert_ok()
            .assert_json_path("result", json!([]));
        app.post(PAGE)
            .acting_as(&ada)
            .json(request)
            .await
            .assert_forbidden();
        app.get(PAGE)
            .acting_as(&ada)
            .await
            .assert_ok()
            .assert_inertia()
            .missing("page.schema.0.schema.0.props.subscription");
        Ok(())
    })
    .await
}
