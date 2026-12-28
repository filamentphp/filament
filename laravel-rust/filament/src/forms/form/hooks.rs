use std::collections::{HashMap, HashSet};
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde_json::{Map, Value};

use super::values::{RESOLVE_LIMIT, validate_browser_values};
use super::{Form, MAX_HOOKED_CHANGES};
use crate::Context;
use crate::tree::{Entry, Tree};

impl Form {
    /// Runs the `after_state_updated()` hooks of the fields at the state paths in `updated`,
    /// which [`last_changes`] gives once each, in the order of their last change, each with
    /// `context` and so with the values the ones before it set, and with its field's value in
    /// `old` as [`Context::old`]. Hooks of fields that are disabled or hidden for the current
    /// values, or that aren't in the form, are skipped. The hooks of the components around them
    /// run once these did, with [`Form::run_bubbled`].
    pub(crate) async fn run_hooks(
        &self,
        context: &Context,
        key: &str,
        updated: &[String],
        input: &Map<String, Value>,
        old: &Map<String, Value>,
    ) -> laravel::Result<HashMap<String, HashSet<String>>> {
        let mut ran = HashMap::new();
        let mut later =
            (updated.len() > 1).then(|| Arc::new(updated.iter().cloned().collect::<HashSet<_>>()));
        for path in updated {
            if let Some(later) = &mut later {
                Arc::make_mut(later).remove(path);
            }
            // The hooks before may have changed which fields there are.
            let tree = self.tree(context, key, context.state()).await?;
            let indexes: Vec<usize> = tree.fields_at(path).map(|(index, _)| index).collect();

            // Fields that share the state path each run their own hook.
            for index in indexes {
                let (hidden, disabled) = tree
                    .hidden_disabled(index, context, context.state())
                    .await?;

                if hidden || disabled {
                    continue;
                }

                let entry = &tree.entries[index];
                let field = entry.field().expect("the entry is a field");

                // A collection and its children can change together. Run its hook once during bubbling.
                if field.item_schema().is_some() {
                    continue;
                }

                if let Some(hook) = field.after_state_updated() {
                    // Without an old value, a hook gets `null`, even for a multiple select.
                    let here = tree.at(context, index);
                    let old = match old.get(path).filter(|old| !old.is_null()) {
                        Some(old) => {
                            field.validate_browser_state(path, old)?;
                            field
                                .to_browser(&here, context.state(), old.clone())
                                .await?
                        }
                        None => Value::Null,
                    };
                    let mut here = here.with_old(old);
                    here.later_updates = later.clone();
                    let before = context.state().version();
                    hook.run(here).await?;
                    if before != context.state().version()
                        && tree.entries.iter().any(|entry| entry.dynamic)
                    {
                        let resolved = self.tree(context, key, context.state()).await?;
                        validate_browser_values(&resolved, &resolved.values, input)?;
                    }
                    ran.entry(path.clone())
                        .or_insert_with(HashSet::new)
                        .insert(entry.key.clone().expect("a field has a key"));
                }
            }
        }

        Ok(ran)
    }

    /// Runs the hooks of the components around what `changed`, once each, those deepest inside
    /// the form first, skipping hidden and disabled ones. Which components are around a change
    /// is worked out from the form as it is before each hook runs, as a field's own hook is: a
    /// hook belongs to whatever holds the changed value now, so a component that an earlier
    /// hook replaced, such as by changing what a `schema()` callback returns, doesn't run,
    /// and the one that now holds the value does. A component is known by the change it's
    /// around and how many hooked components around it are outside it, so one that ran stays
    /// run when a hook moves it, such as by adding a component before it, or replaces it with
    /// another at that level. Hooks that keep adding components with hooks around a change fail
    /// the request. For a pending validating action, remember which of its own hooked
    /// levels have already run, even if the action later hides the edited field.
    ///
    /// The form's own hooks run last, once a request, after a change inside it: `form_hook_ran`
    /// remembers that they did.
    pub(crate) async fn run_bubbled(
        &self,
        context: &Context,
        key: &str,
        changed: &[Changed],
        direct: &HashMap<String, HashSet<String>>,
        pending_action: Option<&str>,
        form_hook_ran: &mut bool,
    ) -> laravel::Result<Vec<usize>> {
        let mut shared = Vec::new();
        let mut any_change = false;
        // Each run component, as the change, which component holding it, and how many hooked
        // components outside it.
        let mut ran: Vec<(usize, usize, usize)> = Vec::new();
        let mut runs = 0;
        let mut limit = None;

        loop {
            let tree = self.tree(context, key, context.state()).await?;
            let mut chains = Vec::new();

            for (change, around) in changed.iter().enumerate() {
                for (start, chain) in around.starts(&tree, context).await?.into_iter().enumerate() {
                    // Only hooked components count as levels, from the outside in, so a hook
                    // that adds, removes or replaces components inside itself doesn't shift the
                    // levels of the hooks around it, which run after it.
                    let chain: Vec<usize> = hooked_levels(&tree, chain).collect();
                    chains.push((change, start, chain));
                    any_change = true;
                }
            }

            let mut next: Option<usize> = None;
            let mut pending: Vec<usize> = Vec::new();

            for (change, start, chain) in &chains {
                for (level, index) in chain.iter().copied().enumerate() {
                    let entry = &tree.entries[index];

                    // A slot edit must not repeat its owner's direct hook, even if it
                    // moved as the schema changed. A writing method is a separate change.
                    if matches!(changed[*change], Changed::Path(_))
                        && let (Some(path), Some(key)) = (&entry.path, &entry.key)
                        && direct.get(path).is_some_and(|keys| keys.contains(key))
                    {
                        continue;
                    }

                    if ran.contains(&(*change, *start, level))
                        || matches!(&changed[*change], Changed::Component { bubbled, .. } if bubbled.contains(&level))
                    {
                        continue;
                    }

                    if !pending.contains(&index) {
                        pending.push(index);
                    }

                    if next.is_none_or(|next| depth(&tree.entries[next]) < depth(entry)) {
                        next = Some(index);
                    }
                }
            }

            let Some(index) = next else {
                if any_change
                    && !*form_hook_ran
                    && let Some(hook) = &self.after_state_updated
                {
                    *form_hook_ran = true;
                    hook.run(tree.root(context)).await?;
                }
                return Ok(shared);
            };

            // Every hook due at first runs, and a few more that the hooks' changes add.
            if runs >= *limit.get_or_insert(pending.len() + RESOLVE_LIMIT) {
                return Err(laravel::Error::msg(format!(
                    "the components of the form `{key}` kept changing as their hooks ran"
                )));
            }

            runs += 1;

            for (change, start, chain) in &chains {
                for (level, _) in chain.iter().enumerate().filter(|(_, at)| **at == index) {
                    ran.push((*change, *start, level));
                }
            }

            let entry = &tree.entries[index];
            let (hidden, disabled) = tree
                .hidden_disabled(index, context, context.state())
                .await?;

            if !hidden
                && !disabled
                && let Some(hook) = entry.hook()
            {
                if let Some(action) = pending_action.and_then(|key| tree.index_of(key))
                    && let Some(level) = hooked_levels(&tree, tree.with_ancestors(action))
                        .position(|ancestor| ancestor == index)
                {
                    shared.push(level);
                }
                hook.run(tree.at(context, index)).await?;
            }
        }
    }
}

/// What changed in a request, whose surrounding components' hooks run once the fields' own did.
pub(crate) enum Changed {
    /// The value at a state path, which the user changed.
    Path(String),
    /// The writing component and its tree before the write. A method can
    /// remove its own component, such as a delete button inside a repeater item.
    Component {
        tree: Arc<Tree>,
        index: usize,
        bubbled: Vec<usize>,
    },
}

impl Changed {
    /// For each component that holds the change now, it and the components around it, innermost
    /// first: those around each shown, enabled field at the path, or the component at the key
    /// and those around it.
    async fn starts(&self, tree: &Tree, context: &Context) -> laravel::Result<Vec<Vec<usize>>> {
        match self {
            Self::Path(path) => {
                let mut starts = Vec::new();

                for (index, field) in tree.fields_at(path) {
                    let (hidden, disabled) = tree
                        .hidden_disabled(index, context, context.state())
                        .await?;

                    if !hidden && !disabled {
                        starts.push(if field.item_schema().is_some() {
                            tree.with_ancestors(index)
                        } else {
                            tree.ancestors(index)
                        });
                    }
                }

                Ok(starts)
            }
            Self::Component {
                tree: before,
                index,
                ..
            } => Ok(before
                .with_ancestors(*index)
                .into_iter()
                .find_map(|index| {
                    let previous = &before.entries[index];
                    if let Some(key) = &previous.key {
                        return tree.index_of(key);
                    }
                    // A fixed unkeyed layout can survive losing a dynamic child. A
                    // replacement at the same position or another item isn't that layout.
                    let component = previous.component.as_ref()?;
                    tree.entries.iter().position(|entry| {
                        entry.keys == previous.keys
                            && entry.container == previous.container
                            && entry
                                .component
                                .as_ref()
                                .is_some_and(|current| Arc::ptr_eq(&component.0, &current.0))
                    })
                })
                .map(|index| tree.with_ancestors(index))
                .into_iter()
                .collect()),
        }
    }
}

/// The state paths in `updated` that are the form's fields in `tree`, each once, in the place of
/// its last change. Reject excessive hooked changes before running any hook.
pub(crate) fn last_changes(
    tree: &Tree,
    updated: &[String],
    form_hooked: bool,
) -> laravel::Result<Vec<String>> {
    let mut last = HashMap::new();

    for (position, path) in updated.iter().enumerate() {
        if tree.fields_at(path).next().is_some() {
            last.insert(path.as_str(), position);
        }
    }

    // Each hook can change the schema and force another resolution.
    let hooked = last
        .keys()
        .filter(|path| {
            tree.fields_at(path)
                .any(|(index, _)| form_hooked || tree.has_hooks(index))
        })
        .count();
    if hooked > MAX_HOOKED_CHANGES {
        return Err(InvalidInput::new()
            .with(
                "updated",
                crate::localization::get("filament-forms::validation.form.too_many_changes"),
            )
            .into());
    }

    Ok(updated
        .iter()
        .enumerate()
        .filter(|(position, path)| last.get(path.as_str()) == Some(position))
        .map(|(_, path)| path.clone())
        .collect())
}

fn hooked_levels(tree: &Tree, chain: Vec<usize>) -> impl Iterator<Item = usize> {
    chain
        .into_iter()
        .rev()
        .filter(|index| tree.entries[*index].hook().is_some())
}

/// How deep inside the form the entry is.
fn depth(entry: &Entry) -> usize {
    entry.location.matches('/').count()
}
