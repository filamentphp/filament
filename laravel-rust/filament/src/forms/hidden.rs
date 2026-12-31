use super::{BoxFuture, Field, FieldBase, FieldName, ResolvedField};
use crate::props::Props;
use crate::{Attributes, Context};

/// A value submitted without a visible control. The user can still change it.
#[derive(Clone, Debug)]
pub struct Hidden {
    field: FieldBase,
}

crate::field_builders!(Hidden);

impl Hidden {
    /// Creates a hidden input for the form value `name`.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("hidden", name),
        }
    }

    /// Creates a hidden input for the form value that `case` describes, with the attribute's label
    /// and rules. Settings you call afterwards replace the attribute's, and `rules()` adds to its
    /// rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        super::from_attribute(case, Self::new)
    }

    /// Creates a hidden input for a value stored on the link to the owner of a related record action,
    /// as [`from_pivot_attribute`](super::from_pivot_attribute) describes. Its state path is
    /// `pivot.` and the attribute's name.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        super::from_pivot_attribute(case, Self::new)
    }
}

impl Field for Hidden {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn can_preserve_value<'a>(&'a self, _: &'a Context) -> BoxFuture<'a, bool> {
        Box::pin(async { Ok(false) })
    }

    fn supports_local_items(&self) -> bool {
        true
    }

    fn has_fixed_default(&self) -> bool {
        self.field
            .default
            .as_ref()
            .is_none_or(|default| default.value().is_some())
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }
}
