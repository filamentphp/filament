use filament::Context;
use filament::forms::{BoxFuture, Field, FieldBase, FieldName, ResolvedField};
use filament::props::{Prop, Props};
use serde_json::Value;

/// An amount of money as decimal text, such as `12.50`, shown with its currency.
#[derive(Clone, Debug)]
pub struct AmountInput {
    field: FieldBase,
    currency: Prop<String>,
}

filament::field_builders!(AmountInput);

impl AmountInput {
    /// Creates an amount input for the form value `name`, in US dollars.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("acme-amount-input", name),
            currency: Prop::fixed("USD".to_owned()),
        }
    }

    /// Sets the currency shown before the amount, such as `GBP`.
    #[must_use]
    pub fn currency(mut self, currency: impl Into<Prop<String>>) -> Self {
        self.currency = currency.into();
        self
    }
}

impl Field for AmountInput {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(Props::new().prop("currency", &self.currency, context))
    }

    fn validate_state<'a>(
        &'a self,
        _: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            if value.is_null() || value == "" {
                return Ok(field.required_error(value));
            }

            Ok((!value.as_str().is_some_and(is_amount)).then(|| {
                field.validation_message("regex", "The :attribute field format is invalid.")
            }))
        })
    }
}

/// Whether `text` is up to nine digits, optionally followed by a point and one or two digits.
fn is_amount(text: &str) -> bool {
    let (units, cents) = match text.split_once('.') {
        Some((units, cents)) => (units, Some(cents)),
        None => (text, None),
    };

    digits(units, 9) && cents.is_none_or(|cents| digits(cents, 2))
}

fn digits(text: &str, max: usize) -> bool {
    (1..=max).contains(&text.len()) && text.bytes().all(|byte| byte.is_ascii_digit())
}
