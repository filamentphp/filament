use std::collections::HashSet;
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use serde_json::Value;

use super::rule_shortcut::{RuleShortcut, scalar_text, sibling_repeater_item_states};
use super::{AfterStateUpdated, CallbackFuture, FieldBase, SelectOption};
use crate::Context;
use crate::props::Prop;

/// A flag or per-option callback for [`Radio::disable_option_when`](super::Radio::disable_option_when).
#[derive(Clone)]
pub enum DisableOptionWhen {
    /// Whether to disable every option.
    Fixed(bool),
    /// A condition that receives the context, value and plain label of an option.
    Using(Arc<dyn Fn(Context, String, String) -> CallbackFuture<bool> + Send + Sync>),
}

impl fmt::Debug for DisableOptionWhen {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Fixed(disabled) => formatter.debug_tuple("Fixed").field(disabled).finish(),
            Self::Using(_) => formatter.write_str("Using(..)"),
        }
    }
}

impl From<bool> for DisableOptionWhen {
    fn from(disabled: bool) -> Self {
        Self::Fixed(disabled)
    }
}

impl<F, Fut> From<F> for DisableOptionWhen
where
    F: Fn(Context, String, String) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
{
    fn from(disable: F) -> Self {
        Self::Using(Arc::new(move |context, value, label| {
            Box::pin(disable(context, value, label))
        }))
    }
}

#[derive(Clone, Debug, Default)]
pub(super) struct OptionDisabling {
    conditions: Vec<DisableOptionWhen>,
    pub(super) siblings: bool,
    fix: Option<Box<(RuleShortcut, AfterStateUpdated)>>,
}

impl OptionDisabling {
    pub(super) fn disable_when(&mut self, condition: impl Into<DisableOptionWhen>) {
        self.conditions.clear();
        self.merge(condition.into());
    }

    pub(super) fn merge(&mut self, condition: DisableOptionWhen) {
        if !matches!(condition, DisableOptionWhen::Fixed(false)) {
            self.conditions.push(condition);
        }
    }

    pub(super) fn configured(&self) -> bool {
        self.siblings || !self.conditions.is_empty()
    }

    pub(super) fn is_local(&self) -> bool {
        self.conditions
            .iter()
            .all(|condition| matches!(condition, DisableOptionWhen::Fixed(_)))
    }

    pub(super) fn fix_indistinct_state(&mut self, field: &mut FieldBase, condition: Prop<bool>) {
        let name = field.name.clone();
        let distinct = RuleShortcut::distinct_when(condition.clone());
        let hook = AfterStateUpdated::new(move |context| {
            let condition = condition.clone();
            let name = name.clone();
            async move {
                if condition.resolve(&context).await? {
                    remove_from_sibling_items(&context, &name);
                }
                Ok(())
            }
        });

        if let Some(previous) = &self.fix {
            previous.0.replace(field, distinct.clone());
            if let Some(hooks) = &mut field.after_state_updated {
                hooks.replace(&previous.1, &hook);
            }
        } else {
            field.add_rule_shortcut(distinct.clone());
            let hooks = &mut field.after_state_updated;
            *hooks = AfterStateUpdated::add(hooks.take(), hook.clone());
        }
        self.fix = Some(Box::new((distinct, hook)));
    }

    pub(super) async fn apply(
        &self,
        context: &Context,
        name: &str,
        mut options: Vec<SelectOption>,
    ) -> laravel::Result<Vec<SelectOption>> {
        let mut sibling_values = HashSet::new();
        if self.siblings {
            let own = chosen_texts(&context.get(name));
            sibling_values.extend(
                sibling_repeater_item_states(context, name)
                    .iter()
                    .flat_map(|(_, sibling)| chosen_texts(sibling))
                    .filter(|value| !own.contains(value)),
            );
        }

        if self.conditions.is_empty() && sibling_values.is_empty() {
            return Ok(options);
        }

        for option in &mut options {
            let group = match &mut option.options {
                Some(group) => group.as_mut_slice(),
                None => std::slice::from_mut(option),
            };
            for option in group.iter_mut().filter(|option| !option.disabled) {
                if sibling_values.contains(&option.value) {
                    option.disabled = true;
                    continue;
                }
                for condition in &self.conditions {
                    option.disabled = match condition {
                        DisableOptionWhen::Fixed(disabled) => *disabled,
                        DisableOptionWhen::Using(disable) => {
                            disable(
                                context.with_state(context.state().snapshot()),
                                option.value.clone(),
                                option.label().to_owned(),
                            )
                            .await?
                        }
                    };
                    if option.disabled {
                        break;
                    }
                }
            }
        }

        Ok(options)
    }
}

fn chosen_texts(value: &Value) -> Vec<String> {
    match value {
        Value::Array(values) => values.iter().filter_map(scalar_text).collect::<Vec<_>>(),
        value => scalar_text(value).into_iter().collect(),
    }
    .into_iter()
    .filter(|text| !text.trim().is_empty())
    .collect()
}

fn remove_from_sibling_items(context: &Context, name: &str) {
    let chosen = chosen_texts(&context.get(name));

    if chosen.is_empty() {
        return;
    }

    let is_chosen = |value: &Value| scalar_text(value).is_some_and(|text| chosen.contains(&text));

    for (path, sibling) in sibling_repeater_item_states(context, name) {
        // A later change in the same batch takes precedence.
        if context
            .later_updates
            .as_ref()
            .is_some_and(|later| later.contains(&path))
        {
            continue;
        }
        let path = format!("/{path}");

        match sibling {
            Value::Array(values) => {
                let remaining: Vec<Value> = values
                    .iter()
                    .filter(|value| !is_chosen(value))
                    .cloned()
                    .collect();

                if remaining.len() != values.len() {
                    context.set(&path, remaining);
                }
            }
            sibling if is_chosen(&sibling) => context.set(&path, Value::Null),
            _ => {}
        }
    }
}
