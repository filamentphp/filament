use std::collections::{BTreeMap, BTreeSet, HashSet};
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde_json::{Map, Value};

use super::Form;
use crate::Context;
use crate::forms::state::StateWrite;
use crate::forms::{Field, FormState, get_path, item_keys, set_path, skeleton, valid_item_key};
use crate::tree::{CachedFill, Tree};

#[derive(Clone, Copy)]
pub(super) enum Input<'a> {
    Flat(&'a Map<String, Value>),
    Argument(&'a FormState),
    State {
        state: &'a FormState,
        writes: &'a [StateWrite],
        before: &'a Tree,
        sent: &'a Map<String, Value>,
    },
}

impl Input<'_> {
    fn last_write(&self, path: &str) -> Option<&StateWrite> {
        let Self::State { writes, .. } = self else {
            return None;
        };
        writes.iter().rev().find(|write| match write {
            StateWrite::Explicit(root) => root == path || inside(path, root),
            StateWrite::Implicit(parent) => parent == path,
        })
    }

    pub(super) fn wrote(&self, path: &str) -> bool {
        matches!(self, Self::State { state, .. }
            if matches!(self.last_write(path), Some(StateWrite::Explicit(_)))
                && get_path(&state.snapshot(), path).is_some())
    }

    pub(super) fn implicit(&self, path: &str) -> bool {
        matches!(self.last_write(path), Some(StateWrite::Implicit(_)))
    }

    /// A hook can reveal a mapping or rebuild a row with only its selector.
    /// Keep browser edits unless the hook supplied its own value.
    fn reopens(
        &self,
        tree: &Tree,
        index: usize,
        field: &dyn Field,
        path: &str,
        reopened: &HashSet<String>,
    ) -> bool {
        let Self::State {
            state,
            before,
            sent,
            ..
        } = self
        else {
            return false;
        };
        if self.wrote(path) {
            return false;
        }
        if field.base().has_relationship() {
            // A hidden helper may have placed a default at this path. A partial
            // write also creates a list, but doesn't replace the browser's rows.
            if !self.implicit(path)
                && before
                    .fields_at(path)
                    .any(|(_, field)| field.base().has_relationship())
            {
                return false;
            }
        } else if !within(path, reopened)
            && (!field.base().has_attribute()
                || field.item_schema().is_some()
                || !sent.contains_key(path)
                || get_path(&state.snapshot(), path).is_some())
        {
            return false;
        }

        // A hook can reuse an item key for a different record.
        for ancestor in tree.ancestors(index) {
            let item = &tree.entries[ancestor];
            if item.item.is_some()
                && let Some(parent) = item.parent
                && let Some(identity) = tree.entries[parent].field().and_then(Field::item_identity)
            {
                let selector = format!("{}.{identity}", item.path.as_deref().expect("item path"));
                if sent.get(&selector).unwrap_or(&Value::Null)
                    != get_path(&tree.values, &selector).unwrap_or(&Value::Null)
                {
                    return false;
                }
            }
        }
        true
    }

    /// Overlay only membership and selectors here. Each child field reads its
    /// own write later, after the form resolves the item against its record.
    fn overlay_items(input: Option<Self>, field: &dyn Field, path: &str, value: &mut Value) {
        let (Some(Self::State { state, writes, .. }), Some(identity), Value::Object(items)) =
            (input, field.item_identity(), value)
        else {
            return;
        };
        if !field.base().has_relationship() {
            return;
        }
        for write in writes {
            let StateWrite::Explicit(write) = write else {
                continue;
            };
            if !inside(write, path) {
                continue;
            }
            let mut segments = write[path.len() + 1..].split('.');
            let key = segments.next().expect("item key");
            let row = items
                .entry(key)
                .or_insert_with(|| Value::Object(Map::new()));
            let child = segments.next();
            if child.is_none() || child == Some(identity) {
                let selector = state.get(&format!("{path}.{key}.{identity}"));
                if row.get(identity) != Some(&selector) {
                    *row = Value::Object(Map::new());
                    row[identity] = selector;
                }
            }
        }
    }

    fn contains(&self, path: &str, reopened: &HashSet<String>) -> bool {
        match self {
            Self::Flat(input) => input.contains_key(path),
            Self::State { sent, .. } if reopened.contains(path) => sent.contains_key(path),
            Self::Argument(state) | Self::State { state, .. } => {
                get_path(&state.snapshot(), path).is_some()
            }
        }
    }

    fn value(&self, field: &dyn Field, path: &str) -> laravel::Result<Option<Value>> {
        if let Self::Flat(input) = self
            && field.item_identity() == Some("type")
            && let Some(sent) = input.get(path)
        {
            let mut seen = HashSet::new();
            let data = field.item_data_path();
            if !sent.as_array().is_some_and(|keys| {
                keys.iter().all(|key| {
                    let Some(key) = key.as_str().filter(|key| valid_item_key(key)) else {
                        return false;
                    };
                    let item = format!("{path}.{key}");
                    seen.insert(key)
                        && !input.contains_key(&item)
                        && (data.is_empty() || !input.contains_key(&format!("{item}.{data}")))
                        && input
                            .get(&format!("{item}.type"))
                            .and_then(Value::as_str)
                            .is_some_and(|name| !name.trim().is_empty())
                })
            }) {
                return Err(InvalidInput::new()
                    .with(
                        path,
                        crate::localization::get(
                            "filament-forms::validation.builder.invalid_block",
                        ),
                    )
                    .into());
            }
        }
        Ok(match self {
            // Nested edits need field conversion after the item budget has been checked.
            Self::Argument(_) => None,
            Self::State { state, .. } => {
                // When the parent changed, the browser's list belongs to the old
                // owner. Load the new owner's rows before applying child writes.
                if field.base().has_relationship() && self.implicit(path) {
                    return Ok(None);
                }
                let Some(value) = get_path(&state.snapshot(), path).cloned() else {
                    return Ok(None);
                };
                if field.item_schema().is_none() {
                    return Ok(Some(value));
                }
                // A hook may have set rows before their field appeared. Key them for child lookups.
                let value = match written_items(field, value.clone())? {
                    Some(items) => {
                        state.set(path, items.clone());
                        items
                    }
                    None => value,
                };
                Some(if field.item_identity().is_some() {
                    field.item_skeleton(&value)
                } else {
                    field.flat(value)
                })
            }
            Self::Flat(input) => input.get(path).map(|value| match value {
                Value::Array(_) if field.item_identity().is_some() => {
                    let identity = field.item_identity().expect("item identity");
                    let mut items = skeleton(item_keys(value).filter(|key| valid_item_key(key)));
                    if let Value::Object(items) = &mut items {
                        for (key, item) in items {
                            item[identity] = input
                                .get(&format!("{path}.{key}.{identity}"))
                                .cloned()
                                .unwrap_or(Value::Null);
                        }
                    }
                    items
                }
                Value::Array(_) => value.clone(),
                _ if field.item_schema().is_some() => Value::Array(Vec::new()),
                _ => value.clone(),
            }),
        })
    }
}

impl Form {
    /// Gives each field of the form that has no value in `values` the one `source` returns for
    /// it, or its default, until the fields that appear for the new values have one too. A
    /// repeater's value becomes the skeleton of its items. With `convert`, sources run their
    /// fill callback before browser normalization; defaults always do. With `browser`, the
    /// source is the browser's input. All passes share the form's item limit.
    #[expect(
        clippy::too_many_arguments,
        reason = "protected sources normalize without reapplying fill callbacks"
    )]
    #[expect(
        clippy::too_many_lines,
        reason = "each pass reserves supplied rows and resolves defaults against the same budget"
    )]
    async fn fill_missing(
        &self,
        context: &Context,
        key: &str,
        values: &mut Map<String, Value>,
        convert: bool,
        browser: bool,
        input: Option<Input<'_>>,
        shape: Option<&FormState>,
        mut source: impl FnMut(&Tree, usize, &dyn Field, &str) -> laravel::Result<Option<Value>> + Send,
        protected: Option<&BTreeMap<String, Value>>,
    ) -> laravel::Result<(Arc<Tree>, BTreeMap<String, bool>)> {
        let form_max = self.max_items_for_processing.resolve(context).await?;
        let mut dynamic_paths = BTreeMap::new();
        let mut helpers = HashSet::new();
        let mut filled = Map::new();
        let mut filled_items = Vec::<String>::new();
        let mut argument_fields = HashSet::new();
        let mut submitted_collections = HashSet::new();

        for _ in 0..RESOLVE_LIMIT {
            // Re-key nested edits from the original lists for this pass's item schemas.
            let argument = match input {
                Some(Input::Argument(state)) => Some(FormState::new(state.snapshot())),
                _ => None,
            };
            let state = FormState::with_provisional_arrays(values.clone(), input.is_some());
            let tree = self.tree(context, key, &state).await?;
            // Resolve a live schema against the draft's controls, matching rows by
            // selector. The actual comparison values always come from the fill below.
            let tree = if let Some(shape) = shape {
                let controls = shape.snapshot();
                for (_, field, path) in tree.state_fields() {
                    if field.item_schema().is_none()
                        && let Ok(Some(value)) = initial_value(&tree, &controls, values, path)
                    {
                        state.set(path, value.clone());
                    }
                }
                self.tree(context, key, &state).await?
            } else {
                tree
            };
            let loaded = match (convert, &self.persistence) {
                (true, Some(persistence)) => {
                    (persistence.load)(context.with_state(state.snapshot()), self.schema.clone())
                        .await?
                }
                #[cfg(feature = "database")]
                (true, None) if let Some(display) = context.view_display() => {
                    display.0.read_fields(context, &tree).await?
                }
                _ => Value::Null,
            };
            let loaded = loaded.as_object();

            // Each field's value is placed first, so that converting one, or working out a
            // default, reads the earlier ones as converted or defaulted, and the later ones as
            // the source has them.
            let mut missing = Vec::new();
            let mut replaced = HashSet::new();
            let mut collection_error = None;
            let mut total = 0_usize;
            let mut reserved = 0_usize;
            let defer_dynamic_items = input.is_some() && tree.should_defer_dynamic_items();

            for (index, field, path) in tree.fields_for_fill(input.is_some()) {
                // A fixed row's child can reveal the field that decides whether this is
                // a collection. Don't spend its budget until those fields settle.
                if defer_dynamic_items
                    && tree.entries[index].from_dynamic_schema
                    && field.item_schema().is_some()
                    && get_path(values, path).is_none()
                {
                    continue;
                }
                // An earlier pass may have placed a helper's default or stripped the
                // browser's selectors. Read the original source with the mapped field
                // and resolve its children on the next pass, with their actual records.
                if !replaced.is_empty() && within(path, &replaced) {
                    continue;
                }
                if field.base().has_relationship() && helpers.remove(path) {
                    replaced.insert(path.to_owned());
                }
                // A collection always has a keyed skeleton after conversion. A list left
                // by a multiple select still needs the collection's budget and conversion.
                if field.item_schema().is_some()
                    && (argument_fields.remove(path) || state.has_provisional_array(path))
                {
                    replaced.insert(path.to_owned());
                }
                // A later scalar field must read the original submission, not the
                // collection's row keys. Its normal browser validation still applies.
                if field.item_schema().is_none() && submitted_collections.remove(path) {
                    replaced.insert(path.to_owned());
                }
                if replaced.contains(path)
                    || get_path(values, path).is_none()
                    || (argument.is_some() && submitted_collections.contains(path))
                {
                    let from_fill = filled_items.iter().any(|parent| inside(path, parent))
                        && !input.is_some_and(|input| input.wrote(path));
                    // View collections supply just the row positions. Read each child
                    // from its restricted record after its own schema has resolved.
                    #[cfg(feature = "database")]
                    let from_fill = from_fill
                        && (context.view_display().is_none()
                            || tree.at(context, index).view_item_values().is_none());
                    let value = if self.persistence.is_some()
                        && path.contains('.')
                        && let Some(value) = loaded.and_then(|values| values.get(path))
                    {
                        Some(value.clone())
                    } else if from_fill {
                        get_path(&filled, path).cloned()
                    } else {
                        source(&tree, index, field, path)?
                            .or_else(|| loaded.and_then(|values| get_path(values, path)).cloned())
                    };
                    let edit = argument
                        .as_ref()
                        .filter(|_| !from_fill && value.is_none())
                        .and_then(|argument| get_path(&argument.snapshot(), path).cloned());
                    let max = if field.item_schema().is_some() {
                        tree.max_items_for_processing_at(context, path).await?
                    } else {
                        0
                    };
                    // A sibling can replace this collection with a scalar. Don't expand
                    // over-budget rows or reject the draft until the schema settles.
                    if field.item_schema().is_some()
                        && input.is_some()
                        && !from_fill
                        && let Some(submitted) = edit.as_ref().or(value.as_ref())
                    {
                        let count = field.supplied_item_count(submitted);
                        if let Err(error) = check_items(
                            path,
                            key,
                            count,
                            max,
                            total + reserved + count,
                            form_max,
                            browser,
                        ) {
                            // Deferring a fresh projection doesn't release rows already
                            // present in the draft for another collection to spend.
                            if let Some(Value::Object(items)) = get_path(values, path) {
                                total += items.len();
                            }
                            collection_error = Some(error);
                            submitted_collections.insert(path.to_owned());
                            replaced.insert(path.to_owned());
                            continue;
                        }
                    }
                    if field.item_schema().is_some()
                        && matches!(input, Some(Input::Flat(_) | Input::State { .. }))
                        && value.is_some()
                    {
                        submitted_collections.insert(path.to_owned());
                    }
                    let value = if let (Some(argument), Some(edit)) = (&argument, edit) {
                        if field.item_schema().is_some() {
                            let rows = if edit.is_null()
                                || edit.is_array()
                                || (field.map_item().is_some() && edit.is_object())
                            {
                                field.filled_items(edit)?
                            } else {
                                collection_error = Some(laravel::abort(422));
                                Value::Null
                            };
                            let rows = if field.simple_item().is_none()
                                && rows
                                    .as_array()
                                    .is_some_and(|rows| rows.iter().any(|row| !row.is_object()))
                            {
                                collection_error = Some(laravel::abort(422));
                                Value::Null
                            } else {
                                rows
                            };
                            // Sibling defaults may see row membership and selectors, never
                            // the raw child edits. Each child reads its own edit later.
                            let rows = keyed(rows, field.simple_item());
                            let skeleton = field.item_skeleton(&rows);
                            argument.set(path, rows);
                            if !submitted_collections.insert(path.to_owned())
                                && let Some(current) = get_path(values, path)
                                && field.item_skeleton(current) == skeleton
                            {
                                total += field.supplied_item_count(&skeleton);
                                continue;
                            }
                            replaced.insert(path.to_owned());
                            Some(skeleton)
                        } else {
                            argument_fields.insert(path.to_owned());
                            Some(edit)
                        }
                    } else {
                        value
                    };
                    let filling = convert || from_fill || value.is_none();
                    #[cfg(feature = "database")]
                    let value = if value.is_none() && self.persistence.is_some() {
                        if let Some(relationship) = &field.base().relationship {
                            relationship.load_items(&tree, index, context).await?
                        } else if field.base().has_attribute()
                            && (field.item_schema().is_none()
                                || convert
                                || from_fill
                                || tree.path_from_server(path, context, &state).await?)
                        {
                            field
                                .base()
                                .read_attribute(&tree.at_owner(context, index))
                                .await?
                        } else {
                            None
                        }
                    } else {
                        value
                    };

                    if let Some(value) = &value {
                        set_path(values, path, value.clone());
                    }

                    // Reserve supplied rows even when a sibling's default comes first.
                    let supplied = value
                        .as_ref()
                        .map_or(0, |value| field.supplied_item_count(value));
                    reserved += supplied;
                    missing.push((index, field, path, filling, value, supplied, max));
                } else if field.item_schema().is_some()
                    && let Some(Value::Object(items)) = get_path(values, path)
                {
                    // Earlier passes and restored protected state already occupy these rows.
                    total += items.len();
                }
            }

            // Defaults and visibility callbacks can render a sibling's raw value. Check
            // the placed sources before any of them run, including the settled pass.
            if let Some(Input::Flat(sent) | Input::State { sent, .. }) = input {
                validate_browser_values(&tree, values, sent)?;
            }

            if missing.is_empty() {
                // The draft can change a field's conversion, even without changing its
                // kind (for example, a select becoming multiple). Use the original edits.
                if let Some(argument) = &argument {
                    let mut changed = false;
                    for (index, field, path) in tree.state_fields() {
                        if !argument_fields.contains(path) {
                            continue;
                        }
                        let here = tree.at(context, index);
                        let value = field.to_browser(&here, &state, argument.get(path)).await?;
                        field.validate_browser_state(path, &value)?;
                        if get_path(values, path) != Some(&value) {
                            set_path(values, path, value);
                            changed = true;
                        }
                    }
                    if changed {
                        continue;
                    }
                }
                if let Some(error) = collection_error {
                    return Err(error);
                }
                check_resolved_items(&tree, context, key, total, form_max, browser).await?;
                if convert {
                    let mut changed = false;
                    for (path, value) in derived_values(&tree, context, &state).await? {
                        if get_path(values, &path) != Some(&value) {
                            if context.is_mounted() {
                                dynamic_paths.insert(path.clone(), true);
                            }
                            set_path(values, &path, value);
                            changed = true;
                        }
                    }
                    if changed {
                        continue;
                    }
                }
                return Ok((tree, dynamic_paths));
            }

            let placed = FormState::new(values.clone());

            for (index, field, path, filling, value, supplied, max) in missing {
                reserved -= supplied;
                let here = tree.at(context, index);
                // Opening arguments can choose a default, transform a supplied value or
                // supply an entire row. Keep the result for display and restoration only.
                if convert && context.is_mounted() {
                    if field.base().fill_using.is_some() {
                        dynamic_paths.insert(path.to_owned(), true);
                    } else if value.is_none() {
                        let fixed = match &field.base().default {
                            Some(default) => default.value().is_some(),
                            None => {
                                field.has_fixed_default()
                                    || field
                                        .default_item_count()
                                        .is_some_and(|count| count.value().is_some())
                            }
                        };
                        dynamic_paths.insert(path.to_owned(), here.from_dynamic_schema || !fixed);
                    } else if self.persistence.is_some()
                        && loaded.is_some_and(|values| values.contains_key(path))
                    {
                        dynamic_paths.insert(path.to_owned(), false);
                    }
                }
                // Custom defaults already use their browser representation unless a fill
                // callback transforms them, so preserve their existing conversion contract.
                let normalize = filling && (value.is_some() || field.base().fill_using.is_some());
                // Only defaults must leave room for raw supplied rows. Supplied rows
                // themselves count after their fill callbacks may have reduced them.
                let check_default = |count| {
                    let total = (total + reserved).saturating_add(count);
                    check_items(path, key, count, max, total, form_max, browser)
                };
                let mut value =
                    fill_value(field, &here, &placed, value, filling, check_default).await?;
                if filling && field.item_schema().is_some() {
                    // Keep transformed item values as the source for descendants, before
                    // the working state drops everything except their keys and identities.
                    value = keyed(field.filled_items(value)?, field.simple_item());
                    let data = field.item_data_path();
                    if !data.is_empty()
                        && let Value::Object(items) = &value
                    {
                        for (key, item) in items {
                            if let Some(value) =
                                item.as_object().and_then(|item| get_path(item, data))
                                && !value.is_object()
                            {
                                return Err(laravel::Error::msg(format!(
                                    "the item data at [{path}.{key}.{data}] must be an object"
                                )));
                            }
                        }
                    }
                    Input::overlay_items(input, field, path, &mut value);
                    set_path(&mut filled, path, value.clone());
                    filled_items.push(path.to_owned());
                }
                let value = if argument_fields.contains(path) {
                    let value = field.to_browser(&here, &placed, value).await?;
                    field.validate_browser_state(path, &value)?;
                    value
                } else if normalize && field.item_schema().is_none() {
                    field
                        .filled_state(&here.with_state(placed.snapshot()), value)
                        .await?
                } else if field.item_schema().is_some() {
                    field.to_browser(&here, &placed, value).await?
                } else if let Some(original) = protected.and_then(|sources| sources.get(path)) {
                    field.to_browser(&here, &placed, original.clone()).await?
                } else {
                    value
                };
                #[cfg(feature = "database")]
                let value = if let Some(association) = &field.base().association
                    && association
                        .persisted_selection(
                            &tree.at_owner(context, index).with_state(placed.snapshot()),
                        )
                        .await?
                        .as_deref()
                        .is_some_and(Value::is_null)
                {
                    Value::Null
                } else {
                    value
                };

                if field.item_schema().is_some()
                    && let Value::Object(items) = &value
                {
                    if self.persistence.is_some() && !field.base().has_relationship() {
                        helpers.insert(path.to_owned());
                    }
                    total += items.len();
                    check_items(path, key, items.len(), max, total, form_max, browser)?;
                }

                placed.set(path, value.clone());
                set_path(values, path, value);
            }
        }

        Err(unstable(key))
    }

    /// Resolve the live schema using the draft's display controls, but always fill mapped
    /// values and membership from the authorized records, not from the submitted values.
    pub(super) async fn edit_state(
        &self,
        context: &Context,
        key: &str,
        draft: &FormState,
        tree: &Tree,
    ) -> laravel::Result<(FormState, Arc<Tree>)> {
        if self.persistence.is_none() || !tree.entries.iter().any(|entry| entry.dynamic) {
            let state = self.initial_state(context, key).await?;
            let tree = self.tree(context, key, &state).await?;
            return Ok((state, tree));
        }
        let persistence = self.persistence.as_ref().expect("persistent edit");
        let filled =
            (persistence.load)(context.with_state(draft.snapshot()), self.schema.clone()).await?;
        let mut values = Map::new();
        for (index, field, path) in tree.state_fields() {
            if !field.base().has_attribute()
                && field.item_schema().is_none()
                && !tree
                    .ancestors(index)
                    .iter()
                    .any(|parent| tree.entries[*parent].item.is_some())
            {
                set_path(&mut values, path, draft.get(path));
            }
        }
        let (tree, dynamic_paths) = self
            .fill_missing(
                context,
                key,
                &mut values,
                true,
                false,
                None,
                Some(draft),
                |_, _, _, path| {
                    Ok(filled
                        .as_object()
                        .and_then(|values| get_path(values, path))
                        .cloned())
                },
                None,
            )
            .await?;
        Ok((
            FormState::from_fill(collect(&tree, &values), dynamic_paths),
            tree,
        ))
    }

    /// The form's initial values, as [`Form::initial_state`] returns them, which a request loads
    /// once, however many times it needs them, as filling them may query the database.
    pub(crate) async fn filled(
        &self,
        context: &Context,
        key: &str,
    ) -> laravel::Result<Arc<Map<String, Value>>> {
        Ok(self.cached_fill(context, key).await?.values)
    }

    pub(super) async fn cached_fill(
        &self,
        context: &Context,
        key: &str,
    ) -> laravel::Result<CachedFill> {
        if let Some(values) = context.memo().fill(key) {
            return Ok(values);
        }

        let state = self.initial_state(context, key).await?;
        Ok(context.memo().keep_fill(key, &state))
    }

    /// The form's initial values: each field's default, replaced by any filled value. A
    /// repeater filled with a list gets the keys `0`, `1` and so on, so its items have the
    /// same keys each time the form fills.
    pub(crate) async fn initial_state(
        &self,
        context: &Context,
        key: &str,
    ) -> laravel::Result<FormState> {
        let loaded = match (&self.persistence, &self.fill_using) {
            (Some(persistence), _) => {
                Some((persistence.load)(context.with_state(Map::new()), self.schema.clone()).await?)
            }
            (_, Some(fill)) => Some(fill(context.with_state(Map::new())).await?),
            _ => None,
        };
        let filled = match loaded {
            Some(filled) => match filled {
                Value::Object(values) => values,
                Value::Null => Map::new(),
                _ => {
                    return Err(laravel::Error::msg(format!(
                        "the values of the form `{key}` aren't a JSON object"
                    )));
                }
            },
            None => Map::new(),
        };
        self.state_from(context, key, filled).await
    }

    /// The initial state for `filled` values, with defaults for the fields they lack.
    pub(crate) async fn state_from(
        &self,
        context: &Context,
        key: &str,
        filled: Map<String, Value>,
    ) -> laravel::Result<FormState> {
        let mut values = Map::new();
        let (tree, dynamic_paths) = self
            .fill_missing(
                context,
                key,
                &mut values,
                !self.schema.edits_draft,
                false,
                None,
                None,
                |_, _, _, path| Ok(get_path(&filled, path).cloned()),
                None,
            )
            .await?;

        Ok(FormState::from_fill(collect(&tree, &values), dynamic_paths))
    }

    /// The values that validation and callbacks see for a request: each field's value in
    /// `input`, from the browser or the state after hooks, or its default, and the
    /// initial value of each field that's disabled, or hidden by a fixed value or a closure, by
    /// itself or with a component around it, since the user can't change it. A field hidden by
    /// an [`Expression`](crate::expression::Expression) keeps the browser's value, as the browser shows it again
    /// as the user changes the form. Keys that aren't the fields' are dropped. Which fields there
    /// are, and which hold the server's values, is worked out from these values, so this repeats
    /// until they settle.
    #[expect(
        clippy::too_many_lines,
        reason = "each pass restores, defaults and locks protected values against that pass's tree"
    )]
    pub(super) async fn submitted_state(
        &self,
        context: &Context,
        key: &str,
        input: Input<'_>,
        browser: bool,
    ) -> laravel::Result<FormState> {
        // The paths that hold the server's value, as the last pass found them, each with that
        // value. Each pass starts again from the browser's values, so a field that a value the
        // server then held locked is unlocked once it no longer is.
        let mut locked: BTreeMap<String, Value> = BTreeMap::new();
        let mut originals = BTreeMap::new();
        let mut projected = Map::new();
        let mut derived = BTreeMap::new();
        let mut initial = None;
        let mut defaulted = Map::new();
        // The protected paths that `defaulted` was filled for.
        let mut defaulted_for: Option<BTreeSet<String>> = None;

        for _ in 0..RESOLVE_LIMIT {
            let mut values = Map::new();
            let mut reopened = HashSet::new();

            // A repeater's item keys become the items its fields' values nest under. A locked
            // field takes its initial value, so a locked repeater's items come from the server,
            // and the fields inside them only exist in an item it has.
            let (tree, _) = self
                .fill_missing(
                    context,
                    key,
                    &mut values,
                    false,
                    browser,
                    Some(input),
                    None,
                    |tree, index, field, path| {
                        if field.item_schema().is_none()
                            && originals.contains_key(path)
                            && let Some(value) = get_path(&projected, path)
                        {
                            return Ok(Some(value.clone()));
                        }

                        if let Input::State { sent, .. } = input
                            && self.persistence.is_some()
                            && input.reopens(tree, index, field, path, &reopened)
                        {
                            reopened.insert(path.to_owned());
                            if let Some(value) = locked.get(path) {
                                return Ok(Some(value.clone()));
                            }
                            let mut value = Input::Flat(sent).value(field, path)?;
                            if let Some(value) = &mut value {
                                Input::overlay_items(Some(input), field, path, value);
                            }
                            return Ok(value);
                        }
                        match locked.get(path) {
                            Some(value) => Ok(Some(value.clone())),
                            None => input.value(field, path),
                        }
                    },
                    Some(&originals),
                )
                .await?;

            let converted = originals.iter().any(|(path, original)| {
                get_path(&values, path)
                    .is_some_and(|value| value != get_path(&projected, path).unwrap_or(original))
            });
            let state = FormState::new(values.clone());
            let mut found: Vec<&str> = Vec::new();
            let mut seen = HashSet::new();

            for (_, _, path) in tree.fields() {
                if seen.insert(path) && tree.path_from_server(path, context, &state).await? {
                    found.push(path);
                }
            }

            // A default computed while other paths were protected read values that may since
            // have become the server's, so it can't settle this pass.
            let protecting: BTreeSet<String> =
                found.iter().map(|path| (*path).to_owned()).collect();
            if converted
                || defaulted_for
                    .as_ref()
                    .is_some_and(|paths| *paths != protecting)
            {
                defaulted.clear();
                defaulted_for = None;
            } else if found.len() == locked.len()
                && found.iter().all(|path| locked.contains_key(*path))
            {
                // Derive only from settled server values. A change can alter both the
                // protected paths and the defaults of fields in newly added items.
                let next = derived_values(&tree, context, &state).await?;
                if next == derived {
                    return Ok(FormState::new(collect(&tree, &values)));
                }
                derived = next;
                defaulted.clear();
                defaulted_for = None;
            }

            if initial.is_none() && !found.is_empty() {
                initial = Some(self.filled(context, key).await?);
            }

            let initial = initial
                .as_deref()
                .expect("protected paths load initial values");

            projected.clear();

            for path in originals.keys() {
                if let Some(value) = get_path(&values, path) {
                    set_path(&mut projected, path, value.clone());
                }
            }

            let mut restored = values.clone();
            let mut restored_roots = HashSet::new();

            // Parents precede their children. Their loaded or previously defaulted subtree
            // already contains its children's sources, and may remove forged browser items.
            for path in &found {
                if within(path, &restored_roots) {
                    continue;
                }
                let loaded = initial_value(&tree, initial, &restored, path)?;
                if let Some(value) = derived
                    .get(*path)
                    .or(loaded)
                    .or_else(|| get_path(&defaulted, path))
                {
                    set_path(&mut restored, path, value.clone());
                    restored_roots.insert((*path).to_owned());
                }
            }

            let current = self
                .tree(context, key, &FormState::new(restored.clone()))
                .await?;
            let found: HashSet<_> = found.into_iter().collect();
            let mut missing = HashSet::new();

            for (_, _, path) in current.fields() {
                if !found.contains(path)
                    || within(path, &missing)
                    || (within(path, &restored_roots) && get_path(&restored, path).is_some())
                {
                    continue;
                }
                let loaded = initial_value(&current, initial, &restored, path)?;
                if loaded.or_else(|| get_path(&defaulted, path)).is_none() {
                    missing.insert(path.to_owned());
                }
            }

            // Defaults may replace browser items or introduce server children. Cache whole
            // filled subtrees, then lock only fields in the resulting schema, without
            // applying their fill callbacks again while the same paths stay protected.
            let current = if missing.is_empty() {
                current
            } else {
                // The pass defaulted the values the browser omitted before restoring the server's,
                // so only sent and restored values are reused; the rest are defaulted again.
                let reused =
                    |path: &str| input.contains(path, &reopened) || within(path, &restored_roots);
                let defaults = self
                    .fill_protected_defaults(
                        context,
                        key,
                        &current,
                        &restored,
                        reused,
                        &missing,
                        initial,
                        &derived,
                        &originals,
                        &mut projected,
                    )
                    .await?;
                for path in &missing {
                    let value = get_path(&defaults, path).cloned().unwrap_or(Value::Null);
                    set_path(&mut defaulted, path, value.clone());
                    set_path(&mut restored, path, value);
                }
                defaulted_for = Some(protecting.clone());
                self.tree(context, key, &FormState::new(restored.clone()))
                    .await?
            };
            locked = protected_values(
                &current,
                context,
                &restored,
                initial,
                &defaulted,
                &derived,
                &mut originals,
            )
            .await?;
        }

        if browser {
            return Err(InvalidInput::new()
                .with(
                    "state",
                    crate::localization::get("filament-forms::validation.form.protected_values"),
                )
                .into());
        }

        Err(unstable(key))
    }

    /// Fills missing protected roots together, excluding their subtrees so a parent's fill
    /// callback supplies its children's raw values. Values in `restored` that `reused` rejects
    /// are defaulted again. Returns the filled values, which the caller caches for later passes.
    #[expect(
        clippy::too_many_arguments,
        reason = "fallback defaults need restored sources and their previous representations"
    )]
    async fn fill_protected_defaults(
        &self,
        context: &Context,
        key: &str,
        tree: &Tree,
        restored: &Map<String, Value>,
        reused: impl Fn(&str) -> bool,
        missing: &HashSet<String>,
        initial: &Map<String, Value>,
        derived: &BTreeMap<String, Value>,
        originals: &BTreeMap<String, Value>,
        projected: &mut Map<String, Value>,
    ) -> laravel::Result<Map<String, Value>> {
        let mut defaults = Map::new();
        let mut sources = BTreeMap::new();
        let state = FormState::new(restored.clone());

        for (_, field, path) in tree.state_fields() {
            if within(path, missing) || !reused(path) {
                continue;
            }

            if field.base().derive_using.is_some()
                && let Some(value) = derived.get(path)
            {
                set_path(&mut defaults, path, value.clone());
                continue;
            }

            if field.item_schema().is_none()
                && tree.path_from_server(path, context, &state).await?
                && let Some(value) = initial_value(tree, initial, restored, path)?
            {
                sources.insert(path.to_owned(), value.clone());

                continue;
            }

            let value = get_path(restored, path).cloned().unwrap_or(Value::Null);
            let value = if field.item_schema().is_some() {
                field.item_skeleton(&value)
            } else {
                value
            };
            set_path(&mut defaults, path, value);
        }

        self.fill_missing(
            context,
            key,
            &mut defaults,
            false,
            false,
            None,
            None,
            |_, _, _, path| {
                Ok(sources.get(path).map(|original| {
                    originals
                        .get(path)
                        .filter(|previous| *previous == original)
                        .and_then(|_| get_path(projected, path))
                        .unwrap_or(original)
                        .clone()
                }))
            },
            Some(&sources),
        )
        .await?;

        for path in sources.keys() {
            if let Some(value) = get_path(&defaults, path) {
                set_path(projected, path, value.clone());
            }
        }

        Ok(defaults)
    }

    /// Check the raw list because filtering invalid keys or merging duplicates could
    /// turn malformed input into a request to delete stored rows.
    pub(super) fn check_collection_keys(
        &self,
        tree: &Tree,
        input: &Map<String, Value>,
    ) -> laravel::Result<()> {
        if self.persistence.is_none() {
            return Ok(());
        }

        for (_, field, path) in tree.fields() {
            if !field.base().has_relationship() {
                continue;
            }
            let Some(sent) = input.get(path) else {
                continue;
            };
            let mut seen = HashSet::new();
            if !sent.as_array().is_some_and(|keys| {
                keys.iter().all(|key| {
                    key.as_str()
                        .is_some_and(|key| valid_item_key(key) && seen.insert(key))
                })
            }) {
                return Err(InvalidInput::new()
                    .with(
                        path,
                        crate::localization::get(
                            "filament-forms::validation.form.collection_distinct_item_keys",
                        ),
                    )
                    .into());
            }
        }
        Ok(())
    }

    /// The values in `after` that the browser should set, by state path: those of the form's
    /// fields that differ from what it sent in `input` and don't hold the server's value for
    /// `after`, as [`Tree::path_from_server`] says, and those it has none for, with protected
    /// values restored from the authorized fill, in the type the frontend sends, as filled values are,
    /// and a repeater's as its item keys. The user can't change a disabled field, or one hidden
    /// by a fixed value or a closure, so neither can a hook. The browser gets nothing for a path
    /// that [`Tree::path_withheld`] withholds. Also reports whether a relationship selection
    /// crossed its editable limit, so the browser receives its new controls with the value.
    pub(crate) async fn changed_state(
        &self,
        context: &Context,
        key: &str,
        input: &Map<String, Value>,
        after: &FormState,
    ) -> laravel::Result<(Map<String, Value>, bool)> {
        let tree = self.tree(context, key, after).await?;
        // An update hook may have revealed a mapped collection.
        self.check_collection_keys(&tree, input)?;
        let mut changes = Map::new();
        let mut selection_limit_changed = false;
        let mut held = Map::new();
        let mut replaced = Vec::new();

        for (index, field, path) in tree.fields() {
            // The browser gets no value for a field hidden by a fixed value or a closure.
            if tree.path_withheld(path, context, after).await? {
                continue;
            }

            let here = tree.at(context, index);
            // What the browser holds: a field with items holds a list of their keys, which
            // converting keeps only if they can key an item. Anything else holds no items,
            // which the browser gets.
            let sent = match input.get(path) {
                Some(sent) if sent.is_array() && field.item_schema().is_some() => {
                    Some(field.flat(field.to_browser(&here, after, sent.clone()).await?))
                }
                sent => sent.cloned(),
            };
            let from_server = tree.path_from_server(path, context, after).await?;

            let own = tree.own(index, context, after).await?;
            let over_limit = own
                .persisted_selection
                .as_deref()
                .is_some_and(Value::is_null);
            let items = if over_limit {
                Value::Null
            } else {
                let value = after.get(path);
                let value = if value.is_null()
                    && let Some(selection) = own.persisted_selection.as_deref()
                {
                    selection.clone()
                } else {
                    value
                };
                field.to_browser(&here, after, value).await?
            };
            let value = field.flat(items.clone());
            held.insert(path.to_owned(), value.clone());

            if sent.as_ref() != Some(&value)
                && (sent.is_none()
                    || !from_server
                    || over_limit
                    || field.base().derive_using.is_some())
            {
                selection_limit_changed |= own.persisted_selection.is_some()
                    && matches!(
                        (sent.as_ref(), &value),
                        (Some(Value::Array(_)), Value::Null) | (Some(Value::Null), Value::Array(_))
                    );
                changes.insert(path.to_owned(), value);
            }

            if let (Some(identity), Value::Object(items)) = (field.item_identity(), items) {
                for (key, item) in items {
                    let prefix = format!("{path}.{key}.");
                    let path = format!("{prefix}{identity}");
                    if !tree.paths.selectors.contains_key(&path) {
                        continue;
                    }
                    let value = item.get(identity).cloned().unwrap_or(Value::Null);
                    held.insert(path.clone(), value.clone());
                    if input.get(&path) != Some(&value) {
                        changes.insert(path, value);
                        replaced.push(prefix);
                    }
                }
            }
        }

        // Identity replacements are atomic in the browser, including unchanged descendants.
        changes.extend(
            held.into_iter()
                .filter(|(path, _)| replaced.iter().any(|prefix| path.starts_with(prefix))),
        );
        Ok((changes, selection_limit_changed))
    }

    /// The form's state as the browser holds it: each field's, by state path, and a
    /// repeater's as its item keys in order.
    pub(crate) fn flat(tree: &Tree, state: &FormState) -> Map<String, Value> {
        let mut flat = Map::new();

        for (_, field, path) in tree.fields() {
            flatten(field, path, state.get(path), &mut flat);
        }

        flat
    }

    /// The form's state as [`Form::flat`] gives it, for the browser: without the paths that
    /// [`Tree::path_withheld`] withholds, whose values only the server holds.
    pub(crate) async fn browser_flat(
        tree: &Tree,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Map<String, Value>> {
        let mut flat = Map::new();

        for (_, field, path) in tree.fields() {
            if !tree.path_withheld(path, context, state).await? {
                flat.insert(path.to_owned(), field.flat(state.get(path)));
            }
        }

        // A visible field may share rows with a hidden field that owns their selectors.
        for (path, selector) in &tree.paths.selectors {
            flat.insert(path.clone(), selector.read(state));
        }

        Ok(flat)
    }
}

/// A sibling's value or hook can replace the field at a path that still holds browser input.
pub(super) fn validate_browser_values(
    tree: &Tree,
    values: &Map<String, Value>,
    sent: &Map<String, Value>,
) -> laravel::Result<()> {
    for (_, field, path) in tree.fields() {
        if let Some(value) = sent.get(path)
            && get_path(values, path) == Some(value)
        {
            field.validate_browser_state(path, value)?;
        }
    }
    Ok(())
}

async fn fill_value(
    field: &dyn Field,
    context: &Context,
    state: &FormState,
    value: Option<Value>,
    filling: bool,
    check: impl Fn(usize) -> laravel::Result<()>,
) -> laravel::Result<Value> {
    let value = match value {
        Some(value) => value,
        None if field.item_schema().is_some() => field.default_items(context, state, check).await?,
        None => field.default(context, state).await?,
    };

    if filling {
        field.apply_fill(context, state, value).await
    } else {
        Ok(value)
    }
}

/// A stricter field may have joined or replaced the one that first counted the rows.
/// Check the settled schema without counting the same rows toward the form's limit twice.
async fn check_resolved_items(
    tree: &Tree,
    context: &Context,
    key: &str,
    total: usize,
    form_max: usize,
    browser: bool,
) -> laravel::Result<()> {
    for path in tree.item_paths_to_recheck() {
        if let Some(Value::Object(items)) = get_path(&tree.values, path) {
            let max = tree.max_items_for_processing_at(context, path).await?;
            check_items(path, key, items.len(), max, total, form_max, browser)?;
        }
    }
    Ok(())
}

/// Checks that the field with items at `path`, which holds `count` items, holds at most `max`,
/// and that the form's fields hold at most `form_max` items in `total`. Too many from the
/// browser fail with a `422`, and too many from the server, such as a fill or a hook, fail with
/// an error naming the field, since they're the app's mistake.
fn check_items(
    path: &str,
    key: &str,
    count: usize,
    max: usize,
    total: usize,
    form_max: usize,
    browser: bool,
) -> laravel::Result<()> {
    match () {
        () if count > max && browser => Err(InvalidInput::new()
            .with(
                path,
                crate::localization::replace(
                    "filament-forms::validation.items.max",
                    &[("attribute", path.to_owned()), ("max", max.to_string())],
                ),
            )
            .into()),
        () if total > form_max && browser => Err(InvalidInput::new()
            .with(
                "state",
                crate::localization::replace(
                    "filament-forms::validation.form.max_items",
                    &[("max", form_max.to_string())],
                ),
            )
            .into()),
        () if count > max => Err(laravel::Error::msg(format!(
            "the field `{path}` of the form `{key}` holds {count} items, more than its max_items_for_processing() of {max}"
        ))),
        () if total > form_max => Err(laravel::Error::msg(format!(
            "the fields of the form `{key}` hold {total} items, more than its max_items_for_processing() of {form_max}"
        ))),
        () => Ok(()),
    }
}

/// How many times a form's components may be resolved again as their values fill in.
pub(crate) const RESOLVE_LIMIT: usize = 32;

fn unstable(key: &str) -> laravel::Error {
    laravel::Error::msg(format!(
        "the components of the form `{key}` kept changing as their values filled in"
    ))
}

/// Whether the state path `path` is inside the state path `outer`.
pub(super) fn inside(path: &str, outer: &str) -> bool {
    path.strip_prefix(outer)
        .is_some_and(|rest| rest.starts_with('.'))
}

/// Whether a path is one of the roots or a descendant of one.
pub(crate) fn within(path: &str, roots: &HashSet<String>) -> bool {
    roots.contains(path)
        || path
            .match_indices('.')
            .any(|(index, _)| roots.contains(&path[..index]))
}

/// Calculate all fields against the same snapshot before replacing any of their values.
async fn derived_values(
    tree: &Tree,
    context: &Context,
    state: &FormState,
) -> laravel::Result<BTreeMap<String, Value>> {
    let mut values = BTreeMap::new();
    for &index in &tree.derived_fields {
        let entry = &tree.entries[index];
        let field = entry.field().expect("derived field");
        let own = tree.own(index, context, state).await?;
        if own.update_denied
            || (!own.disabled && !tree.inherited(index, context, state).await?.disabled)
        {
            continue;
        }
        #[cfg(feature = "database")]
        if !tree.allows_field_column(context, index, field) {
            continue;
        }
        let base = field.base();
        let here = tree.at(context, index);
        if !base
            .submitted_when_disabled
            .resolve_in(&here, state)
            .await?
        {
            continue;
        }
        let derive = base.derive_using.as_ref().expect("derived field");
        let value = derive.resolve_in(&here, state).await?;
        let path = entry.path.clone().expect("field path");
        values.insert(path, field.to_browser(&here, state, value).await?);
    }
    Ok(values)
}

/// The surviving protected fields' server values, with derived values already in browser
/// representation and record-mapped loaded values taking precedence over cached defaults.
async fn protected_values(
    tree: &Tree,
    context: &Context,
    restored: &Map<String, Value>,
    initial: &Map<String, Value>,
    defaulted: &Map<String, Value>,
    derived: &BTreeMap<String, Value>,
    originals: &mut BTreeMap<String, Value>,
) -> laravel::Result<BTreeMap<String, Value>> {
    let state = FormState::new(restored.clone());
    let mut locked = BTreeMap::new();
    originals.clear();

    for (_, field, path) in tree.fields() {
        if !tree.path_from_server(path, context, &state).await? {
            continue;
        }

        if field.base().derive_using.is_some()
            && let Some(value) = derived.get(path)
        {
            locked.insert(path.to_owned(), value.clone());
            continue;
        }

        let loaded = initial_value(tree, initial, restored, path)?;

        if field.item_schema().is_none()
            && let Some(value) = loaded
        {
            originals.insert(path.to_owned(), value.clone());
        }

        if let Some(value) = loaded.or_else(|| get_path(defaulted, path)) {
            locked.insert(path.to_owned(), value.clone());
        }
    }

    Ok(locked)
}

/// A repeater's filled value keyed by item: a list gets the keys `0`, `1` and so on, and an
/// object keeps its keys, in sorted order, since a `HashMap` an app serializes has none. With
/// `simple`, the name of the one field each item holds, each value becomes an item holding it
/// under that name. Otherwise an item that isn't an object is empty, and a key that can't key an
/// item, as [`keyed_items`] says.
fn keyed(value: Value, simple: Option<&str>) -> Value {
    let item = |value: Value| match simple {
        Some(name) => {
            let mut values = Map::new();
            set_path(&mut values, name, value);
            Value::Object(values)
        }
        None => value,
    };

    match value {
        Value::Object(items) => {
            let mut items: Vec<_> = items
                .into_iter()
                .map(|(key, value)| (key, item(value)))
                .collect();
            items.sort_by(|(left, _), (right, _)| left.cmp(right));

            items_of(items.into_iter().collect())
        }
        Value::Array(list) => items_of(
            list.into_iter()
                .enumerate()
                .map(|(index, value)| (index.to_string(), item(value)))
                .collect(),
        ),
        _ => Value::Object(Map::new()),
    }
}

/// The keyed items for a `value` a callback set, or `None` when it's already keyed, as
/// [`keyed_items`] says. A value that isn't made of items has the shape the field fills from.
pub(crate) fn written_items(field: &dyn Field, value: Value) -> laravel::Result<Option<Value>> {
    let has_only_items = match &value {
        Value::Array(list) => {
            list.iter().all(Value::is_string) || list.iter().all(Value::is_object)
        }
        Value::Object(items) => items.values().all(Value::is_object),
        _ => true,
    };

    if has_only_items {
        return Ok(keyed_items(value));
    }

    let items = field.filled_items(value)?;

    Ok(Some(keyed_items(items.clone()).unwrap_or(items)))
}

/// A repeater's value as items keyed in order, when it isn't already: a list of item values,
/// such as a callback sets, gets the keys `0`, `1` and so on, and an object keeps its order. An
/// item that isn't an object is empty, and a key that can't key an item, such as one with a
/// `.`, gets the first unused number instead, so the same value gets the same keys each time.
/// `None` for items already keyed, a list of item keys as the browser sends it, or anything
/// else.
fn keyed_items(value: Value) -> Option<Value> {
    match value {
        Value::Array(list) if list.iter().any(|item| !item.is_string()) => {
            Some(keyed(Value::Array(list), None))
        }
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
    let mut taken: HashSet<String> = items
        .keys()
        .filter(|key| valid_item_key(key))
        .cloned()
        .collect();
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

fn initial_value<'a>(
    tree: &Tree,
    initial: &'a Map<String, Value>,
    state: &Map<String, Value>,
    path: &str,
) -> laravel::Result<Option<&'a Value>> {
    Ok(initial_path(tree, initial, state, path)?.and_then(|path| get_path(initial, &path)))
}

/// Follows record selectors so protected values stay with their record when browser keys change.
pub(super) fn initial_path(
    tree: &Tree,
    initial: &Map<String, Value>,
    state: &Map<String, Value>,
    path: &str,
) -> laravel::Result<Option<String>> {
    let parts: Vec<_> = path.split('.').collect();
    let mut loaded = Vec::with_capacity(parts.len());
    let mut index = 0;
    while index < parts.len() {
        loaded.push(parts[index]);
        let prefix = parts[..=index].join(".");
        if index + 1 < parts.len()
            && let Some(identity) = tree
                .fields_at(&prefix)
                .find_map(|(_, field)| field.item_identity())
        {
            let selector = get_path(state, &format!("{prefix}.{}.{identity}", parts[index + 1]));
            let Some(selector) = selector.filter(|selector| !selector.is_null()) else {
                return Ok(None);
            };
            let items = get_path(initial, &loaded.join(".")).and_then(Value::as_object);
            // A type can occur more than once. Restore only the same key with the same type.
            if identity == "type" {
                let key = parts[index + 1];
                if items
                    .and_then(|items| items.get(key))
                    .and_then(|item| item.get(identity))
                    != Some(selector)
                {
                    return Ok(None);
                }
                loaded.push(key);
                index += 2;
                continue;
            }
            // A dynamic relationship may not exist in the initial schema. Its scoped
            // resolver already checked this selector, so restore from that record instead.
            if items.is_none()
                && tree
                    .fields_at(&prefix)
                    .any(|(_, field)| field.base().has_relationship())
            {
                return Ok(None);
            }
            let matched = items.into_iter().flat_map(Map::iter).find(|(_, item)| {
                item.get(identity).is_some_and(|value| {
                    value
                        .as_str()
                        .map_or_else(|| value.to_string(), str::to_owned)
                        == selector
                            .as_str()
                            .map_or_else(|| selector.to_string(), str::to_owned)
                })
            });
            let Some((key, _)) = matched else {
                return Err(InvalidInput::new()
                    .with(
                        path,
                        crate::localization::get("filament-forms::validation.invalid_identifier"),
                    )
                    .into());
            };
            loaded.push(key);
            index += 1;
        }
        index += 1;
    }
    Ok(Some(loaded.join(".")))
}

/// The values in `from` of the fields of `tree`, without those of fields no longer there.
fn collect(tree: &Tree, from: &Map<String, Value>) -> Map<String, Value> {
    let mut values = Map::new();

    for (_, field, path) in tree.state_fields() {
        let value = get_path(from, path).cloned().unwrap_or(Value::Null);
        let value = if field.item_schema().is_some() {
            field.item_skeleton(&value)
        } else {
            value
        };
        set_path(&mut values, path, value);
    }

    values
}

fn flatten(field: &dyn Field, path: &str, value: Value, flat: &mut Map<String, Value>) {
    if let (Some(identity), Value::Object(items)) = (field.item_identity(), &value) {
        for (key, item) in items {
            flat.insert(
                format!("{path}.{key}.{identity}"),
                item.get(identity).cloned().unwrap_or(Value::Null),
            );
        }
    }
    flat.insert(path.to_owned(), field.flat(value));
}
