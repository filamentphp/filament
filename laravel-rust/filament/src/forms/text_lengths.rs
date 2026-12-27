use serde_json::{Value, json};

use super::ResolvedField;
use crate::Context;
use crate::props::Prop;

/// The `length()`, `min_length()` and `max_length()` settings that text fields share.
#[derive(Clone, Debug)]
pub(super) struct TextLengths {
    length: Prop<usize>,
    pub(super) max: Prop<usize>,
    pub(super) min: Prop<usize>,
}

impl TextLengths {
    pub(super) fn exact(length: Prop<usize>) -> Self {
        Self {
            max: length.clone(),
            min: length.clone(),
            length,
        }
    }

    pub(super) fn json_schema(&self, required: bool) -> Value {
        let fixed = |length: &Prop<usize>| length.value().copied().and_then(positive);
        let length = fixed(&self.length);
        let mut schema = json!({"type": "string"});
        // Empty optional text is submitted as `null`.
        if required {
            schema["minLength"] = length.or(fixed(&self.min)).unwrap_or(1).into();
        }
        if let Some(max) = length.or(fixed(&self.max)) {
            schema["maxLength"] = max.into();
        }
        schema
    }

    /// A number with a sign or decimals counts as `None` digits, which no limit accepts.
    pub(super) async fn error(
        &self,
        context: &Context,
        field: &ResolvedField,
        count: Option<usize>,
        number: bool,
    ) -> laravel::Result<Option<String>> {
        if let Some(length) = positive(self.length.resolve(context).await?) {
            return Ok((count != Some(length)).then(|| {
                if number {
                    field
                        .validation_message(
                            "digits",
                            "The :attribute field must be :digits digits.",
                        )
                        .replace(":digits", &length.to_string())
                } else {
                    field
                        .validation_message(
                            "size",
                            "The :attribute field must be :size characters.",
                        )
                        .replace(":size", &length.to_string())
                }
            }));
        }

        if let Some(max) = positive(self.max.resolve(context).await?)
            && count.is_none_or(|count| count > max)
        {
            let (key, default) = if number {
                (
                    "max_digits",
                    "The :attribute field must not have more than :max digits.",
                )
            } else {
                (
                    "max",
                    "The :attribute field must not be greater than :max characters.",
                )
            };

            return Ok(Some(
                field
                    .validation_message(key, default)
                    .replace(":max", &max.to_string()),
            ));
        }

        if let Some(min) = positive(self.min.resolve(context).await?)
            && count.is_none_or(|count| count < min)
        {
            let (key, default) = if number {
                (
                    "min_digits",
                    "The :attribute field must have at least :min digits.",
                )
            } else {
                (
                    "min",
                    "The :attribute field must be at least :min characters.",
                )
            };

            return Ok(Some(
                field
                    .validation_message(key, default)
                    .replace(":min", &min.to_string()),
            ));
        }

        Ok(None)
    }
}

impl Default for TextLengths {
    fn default() -> Self {
        Self::exact(Prop::fixed(0))
    }
}

/// `length`, or `None` for `0`, which means no limit.
pub(super) fn positive(length: usize) -> Option<usize> {
    (length > 0).then_some(length)
}
