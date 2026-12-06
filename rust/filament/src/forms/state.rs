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
/// Each callback gets its own copy, so its changes don't reach other callbacks. Filament sends the
/// browser the values that a method, such as `after_state_updated()`, changed in its copy before
/// it returned. Clones of a `FormState`, and of the `Context` that holds it, share its values, so
/// a callback can move a clone into an `async` block.
#[derive(Clone, Debug, Default)]
pub struct FormState(Arc<Mutex<Map<String, Value>>>);

impl FormState {
    pub(crate) fn new(values: Map<String, Value>) -> Self {
        Self(Arc::new(Mutex::new(values)))
    }

    fn values(&self) -> MutexGuard<'_, Map<String, Value>> {
        // A panic while setting a value leaves the map whole, so its values are still usable.
        self.0.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// The value at the state path `path`, such as `"city"` or `"address.city"`, or `null` when
    /// the form has no such value.
    #[must_use]
    pub fn get(&self, path: &str) -> Value {
        get_path(&self.values(), path).cloned().unwrap_or(Value::Null)
    }

    /// The text value at the state path `path`, or `None` when it's empty or not text.
    #[must_use]
    pub fn get_str(&self, path: &str) -> Option<String> {
        match get_path(&self.values(), path) {
            Some(Value::String(text)) if !text.is_empty() => Some(text.clone()),
            _ => None,
        }
    }

    /// Sets the value at the state path `path`, such as `state.set("city", Value::Null)` to clear
    /// it. Later reads see it.
    pub fn set(&self, path: impl AsRef<str>, value: impl Into<Value>) {
        set_path(&mut self.values(), path.as_ref(), value.into());
    }

    /// A copy of every value.
    pub(crate) fn snapshot(&self) -> Map<String, Value> {
        self.values().clone()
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
/// an object with one.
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
            *entry = Value::Object(Map::new());
        }

        current = entry.as_object_mut().expect("an object was just put here");
    }

    current.insert(last.to_owned(), value);
}

/// `parent` and `child` joined with a `.`, or `child` alone without a parent.
pub(crate) fn join(parent: &str, child: &str) -> String {
    if parent.is_empty() {
        child.to_owned()
    } else {
        format!("{parent}.{child}")
    }
}
