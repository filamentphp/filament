//! Notification buttons, and the page actions they run.

use crate::common;

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};

use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::TextInput;
use filament::notifications::Notification;
use filament::schemas::{Method, Section};
use filament::{Color, Context, Page, Panel};
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;
use serde_json::{Value, json};

/// An app whose `reports` page sends `notification` from its `send` action, returning the error
/// message instead when sending fails.
fn sender(notification: Notification) -> laravel::Application {
    common::app([
        Panel::new("admin").pages([Page::new("reports").content([Action::new("send").action(
            Method::write(move |context: Context, _: IgnoredAny| {
                let notification = notification.clone();
                async move {
                    Ok(match notification.send(context.request()).await {
                        Ok(()) => Value::Null,
                        Err(error) => Value::String(error.to_string()),
                    })
                }
            }),
        )])]),
    ])
}

async fn send(notification: Notification) -> Value {
    sender(notification)
        .post("/admin/reports")
        .json(common::call("send", "action", json!({}), json!({})))
        .await
        .assert_ok()
        .json()
}

fn notification_action(component: &str) -> Value {
    json!({ "component": component, "method": "filament:notificationAction" })
}

#[laravel::test]
async fn sends_buttons_that_open_urls_dispatch_events_and_run_page_actions() {
    let response = send(
        Notification::new().title("Order shipped").actions([
            Action::new("view")
                .button()
                .url("/admin/orders/5")
                .open_url_in_new_tab(true)
                .mark_as_read(true),
            Action::new("unship")
                .color(Color::Gray)
                .page("/admin/orders/5")
                .close(),
            Action::new("track")
                .close()
                .dispatch("trackOrder")
                .dispatch_data(json!({"order": 5})),
            Action::new("secret").url("/admin/secret").hidden(true),
            Action::new("audit").url("/admin/audit").authorize(false),
        ]),
    )
    .await;

    assert_eq!(response["result"], Value::Null);
    assert_eq!(
        response["notifications"][0]["actions"],
        json!([
            {"name": "view", "label": "View", "disabled": false, "trigger": "button", "size": "sm", "url": "/admin/orders/5", "markAsRead": true, "openUrlInNewTab": true},
            {"name": "unship", "label": "Unship", "color": "gray", "disabled": false, "trigger": "link", "size": "sm", "page": {"url": "/admin/orders/5", "action": "unship"}, "close": true},
            {"name": "track", "label": "Track", "disabled": false, "trigger": "link", "size": "sm", "dispatch": {"event": "trackOrder", "data": {"order": 5}}, "close": true},
        ])
    );
}

#[laravel::test]
async fn omits_the_data_of_an_event_without_any_and_the_actions_of_a_notification_without_buttons()
{
    let response = send(
        Notification::new()
            .title("Saved")
            .actions([Action::new("refresh").dispatch("refreshOrders")]),
    )
    .await;
    assert_eq!(
        response["notifications"][0]["actions"][0]["dispatch"],
        json!({"event": "refreshOrders"})
    );

    let response = send(
        Notification::new()
            .title("Saved")
            .actions([Action::new("view").url("/admin").hidden(true)]),
    )
    .await;
    assert!(response["notifications"][0].get("actions").is_none());
}

#[laravel::test]
async fn refuses_buttons_that_would_carry_code_or_open_a_modal() {
    let buttons = [
        Action::new("undo").action(Method::write(|_, _: IgnoredAny| async { Ok(()) })),
        Action::new("undo")
            .page("/admin/posts")
            .requires_confirmation(true),
        Action::new("undo").schema([TextInput::new("reason")]),
        Action::new("undo").url(when(
            state("archived").is(true),
            "/admin/archive",
            "/admin/posts",
        )),
    ];
    for button in buttons {
        let response = send(Notification::new().title("Saved").actions([button])).await;
        let error = response["result"].as_str().expect("an error");
        assert!(error.contains("notification button \"undo\""), "{error}");
        assert!(response.get("notifications").is_none());
    }
}

#[laravel::test]
async fn refuses_duplicate_names_and_contradictory_read_states() {
    let response = send(
        Notification::new()
            .title("Saved")
            .actions([Action::new("view"), Action::new("view")]),
    )
    .await;
    assert!(
        response["result"]
            .as_str()
            .unwrap()
            .contains("more than one button named \"view\"")
    );

    let response = send(
        Notification::new()
            .title("Saved")
            .actions([Action::new("view").mark_as_read(true).mark_as_unread(true)]),
    )
    .await;
    assert!(
        response["result"]
            .as_str()
            .unwrap()
            .contains("both read and unread")
    );

    let response = send(
        Notification::new()
            .title("Saved")
            .actions([Action::new("view")
                .url("/admin")
                .dispatch_data(json!({"order": 5}))]),
    )
    .await;
    assert!(
        response["result"]
            .as_str()
            .unwrap()
            .contains("sets event data without dispatch()")
    );
}

#[laravel::test]
async fn keeps_notification_only_settings_out_of_schemas() {
    let actions = [
        Action::new("undo").page("/admin/posts"),
        Action::new("undo").dispatch("undone"),
        Action::new("undo")
            .url("/admin")
            .dispatch_data(json!({"order": 5})),
        Action::new("undo").url("/admin").mark_as_read(true),
        Action::new("undo").url("/admin").close(),
    ];
    for action in actions {
        let error =
            common::configure([Panel::new("admin").pages([Page::new("posts").content([action])])])
                .create()
                .boot()
                .await
                .expect_err("notification-only settings fail at boot")
                .to_string();
        assert!(error.contains("notification"), "{error}");
    }
}

#[laravel::test]
async fn runs_a_page_action_from_a_notification_button_with_the_pages_own_access_checks() {
    let runs = Arc::new(Mutex::new(Vec::new()));
    let allowed = Arc::new(AtomicBool::new(true));
    let run = |name: &'static str, result: Value| {
        let runs = Arc::clone(&runs);
        Method::write(move |_, _: IgnoredAny| {
            runs.lock().unwrap().push(name);
            let result = result.clone();
            async move { Ok(result) }
        })
    };
    let visible = Arc::clone(&allowed);
    let app = common::app([Panel::new("admin").pages([Page::new("orders")
        .header_actions([
            Action::new("unship")
                .visible(move |_| {
                    let allowed = visible.load(Ordering::SeqCst);
                    async move { Ok(allowed) }
                })
                .action(run("unship", json!("Unshipped")))
                .success_notification_title("Order unshipped")
                .success_redirect_url("/admin/orders?unshipped=1"),
            Action::new("cancel")
                .requires_confirmation(true)
                .action(run("cancel", Value::Null)),
        ])
        .content([Section::new("Archive").schema([Action::new("archive")
            .hidden_trigger(true)
            .action(run("archive", Value::Null))])])])]);

    let response = app
        .post("/admin/orders")
        .json(notification_action("unship"))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response,
        json!({
            "result": "Unshipped",
            "feedback": {"successNotificationTitle": "Order unshipped", "successRedirectUrl": "/admin/orders?unshipped=1"},
        })
    );
    app.post("/admin/orders")
        .json(notification_action("headerActions.unship"))
        .await
        .assert_ok();

    // The button only names the action. The page decides who may run it now.
    allowed.store(false, Ordering::SeqCst);
    app.post("/admin/orders")
        .json(notification_action("unship"))
        .await
        .assert_not_found();

    for missing in ["cancel", "missing"] {
        app.post("/admin/orders")
            .json(notification_action(missing))
            .await
            .assert_not_found();
    }
    app.post("/admin/orders")
        .json(notification_action("archive"))
        .await
        .assert_ok();

    assert_eq!(*runs.lock().unwrap(), ["unship", "unship", "archive"]);

    app.get("/admin/orders")
        .header("x-inertia", "true")
        .await
        .assert_ok()
        .assert_json_path("props.page.schema.0.schema.0.props.hiddenTrigger", true);
}

#[laravel::test]
async fn refuses_an_action_name_that_more_than_one_action_on_the_page_uses() {
    let refresh =
        || Action::new("refresh").action(Method::write(|_, _: IgnoredAny| async { Ok(()) }));
    let app = common::app([Panel::new("admin").pages([Page::new("orders")
        .header_actions([refresh()])
        .content([Section::new("Totals").key("totals").schema([refresh()])])])]);

    app.post("/admin/orders")
        .json(notification_action("refresh"))
        .await
        .assert_not_found();
    app.post("/admin/orders")
        .json(notification_action("headerActions.refresh"))
        .await
        .assert_ok();
}
