use std::collections::BTreeSet;
use std::sync::Arc;

use serde_json::{Map, Value};

use super::Form;
use crate::Context;
use crate::forms::field::{skeleton, valid_item_key};
use crate::forms::{Field, FormState, get_path, item_keys, set_path};
use crate::tree::Tree;

impl Form {
    /// Gives each field of the form that has no value in `values` the one `source` returns for
    /// it, or its default, until the fields that appear for the new values have one too. Returns
    /// the form's components for the final values.
    async fn fill_missing(
        &self,
        context: &Context,
        key: &str,
        values: &mut Map<String, Value>,
        mut source: impl FnMut(&dyn Field, &str) -> Option<Value> + Send,
    ) -> laravel::Result<Arc<Tree>> {
        for _ in 0..RESOLVE_LIMIT {
            let tree = self.tree(context, key, &FormState::new(values.clone())).await?;
            let mut changed = false;

            for (_, field, path) in tree.fields() {
                if get_path(values, path).is_none() {
                    let value = source(field, path).unwrap_or_else(|| field.default());
                    set_path(values, path, value);
                    changed = true;
                }
            }

            if !changed {
                return Ok(tree);
            }
        }

        Err(unstable(key))
    }

    /// The form's initial values, as [`Form::initial_state`] returns them, which a request loads
    /// once, however many times it needs them, as filling them may query the database.
    async fn filled(&self, context: &Context, key: &str) -> laravel::Result<Map<String, Value>> {
        if let Some(values) = context.memo().fill(key) {
            return Ok(values);
        }

        let values = self.initial_state(context, key).await?.snapshot();
        context.memo().keep_fill(key, values.clone());

        Ok(values)
    }

    /// The form's initial values: each field's default, replaced by any filled value. A
    /// repeater filled with a list gets the keys `0`, `1` and so on, so its items have the
    /// same keys each time the form fills.
    pub(crate) async fn initial_state(&self, context: &Context, key: &str) -> laravel::Result<FormState> {
        let mut filled = match &self.fill {
            Some(fill) => match fill(context.with_state(Map::new())).await? {
                Value::Object(values) => values,
                Value::Null => Map::new(),
                _ => {
                    return Err(laravel::Error::msg(format!(
                        "The values of the form `{key}` aren't a JSON object."
                    )));
                }
            },
            None => Map::new(),
        };
        let mut values = Map::new();
        let tree = self
            .fill_missing(context, key, &mut values, |field, path| {
                let value = get_path(&filled, path)?.clone();

                if field.item_schema().is_none() {
                    return Some(field.to_browser(value));
                }

                // The items' fields find their values under the keys given here.
                let keyed = keyed(value);
                set_path(&mut filled, path, keyed.clone());
                Some(field.to_browser(keyed))
            })
            .await?;

        Ok(FormState::new(collect(&tree, &values)))
    }

    /// The values that validation and callbacks see for a request: each field's value in
    /// `input`, which is keyed by state path as the browser holds it, or its default, and each
    /// disabled field's initial value, since the user can't change it. Keys that aren't the
    /// fields' are dropped. Which fields there are, and which are disabled, is worked out from
    /// these values, so this repeats until they settle.
    pub(crate) async fn submitted_state(
        &self,
        context: &Context,
        key: &str,
        input: &Map<String, Value>,
    ) -> laravel::Result<FormState> {
        let mut values = Map::new();
        let mut disabled = BTreeSet::new();
        let mut initial = None;

        for _ in 0..RESOLVE_LIMIT {
            let tree = self
                .fill_missing(context, key, &mut values, |field, path| {
                    // A repeater's item keys become the items its fields' values nest under.
                    let value = input.get(path)?.clone();
                    Some(if field.item_schema().is_some() {
                        field.to_browser(value)
                    } else {
                        value
                    })
                })
                .await?;
            let state = FormState::new(values.clone());
            let mut newly = Vec::new();

            for (_, _, path) in tree.fields() {
                if !disabled.contains(path)
                    && !newly.contains(&path)
                    && tree.path_disabled(path, context, &state).await?
                {
                    newly.push(path);
                }
            }

            // The fields inside a disabled repeater reset with it, and the next pass finds
            // those of its initial items.
            let outer = newly.clone();
            newly.retain(|path| !outer.iter().any(|outer| inside(path, outer)));

            if newly.is_empty() {
                return Ok(FormState::new(collect(&tree, &values)));
            }

            if initial.is_none() {
                initial = Some(self.filled(context, key).await?);
            }

            for path in newly {
                // A field that wasn't there when the form filled, such as one in an item the
                // user added, starts with its default.
                let value = initial
                    .as_ref()
                    .and_then(|initial| get_path(initial, path).cloned())
                    .or_else(|| tree.fields_at(path).next().map(|(_, field)| field.default()))
                    .unwrap_or(Value::Null);
                set_path(&mut values, path, value);
                disabled.insert(path.to_owned());
            }
        }

        Err(unstable(key))
    }

    /// Gives each field without a value in `state` its default, such as those of a repeater's
    /// new item, or of fields that a `schema_using()` callback returns for the new values.
    pub(crate) async fn complete(&self, context: &Context, key: &str, state: &FormState) -> laravel::Result<()> {
        let before = state.snapshot();
        let mut values = before.clone();
        let tree = self.fill_missing(context, key, &mut values, |_, _| None).await?;

        for (_, field, path) in tree.fields() {
            if field.item_schema().is_none() && get_path(&before, path).is_none() {
                state.set(path, get_path(&values, path).cloned().unwrap_or(Value::Null));
            }
        }

        Ok(())
    }

    /// The values in `after` that the browser should set, by state path: those of the form's
    /// fields that differ from what it sent in `input` and aren't disabled for `after`, and
    /// those it has none for, a disabled one's as `before` holds it, in the
    /// type the frontend sends, as filled values are, and a repeater's as its item keys. The
    /// user can't change a disabled field, so neither can a hook.
    pub(crate) async fn changed_state(
        &self,
        context: &Context,
        key: &str,
        input: &Map<String, Value>,
        before: &FormState,
        after: &FormState,
    ) -> laravel::Result<Map<String, Value>> {
        let tree = self.tree(context, key, after).await?;
        let before = before.snapshot();
        let mut changes = Map::new();

        for (_, field, path) in tree.fields() {
            let sent = input.get(path).map(|sent| field.flat(field.to_browser(sent.clone())));
            let disabled = tree.path_disabled(path, context, after).await?;

            // The user can't change a disabled field, so neither can a hook: its value only
            // reaches the browser when it doesn't have one, as the request left it.
            let value = match get_path(&before, path) {
                Some(value) if disabled => value.clone(),
                _ => after.get(path),
            };
            let value = field.flat(field.to_browser(value));

            if sent.as_ref() != Some(&value) && (sent.is_none() || !disabled) {
                changes.insert(path.to_owned(), value);
            }
        }

        Ok(changes)
    }

    /// The form's state as the browser holds it: each field's, by state path, and a
    /// repeater's as its item keys in order.
    pub(crate) fn flat(tree: &Tree, state: &FormState) -> Map<String, Value> {
        tree.fields()
            .map(|(_, field, path)| (path.to_owned(), field.flat(state.get(path))))
            .collect()
    }
}

/// How many times a form's components may be resolved again as their values fill in.
pub(crate) const RESOLVE_LIMIT: usize = 32;

fn unstable(key: &str) -> laravel::Error {
    laravel::Error::msg(format!(
        "The components of the form `{key}` kept changing as their values filled in."
    ))
}

/// Whether the state path `path` is inside the state path `outer`.
pub(super) fn inside(path: &str, outer: &str) -> bool {
    path.strip_prefix(outer).is_some_and(|rest| rest.starts_with('.'))
}

/// A repeater's filled value keyed by item: a list gets the keys `0`, `1` and so on, and an
/// object keeps its keys, in sorted order, since a `HashMap` an app serializes has none. An
/// item that isn't an object is empty, and a key that can't key an item, as [`keyed_items`] says.
fn keyed(value: Value) -> Value {
    match value {
        Value::Object(items) => {
            let mut items: Vec<_> = items.into_iter().collect();
            items.sort_by(|(left, _), (right, _)| left.cmp(right));

            items_of(items.into_iter().collect())
        }
        Value::Array(list) => items_of(
            list.into_iter()
                .enumerate()
                .map(|(index, value)| (index.to_string(), value))
                .collect(),
        ),
        _ => Value::Object(Map::new()),
    }
}

/// A repeater's value as items keyed in order, when it isn't already: a list of item values,
/// such as a callback sets, gets the keys `0`, `1` and so on, and an object keeps its order. An
/// item that isn't an object is empty, and a key that can't key an item, such as one with a
/// `.`, gets the first unused number instead, so the same value gets the same keys each time.
/// `None` for items already keyed, a list of item keys as the browser sends it, or anything
/// else.
pub(crate) fn keyed_items(value: Value) -> Option<Value> {
    match value {
        Value::Array(list) if list.iter().any(|item| !item.is_string()) => Some(Value::Object(
            list.into_iter()
                .enumerate()
                .map(|(index, value)| (index.to_string(), value))
                .map(|(key, value)| {
                    (
                        key,
                        if value.is_object() {
                            value
                        } else {
                            Value::Object(Map::new())
                        },
                    )
                })
                .collect(),
        )),
        Value::Object(items)
            if items
                .iter()
                .any(|(key, value)| !valid_item_key(key) || !value.is_object()) =>
        {
            Some(items_of(items))
        }
        _ => None,
    }
}

/// `items` with each value an object and each key one that can key an item.
fn items_of(items: Map<String, Value>) -> Value {
    let mut taken: std::collections::HashSet<String> =
        items.keys().filter(|key| valid_item_key(key)).cloned().collect();
    let mut next = 0;
    let mut keyed = Map::new();

    for (key, value) in items {
        let key = if valid_item_key(&key) {
            key
        } else {
            while taken.contains(&next.to_string()) {
                next += 1;
            }

            taken.insert(next.to_string());
            next.to_string()
        };
        keyed.insert(
            key,
            if value.is_object() {
                value
            } else {
                Value::Object(Map::new())
            },
        );
    }

    Value::Object(keyed)
}

/// The values in `from` of the fields of `tree`, without those of fields no longer there.
fn collect(tree: &Tree, from: &Map<String, Value>) -> Map<String, Value> {
    let mut values = Map::new();

    for (_, field, path) in tree.fields() {
        let value = get_path(from, path).cloned().unwrap_or(Value::Null);
        let value = if field.item_schema().is_some() {
            skeleton(item_keys(&value))
        } else {
            value
        };
        set_path(&mut values, path, value);
    }

    values
}
