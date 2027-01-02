//! Test rendered pages over HTTP with Laravel's test client. Assertions and unsupported edits
//! panic at the failing step. The latest response is available for native HTTP assertions.

mod actions;
mod assertions;
mod form;
mod schema;
mod table;
mod transport;

use std::collections::HashSet;

use laravel::auth::Authenticatable;
use laravel::http::Method;
use laravel::testing::{MakesHttpRequests, TestRequest, TestResponse};
use percent_encoding::{NON_ALPHANUMERIC, utf8_percent_encode};
use serde_json::{Map, Value, json};
use url::Url;

pub use actions::{ActionPath, SchemaComponent, TestAction};
use actions::{ActionResult, Mounted, SubmissionKey};
pub use assertions::TestNotification;
use form::Form;
use schema::{Component, components};
pub use table::IntoColumnSearches;
use transport::Mode;

/// Makes all of a page's requests as `user`, including live updates and submissions.
pub fn acting_as<'a>(
    client: &'a impl MakesHttpRequests,
    user: &'a impl Authenticatable,
) -> impl MakesHttpRequests + 'a {
    struct SignedIn<'a, C, U>(&'a C, &'a U);
    impl<C: MakesHttpRequests, U: Authenticatable> MakesHttpRequests for SignedIn<'_, C, U> {
        fn request(&self, method: Method, uri: impl AsRef<str>) -> TestRequest {
            self.0.request(method, uri).acting_as(self.1)
        }
    }
    SignedIn(client, user)
}

/// Opens a page as a guest with `&app`, or with a client from [`acting_as`].
pub async fn page<C: MakesHttpRequests>(client: &C, url: impl AsRef<str>) -> TestPage<'_, C> {
    let url = url.as_ref();
    TestPage::open(client, url, client.get(url)).await
}

/// A page visit and the current rendered state of its forms, tables and action dialogs.
///
/// # Panics
/// Assertions panic on a mismatch. Interactions panic if the target is ambiguous,
/// missing or cannot be edited, or if an action cannot safely be repeated. A request that fails
/// with a server error panics with the error's message.
#[derive(Debug)]
pub struct TestPage<'a, C> {
    /// The latest GET or POST, including a redirect or refusal.
    pub response: TestResponse,
    client: &'a C,
    url: String,
    methods_url: String,
    localization: Value,
    scope: Scope,
    mounted: Vec<Mounted>,
    blocked: HashSet<Vec<SubmissionKey>>,
    action: ActionResult,
    failed_status: Option<u16>,
}

#[derive(Debug)]
struct Scope {
    schema: Vec<Value>,
    forms: Vec<Form>,
    selected: Option<usize>,
    table_key: Option<String>,
}

impl Scope {
    fn new(schema: Vec<Value>) -> Self {
        let forms = components(&schema, None)
            .filter(|component| !component.hidden)
            .filter_map(|component| Form::from_component(&component))
            .collect();
        Self {
            schema,
            forms,
            selected: None,
            table_key: None,
        }
    }

    fn form_index(&self, key: &str) -> usize {
        self.forms
            .iter()
            .position(|form| form.key == key)
            .unwrap_or_else(|| panic!("visible form [{key}] not found"))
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
impl<'a, C: MakesHttpRequests> TestPage<'a, C> {
    async fn open(client: &'a C, url: &str, request: TestRequest) -> Self {
        let response = request.await;
        fail_on_server_error(&response);
        let mut schema = Vec::new();
        let mut methods_url = String::new();
        let mut localization = Value::Null;
        if response.status() == 200 {
            let inertia = response.assert_inertia();
            localization = inertia.prop("localization").cloned().unwrap_or_default();
            let page = inertia.prop("page").expect("Filament page");
            page["methodsUrl"]
                .as_str()
                .expect("page methods URL")
                .clone_into(&mut methods_url);
            if let Ok(page_url) = Url::parse(url) {
                methods_url = page_url
                    .join(&methods_url)
                    .expect("invalid methods URL")
                    .into();
            }
            for slot in [
                "header",
                "headingSchema",
                "subheadingSchema",
                "headerActions",
                "schema",
                "footer",
            ] {
                if let Some(nodes) = page[slot].as_array() {
                    schema.extend_from_slice(nodes);
                }
            }
        }
        Self {
            response,
            client,
            url: url.to_owned(),
            methods_url,
            localization,
            scope: Scope::new(schema),
            mounted: Vec::new(),
            blocked: HashSet::new(),
            action: ActionResult::default(),
            failed_status: None,
        }
    }

    /// Opens another page with the same client and session.
    pub async fn visit(self, url: impl AsRef<str>) -> Self {
        let url = url.as_ref();
        Self::open(
            self.client,
            url,
            self.client.get(url).with_cookies_from(&self.response),
        )
        .await
    }

    /// Asserts that the latest request returned HTTP 200.
    pub fn assert_ok(self) -> Self {
        self.response.assert_ok();
        self
    }

    /// Asserts a redirect to a path or URL.
    pub fn assert_redirect(self, url: impl AsRef<str>) -> Self {
        if let Some(redirect) = &self.action.redirect {
            // Laravel's test client doesn't expose its configured origin for relative page URLs.
            let expected = url.as_ref();
            if let Ok(page) = Url::parse(&self.url) {
                assert_eq!(
                    page.join(redirect).expect("invalid action redirect"),
                    page.join(expected).expect("invalid expected redirect"),
                    "unexpected action redirect"
                );
            } else {
                assert_eq!(redirect, expected, "unexpected action redirect");
            }
        } else {
            self.response.assert_redirect_to(url);
        }
        self
    }

    /// Selects a form for subsequent assertions and edits on a page with several forms.
    #[must_use]
    pub fn form(mut self, key: &str) -> Self {
        self.scope.selected = Some(self.scope.form_index(key));
        self
    }

    /// Asserts the page has a visible form with this key.
    pub fn assert_schema_exists(self, key: &str) -> Self {
        self.scope.form_index(key);
        self
    }

    fn index(&self) -> usize {
        // The browser keeps an unconfirmed draft after a failed request, so later steps would test the wrong state.
        if let Some(status) = self.failed_status {
            panic!("the last form request failed with HTTP {status}");
        }
        self.scope.selected.unwrap_or_else(|| {
            if let Some(form) = self
                .mounted
                .last()
                .and_then(|dialog| dialog.button.modal["applyForm"].as_str())
            {
                return self.scope.form_index(form);
            }
            assert_eq!(
                self.scope.forms.len(),
                1,
                "expected one form; select a form with form(key)"
            );
            0
        })
    }

    fn find(&self, key: &str) -> Option<Component<'_>> {
        assert!(
            !self.methods_url.is_empty(),
            "page did not load: {}",
            self.response.status()
        );
        if self.scope.selected.is_none() {
            if let Some(root) =
                components(&self.scope.schema, None).find(|component| component.node["key"] == key)
            {
                return Some(root);
            }
            if self.scope.forms.is_empty() {
                return None;
            }
        }
        self.scope.forms[self.index()].find(key, false, true)
    }

    fn component(&self, key: &str) -> Component<'_> {
        self.find(key)
            .unwrap_or_else(|| panic!("component [{key}] not found"))
    }

    fn field(&self, key: &str) -> Component<'_> {
        self.scope.forms[self.index()]
            .find(key, true, true)
            .unwrap_or_else(|| panic!("field [{key}] not found"))
    }

    /// Asserts a component exists, including a hidden component.
    pub fn assert_schema_component_exists(self, key: &str) -> Self {
        self.component(key);
        self
    }

    /// Checks a component's rendered properties after applying expressions.
    pub fn assert_schema_component_exists_using(
        self,
        key: &str,
        check: impl FnOnce(&Value) -> bool,
    ) -> Self {
        assert!(
            check(&self.component(key).props()),
            "unexpected properties for component [{key}]"
        );
        self
    }

    /// Asserts the component is absent, not just hidden.
    pub fn assert_schema_component_does_not_exist(self, key: &str) -> Self {
        assert!(self.find(key).is_none(), "unexpected component [{key}]");
        self
    }

    /// Asserts neither the component nor its ancestors are hidden.
    pub fn assert_schema_component_visible(self, key: &str) -> Self {
        assert!(!self.component(key).hidden, "component [{key}] is hidden");
        self
    }

    /// Asserts the component or an ancestor is hidden.
    pub fn assert_schema_component_hidden(self, key: &str) -> Self {
        assert!(self.component(key).hidden, "component [{key}] is visible");
        self
    }

    /// Asserts a form field exists, including a hidden field.
    pub fn assert_form_field_exists(self, key: &str) -> Self {
        self.field(key);
        self
    }

    /// Checks a field's rendered properties after applying expressions.
    pub fn assert_form_field_exists_using(
        self,
        key: &str,
        check: impl FnOnce(&Value) -> bool,
    ) -> Self {
        assert!(
            check(&self.field(key).props()),
            "unexpected properties for field [{key}]"
        );
        self
    }

    /// Asserts the field is absent, not just hidden.
    pub fn assert_form_field_does_not_exist(self, key: &str) -> Self {
        assert!(
            self.scope.forms[self.index()]
                .find(key, true, false)
                .is_none(),
            "unexpected field [{key}]"
        );
        self
    }

    /// Asserts neither the field nor its ancestors are hidden.
    pub fn assert_form_field_visible(self, key: &str) -> Self {
        assert!(!self.field(key).hidden, "field [{key}] is hidden");
        self
    }

    /// Asserts the field or an ancestor is hidden.
    pub fn assert_form_field_hidden(self, key: &str) -> Self {
        assert!(self.field(key).hidden, "field [{key}] is visible");
        self
    }

    /// Asserts the field is disabled.
    pub fn assert_form_field_disabled(self, key: &str) -> Self {
        assert_eq!(
            self.field(key).props()["disabled"],
            true,
            "field [{key}] is not disabled"
        );
        self
    }

    /// Asserts the field is enabled.
    pub fn assert_form_field_enabled(self, key: &str) -> Self {
        assert_eq!(
            self.field(key).props()["disabled"],
            false,
            "field [{key}] is not enabled"
        );
        self
    }

    /// Asserts the field is read-only.
    pub fn assert_form_field_read_only(self, key: &str) -> Self {
        assert_eq!(
            self.field(key).props()["readOnly"],
            true,
            "field [{key}] is not read-only"
        );
        self
    }

    /// Asserts a field's value or an entry's displayed value.
    pub fn assert_schema_component_state_set(self, key: &str, value: impl Into<Value>) -> Self {
        assert_eq!(
            self.component(key).value(),
            value.into(),
            "unexpected state for [{key}]"
        );
        self
    }

    /// Asserts a field or entry exists with a different value.
    pub fn assert_schema_component_state_not_set(self, key: &str, value: impl Into<Value>) -> Self {
        assert_ne!(
            self.component(key).value(),
            value.into(),
            "unexpected state for [{key}]"
        );
        self
    }

    /// Asserts a subset of field and entry values by path or key.
    ///
    /// # Panics
    /// Panics for a non-object or an unexpected value.
    pub fn assert_schema_state_set(self, expected: Value) -> Self {
        let Value::Object(expected) = expected else {
            panic!("expected a JSON object")
        };
        expected.into_iter().fold(self, |page, (key, value)| {
            page.assert_schema_component_state_set(&key, value)
        })
    }

    /// Checks the current form state before computing a subset to assert.
    pub fn assert_schema_state_set_using(self, expected: impl FnOnce(&Value) -> Value) -> Self {
        let values = expected(&self.scope.forms[self.index()].state);
        self.assert_schema_state_set(values)
    }

    /// Calculates the changes from the form's current values.
    pub async fn fill_form_using(self, changes: impl FnOnce(&Value) -> Value) -> Self {
        let values = changes(&self.scope.forms[self.index()].state);
        self.fill_form(values).await
    }

    /// Fills editable fields in order, sending each live change before continuing.
    ///
    /// # Panics
    /// Panics for a non-object or a field that cannot be filled.
    pub async fn fill_form(mut self, values: Value) -> Self {
        let Value::Object(values) = values else {
            panic!("expected a JSON object")
        };
        let index = self.index();
        for (key, value) in values {
            if self.scope.forms[index].fill(&key, value) {
                self.call(None, "afterStateUpdated", json!({})).await;
                if self.response.status() != 200 {
                    break;
                }
            }
        }
        self
    }

    /// Adds an item through the repeater's own method.
    pub async fn add_repeater_item(self, key: &str) -> Self {
        self.edit_repeater(key, None).await
    }

    /// Removes the item at a zero-based position in the current order.
    pub async fn remove_repeater_item(self, key: &str, position: usize) -> Self {
        self.edit_repeater(key, Some(position)).await
    }

    async fn edit_repeater(mut self, key: &str, position: Option<usize>) -> Self {
        let index = self.index();
        let form = &self.scope.forms[index];
        let field = form.editable(key);
        assert_eq!(field.node["type"], "repeater", "[{key}] is not a repeater");
        let component = field.node["key"].as_str().unwrap().to_owned();
        let props = field.props();
        let name = props["name"].as_str().unwrap();
        let items = form.state[name].as_array().expect("repeater items");
        let (method, arguments, expected) = if let Some(position) = position {
            let item = items
                .get(position)
                .unwrap_or_else(|| panic!("no item [{key}.{position}]"));
            let row_key = format!("{component}.{}", item.as_str().expect("item key"));
            let row = form
                .components()
                .find(|row| row.node["type"] == "repeater-item" && row.node["key"] == row_key)
                .expect("rendered repeater item");
            assert_ne!(
                row.props()["deletable"],
                false,
                "cannot remove [{key}.{position}]"
            );
            ("delete", json!({"item":item}), items.len() - 1)
        } else {
            assert_eq!(props["addable"], true, "cannot add to [{key}]");
            assert!(
                props["maxItems"]
                    .as_u64()
                    .is_none_or(|limit| (items.len() as u64) < limit),
                "[{key}] is full"
            );
            ("add", json!({}), items.len() + 1)
        };
        self.call(Some(&component), method, arguments).await;
        if self.response.status() == 200 {
            assert_eq!(
                self.scope.forms[index].state[name]
                    .as_array()
                    .unwrap()
                    .len(),
                expected,
                "repeater [{key}] did not change"
            );
        }
        self
    }

    /// Submits the selected form and records validation messages.
    pub async fn submit_form(mut self) -> Self {
        let index = self.index();
        let form = &mut self.scope.forms[index];
        if self
            .mounted
            .last()
            .is_some_and(|mounted| mounted.button.modal["applyForm"] == form.key)
        {
            return self.call_mounted_action().await;
        }
        self.action.redirect = None;
        form.errors = None;
        if form.direct {
            self.submit_directly(index).await;
        } else {
            self.call(None, "submit", json!({})).await;
        }
        self
    }

    async fn submit_directly(&mut self, index: usize) {
        let form = &mut self.scope.forms[index];
        form.errors = None;
        self.response = self
            .client
            .post(&self.methods_url)
            .with_cookies_from(&self.response)
            .from(&self.url)
            .json(form.direct_data())
            .header(
                "X-Filament-Form",
                utf8_percent_encode(&form.key, NON_ALPHANUMERIC).to_string(),
            )
            .header("X-Inertia", "true")
            .header("Accept", "text/html")
            .await;
        fail_on_server_error(&self.response);
        if self.response.status().is_redirection() {
            form.errors = Some(
                self.response
                    .session("errors.default")
                    .and_then(Value::as_object)
                    .cloned()
                    .unwrap_or_default(),
            );
        }
    }

    async fn call(&mut self, component: Option<&str>, method: &str, arguments: Value) {
        let index = self.index();
        let form = self.scope.forms[index].key.clone();
        self.send(
            self.mounted.len(),
            (Some(&form), None),
            component.unwrap_or(&form),
            method,
            arguments,
            Mode::Write,
        )
        .await;
    }

    fn errors(&self) -> &Map<String, Value> {
        self.scope.forms[self.index()]
            .errors
            .as_ref()
            .expect("form has not returned a submission result")
    }

    /// Asserts the form has errors: any error for `json!([])`, an error for each listed field,
    /// such as `json!(["name"])`, or an exact message for each field, such as
    /// `json!({"name": "The name field is required."})`.
    #[expect(
        clippy::needless_pass_by_value,
        reason = "callers pass `json!()` literals, like the other assertions"
    )]
    pub fn assert_has_form_errors(self, keys: Value) -> Self {
        assert!(!self.errors().is_empty(), "expected validation errors");
        Self::check_errors(
            self.errors(),
            Some(&self.scope.forms[self.index()]),
            &keys,
            true,
        );
        self
    }

    /// Asserts the submitted form has no field or form errors.
    pub fn assert_has_no_form_errors(self) -> Self {
        assert!(
            self.errors().is_empty(),
            "unexpected errors: {:?}",
            self.errors()
        );
        self
    }

    /// Asserts the listed fields, or the given messages, have no errors even when other fields
    /// failed validation. Takes the same values as [`Self::assert_has_form_errors`].
    #[expect(
        clippy::needless_pass_by_value,
        reason = "callers pass `json!()` literals, like the other assertions"
    )]
    pub fn assert_has_no_form_errors_for(self, keys: Value) -> Self {
        Self::check_errors(
            self.errors(),
            Some(&self.scope.forms[self.index()]),
            &keys,
            false,
        );
        self
    }

    fn check_errors(
        errors: &Map<String, Value>,
        form: Option<&Form>,
        keys: &Value,
        expected: bool,
    ) {
        let checks: Vec<(&str, Option<&Value>)> = match keys {
            Value::Array(keys) => keys
                .iter()
                .map(|key| (key.as_str().expect("field name"), None))
                .collect(),
            Value::Object(messages) => messages
                .iter()
                .map(|(key, message)| (key.as_str(), Some(message)))
                .collect(),
            _ => panic!("expected a JSON array or object"),
        };
        for (key, messages) in checks {
            let path = form.map_or_else(
                || key.to_owned(),
                |form| {
                    form.path(key)
                        .unwrap_or_else(|| panic!("no item at [{key}]"))
                },
            );
            let error = errors.get(&path);
            let Some(messages) = messages else {
                assert_eq!(
                    error.is_some(),
                    expected,
                    "unexpected validation result for [{key}]: {errors:?}"
                );
                continue;
            };
            let messages = messages
                .as_array()
                .map_or_else(|| vec![messages], |list| list.iter().collect());
            for message in messages {
                let found = error.is_some_and(|error| {
                    error == message || error.as_array().is_some_and(|list| list.contains(message))
                });
                assert_eq!(
                    found, expected,
                    "unexpected validation result for [{key}]: {message}. Errors: {errors:?}"
                );
            }
        }
    }
}

// Later steps would only find the page the failed request left behind.
fn fail_on_server_error(response: &TestResponse) {
    let status = response.status();
    if !status.is_server_error() {
        return;
    }
    match response.error() {
        Some(error) => panic!("the request failed with HTTP {}: {error}", status.as_u16()),
        None => panic!("the request failed with HTTP {}", status.as_u16()),
    }
}
