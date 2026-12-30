use std::collections::BTreeMap;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::model::Model;
use laravel::rate_limit::Limit;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::Value;

use super::handle::UiHandler;
use super::{Action, ActionGroupItem, ActionHandle, Pending};
use crate::props::Prop;
use crate::schemas::{
    Component, ComponentSchema, Method, ModalConfiguration, Trigger, TriggerConfiguration,
};
use crate::tables::Table;
use crate::{Color, Context};

/// A table action that runs on the server-side selection.
#[derive(Clone, Debug)]
pub struct BulkAction {
    action: Action,
    method: Method,
    deselect: Prop<bool>,
}

impl BulkAction {
    /// Runs once with the selected models still in scope and the validated form input.
    #[must_use]
    pub fn inline<M, I, Fut>(
        name: impl Into<String>,
        handler: impl Fn(Context, Vec<M>, I) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        M: Model,
        I: DeserializeOwned + Send + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        let name = name.into();
        let handler = Arc::new(handler);
        Self {
            action: Action::new(name.clone()),
            method: Method::write(move |context: Context, input: I| {
                let name = name.clone();
                let handler = Arc::clone(&handler);
                async move {
                    let request = context.table.as_ref().or_abort(404)?;
                    let (models, results) =
                        request.table.selection().or_abort(404)?(request, &name).await?;
                    let models = models.downcast::<Vec<M>>().map_err(|_| {
                        laravel::Error::msg("bulk callback must accept the table model")
                    })?;
                    if !models.is_empty() {
                        Pending::bulk(handler(context, *models, input)).await?;
                    }
                    Ok(results)
                }
            }),
            deselect: true.into(),
        }
    }

    /// Creates a separate toolbar action that runs the registered handler for each key.
    #[must_use]
    pub fn new<F, A, M, Args, I, R>(handle: &ActionHandle<F, ((A, M), Args, R)>) -> Self
    where
        A: Authenticatable,
        M: Model + Serialize,
        Args: 'static,
        I: Clone + DeserializeOwned + Send + Sync + 'static,
        R: 'static,
        F: for<'a> UiHandler<'a, A, (M,), Args, I, R> + Send + Sync + 'static,
    {
        let definition = Arc::clone(&handle.action);
        let handler = Arc::clone(&handle.handler);
        // The registered action's settings and hooks may require a single record.
        let mut action = Action::new(definition.name());
        action.registration = Some(Arc::downgrade(&definition));
        Self {
            action,
            method: Method::write(move |context: Context, input: I| {
                let handle = ActionHandle::<F, ((A, M), Args, R)>::from_parts(
                    Arc::clone(&definition),
                    Arc::clone(&handler),
                );
                async move {
                    let (resource, access, selection) =
                        Table::<A>::resolve_selection::<M>(&context).await?;
                    handle.bulk(resource, &access, &selection, input).await
                }
            }),
            deselect: true.into(),
        }
    }

    /// Clears the selection after a completed run, including a partial completion, by default.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn deselect_records_after_completion(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "deselection does not support form expressions"
        );
        self.deselect = condition;
        self
    }

    /// Addresses this placement by a different key. It still runs the registered handler.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.action = self.action.key(key);
        self
    }

    /// Hides the action and prevents dispatch unless authorized on the server.
    #[must_use]
    pub fn authorize(mut self, authorized: impl Into<Prop<bool>>) -> Self {
        self.action = self.action.authorize(authorized);
        self
    }

    /// Limits runs of the whole selection using a trusted Laravel rate limiter key.
    #[must_use]
    pub fn rate_limit(mut self, key: impl Into<Prop<String>>, limit: Limit) -> Self {
        self.action = self.action.rate_limit(key, limit);
        self
    }

    /// Overrides the toolbar label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.action = self.action.label(label);
        self
    }

    /// Overrides the trigger icon.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.action = self.action.icon(icon);
        self
    }

    /// Overrides the trigger color.
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.action = self.action.color(color);
        self
    }

    /// Restores the default color.
    #[must_use]
    pub fn without_color(mut self) -> Self {
        self.action = self.action.without_color();
        self
    }

    /// Replaces or customizes the trigger, as [`Action::trigger`] does, such as
    /// `|trigger: Trigger| trigger.tooltip("Archive the selection")`.
    #[must_use]
    pub fn trigger<Kind>(mut self, trigger: impl TriggerConfiguration<Kind>) -> Self {
        self.action = self.action.trigger(trigger);
        self
    }

    /// Sets the trigger to use unless [`trigger()`](Self::trigger) or a shortcut such as
    /// [`link()`](Self::link) sets one.
    #[must_use]
    pub fn default_trigger(mut self, trigger: impl Into<Trigger>) -> Self {
        self.action = self.action.default_trigger(trigger);
        self
    }

    /// Draws it as a button, keeping the trigger callbacks.
    #[must_use]
    pub fn button(mut self) -> Self {
        self.action = self.action.button();
        self
    }

    /// Draws it as a link, keeping the trigger callbacks.
    #[must_use]
    pub fn link(mut self) -> Self {
        self.action = self.action.link();
        self
    }

    /// Draws only its icon, keeping the label as its accessible name and the trigger callbacks.
    #[must_use]
    pub fn icon_button(mut self) -> Self {
        self.action = self.action.icon_button();
        self
    }

    /// Draws it as a badge, keeping the trigger callbacks.
    #[must_use]
    pub fn badge(mut self) -> Self {
        self.action = self.action.badge();
        self
    }

    /// Replaces keyboard shortcuts.
    #[must_use]
    pub fn key_bindings(mut self, bindings: impl Into<Prop<Vec<String>>>) -> Self {
        self.action = self.action.key_bindings(bindings);
        self
    }

    /// Sets HTML attributes for the button, replacing those set before.
    #[must_use]
    pub fn extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.action = self.action.extra_attributes(attributes);
        self
    }

    /// Adds HTML attributes for the button to those set before.
    #[must_use]
    pub fn merge_extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.action = self.action.merge_extra_attributes(attributes);
        self
    }

    /// Shows the action only when the condition is true.
    #[must_use]
    pub fn visible(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.action = self.action.visible(condition);
        self
    }

    /// Hides the action and prevents dispatch.
    #[must_use]
    pub fn hidden(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.action = self.action.hidden(condition);
        self
    }

    /// Disables the action and prevents dispatch.
    #[must_use]
    pub fn disabled(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.action = self.action.disabled(condition);
        self
    }

    /// Requires one confirmation for the selection.
    #[must_use]
    pub fn requires_confirmation(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.action = self.action.requires_confirmation(condition);
        self
    }

    /// Configures the action's modal.
    #[must_use]
    pub fn modal(mut self, modal: impl ModalConfiguration) -> Self {
        self.action = self.action.modal(modal);
        self
    }

    /// Removes the modal configuration.
    #[must_use]
    pub fn without_modal(mut self) -> Self {
        self.action = self.action.without_modal();
        self
    }

    /// Sets the form whose validated input each selected record receives.
    #[must_use]
    pub fn schema<Kind>(mut self, schema: impl Into<ComponentSchema<Kind>>) -> Self {
        self.action = self.action.schema(schema);
        self
    }

    /// Removes the form.
    #[must_use]
    pub fn without_schema(mut self) -> Self {
        self.action = self.action.without_schema();
        self
    }
}

impl From<BulkAction> for ActionGroupItem {
    fn from(action: BulkAction) -> Self {
        action
            .action
            .bind_bulk(action.method, action.deselect)
            .into()
    }
}

impl From<BulkAction> for Component {
    fn from(action: BulkAction) -> Self {
        ActionGroupItem::from(action).into_component()
    }
}
