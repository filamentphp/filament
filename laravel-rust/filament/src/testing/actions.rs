mod result;
mod target;

use std::mem;

use laravel::testing::MakesHttpRequests;
use serde_json::{Value, json};

use super::form::validation_errors;
use super::schema::resolve;
use super::table::TableAction;
use super::{Mode, Scope, TestPage};
use crate::actions::ParentActions;
pub(super) use result::ActionResult;
pub use target::{ActionPath, SchemaComponent, TestAction};

pub(super) type SubmissionKey = (String, Option<String>);

#[derive(Debug, Clone)]
pub(super) struct Identity {
    pub name: String,
    pub key: String,
    pub form: Option<String>,
    pub table: Option<TableAction>,
    pub bulk: bool,
    pub arguments: Value,
}

impl Identity {
    fn submission_key(&self) -> SubmissionKey {
        let selection = self.table.as_ref().and_then(TableAction::token);
        (self.key.clone(), selection.map(str::to_owned))
    }
}

#[derive(Debug, Clone)]
pub(super) struct Button {
    pub identity: Identity,
    pub hidden: bool,
    pub props: Value,
    pub modal: Value,
}

impl Button {
    pub fn owner(&self) -> (Option<&str>, Option<&TableAction>) {
        (self.identity.form.as_deref(), self.identity.table.as_ref())
    }

    fn submits(&self) -> bool {
        self.props["submit"] == true || self.props["submit"].is_string()
    }

    pub fn submission_arguments(&self, extra: &Value) -> Value {
        let mut arguments = self.props["action"]["arguments"]
            .as_object()
            .cloned()
            .unwrap_or_default();
        arguments.extend(self.identity.arguments.as_object().unwrap().clone());
        arguments.extend(extra.as_object().expect("expected a JSON object").clone());
        if self.props["retryable"] == true {
            arguments.insert("requestId".to_owned(), laravel::str::random(32).into());
        }
        Value::Object(arguments)
    }
}

#[derive(Debug)]
pub(super) struct Mounted {
    pub owner: Scope,
    pub button: Button,
}

#[expect(
    clippy::missing_panics_doc,
    reason = "TestPage documents the shared failure behavior of its interactions"
)]
impl<C: MakesHttpRequests> TestPage<'_, C> {
    /// Opens an action dialog. Actions without a dialog run immediately.
    pub async fn mount_action(self, action: impl Into<ActionPath>) -> Self {
        self.run_action(action.into(), None, false).await
    }

    /// Runs an action, confirming or submitting its dialog when present.
    pub async fn call_action(self, action: impl Into<ActionPath>) -> Self {
        self.run_action(action.into(), None, true).await
    }

    /// Opens an action, fills its editable fields, and submits it.
    pub async fn call_action_with_data(self, action: impl Into<ActionPath>, data: Value) -> Self {
        self.run_action(action.into(), Some(data), true).await
    }

    async fn run_action(mut self, path: ActionPath, data: Option<Value>, submit: bool) -> Self {
        self.action = ActionResult::default();
        assert!(!path.0.is_empty(), "specify an action");
        let mut steps = path.0.into_iter();
        while let Some(target) = steps.next() {
            let button = self
                .find_action(&target)
                .unwrap_or_else(|| panic!("action [{}] not found", target.name));
            self.check_available(&button, self.mounted.len());
            if button.hidden
                && !button.props["action"].is_object()
                && !button.modal.is_object()
                && !button.submits()
                && (data.is_some() || steps.len() > 0)
            {
                // Redaction removes the dialog definition, not the need to authorize preparation.
                let response = self.prepare_action(&button, "modal").await;
                assert!(response.is_none(), "a hidden dialog unexpectedly opened");
                return self;
            }
            if button.modal.is_object() && button.props["requiresConfirmation"] != false {
                if !self.open_action(button).await {
                    return self;
                }
                continue;
            }
            assert!(
                steps.len() == 0,
                "action [{}] has no dialog",
                button.identity.key
            );
            if button.props["close"] == true {
                return self.unmount_action();
            }
            if button.submits() {
                return self.submit_action(Some(button), data, json!({})).await;
            }
            if !button.hidden {
                assert!(
                    data.is_none_or(|data| data == json!({})),
                    "action [{}] has no form",
                    button.identity.key
                );
            }
            let response = self.execute(&button, self.mounted.len(), &json!({})).await;
            self.finish_action(&button, response, false).await;
            return self;
        }
        if !submit {
            return self;
        }
        self.submit_action(None, data, json!({})).await
    }

    async fn prepare_action(&mut self, button: &Button, key: &str) -> Option<Value> {
        let identity = &button.identity;
        self.send(
            self.mounted.len(),
            button.owner(),
            &identity.key,
            "prepareSurface",
            json!({"surface":"modal", "key":key, "mount":identity.arguments}),
            Mode::Read,
        )
        .await
    }

    fn check_available(&self, button: &Button, depth: usize) {
        if let Some(status) = self.failed_status {
            panic!("the last request failed with HTTP {status}");
        }
        let path = self.mounted[..depth]
            .iter()
            .map(|mounted| mounted.button.identity.submission_key())
            .chain(std::iter::once(button.identity.submission_key()))
            .collect::<Vec<_>>();
        assert!(
            !self.blocked.contains(&path),
            "reload the page before repeating this action"
        );
    }

    async fn open_action(&mut self, mut button: Button) -> bool {
        let identity = &button.identity;
        if button.props["validateParentForm"] == true {
            let Some(validation) = self
                .send(
                    self.mounted.len(),
                    button.owner(),
                    &identity.key,
                    "validateParentForm",
                    json!({}),
                    Mode::Write,
                )
                .await
            else {
                return false;
            };
            if !validation["outcome"].is_null()
                || !validation_errors(&validation).is_empty()
                || !validation["conflict"].is_null()
                || validation["savedWithoutReload"] == true
            {
                self.record_action(&button, &validation, false);
                return false;
            }
        }
        let mut content = button.modal["content"].take();
        if content.is_null() {
            let key = button.modal["key"].as_str().expect("modal key");
            let Some(mut prepared) = self.prepare_action(&button, key).await else {
                return false;
            };
            content = prepared["result"].take();
        }

        let Value::Array(schema) = content["schema"].take() else {
            panic!("missing dialog schema")
        };
        let mut scope = Scope::new(schema);
        if let Some(bindings) = content["fill"].as_object() {
            let owner = identity
                .form
                .as_ref()
                .map(|key| &self.scope.forms[self.scope.form_index(key)]);
            for (key, fields) in bindings {
                let index = scope.form_index(key);
                for (path, expression) in fields.as_object().expect("form bindings") {
                    scope.forms[index].state[path] = resolve(expression, owner);
                }
            }
        }
        let owner = mem::replace(&mut self.scope, scope);
        self.mounted.push(Mounted { owner, button });
        true
    }

    /// Confirms or submits the current dialog.
    pub async fn call_mounted_action(self) -> Self {
        self.call_mounted_action_with_arguments(json!({})).await
    }

    /// Submits with additional arguments, overriding the opening values for this request.
    pub async fn call_mounted_action_with_arguments(self, arguments: Value) -> Self {
        self.submit_action(None, None, arguments).await
    }

    async fn submit_action(
        mut self,
        mut submitter: Option<Button>,
        data: Option<Value>,
        mut arguments: Value,
    ) -> Self {
        self.action = ActionResult::default();
        // A confirmation can itself belong to a submit button. Resolve its target
        // in the scope that opened it, not in the confirmation's footer.
        let (button, form, mounted) = loop {
            let button = if let Some(button) = submitter.take() {
                button
            } else {
                let dialog = self.mounted.last().expect("no action is mounted");
                self.check_available(&dialog.button, self.mounted.len() - 1);
                if !dialog.button.submits() {
                    let form = dialog.button.modal["applyForm"].as_str().map(str::to_owned);
                    break (dialog.button.clone(), form, true);
                }
                let dialog = self.mounted.pop().unwrap();
                self.scope = dialog.owner;
                dialog.button
            };
            assert!(
                button.props["resetFormAfterSubmit"].is_null(),
                "test form resets in a browser"
            );
            arguments = button.submission_arguments(&arguments);
            let target = button.props["submit"]
                .as_str()
                .or(button.identity.form.as_deref());
            if let Some(key) = target
                && !self
                    .mounted
                    .last()
                    .is_some_and(|dialog| dialog.button.modal["applyForm"] == key)
            {
                let key = key.to_owned();
                break (button, Some(key), false);
            }
        };

        let depth = self.mounted.len();
        let response = if let Some(key) = form {
            let index = self.scope.form_index(&key);
            let direct = self.scope.forms[index].direct;
            assert!(
                !direct || arguments == json!({}),
                "direct forms do not support action arguments"
            );
            let selected = self.scope.selected.replace(index);
            if let Some(data) = data
                && data != json!({})
            {
                self = self.fill_form(data).await;
            }
            self.scope.selected = selected;
            if self.response.status() != 200 {
                return self;
            }
            self.action.error_form = Some(key.clone());
            if direct {
                self.submit_directly(index).await;
                let form = &self.scope.forms[index];
                if let Some(errors) = &form.errors {
                    self.action.errors = Some(errors.clone());
                    self.action.form_notification(form, errors.is_empty());
                }
                return self;
            }
            self.send(
                depth,
                (Some(&key), None),
                &key,
                "submit",
                arguments,
                Mode::Write,
            )
            .await
        } else {
            assert!(
                data.is_none_or(|data| data == json!({})),
                "action [{}] has no form",
                button.identity.key
            );
            self.execute(&button, depth - 1, &arguments).await
        };
        self.finish_action(&button, response, mounted).await;
        self
    }

    async fn execute(&mut self, button: &Button, depth: usize, arguments: &Value) -> Option<Value> {
        let action = &button.props["action"];
        let identity = &button.identity;
        // Hidden buttons keep only a key. Let the real endpoint enforce access.
        assert!(
            button.hidden || action.is_object(),
            "action [{}] has no server method",
            identity.key
        );
        let mode = if action["writing"] == false {
            Mode::Read
        } else {
            Mode::Write
        };
        self.send(
            depth,
            button.owner(),
            action["component"].as_str().unwrap_or(&identity.key),
            action["method"].as_str().unwrap_or("action"),
            button.submission_arguments(arguments),
            mode,
        )
        .await
    }

    /// Dismisses the dialog using its configured parent cancellation behavior.
    #[must_use]
    pub fn unmount_action(self) -> Self {
        let button = &self.mounted.last().expect("no action is mounted").button;
        let parents = cancellation(&button.props["cancelParentActionsOnClose"]);
        self.unmount_action_with_parents(parents)
    }

    /// Dismisses the dialog and optionally all parents or those through a named ancestor.
    #[must_use]
    pub fn unmount_action_with_parents(mut self, parents: impl Into<ParentActions>) -> Self {
        self.scope = self.mounted.pop().expect("no action is mounted").owner;
        self.cancel_parents(&parents.into());
        self
    }

    fn cancel_parents(&mut self, parents: &ParentActions) {
        let index = match parents {
            ParentActions::All(false) => return,
            ParentActions::All(true) => Some(0),
            ParentActions::Through(key) => self
                .mounted
                .iter()
                .rposition(|parent| parent.button.identity.name == *key),
        };
        if let Some(index) = index
            && let Some(parent) = self.mounted.drain(index..).next()
        {
            self.scope = parent.owner;
        }
    }
}

fn cancellation(value: &Value) -> ParentActions {
    value
        .as_str()
        .map_or_else(|| ParentActions::All(value == true), ParentActions::from)
}
