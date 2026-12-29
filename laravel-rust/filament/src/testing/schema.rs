use std::collections::HashSet;

use serde_json::Value;

use super::form::Form;
use crate::expression::{Node, blank};

#[derive(Debug)]
pub(super) struct Component<'a> {
    pub node: &'a Value,
    pub form: Option<&'a Form>,
    pub hidden: bool,
}

impl Component<'_> {
    pub fn props(&self) -> Value {
        let mut props = self.node["props"].clone();
        if let Some(expressions) = self.node["expressions"].as_object() {
            for (name, expression) in expressions {
                props[name] = resolve(expression, self.form);
            }
        }
        props
    }

    pub fn value(&self) -> Value {
        let mut props = self.props();
        if let Some(name) = props["name"].as_str() {
            return self
                .form
                .and_then(|form| form.state.get(name))
                .unwrap_or_else(|| panic!("no state for [{name}]"))
                .clone();
        }
        if self.node["type"] == "text-entry"
            && let Some(items) = props["items"].as_array()
        {
            if let [item] = items.as_slice() {
                return item["text"].clone();
            }
            return items.iter().map(|item| item["text"].clone()).collect();
        }
        props
            .get_mut("state")
            .expect("component has no state")
            .take()
    }
}

pub(super) fn components<'a>(
    schema: &'a [Value],
    form: Option<&'a Form>,
) -> impl Iterator<Item = Component<'a>> {
    walk_components(schema, form, false)
}

pub(super) fn table_components<'a>(
    node: &'a Value,
    form: Option<&'a Form>,
) -> impl Iterator<Item = Component<'a>> {
    walk_components(std::slice::from_ref(node), form, true)
}

fn walk_components<'a>(
    schema: &'a [Value],
    form: Option<&'a Form>,
    stop_at_tables: bool,
) -> impl Iterator<Item = Component<'a>> {
    let mut stack = vec![(schema.iter(), false)];
    std::iter::from_fn(move || {
        loop {
            let (siblings, parent_hidden) = stack.last_mut()?;
            let Some(node) = siblings.next() else {
                stack.pop();
                continue;
            };
            if stop_at_tables && node["type"] == "table" {
                continue;
            }
            let hidden = *parent_hidden
                || node["hidden"] == true
                || node
                    .get("hiddenWhen")
                    .is_some_and(|expression| resolve(expression, form) == true);
            if node["type"] != "form"
                && let Some(children) = node["schema"].as_array()
            {
                stack.push((children.iter(), hidden));
            }
            return Some(Component { node, form, hidden });
        }
    })
}

pub(super) fn field_names(schema: &[Value]) -> HashSet<String> {
    let mut names = HashSet::new();
    let mut stack = vec![schema];
    while let Some(nodes) = stack.pop() {
        for node in nodes {
            if node["hidden"] == true {
                continue;
            }
            let lazy = &node["lazyLoaded"];
            if lazy["target"] == "schema"
                && let Some(fields) = lazy["fields"].as_array()
            {
                names.extend(fields.iter().filter_map(Value::as_str).map(str::to_owned));
            }
            let props = &node["props"];
            let children = node["schema"].as_array();
            if let Some(name) = props["name"].as_str() {
                names.insert(name.to_owned());
                if let (Some(identity), Some(items)) = (props["itemIdentity"].as_str(), children) {
                    for item in items
                        .iter()
                        .filter_map(|item| item["props"]["item"].as_str())
                    {
                        names.insert(format!("{name}.{item}.{identity}"));
                    }
                }
            }
            if let Some(children) = children {
                stack.push(children);
            }
        }
    }
    names
}

pub(super) fn replace_nodes(schema: &mut [Value], replacements: &Value) {
    for node in schema {
        if let Some(replacement) = node["key"].as_str().and_then(|key| replacements.get(key)) {
            *node = replacement.clone();
        } else if let Some(children) = node.get_mut("schema").and_then(Value::as_array_mut) {
            replace_nodes(children, replacements);
        }
    }
}

pub(super) fn resolve(expression: &Value, form: Option<&Form>) -> Value {
    if let Some(candidates) = expression["entryState"].as_array() {
        return candidates
            .iter()
            .map(|candidate| resolve(candidate, form))
            .find(|value| !value.is_array() && !value.is_object() && !blank(value))
            .unwrap_or_default();
    }
    decode(expression).evaluate_with(&|path| {
        form.filter(|form| form.names.contains(path))
            .map_or(Value::Null, |form| form.state[path].clone())
    })
}

fn decode(expression: &Value) -> Node {
    let boxed = |value: &Value| Box::new(decode(value));
    if let Some(subject) = expression.get("switch") {
        return Node::Switch {
            subject: boxed(subject),
            cases: expression["cases"]
                .as_array()
                .unwrap()
                .iter()
                .map(|case| (case[0].clone(), decode(&case[1])))
                .collect(),
            otherwise: boxed(&expression["otherwise"]),
        };
    }
    let (operator, arguments) = expression.as_object().unwrap().iter().next().unwrap();
    let list = || arguments.as_array().unwrap().iter().map(decode).collect();
    match operator.as_str() {
        "state" => Node::State(arguments.as_str().unwrap().to_owned()),
        "value" => Node::Value(arguments.clone()),
        "eq" => Node::Eq(boxed(&arguments[0]), boxed(&arguments[1])),
        "in" => Node::In(boxed(&arguments[0]), boxed(&arguments[1])),
        "gt" => Node::Gt(boxed(&arguments[0]), boxed(&arguments[1])),
        "lt" => Node::Lt(boxed(&arguments[0]), boxed(&arguments[1])),
        "not" => Node::Not(boxed(arguments)),
        "filled" => Node::Filled(boxed(arguments)),
        "all" => Node::All(list()),
        "any" => Node::Any(list()),
        "if" => Node::If(
            boxed(&arguments[0]),
            boxed(&arguments[1]),
            boxed(&arguments[2]),
        ),
        _ => panic!("unknown expression [{operator}]"),
    }
}
