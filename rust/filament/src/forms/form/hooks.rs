use serde_json::{Map, Value};

use super::Form;
use crate::Context;
use crate::tree::{Entry, Tree};

impl Form {
    /// Runs the `after_state_updated()` hooks of the fields at the state paths in `updated`,
    /// in the order of their last change, each with `context` and so with the values the ones
    /// before it set, and with its field's value in `old` as [`Context::old`]. Hooks of fields
    /// that are disabled or hidden for the current values, or that aren't in the form, are
    /// skipped. Returns the components around those fields that have hooks,
    /// which run once these did, with [`Form::run_bubbled`].
    pub(crate) async fn run_hooks(
        &self,
        context: &Context,
        key: &str,
        updated: &[String],
        old: &Map<String, Value>,
    ) -> laravel::Result<Vec<Bubbled>> {
        let mut bubbled = Vec::new();

        for (position, path) in updated.iter().enumerate() {
            // A field changed more than once runs once, in the place of its last change.
            if updated[position + 1..].contains(path) {
                continue;
            }

            // The hooks before may have changed which fields there are.
            let tree = self.tree(context, key, context.state()).await?;
            let indexes: Vec<usize> = tree.fields_at(path).map(|(index, _)| index).collect();

            // Fields that share the state path each run their own hook.
            for index in indexes {
                let (hidden, disabled) = tree.hidden_disabled(index, context, context.state()).await?;

                if hidden || disabled {
                    continue;
                }

                let entry = &tree.entries[index];
                let field = entry.field().expect("the entry is a field");

                if let Some(hook) = field.after_state_updated() {
                    // Without an old value, a hook gets `null`, even for a multiple select.
                    let old = old
                        .get(path)
                        .filter(|old| !old.is_null())
                        .map_or(Value::Null, |old| field.hydrate(old.clone()));
                    hook.run(context.at(&entry.container).with_old(old)).await?;
                }

                bubble(&tree, tree.ancestors(index), &mut bubbled);
            }
        }

        Ok(bubbled)
    }

    /// Runs the hooks of the `bubbled` components once each, those deepest inside the form
    /// first, skipping those no longer in the form, hidden or disabled. A component that an
    /// earlier hook replaced, such as by changing what a `schema_using()` callback returns, is
    /// no longer there, even in the same place.
    pub(crate) async fn run_bubbled(
        &self,
        context: &Context,
        key: &str,
        mut bubbled: Vec<Bubbled>,
    ) -> laravel::Result<()> {
        bubbled.sort_by_key(|found| std::cmp::Reverse(found.location.matches('/').count()));

        for found in bubbled {
            let tree = self.tree(context, key, context.state()).await?;
            let Some(index) = tree.entries.iter().position(|entry| Bubbled::of(entry) == found) else {
                continue;
            };
            let entry = &tree.entries[index];
            let Some(hook) = entry.hook() else {
                continue;
            };
            let (hidden, disabled) = tree.hidden_disabled(index, context, context.state()).await?;

            if !hidden && !disabled {
                hook.run(context.at(&entry.container)).await?;
            }
        }

        Ok(())
    }
}

/// A component whose hook runs once the hooks of the fields inside it did: where it was, and
/// its key and type, which tell whether the component there is still the same one.
#[derive(PartialEq)]
pub(crate) struct Bubbled {
    location: String,
    key: Option<String>,
    kind: String,
    /// A layout component's fixed props, such as a section's heading.
    props: Option<Value>,
}

impl Bubbled {
    fn of(entry: &Entry) -> Self {
        Self {
            location: entry.location.clone(),
            key: entry.key.clone(),
            kind: entry.kind().to_owned(),
            props: entry.static_props().cloned(),
        }
    }
}

/// Adds the components among `indexes` that have hooks to `bubbled`, once each.
pub(super) fn bubble(tree: &Tree, indexes: impl IntoIterator<Item = usize>, bubbled: &mut Vec<Bubbled>) {
    for index in indexes {
        let entry = &tree.entries[index];

        let found = Bubbled::of(entry);

        if entry.hook().is_some() && !bubbled.contains(&found) {
            bubbled.push(found);
        }
    }
}
