use serde_json::Value;

use crate::Context;
use crate::forms::{BoxFuture, Field, FieldBase, ResolvedField};
use crate::props::Props;

#[derive(Debug)]
pub(super) struct RuleBuilder {
    field: FieldBase,
    constraints: Vec<Value>,
    limits: (u64, u64),
}

impl RuleBuilder {
    pub(super) fn new(
        name: &str,
        label: String,
        constraints: Vec<Value>,
        limits: (u64, u64),
    ) -> Self {
        let mut field = FieldBase::new("rule-builder", name);
        field.set_label(label.into());
        Self {
            field,
            constraints,
            limits,
        }
    }
}

impl Field for RuleBuilder {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            Ok(Props::new()
                .insert("constraints", &self.constraints)
                .insert("maxRules", self.limits.0)
                .insert("maxNestingDepth", self.limits.1))
        })
    }
}
