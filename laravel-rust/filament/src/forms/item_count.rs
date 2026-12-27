use super::ResolvedField;
use crate::Context;
use crate::props::{Prop, Props};

/// How many items a valid value holds, unlike `max_items_for_processing()`, which bounds a request. Its limits
/// may follow the state, so they never raise that bound. Without a setter, or when a closure
/// returns `None` or the limit is `0`, there's no limit.
#[derive(Clone, Debug)]
pub(super) struct ItemCount {
    pub(super) min: Prop<Option<u32>>,
    pub(super) max: Prop<Option<u32>>,
}

impl Default for ItemCount {
    fn default() -> Self {
        Self {
            min: Prop::fixed(None),
            max: Prop::fixed(None),
        }
    }
}

impl ItemCount {
    /// Adds `minItems` and `maxItems`, each `null` without a limit.
    pub(super) async fn props(&self, props: Props, context: &Context) -> laravel::Result<Props> {
        let positive = |limit: Option<u32>| limit.filter(|limit| *limit > 0);

        props
            .prop_map("minItems", &self.min, context, positive)
            .await?
            .prop_map("maxItems", &self.max, context, positive)
            .await
    }

    /// Reports fixed limits that no count satisfies.
    pub(super) fn problems(&self) -> Vec<String> {
        let (min, max) = (self.min.value().copied(), self.max.value().copied());
        let mut problems = Vec::new();

        if max == Some(Some(0)) {
            problems.push("its max_items() is 0; leave it unset for no maximum".to_owned());
        }

        if let (Some(Some(min)), Some(Some(max))) = (min, max)
            && max > 0
            && min > max
        {
            problems.push("its min_items() is greater than its max_items()".to_owned());
        }

        problems
    }

    /// The `min` or `max` message when `count` is outside the limits for the form's
    /// state in `context`.
    pub(super) async fn error(
        &self,
        context: &Context,
        field: &ResolvedField,
        count: usize,
    ) -> laravel::Result<Option<String>> {
        if let Some(min) = self.min.resolve(context).await?.filter(|min| *min > 0)
            && count < min as usize
        {
            return Ok(Some(
                field
                    .validation_message(
                        "min",
                        "The :attribute field must have at least :min items.",
                    )
                    .replace(":min", &min.to_string()),
            ));
        }

        if let Some(max) = self.max.resolve(context).await?.filter(|max| *max > 0)
            && count > max as usize
        {
            return Ok(Some(
                field
                    .validation_message(
                        "max",
                        "The :attribute field must not have more than :max items.",
                    )
                    .replace(":max", &max.to_string()),
            ));
        }

        Ok(None)
    }
}
