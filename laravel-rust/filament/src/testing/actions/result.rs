use laravel::testing::MakesHttpRequests;
use laravel_core::lang::replace;
use serde_json::{Map, Value, json};

use super::super::Form;
use super::super::choice::choose;
use super::{Button, Identity, TestAction, TestPage, cancellation, validation_errors};

fn translate(translations: &Value, key: &str) -> String {
    translations[key]
        .as_str()
        .map_or_else(|| crate::localization::english(key), str::to_owned)
}

fn bulk_message(localization: &Value, unknown: bool, completed: usize, total: usize) -> String {
    let translations = &localization["translations"];
    if unknown {
        return translate(
            translations,
            "filament-tables::table.bulk_actions.feedback.unknown",
        );
    }

    let key = "filament-tables::table.bulk_actions.feedback.incomplete";
    let locale = if translations[key].is_string() {
        localization["pluralLocales"][key]
            .as_str()
            .or_else(|| localization["locale"].as_str())
            .unwrap_or("en")
    } else {
        "en"
    };
    replace(
        choose(&translate(translations, key), total, locale),
        &[
            ("completed", completed.to_string()),
            ("count", total.to_string()),
        ],
    )
}

#[derive(Debug, Default)]
pub(in crate::testing) struct ActionResult {
    pub path: Vec<Identity>,
    pub outcome: Option<String>,
    pub redirect: Option<String>,
    pub errors: Option<Map<String, Value>>,
    pub error_form: Option<String>,
    pub notifications: Vec<Value>,
}

impl ActionResult {
    pub(super) fn form_notification(&mut self, form: &Form, success: bool) {
        let (mut popup, status) = if success {
            (form.success_notification.clone(), "success")
        } else {
            (form.failure_notification.clone(), "danger")
        };
        if !popup.is_null() {
            if popup["status"].is_null() {
                popup["status"] = status.into();
            }
            self.notifications.push(popup);
        }
    }

    fn feedback(&mut self, props: &Value, result: &Value, outcome: &str, translations: &Value) {
        let translate = |key: &str| translate(translations, key);
        let message = result["message"]
            .as_str()
            .map(str::trim)
            .filter(|text| !text.is_empty());
        let notification = match outcome {
            "success" => {
                if result["replacement"].is_null() {
                    self.redirect = result["actionSuccess"]["redirectUrl"]
                        .as_str()
                        .or_else(|| props["successRedirectUrl"].as_str())
                        .map(str::to_owned);
                }
                if !result["actionSuccess"].is_null() {
                    return;
                }
                configured(props, "success", "success", None)
            }
            "partialSuccess" | "unknown" => {
                let key = if outcome == "unknown" {
                    "filament-actions::feedback.unknown"
                } else {
                    "filament-actions::feedback.partial_success"
                };
                let title = message.map_or_else(|| translate(key), str::to_owned);
                json!({"status":"warning", "title":title, "persistent":true})
            }
            "accepted"
                if result["requestId"]
                    .as_str()
                    .is_some_and(|id| !id.is_empty()) =>
            {
                json!({
                    "title": translate("filament-actions::status.notifications.accepted.title"),
                    "status": "info",
                    "body": translate("filament-actions::status.notifications.accepted.body"),
                })
            }
            "halt" | "failure" if message.is_some() => json!({"status":"danger", "title":message}),
            "failure" => configured(
                props,
                "failure",
                "danger",
                Some(&translate("filament-actions::feedback.failure")),
            ),
            _ => return,
        };
        if !notification["title"].is_null() {
            self.notifications.push(notification);
        }
    }
}

fn configured(props: &Value, kind: &str, status: &str, fallback: Option<&str>) -> Value {
    let mut popup = props[format!("{kind}Notification")].clone();
    if popup.is_null() {
        popup = json!({"title":props[format!("{kind}NotificationTitle")].as_str().or(fallback)});
    }
    if popup["status"].is_null() {
        popup["status"] = status.into();
    }
    popup
}

impl<C: MakesHttpRequests> TestPage<'_, C> {
    pub(super) fn record_action(&mut self, button: &Button, result: &Value, mounted: bool) {
        let action = &mut self.action;
        action.path = self
            .mounted
            .iter()
            .map(|dialog| dialog.button.identity.clone())
            .collect();
        if !mounted {
            action.path.push(button.identity.clone());
        }
        action.notifications = result["notifications"]
            .as_array()
            .cloned()
            .unwrap_or_default();
        let errors = validation_errors(result);
        let invalid = !errors.is_empty();
        action.errors = Some(errors);
        if invalid {
            if let Some(key) = &action.error_form {
                action.form_notification(&self.scope.forms[self.scope.form_index(key)], false);
            } else {
                action.error_form.clone_from(&button.identity.form);
            }
            return;
        }
        if !result["conflict"].is_null() || result["savedWithoutReload"] == true {
            return;
        }

        // The handler's return value lives under `result`, separate from the method outcome.
        let outcome = result["outcome"].as_str().unwrap_or("success");
        if matches!(outcome, "partialSuccess" | "unknown" | "accepted") {
            self.blocked
                .insert(action.path.iter().map(Identity::submission_key).collect());
        }
        action.outcome = Some(outcome.to_owned());
        let translations = &self.localization["translations"];
        // A submitter delegates feedback to the target form, not to the button.
        if button.submits()
            && let Some(key) = &action.error_form
        {
            let form = &self.scope.forms[self.scope.form_index(key)];
            match outcome {
                "success" => {
                    action.redirect = result["actionSuccess"]["redirectUrl"]
                        .as_str()
                        .map(str::to_owned);
                    action.form_notification(form, true);
                }
                "failure" => {
                    let message = result["message"].as_str().unwrap_or_default().trim();
                    if message.is_empty() && !form.failure_notification.is_null() {
                        action.form_notification(form, false);
                    } else {
                        action.feedback(&Value::Null, result, outcome, translations);
                    }
                }
                _ => {}
            }
            return;
        }
        // The form displays its own halt message inline.
        if !(mounted && button.modal["applyForm"].is_string() && outcome == "halt") {
            action.feedback(&button.props, result, outcome, translations);
        }
    }

    pub(super) async fn finish_action(
        &mut self,
        button: &Button,
        response: Option<Value>,
        mounted: bool,
    ) {
        let Some(mut result) = response else { return };
        if button.identity.bulk
            && result["outcome"].is_null()
            && let Some(records) = result["result"]["bulkResults"].as_array()
        {
            let total = records.len();
            let completed = records
                .iter()
                .filter(|record| record["status"] == "completed")
                .count();
            if total == 0 || completed < total {
                let unknown = records.iter().any(|record| record["status"] == "unknown");
                result["outcome"] = if unknown {
                    "unknown"
                } else if completed == 0 {
                    "failure"
                } else {
                    "partialSuccess"
                }
                .into();
                if result["message"].is_null() {
                    result["message"] =
                        bulk_message(&self.localization, unknown, completed, total).into();
                }
            }
        }
        self.record_action(button, &result, mounted);
        let Some(outcome) = self.action.outcome.as_deref() else {
            return;
        };
        let replacement = &result["replacement"];
        if let Some(table) = &button.identity.table
            && (mounted || !replacement.is_null())
        {
            let owner = if mounted {
                &self.mounted.last().unwrap().owner
            } else {
                &self.scope
            };
            if !table.is_current(owner) {
                if mounted {
                    self.scope = self.mounted.pop().unwrap().owner;
                }
                return;
            }
        }
        if outcome != "success" {
            if mounted && matches!(outcome, "cancel" | "accepted") {
                self.scope = self.mounted.pop().unwrap().owner;
            }
            return;
        }
        if mounted {
            let close = result["completion"]["close"]
                .as_bool()
                .unwrap_or(button.modal["closeAfterSubmit"] != false);
            if !close && replacement.is_null() {
                return;
            }
            self.scope = self.mounted.pop().unwrap().owner;
        }
        self.cancel_parents(&cancellation(&button.props["cancelParentActions"]));
        if let Some(name) = replacement["action"].as_str() {
            let prefix = button
                .identity
                .key
                .strip_suffix(&button.identity.name)
                .unwrap_or_default();
            let mut target = TestAction::new(format!("{prefix}{name}"));
            if let Some(table) = &button.identity.table {
                target = match &table.record {
                    Some(key) => target.table(key),
                    None if table.bulk => target.bulk(),
                    None => target.on_table(),
                };
            }
            if let Some(arguments) = replacement.get("arguments") {
                target = target.arguments(arguments.clone());
            }
            if let Some(next) = self.find_action(&target)
                && !next.hidden
                && next.props["disabled"] != true
                && next.modal.is_object()
            {
                self.check_available(&next, self.mounted.len());
                self.open_action(next).await;
            }
        }
    }
}

#[test]
fn bulk_feedback_chooses_by_total_and_the_locale_that_supplied_the_line() {
    let key = "filament-tables::table.bulk_actions.feedback.incomplete";
    let mut localization = json!({
        "locale": "ar-EG",
        "translations": {
            (key): "{1} One|[2,*] :completed of :count",
            "filament-tables::table.bulk_actions.feedback.unknown": "Check :count|:completed",
        },
    });
    assert_eq!(bulk_message(&localization, false, 0, 1), "One");
    assert_eq!(bulk_message(&localization, false, 1, 2), "1 of 2");
    assert_eq!(
        bulk_message(&localization, true, 1, 2),
        "Check :count|:completed"
    );

    localization["translations"][key] = "zero|one|two|few|many|other".into();
    assert_eq!(bulk_message(&localization, false, 1, 2), "two");
    localization["pluralLocales"][key] = "ru_RU".into();
    localization["translations"][key] = "one|few|many".into();
    assert_eq!(bulk_message(&localization, false, 1, 11), "many");
    assert_eq!(bulk_message(&localization, false, 1, 22), "few");
}
