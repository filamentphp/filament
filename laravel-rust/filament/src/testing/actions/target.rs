use std::fmt;
use std::sync::Arc;

use laravel::testing::MakesHttpRequests;
use serde_json::{Map, Value};

use super::super::{Form, TestPage, components};
use super::{Button, Identity};

type CheckArguments = Arc<dyn Fn(&Value) -> bool + Send + Sync>;

/// Where to look for a schema action.
#[derive(Clone, Debug)]
pub enum SchemaComponent {
    /// Restrict the lookup to forms, or remove the restriction with `false`.
    InForm(bool),
    /// Look under this component key.
    Key(String),
}

impl SchemaComponent {
    fn key(&self) -> Option<&str> {
        match self {
            Self::Key(key) => Some(key),
            Self::InForm(_) => None,
        }
    }
}

impl From<bool> for SchemaComponent {
    fn from(enabled: bool) -> Self {
        Self::InForm(enabled)
    }
}

impl From<String> for SchemaComponent {
    fn from(key: String) -> Self {
        Self::Key(key)
    }
}

impl From<&str> for SchemaComponent {
    fn from(key: &str) -> Self {
        Self::Key(key.to_owned())
    }
}

/// A literal action name or absolute key, optionally scoped to a schema component.
#[derive(Clone)]
#[must_use]
pub struct TestAction {
    pub(in crate::testing) name: String,
    component: SchemaComponent,
    schema: Option<String>,
    arguments: Map<String, Value>,
    check: Option<CheckArguments>,
}

impl TestAction {
    /// Targets an action without interpreting dots in its name as nesting.
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            name: name.into(),
            component: SchemaComponent::InForm(false),
            schema: None,
            arguments: Map::new(),
            check: None,
        }
    }

    /// Pass a component key, `true` for any form, or `false` to remove the restriction.
    pub fn schema_component(mut self, component: impl Into<SchemaComponent>) -> Self {
        self.component = component.into();
        self
    }

    /// Restricts the lookup to a named form.
    pub fn schema(mut self, key: impl Into<String>) -> Self {
        self.schema = Some(key.into());
        self
    }

    /// Overrides opening defaults, or checks this subset of the mounted arguments.
    ///
    /// # Panics
    /// Panics if `arguments` isn't a JSON object.
    pub fn arguments(mut self, arguments: Value) -> Self {
        let Value::Object(arguments) = arguments else {
            panic!("expected action arguments to be a JSON object")
        };
        self.arguments = arguments;
        self.check = None;
        self
    }

    /// Checks the arguments of a mounted or halted action with a predicate.
    pub fn arguments_using(
        mut self,
        check: impl Fn(&Value) -> bool + Send + Sync + 'static,
    ) -> Self {
        self.arguments.clear();
        self.check = Some(Arc::new(check));
        self
    }

    fn targets(&self, name: &str, key: &str, form: Option<&str>, scope: Option<&str>) -> bool {
        (self.name == name || self.name == key)
            && (form.is_some() || !matches!(self.component, SchemaComponent::InForm(true)))
            && self
                .schema
                .as_deref()
                .is_none_or(|schema| Some(schema) == form)
            && scope.is_none_or(|scope| {
                key.starts_with(&format!("{scope}."))
                    || form.is_some_and(|form| key.starts_with(&format!("{form}.{scope}.")))
            })
    }
}

impl fmt::Debug for TestAction {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("TestAction")
            .field("name", &self.name)
            .field("component", &self.component)
            .field("schema", &self.schema)
            .field("arguments", &self.arguments)
            .finish_non_exhaustive()
    }
}

impl From<&str> for TestAction {
    fn from(name: &str) -> Self {
        Self::new(name)
    }
}

impl From<String> for TestAction {
    fn from(name: String) -> Self {
        Self::new(name)
    }
}

impl From<&TestAction> for TestAction {
    fn from(action: &TestAction) -> Self {
        action.clone()
    }
}

/// An action name, a [`TestAction`], or an array or vector of actions in nesting order.
#[derive(Debug)]
pub struct ActionPath(pub(in crate::testing) Vec<TestAction>);

impl ActionPath {
    pub(in crate::testing) fn matches<'a>(
        &self,
        buttons: impl ExactSizeIterator<Item = &'a Identity>,
    ) -> bool {
        let Some(offset) = buttons.len().checked_sub(self.0.len()) else {
            return false;
        };
        !self.0.is_empty()
            && self
                .0
                .iter()
                .zip(buttons.skip(offset))
                .all(|(target, button)| {
                    target.targets(
                        &button.name,
                        &button.key,
                        button.form.as_deref(),
                        target.component.key(),
                    ) && target
                        .arguments
                        .iter()
                        .all(|(key, value)| button.arguments.get(key) == Some(value))
                        && target
                            .check
                            .as_ref()
                            .is_none_or(|check| check(&button.arguments))
                })
    }
}

impl<T: Into<TestAction>> From<T> for ActionPath {
    fn from(target: T) -> Self {
        Self(vec![target.into()])
    }
}

impl<T: Into<TestAction>, const N: usize> From<[T; N]> for ActionPath {
    fn from(path: [T; N]) -> Self {
        Self(path.into_iter().map(Into::into).collect())
    }
}

impl<T: Into<TestAction>> From<Vec<T>> for ActionPath {
    fn from(path: Vec<T>) -> Self {
        Self(path.into_iter().map(Into::into).collect())
    }
}

impl<C: MakesHttpRequests> TestPage<'_, C> {
    pub(in crate::testing) fn find_action(&self, target: &TestAction) -> Option<Button> {
        assert!(
            !self.methods_url.is_empty(),
            "page did not load: {}",
            self.response.status()
        );
        let mut matches = Vec::new();
        let nodes = components(&self.scope.schema, None)
            .chain(self.scope.forms.iter().flat_map(Form::components));
        for component in nodes {
            let node = component.node;
            if node["type"] != "button" {
                continue;
            }
            let Some(key) = node["key"].as_str() else {
                continue;
            };
            let name = node["props"]["actionName"]
                .as_str()
                .unwrap_or_else(|| key.rsplit('.').next().unwrap());
            let form = component.form;
            let scope = match (form, target.component.key()) {
                (Some(form), Some(scope)) => {
                    let Some(path) = form.path(scope) else {
                        continue;
                    };
                    Some(path)
                }
                (_, scope) => scope.map(str::to_owned),
            };
            if !target.targets(
                name,
                key,
                form.map(|form| form.key.as_str()),
                scope.as_deref(),
            ) {
                continue;
            }
            let props = component.props();
            let mut arguments = props["arguments"].as_object().cloned().unwrap_or_default();
            arguments.extend(target.arguments.clone());
            let button = Button {
                identity: Identity {
                    name: name.to_owned(),
                    key: key.to_owned(),
                    form: form.map(|form| form.key.clone()),
                    arguments: Value::Object(arguments),
                },
                hidden: component.hidden,
                props,
                modal: node["surfaces"]["modal"].clone(),
            };
            if key == target.name {
                return Some(button);
            }
            matches.push(button);
        }
        assert!(
            matches.len() < 2,
            "several actions match [{}]; specify the component key",
            target.name
        );
        matches.pop()
    }
}
