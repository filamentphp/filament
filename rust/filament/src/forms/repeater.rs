use std::collections::BTreeMap;
use std::collections::hash_map::RandomState;
use std::hash::BuildHasher;
use std::sync::Arc;
use std::sync::atomic::{AtomicU64, Ordering};

use serde::Deserialize;
use serde::de::IgnoredAny;
use serde_json::{Map, Value, json};

use super::{BoxFuture, Field, FieldBase, Prop, ResolvedField, join, valid_item_key};
use crate::Context;
use crate::schema::{Component, Method};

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
    add_label: Prop<Option<String>>,
    max_items: Prop<usize>,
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
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            field: FieldBase::new("repeater", name),
            schema: Arc::default(),
            add_label: Prop::fixed(None),
            max_items: Prop::fixed(super::DEFAULT_MAX_ITEMS),
        }
    }

    /// Sets the components inside each item. Components of different types need `.into()`.
    #[must_use]
    pub fn schema(mut self, schema: impl IntoIterator<Item = impl Into<Component>>) -> Self {
        self.schema = Arc::new(schema.into_iter().map(Into::into).collect());
        self
    }

    /// Sets the label of the button that adds an item, which is "Add to" and the repeater's
    /// label until it's set to text that isn't empty.
    #[must_use]
    pub fn add_label(mut self, label: impl Into<String>) -> Self {
        self.add_label = Prop::fixed(super::non_empty(label.into()));
        self
    }

    /// Works out the label of the button that adds an item from the [`Context`] each time the
    /// form renders, such as from how many items there are.
    #[must_use]
    pub fn add_label_using<F, Fut>(mut self, label: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: std::future::Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.add_label = Prop::using_map(label, super::non_empty);
        self
    }

    /// Sets the most items the repeater holds, [`DEFAULT_MAX_ITEMS`](super::DEFAULT_MAX_ITEMS)
    /// until it's set. The user can't add or duplicate items past it, and a request with more
    /// fails with a `422`. Keep it as low as the form needs, since every item's components
    /// resolve for each request.
    #[must_use]
    pub fn max_items(mut self, max: usize) -> Self {
        self.max_items = Prop::fixed(max);
        self
    }

    /// Works out the most items the repeater holds from the [`Context`] each time it's needed,
    /// as [`Repeater::max_items`] sets it.
    #[must_use]
    pub fn max_items_using<F, Fut>(mut self, max: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: std::future::Future<Output = laravel::Result<usize>> + Send + 'static,
    {
        self.max_items = Prop::using(max);
        self
    }
}

impl Field for Repeater {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let add_label = self
                .add_label
                .resolve(context)
                .await?
                .unwrap_or_else(|| format!("Add to {}", field.validation_label()));

            Ok(json!({ "addLabel": add_label }))
        })
    }

    /// The methods that change the repeater's items, which the browser sends in turn with the
    /// form's other changes: `add`, `delete` and `duplicate` with `{ "item": key }`, and
    /// `reorder` with `{ "items": [keys] }`. An item that's gone, such as one deleted in another
    /// request, changes nothing, `reorder` puts the items it names first, in that order, and
    /// the others after them, as they were, and `add` and `duplicate` change nothing once the
    /// repeater holds its most items.
    fn methods(&self) -> BTreeMap<String, Method> {
        #[derive(Deserialize)]
        struct Item {
            item: String,
        }

        #[derive(Deserialize)]
        struct Items {
            items: Vec<String>,
        }

        let name = self.field.name.clone();
        let path = move |context: &Context| join(&context.container(), &name);

        let add = {
            let path = path.clone();
            let max_items = self.max_items.clone();
            Method::write(move |context: Context, _: IgnoredAny| {
                let path = path(&context);
                let max_items = max_items.clone();
                async move {
                    let mut items = items(&context, &path);

                    if items.len() >= max_items.resolve(&context).await? {
                        return Ok(Value::Null);
                    }

                    items.insert(new_key(&items), Value::Object(Map::new()));
                    context.state().set(&path, Value::Object(items));
                    Ok(Value::Null)
                }
            })
        };
        let delete = {
            let path = path.clone();
            Method::write(move |context: Context, Item { item }: Item| {
                let path = path(&context);
                async move {
                    let mut items = items(&context, &path);

                    if items.shift_remove(&item).is_some() {
                        context.state().set(&path, Value::Object(items));
                    }

                    Ok(Value::Null)
                }
            })
        };
        let duplicate = {
            let path = path.clone();
            let max_items = self.max_items.clone();
            Method::write(move |context: Context, Item { item }: Item| {
                let path = path(&context);
                let max_items = max_items.clone();
                async move {
                    let items = items(&context, &path);
                    let Some(copy) = items.get(&item).cloned() else {
                        return Ok(Value::Null);
                    };

                    if items.len() >= max_items.resolve(&context).await? {
                        return Ok(Value::Null);
                    }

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
        let reorder = Method::write(move |context: Context, Items { items: order }: Items| {
            let path = path(&context);
            async move {
                // One pass, since the browser decides how many keys it sends.
                let mut items = items(&context, &path);
                let mut reordered = Map::new();

                for key in order {
                    if let Some(value) = items.get_mut(&key).map(Value::take)
                        && !reordered.contains_key(&key)
                    {
                        reordered.insert(key, value);
                    }
                }

                let rest: Vec<_> = items
                    .into_iter()
                    .filter(|(key, _)| !reordered.contains_key(key))
                    .collect();
                reordered.extend(rest);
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

    fn item_schema(&self) -> Option<&[Component]> {
        Some(&self.schema)
    }

    fn max_items<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, usize> {
        Box::pin(self.max_items.resolve(context))
    }
}

/// The items of the repeater at `path`, by key, in order.
fn items(context: &Context, path: &str) -> Map<String, Value> {
    match context.state().get(path) {
        Value::Object(items) => items,
        _ => Map::new(),
    }
}

/// A key for a new item that none of `items` has: eight random letters and digits.
fn new_key(items: &Map<String, Value>) -> String {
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
