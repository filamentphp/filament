use std::collections::BTreeMap;
use std::ptr;
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex, MutexGuard, PoisonError};

use serde_json::{Map, Value};

/// The values of a form's fields, as the user last sent them, which a callback reads and changes
/// through [`Context::state`](crate::Context::state). Unknown keys are left out, and a disabled
/// field keeps its initial value, since the user can't change it.
///
/// Values are nested by state path: a field's state path is its name, after the state paths of
/// the components around it, such as `address.city` for a `city` field in a section with
/// `state_path("address")`. Reads and writes take that path, and a `.` in it nests.
///
/// Each callback gets its own copy, so its changes don't reach other callbacks. Copies share the
/// values until one of them changes. Filament sends the
/// browser the values that a method, such as `after_state_updated()`, changed in its copy before
/// it returned. Clones of a `FormState`, and of the `Context` that holds it, share its values, so
/// a callback can move a clone into an `async` block.
#[derive(Clone, Debug, Default)]
pub struct FormState(Arc<Shared>);

impl FormState {
    pub(crate) fn new(values: impl Into<Arc<Map<String, Value>>>) -> Self {
        Self::with_provisional_arrays(values, false)
    }

    pub(crate) fn with_provisional_arrays(
        values: impl Into<Arc<Map<String, Value>>>,
        provisional_arrays: bool,
    ) -> Self {
        Self::from_values(values.into(), provisional_arrays, None)
    }

    pub(crate) fn from_fill(
        values: Map<String, Value>,
        dynamic_paths: BTreeMap<String, bool>,
    ) -> Self {
        Self::from_values(
            Arc::new(values),
            false,
            (!dynamic_paths.is_empty()).then(|| Arc::new(dynamic_paths)),
        )
    }

    fn from_values(
        map: Arc<Map<String, Value>>,
        provisional_arrays: bool,
        dynamic_paths: Option<Arc<BTreeMap<String, bool>>>,
    ) -> Self {
        Self(Arc::new(Shared {
            values: Mutex::new(Values { map, writes: None }),
            provisional_arrays,
            dynamic_paths,
            changes: AtomicU64::new(0),
        }))
    }

    pub(crate) fn dynamic_paths(&self) -> Option<Arc<BTreeMap<String, bool>>> {
        self.0.dynamic_paths.clone()
    }

    pub(crate) fn has_provisional_array(&self, path: &str) -> bool {
        self.0.provisional_arrays && get_path(&self.values().map, path).is_some_and(Value::is_array)
    }

    fn values(&self) -> MutexGuard<'_, Values> {
        // A panic while setting a value leaves the map whole, so its values are still usable.
        self.0.values.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// Which values these are, and how many times they changed: equal versions hold the same
    /// values, so a comparison with them can be remembered.
    pub(crate) fn version(&self) -> (usize, u64) {
        (
            Arc::as_ptr(&self.0) as usize,
            self.0.changes.load(Ordering::SeqCst),
        )
    }

    /// The value at the state path `path`, such as `"city"` or `"address.city"`, or `null` when
    /// the form has no such value.
    #[must_use]
    pub fn get(&self, path: &str) -> Value {
        get_path(&self.values().map, path)
            .cloned()
            .unwrap_or(Value::Null)
    }

    /// The text value at the state path `path`, or `None` when it's empty or not text.
    #[must_use]
    pub fn get_string(&self, path: &str) -> Option<String> {
        match get_path(&self.values().map, path) {
            Some(Value::String(text)) if !text.is_empty() => Some(text.clone()),
            _ => None,
        }
    }

    /// Sets the value at the state path `path`, such as `state.set("city", Value::Null)` to clear
    /// it. Later reads see it.
    pub fn set(&self, path: impl AsRef<str>, value: impl Into<Value>) {
        let path = path.as_ref();
        let mut values = self.values();
        let Values { map, writes } = &mut *values;
        if let Some(writes) = writes {
            // Replacing a row, then setting a nested leaf, creates containers
            // that the row replacement itself never supplied.
            for (index, _) in path.match_indices('.') {
                let parent = &path[..index];
                if get_path(map, parent).is_none() {
                    writes.push(StateWrite::Implicit(parent.to_owned()));
                }
            }
            writes.push(StateWrite::Explicit(path.to_owned()));
        }
        set_path(Arc::make_mut(map), path, value.into());
        self.0.changes.fetch_add(1, Ordering::SeqCst);
    }

    /// Only the hooks' shared state needs to distinguish writing a whole list from
    /// creating the same object implicitly by writing one of its children.
    pub(crate) fn track_writes(&self) {
        self.values().writes = Some(Vec::new());
    }

    /// Settle a draft for validation without consuming the writing method's history.
    pub(crate) fn draft(&self) -> Self {
        let values = self.values();
        let draft = Self::new(Arc::clone(&values.map));
        draft.values().writes.clone_from(&values.writes);
        draft
    }

    pub(crate) fn finish_writes(&self) -> (Self, Vec<StateWrite>) {
        let mut values = self.values();
        (
            Self::new(Arc::clone(&values.map)),
            values.writes.take().unwrap_or_default(),
        )
    }

    pub(crate) fn checkpoint(&self) -> (Arc<Map<String, Value>>, usize) {
        let values = self.values();
        (
            Arc::clone(&values.map),
            values.writes.as_ref().map_or(0, Vec::len),
        )
    }

    pub(crate) fn restore(&self, map: Arc<Map<String, Value>>, write_count: usize) {
        let mut values = self.values();
        values.map = map;
        if let Some(writes) = &mut values.writes {
            writes.truncate(write_count);
        }
        self.0.changes.fetch_add(1, Ordering::SeqCst);
    }

    /// Every value, which a [`FormState::new`] made from it shares until either changes.
    pub(crate) fn snapshot(&self) -> Arc<Map<String, Value>> {
        Arc::clone(&self.values().map)
    }

    /// Whether the values are `values`, in the same order: a repeater's items are in the order
    /// of their keys, which `Map`'s own comparison ignores. Values shared with a snapshot are the
    /// same without comparing them.
    pub(crate) fn holds(&self, values: &Map<String, Value>) -> bool {
        let held = &self.values().map;

        ptr::eq(Arc::as_ptr(held), values) || ordered_eq(held, values)
    }
}

/// The values, and how many times they changed, which [`FormState::version`] reports.
#[derive(Debug, Default)]
struct Shared {
    values: Mutex<Values>,
    provisional_arrays: bool,
    dynamic_paths: Option<Arc<BTreeMap<String, bool>>>,
    changes: AtomicU64,
}

#[derive(Debug, Default)]
struct Values {
    map: Arc<Map<String, Value>>,
    writes: Option<Vec<StateWrite>>,
}

#[derive(Clone, Debug)]
pub(crate) enum StateWrite {
    Explicit(String),
    Implicit(String),
}

/// Whether `left` and `right` hold the same values with their keys in the same order.
fn ordered_eq(left: &Map<String, Value>, right: &Map<String, Value>) -> bool {
    left.len() == right.len()
        && left
            .iter()
            .zip(right)
            .all(|((left_key, left), (right_key, right))| {
                left_key == right_key && ordered_value_eq(left, right)
            })
}

fn ordered_value_eq(left: &Value, right: &Value) -> bool {
    match (left, right) {
        (Value::Object(left), Value::Object(right)) => ordered_eq(left, right),
        (Value::Array(left), Value::Array(right)) => {
            left.len() == right.len()
                && left
                    .iter()
                    .zip(right)
                    .all(|(left, right)| ordered_value_eq(left, right))
        }
        _ => left == right,
    }
}

/// The value at the state path `path` in `values`, following each `.` into an object.
pub(crate) fn get_path<'a>(values: &'a Map<String, Value>, path: &str) -> Option<&'a Value> {
    let mut segments = path.split('.');
    let mut value = values.get(segments.next()?)?;

    for segment in segments {
        value = value.as_object()?.get(segment)?;
    }

    Some(value)
}

/// Sets the value at the state path `path` in `values`, replacing anything on the way that isn't
/// an object with one. A list of texts on the way, such as a repeater's item keys as the browser
/// sends them, becomes an object with an empty object at each, in order, so the items' values
/// nest under their keys.
pub(crate) fn set_path(values: &mut Map<String, Value>, path: &str, value: Value) {
    let (parents, last) = path
        .rsplit_once('.')
        .map_or((None, path), |(parents, last)| (Some(parents), last));
    let mut current = values;

    for segment in parents.into_iter().flat_map(|parents| parents.split('.')) {
        let entry = current
            .entry(segment.to_owned())
            .or_insert_with(|| Value::Object(Map::new()));

        if !entry.is_object() {
            *entry = skeleton(item_keys(entry));
        }

        current = entry.as_object_mut().expect("an object was just put here");
    }

    current.insert(last.to_owned(), value);
}

/// The item keys in `value`: a repeater's, which is an object keyed by them in order, or a list
/// of them as the browser sends it. Anything else has none.
pub(crate) fn item_keys(value: &Value) -> impl Iterator<Item = String> + '_ {
    let (object, list) = match value {
        Value::Object(items) => (Some(items.keys().cloned()), None),
        Value::Array(items) => (
            None,
            Some(
                items
                    .iter()
                    .filter_map(|key| key.as_str().map(str::to_owned)),
            ),
        ),
        _ => (None, None),
    };

    object
        .into_iter()
        .flatten()
        .chain(list.into_iter().flatten())
}

/// The value of a field with items, with an empty item at each of `keys`, in order, which the
/// items' fields fill.
pub(crate) fn skeleton(keys: impl Iterator<Item = String>) -> Value {
    Value::Object(keys.map(|key| (key, Value::Object(Map::new()))).collect())
}

/// The state path or key `path` as written relative to a container whose levels are `levels`, such
/// as `["members", "k3f9"]` for a repeater item: a leading `/` starts from `root` instead, and each
/// leading `../` leaves one level. A level is one name, state path, key or item key, even when it
/// holds a `.`.
pub(crate) fn relative(levels: &[String], root: &[String], path: &str) -> String {
    if let Some(absolute) = path.strip_prefix('/') {
        return join(&root.join("."), absolute);
    }

    let mut depth = levels.len();
    let mut path = path;

    while let Some(rest) = path.strip_prefix("../") {
        depth = depth.saturating_sub(1);
        path = rest;
    }

    join(&levels[..depth].join("."), path)
}

/// `parent` and `child` joined with a `.`, or `child` alone without a parent.
pub(crate) fn join(parent: &str, child: &str) -> String {
    if parent.is_empty() {
        child.to_owned()
    } else {
        format!("{parent}.{child}")
    }
}
