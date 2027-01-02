use laravel::testing::MakesHttpRequests;
use serde_json::{Map, Value, json};

use super::form::validation_errors;
use super::table::TableAction;
use super::{Form, Scope, TestPage, fail_on_server_error};

#[derive(Clone, Copy, PartialEq)]
pub(super) enum Mode {
    Read,
    Refresh,
    Write,
    Isolated,
}

fn request<'a>(
    scope: &'a mut Scope,
    (form, table): (Option<&str>, Option<&TableAction>),
    component: &str,
    method: &str,
    arguments: Value,
    mode: Mode,
) -> (Value, Option<&'a mut Form>) {
    let mut body = json!({"component": component, "method": method, "state": {}});
    body["arguments"] = arguments;
    if let Some(table) = table {
        body["table"] = table.request();
    }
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
    #[expect(
        clippy::too_many_lines,
        reason = "one request wraps every mounted dialog layer, then applies each layer's result"
    )]
    pub(super) async fn send(
        &mut self,
        depth: usize,
        (form, table): (Option<&str>, Option<&TableAction>),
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
        let (mut body, writer) = request(scope, (form, table), component, method, arguments, mode);
        let mut layers = vec![(writer, method, table.filter(|_| mode == Mode::Write))];
        for parent in parents.iter_mut().rev() {
            let button = &parent.button;
            let modal = &button.modal;
            let (method, mount) =
                if body["method"] == "submit" && body["component"] == modal["applyForm"] {
                    mode = Mode::Write;
                    (
                        "applySurface",
                        button.submission_arguments(&body["arguments"]),
                    )
                } else if matches!(mode, Mode::Read | Mode::Refresh) {
                    ("readSurface", button.identity.arguments.clone())
                } else {
                    // An edit in a dialog doesn't submit the pending changes of its ancestors.
                    mode = Mode::Isolated;
                    ("surface", button.identity.arguments.clone())
                };
            let mut arguments = json!({"surface":"modal", "key":modal["key"], "mount":mount});
            arguments["request"] = body;
            let (outer, writer) = request(
                &mut parent.owner,
                button.owner(),
                &button.identity.key,
                method,
                arguments,
                mode,
            );
            layers.push((writer, method, button.identity.table.as_ref()));
            body = outer;
        }

        if let Some(key) = owner
            && body["component"] != key
        {
            body["form"] = key.into();
        }
        let response = self
            .client
            .post(&self.methods_url)
            .with_cookies_from(&self.response)
            .from(&self.url)
            .json(body)
            .await;
        fail_on_server_error(&response);
        if response.status() != 200 {
            self.response = response;
            self.failed_status = Some(self.response.status().as_u16());
            return None;
        }

        let mut result = response.json();
        if mode != Mode::Refresh {
            self.response = response;
        }
        let mut refresh = Vec::new();
        let notifications = result["notifications"].take();
        while let Some((writer, method, table)) = layers.pop() {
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
            let action = table.and_then(|table| table.refresh_selection(method, &result));
            let mut selections =
                writer.map_or_else(Map::new, |form| form.apply(method, &mut result));
            // The action's selection supersedes a refresh queued by the enclosing form.
            selections.extend(action);
            if !selections.is_empty() {
                refresh.push((depth - layers.len(), selections));
            }
            if layers.is_empty() || stopped {
                break;
            }
            result = result["result"].take();
        }
        drop(layers);
        for (depth, selections) in refresh {
            self.refresh_tables(depth, selections).await;
            self.failed_status.is_none().then_some(())?;
        }
        result["notifications"] = notifications;
        Some(result)
    }
}
