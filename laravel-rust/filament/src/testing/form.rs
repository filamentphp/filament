use std::collections::HashSet;

use laravel::str::uuid;
use serde_json::{Map, Value, json};

use super::schema::{Component, components, field_names, replace_nodes};
use crate::expression::same;

#[derive(Debug, Default)]
pub(super) struct Form {
    pub key: String,
    pub direct: bool,
    pub success_notification: Value,
    pub failure_notification: Value,
    pub state: Value,
    pub names: HashSet<String>,
    pub errors: Option<Map<String, Value>>,
    requires_request_id: bool,
    pub schema: Vec<Value>,
    pub table_selections: Map<String, Value>,
    baseline: Value,
    old: Map<String, Value>,
}

impl Form {
    pub fn filters(props: &Value) -> Self {
        let schema = props["filters"].as_array().expect("table filters").clone();
        Self {
            names: field_names(&schema),
            schema,
            state: props["appliedFilters"].clone(),
            ..Self::default()
        }
    }

    pub fn from_component(component: &Component<'_>) -> Option<Self> {
        let node = component.node;
        let props = &node["props"];
        if node["type"] != "form" || !props["state"].is_object() {
            return None;
        }
        let schema = node["schema"].as_array().cloned().unwrap_or_default();
        Some(Self {
            key: node["key"].as_str()?.to_owned(),
            direct: props["submitDirectly"] == true,
            success_notification: props["successNotification"].clone(),
            failure_notification: props["failureNotification"].clone(),
            requires_request_id: props["requiresRequestId"] == true,
            state: props["state"].clone(),
            errors: None,
            names: field_names(&schema),
            schema,
            table_selections: Map::new(),
            baseline: props["editBaseline"].clone(),
            old: Map::new(),
        })
    }

    pub fn components(&self) -> impl Iterator<Item = Component<'_>> {
        components(&self.schema, Some(self))
    }

    pub fn path(&self, key: &str) -> Option<String> {
        let mut path = String::new();
        for part in key.split('.') {
            let part = if let Ok(index) = part.parse::<usize>()
                && self.state[&path].is_array()
                && self.components().any(|component| {
                    component.node["type"] == "repeater" && component.node["props"]["name"] == path
                }) {
                self.state[&path][index].as_str()?
            } else {
                part
            };
            if !path.is_empty() {
                path.push('.');
            }
            path.push_str(part);
        }
        Some(path)
    }

    /// A field lookup may fall back to a hidden field's own name, which can't prove a field is absent.
    pub fn find(&self, key: &str, field: bool, by_own_name: bool) -> Option<Component<'_>> {
        let path = self.path(key)?;
        let absolute = format!("{}.{path}", self.key);
        let (prefix, suffix) = (format!("{}.", self.key), format!(".{path}"));
        let mut hidden = Vec::new();
        let mut by_name = Vec::new();
        // Keys ignore layouts' state paths, so a hidden `brief.summary` may only have the key `summary`.
        let own_name = path
            .rfind('.')
            .filter(|_| by_own_name && path == key)
            .map(|index| &path[index..]);
        for component in self.components() {
            let name = &component.node["props"]["name"];
            let id = &component.node["key"];
            // A server-hidden field renders without props, so only its key identifies it.
            let hidden_field = component.hidden
                && component.node["props"]
                    .as_object()
                    .is_some_and(Map::is_empty);
            if name == &path || id == &absolute || id == key {
                if !field || name.is_string() || hidden_field {
                    return Some(component);
                }
            } else if let Some(id) = id.as_str()
                && field
                && hidden_field
                && id.starts_with(&prefix)
            {
                // Keyed layouts add their keys before the field's name.
                if id.ends_with(&suffix) {
                    hidden.push(component);
                } else if own_name.is_some_and(|name| id.ends_with(name)) {
                    by_name.push(component);
                }
            }
        }
        assert!(
            hidden.len() < 2,
            "several hidden fields match [{key}]; prefix it with the key of its layout"
        );
        if hidden.is_empty() {
            assert!(
                by_name.len() < 2,
                "several hidden fields match [{key}]; give its layout a `key()`"
            );
            hidden = by_name;
        }
        hidden.pop()
    }

    pub fn editable(&self, key: &str) -> Component<'_> {
        let field = self
            .find(key, true, true)
            .unwrap_or_else(|| panic!("field [{key}] not found"));
        assert!(!field.hidden, "field [{key}] is hidden");
        let props = field.props();
        assert_eq!(props["disabled"], false, "field [{key}] is disabled");
        assert_ne!(props["readOnly"], true, "field [{key}] is read-only");
        field
    }

    pub fn fill(&mut self, key: &str, value: Value) -> bool {
        let field = self.editable(key);
        assert!(
            !matches!(
                field.node["type"].as_str(),
                Some("hidden" | "repeater" | "file-upload")
            ),
            "cannot fill [{key}] directly"
        );
        let props = field.props();
        let name = props["name"].as_str().expect("field name");
        if same(&self.state[name], &value) {
            return false;
        }
        // Hooks run in order of last edit, with the value the server last saw.
        let original = self
            .old
            .shift_remove(name)
            .unwrap_or_else(|| self.state[name].take());
        if !same(&original, &value) {
            self.old.insert(name.to_owned(), original);
        }
        self.state[name] = value;
        !self.direct && !props["live"].is_null() && !self.old.is_empty()
    }

    pub fn direct_data(&mut self) -> Value {
        let mut data = json!({});
        let mut passwords = Vec::new();
        for field in self.components() {
            let Some(name) = field.node["props"]["name"].as_str() else {
                continue;
            };
            let props = field.props();
            if !field.hidden && props["disabled"] != true {
                data[name] = self.state[name].clone();
            }
            if props["type"] == "password" {
                passwords.push(name.to_owned());
            }
        }
        for name in passwords {
            self.state[name] = Value::Null;
        }
        self.old.clear();
        data
    }

    pub fn add_changes(&self, request: &mut Value) {
        request["old"] = json!(self.old);
        request["updated"] = json!(self.old.keys().collect::<Vec<_>>());
        if request["method"] == "submit" && self.requires_request_id {
            request["arguments"]["requestId"] = Value::String(uuid().to_string());
        }
        if !self.baseline.is_null() {
            request["editBaseline"] = self.baseline.clone();
        }
    }

    pub fn apply(&mut self, method: &str, result: &mut Value) -> Map<String, Value> {
        self.old.clear();
        if method == "submit" {
            let errors = validation_errors(result);
            let submitted = result["submitted"]["state"].is_object()
                && result["submitted"]["schema"].is_array()
                && result["conflict"].is_null()
                && result["outcome"].is_null();
            self.errors = (submitted || !errors.is_empty()).then_some(errors);
        }
        if result["submitted"].is_object() {
            let submitted = &mut result["submitted"];
            self.state = submitted["state"].take();
            self.schema = std::mem::take(
                submitted["schema"]
                    .as_array_mut()
                    .expect("submitted schema"),
            );
            self.baseline = submitted["editBaseline"].take();
            self.names = field_names(&self.schema);
            return self.replaced_tables(result);
        }
        if let Value::Object(changes) = result["state"].take() {
            let mut removed = Vec::new();
            for (name, value) in &changes {
                if let Some(previous) = self.state[name].as_array() {
                    for item in previous {
                        if let Some(key) = item.as_str()
                            && !value.as_array().is_some_and(|items| items.contains(item))
                        {
                            removed.push(format!("{name}.{key}."));
                        }
                    }
                }
            }
            let state = self.state.as_object_mut().expect("form state");
            state.extend(changes);
            // A response may only return the new item order, so drop the values and errors of removed items.
            let kept = |path: &String| !removed.iter().any(|prefix| path.starts_with(prefix));
            state.retain(|path, _| kept(path));
            if let Some(errors) = &mut self.errors {
                errors.retain(|path, _| kept(path));
            }
        }
        if let Some(baseline) = result.get_mut("editBaseline") {
            self.baseline = baseline.take();
        }
        if let Value::Array(schema) = result["schema"].take() {
            self.schema = schema;
        } else if result["nodes"].is_object() {
            replace_nodes(&mut self.schema, &result["nodes"]);
        } else {
            return Map::new();
        }
        self.names = field_names(&self.schema);
        self.replaced_tables(result)
    }
}

pub(super) fn validation_errors(result: &Value) -> Map<String, Value> {
    let mut errors = result["errors"].as_object().cloned().unwrap_or_default();
    if result["formErrors"]
        .as_array()
        .is_some_and(|errors| !errors.is_empty())
    {
        errors.insert(String::new(), result["formErrors"].clone());
    }
    errors
}
