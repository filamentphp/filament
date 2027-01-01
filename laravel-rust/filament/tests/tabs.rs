//! Schema tab keys, panel attributes, settings and deferred badge reads.

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::expression::{state, when};
use filament::forms::{Form, TextInput};
use filament::props::{Prop, Props};
use filament::schemas::{CustomComponent, Section, Tab, Tabs};
use filament::{Color, Context, Heroicon, HtmlString, IconPosition, Page, Panel};
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;

use crate::common::PAGE;

#[laravel::test]
async fn tabs_validate_keys_badge_values_and_server_side_timing_at_startup() {
    for (tab, problem) in [
        (Tab::default(), "a tab needs key() or a fixed label"),
        (Tab::new("!!!"), "a tab needs key() or a fixed label"),
        (
            Tab::new("Review").badge(true).lazy_loaded_badge(true),
            "a tab badge must be text or a number",
        ),
        (
            Tab::new("Original").label(|_: Context| async { Ok("Dynamic".to_owned()) }),
            "a tab needs key() or a fixed label",
        ),
        (
            Tab::new("Review").lazy_loaded_badge(state("mode").is("lazy")),
            "lazy_loaded_badge() does not accept an expression",
        ),
    ] {
        let error = common::app([Panel::new("admin")
            .pages([Page::new("settings").content([Tabs::default().tabs([tab])])])])
        .boot()
        .await
        .expect_err("invalid tab")
        .to_string();
        assert!(error.contains(problem), "{error}");
    }
}

#[laravel::test]
async fn final_labels_and_state_paths_supply_keys_and_replaced_settings_do_not_render() {
    let tabs = Tabs::new("Original")
        .state_path("account")
        .label("My Settings")
        .active_tab(2)
        .active_tab(1)
        .persist_tab_in_query_string_key("old")
        .persist_tab_in_query_string_history(true)
        .persist_tab_in_query_string()
        .contained(false)
        .contained(true)
        .tabs([Tab::new("Replaced")])
        .tabs(|_: Context| async {
            Ok([
                Tab::new("Résumé")
                    .state_path("cv")
                    .hidden_label(true)
                    .hidden_label(false)
                    .icon(Heroicon::User)
                    .without_icon()
                    .icon_position(IconPosition::After)
                    .without_icon_position()
                    .badge(1)
                    .badge_color(Color::Info)
                    .without_badge_color()
                    .badge_icon(Heroicon::User)
                    .without_badge_icon()
                    .badge_icon_position(IconPosition::After)
                    .without_badge_icon_position()
                    .badge_tooltip("Old")
                    .without_badge_tooltip()
                    .lazy_loaded_badge(true)
                    .lazy_loaded_badge(false),
                Tab::new("Old")
                    .key("explicit")
                    .without_label()
                    .badge("Old")
                    .without_badge(),
            ])
        });
    let app = common::form_app(
        Form::new("settings").schema([
            tabs,
            Tabs::default()
                .persist_tab_in_query_string()
                .persist_tab_in_query_string_history(true)
                .without_tab_in_query_string(),
            Tabs::default()
                .persist_tab_in_query_string_key("settings")
                .persist_tab_in_query_string_history(true),
        ]),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let groups = &page["props"]["page"]["schema"][0]["schema"];
    let group = &groups[0];
    assert_eq!(group["key"], "settings.my-settings::account::tabs");
    assert_eq!(
        group["props"],
        json!({"label":"My Settings", "tabQueryStringKey":"tab"})
    );
    assert_eq!(
        group["schema"][0]["key"],
        "settings.my-settings::account::tabs.resume::cv::tab"
    );
    assert_eq!(
        group["schema"][0]["props"],
        json!({"label":"Résumé", "badge":1})
    );
    assert_eq!(group["schema"][1]["props"], json!({"label":null}));
    assert_eq!(groups[1]["props"], json!({"label":null}));
    assert_eq!(
        groups[2]["props"],
        json!({"label":null, "tabQueryStringKey":"settings", "tabQueryStringHistory":true})
    );
}

#[laravel::test]
async fn dotted_tab_keys_and_panel_ids_are_independent_of_the_header_id() {
    let app = common::form_app(
        Form::new("settings").schema([Tabs::default().tabs([
            Tab::new("Home")
                .key("home.address")
                .id(|_: Context| async { Ok("<home> panel".to_owned()) })
                .extra_attributes([("id", "home-header")]),
            Tab::new("Work")
                .key("work.address")
                .id("replaced")
                .without_id(),
        ])]),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let tabs = &page["props"]["page"]["schema"][0]["schema"][0]["schema"];
    assert_eq!(tabs[0]["key"], "settings.home.address");
    assert_eq!(
        tabs[0]["props"],
        json!({
            "label":"Home", "tabKey":"home.address",
            "extraPanelAttributes":{"id":"homepanel"}, "extraAttributes":{"id":"home-header"}
        })
    );
    assert_eq!(
        tabs[1]["props"],
        json!({"label":"Work", "tabKey":"work.address"})
    );
}

#[laravel::test]
async fn deferred_badges_keep_their_scoped_expression_bindings() {
    let app = common::form_app(
        Form::new("settings").schema([Tabs::new("Account").state_path("account").tabs([
            Tab::new("Profile").schema([TextInput::new("name")]),
            Tab::new("Review")
                .badge(when(state("name").is_filled(), 1, 0))
                .badge_color(when(
                    state("name").is_filled(),
                    Color::Success,
                    Color::Warning,
                ))
                .lazy_loaded_badge(true),
        ])]),
    );
    let response = app
        .post(PAGE)
        .json(json!({
            "form":"settings", "component":"settings.account::account::tabs.review::tab",
            "method":"getBadge", "state":{"account.name":"Ada"}
        }))
        .await
        .assert_ok()
        .json();
    let result = &response["result"];
    assert_eq!(result["props"], json!({"badge":1, "badgeColor":"success"}));
    for name in ["badge", "badgeColor"] {
        assert_eq!(
            result["expressions"][name]["if"][0]["filled"]["state"],
            "account.name"
        );
    }
}

#[laravel::test]
async fn custom_component_methods_can_return_badge_props_with_scoped_expressions() {
    let summary = CustomComponent::new("summary", ()).key("summary").method(
        "getBadge",
        |context, _: IgnoredAny| async move {
            let badge: Prop<i32> = when(state("name").is_filled(), 1, 0).into();
            let props = Props::new().prop("badge", &badge, &context).await?;
            Ok(props.into_prepared())
        },
    );
    let app = common::form_app(
        Form::new("settings").schema([Section::new("Account")
            .key("account")
            .state_path("account")
            .schema((TextInput::new("name"), summary))]),
    );
    let response = app
        .post(PAGE)
        .json(json!({
            "form":"settings", "component":"settings.account.summary",
            "method":"getBadge", "state":{"account.name":"Ada"}
        }))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["result"],
        json!({
            "props": {"badge": 1},
            "expressions": {"badge": {"if": [
                {"filled": {"state": "account.name"}}, {"value": 1}, {"value": 0}
            ]}}
        })
    );
}

#[laravel::test]
async fn lazy_badge_reads_recheck_timing_and_share_one_resolved_value_between_isolated_callbacks() {
    let reads = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&reads);
    let tab = Tab::new(HtmlString::new("<b>Review</b>"))
        .key("review")
        .hidden_label(state("mode").is("compact"))
        .badge(move |_: Context| {
            let count = counter.fetch_add(1, Ordering::Relaxed);
            async move { Ok(count.into()) }
        })
        .badge_color(|context: Context, badge: Option<String>| async move {
            context.set("mode", "changed");
            Ok((badge.as_deref() == Some("0")).then_some(Color::Success))
        })
        .badge_icon(|_: Context, badge: Option<String>| async move {
            Ok(if badge.as_deref() == Some("0") {
                Heroicon::Check
            } else {
                Heroicon::Bell
            })
        })
        .badge_icon_position(|_: Context, badge: Option<String>| async move {
            Ok((badge.as_deref() == Some("0")).then_some(IconPosition::After))
        })
        .badge_tooltip(|context: Context, badge: Option<String>| async move {
            Ok(HtmlString::new(format!(
                "<b>{}</b>: {}",
                context.get_string("mode").unwrap(),
                badge.unwrap()
            )))
        })
        .lazy_loaded_badge(|context: Context| async move {
            Ok(context.request().header("x-eager").is_none())
        });
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("mode").default("compact"),
            Tabs::default()
                .active_tab(when(state("mode").is("compact"), 1_usize, 2))
                .tabs([tab]),
        )),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let tabs = &page["props"]["page"]["schema"][0]["schema"][1];
    assert!(tabs["expressions"]["activeTab"].is_object());
    let tab = &tabs["schema"][0];
    assert_eq!(tab["props"]["label"]["plain"], "Review");
    assert_eq!(tab["props"]["hiddenLabel"], true);
    assert!(tab["expressions"]["hiddenLabel"].is_object());
    assert_eq!(tab["props"]["lazyLoadedBadge"], true);

    let read = || {
        app.post(PAGE).json(json!({
            "form":"settings", "component":"settings.review", "method":"getBadge",
            "arguments":{"badge":"untrusted"}, "state":{"mode":"full"}
        }))
    };
    read().header("x-eager", "1").await.assert_status(404);
    assert_eq!(reads.load(Ordering::Relaxed), 0);
    assert_eq!(
        read().await.assert_ok().json()["result"],
        json!({"props": {
            "badge":0, "badgeColor":"success", "badgeIcon":Heroicon::Check.as_str(),
            "badgeIconPosition":"after", "badgeTooltip":"full: 0"
        }})
    );
    assert_eq!(reads.load(Ordering::Relaxed), 1);
}
