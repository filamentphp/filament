use std::collections::BTreeMap;
use std::collections::hash_map::RandomState;
use std::hash::BuildHasher;
use std::sync::Arc;
use std::sync::atomic::{AtomicU64, Ordering};

use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde::de::IgnoredAny;
use serde_json::{Map, Value, json};

use super::field::{Resolved, valid_item_key};
use super::{Field, FieldBase, validation_attribute};
use crate::Context;
use crate::schema::{Component, Inner, Method};

/// A list of items that each hold the same fields, which the user adds, deletes, duplicates and
/// reorders.
///
/// Each item has a key, which the server makes when the form fills or the user adds the item,
/// and which follows the repeater's key and state path: a `name` field in the item `k3f9` of a
/// `members` repeater has the state path `members.k3f9.name`. Callbacks inside an item read its
/// fields with [`Context::get`], such as `context.get("name")`, and the fields beside the
/// repeater with `../../`. The submit handler receives the items as a list in order, without
/// their keys, and [`Form::fill_using`](super::Form::fill_using) fills them from a list.
#[derive(Clone, Debug)]
pub struct Repeater {
    pub(super) field: FieldBase,
    pub(crate) schema: Arc<Vec<Component>>,
    add_label: Option<String>,
}

field_builders!(Repeater);

/// The method names of a repeater, which change its items.
const ADD: &str = "add";
const DELETE: &str = "delete";
const DUPLICATE: &str = "duplicate";
const REORDER: &str = "reorder";

impl Repeater {
    /// Creates a repeater for the form value `name`. Until [`Repeater::label`] sets one, its
    /// label comes from the name.
    #[must_use]
    pub fn make(name: impl Into<String>) -> Self {
        Self {
            field: FieldBase::new(name.into()),
            schema: Arc::default(),
            add_label: None,
        }
    }

    /// Sets the components inside each item. Components of different types need `.into()`.
    #[must_use]
    pub fn schema(mut self, schema: impl IntoIterator<Item = impl Into<Component>>) -> Self {
        self.schema = Arc::new(schema.into_iter().map(Into::into).collect());
        self
    }

    /// Sets the label of the button that adds an item, which is "Add to" and the repeater's
    /// label until it's set.
    #[must_use]
    pub fn add_label(mut self, label: impl Into<String>) -> Self {
        self.add_label = Some(label.into());
        self
    }

    /// A required repeater needs an item. Its value is its items, by key.
    pub(super) fn validate(value: &Value, resolved: &Resolved) -> Option<String> {
        let label = validation_attribute(&resolved.label);

        match value {
            Value::Object(items) if items.is_empty() && resolved.required => {
                Some(format!("The {label} field is required."))
            }
            Value::Object(_) => None,
            _ => Some(format!("The {label} field must be a list.")),
        }
    }

    pub(super) fn props(&self, resolved: &Resolved) -> Value {
        json!({
            "addLabel": self
                .add_label
                .clone()
                .unwrap_or_else(|| format!("Add to {}", validation_attribute(&resolved.label))),
        })
    }

    /// The methods that change the repeater's items, which the browser sends in turn with the
    /// form's other changes: `add`, `delete` and `duplicate` with `{ "item": key }`, and
    /// `reorder` with `{ "items": [keys] }`, which must hold every item once.
    pub(super) fn methods(&self) -> BTreeMap<String, Method> {
        #[derive(Deserialize)]
        struct Item {
            item: String,
        }

        #[derive(Deserialize)]
        struct Items {
            items: Vec<String>,
        }

        let name = self.field.name.clone();
        let path = move |context: &Context| super::join(&context.container(), &name);

        let add = {
            let path = path.clone();
            Method::new(true, move |context: Context, _: IgnoredAny| {
                let path = path(&context);
                async move {
                    let mut items = items(&context, &path);
                    items.insert(new_key(&items), Value::Object(Map::new()));
                    context.state().set(&path, Value::Object(items));
                    Ok(Value::Null)
                }
            })
        };
        let delete = {
            let path = path.clone();
            Method::new(true, move |context: Context, Item { item }: Item| {
                let path = path(&context);
                async move {
                    let mut items = items(&context, &path);
                    items.shift_remove(&item).ok_or_else(|| unknown(&item))?;
                    context.state().set(&path, Value::Object(items));
                    Ok(Value::Null)
                }
            })
        };
        let duplicate = {
            let path = path.clone();
            Method::new(true, move |context: Context, Item { item }: Item| {
                let path = path(&context);
                async move {
                    let items = items(&context, &path);
                    let copy = items.get(&item).cloned().ok_or_else(|| unknown(&item))?;
                    let key = new_key(&items);
                    let mut duplicated = Map::new();

                    for (existing, value) in items {
                        let after = existing == item;
                        duplicated.insert(existing, value);

                        if after {
                            duplicated.insert(key.clone(), copy.clone());
                        }
                    }

                    context.state().set(&path, Value::Object(duplicated));
                    Ok(Value::Null)
                }
            })
        };
        let reorder = Method::new(true, move |context: Context, Items { items: order }: Items| {
            let path = path(&context);
            async move {
                let mut items = items(&context, &path);

                let distinct: std::collections::BTreeSet<&String> = order.iter().collect();

                if distinct.len() != items.len()
                    || order.len() != items.len()
                    || order.iter().any(|key| !items.contains_key(key))
                {
                    return Err(InvalidInput::new()
                        .with("arguments.items", "The items must hold each item once.")
                        .into());
                }

                let reordered: Map<String, Value> = order
                    .into_iter()
                    .filter_map(|key| items.shift_remove(&key).map(|value| (key, value)))
                    .collect();
                context.state().set(&path, Value::Object(reordered));
                Ok(Value::Null)
            }
        });

        BTreeMap::from([
            (ADD.to_owned(), add),
            (DELETE.to_owned(), delete),
            (DUPLICATE.to_owned(), duplicate),
            (REORDER.to_owned(), reorder),
        ])
    }
}

/// The items of the repeater at `path`, by key, in order.
fn items(context: &Context, path: &str) -> Map<String, Value> {
    match context.state().get(path) {
        Value::Object(items) => items,
        _ => Map::new(),
    }
}

fn unknown(item: &str) -> laravel::Error {
    InvalidInput::new()
        .with("arguments.item", format!("The repeater has no item \"{item}\"."))
        .into()
}

/// A key for a new item that none of `items` has: eight random letters and digits.
pub(crate) fn new_key(items: &Map<String, Value>) -> String {
    static COUNTER: AtomicU64 = AtomicU64::new(0);

    loop {
        let mut seed = RandomState::new().hash_one(COUNTER.fetch_add(1, Ordering::Relaxed));
        let key: String = (0..8)
            .map(|_| {
                let digit = (seed % 36) as u32;
                seed /= 36;
                char::from_digit(digit, 36).unwrap_or('0')
            })
            .collect();

        if valid_item_key(&key) && !items.contains_key(&key) {
            return key;
        }
    }
}

impl From<Repeater> for Component {
    fn from(repeater: Repeater) -> Self {
        Component(std::sync::Arc::new(Inner::Field(Field::Repeater(repeater))))
    }
}
