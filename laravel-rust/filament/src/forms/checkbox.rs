use serde_json::Value;

use super::{BoxFuture, Field, FieldBase, FieldName, ResolvedField};
use crate::Context;
use crate::props::{Prop, Props};

/// A field that holds a boolean.
#[derive(Clone, Debug)]
pub struct Checkbox {
    field: FieldBase,
    default: Prop<bool>,
}

field_builders!(Checkbox, own_default);

impl Checkbox {
    /// Creates an unchecked checkbox for the form value `name`.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("checkbox", name),
            default: false.into(),
        }
    }

    /// Sets whether the checkbox starts checked when the form supplies no value.
    #[must_use]
    pub fn default(mut self, checked: impl Into<Prop<bool>>) -> Self {
        self.default = checked.into();
        self
    }
}

impl Field for Checkbox {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn supports_local_items(&self) -> bool {
        true
    }

    fn has_fixed_default(&self) -> bool {
        self.default.value().is_some()
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(self.default.resolve(context).await?.into()) })
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }

    fn validate_state<'a>(
        &'a self,
        _: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            Ok(match value {
                Value::Null => field.required_error(value),
                Value::Bool(_) => None,
                _ => {
                    Some(field.validation_message(
                        "boolean",
                        "The :attribute field must be true or false.",
                    ))
                }
            })
        })
    }
}
