#[cfg(feature = "database")]
use std::any::{Any, type_name};
use std::collections::hash_map::Entry::Vacant;
use std::collections::{BTreeMap, HashMap, HashSet};
use std::fmt::{self, Write};
use std::mem;
use std::sync::{Arc, Mutex, OnceLock};

use bigdecimal::ToPrimitive;
use laravel::crypt;
#[cfg(feature = "database")]
use laravel::model::{Model, ModelNotFound};
use laravel::validation::InvalidInput;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Number, Value, json};
use sha2::{Digest, Sha256};

use crate::Context;
use crate::forms::{Form, FormState, join, new_item_key, within};
#[cfg(feature = "database")]
use crate::schemas::Inner;
use crate::tree::{Tree, lock};

/// Return this from a protected form's `submit_using()` only when an atomic
/// version check rejected the write. Filament compares again without retrying it.
#[derive(Debug)]
pub struct EditConflict;

impl fmt::Display for EditConflict {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("the subject changed before the edit could be saved")
    }
}

impl std::error::Error for EditConflict {}

#[derive(Debug)]
pub(crate) struct StructureConflict;

impl fmt::Display for StructureConflict {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("the relationship changed during this edit")
    }
}

impl std::error::Error for StructureConflict {}

pub(crate) enum Merge {
    Draft,
    Saved,
    Conflict,
}

pub(crate) fn merge_field<T: PartialEq>(
    original: &T,
    draft: &T,
    saved: &T,
    same_attribute: bool,
    has_resolution: bool,
) -> Merge {
    if !has_resolution && same_attribute && original == saved {
        Merge::Draft
    } else if (!has_resolution && draft == original) || draft == saved {
        Merge::Saved
    } else {
        Merge::Conflict
    }
}

/// Only fingerprints go into the encrypted baseline. The native rows stay in this
/// request so the writer cannot delete a child that wasn't checked under lock.
#[derive(Default)]
pub(crate) struct EditSnapshot {
    #[cfg(feature = "database")]
    pub locking: bool,
    #[cfg(feature = "database")]
    submitting: bool,
    #[cfg(feature = "database")]
    loaded: Mutex<HashMap<String, Box<dyn Any + Send + Sync>>>,
    storage: Mutex<Storage>,
    original: Option<Arc<Baseline>>,
    sent: HashSet<String>,
    submitted_lists: HashMap<String, String>,
    preserved: Mutex<HashSet<String>>,
    adopted: Mutex<HashSet<String>>,
    blocked_collections: OnceLock<HashSet<String>>,
    #[cfg(feature = "database")]
    changed: OnceLock<HashSet<String>>,
    checked: OnceLock<HashMap<String, (String, bool)>>,
}

impl EditSnapshot {
    pub(crate) fn open(
        proof: &Value,
        submitting: bool,
        input: &Map<String, Value>,
        pending: &[String],
    ) -> Self {
        #[cfg(not(feature = "database"))]
        let _ = submitting;
        let mut snapshot = Self {
            #[cfg(feature = "database")]
            submitting,
            original: proof
                .as_str()
                .and_then(|proof| crypt::decrypt(proof).ok())
                .map(Arc::new),
            ..Self::default()
        };
        if let Some(original) = &snapshot.original
            && !original.manual_lists.is_empty()
        {
            snapshot.sent.extend(input.keys().cloned());
            for path in original.manual_lists.keys() {
                if !pending.iter().any(|name| in_list(path, name)) {
                    snapshot
                        .submitted_lists
                        .insert(path.clone(), list_hash(path, input));
                }
            }
        }
        snapshot
    }

    fn pristine_lists(
        &self,
        tree: &Tree,
        state: &FormState,
        local: &Entries<'_>,
    ) -> HashSet<String> {
        if self.submitted_lists.is_empty() {
            return HashSet::new();
        }
        // An intermediate write can reveal saved children absent from the original
        // visible hash. Accept a full match too, but never if projection lost edits.
        let original = self.original.as_deref().expect("protected list");
        let mut projected = Form::flat(tree, state);
        projected.retain(|path, _| self.sent.contains(path));
        self.submitted_lists
            .keys()
            .filter(|&path| {
                let submitted = &self.submitted_lists[path];
                (submitted == &original.manual_lists[path].visible
                    || local
                        .get(path)
                        .is_some_and(|entry| entry.fingerprint == original.fields[path]))
                    && *submitted == list_hash(path, &projected)
            })
            .cloned()
            .collect()
    }

    // A write can publish the projection even if validation fails or a refresh
    // follows it. Check omissions both before and after hooks and handlers.
    pub(crate) async fn restore_manual(
        &self,
        form: &Form,
        context: &Context,
        (tree, state): (&Tree, &FormState),
        input: &mut Map<String, Value>,
        pending: &[String],
        written: &HashSet<String>,
    ) -> laravel::Result<bool> {
        let Some(original) = &self.original else {
            return Ok(false);
        };
        let displayed = Form::browser_flat(tree, context, state).await?;
        let mut missing: HashSet<_> = original
            .fields
            .keys()
            .filter(|path| !input.contains_key(*path) && displayed.contains_key(*path))
            .cloned()
            .collect();
        for (path, list) in &original.manual_lists {
            if list.incomplete(tree, &displayed, |name| input.contains_key(name)) {
                missing.insert(path.clone());
            }
        }
        if missing.is_empty() {
            return Ok(false);
        }
        let local = entries(tree, state)?;
        let pristine = self.pristine_lists(tree, state, &local);
        if missing
            .iter()
            .any(|path| original.manual_lists.contains_key(path) && !pristine.contains(path))
            || pending
                .iter()
                .chain(written)
                .any(|path| within(path, &missing))
            || original.scope != scope(context).await?
            || !form.bind_edit_subject(context, self).await?
        {
            return Err(StructureConflict.into());
        }
        let key = context.form_key.as_deref().expect("edit form");
        let fresh = FormState::new(form.filled(context, key).await?);
        let current = form.tree(context, key, &fresh).await?;
        let saved = entries(&current, &fresh)?;
        for path in &missing {
            let (Some(now), Some(entry)) = (saved.get(path), local.get(path)) else {
                return Err(StructureConflict.into());
            };
            let before = &original.fields[path];
            if before.0 != now.fingerprint.0
                || before.0 != entry.fingerprint.0
                || current.fields_at(path).count() != 1
                || tree.fields_at(path).count() != 1
                || (original.manual_lists.contains_key(path) && before != &now.fingerprint)
            {
                return Err(StructureConflict.into());
            }
        }
        overlay_manual(input, &current, &fresh, &missing);
        Ok(true)
    }

    pub(crate) async fn different_actor(&self, context: &Context) -> laravel::Result<bool> {
        let Some(original) = &self.original else {
            return Ok(false);
        };
        Ok(original.scope.actor != scope(context).await?.actor)
    }

    pub(crate) fn bind_subject(&self, key: &str) -> bool {
        let identity = hash(&("manual", key));
        if let Some(original) = &self.original
            && original.storage.records[""].identity != identity
        {
            return false;
        }
        lock(&self.storage).records.insert(
            String::new(),
            Record {
                identity,
                contents: String::new(),
            },
        );
        true
    }

    #[cfg(feature = "database")]
    pub(crate) fn locking(context: &Context) -> Self {
        Self {
            locking: true,
            submitting: true,
            original: context.edit.as_ref().and_then(|edit| edit.original.clone()),
            ..Self::default()
        }
    }

    #[cfg(feature = "database")]
    pub(crate) fn preserves(&self, path: &str) -> bool {
        lock(&self.preserved).contains(path)
    }

    pub(crate) fn adopted(&self, path: &str) -> bool {
        let adopted = lock(&self.adopted);
        let mut current = path;
        loop {
            if adopted.contains(current) {
                return true;
            }
            let Some((parent, _)) = current.rsplit_once('.') else {
                return false;
            };
            current = parent;
        }
    }

    pub(crate) fn checked_mapping(
        &self,
        tree: &Tree,
        state: &FormState,
        target: Option<&str>,
    ) -> laravel::Result<bool> {
        let checked = self.checked.get().expect("reconciled edit");
        let selected = selected_paths(tree, state, target)?;
        #[cfg(feature = "database")]
        if tree.persistent {
            let mut changed = HashSet::new();
            for (index, entry) in tree.entries.iter().enumerate() {
                if let Some(path) = &entry.path
                    && match entry.component.as_ref().map(|component| &*component.0) {
                        Some(Inner::Node(node)) => node.relationship.is_some(),
                        Some(Inner::Field(field)) => field.base().has_relationship(),
                        _ => false,
                    }
                {
                    if let Some(selected) = &selected
                        && !selected.contains(&record_path(tree, state, index)?)
                    {
                        continue;
                    }
                    if self.subtree_changed(tree, state, index)? {
                        changed.insert(path.clone());
                    }
                }
            }
            self.changed.get_or_init(|| changed);
        }
        Ok(entries(tree, state)?.iter().all(|(path, entry)| {
            !entry.persisted
                || selected.as_ref().is_some_and(|paths| !paths.contains(path))
                || checked.get(path).is_some_and(|(definition, compared)| {
                    definition == &entry.fingerprint.0 && (*compared || self.adopted(entry.path))
                })
        }))
    }

    #[cfg(feature = "database")]
    pub(crate) fn changed_relationship(&self, path: &str) -> bool {
        self.changed.get().is_some_and(|paths| paths.contains(path))
    }

    #[cfg(feature = "database")]
    pub(crate) async fn extending(
        &self,
        context: &Context,
        tree: &Tree,
        state: &FormState,
    ) -> laravel::Result<Option<HashSet<String>>> {
        let Some(original) = &self.original else {
            return Ok(None);
        };
        if original.scope != scope(context).await? {
            return Ok(None);
        }
        let mut shown = HashSet::new();
        let mut new_field = false;
        for (path, entry) in entries(tree, state)? {
            new_field |= !original.fields.contains_key(&path);
            if let Some(rows) = entry.rows {
                new_field |= !original.collections.contains_key(&path);
                shown.insert(format!("{path}.*"));
                shown.extend(rows.into_iter().map(|(id, _)| id));
            }
        }
        if !new_field {
            return Ok(None);
        }
        for (index, entry) in tree.entries.iter().enumerate() {
            if let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
                && node.relationship.is_some()
            {
                shown.insert(record_path(tree, state, index)?);
            }
        }
        // Rebuild canonical paths, but keep the native rows used for the displayed fill.
        *lock(&self.storage) = Storage::default();
        Ok(Some(shown))
    }

    #[cfg(feature = "database")]
    pub(crate) fn extend(
        &self,
        tree: &Tree,
        state: &FormState,
        shown: &HashSet<String>,
    ) -> laravel::Result<Option<String>> {
        let mut original = self.original.as_deref().expect("original snapshot").clone();
        let storage = lock(&self.storage);
        if original.storage.records[""].identity != storage.records[""].identity {
            return Ok(None);
        }
        // A removed parent hides the entire relationship, even its unfiltered deletion set.
        if !storage.records.iter().all(|(path, record)| {
            original.storage.records.contains_key(path)
                || shown.contains(path)
                // Keep verified empty sets so a later insert still changes the subtree.
                || (path.ends_with(".*") && record.contents == hash(&Vec::<String>::new()))
        }) {
            return Ok(None);
        }
        let mut changed = false;
        for (path, entry) in entries(tree, state)? {
            if let Some(rows) = entry.rows
                && !original.collections.contains_key(&path)
            {
                original
                    .collections
                    .insert(path.clone(), rows.into_iter().map(|(id, _)| id).collect());
                // A non-persisted helper at the same path did not establish a
                // relationship definition. Keep its value, not its component kind.
                if !original.storage.attributes.contains_key(&path)
                    && let Some(helper) = original.fields.get_mut(&path)
                {
                    helper.0.clone_from(&entry.fingerprint.0);
                }
                changed = true;
            }
            if let Vacant(field) = original.fields.entry(path) {
                field.insert(entry.fingerprint);
                changed = true;
            }
        }
        if !changed {
            return Ok(None);
        }
        extend_evidence(&mut original.storage.records, &storage.records);
        extend_evidence(&mut original.storage.singular, &storage.singular);
        extend_evidence(&mut original.storage.parents, &storage.parents);
        for (path, bindings) in &storage.attributes {
            let known = original.storage.attributes.entry(path.clone()).or_default();
            for (binding, value) in bindings {
                known
                    .entry(binding.clone())
                    .or_insert_with(|| value.clone());
            }
        }
        original
            .storage
            .unverified
            .extend(storage.unverified.iter().cloned());
        crypt::encrypt(original).map(Some)
    }

    #[cfg(feature = "database")]
    pub(super) async fn missing_item(
        context: &Context,
        selector: &Value,
        error: &laravel::Error,
    ) -> laravel::Result<bool> {
        let Some(original) = context
            .edit
            .as_ref()
            .filter(|edit| edit.submitting && error.is::<ModelNotFound>())
            .and_then(|edit| edit.original.as_ref())
        else {
            return Ok(false);
        };
        // The tree is still being built. Replace each ancestor's browser key with
        // its selector so the same ID under another parent is not a stale row.
        let Some((_, collection)) = context.container_levels().split_last() else {
            return Ok(false);
        };
        let mut path = String::new();
        let mut prefix = String::new();
        for segment in collection {
            prefix = join(&prefix, segment);
            path = if original.collections.contains_key(&path) {
                let Ok(row) = item(&path, &context.state().get(&join(&prefix, "_record"))) else {
                    return Ok(false);
                };
                row
            } else {
                join(&path, segment)
            };
        }
        Ok(original
            .collections
            .get(&path)
            .is_some_and(|rows| item(&path, selector).is_ok_and(|row| rows.contains(&row)))
            && original.scope == scope(context).await?)
    }

    #[cfg(feature = "database")]
    pub(crate) fn record<M: Model>(
        &self,
        owner: &str,
        record: &M,
        generation: Option<Value>,
    ) -> laravel::Result<String> {
        if generation
            .as_ref()
            .is_some_and(|value| !value.is_string() && !value.is_i64() && !value.is_u64())
        {
            return Err(laravel::Error::msg(
                "`generation_using()` must return a string or integer",
            ));
        }
        let identity = hash(&(
            type_name::<M>(),
            M::META.connection,
            M::META.table,
            serde_json::to_value(M::META.key.get(record))?,
            generation,
        ));
        lock(&self.storage).records.insert(
            owner.to_owned(),
            Record {
                identity: identity.clone(),
                contents: fingerprint(record),
            },
        );
        Ok(identity)
    }

    #[cfg(feature = "database")]
    pub(crate) fn attribute(
        &self,
        owner: &str,
        identity: &str,
        path: &str,
        column: &str,
        value: &Value,
    ) {
        lock(&self.storage)
            .attributes
            .entry(join(owner, path))
            .or_default()
            .insert(hash(&(owner, identity, column)), hash(value));
    }

    #[cfg(feature = "database")]
    pub(crate) fn parent(&self, path: &str, parent: &str) {
        lock(&self.storage)
            .parents
            .insert(path.to_owned(), parent.to_owned());
    }

    #[cfg(feature = "database")]
    pub(crate) fn singular(&self, path: &str, present: bool) {
        lock(&self.storage)
            .singular
            .insert(path.to_owned(), present);
    }

    #[cfg(feature = "database")]
    pub(crate) fn relationship<M: Model>(
        parent: &M,
        name: &str,
        path: &str,
    ) -> laravel::Result<String> {
        let key = serde_json::to_value(M::META.key.get(parent))?;
        Ok(hash(&(type_name::<M>(), key, name, path)))
    }

    #[cfg(feature = "database")]
    pub(crate) fn loaded<M: Model>(&self, key: &str) -> Option<Vec<M>> {
        lock(&self.loaded)
            .get(key)?
            .downcast_ref::<Vec<M>>()
            .cloned()
    }

    #[cfg(feature = "database")]
    pub(crate) fn remember<M: Model>(&self, key: String, records: Vec<M>) {
        lock(&self.loaded).insert(key, Box::new(records));
    }

    #[cfg(feature = "database")]
    pub(crate) fn unverified(&self, path: &str) {
        lock(&self.storage).unverified.insert(path.to_owned());
    }

    #[cfg(feature = "database")]
    pub(crate) fn children<M: Model>(&self, key: &str) -> Option<Vec<M>> {
        self.loaded(&format!("{key}.*"))
            .or_else(|| self.loaded(key))
    }

    #[cfg(feature = "database")]
    pub(crate) fn remember_children<M: Model>(&self, key: &str, path: &str, children: Vec<M>) {
        let contents = hash(&children.iter().map(fingerprint).collect::<Vec<_>>());
        let descendants = format!("{path}.*");
        self.parent(&descendants, path);
        lock(&self.storage).records.insert(
            descendants,
            Record {
                identity: key.to_owned(),
                contents,
            },
        );
        self.remember(format!("{key}.*"), children);
    }

    pub(crate) async fn seal(
        &self,
        context: &Context,
        state: &FormState,
        tree: &Tree,
        displayed: &Map<String, Value>,
        previous: Option<(&Self, &[String])>,
    ) -> laravel::Result<String> {
        let scope = scope(context).await?;
        let mut baseline = self.capture(scope, entries(tree, state)?);
        if !tree.persistent && tree.has_collections() {
            for path in baseline.fields.keys() {
                if let Some(list) = ManualList::capture(path, tree, displayed) {
                    baseline.manual_lists.insert(path.clone(), list);
                }
            }
        }
        if let Some((previous, paths)) = previous {
            let mut original = previous
                .original
                .as_deref()
                .expect("protected save")
                .clone();
            if original.scope != baseline.scope
                || original.storage.records[""].identity != baseline.storage.records[""].identity
            {
                return Err(laravel::Error::msg(
                    "the saved form resolved a different subject",
                ));
            }
            let mut roots = HashSet::new();
            // A saved leaf can create or remove its has-one owner. Keep the owner's
            // identity in sync without accepting edits to its other fields.
            #[cfg(feature = "database")]
            if tree.persistent && !baseline.storage.singular.is_empty() {
                for (_, (name, binding)) in singulars(tree, state)? {
                    if original.storage.singular.get(&binding)
                        != baseline.storage.singular.get(&binding)
                        && paths.iter().any(|path| in_list(name, path))
                    {
                        roots.insert(binding);
                    }
                }
            }
            roots.extend(paths.iter().cloned());
            original.replace_subtrees(&roots, baseline);
            baseline = original;
        }
        crypt::encrypt(baseline)
    }

    fn capture(&self, scope: EditScope, entries: Entries<'_>) -> Baseline {
        let mut fields = HashMap::new();
        let mut collections = HashMap::new();
        for (path, entry) in entries {
            if let Some(rows) = entry.rows {
                collections.insert(path.clone(), rows.into_iter().map(|(id, _)| id).collect());
            }
            fields.insert(path, entry.fingerprint);
        }
        Baseline {
            scope,
            storage: lock(&self.storage).clone(),
            fields,
            collections,
            manual_lists: HashMap::new(),
        }
    }

    pub(crate) async fn refresh(
        &self,
        context: &Context,
        (current, fresh): (&Tree, &FormState),
        (tree, draft): (&Tree, &FormState),
        sent: &mut Map<String, Value>,
        only: Option<&HashSet<String>>,
        pending: &[String],
    ) -> laravel::Result<Refresh> {
        let Some(original) = self.original.as_deref() else {
            return Err(laravel::abort(404));
        };
        let scope = scope(context).await?;
        let storage = lock(&self.storage);
        if original.scope != scope
            || original.storage.records[""].identity != storage.records[""].identity
        {
            return Err(laravel::abort(404));
        }
        let saved = entries(current, fresh)?;
        let local = entries(tree, draft)?;
        let lists = self.pristine_lists(tree, draft, &local);
        let (dirty, dirty_parents) = original.dirty_paths(&local, &saved, pending, &lists);
        let selected = |name: &str| only.is_none_or(|paths| within(name, paths));
        let pristine =
            |name: &str| selected(name) && !dirty.contains(name) && !dirty_parents.contains(name);
        let mut baseline = original.clone();
        let mut manual = HashMap::new();
        if !tree.persistent {
            // Projection can default a field omitted while hidden. Use the original
            // input to distinguish that from a draft, including an explicit null.
            for (path, entry) in saved {
                let missing = !sent.contains_key(&path) && !pending.contains(&path);
                if (missing && !dirty_parents.contains(entry.path))
                    || (local.contains_key(&path) && pristine(entry.path))
                {
                    manual.insert(path, entry.fingerprint);
                }
            }
            overlay_manual(sent, current, fresh, &manual.keys().cloned().collect());
            return Ok(Refresh { baseline, manual });
        }

        // Adopt a pristine relationship's deletion evidence as well as its fields,
        // even when membership hasn't changed since the previous read.
        #[cfg(feature = "database")]
        let mut copies =
            storage.refresh_singulars(&original.storage, current, fresh, tree, draft, pristine)?;
        #[cfg(not(feature = "database"))]
        let mut copies: Vec<(String, String)> = Vec::new();
        let mut roots: HashSet<_> = copies.iter().map(|(path, _)| path.clone()).collect();
        let mut fields: Vec<_> = local.iter().collect();
        fields.sort_unstable_by_key(|(_, entry)| entry.index);
        for (path, entry) in fields {
            let Some(now) = saved.get(path) else { continue };
            let name = entry.path;
            // Individual children may move only within a record-backed collection.
            if within(path, &roots)
                || tree.ancestors(entry.index).into_iter().any(|index| {
                    tree.entries[index].field().is_some_and(|field| {
                        field.item_schema().is_some() && !field.base().has_relationship()
                    })
                })
            {
                continue;
            }
            let owner = record_path(tree, draft, entry.index)?;
            if !storage.same_owner(&original.storage, &owner) {
                continue;
            }
            if tree.entries[entry.index]
                .field()
                .is_some_and(|field| field.item_schema().is_some())
            {
                if pristine(name) {
                    roots.insert(path.clone());
                    copies.push((path.clone(), name.to_owned()));
                } else if let Some(rows) = &entry.rows
                    && entry.fingerprint.0 == now.fingerprint.0
                {
                    for (id, key) in rows {
                        let row = join(name, key);
                        if pristine(&row)
                            && storage.records.contains_key(id)
                            && storage.same_owner(&original.storage, id)
                        {
                            roots.insert(id.clone());
                            copies.push((id.clone(), row));
                        }
                    }
                }
                continue;
            }
            if dirty.contains(name) || !selected(name) {
                continue;
            }
            draft.set(name, fresh.get(now.path));
            baseline.adopt_field(path.clone(), now.fingerprint.clone(), &storage);
        }
        if !roots.is_empty() {
            let aligned = storage.align_rows(&original.storage, &local, &saved, fresh);
            for (path, name) in copies {
                if path
                    .rsplit_once('.')
                    .is_none_or(|(parent, _)| !within(parent, &roots))
                {
                    draft.set(&name, aligned.get(&name));
                }
            }
            drop(storage);
            baseline.replace_subtrees(&roots, self.capture(scope, saved));
        }
        Ok(Refresh { baseline, manual })
    }

    pub(crate) fn finish_refresh(
        &self,
        Refresh {
            mut baseline,
            manual,
        }: Refresh,
        fresh: (&Tree, &FormState),
        before: &Tree,
        after: (&Tree, &FormState),
        displayed: &Map<String, Value>,
    ) -> laravel::Result<String> {
        let (tree, state) = after;
        if !tree.persistent {
            // A refreshed driver may hide a candidate or reveal it again. Only
            // advance the comparison for saved values the editor actually sees.
            for (path, entry) in entries(tree, state)? {
                if displayed.contains_key(entry.path)
                    && manual.get(&path) == Some(&entry.fingerprint)
                {
                    if let Some(list) = ManualList::capture(&path, tree, displayed) {
                        baseline.manual_lists.insert(path.clone(), list);
                    }
                    baseline.fields.insert(path, entry.fingerprint);
                } else if baseline.manual_lists.get(&path).is_some_and(|list| {
                    list.incomplete(tree, displayed, |name| self.sent.contains(name))
                }) {
                    return Err(StructureConflict.into());
                }
            }
            return crypt::encrypt(baseline);
        }

        let original = self.original.as_deref().expect("refreshed edit");
        // A lossy fill can conceal a concurrent storage change. Even when we
        // adopted a whole record, a later save must still detect that change.
        for (path, attributes) in &mut baseline.storage.attributes {
            if baseline.fields.get(path) == original.fields.get(path)
                && let Some(previous) = original.storage.attributes.get(path)
                && previous.keys().eq(attributes.keys())
            {
                attributes.clone_from(previous);
            }
        }

        // Only extend the comparison for a field actually revealed by this read.
        // Matching the displayed value alone never establishes row membership.
        if tree
            .fields()
            .any(|(_, _, path)| before.fields_at(path).next().is_none())
        {
            let saved = entries(fresh.0, fresh.1)?;
            let storage = lock(&self.storage);
            for (path, entry) in entries(tree, state)? {
                if before.fields_at(entry.path).next().is_some()
                    || !displayed.contains_key(entry.path)
                    || baseline.fields.contains_key(&path)
                    || original.fields.contains_key(&path)
                    || entry.rows.is_some()
                    || entry.ambiguous
                    || !saved
                        .get(&path)
                        .is_some_and(|now| !now.ambiguous && entry.fingerprint == now.fingerprint)
                    || !storage
                        .same_owner(&baseline.storage, &record_path(tree, state, entry.index)?)
                {
                    continue;
                }
                baseline.adopt_field(path, entry.fingerprint, &storage);
            }
        }
        crypt::encrypt(baseline)
    }

    #[expect(
        clippy::too_many_arguments,
        reason = "each state has its own resolved schema and item keys"
    )]
    #[expect(
        clippy::too_many_lines,
        reason = "compare all fields and apply choices before deciding participation"
    )]
    pub(crate) async fn reconcile(
        &self,
        form: &Form,
        context: &Context,
        resolutions: &Value,
        fresh: &FormState,
        current: &Tree,
        draft: &FormState,
        tree: &Tree,
        target: Option<&str>,
    ) -> laravel::Result<Option<Value>> {
        let Some(original) = &self.original else {
            return Ok(Some(conflict("reload")));
        };
        let current_scope = scope(context).await?;
        let mut storage = lock(&self.storage).clone();
        if original.scope != current_scope
            || original.storage.records[""].identity != storage.records[""].identity
        {
            return Ok(Some(conflict("reload")));
        }
        let saved = entries(current, fresh)?;
        let mut local = entries(tree, draft)?;
        for (path, entry) in &local {
            if let Some(rows) = &entry.rows
                && rows.iter().any(|(id, _)| {
                    !id.starts_with("new:")
                        && !storage.records.contains_key(id)
                        && !original.storage.records.contains_key(id)
                })
                && saved.contains_key(path)
            {
                return Err(laravel::abort(404).with_header("X-Filament-Edit-Refusal", "operation"));
            }
        }
        // Verify every selector, but don't adopt a remote row or reject a changed
        // owner outside the save. Rules must see the editor's other draft values.
        if let Some(selected) = selected_paths(tree, draft, target)? {
            local.retain(|path, _| selected.contains(path));
            storage
                .records
                .retain(|path, _| path.is_empty() || within(path, &selected));
            storage.singular.retain(|path, _| within(path, &selected));
        }
        let Some(blocked_collections) = original.merge_rows(
            &storage,
            &local,
            draft,
            &saved,
            fresh,
            &mut lock(&self.adopted),
        ) else {
            return Ok(Some(conflict("structure")));
        };
        self.blocked_collections.get_or_init(|| blocked_collections);

        // A later field can control whether an earlier one is submitted. Adopt remote-only
        // changes inside the target before evaluating any of those conditions.
        let mut divergent = Vec::new();
        for (path, entry) in &local {
            let Some(now) = saved.get(path) else {
                if !entry.persisted {
                    continue;
                }
                return Ok(Some(conflict("structure")));
            };
            let stored = storage.attributes.get(path);
            // A shared path can fill from one binding and write another. A single
            // choice cannot resolve a change to either, but fresh edits are safe.
            if entry.fingerprint.0 != now.fingerprint.0
                || (entry.rows.is_none()
                    && entry.ambiguous
                    && stored != original.storage.attributes.get(path))
            {
                return Ok(Some(conflict("structure")));
            }
            let Some(before) = original.fields.get(path) else {
                if !tree.persistent {
                    return Ok(Some(conflict("structure")));
                }
                if entry.rows.is_some() {
                    continue;
                }
                if entry.fingerprint == now.fingerprint {
                    lock(&self.preserved).insert(entry.path.to_owned());
                } else if entry.persisted {
                    let owner = record_path(tree, draft, entry.index)?;
                    if storage.records.get(&owner) != original.storage.records.get(&owner) {
                        return Ok(Some(conflict("structure")));
                    }
                }
                continue;
            };
            if before.0 != now.fingerprint.0
                && (!tree.persistent
                    || original.storage.attributes.contains_key(path)
                    || original.collections.contains_key(path))
            {
                return Ok(Some(conflict("structure")));
            }
            let resolution = &resolutions[entry.path];
            if entry.rows.is_some() {
                continue;
            }
            let merge = merge_field(
                before,
                &entry.fingerprint,
                &now.fingerprint,
                stored == original.storage.attributes.get(path),
                !resolution.is_null(),
            );
            if matches!(merge, Merge::Draft) {
                continue;
            }
            if matches!(merge, Merge::Saved) {
                lock(&self.preserved).insert(entry.path.to_owned());
                draft.set(entry.path, fresh.get(now.path));
            } else {
                // Extending a baseline for another field must not expire this choice.
                let comparison = hash(&(
                    &original.scope,
                    &original.storage.records[""].identity,
                    path,
                    before,
                    original.storage.attributes.get(path),
                    &entry.fingerprint,
                    &now.fingerprint,
                    stored,
                ));
                let choice = resolution["token"]
                    .as_str()
                    .and_then(|token| crypt::decrypt::<Comparison>(token).ok())
                    .filter(|token| token.comparison == comparison)
                    .and_then(|token| Some((resolution["choice"].as_str()?, token.display)));
                if matches!(choice, Some(("saved", _))) {
                    lock(&self.preserved).insert(entry.path.to_owned());
                    draft.set(entry.path, fresh.get(now.path));
                }
                divergent.push((path, now, comparison, choice));
            }
        }

        let mut fields = Vec::new();
        // A schema callback can freeze a submission flag at construction time.
        let tree = form
            .tree(
                context,
                context.form_key.as_deref().expect("edit form"),
                draft,
            )
            .await?;
        let merged = entries(&tree, draft)?;
        let mut submitted = HashMap::new();
        divergent.sort_unstable_by_key(|(path, ..)| local[*path].index);
        for (path, now, comparison, choice) in divergent {
            let Some(entry) = merged.get(path) else {
                continue;
            };
            if entry.fingerprint.0 != now.fingerprint.0 {
                return Ok(Some(conflict("structure")));
            }
            // A path has one fill source, but a different field sharing that path
            // may be the one that actually submits it.
            let mut participates = false;
            let mut display = true;
            'fields: for (index, field) in tree.fields_at(entry.path) {
                for ancestor in tree.ancestors(index).into_iter().rev() {
                    let Some(parent) = tree.entries[ancestor].field() else {
                        continue;
                    };
                    if let Vacant(flag) = submitted.entry(ancestor) {
                        let at = tree.at(&context.with_state(draft.snapshot()), ancestor);
                        flag.insert(parent.is_submitted(&at, draft).await?);
                    }
                    if !submitted[&ancestor] {
                        continue 'fields;
                    }
                }
                let here = tree.at(&context.with_state(draft.snapshot()), index);
                if !field.is_submitted(&here, draft).await? {
                    continue;
                }
                if field.item_schema().is_some()
                    || tree.hidden_disabled(index, context, draft).await? != (false, false)
                {
                    return Ok(Some(conflict("structure")));
                }
                participates = true;
                display &= field.shows_conflict_values(&here).await?;
            }
            if !participates {
                continue;
            }
            let value = fresh.get(now.path);
            for (index, field) in current.fields_at(now.path) {
                if current.hidden_disabled(index, context, fresh).await? != (false, false) {
                    return Ok(Some(conflict("structure")));
                }
                let there = current.at(&context.with_state(fresh.snapshot()), index);
                display &= field.shows_conflict_values(&there).await?;
            }
            match choice {
                Some(("draft" | "saved", previous)) if previous == display => (),
                Some(("saved", _)) => return Ok(Some(conflict("structure"))),
                _ => {
                    let token = crypt::encrypt(Comparison {
                        comparison,
                        display,
                    })?;
                    let mut row = json!({"path":entry.path, "token":token});
                    if display {
                        row["draft"] = draft.get(entry.path);
                        row["saved"] = value;
                    }
                    fields.push(row);
                }
            }
        }
        self.checked.get_or_init(|| {
            saved
                .into_iter()
                .map(|(path, entry)| {
                    let compared = local.contains_key(&path);
                    (path, (entry.fingerprint.0, compared))
                })
                .collect()
        });
        Ok((!fields.is_empty()).then(|| json!({"fields":fields})))
    }

    #[cfg(feature = "database")]
    pub(crate) fn deletion_conflict(
        &self,
        tree: &Tree,
        state: &FormState,
        submitted: &HashSet<usize>,
        conditions: &HashMap<usize, bool>,
    ) -> laravel::Result<bool> {
        let Some(original) = &self.original else {
            return Ok(false);
        };
        // Relationship rows supply the shared state, so they cannot show whether
        // submitting an attribute at the same path would replace changed JSON.
        for path in tree.shared_item_paths() {
            if let Some((index, _)) = tree
                .fields_at(path)
                .find(|(_, field)| field.base().has_relationship())
                && tree.fields_at(path).any(|(index, field)| {
                    submitted.contains(&index)
                        && field.base().has_attribute()
                        && !field.base().has_relationship()
                })
                && !self.adopted(path)
            {
                let location = canonical(tree, state, index, path)?;
                if lock(&self.storage).attributes.get(&location)
                    != original.storage.attributes.get(&location)
                {
                    return Ok(true);
                }
            }
        }
        // Only a repeater that still submits after merging its drivers can change the list.
        if let Some(blocked) = self.blocked_collections.get()
            && !blocked.is_empty()
        {
            for (index, field, _) in tree.fields() {
                if submitted.contains(&index)
                    && field.base().has_relationship()
                    && blocked.contains(&record_path(tree, state, index)?)
                {
                    return Ok(true);
                }
            }
        }
        for (&index, &keep) in conditions {
            if !keep && !tree.identities(index, state).values().any(Value::is_null) {
                let path = record_path(tree, state, index)?;
                let storage = lock(&self.storage);
                if !storage.singular.contains_key(&path) || original.changed(&storage, &path) {
                    return Ok(true);
                }
            }
        }
        Ok(false)
    }

    #[cfg(feature = "database")]
    pub(crate) fn subtree_changed(
        &self,
        tree: &Tree,
        state: &FormState,
        index: usize,
    ) -> laravel::Result<bool> {
        let Some(original) = &self.original else {
            return Ok(false);
        };
        let path = record_path(tree, state, index)?;
        Ok(original.changed(&lock(&self.storage), &path))
    }

    #[cfg(feature = "database")]
    pub(crate) fn selectors(value: &Value) -> Value {
        match value {
            Value::Array(items) => Value::Array(items.iter().map(Self::selectors).collect()),
            Value::Object(data) => {
                let mut selectors = Map::new();
                for (path, value) in data {
                    if path == "_record" {
                        selectors.insert(path.clone(), value.clone());
                    } else if value.is_object() || value.is_array() {
                        selectors.insert(path.clone(), Self::selectors(value));
                    }
                }
                Value::Object(selectors)
            }
            _ => Value::Null,
        }
    }
}

impl fmt::Debug for EditSnapshot {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("EditSnapshot")
            .finish_non_exhaustive()
    }
}

#[derive(Default, Clone, Serialize, Deserialize)]
struct Storage {
    records: HashMap<String, Record>,
    attributes: HashMap<String, BTreeMap<String, String>>,
    singular: HashMap<String, bool>,
    parents: HashMap<String, String>,
    unverified: HashSet<String>,
}

impl Storage {
    #[cfg(feature = "database")]
    fn refresh_singulars(
        &self,
        original: &Self,
        current: &Tree,
        fresh: &FormState,
        tree: &Tree,
        draft: &FormState,
        pristine: impl Fn(&str) -> bool,
    ) -> laravel::Result<Vec<(String, String)>> {
        let mut copies = Vec::new();
        if !tree.persistent || self.singular.is_empty() {
            return Ok(copies);
        }
        let saved = singulars(current, fresh)?;
        for (path, (name, binding)) in singulars(tree, draft)? {
            if pristine(name)
                && saved
                    .get(&path)
                    .is_some_and(|(_, target)| &binding == target)
                && original.singular.contains_key(&binding)
                && self.singular.contains_key(&binding)
                && self
                    .parents
                    .get(&binding)
                    .is_some_and(|parent| self.same_owner(original, parent))
            {
                copies.push((path, name.to_owned()));
            }
        }
        Ok(copies)
    }

    // Re-key nested lists before their parents, while their paths still use the
    // fill's keys. A replaced ancestor also breaks the identity of every child.
    fn align_rows(
        &self,
        original: &Self,
        local: &Entries<'_>,
        saved: &Entries<'_>,
        fresh: &FormState,
    ) -> FormState {
        let aligned = FormState::new(fresh.snapshot());
        let mut collections = saved
            .iter()
            .filter_map(|(path, entry)| {
                Some((entry, entry.rows.as_ref()?, local.get(path)?.rows.as_ref()?))
            })
            .collect::<Vec<_>>();
        collections.sort_unstable_by_key(|(entry, _, _)| entry.index);
        for (entry, current, mine) in collections.into_iter().rev() {
            let keys: HashMap<_, _> = mine.iter().map(|(id, key)| (id, key)).collect();
            let used: HashSet<_> = mine.iter().map(|(_, key)| key.as_str()).collect();
            let latest = aligned.get(entry.path);
            let mut rows = Map::new();
            for (id, key) in current {
                let target = if let Some(previous) = keys.get(id)
                    && self.same_owner(original, id)
                {
                    (*previous).clone()
                } else {
                    new_item_key(|key| used.contains(key) || rows.contains_key(key))
                };
                rows.insert(target, latest[key].clone());
            }
            aligned.set(entry.path, Value::Object(rows));
        }
        aligned
    }

    fn same_owner<'a>(&'a self, original: &Self, mut owner: &'a str) -> bool {
        while !owner.is_empty() {
            if original.parents.get(owner) != self.parents.get(owner)
                || original.records.get(owner).map(|record| &record.identity)
                    != self.records.get(owner).map(|record| &record.identity)
            {
                return false;
            }
            let Some(parent) = self.parents.get(owner) else {
                break;
            };
            owner = parent;
        }
        true
    }

    fn owns<'a>(&'a self, root: &str, mut path: &'a str) -> bool {
        while !path.is_empty() {
            if path == root {
                return true;
            }
            let Some(parent) = self.parents.get(path) else {
                break;
            };
            path = parent;
        }
        false
    }
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
struct Record {
    identity: String,
    contents: String,
}

#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
struct Fingerprint(String, String);

#[derive(PartialEq, Serialize, Deserialize)]
struct Comparison {
    comparison: String,
    display: bool,
}

#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
struct EditScope {
    actor: String,
    target: String,
}

pub(crate) struct Refresh {
    baseline: Baseline,
    manual: HashMap<String, Fingerprint>,
}

#[derive(Clone, Serialize, Deserialize)]
struct Baseline {
    scope: EditScope,
    storage: Storage,
    fields: HashMap<String, Fingerprint>,
    collections: HashMap<String, Vec<String>>,
    #[serde(default, skip_serializing_if = "HashMap::is_empty")]
    manual_lists: HashMap<String, ManualList>,
}

impl Baseline {
    fn adopt_field(&mut self, path: String, fingerprint: Fingerprint, storage: &Storage) {
        if let Some(attributes) = storage.attributes.get(&path) {
            self.storage
                .attributes
                .insert(path.clone(), attributes.clone());
        }
        self.fields.insert(path, fingerprint);
    }

    fn dirty_paths<'a>(
        &self,
        local: &Entries<'a>,
        saved: &Entries<'_>,
        pending: &'a [String],
        pristine_lists: &HashSet<String>,
    ) -> (HashSet<&'a str>, HashSet<&'a str>) {
        let mut dirty: HashSet<_> = pending.iter().map(String::as_str).collect();
        for (path, entry) in local {
            let changed = if self.manual_lists.contains_key(path) {
                !pristine_lists.contains(path) || self.fields[path].0 != entry.fingerprint.0
            } else {
                self.fields.get(path) != Some(&entry.fingerprint)
            };
            if changed
                || entry.ambiguous
                || saved
                    .get(path)
                    .is_some_and(|now| now.ambiguous || entry.fingerprint.0 != now.fingerprint.0)
            {
                dirty.insert(entry.path);
            }
        }
        let mut parents = HashSet::new();
        for mut path in dirty.iter().copied() {
            while let Some((parent, _)) = path.rsplit_once('.') {
                parents.insert(parent);
                path = parent;
            }
        }
        (dirty, parents)
    }

    fn replace_subtrees(&mut self, roots: &HashSet<String>, fresh: Self) {
        let replaced = |path: &str| within(path, roots);
        replace_paths(&mut self.fields, fresh.fields, replaced);
        replace_paths(&mut self.manual_lists, fresh.manual_lists, replaced);
        replace_paths(&mut self.collections, fresh.collections, replaced);
        replace_paths(
            &mut self.storage.attributes,
            fresh.storage.attributes,
            replaced,
        );
        replace_paths(&mut self.storage.records, fresh.storage.records, replaced);
        replace_paths(&mut self.storage.parents, fresh.storage.parents, replaced);
        replace_paths(&mut self.storage.singular, fresh.storage.singular, replaced);
        self.storage.unverified.retain(|path| !replaced(path));
        self.storage.unverified.extend(
            fresh
                .storage
                .unverified
                .into_iter()
                .filter(|path| replaced(path)),
        );
    }

    fn changed(&self, storage: &Storage, root: &str) -> bool {
        // A browser prefix can be shared by unrelated owners. Follow both
        // relationship trees so a hidden descendant still protects its parent.
        [&self.storage, storage].into_iter().any(|proof| {
            proof.unverified.iter().any(|path| proof.owns(root, path))
                || proof.records.keys().any(|path| {
                    (storage.records.get(path) != self.storage.records.get(path)
                        || storage.parents.get(path) != self.storage.parents.get(path))
                        && proof.owns(root, path)
                })
        })
    }

    fn merge_rows(
        &self,
        storage: &Storage,
        local: &Entries<'_>,
        draft: &FormState,
        saved: &Entries<'_>,
        fresh: &FormState,
        adopted: &mut HashSet<String>,
    ) -> Option<HashSet<String>> {
        let mut blocked = HashSet::new();
        let edited = |root: &str| {
            let prefix = format!("{root}.");
            local.iter().any(|(path, field)| {
                path.starts_with(&prefix) && self.fields.get(path) != Some(&field.fingerprint)
            })
        };
        for (path, record) in &storage.records {
            if self
                .storage
                .records
                .get(path)
                .is_some_and(|previous| previous.identity != record.identity)
            {
                return None;
            }
        }
        for (path, present) in &storage.singular {
            if self
                .storage
                .singular
                .get(path)
                .is_some_and(|before| before != present)
            {
                return None;
            }
        }
        for (path, entry) in local {
            if let Some(mine) = &entry.rows
                && !self.collections.contains_key(path)
                && let Some(current) = saved.get(path).and_then(|field| field.rows.as_ref())
                && current
                    .iter()
                    .any(|(id, _)| !mine.iter().any(|(selector, _)| selector == id))
            {
                blocked.insert(path.clone());
            }
        }
        for (path, before) in &self.collections {
            let (Some(entry), Some(now)) = (local.get(path), saved.get(path)) else {
                continue;
            };
            let (Some(mine), Some(current)) = (&entry.rows, &now.rows) else {
                return None;
            };
            let keys: HashMap<_, _> = mine.iter().map(|(id, key)| (id, key)).collect();
            if before.iter().any(|id| {
                !keys.contains_key(id)
                    && storage.records.contains_key(id)
                    && self.changed(storage, id)
            }) {
                blocked.insert(path.clone());
                continue;
            }
            let order = current.iter().map(|(id, _)| id);
            if order.clone().eq(before) || order.eq(mine.iter().map(|(id, _)| id)) {
                continue;
            }
            if mine.iter().map(|(id, _)| id).ne(before) {
                blocked.insert(path.clone());
                continue;
            }
            if before
                .iter()
                .any(|id| !storage.records.contains_key(id) && edited(id))
            {
                return None;
            }
            let rows = draft.get(entry.path);
            let latest = fresh.get(now.path);
            let mut merged = Map::new();
            for (id, key) in current {
                if let Some(key) = keys.get(id) {
                    merged.insert((*key).clone(), rows[*key].clone());
                } else {
                    let mut new_key = key.clone();
                    while rows.get(&new_key).is_some() || merged.contains_key(&new_key) {
                        new_key = laravel::str::random(16);
                    }
                    adopted.insert(join(entry.path, &new_key));
                    merged.insert(new_key, latest[key].clone());
                }
            }
            draft.set(entry.path, Value::Object(merged));
        }
        Some(blocked)
    }
}

#[cfg(feature = "database")]
fn singulars<'a>(
    tree: &'a Tree,
    state: &FormState,
) -> laravel::Result<HashMap<String, (&'a str, String)>> {
    let mut singulars = HashMap::new();
    for (index, entry) in tree.entries.iter().enumerate() {
        let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
        else {
            continue;
        };
        let Some(name) = entry.path.as_deref() else {
            continue;
        };
        if node.relationship.is_none()
            || tree.fields().any(|(field, _, path)| {
                (name == path
                    || path
                        .strip_prefix(name)
                        .is_some_and(|rest| rest.starts_with('.')))
                    && !tree.ancestors(field).contains(&index)
            })
        {
            continue;
        }
        singulars.insert(
            canonical(tree, state, index, name)?,
            (name, record_path(tree, state, index)?),
        );
    }
    Ok(singulars)
}

fn replace_paths<T>(
    original: &mut HashMap<String, T>,
    fresh: HashMap<String, T>,
    replaced: impl Fn(&str) -> bool,
) {
    original.retain(|path, _| !replaced(path));
    original.extend(fresh.into_iter().filter(|(path, _)| replaced(path)));
}

type Entries<'a> = HashMap<String, Entry<'a>>;

fn overlay_manual(
    input: &mut Map<String, Value>,
    tree: &Tree,
    fresh: &FormState,
    paths: &HashSet<String>,
) {
    if paths.is_empty() {
        return;
    }
    // A replaced list must not inherit children of the editor's previous rows.
    input.retain(|path, _| !within(path, paths));
    input.extend(
        Form::flat(tree, fresh)
            .into_iter()
            .filter(|(path, _)| within(path, paths)),
    );
}

#[derive(Clone, Serialize, Deserialize)]
struct ManualList {
    visible: String,
    items: HashSet<String>,
}

impl ManualList {
    fn capture(path: &str, tree: &Tree, displayed: &Map<String, Value>) -> Option<Self> {
        if !tree
            .fields_at(path)
            .any(|(_, field)| field.item_schema().is_some())
        {
            return None;
        }
        let items = tree
            .entries
            .iter()
            .filter(|entry| entry.item.is_some())
            .filter_map(|entry| entry.path.as_ref())
            .filter(|item| in_list(path, item))
            .cloned()
            .collect();
        Some(Self {
            visible: list_hash(path, displayed),
            items,
        })
    }

    fn incomplete(
        &self,
        tree: &Tree,
        displayed: &Map<String, Value>,
        supplied: impl Fn(&str) -> bool,
    ) -> bool {
        // Browser keys only distinguish new rows, where defaults are intentional.
        // They cannot bind an existing draft to an individual saved row.
        tree.state_fields().any(|(index, _, path)| {
            displayed.contains_key(path)
                && !supplied(path)
                && tree
                    .ancestors(index)
                    .into_iter()
                    .map(|ancestor| &tree.entries[ancestor])
                    .find(|entry| entry.item.is_some())
                    .and_then(|entry| entry.path.as_ref())
                    .is_some_and(|item| self.items.contains(item))
        })
    }
}

fn in_list(root: &str, path: &str) -> bool {
    path == root
        || path
            .strip_prefix(root)
            .is_some_and(|suffix| suffix.starts_with('.'))
}

fn list_hash(root: &str, values: &Map<String, Value>) -> String {
    hash(
        &values
            .iter()
            .filter(|(path, _)| in_list(root, path))
            .collect::<BTreeMap<_, _>>(),
    )
}

struct Entry<'a> {
    path: &'a str,
    index: usize,
    persisted: bool,
    ambiguous: bool,
    rows: Option<Vec<(String, String)>>,
    fingerprint: Fingerprint,
}

fn normalize_manual_value(tree: &Tree, path: &str, value: &mut Value) {
    match value {
        Value::Object(values) => {
            // Resolve nested collection paths before discarding their browser item keys.
            for (key, child) in values.iter_mut() {
                normalize_manual_value(tree, &join(path, key), child);
            }
            if tree
                .fields_at(path)
                .any(|(_, field)| field.item_schema().is_some())
            {
                *value = Value::Array(mem::take(values).into_values().collect());
            } else {
                values.sort_keys();
            }
        }
        Value::Array(values) => {
            for child in values {
                normalize_manual_value(tree, path, child);
            }
        }
        // The browser serializes an integral float without its fractional part.
        Value::Number(number) if number.is_f64() => {
            if let Some(float) = number.as_f64()
                && float.fract() == 0.0
                && let Some(whole) = float.to_i128().and_then(Number::from_i128)
            {
                *number = whole;
            }
        }
        _ => (),
    }
}

fn entries<'a>(tree: &'a Tree, state: &FormState) -> laravel::Result<Entries<'a>> {
    let mut entries = HashMap::new();
    if !tree.persistent {
        // Manual lists have no trusted row identities. Compare a whole list once,
        // never independently merge children whose positions might have changed.
        for (index, field, path) in tree.state_fields() {
            if tree
                .ancestors(index)
                .iter()
                .any(|parent| tree.entries[*parent].item.is_some())
            {
                continue;
            }
            let mut value = state.get(path);
            normalize_manual_value(tree, path, &mut value);
            entries.insert(
                path.to_owned(),
                Entry {
                    path,
                    index,
                    persisted: true,
                    ambiguous: false,
                    rows: None,
                    fingerprint: Fingerprint(hash(&field.base().kind), hash(&value)),
                },
            );
        }
        return Ok(entries);
    }
    #[cfg(feature = "database")]
    for (index, field, path) in tree.state_fields() {
        let location = canonical(tree, state, index, path)?;
        let mut value = state.get(path);
        let base = field.base();
        let mut rows = None;
        if base.has_relationship()
            && let Some(items) = value.as_object()
        {
            let mut keys = Vec::new();
            for (key, row) in items {
                let id = if row["_record"].is_null() {
                    format!("new:{key}")
                } else {
                    item(&location, &row["_record"])?
                };
                keys.push((id, key.clone()));
            }
            value = Value::Array(
                keys.iter()
                    .map(|(id, _)| Value::String(id.clone()))
                    .collect(),
            );
            rows = Some(keys);
        }
        let mut bindings = Vec::new();
        for (target, other) in tree.fields_at(path) {
            let Some(column) = &other.base().attribute else {
                continue;
            };
            let owner = tree
                .ancestors(target)
                .into_iter()
                .filter_map(|ancestor| {
                    match &*tree.entries[ancestor].component.as_ref()?.0 {
                        Inner::Node(node) => node.relationship.as_ref(),
                        Inner::Field(field) => field.base().relationship.as_ref(),
                        Inner::Form(_) => None,
                    }
                    .map(|relationship| relationship.name)
                })
                .collect::<Vec<_>>();
            bindings.push((owner, column.name()));
        }
        bindings.dedup();
        let definition = hash(&(
            &base.kind,
            &bindings,
            base.relationship
                .as_ref()
                .map(|relationship| relationship.name),
        ));
        let fingerprint = Fingerprint(definition, hash(&value));
        entries.insert(
            location,
            Entry {
                path,
                index,
                ambiguous: bindings.len() > 1,
                persisted: (base.has_attribute() || base.has_relationship())
                    && !tree.identities(index, state).values().any(Value::is_null),
                rows,
                fingerprint,
            },
        );
    }
    Ok(entries)
}

fn selected_paths(
    tree: &Tree,
    state: &FormState,
    target: Option<&str>,
) -> laravel::Result<Option<HashSet<String>>> {
    let Some(target) = target else {
        return Ok(None);
    };
    let owner = tree.index_of(target).ok_or_else(|| laravel::abort(404))?;
    if tree
        .ancestors(owner)
        .iter()
        .any(|&index| tree.entries[index].item.is_some())
    {
        return Err(laravel::abort(422));
    }
    let mut paths = HashSet::new();
    for (index, _, path) in tree.fields() {
        let ancestors = tree.ancestors(index);
        if index != owner && !ancestors.contains(&owner) {
            continue;
        }
        paths.insert(canonical(tree, state, index, path)?);
        #[cfg(feature = "database")]
        for ancestor in ancestors {
            if let Some(Inner::Node(node)) = tree.entries[ancestor]
                .component
                .as_ref()
                .map(|component| &*component.0)
                && node.relationship.is_some()
            {
                paths.insert(record_path(tree, state, ancestor)?);
            }
        }
    }
    Ok(Some(paths))
}

fn record_path(tree: &Tree, state: &FormState, index: usize) -> laravel::Result<String> {
    let mut owner = String::new();
    for target in tree.ancestors(index).into_iter().rev().chain([index]) {
        let entry = &tree.entries[target];
        let Some(path) = &entry.path else {
            continue;
        };
        #[cfg(feature = "database")]
        if let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
            && let Some(relationship) = &node.relationship
        {
            owner = singular_path(
                &canonical(tree, state, index, path)?,
                &owner,
                relationship.name,
            );
            continue;
        }
        if entry.item.is_some()
            || (target == index
                && entry
                    .field()
                    .is_some_and(|field| field.base().has_relationship()))
        {
            owner = canonical(tree, state, index, path)?;
        }
    }
    Ok(owner)
}

#[cfg(feature = "database")]
pub(super) fn singular_path(path: &str, owner: &str, relationship: &str) -> String {
    format!("{path}.#{}", hash(&(owner, relationship)))
}

fn canonical(tree: &Tree, state: &FormState, index: usize, path: &str) -> laravel::Result<String> {
    let mut path = path.to_owned();
    for (identity, selector) in tree.identities(index, state) {
        if !selector.is_null()
            && let Some(row) = identity.strip_suffix("._record")
            && let Some((collection, _)) = row.rsplit_once('.')
            && path.starts_with(row)
        {
            path.replace_range(..row.len(), &item(collection, &selector)?);
        }
    }
    Ok(path)
}

pub(super) fn item(collection: &str, selector: &Value) -> laravel::Result<String> {
    let key = match selector {
        Value::String(key) => key.clone(),
        Value::Number(key) if key.is_i64() || key.is_u64() => key.to_string(),
        _ => {
            return Err(InvalidInput::new()
                .with(
                    "_record",
                    crate::localization::get("filament-forms::validation.invalid_identifier"),
                )
                .into());
        }
    };
    Ok(join(collection, &format!("@{}", hash(&key))))
}

// A newly revealed owner may share an absolute path with an earlier one. Keep
// the first observation of each binding, not just the first owner of the path.
#[cfg(feature = "database")]
fn extend_evidence<T: Clone>(original: &mut HashMap<String, T>, current: &HashMap<String, T>) {
    for (path, value) in current {
        original
            .entry(path.clone())
            .or_insert_with(|| value.clone());
    }
}

async fn scope(context: &Context) -> laravel::Result<EditScope> {
    let actor = context.viewer_key().await?;
    Ok(EditScope {
        actor: hash(&actor),
        target: hash(&(
            context.request().uri(),
            &context.panel.id,
            &context.form_key,
            &context.surface_path,
        )),
    })
}

#[cfg(feature = "database")]
fn fingerprint<M: Model>(record: &M) -> String {
    let columns = M::META
        .columns
        .iter()
        .map(|column| (column.name, (column.value)(record)))
        .collect::<Vec<_>>();
    hash(&columns)
}

fn hash(value: &impl fmt::Debug) -> String {
    let mut result = String::with_capacity(32);
    for byte in &Sha256::digest(format!("{value:?}"))[..16] {
        write!(result, "{byte:02x}").expect("writing to a string");
    }
    result
}

pub(crate) fn conflict(reason: &str) -> Value {
    json!({"fields":[],"reason":reason})
}
