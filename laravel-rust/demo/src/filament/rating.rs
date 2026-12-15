//! A custom field: a star rating. Its React component is `resources/js/filament/rating.tsx`,
//! which `resources/js/app.tsx` registers under the type `rating`.

use filament::Context;
use filament::forms::{BoxFuture, Field, FieldBase, FieldName, ResolvedField};
use filament::props::{Prop, Props};
use serde_json::Value;

/// A field that holds a number of stars, from 1 to [`Rating::stars`].
#[derive(Clone, Debug)]
pub struct Rating {
    field: FieldBase,
    stars: Prop<u64>,
}

filament::field_builders!(Rating);

impl Rating {
    /// Creates a rating for the form value `name`, out of 5 stars.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("rating", name),
            stars: Prop::fixed(5),
        }
    }

    /// Sets how many stars the user chooses from: a number, a closure that works it out from the
    /// [`Context`] each time the form renders and validates, or an [`Expression`](filament::expression::Expression)
    /// that the browser follows as the user changes the form.
    #[must_use]
    pub fn stars(mut self, stars: impl Into<Prop<u64>>) -> Self {
        self.stars = stars.into();
        self
    }
}

impl Field for Rating {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(Props::new().prop("stars", &self.stars, context))
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            if value.is_null() {
                return Ok(field.required_error(value));
            }

            let stars = self.stars.resolve(context).await?;

            Ok(match value.as_u64() {
                Some(number) if (1..=stars).contains(&number) => None,
                _ => Some(format!(
                    "The {} field must be between 1 and {stars} stars.",
                    field.validation_label()
                )),
            })
        })
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        match self.stars.value() {
            Some(0) => Err(vec!["it has stars(0), which shows no stars".to_owned()]),
            _ => Ok(()),
        }
    }
}
