use std::any::Any;
use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Ability, Authenticatable};
use laravel::model::Model;
use serde::Serialize;
use serde::de::DeserializeOwned;

use super::handle::UiHandler;
use super::{Action, ActionGroupItem, ActionHandle, Pending};
use crate::Context;
use crate::forms::BoxFuture;
use crate::props::Prop;
use crate::schemas::{Component, Method};
use crate::tables::{InlineRun, RecordAuthorization, Table};

/// The trigger, confirmation and selection settings that every bulk action shares.
macro_rules! bulk_action_methods {
    () => {
        /// Clears the selection after a completed run, including a partial completion, by default.
        ///
        /// # Panics
        /// Panics for a form expression. Use a fixed flag or a context callback.
        #[must_use]
        pub fn deselect_records_after_completion(
            mut self,
            condition: impl Into<$crate::props::Prop<bool>>,
        ) -> Self {
            let condition = condition.into();
            assert!(
                !condition.is_expression(),
                "deselection does not support form expressions"
            );
            self.deselect = condition;
            self
        }

        /// Loads the selected records `size` at a time and calls the bulk callback once for each
        /// chunk. Records it never reaches are reported as unattempted.
        ///
        /// # Panics
        /// Panics for a form expression. Use a fixed size or a context callback.
        #[must_use]
        pub fn chunk_selected_records(
            mut self,
            size: impl Into<$crate::props::Prop<usize>>,
        ) -> Self {
            let size = size.into();
            assert!(
                !size.is_expression(),
                "chunk sizes do not support form expressions"
            );
            self.records.chunk_size = Some(size);
            self
        }

        /// Addresses this placement by a different key.
        #[must_use]
        pub fn key(mut self, key: impl Into<String>) -> Self {
            self.action = self.action.key(key);
            self
        }

        /// Hides the action and prevents dispatch unless authorized on the server.
        #[must_use]
        pub fn authorize(mut self, authorized: impl Into<$crate::props::Prop<bool>>) -> Self {
            self.action = self.action.authorize(authorized);
            self
        }

        /// Limits runs of the whole selection using a trusted Laravel rate limiter key.
        #[must_use]
        pub fn rate_limit(
            mut self,
            key: impl Into<$crate::props::Prop<String>>,
            limit: laravel::rate_limit::Limit,
        ) -> Self {
            self.action = self.action.rate_limit(key, limit);
            self
        }

        /// Overrides the toolbar label.
        #[must_use]
        pub fn label(mut self, label: impl Into<$crate::props::Prop<String>>) -> Self {
            self.action = self.action.label(label);
            self
        }

        /// Overrides the trigger icon.
        #[must_use]
        pub fn icon(mut self, icon: impl Into<$crate::props::Prop<String>>) -> Self {
            self.action = self.action.icon(icon);
            self
        }

        /// Overrides the trigger color.
        #[must_use]
        pub fn color(mut self, color: impl Into<$crate::props::Prop<$crate::Color>>) -> Self {
            self.action = self.action.color(color);
            self
        }

        /// Restores the default color.
        #[must_use]
        pub fn without_color(mut self) -> Self {
            self.action = self.action.without_color();
            self
        }

        /// Replaces or customizes the trigger, as [`Action::trigger`](crate::actions::Action::trigger)
        /// does, such as `|trigger: Trigger| trigger.tooltip("Archive the selection")`.
        #[must_use]
        pub fn trigger<Kind>(
            mut self,
            trigger: impl $crate::schemas::TriggerConfiguration<Kind>,
        ) -> Self {
            self.action = self.action.trigger(trigger);
            self
        }

        /// Sets the trigger to use unless [`trigger()`](Self::trigger) or a shortcut such as
        /// [`link()`](Self::link) sets one.
        #[must_use]
        pub fn default_trigger(mut self, trigger: impl Into<$crate::schemas::Trigger>) -> Self {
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
        pub fn key_bindings(
            mut self,
            bindings: impl Into<$crate::props::Prop<Vec<String>>>,
        ) -> Self {
            self.action = self.action.key_bindings(bindings);
            self
        }

        /// Sets HTML attributes for the button, replacing those set before.
        #[must_use]
        pub fn extra_attributes(
            mut self,
            attributes: impl Into<
                $crate::props::Prop<std::collections::BTreeMap<String, serde_json::Value>>,
            >,
        ) -> Self {
            self.action = self.action.extra_attributes(attributes);
            self
        }

        /// Adds HTML attributes for the button to those set before.
        #[must_use]
        pub fn merge_extra_attributes(
            mut self,
            attributes: impl Into<
                $crate::props::Prop<std::collections::BTreeMap<String, serde_json::Value>>,
            >,
        ) -> Self {
            self.action = self.action.merge_extra_attributes(attributes);
            self
        }

        /// Shows the action only when the condition is true.
        #[must_use]
        pub fn visible(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
            self.action = self.action.visible(condition);
            self
        }

        /// Hides the action and prevents dispatch.
        #[must_use]
        pub fn hidden(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
            self.action = self.action.hidden(condition);
            self
        }

        /// Disables the action and prevents dispatch.
        #[must_use]
        pub fn disabled(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
            self.action = self.action.disabled(condition);
            self
        }

        /// Requires one confirmation for the selection.
        #[must_use]
        pub fn requires_confirmation(
            mut self,
            condition: impl Into<$crate::props::Prop<bool>>,
        ) -> Self {
            self.action = self.action.requires_confirmation(condition);
            self
        }

        /// Configures the action's modal.
        #[must_use]
        pub fn modal(mut self, modal: impl $crate::schemas::ModalConfiguration) -> Self {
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
        pub fn schema<Kind>(
            mut self,
            schema: impl Into<$crate::schemas::ComponentSchema<Kind>>,
        ) -> Self {
            self.action = self.action.schema(schema);
            self
        }

        /// Removes the form.
        #[must_use]
        pub fn without_schema(mut self) -> Self {
            self.action = self.action.without_schema();
            self
        }
    };
}

pub(super) use bulk_action_methods;

/// A table action that runs on the server-side selection.
#[derive(Clone)]
pub struct BulkAction {
    action: Action,
    run: Run,
    deselect: Prop<bool>,
    records: RecordSettings,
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
        I: Clone + DeserializeOwned + Send + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        let name = name.into();
        let handler = Arc::new(handler);
        let action = Action::new(name.clone());
        let build = Arc::new(move |records: RecordSettings| {
            let name = name.clone();
            let handler = Arc::clone(&handler);
            Method::write(move |context: Context, input: I| {
                let name = name.clone();
                let handler = Arc::clone(&handler);
                let records = records.clone();
                async move {
                    let request = context.table.as_ref().or_abort(404)?;
                    let chunk_size = records.chunk_size(&context).await?;
                    let caller = context.clone();
                    let mut handle = move |models: Box<dyn Any + Send>| -> BoxFuture<'static, ()> {
                        let models = models.downcast::<Vec<M>>();
                        let (context, input) = (caller.clone(), input.clone());
                        let handler = Arc::clone(&handler);
                        Box::pin(async move {
                            let models = models.map_err(|_| {
                                laravel::Error::msg("bulk callback must accept the table model")
                            })?;
                            Pending::bulk(handler(context, *models, input)).await
                        })
                    };
                    let run = InlineRun {
                        name: &name,
                        authorize: records.authorize.as_ref(),
                        chunk_size,
                        handle: &mut handle,
                    };
                    request.table.selection().or_abort(404)?(request, run).await
                }
            })
        });
        Self {
            action,
            run: Run::Inline(build),
            deselect: true.into(),
            records: RecordSettings::default(),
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
            run: Run::Registered(Method::write(move |context: Context, input: I| {
                let handle = ActionHandle::<F, ((A, M), Args, R)>::from_parts(
                    Arc::clone(&definition),
                    Arc::clone(&handler),
                );
                async move {
                    let (resource, access, selection) =
                        Table::<A>::resolve_selection::<M>(&context).await?;
                    handle.bulk(resource, &access, &selection, input).await
                }
            })),
            deselect: true.into(),
            records: RecordSettings::default(),
        }
    }

    bulk_action_methods!();

    /// Checks each selected record before the callback runs. Denied records are reported as
    /// rejected and left out of the callback's records.
    ///
    /// The check receives the table's caller on a resource table, or the authenticated user, and
    /// returns `bool` or [`Access`](laravel::auth::Access).
    #[must_use]
    pub fn authorize_individual_records<A, M, Marker>(
        mut self,
        ability: impl for<'a> Ability<A, &'a M, Marker> + 'static,
    ) -> Self
    where
        A: Authenticatable,
        M: Model,
        Marker: 'static,
    {
        self.records.authorize = Some(record_authorization(ability));
        self
    }
}

impl fmt::Debug for BulkAction {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("BulkAction")
            .field("action", &self.action)
            .finish_non_exhaustive()
    }
}

impl From<BulkAction> for ActionGroupItem {
    fn from(action: BulkAction) -> Self {
        let method = match action.run {
            Run::Registered(method) => {
                assert!(
                    action.records.authorize.is_none(),
                    "authorize each record in the registered action [{}] instead",
                    action.action.name()
                );
                method
            }
            Run::Inline(build) => build(action.records),
        };
        action.action.bind_bulk(method, action.deselect).into()
    }
}

impl From<BulkAction> for Component {
    fn from(action: BulkAction) -> Self {
        ActionGroupItem::from(action).into_component()
    }
}

#[derive(Clone)]
enum Run {
    Registered(Method),
    /// Builds the method once the callback's record settings are final.
    Inline(Arc<dyn Fn(RecordSettings) -> Method + Send + Sync>),
}

/// How a bulk callback loads and checks the selected records.
#[derive(Clone, Default)]
pub(super) struct RecordSettings {
    pub(super) authorize: Option<RecordAuthorization>,
    pub(super) chunk_size: Option<Prop<usize>>,
}

impl RecordSettings {
    pub(super) async fn chunk_size(&self, context: &Context) -> laravel::Result<Option<usize>> {
        let Some(size) = &self.chunk_size else {
            return Ok(None);
        };
        match size.resolve(context).await? {
            0 => Err(laravel::Error::msg("the chunk size must be positive")),
            size => Ok(Some(size)),
        }
    }
}

pub(super) fn record_authorization<A, M, Marker>(
    ability: impl for<'a> Ability<A, &'a M, Marker> + 'static,
) -> RecordAuthorization
where
    A: Authenticatable,
    M: Model,
    Marker: 'static,
{
    Arc::new(move |context, access, model| {
        Box::pin(async move {
            let model = model.downcast_ref::<M>().ok_or_else(|| {
                laravel::Error::msg("authorize_individual_records() must accept the table model")
            })?;
            if let Some(access) = access.downcast_ref::<A>() {
                return ability.check(Some(access), model).await;
            }
            let user = context.request().user::<A>().await?;
            ability.check(user.as_ref(), model).await
        })
    })
}
