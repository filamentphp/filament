use std::collections::BTreeMap;
use std::sync::Arc;

use laravel::ai::{Agent, Tool, ToolOutput};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::prompt::SHOW;
use crate::localization;
use crate::props::Prop;

/// A live view or a result calculated by the agent for a private answer.
#[derive(Clone, Debug)]
pub struct View {
    pub(super) name: String,
    result: bool,
    inputs: BTreeMap<String, Vec<String>>,
}

impl View {
    /// Offers a live view registered in the browser under this name.
    #[must_use]
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            name: checked_name(name.into()),
            result: false,
            inputs: BTreeMap::new(),
        }
    }

    /// Offers a view of the agent's analysis, without a live data source.
    #[must_use]
    pub fn result(name: impl Into<String>) -> Self {
        Self {
            result: true,
            ..Self::new(name)
        }
    }

    /// Requires a free-text input.
    #[must_use]
    pub fn input(self, name: impl Into<String>) -> Self {
        self.input_with_options(name, std::iter::empty::<String>())
    }

    /// Requires one of the allowed strings. An empty list allows free text.
    #[must_use]
    pub fn input_with_options(
        mut self,
        name: impl Into<String>,
        options: impl IntoIterator<Item = impl Into<String>>,
    ) -> Self {
        self.inputs.insert(
            checked_name(name.into()),
            options.into_iter().map(Into::into).collect(),
        );
        self
    }

    fn accepts(&self, inputs: &Map<String, Value>) -> bool {
        inputs.len() == self.inputs.len()
            && self.inputs.iter().all(|(name, options)| {
                inputs
                    .get(name)
                    .and_then(Value::as_str)
                    .is_some_and(|value| {
                        value.len() <= 8000
                            && (options.is_empty() || options.iter().any(|option| option == value))
                    })
            })
    }

    pub(super) fn tool<A: Agent>(views: Arc<[Self]>) -> Tool<A> {
        let mut definitions = Map::new();
        let mut inputs = Vec::new();
        for view in views.iter() {
            definitions.insert(
                view.name.clone(),
                json!({"result":view.result, "inputs":view.inputs}),
            );
            // A single object of optional inputs would require nulls for unrelated views in strict schemas.
            let mut properties = Map::new();
            for (name, options) in &view.inputs {
                let mut property = json!({"type":"string"});
                if !options.is_empty() {
                    property["enum"] = json!(options);
                }
                properties.insert(name.clone(), property);
            }
            inputs.push(json!({
                "type":"object", "properties":properties,
                "required":view.inputs.keys().collect::<Vec<_>>(), "additionalProperties":false
            }));
        }
        Tool::dynamic(
            SHOW,
            localization::replace(
                "filament-panels::agent.view.tool",
                &[("views", Value::Object(definitions).to_string())],
            ),
            json!({"type":"object", "properties":{
                "view":{"type":"string", "enum":views.iter().map(|view| &view.name).collect::<Vec<_>>()},
                "inputs":{"anyOf":inputs}
            }, "required":["view","inputs"], "additionalProperties":false}),
            move |_, arguments| {
                let key = if ViewRequest::parse(&views, &arguments).is_some() {
                    "filament-panels::agent.view.requested"
                } else {
                    "filament-panels::agent.view.not_shown"
                };
                async move { Ok(ToolOutput::text(localization::get(key))) }
            },
        )
    }
}

impl From<Vec<View>> for Prop<Vec<View>> {
    fn from(views: Vec<View>) -> Self {
        Self::fixed(views)
    }
}

impl<const N: usize> From<[View; N]> for Prop<Vec<View>> {
    fn from(views: [View; N]) -> Self {
        Self::fixed(views.into())
    }
}

fn checked_name(name: String) -> String {
    let trimmed = name.trim();
    let numeric =
        trimmed.bytes().any(|byte| byte.is_ascii_digit()) && trimmed.parse::<f64>().is_ok();
    assert!(
        !trimmed.is_empty() && !numeric,
        "expected a non-numeric agent view or input name"
    );
    name
}

#[derive(Serialize, Deserialize)]
pub(super) struct ViewRequest {
    pub name: String,
    inputs: Map<String, Value>,
    pub result: bool,
}

impl ViewRequest {
    pub fn parse(views: &[View], arguments: &Value) -> Option<Self> {
        let name = arguments["view"].as_str()?;
        let inputs = arguments["inputs"].as_object()?;
        let view = views.iter().find(|view| view.name == name)?;
        (arguments.as_object()?.len() == 2 && view.accepts(inputs)).then(|| Self {
            name: view.name.clone(),
            inputs: inputs.clone(),
            result: view.result,
        })
    }

    pub fn available(&self, views: &[View]) -> bool {
        views.iter().any(|view| {
            view.name == self.name && view.result == self.result && view.accepts(&self.inputs)
        })
    }
}
