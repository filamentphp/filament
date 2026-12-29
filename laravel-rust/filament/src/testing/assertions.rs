use laravel::testing::MakesHttpRequests;
use serde::Serialize;
use serde_json::{Map, Value};

use super::{ActionPath, Form, TestAction, TestPage};
use crate::Color;
use crate::notifications::Notification;

/// A popup title or the complete notification, ignoring its ID.
#[derive(Debug)]
pub struct TestNotification(Value);

impl TestNotification {
    fn matches(&self, sent: &Value) -> bool {
        if self.0.is_string() {
            return self.0 == sent["title"];
        }
        let mut popup = sent.clone();
        popup.as_object_mut().expect("popup").remove("id");
        self.0 == popup
    }
}

impl From<Notification> for TestNotification {
    fn from(notification: Notification) -> Self {
        let mut popup = notification.popup().expect("valid popup");
        popup.as_object_mut().unwrap().remove("id");
        Self(popup)
    }
}

impl From<&str> for TestNotification {
    fn from(title: &str) -> Self {
        Self(title.into())
    }
}

impl From<String> for TestNotification {
    fn from(title: String) -> Self {
        Self(title.into())
    }
}

#[expect(
    clippy::return_self_not_must_use,
    reason = "assertions can end a chain"
)]
#[expect(
    clippy::missing_panics_doc,
    reason = "TestPage documents the shared failure behavior of its assertions"
)]
impl<C: MakesHttpRequests> TestPage<'_, C> {
    /// Asserts that an action exists in the current page or dialog, even if hidden.
    pub fn assert_action_exists(self, action: impl Into<TestAction>) -> Self {
        self.assert_action_exists_using(action, |_| true)
    }

    /// Checks an action's rendered properties after applying expressions.
    pub fn assert_action_exists_using(
        self,
        action: impl Into<TestAction>,
        check: impl FnOnce(&Value) -> bool,
    ) -> Self {
        let target = action.into();
        assert!(
            self.find_action(&target)
                .is_some_and(|button| check(&button.props)),
            "no matching action [{}] on [{}]",
            target.name,
            self.url
        );
        self
    }

    /// Asserts that an action is absent, not just hidden.
    pub fn assert_action_does_not_exist(self, action: impl Into<TestAction>) -> Self {
        self.assert_action_does_not_exist_using(action, |_| true)
    }

    /// Asserts that no matching action satisfies the predicate.
    pub fn assert_action_does_not_exist_using(
        self,
        action: impl Into<TestAction>,
        check: impl FnOnce(&Value) -> bool,
    ) -> Self {
        let target = action.into();
        assert!(
            !self
                .find_action(&target)
                .is_some_and(|button| check(&button.props)),
            "unexpected action [{}] on [{}]",
            target.name,
            self.url
        );
        self
    }

    fn property(
        self,
        action: impl Into<TestAction>,
        key: &str,
        expected: impl Serialize,
        matches: bool,
    ) -> Self {
        let target = action.into();
        let expected = serde_json::to_value(expected).expect("rendered action property");
        let button = self
            .find_action(&target)
            .unwrap_or_else(|| panic!("action [{}] not found", target.name));
        let actual = if key == "hidden" {
            Value::Bool(button.hidden || button.props["hiddenTrigger"] == true)
        } else {
            assert!(
                button
                    .props
                    .as_object()
                    .is_some_and(|props| !props.is_empty()),
                "no rendered properties for [{}]",
                button.identity.key
            );
            button.props.get(key).cloned().unwrap_or_else(|| {
                if expected.is_boolean() {
                    Value::Bool(false)
                } else {
                    Value::Null
                }
            })
        };
        assert_eq!(
            actual == expected,
            matches,
            "unexpected [{key}] on action [{}]: {actual}, compared with {expected}",
            button.identity.key
        );
        self
    }

    /// Asserts that the trigger and its ancestors are visible.
    pub fn assert_action_visible(self, action: impl Into<TestAction>) -> Self {
        self.property(action, "hidden", false, true)
    }

    /// Asserts that the trigger or an ancestor is hidden.
    pub fn assert_action_hidden(self, action: impl Into<TestAction>) -> Self {
        self.property(action, "hidden", true, true)
    }

    /// Asserts that the action is enabled.
    pub fn assert_action_enabled(self, action: impl Into<TestAction>) -> Self {
        self.property(action, "disabled", false, true)
    }

    /// Asserts that the action is disabled.
    pub fn assert_action_disabled(self, action: impl Into<TestAction>) -> Self {
        self.property(action, "disabled", true, true)
    }

    /// Asserts the rendered label.
    pub fn assert_action_has_label(self, action: impl Into<TestAction>, label: &str) -> Self {
        self.property(action, "label", label, true)
    }

    /// Rules out a label.
    pub fn assert_action_does_not_have_label(
        self,
        action: impl Into<TestAction>,
        label: &str,
    ) -> Self {
        self.property(action, "label", label, false)
    }

    /// Asserts the rendered icon.
    pub fn assert_action_has_icon(
        self,
        action: impl Into<TestAction>,
        icon: impl Into<String>,
    ) -> Self {
        self.property(action, "icon", icon.into(), true)
    }

    /// Rules out an icon.
    pub fn assert_action_does_not_have_icon(
        self,
        action: impl Into<TestAction>,
        icon: impl Into<String>,
    ) -> Self {
        self.property(action, "icon", icon.into(), false)
    }

    /// Asserts the rendered color.
    pub fn assert_action_has_color(self, action: impl Into<TestAction>, color: Color) -> Self {
        self.property(action, "color", color, true)
    }

    /// Rules out a color.
    pub fn assert_action_does_not_have_color(
        self,
        action: impl Into<TestAction>,
        color: Color,
    ) -> Self {
        self.property(action, "color", color, false)
    }

    /// Asserts the action's URL.
    pub fn assert_action_has_url(self, action: impl Into<TestAction>, url: &str) -> Self {
        self.property(action, "url", url, true)
    }

    /// Rules out a URL.
    pub fn assert_action_does_not_have_url(self, action: impl Into<TestAction>, url: &str) -> Self {
        self.property(action, "url", url, false)
    }

    /// Asserts that the action opens its URL in a new tab.
    pub fn assert_action_should_open_url_in_new_tab(self, action: impl Into<TestAction>) -> Self {
        self.property(action, "openUrlInNewTab", true, true)
    }

    /// Asserts that the action doesn't open a new tab.
    pub fn assert_action_should_not_open_url_in_new_tab(
        self,
        action: impl Into<TestAction>,
    ) -> Self {
        self.property(action, "openUrlInNewTab", false, true)
    }

    /// Checks the current dialog and any supplied ancestors or arguments.
    pub fn assert_action_mounted(self, action: impl Into<ActionPath>) -> Self {
        let path = action.into();
        assert!(
            path.matches(self.mounted.iter().map(|dialog| &dialog.button.identity)),
            "expected mounted action {path:?}"
        );
        self
    }

    /// Rules out a specific mounted path.
    pub fn assert_action_not_mounted(self, action: impl Into<ActionPath>) -> Self {
        let path = action.into();
        assert!(
            !path.matches(self.mounted.iter().map(|dialog| &dialog.button.identity)),
            "unexpected mounted action {path:?}"
        );
        self
    }

    /// Asserts that at least one action dialog is open.
    pub fn assert_any_action_mounted(self) -> Self {
        assert!(!self.mounted.is_empty(), "no action is mounted");
        self
    }

    /// Asserts that no action dialog is open.
    pub fn assert_no_action_mounted(self) -> Self {
        assert!(self.mounted.is_empty(), "an action is still mounted");
        self
    }

    /// Checks the outcome reported by the last action, not the handler's return value.
    pub fn assert_action_outcome(self, outcome: &str) -> Self {
        assert_eq!(
            self.action.outcome.as_deref(),
            Some(outcome),
            "unexpected action outcome"
        );
        self
    }

    /// Asserts that this action reported a halt, not merely that its dialog stayed open.
    pub fn assert_action_halted(self, action: impl Into<ActionPath>) -> Self {
        let path = action.into();
        assert!(
            path.matches(self.action.path.iter()),
            "expected a different action: {path:?}"
        );
        self.assert_action_outcome("halt")
    }

    fn action_errors(&self) -> &Map<String, Value> {
        self.action.errors.as_ref().expect("no action response")
    }

    fn action_form(&self) -> Option<&Form> {
        let key = self.action.error_form.as_ref()?;
        // A confirmation can report validation errors from the form that opened it.
        self.scope
            .forms
            .iter()
            .chain(
                self.mounted
                    .last()
                    .into_iter()
                    .flat_map(|dialog| &dialog.owner.forms),
            )
            .find(|form| form.key == *key)
    }

    /// Checks any error, field names or exact messages like [`Self::assert_has_form_errors`].
    #[expect(
        clippy::needless_pass_by_value,
        reason = "callers pass json!() literals"
    )]
    pub fn assert_has_action_errors(self, keys: Value) -> Self {
        assert!(
            !self.action_errors().is_empty(),
            "expected action validation errors"
        );
        Self::check_errors(self.action_errors(), self.action_form(), &keys, true);
        self
    }

    /// Asserts that the last action returned no field or form errors.
    pub fn assert_has_no_action_errors(self) -> Self {
        assert!(
            self.action_errors().is_empty(),
            "unexpected action errors: {:?}",
            self.action_errors()
        );
        self
    }

    /// Rules out errors for particular fields or messages.
    #[expect(
        clippy::needless_pass_by_value,
        reason = "callers pass json!() literals"
    )]
    pub fn assert_has_no_action_errors_for(self, keys: Value) -> Self {
        Self::check_errors(self.action_errors(), self.action_form(), &keys, false);
        self
    }

    /// Checks a popup by title or complete notification, excluding the ID.
    pub fn assert_notified(self, notification: impl Into<TestNotification>) -> Self {
        let expected = notification.into();
        assert!(
            self.action
                .notifications
                .iter()
                .any(|sent| expected.matches(sent)),
            "missing notification {expected:?}: {:?}",
            self.action.notifications
        );
        self
    }

    /// Rules out a popup by title or complete notification.
    pub fn assert_not_notified(self, notification: impl Into<TestNotification>) -> Self {
        let expected = notification.into();
        assert!(
            !self
                .action
                .notifications
                .iter()
                .any(|sent| expected.matches(sent)),
            "unexpected notification {expected:?}"
        );
        self
    }

    /// Asserts that the last action sent at least one popup.
    pub fn assert_any_notification(self) -> Self {
        assert!(
            !self.action.notifications.is_empty(),
            "no notifications were sent"
        );
        self
    }

    /// Asserts that the last action sent no popups.
    pub fn assert_no_notifications(self) -> Self {
        assert!(
            self.action.notifications.is_empty(),
            "unexpected notifications: {:?}",
            self.action.notifications
        );
        self
    }
}
