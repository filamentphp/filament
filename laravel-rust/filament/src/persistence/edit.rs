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
use laravel_http::http::identity::Identify;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Number, Value, json};
use sha2::{Digest, Sha256};

use crate::Context;
use crate::forms::{Form, FormState, join};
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

#[cfg(feature = "database")]
#[derive(Debug)]
pub(crate) struct StructureConflict;

#[cfg(feature = "database")]
impl fmt::Display for StructureConflict {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("the relationship changed during this edit")
    }
}

#[cfg(feature = "database")]
impl std::error::Error for StructureConflict {}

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
    preserved: Mutex<HashSet<String>>,
    adopted: Mutex<HashSet<String>>,
    blocked_collections: OnceLock<HashSet<String>>,
    #[cfg(feature = "database")]
    changed: OnceLock<HashSet<String>>,
    checked: OnceLock<HashMap<String, (String, bool)>>,
}

impl EditSnapshot {
    pub(crate) fn open(proof: &Value, submitting: bool) -> Self {
        #[cfg(not(feature = "database"))]
        let _ = submitting;
        Self {
            #[cfg(feature = "database")]
            submitting,
            original: proof
                .as_str()
                .and_then(|proof| crypt::decrypt(proof).ok())
                .map(Arc::new),
            ..Self::default()
        }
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

    pub(crate) fn checked_mapping(&self, tree: &Tree, state: &FormState) -> laravel::Result<bool> {
        let checked = self.checked.get().expect("reconciled edit");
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
                    && self.subtree_changed(tree, state, index)?
                {
                    changed.insert(path.clone());
                }
            }
            self.changed.get_or_init(|| changed);
        }
        Ok(entries(tree, state)?.iter().all(|(path, entry)| {
            !entry.persisted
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
    ) -> laravel::Result<String> {
        let scope = scope(context).await?;
        let mut fields = HashMap::new();
        let mut collections = HashMap::new();
        for (path, entry) in entries(tree, state)? {
            if let Some(rows) = entry.rows {
                collections.insert(path.clone(), rows.into_iter().map(|(id, _)| id).collect());
            }
            fields.insert(path, entry.fingerprint);
        }
        crypt::encrypt(Baseline {
            scope,
            storage: lock(&self.storage).clone(),
            fields,
            collections,
        })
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
    ) -> laravel::Result<Option<Value>> {
        let Some(original) = &self.original else {
            return Ok(Some(conflict("reload")));
        };
        let current_scope = scope(context).await?;
        let storage = lock(&self.storage).clone();
        if original.scope != current_scope
            || original.storage.records[""].identity != storage.records[""].identity
        {
            return Ok(Some(conflict("reload")));
        }
        let saved = entries(current, fresh)?;
        let local = entries(tree, draft)?;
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

        // A later field can control whether an earlier one is submitted. Adopt all
        // remote-only changes before evaluating any of those conditions.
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
            if entry.rows.is_some()
                || (resolution.is_null()
                    && before == &now.fingerprint
                    && stored == original.storage.attributes.get(path))
            {
                continue;
            }
            if (resolution.is_null() && &entry.fingerprint == before)
                || entry.fingerprint == now.fingerprint
            {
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

#[derive(Clone, Serialize, Deserialize)]
struct Baseline {
    scope: EditScope,
    storage: Storage,
    fields: HashMap<String, Fingerprint>,
    collections: HashMap<String, Vec<String>>,
}

impl Baseline {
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

type Entries<'a> = HashMap<String, Entry<'a>>;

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
                .with("_record", "The record identifier is invalid.")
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
    let actor = laravel::container::resolve::<dyn Identify>()
        .await?
        .user_key(context.request())
        .await?;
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
