#[cfg(feature = "database")]
use std::collections::BTreeSet;
use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Access;
#[cfg(feature = "database")]
use laravel::model::Model;
#[cfg(feature = "database")]
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value};

use super::column::Cell;
use crate::forms::{CallbackFuture, Field, FieldName, Form};
#[cfg(feature = "database")]
use crate::models::TenantOwnership;
#[cfg(feature = "database")]
use crate::persistence::model::uses_model_connection;
#[cfg(feature = "database")]
use crate::persistence::{ModelPersistence, Operation};
use crate::props::{Prop, attributes};
use crate::resources::Record;
#[cfg(feature = "database")]
use crate::resources::{ListQuery, Resource, Selectable};
use crate::schemas::{Component, Inner, Node};
use crate::{Attribute, Context, Subject};

type Hook = Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>;

pub(super) struct EditableColumn<F = Component> {
    pub(super) field: F,
    pub(super) disabled: Prop<bool>,
    pub(super) authorization: Option<Prop<Access>>,
    pub(super) tooltip: Option<Prop<String>>,
    pub(super) before: Option<Hook>,
    pub(super) update: Option<Hook>,
    pub(super) after: Option<Hook>,
}

impl<F: Field> EditableColumn<F> {
    pub(super) fn new(attribute: &Attribute, make: impl FnOnce(FieldName) -> F) -> Self {
        let name = if attribute.name().contains('.') {
            "value".into()
        } else {
            attribute.field_name()
        };
        Self {
            field: make(name),
            disabled: false.into(),
            authorization: None,
            tooltip: None,
            before: None,
            update: None,
            after: None,
        }
    }

    pub(super) fn build(mut self, cell: &mut Cell) {
        self.field.base_mut().set_label(cell.label.clone());
        cell.editable = Some(Box::new(EditableColumn {
            field: self.field.into(),
            disabled: self.disabled,
            authorization: self.authorization,
            tooltip: self.tooltip,
            before: self.before,
            update: self.update,
            after: self.after,
        }));
    }

    pub(super) fn hook<T: DeserializeOwned, Fut>(
        &self,
        callback: impl Fn(Context, T) -> Fut + Send + Sync + 'static,
    ) -> Hook
    where
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        let name = self.field.base().name.clone();
        Arc::new(move |context| {
            let Some(value) = context.state().snapshot().get(&name).cloned() else {
                return Box::pin(async { Err(laravel::abort(403)) });
            };
            match serde_json::from_value(value) {
                Ok(state) => Box::pin(callback(context, state)),
                Err(error) => Box::pin(async move { Err(error.into()) }),
            }
        })
    }
}

impl<F: fmt::Debug> fmt::Debug for EditableColumn<F> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("EditableColumn")
            .field("field", &self.field)
            .finish_non_exhaustive()
    }
}

impl EditableColumn {
    fn field(&self) -> &dyn Field {
        let Inner::Field(field) = &*self.field.0 else {
            unreachable!("an editable column is built with a field")
        };
        &**field
    }

    pub(super) async fn access(
        &self,
        cell: &Cell,
        context: &Context,
        row: &Row,
    ) -> laravel::Result<Access> {
        if !row.edit.allowed() {
            return Ok(row.edit.clone());
        }
        if (self.update.is_none() && !row.can_persist(cell, self.field()))
            || self.disabled.resolve(context).await?
        {
            return Ok(false.into());
        }
        if let Some(authorization) = &self.authorization {
            let decision = authorization.resolve(context).await?;
            if !decision.allowed() {
                return Ok(decision);
            }
        }
        match &cell.attribute_case {
            Some(attribute) => attribute.update_access(context).await,
            None => Ok(Access::allow()),
        }
    }

    pub(super) async fn display_context(
        &self,
        context: &Context,
        node: &mut Node,
    ) -> laravel::Result<Context> {
        let state = node.props.remove("state").unwrap_or_default();
        let state = self.field().browser_state(context, state).await?;
        let mut here = context.clone();
        here.column_state = Some(Arc::new(state.clone()));
        node.props.insert("state".to_owned(), state);
        Ok(here)
    }

    pub(super) async fn render(
        &self,
        cell: &Cell,
        context: &Context,
        row: &Row,
        node: &mut Node,
    ) -> laravel::Result<()> {
        let disabled = context
            .record_action_parent
            .as_ref()
            .is_some_and(|parent| parent.disabled)
            || !self.access(cell, context, row).await?.allowed();
        node.props.insert("disabled".to_owned(), disabled.into());
        let field = self.field();
        let here = context.with_state(Map::from_iter([(
            field.name().to_owned(),
            context.column_state().clone(),
        )]));
        if let Some(tooltip) = &self.tooltip {
            node.props
                .insert("tooltip".to_owned(), tooltip.resolve(&here).await?.into());
        }
        for (key, settings) in [
            ("extraAttributes", &field.base().wrapper.extra_attributes),
            ("extraInputAttributes", &field.base().extra_input_attributes),
        ] {
            let values = attributes(settings, None, &here, here.state()).await?;
            if !values.is_empty() {
                node.props.insert(key.to_owned(), Value::Object(values));
            }
        }
        Ok(())
    }

    pub(super) async fn save(
        &self,
        context: &Context,
        row: Row,
        input: Value,
    ) -> laravel::Result<()> {
        let name = self.field().name();
        let form = Form::new("cell")
            .subject(row.subject)
            .schema([self.field.clone()]);
        let form = if let Some(update) = &self.update {
            let hooks = (self.before.clone(), Arc::clone(update), self.after.clone());
            form.submit_using(move |context, _: Value| {
                let (before, update, after) = hooks.clone();
                async move {
                    if let Some(before) = before {
                        before(context.clone()).await?;
                    }
                    update(context.clone()).await?;
                    if let Some(after) = after {
                        after(context).await.map_err(after_save_error)?;
                    }
                    Ok(())
                }
            })
        } else {
            (row.persist.or_abort(403)?)(form, self, context)?
        };
        let input = Map::from_iter([(name.to_owned(), input)]);
        form.submit_once(&context.for_filters(), "cell", &input)
            .await?;
        Ok(())
    }
}

// A failed hook or refresh must not turn a completed write into a retryable validation error.
pub(super) fn after_save_error(error: laravel::Error) -> laravel::Error {
    laravel::report(error);
    laravel::abort(500)
}

type Persist = fn(Form, &EditableColumn, &Context) -> laravel::Result<Form>;

#[derive(Clone)]
pub(super) struct Row {
    pub(super) subject: Subject,
    #[cfg(feature = "database")]
    pub(super) selectable: Option<bool>,
    edit: Access,
    persist: Option<Persist>,
    #[cfg(feature = "database")]
    primary_key: Option<&'static str>,
}

impl Row {
    #[cfg(feature = "database")]
    pub(super) async fn models<M: Model + Serialize, A: Sync + 'static>(
        context: &Context,
        models: Vec<M>,
        resource: Option<&Resource<M, A>>,
        access: &A,
        selected: Option<&str>,
        editing: bool,
        toolbar: Option<(&ListQuery<M, A>, Option<&Selectable>)>,
    ) -> laravel::Result<Vec<Option<Self>>> {
        let key = M::META.key;
        let matches = |model: &M| selected.is_none_or(|value| key.get(model).to_string() == value);
        // A resource can share its reads even when the panel scopes writes to this model.
        let writable = if editing
            && let Some(resource) = resource
            && let Some(owner) = TenantOwnership::<M>::for_model(context)?
            && resource
                .tenant_ownership()?
                .is_none_or(|scope| scope.column != owner.column)
        {
            let keys = models
                .iter()
                .filter(|model| matches(model))
                .map(|model| key.get(model).clone());
            let owned = owner.new_query().find_many(keys).await?;
            Some(
                owned
                    .iter()
                    .map(|model| key.get(model).to_string())
                    .collect::<BTreeSet<_>>(),
            )
        } else {
            None
        };

        let mut rows = Vec::with_capacity(models.len());
        for model in models {
            let visible = match resource {
                Some(resource) => matches(&model) && resource.can_view(access, &model).await?,
                None => matches(&model),
            };
            if !visible {
                rows.push(None);
                continue;
            }
            let edit = if writable
                .as_ref()
                .is_some_and(|keys| !keys.contains(&key.get(&model).to_string()))
            {
                Access::deny_as_not_found()
            } else if editing && let Some(resource) = resource {
                resource.edit_authorization_response(access, &model).await?
            } else {
                Access::allow()
            };
            let selectable = match toolbar {
                Some((query, Some(check))) => {
                    Some(check(context.clone(), query.selectable_record(&model).await?).await?)
                }
                Some((_, None)) => Some(true),
                None => None,
            };
            rows.push(Some(Self {
                persist: uses_model_connection(&model).then_some(persist::<M>),
                subject: match resource {
                    Some(resource) => Subject::instance(model).for_resource(&resource.identity),
                    None => Subject::instance(model),
                },
                selectable,
                edit,
                primary_key: Some(key.name()),
            }));
        }
        Ok(rows)
    }

    pub(super) fn custom(record: Record<String>) -> Self {
        Self {
            subject: Subject::instance(record),
            #[cfg(feature = "database")]
            selectable: None,
            edit: Access::allow(),
            persist: None,
            #[cfg(feature = "database")]
            primary_key: None,
        }
    }

    #[cfg(feature = "database")]
    fn can_persist(&self, cell: &Cell, field: &dyn Field) -> bool {
        self.persist.is_some()
            && cell.bound()
            && self.primary_key.is_some_and(|key| {
                field
                    .base()
                    .attribute
                    .as_ref()
                    .is_some_and(|binding| binding.name() != key)
            })
    }

    #[cfg(not(feature = "database"))]
    fn can_persist(&self, _: &Cell, _: &dyn Field) -> bool {
        false
    }
}

#[cfg(feature = "database")]
fn persist<M: Model>(
    form: Form,
    column: &EditableColumn,
    context: &Context,
) -> laravel::Result<Form> {
    // Only the selected, authorized model may be updated. Never create a missing row.
    let selected = context.subject::<M>()?.or_abort(404)?;
    let mut mapping = ModelPersistence::<M>::new().authorize_using(move |context, operation| {
        let selected = Arc::clone(&selected);
        async move {
            let record = context.subject::<M>()?.or_abort(404)?;
            if !matches!(operation, Operation::Read | Operation::Update)
                || M::META.key.get(&record) != M::META.key.get(&selected)
            {
                return Err(laravel::abort(403));
            }
            Ok(())
        }
    });
    mapping.hooks.before_write.clone_from(&column.before);
    if let Some(after) = &column.after {
        let after = Arc::clone(after);
        mapping = mapping.after_save(move |context| after(context));
    }
    Ok(form.persistence(mapping))
}

impl From<bool> for Prop<Access> {
    fn from(allowed: bool) -> Self {
        Self::fixed(allowed.into())
    }
}

macro_rules! editable_column_builders {
    ($type:ident, $field:ident, $state:ty, $kind:literal) => {
        crate::column_builders!(@methods $type);

        impl<A> $type<A> {
            /// Accepts a field name or a typed model column. Only typed columns can be saved automatically.
            #[must_use]
            pub fn new(name: impl Into<Attribute> + Into<AttributeName>) -> Self {
                let attribute: Attribute = name.into();
                Self {
                    column: Column::custom(attribute.column_name(), $kind),
                    edit: EditableColumn::new(&attribute, $field::new),
                }
            }

            /// Retains the attribute's rules, presentation and access checks.
            #[must_use]
            pub fn from_attribute(case: impl Attributes) -> Self {
                let attribute = case.attribute();
                let mut edit = EditableColumn::new(&attribute, $field::new);
                let column = Column::with_attribute(attribute, $kind);
                if let Some(attribute) = column.cell.attribute_case.clone().filter(|case| !case.rules.is_empty()) {
                    edit.field = edit.field.rules(move |context: Context| {
                        let attribute = attribute.clone();
                        async move { attribute.resolve_rules(&context).await }
                    });
                }
                Self { column, edit }
            }

            /// Disables changes while the condition holds.
            #[must_use]
            pub fn disabled(mut self, condition: impl Into<Prop<bool>>) -> Self {
                self.edit.disabled = condition.into();
                self
            }

            /// Requires an additional decision for this row, independently of resource and attribute access.
            #[must_use]
            pub fn authorize(mut self, decision: impl Into<Prop<Access>>) -> Self {
                self.edit.authorization = Some(decision.into());
                self
            }

            /// Removes the column-specific decision.
            #[must_use]
            pub fn without_authorize(mut self) -> Self {
                self.edit.authorization = None;
                self
            }

            /// Adds validation rules to the field's and the attribute's rules.
            #[must_use]
            pub fn rules(mut self, rules: impl Into<Prop<Vec<Rule>>>) -> Self {
                self.edit.field = self.edit.field.rules(rules);
                self
            }

            /// Replaces the column label in validation messages.
            #[must_use]
            pub fn validation_attribute(mut self, label: impl Into<Prop<String>>) -> Self {
                self.edit.field = self.edit.field.validation_attribute(label);
                self
            }

            /// Uses the column label for validation again.
            #[must_use]
            pub fn without_validation_attribute(self) -> Self {
                self.validation_attribute("")
            }

            /// Replaces the field's built-in validation messages. Use `Rule::message()` for added rules.
            #[must_use]
            pub fn validation_messages(mut self, messages: impl Into<Prop<BTreeMap<String, String>>>) -> Self {
                self.edit.field = self.edit.field.validation_messages(messages);
                self
            }

            /// Sets the tooltip, with the displayed state in `Context::column_state()`.
            #[must_use]
            pub fn tooltip(mut self, text: impl Into<Prop<String>>) -> Self {
                self.edit.tooltip = Some(text.into());
                self
            }

            /// Removes the tooltip.
            #[must_use]
            pub fn without_tooltip(mut self) -> Self {
                self.edit.tooltip = None;
                self
            }

            /// Replaces the attributes of the input.
            #[must_use]
            pub fn extra_input_attributes(mut self, attributes: impl Into<Prop<BTreeMap<String, Value>>>) -> Self {
                self.edit.field = self.edit.field.extra_input_attributes(attributes);
                self
            }

            /// Merges attributes into the input's existing attributes.
            #[must_use]
            pub fn merge_extra_input_attributes(mut self, attributes: impl Into<Prop<BTreeMap<String, Value>>>) -> Self {
                self.edit.field = self.edit.field.merge_extra_input_attributes(attributes);
                self
            }

            /// Replaces the attributes of the control's wrapper.
            #[must_use]
            pub fn extra_attributes(mut self, attributes: impl Into<Prop<BTreeMap<String, Value>>>) -> Self {
                self.edit.field = self.edit.field.extra_attributes(attributes);
                self
            }

            /// Merges attributes into the wrapper's existing attributes.
            #[must_use]
            pub fn merge_extra_attributes(mut self, attributes: impl Into<Prop<BTreeMap<String, Value>>>) -> Self {
                self.edit.field = self.edit.field.merge_extra_attributes(attributes);
                self
            }

            /// Runs after validation, before the write.
            #[must_use]
            pub fn before_state_updated<Fut>(mut self, hook: impl Fn(Context, $state) -> Fut + Send + Sync + 'static) -> Self
            where Fut: Future<Output = laravel::Result<()>> + Send + 'static {
                self.edit.before = Some(self.edit.hook(hook));
                self
            }

            /// Removes the before hook.
            #[must_use]
            pub fn without_before_state_updated(mut self) -> Self {
                self.edit.before = None;
                self
            }

            /// Replaces the default model write with this callback.
            #[must_use]
            pub fn update_state_using<Fut>(mut self, update: impl Fn(Context, $state) -> Fut + Send + Sync + 'static) -> Self
            where Fut: Future<Output = laravel::Result<()>> + Send + 'static {
                self.edit.update = Some(self.edit.hook(update));
                self
            }

            /// Restores default persistence for a bound model column.
            #[must_use]
            pub fn without_update_state_using(mut self) -> Self {
                self.edit.update = None;
                self
            }

            /// Runs only after a successful save, before the row is refreshed.
            #[must_use]
            pub fn after_state_updated<Fut>(mut self, hook: impl Fn(Context, $state) -> Fut + Send + Sync + 'static) -> Self
            where Fut: Future<Output = laravel::Result<()>> + Send + 'static {
                self.edit.after = Some(self.edit.hook(hook));
                self
            }

            /// Removes the after hook.
            #[must_use]
            pub fn without_after_state_updated(mut self) -> Self {
                self.edit.after = None;
                self
            }
        }

        impl<A> From<$type<A>> for Column<A> {
            fn from(mut column: $type<A>) -> Self {
                column.edit.build(&mut column.column.cell);
                column.column
            }
        }
    };
}

pub(super) use editable_column_builders;
