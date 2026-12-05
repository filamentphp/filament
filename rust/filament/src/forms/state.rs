use std::sync::{Arc, Mutex, MutexGuard, PoisonError};

use serde_json::{Map, Value};

/// The values of a form's fields, as the user last sent them, which a callback reads and changes
/// through [`Context::state`](crate::Context::state). Unknown keys are left out, and a disabled
/// field keeps its initial value, since the user can't change it.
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

    /// The value of the field `name`, or `null` when the form has no such value.
    #[must_use]
    pub fn get(&self, name: &str) -> Value {
        self.values().get(name).cloned().unwrap_or(Value::Null)
    }

    /// The text value of the field `name`, or `None` when it's empty or not text.
    #[must_use]
    pub fn get_str(&self, name: &str) -> Option<String> {
        match self.values().get(name) {
            Some(Value::String(text)) if !text.is_empty() => Some(text.clone()),
            _ => None,
        }
    }

    /// Sets the value of the field `name`, such as `state.set("city", Value::Null)` to clear it.
    /// Later reads see it.
    pub fn set(&self, name: impl Into<String>, value: impl Into<Value>) {
        self.values().insert(name.into(), value.into());
    }

    /// A copy of every value.
    pub(crate) fn snapshot(&self) -> Map<String, Value> {
        self.values().clone()
    }
}
