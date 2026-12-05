use std::sync::Arc;

use serde_json::{Map, Value};

/// The values of a form's fields, as the user last sent them. Unknown keys are left out, and a
/// disabled field keeps its initial value, since the user can't change it.
#[derive(Clone, Debug, Default)]
pub struct FormState(pub(super) Arc<Map<String, Value>>);

impl FormState {
    /// The value of the field `name`, or `null` when the form has no such value.
    #[must_use]
    pub fn get(&self, name: &str) -> &Value {
        self.0.get(name).unwrap_or(&Value::Null)
    }

    /// The text value of the field `name`, or `None` when it's empty or not text.
    #[must_use]
    pub fn get_str(&self, name: &str) -> Option<&str> {
        self.get(name).as_str().filter(|value| !value.is_empty())
    }
}
