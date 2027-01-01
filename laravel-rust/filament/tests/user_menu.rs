//! The signed-in user's menu: its items, name, avatar and position.
#![cfg(feature = "database")]

use crate::common;

use filament::actions::Action;
use filament::schemas::Method;
use filament::{Context, Panel, ThemeMode, UserMenuPosition};
use laravel::auth::{Authenticatable, RememberToken};
use laravel::foundation::ApplicationBuilder;
use laravel::hash::PasswordHash;
use laravel::model::{Users, model};
use laravel::testing::prelude::*;
use serde_json::Value;

#[model]
#[derive(Default, Authenticatable)]
struct Member {
    id: u64,
    name: String,
    email: String,
    avatar_url: Option<String>,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

fn asha() -> Member {
    Member {
        id: 1,
        name: "Asha".to_owned(),
        email: "asha@example.com".to_owned(),
        ..Default::default()
    }
}

fn configure() -> ApplicationBuilder {
    common::configure([]).with_auth(|auth, _| {
        auth.session::<Users<Member>>();
    })
}

fn app(panels: impl IntoIterator<Item = Panel<Member>> + 'static) -> Application {
    configure()
        .with_providers(|providers| {
            for panel in panels {
                providers.add(panel);
            }
        })
        .create()
}

async fn menu(app: &Application, path: &str, member: &Member) -> Value {
    app.get(path)
        .acting_as(member)
        .await
        .assert_ok()
        .assert_inertia()
        .prop("panel")
        .unwrap()
        .get("userMenu")
        .cloned()
        .unwrap_or(Value::Null)
}

fn keys(items: &Value) -> Value {
    items
        .as_array()
        .unwrap()
        .iter()
        .map(|item| item["key"].clone())
        .collect()
}

#[laravel::test]
async fn user_menu_items_are_grouped_sorted_and_hidden_around_the_profile_and_sign_out_links()
-> laravel::Result<()> {
    let cases: Value = serde_json::from_str(include_str!("../../../conformance/user-menu.json"))?;
    let app = app([Panel::new("staff")
        .login::<Member>()
        .can_access_panel(true)
        .profile((Member::name, Member::email))
        .user_menu_items([
            vec![
                Action::new("terms").url("/terms").sort(2),
                Action::new("hidden")
                    .url("/hidden")
                    .hidden(|_| async { Ok(true) }),
                Action::new("help").url("/help"),
            ],
            vec![
                Action::new("settings")
                    .url("/settings")
                    .sort(|_| async { Ok(-2) }),
            ],
        ])
        .user_menu_items([Action::new("lock").url("/lock").post_to_url(true)])
        .user_menu_items([Action::logout().label("Leave")])]);

    let dashboard = menu(&app, "/staff/dashboard", &asha()).await;
    assert_eq!(dashboard["name"], cases["name"]);
    assert!(dashboard.get("avatarUrl").is_none());
    assert!(dashboard.get("position").is_none());
    assert_eq!(keys(&dashboard["before"]), cases["before"]);
    let groups: Value = dashboard["groups"]
        .as_array()
        .unwrap()
        .iter()
        .map(keys)
        .collect();
    assert_eq!(groups, cases["groups"]);
    let logout = &dashboard["groups"].as_array().unwrap().last().unwrap()[1]["props"];
    for (name, value) in cases["logout"].as_object().unwrap() {
        assert_eq!(&logout[name], value, "{name}");
    }

    let profile = menu(&app, "/staff/profile", &asha()).await;
    assert_eq!(keys(&profile["before"]), json!(["settings"]));
    Ok(())
}

#[laravel::test]
async fn the_user_menu_names_the_user_from_their_model_or_a_chosen_name_and_avatar() {
    let app = app([
        Panel::new("staff")
            .can_access_panel::<Member>(true)
            .profile((Member::name, Member::email)),
        Panel::new("custom")
            .can_access_panel::<Member>(true)
            .profile((Member::name, Member::email))
            .user_name_using(|member: &Member| format!("{} Patel", member.name))
            .user_avatar_url_using(|_: &Member| Some("/avatars/custom.png".to_owned())),
        Panel::new("plain")
            .can_access_panel::<Member>(true)
            .user_avatar_url_using(|_: &Member| Some(String::new())),
    ]);
    let mut member = asha();

    let staff = menu(&app, "/staff/dashboard", &member).await;
    assert_eq!(staff["name"], "Asha");
    assert!(staff.get("avatarUrl").is_none());
    assert_eq!(
        menu(&app, "/plain/dashboard", &member).await,
        json!({"name":"1", "before":[], "themeSwitcher":{"defaultThemeMode":"system"}, "groups":[]})
    );

    member.avatar_url = Some("/avatars/asha.png".to_owned());
    assert_eq!(
        menu(&app, "/staff/dashboard", &member).await["avatarUrl"],
        "/avatars/asha.png"
    );
    member.name = String::new();
    assert_eq!(
        menu(&app, "/staff/dashboard", &member).await["name"],
        "asha@example.com"
    );

    member.name = "Asha".to_owned();
    let custom = menu(&app, "/custom/dashboard", &member).await;
    assert_eq!(custom["name"], "Asha Patel");
    assert_eq!(custom["avatarUrl"], "/avatars/custom.png");
}

#[laravel::test]
async fn the_user_menu_is_hidden_from_guests_and_when_disabled_and_can_move_to_the_sidebar() {
    let app = app([Panel::new("staff")
        .login::<Member>()
        .can_access_panel(true)
        .profile((Member::name, Member::email))
        .user_menu_position(UserMenuPosition::Sidebar)
        .user_menu(
            |context: Context| async move { Ok(context.request().header("Hide").is_none()) },
        )]);

    assert_eq!(
        menu(&app, "/staff/dashboard", &asha()).await["position"],
        "sidebar"
    );
    assert!(
        menu(&app, "/staff/profile", &asha())
            .await
            .get("position")
            .is_none()
    );
    app.get("/staff/dashboard")
        .acting_as(&asha())
        .header("Hide", "yes")
        .await
        .assert_ok()
        .assert_inertia()
        .missing("panel.userMenu");
    app.get("/staff/login")
        .await
        .assert_ok()
        .assert_inertia()
        .missing("panel.userMenu");
}

#[laravel::test]
async fn the_user_menu_only_accepts_url_actions_without_a_modal_at_boot() {
    let cases: [(Action, &str); 6] = [
        (
            Action::new("archive").action(Method::write(|_, _: Value| async { Ok(()) })),
            "URL action",
        ),
        (Action::logout().submit(), "URL action"),
        (Action::profile().requires_confirmation(true), "URL action"),
        (Action::logout().url(" "), "URL action"),
        (Action::new("help"), "URL action"),
        (Action::new("").url("/sign-out"), "an action needs a key"),
    ];
    for (action, message) in cases {
        let error = configure()
            .with_providers(move |providers| {
                providers.add(
                    Panel::new("staff")
                        .login::<Member>()
                        .can_access_panel(true)
                        .user_menu_items([action]),
                );
            })
            .create()
            .boot()
            .await
            .expect_err("unsupported user menu item")
            .to_string();
        assert!(error.contains(message), "{error}");
        if message == "URL action" {
            assert!(
                error.contains("panel \"staff\", user_menu_items()"),
                "{error}"
            );
        }
    }
}

#[laravel::test]
async fn the_user_menu_offers_the_theme_switcher_only_for_a_choice() {
    let cases: Value =
        serde_json::from_str(include_str!("../../../conformance/theme-mode.json")).unwrap();
    let cases = cases.as_array().unwrap();
    let app = app(cases
        .iter()
        .enumerate()
        .map(|(index, case)| {
            let settings = &case["panel"];
            let mut panel = Panel::new(format!("case{index}"))
                .can_access_panel::<Member>(true)
                .dark_mode(settings["darkMode"].as_bool().unwrap_or(true))
                .dark_mode_forced(settings["darkModeForced"].as_bool().unwrap_or(false))
                .theme_switcher(settings["themeSwitcher"].as_bool().unwrap_or(true))
                .user_menu(settings["userMenu"].as_bool().unwrap_or(true));
            if let Some(mode) = settings.get("defaultThemeMode") {
                panel = panel
                    .default_theme_mode(serde_json::from_value::<ThemeMode>(mode.clone()).unwrap());
            }
            panel
        })
        .collect::<Vec<_>>());

    for (index, case) in cases.iter().enumerate() {
        let path = format!("/case{index}/dashboard");
        let menu = menu(&app, &path, &asha()).await;
        let expected = case["themeMode"]["switcher"]
            .as_bool()
            .unwrap()
            .then(|| json!({"defaultThemeMode": case["themeMode"]["mode"]}));
        assert_eq!(
            menu.get("themeSwitcher").cloned(),
            expected,
            "{}",
            case["name"]
        );

        // What the `<head>` script applies, which the shared test root view writes out.
        let response = app.get(&path).acting_as(&asha()).await;
        response.assert_ok();
        let view_data = common::view_data(&response);
        let mut expected = case["themeMode"].clone();
        expected["panel"] = json!(format!("case{index}"));
        assert_eq!(
            view_data["filament"]["theme_mode"], expected,
            "{}",
            case["name"]
        );
    }
}
