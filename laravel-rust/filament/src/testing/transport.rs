use laravel::testing::MakesHttpRequests;
use serde_json::{Value, json};

use super::form::validation_errors;
use super::{Form, Scope, TestPage};

#[derive(Clone, Copy, PartialEq)]
pub(super) enum Mode {
    Read,
    Write,
    Isolated,
}

fn request<'a>(
    scope: &'a mut Scope,
    form: Option<&str>,
    component: &str,
    method: &str,
    arguments: Value,
    mode: Mode,
) -> (Value, Option<&'a mut Form>) {
    let mut body = json!({"component": component, "method": method, "state": {}});
    body["arguments"] = arguments;
    let Some(key) = form else { return (body, None) };
    let index = scope.form_index(key);
    let form = &mut scope.forms[index];
    body["state"] = form.state.clone();
    if mode == Mode::Write {
        form.add_changes(&mut body);
        (body, Some(form))
    } else {
        (body, None)
    }
}

impl<C: MakesHttpRequests> TestPage<'_, C> {
    pub(super) async fn send(
        &mut self,
        depth: usize,
        form: Option<&str>,
        component: &str,
        method: &str,
        arguments: Value,
        mut mode: Mode,
    ) -> Option<Value> {
        self.action.redirect = None;
        // A confirmation without a form calls its owner, one level above the open dialog.
        let (parents, dialogs) = self.mounted.split_at_mut(depth);
        let owner = parents.first().map_or_else(
            || form.map(str::to_owned),
            |parent| parent.button.identity.form.clone(),
        );
        let scope = dialogs
            .first_mut()
            .map_or(&mut self.scope, |dialog| &mut dialog.owner);
        let (mut body, writer) = request(scope, form, component, method, arguments, mode);
        let mut layers = vec![(writer, method)];
        for parent in parents.iter_mut().rev() {
            let button = &parent.button;
            let apply =
                body["method"] == "submit" && body["component"] == button.modal["applyForm"];
            let (method, mount) = if apply {
                mode = Mode::Write;
                (
                    "applySurface",
                    button.submission_arguments(&body["arguments"]),
                )
            } else if mode == Mode::Read {
                ("readSurface", button.identity.arguments.clone())
            } else {
                // An edit in a dialog doesn't submit the pending changes of its ancestors.
                mode = Mode::Isolated;
                ("surface", button.identity.arguments.clone())
            };
            let mut arguments =
                json!({"surface":"modal", "key":button.modal["key"], "mount":mount});
            arguments["request"] = body;
            let (outer, writer) = request(
                &mut parent.owner,
                button.identity.form.as_deref(),
                &button.identity.key,
                method,
                arguments,
                mode,
            );
            layers.push((writer, method));
            body = outer;
        }

        if let Some(key) = owner
            && body["component"] != key
        {
            body["form"] = key.into();
        }
        self.response = self
            .client
            .post(&self.methods_url)
            .with_cookies_from(&self.response)
            .from(&self.url)
            .json(body)
            .await;
        if self.response.status() != 200 {
            self.failed_status = Some(self.response.status().as_u16());
            return None;
        }

        let mut result = self.response.json();
        let notifications = result["notifications"].take();
        while let Some((writer, method)) = layers.pop() {
            assert!(
                result.get("result").is_some(),
                "incomplete response for [{method}]"
            );
            let stopped = !result["outcome"].is_null()
                || !result["conflict"].is_null()
                || result["savedWithoutReload"] == true
                || !validation_errors(&result).is_empty();
            if method == "submit" && !stopped {
                assert!(
                    result["submitted"]["state"].is_object()
                        && result["submitted"]["schema"].is_array(),
                    "incomplete submission response"
                );
            }
            if let Some(form) = writer {
                form.apply(method, &mut result);
            }
            if layers.is_empty() || stopped {
                break;
            }
            result = result["result"].take();
        }
        result["notifications"] = notifications;
        Some(result)
    }
}
