use std::collections::HashSet;

use serde_json::Value;

use super::SelectOption;
use crate::expression::Node;
use crate::props::{Prop, Props};
use crate::schemas::Responsive;
use crate::{Context, GridDirection};

/// Adds the settings that a radio group, a checkbox list and toggle buttons share to `$field`:
/// descriptions, option columns and grid direction, and disabled options. `$field` keeps them in
/// its `descriptions`, `columns`, `grid_direction` and `disabling`, lists the options that carry
/// descriptions in `described_options()` and the options it shows in `loaded_options()`. With
/// `without_descriptions`, it adds all but the descriptions, so `$field` needs neither
/// `descriptions` nor `described_options()`.
macro_rules! option_builders {
    ($field:ty) => {
        impl $field {
            /// Sets text or [`HtmlString`](crate::HtmlString) descriptions by option value.
            #[must_use]
            pub fn descriptions(
                mut self,
                descriptions: impl Into<
                    $crate::props::Prop<
                        ::std::collections::BTreeMap<String, $crate::forms::SelectOptionLabel>,
                    >,
                >,
            ) -> Self {
                self.descriptions = descriptions.into();
                self
            }

            /// The supporting text for an option value, if configured.
            ///
            /// # Errors
            ///
            /// Returns an error if the descriptions cannot be resolved.
            pub async fn description(
                &self,
                value: &str,
                context: &$crate::Context,
            ) -> laravel::Result<Option<$crate::forms::SelectOptionLabel>> {
                let mut descriptions = self.descriptions.resolve(context).await?;
                if !descriptions.is_empty() {
                    return Ok(descriptions.remove(value));
                }
                Ok(self
                    .described_options(context)
                    .await?
                    .into_iter()
                    .find(|option| option.value == value)
                    .and_then(|mut option| {
                        option.resolve_variant();
                        option.description
                    }))
            }

            /// Whether an option value has supporting text.
            ///
            /// # Errors
            ///
            /// Returns an error if the descriptions cannot be resolved.
            pub async fn has_description(
                &self,
                value: &str,
                context: &$crate::Context,
            ) -> laravel::Result<bool> {
                Ok(self.description(value, context).await?.is_some())
            }
        }
        option_builders!($field, without_descriptions);
    };
    ($field:ty, without_descriptions) => {
        impl $field {
            /// Sets how many columns of options to show, as in [`Schema::columns`](crate::Schema::columns).
            ///
            /// # Panics
            ///
            /// Panics for a zero count or an empty array.
            #[must_use]
            pub fn columns(
                mut self,
                columns: impl Into<$crate::schemas::Responsive<usize>>,
            ) -> Self {
                self.columns.merge_columns(columns.into());
                self
            }

            /// Sets how to fill the grid, down each column by default.
            #[must_use]
            pub fn grid_direction(
                mut self,
                direction: impl Into<$crate::props::Prop<$crate::GridDirection>>,
            ) -> Self {
                self.grid_direction = Some(direction.into());
                self
            }

            /// Restores the default column order.
            #[must_use]
            pub fn without_grid_direction(mut self) -> Self {
                self.grid_direction = None;
                self
            }

            /// Disables options based on the field context, exact option value and plain text label.
            /// Pass `true` to disable all options or `false` to remove previous conditions.
            #[must_use]
            pub fn disable_option_when(
                mut self,
                disable: impl Into<$crate::forms::DisableOptionWhen>,
            ) -> Self {
                self.disabling.disable_when(disable);
                self
            }

            /// Adds another condition instead of replacing earlier [`disable_option_when()`](Self::disable_option_when) calls.
            #[must_use]
            pub fn merge_disable_option_when(
                mut self,
                disable: impl Into<$crate::forms::DisableOptionWhen>,
            ) -> Self {
                self.disabling.merge(disable.into());
                self
            }

            /// Makes the field live and distinct, disabling choices taken in other repeater items.
            #[must_use]
            pub fn disable_options_when_selected_in_sibling_repeater_items(mut self) -> Self {
                self.disabling.siblings = true;
                self.distinct().live(true)
            }

            /// Makes the field live and distinct while `condition` holds, clearing the same choice
            /// in other repeater items when the user selects it here.
            #[must_use]
            pub fn fix_indistinct_state(
                mut self,
                condition: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                let condition = condition.into();
                self.disabling
                    .fix_indistinct_state(&mut self.field, condition.clone());
                self.live(condition)
            }

            /// The first enabled label for each value in the current field context.
            ///
            /// # Errors
            ///
            /// Returns a callback's error or an error for grouped options.
            pub async fn enabled_options(
                &self,
                context: &$crate::Context,
            ) -> laravel::Result<
                ::std::collections::BTreeMap<String, $crate::forms::SelectOptionLabel>,
            > {
                let mut enabled = ::std::collections::BTreeMap::new();
                for option in self.loaded_options(context).await? {
                    if !option.disabled {
                        enabled.entry(option.value).or_insert(option.label);
                    }
                }
                Ok(enabled)
            }
        }
    };
}

pub(super) use option_builders;

/// Adds `columns` unless they're the default, and `gridDirection` once it's set.
pub(super) async fn grid_props(
    mut props: Props,
    columns: &Responsive<usize>,
    direction: Option<&Prop<GridDirection>>,
    context: &Context,
) -> laravel::Result<Props> {
    if !columns.is_default() {
        props = props.insert("columns", columns);
    }
    if let Some(direction) = direction {
        props = props.prop("gridDirection", direction, context).await?;
    }
    Ok(props)
}

/// A list of chosen values as the browser holds it: `null` and empty text become an empty list
/// and a single value a list of it, each item goes through `text` and each repeated text stays
/// once. Other items are left for validation to reject.
pub(super) fn browser_list(value: Value, text: impl Fn(Value) -> Value) -> Value {
    let items = match value {
        Value::Null => Vec::new(),
        Value::String(text) if text.is_empty() => Vec::new(),
        Value::Array(items) => items,
        value => vec![value],
    };
    let mut seen = HashSet::new();
    Value::Array(
        items
            .into_iter()
            .map(text)
            .filter(|item| match item {
                Value::String(text) => seen.insert(text.clone()),
                _ => true,
            })
            .collect(),
    )
}

/// The texts of `values`, or `None` when one isn't text, one repeats, or there are more than
/// `enabled` options to choose, since they can't all be distinct choices.
pub(super) fn distinct_choices(values: &[Value], enabled: usize) -> Option<HashSet<&str>> {
    if values.len() > enabled {
        return None;
    }
    let mut seen = HashSet::new();
    for item in values {
        if !item.as_str().is_some_and(|text| seen.insert(text)) {
            return None;
        }
    }
    Some(seen)
}

/// Whether an option of a radio group or checkbox list is a group or has no value.
pub(super) fn invalid_option(option: &SelectOption) -> bool {
    option.options.is_some() || option.value.is_empty()
}

// The browser can follow a different branch without asking the server for new options.
pub(super) fn has_invalid_option(node: &Node) -> bool {
    match node {
        Node::Value(Value::Array(options)) => options
            .iter()
            .any(|option| option.get("options").is_some() || option["value"] == ""),
        Node::If(_, then, otherwise) => has_invalid_option(then) || has_invalid_option(otherwise),
        Node::Switch {
            cases, otherwise, ..
        } => {
            cases.iter().any(|(_, then)| has_invalid_option(then)) || has_invalid_option(otherwise)
        }
        _ => false,
    }
}
