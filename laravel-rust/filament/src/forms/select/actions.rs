use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;

use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value};

use super::{MAX_LABELS, Select, enabled_labels};
use crate::actions::Action;
use crate::forms::{CallbackFuture, Field, Form};
#[cfg(feature = "database")]
use crate::persistence::model::ActionForm;
use crate::props::Prop;
use crate::schemas::{ComponentSchema, Method, Modal};
use crate::{Color, Context, Schema};

pub(super) type Customize<V> =
    Arc<dyn Fn(Context, Action, V) -> CallbackFuture<Action> + Send + Sync>;
type Fill = Arc<dyn Fn(Context, String) -> CallbackFuture<Value> + Send + Sync>;
type Update = Arc<dyn Fn(String) -> Method + Send + Sync>;

#[cfg(feature = "database")]
fn retain_form<V: Send + 'static>(
    form: Arc<ActionForm>,
    customize: Option<Customize<V>>,
) -> Customize<V> {
    Arc::new(move |context, action, value| {
        let form = form.clone();
        let customize = customize.clone();
        Box::pin(async move {
            let mut action = match customize {
                Some(customize) => customize(context, action, value).await?,
                None => action,
            };
            action.form_persistence = Some(form);
            Ok(action)
        })
    })
}

/// A closure that customizes a select's option action. Accepts `|action: Action| ...`
/// or an async closure receiving the context, action and optionally the selected value.
/// The type arguments are inferred.
pub struct SelectActionCustomizer<Kind, V>(pub(super) Customize<V>, PhantomData<fn() -> Kind>);

impl<Kind, V> fmt::Debug for SelectActionCustomizer<Kind, V> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("SelectActionCustomizer")
            .finish_non_exhaustive()
    }
}

impl<F, V> From<F> for SelectActionCustomizer<Action, V>
where
    F: Fn(Action) -> Action + Send + Sync + 'static,
{
    fn from(customize: F) -> Self {
        Self(
            Arc::new(move |_, action, _| {
                let action = customize(action);
                Box::pin(async move { Ok(action) })
            }),
            PhantomData,
        )
    }
}

impl<F, Fut, V> From<F> for SelectActionCustomizer<(Context, Action), V>
where
    F: Fn(Context, Action) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Action>> + Send + 'static,
{
    fn from(customize: F) -> Self {
        Self(
            Arc::new(move |context, action, _| Box::pin(customize(context, action))),
            PhantomData,
        )
    }
}

impl<F, Fut, V> From<F> for SelectActionCustomizer<(Context, Action, V), V>
where
    F: Fn(Context, Action, V) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Action>> + Send + 'static,
{
    fn from(customize: F) -> Self {
        Self(
            Arc::new(move |context, action, value| Box::pin(customize(context, action, value))),
            PhantomData,
        )
    }
}

#[derive(Clone, Default)]
pub(super) struct OptionActions {
    create_form: Option<Arc<Prop<Schema>>>,
    edit_form: Option<Arc<Prop<Schema>>>,
    create: Option<Method>,
    fill: Option<Fill>,
    update: Option<Update>,
    manage_actions: Option<Customize<Option<String>>>,
    create_action: Option<Customize<()>>,
    edit_action: Option<Customize<String>>,
    create_heading: Option<Prop<String>>,
    edit_heading: Option<Prop<String>>,
}

impl OptionActions {
    pub(super) fn enabled(&self) -> bool {
        self.create_form.is_some() || self.edit_form.is_some()
    }

    async fn customize(
        &self,
        context: &Context,
        mut action: Action,
        value: Option<String>,
    ) -> laravel::Result<Action> {
        let isolated = || context.with_state(context.state().snapshot());
        if let Some(customize) = &self.manage_actions {
            action = customize(isolated(), action, value.clone()).await?;
        }
        if let Some(value) = value {
            let key = format!("editOption:{value}");
            if let Some(customize) = &self.edit_action {
                action = customize(isolated(), action, value).await?;
            }
            // Replacing the modal must not let an open editor switch records.
            action = action.modal(|modal: Modal| modal.key(key));
        } else if let Some(customize) = &self.create_action {
            action = customize(isolated(), action, ()).await?;
        }
        Ok(action.requires_enabled_owner(true))
    }
}

fn option_form<Kind>(schema: impl Into<ComponentSchema<Kind>>) -> Option<Arc<Prop<Schema>>> {
    let schema = schema.into().0;
    schema
        .value()
        .is_none_or(|schema| !schema.components.is_empty())
        .then(|| Arc::new(schema))
}

impl Select {
    /// Sets the create form and the single select's edit form together.
    #[must_use]
    pub fn manage_option_form<Kind>(mut self, schema: impl Into<ComponentSchema<Kind>>) -> Self {
        self.actions.create_form = option_form(schema);
        self.actions.edit_form.clone_from(&self.actions.create_form);
        self
    }

    /// Removes both option forms, keeping their handlers and customizations.
    #[must_use]
    pub fn without_manage_option_form(self) -> Self {
        self.without_create_option_form().without_edit_option_form()
    }

    /// Adds a create action with a fixed form or a schema resolved when the modal opens.
    #[must_use]
    pub fn create_option_form<Kind>(mut self, schema: impl Into<ComponentSchema<Kind>>) -> Self {
        self.actions.create_form = option_form(schema);
        self
    }

    /// Removes only the create form.
    #[must_use]
    pub fn without_create_option_form(mut self) -> Self {
        self.actions.create_form = None;
        self
    }

    /// Adds an edit action for an enabled single selection.
    #[must_use]
    pub fn edit_option_form<Kind>(mut self, schema: impl Into<ComponentSchema<Kind>>) -> Self {
        self.actions.edit_form = option_form(schema);
        self
    }

    /// Removes only the edit form.
    #[must_use]
    pub fn without_edit_option_form(mut self) -> Self {
        self.actions.edit_form = None;
        self
    }

    /// Creates an option from validated data and selects its non-empty string or integer key.
    #[must_use]
    pub fn create_option_using<T, K, F, Fut>(mut self, create: F) -> Self
    where
        T: DeserializeOwned,
        K: Into<Value>,
        F: Fn(Context, T) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<K>> + Send + 'static,
    {
        self.actions.create = Some(Method::write(move |context, data| {
            let key = create(context, data);
            async move { Ok(key.await?.into()) }
        }));
        self
    }

    /// Removes the creation handler.
    #[must_use]
    pub fn without_create_option_using(mut self) -> Self {
        self.actions.create = None;
        self
    }

    /// Fills the edit form from the exact selected value in the opening select's context.
    #[must_use]
    pub fn fill_edit_option_action_form_using<T, F, Fut>(mut self, fill: F) -> Self
    where
        T: Serialize,
        F: Fn(Context, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    {
        self.actions.fill = Some(Arc::new(move |context, value| {
            let data = fill(context, value);
            Box::pin(async move { Ok(serde_json::to_value(data.await?)?) })
        }));
        self
    }

    /// Restores the edit form's own defaults.
    #[must_use]
    pub fn without_fill_edit_option_action_form_using(mut self) -> Self {
        self.actions.fill = None;
        self
    }

    /// Updates the exact selected option with validated edit form data.
    #[must_use]
    pub fn update_option_using<T, F, Fut>(mut self, update: F) -> Self
    where
        T: DeserializeOwned,
        F: Fn(Context, String, T) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        let update = Arc::new(update);
        self.actions.update = Some(Arc::new(move |value| {
            let update = Arc::clone(&update);
            Method::write(move |context, data| update(context, value.clone(), data))
        }));
        self
    }

    /// Removes the update handler.
    #[must_use]
    pub fn without_update_option_using(mut self) -> Self {
        self.actions.update = None;
        self
    }

    /// Customizes both actions before their individual customizations. The optional third
    /// argument is the selected value for editing, or `None` for creation.
    #[must_use]
    pub fn manage_option_actions<Kind>(
        mut self,
        customize: impl Into<SelectActionCustomizer<Kind, Option<String>>>,
    ) -> Self {
        self.actions.manage_actions = Some(customize.into().0);
        self
    }

    /// Removes only the shared customization.
    #[must_use]
    pub fn without_manage_option_actions(mut self) -> Self {
        self.actions.manage_actions = None;
        self
    }

    /// Customizes the create action.
    #[must_use]
    pub fn create_option_action<Kind>(
        mut self,
        customize: impl Into<SelectActionCustomizer<Kind, ()>>,
    ) -> Self {
        self.actions.create_action = Some(customize.into().0);
        self
    }

    /// Removes only the create action's customization.
    #[must_use]
    pub fn without_create_option_action(mut self) -> Self {
        self.actions.create_action = None;
        self
    }

    /// Customizes the edit action. The optional third argument is the selected value.
    #[must_use]
    pub fn edit_option_action<Kind>(
        mut self,
        customize: impl Into<SelectActionCustomizer<Kind, String>>,
    ) -> Self {
        self.actions.edit_action = Some(customize.into().0);
        self
    }

    /// Removes only the edit action's customization.
    #[must_use]
    pub fn without_edit_option_action(mut self) -> Self {
        self.actions.edit_action = None;
        self
    }

    /// Sets the create modal's heading.
    #[must_use]
    pub fn create_option_modal_heading(mut self, heading: impl Into<Prop<String>>) -> Self {
        self.actions.create_heading = Some(heading.into());
        self
    }

    /// Restores the default heading, "Create".
    #[must_use]
    pub fn without_create_option_modal_heading(mut self) -> Self {
        self.actions.create_heading = None;
        self
    }

    /// Sets the edit modal's heading.
    #[must_use]
    pub fn edit_option_modal_heading(mut self, heading: impl Into<Prop<String>>) -> Self {
        self.actions.edit_heading = Some(heading.into());
        self
    }

    /// Restores the default heading, "Edit".
    #[must_use]
    pub fn without_edit_option_modal_heading(mut self) -> Self {
        self.actions.edit_heading = None;
        self
    }

    pub(super) fn configure_option_actions(&mut self) {
        if !self.actions.enabled() {
            return;
        }

        // Edit availability and the remaining space in a multiple select follow selection.
        if !self.field.live.is_expression() {
            if self.actions.edit_form.is_some() || self.multiple.value() == Some(&true) {
                self.field.live = true.into();
            } else if self.multiple.value().is_none() {
                let multiple = self.multiple.clone();
                let live = self.field.live.clone();
                self.field.live = Prop::from(move |context: Context| {
                    let (multiple, live) = (multiple.clone(), live.clone());
                    async move { Ok(multiple.resolve(&context).await? || live.resolve(&context).await?) }
                });
            }
        }

        let select = Arc::new(self.clone());
        self.field.add_affix_actions(
            "suffixActions",
            Prop::from(move |context: Context| {
                let select = Arc::clone(&select);
                async move {
                    #[cfg(feature = "database")]
                    if select.has_association() {
                        return select.relationship_actions(&context).await;
                    }
                    select.option_actions(&context).await
                }
            }),
        );

        // Startup cannot resolve the dynamic suffix slot or run action customizers.
        for (name, form) in [
            ("createOption", &self.actions.create_form),
            ("editOption", &self.actions.edit_form),
        ] {
            if let Some(schema) = form.as_deref().and_then(Prop::value) {
                let modal = Modal::new().schema([Form::new("form").schema(schema.clone())]);
                self.field
                    .wrapper
                    .action_forms
                    .get_or_insert_default()
                    .set(name.to_owned(), Some(modal));
            }
        }
    }

    fn selection(&self, context: &Context) -> Value {
        match context.get(&self.field.name) {
            Value::String(text) if text.is_empty() => Value::Null,
            value => value,
        }
    }

    #[cfg(feature = "database")]
    async fn relationship_actions(self: &Arc<Self>, context: &Context) -> laravel::Result<Schema> {
        let association = self
            .field
            .association
            .as_ref()
            .expect("relationship actions");
        let manage = association.manage();
        let mut select = (**self).clone();
        if select.actions.create_form.is_some() && select.actions.create.is_none() {
            let form = Arc::new(ActionForm::default());
            let source = Arc::clone(self);
            let schema = Arc::clone(&form);
            select = select.create_option_using(move |context, data| {
                manage(
                    Arc::clone(&source),
                    context,
                    Arc::clone(&schema),
                    None,
                    Some(data),
                )
            });
            select.actions.create_action = Some(retain_form(form, select.actions.create_action));
        }
        if select.actions.edit_form.is_some()
            && (select.actions.fill.is_none() || select.actions.update.is_none())
        {
            let form = Arc::new(ActionForm::default());
            if select.actions.fill.is_none() {
                let source = Arc::clone(self);
                let schema = Arc::clone(&form);
                select = select.fill_edit_option_action_form_using(move |context, value| {
                    manage(
                        Arc::clone(&source),
                        context,
                        Arc::clone(&schema),
                        Some(value),
                        None,
                    )
                });
            }
            if select.actions.update.is_none() {
                let source = Arc::clone(self);
                let schema = Arc::clone(&form);
                select = select.update_option_using(move |context, value, data| {
                    let source = Arc::clone(&source);
                    let schema = Arc::clone(&schema);
                    async move {
                        manage(source, context, schema, Some(value), Some(data))
                            .await
                            .map(|_| ())
                    }
                });
            }
            select.actions.edit_action = Some(retain_form(form, select.actions.edit_action));
        }
        Arc::new(select).option_actions(context).await
    }

    async fn option_actions(self: &Arc<Self>, context: &Context) -> laravel::Result<Schema> {
        // A browser expression can re-enable the inherited triggers without a request.
        if !self.field.disabled.is_expression() && self.field.disabled.resolve(context).await? {
            return Ok(Schema::default());
        }
        let multiple = self.multiple.resolve(context).await?;
        let selected = self.selection(context);
        let mut actions = Vec::new();

        if let Some(form) = &self.actions.create_form {
            let mut modal = Modal::new()
                .heading(match &self.actions.create_heading {
                    Some(heading) => heading.resolve(context).await?,
                    None => crate::localization::get("filament-forms::components.select.actions.create_option.modal.heading"),
                })
                .submit_action_label(Prop::translated("filament-forms::components.select.actions.create_option.modal.actions.create.label"));
            if multiple {
                let count = selected
                    .as_array()
                    .map_or_else(|| usize::from(!selected.is_null()), Vec::len);
                if self.search.is_some() && count >= MAX_LABELS
                    || self
                        .item_count
                        .max
                        .resolve(context)
                        .await?
                        .is_some_and(|max| max > 0 && count >= max as usize)
                {
                    return Ok(Schema::default());
                }
                modal = modal.extra_footer_actions([Action::new("createAnother")
                    .label(Prop::translated("filament-forms::components.select.actions.create_option.modal.actions.create_another.label"))
                    .submit()
                    .reset_form_after_submit([])]);
            }
            let select = Arc::clone(self);
            let action = Action::new("createOption")
                .label(Prop::translated(
                    "filament-forms::components.select.actions.create_option.label",
                ))
                .color(Color::Gray)
                .icon("forms::components.select.actions.create-option")
                .modal(modal)
                .form_schema(form.as_ref().clone())
                .action(Method::write(move |context, data| {
                    let select = Arc::clone(&select);
                    async move { select.create_option(context, data).await }
                }));
            actions.push(self.actions.customize(context, action, None).await?);
        }

        if !multiple
            && let Some(form) = &self.actions.edit_form
            && let Some(value) = selected.as_str()
            && enabled_labels(&self.selected_options(context, &[value]).await?).contains_key(value)
        {
            #[cfg(feature = "database")]
            if let Some(association) = &self.field.association
                && association.eligible_key(context, value).await?.is_none()
            {
                return Ok(Schema::new(actions));
            }
            let mut action = Action::new("editOption")
                .label(Prop::translated("filament-forms::components.select.actions.edit_option.label"))
                .color(Color::Gray)
                .icon("forms::components.select.actions.edit-option")
                .modal(
                    Modal::new()
                        .heading(match &self.actions.edit_heading {
                            Some(heading) => heading.resolve(context).await?,
                            None => crate::localization::get("filament-forms::components.select.actions.edit_option.modal.heading"),
                        })
                        .submit_action_label(Prop::translated("filament-forms::components.select.actions.edit_option.modal.actions.save.label")),
                )
                .form_schema(form.as_ref().clone())
                .action(match &self.actions.update {
                    Some(update) => update(value.to_owned()),
                    None => Method::write(|_, _: Value| async {
                        Err::<(), _>(laravel::Error::msg(
                            "set update_option_using() to edit a select option",
                        ))
                    }),
                });
            if let Some(fill) = &self.actions.fill {
                let fill = Arc::clone(fill);
                let value = value.to_owned();
                action = action.fill_form(move |context: Context| fill(context, value.clone()));
            }
            actions.push(
                self.actions
                    .customize(context, action, Some(value.to_owned()))
                    .await?,
            );
        }
        Ok(Schema::new(actions))
    }

    async fn create_option(
        &self,
        context: Context,
        data: Map<String, Value>,
    ) -> laravel::Result<()> {
        let create = self.actions.create.as_ref().ok_or_else(|| {
            laravel::Error::msg("set create_option_using() to create a select option")
        })?;
        let key = match create.call(context.clone(), data).await?.result {
            Value::String(key) if !key.is_empty() => key,
            Value::Number(key) if key.is_i64() || key.is_u64() => key.to_string(),
            _ => {
                return Err(laravel::Error::msg(
                    "create_option_using() must return a non-empty string or integer key",
                ));
            }
        };
        let mut value = Value::String(key);
        if self.multiple.resolve(&context).await? {
            let mut values = match self.selection(&context) {
                Value::Null => Vec::new(),
                Value::Array(values) => values,
                previous => vec![previous],
            };
            values.push(value);
            value = self.browser_state(&context, Value::Array(values)).await?;
        }
        context.set(&self.field.name, value);
        Ok(())
    }
}
