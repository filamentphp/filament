use std::collections::BTreeSet;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::validation::{InvalidInput, Rules, ValidationError};
use serde_json::{Map, Value};

use super::resource_action::Source;
use super::{
    Action, ActionForm, CreateAction, DeleteAction, EditAction, Placement, RegisteredAction,
    StaleRecord,
};
use crate::Context;
use crate::forms::Form;
use crate::props::Prop;
use crate::resources::source::SourceResource;
use crate::resources::{DataSource, Record, Resource, Write, is_json_api_attribute};
use crate::schemas::{Method, MethodMode, MethodResponse};
use crate::subject::Instance;

type Data = Map<String, Value>;
type Row = Record<String>;

#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum SourceInput {
    Direct,
    Modal,
    Api,
}

fn unconfirmed(error: laravel::Error) -> laravel::Error {
    laravel::report(error);
    crate::context::ActionStop::Unknown(crate::localization::get(
        "filament-actions::action.errors.unknown",
    ))
    .into()
}

#[derive(Clone, Default)]
#[doc(hidden)]
pub struct SourceWrite {
    source: Option<Arc<DataSource>>,
    pub(crate) hooks: super::WriteHooks<Row>,
}

impl std::fmt::Debug for SourceWrite {
    fn fmt(&self, formatter: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        formatter
            .debug_struct("SourceWrite")
            .field("source", &self.source)
            .finish_non_exhaustive()
    }
}

macro_rules! source_action {
    ($action:ty,$operation:ident,$mapping:ident) => {
        impl $action {
            /// Binds a data source without registering a resource.
            #[must_use]
            pub fn source(mut self, source: impl Into<Arc<DataSource>>) -> Self {
                self.mapping.source = Some(source.into());
                self
            }
        }

        impl RegisteredAction<SourceResource> for $action {
            fn definition(&self) -> Arc<Action> {
                Arc::clone(&self.action)
            }
            fn register_write(&self, resource: &mut SourceResource) {
                resource.require_source(Write::$operation, self.mapping.source.as_ref());
                resource.$mapping = Some(Arc::new(self.mapping.clone()));
            }
            fn placement(&self) -> Option<Placement<SourceResource>> {
                Some(source_placement(
                    SourceAction::$operation(
                        Arc::clone(&self.action),
                        Arc::new(self.mapping.clone()),
                    ),
                    self.label.clone(),
                    Some(self.form.clone()),
                ))
            }
        }
    };
}

source_action!(CreateAction<Row>, Create, create_write);
source_action!(EditAction<Row>, Update, edit_write);

impl CreateAction<Row> {
    /// Validates and creates a record on a directly bound source.
    ///
    /// # Errors
    /// Returns authorization, validation and provider failures.
    pub async fn run(&self, context: &Context, input: Data) -> laravel::Result<Row> {
        let resource =
            Resource::from_source(self.mapping.source.clone().or_abort(404)?).actions([self]);
        resource
            .run_source_action(
                Write::Create,
                context,
                None,
                input,
                None,
                SourceInput::Direct,
            )
            .await?
            .or_abort(500)
    }
}

impl EditAction<Row> {
    /// Validates and updates a fresh record on a directly bound source.
    ///
    /// # Errors
    /// Returns lookup, authorization, validation and provider failures.
    pub async fn run(&self, context: &Context, key: &str, input: Data) -> laravel::Result<Row> {
        let resource =
            Resource::from_source(self.mapping.source.clone().or_abort(404)?).actions([self]);
        resource
            .run_source_action(
                Write::Update,
                context,
                Some(key),
                input,
                None,
                SourceInput::Direct,
            )
            .await?
            .or_abort(500)
    }
}

impl DeleteAction<Row, Context> {
    /// Binds a data source without registering a resource.
    #[must_use]
    pub fn source(mut self, source: impl Into<Arc<DataSource>>) -> Self {
        self.source = Some(source.into());
        self
    }

    /// Deletes a fresh record on a directly bound source.
    ///
    /// # Errors
    /// Returns lookup, authorization and provider failures.
    pub async fn run(&self, context: &Context, key: &str) -> laravel::Result<()> {
        let resource = Resource::from_source(self.source.clone().or_abort(404)?).actions([self]);
        resource
            .run_source_action(
                Write::Delete,
                context,
                Some(key),
                Map::new(),
                None,
                SourceInput::Direct,
            )
            .await?;
        Ok(())
    }
}

impl RegisteredAction<SourceResource> for DeleteAction<Row, Context> {
    fn definition(&self) -> Arc<Action> {
        Arc::clone(&self.action)
    }
    fn register_write(&self, resource: &mut SourceResource) {
        resource.require_source(Write::Delete, self.source.as_ref());
        if self.action.name() == Write::Delete.action() {
            resource.delete_write = Some(Arc::new(self.clone()));
        }
    }
    fn placement(&self) -> Option<Placement<SourceResource>> {
        Some(source_placement(
            SourceAction::Delete(Arc::new(self.clone())),
            None,
            None,
        ))
    }
}

impl Action {
    pub(super) fn on_source(mut self, resource: &SourceResource) -> laravel::Result<Self> {
        let inline = self.inline.take().expect("inline action");
        self.source = Source::Resource;
        let placement = if let Some(create) = inline.definition.downcast_ref::<CreateAction<Row>>()
        {
            let mut create = create.clone();
            create.action = Arc::new(self);
            create.placement()
        } else if let Some(edit) = inline.definition.downcast_ref::<EditAction<Row>>() {
            let mut edit = edit.clone();
            edit.action = Arc::new(self);
            edit.placement()
        } else {
            let mut delete = inline
                .definition
                .downcast_ref::<DeleteAction<Row, Context>>()
                .or_abort(404)?
                .clone();
            delete.action = Arc::new(self);
            delete.placement()
        };
        placement.or_abort(404)?(resource)
    }
}

// A modal owns its definition and hooks even if the API has a same-named action.
#[derive(Clone)]
enum SourceAction {
    Create(Arc<Action>, Arc<SourceWrite>),
    Update(Arc<Action>, Arc<SourceWrite>),
    Delete(Arc<DeleteAction<Row, Context>>),
}

impl SourceAction {
    fn definition(&self) -> (&Arc<Action>, Write, Option<&Arc<DataSource>>) {
        match self {
            Self::Create(action, mapping) => (action, Write::Create, mapping.source.as_ref()),
            Self::Update(action, mapping) => (action, Write::Update, mapping.source.as_ref()),
            Self::Delete(delete) => (&delete.action, Write::Delete, delete.source.as_ref()),
        }
    }
}

fn source_method(binding: SourceAction, identity: Arc<()>) -> Method {
    Method {
        mode: MethodMode::Write,
        validate_parent: false,
        settle_pending: false,
        function: Arc::new(move |context, mut input| {
            let resource = context.resource_by_identity::<Row, Context>(&identity);
            let binding = binding.clone();
            Box::pin(async move {
                let (_, operation, _) = binding.definition();
                let row = if operation == Write::Create {
                    None
                } else {
                    context.subject::<Row>()?
                };
                let identifier = input
                    .remove("readIdentifier")
                    .or_else(|| context.arguments().get("readIdentifier").cloned());
                let resource = resource?;
                match resource
                    .process_source_action(
                        &binding,
                        &context,
                        row.as_ref().map(|row| row.key.as_str()),
                        input,
                        identifier
                            .as_ref()
                            .map(|value| value.as_str().unwrap_or_default()),
                        SourceInput::Modal,
                    )
                    .await
                {
                    Err(error)
                        if error.is::<StaleRecord>() || error.is::<super::ActionFailed>() =>
                    {
                        Err(crate::context::ActionStop::Failure(error.to_string()).into())
                    }
                    result => Ok(MethodResponse {
                        saved_record: result?.map(|record| Arc::new(record) as Instance),
                        ..Value::Null.into()
                    }),
                }
            })
        }),
    }
}

fn source_placement(
    binding: SourceAction,
    label: Option<Prop<String>>,
    form: Option<ActionForm>,
) -> Placement<SourceResource> {
    Arc::new(move |resource| {
        let (definition, operation, source) = binding.definition();
        resource.require_source(operation, source);
        let method = source_method(binding.clone(), Arc::clone(&resource.identity));
        let mut action = definition.bind(method, |_| true);
        if let Some(mut form) = form.clone() {
            action.inherit_save_settings(&mut form);
            action.source_form = Some((Arc::clone(&resource.identity), Arc::new(form)));
            if definition.action_schema().is_none() {
                action = action.form_schema(Prop::fixed(resource.get_form()));
            }
        }
        let identity = Arc::clone(&resource.identity);
        let check = Arc::clone(definition);
        action = action.authorize(move |context: Context| {
            let resource = context.resource_by_identity::<Row, Context>(&identity);
            let check = Arc::clone(&check);
            async move {
                if !context.request().authenticated().await? {
                    return Ok(false);
                }
                let resource = resource?;
                resource.check_scope(&context)?;
                if !resource.can_view_any(&context).await? {
                    return Ok(false);
                }
                if operation == Write::Create {
                    return Ok(resource.can_create(&context).await?
                        && check.is_authorized(&context).await?);
                }
                let Some(record) = resource.action_subject(&context, operation).await? else {
                    return Ok(false);
                };
                let allowed = if operation == Write::Update {
                    resource.can_edit(&context, &record).await?
                } else {
                    resource.can_delete(&context, &record).await?
                };
                Ok(allowed
                    && check
                        .is_authorized(&context.for_record(Some(record)))
                        .await?)
            }
        });
        if let Some(label) = label.clone() {
            action = action.label(label);
        } else if operation == Write::Create {
            action = action.label(Prop::translated_with(
                "filament-actions::create.single.label",
                vec![("label", resource.get_model_label().to_owned())],
            ));
        }
        if operation != Write::Create {
            let identity = Arc::clone(&resource.identity);
            action.record = Some(super::handle::RecordBinding {
                identifier: Arc::new(move |context| {
                    let resource = context.resource_by_identity::<Row, Context>(&identity);
                    Box::pin(async move {
                        if !context.request().authenticated().await? {
                            return Ok(None);
                        }
                        let resource = resource?;
                        let record = resource
                            .action_subject(context, operation)
                            .await?
                            .or_abort(404)?;
                        resource.source_identifier(context, &record).await
                    })
                }),
                wrap: Arc::new(|method, _| method),
            });
        }
        if operation == Write::Update {
            let identity = Arc::clone(&resource.identity);
            action = action.fill_form(move |context: Context| {
                let resource = context.resource_by_identity::<Row, Context>(&identity);
                async move {
                    if !context.request().authenticated().await? {
                        return Err(laravel::abort(404));
                    }
                    let resource = resource?;
                    let record = resource
                        .action_subject(&context, operation)
                        .await?
                        .or_abort(404)?;
                    let fields = resource.source_fields(&context, true).await?;
                    Ok(resource
                        .project_source(&context, record, &fields)
                        .await?
                        .attributes)
                }
            });
        }
        Ok(action)
    })
}

impl SourceResource {
    async fn action_subject(
        &self,
        context: &Context,
        operation: Write,
    ) -> laravel::Result<Option<Row>> {
        let Some(row) = context.subject::<Row>()? else {
            return Ok(None);
        };
        if context
            .subject
            .as_ref()
            .and_then(|scope| scope.resource.as_ref())
            .is_some_and(|identity| Arc::ptr_eq(identity, &self.identity))
        {
            return Ok(Some((*row).clone()));
        }
        self.raw_record(context, &row.key, operation != Write::Delete)
            .await
    }

    fn require_source(&self, operation: Write, source: Option<&Arc<DataSource>>) {
        assert!(
            source.is_none_or(|source| std::ptr::eq(source.as_ref(), self.get_source())),
            "the action and resource must use the same data source"
        );
        assert!(
            self.supports(operation),
            "unsupported data source operation: {operation:?}"
        );
    }

    pub(crate) async fn run_source_action(
        &self,
        operation: Write,
        context: &Context,
        key: Option<&str>,
        input: Data,
        identifier: Option<&str>,
        origin: SourceInput,
    ) -> laravel::Result<Option<Row>> {
        let action = self.actions.definition(operation.action()).or_abort(404)?;
        let binding = match operation {
            Write::Create => {
                SourceAction::Create(Arc::clone(action), self.create_write.clone().or_abort(404)?)
            }
            Write::Update => {
                SourceAction::Update(Arc::clone(action), self.edit_write.clone().or_abort(404)?)
            }
            Write::Delete => SourceAction::Delete(self.delete_write.clone().or_abort(404)?),
        };
        self.process_source_action(&binding, context, key, input, identifier, origin)
            .await
    }

    async fn process_source_action(
        &self,
        binding: &SourceAction,
        context: &Context,
        key: Option<&str>,
        input: Data,
        identifier: Option<&str>,
        origin: SourceInput,
    ) -> laravel::Result<Option<Row>> {
        let api = origin == SourceInput::Api;
        let (action, operation, _) = binding.definition();
        action.check_registration(Some(self))?;
        if !context.request().authenticated().await? {
            return Err(laravel::abort(401));
        }
        self.check_scope(context)?;
        self.authorize_view_any(context).await?;
        let record = if operation == Write::Create {
            self.authorize_create(context).await?;
            None
        } else {
            let key = key.or_abort(404)?;
            let record = self
                .raw_record(context, key, operation != Write::Delete)
                .await?
                .or_abort(404)?;
            if operation == Write::Update {
                self.authorize_edit(context, &record).await?;
            } else {
                self.authorize_delete(context, &record).await?;
            }
            Some(record)
        };
        let bound = context.for_record(record.clone());
        if !action.is_authorized(&bound).await? {
            return Err(laravel::abort(403));
        }
        if let Some(record) = &record
            && (identifier.is_some() || action.requires_read_identifier)
            && (identifier.is_none()
                || self.source_identifier(context, record).await?.as_deref() != identifier)
        {
            return Err(laravel::Error::new(409, StaleRecord));
        }
        let source = self.get_source();
        let mapping = match binding {
            SourceAction::Create(_, mapping) | SourceAction::Update(_, mapping) => mapping,
            SourceAction::Delete(delete) => {
                let record = record.or_abort(404)?;
                if let Some(before) = &delete.before {
                    before(&bound, record.clone()).await?;
                }
                source.delete.as_ref().or_abort(404)?(bound.clone(), record.clone()).await?;
                if let Some(after) = &delete.after {
                    after(&bound, record).await.map_err(unconfirmed)?;
                }
                return Ok(None);
            }
        };
        let mut data =
            Box::pin(self.source_input(action, context, &bound, operation, origin, input)).await?;
        if let Some(mutate) = &mapping.hooks.mutate_action {
            data = mutate(bound.clone(), super::CreateData::source(data))
                .await?
                .into_values();
        }
        let bound = bound.with_state(data.clone());
        if let Some(before) = &mapping.hooks.before_write {
            before(bound.clone()).await?;
        }
        let saved = match record {
            None => source.create.as_ref().or_abort(404)?(bound.clone(), data).await?,
            Some(record) => {
                source.update.as_ref().or_abort(404)?(bound.clone(), record, data).await?
            }
        };
        if saved.key.is_empty() || key.is_some_and(|key| key != saved.key) {
            return Err(laravel::Error::msg("invalid saved source record key"));
        }
        if let Some(after) = &mapping.hooks.after_write {
            after(bound.with_fresh_record(saved.clone()), saved.clone(), api)
                .await
                .map_err(unconfirmed)?;
        }
        Ok(Some(saved))
    }

    async fn source_input(
        &self,
        action: &Action,
        context: &Context,
        bound: &Context,
        operation: Write,
        origin: SourceInput,
        input: Data,
    ) -> laravel::Result<Data> {
        let api = origin == SourceInput::Api;
        let schema = match action.action_schema() {
            Some(schema) => schema.resolve(bound).await?,
            None => self.get_form(),
        };
        let uses_schema = !api && !schema.components.is_empty();
        let data = if origin != SourceInput::Direct || !uses_schema {
            input
        } else {
            serde_json::from_value(
                Form::new("input")
                    .schema(schema)
                    .action_input(bound, &input)
                    .await?
                    .0,
            )?
        };
        let mut fields = self.declared_source_fields(context, true)?;
        if api {
            fields.restrict(self.source_write_fields(operation));
            fields
                .offered
                .retain(|field| is_json_api_attribute(field.field.name));
        }
        let mut rules = Rules::new();
        let state = bound.clone().with_state(data.clone());
        let mut allowed = BTreeSet::new();
        for field in &fields.offered {
            let name = field.field.name;
            if let Some(case) = &field.case {
                if !case.update_access(bound).await?.allowed() {
                    continue;
                }
                if operation == Write::Create || data.contains_key(name) {
                    rules = rules
                        .field(name, case.resolve_rules(&state).await?)
                        .nullable(name);
                }
                if let Some(value) = data.get(name)
                    && !value.is_null()
                    && let Some(options) = case.option_list()
                {
                    let choices = options.resolve(&state).await?;
                    if !choices
                        .iter()
                        .filter(|choice| !choice.is_disabled())
                        .flat_map(|choice| {
                            choice
                                .options()
                                .unwrap_or_else(|| std::slice::from_ref(choice))
                        })
                        .any(|choice| !choice.is_disabled() && choice.key() == value)
                    {
                        return Err(InvalidInput::new()
                            .with(
                                name,
                                crate::localization::get(
                                    "filament-forms::validation.select.invalid_option",
                                ),
                            )
                            .into());
                    }
                }
            }
            allowed.insert(name);
        }
        if (!uses_schema || self.attributes.is_some())
            && let Some(name) = data.keys().find(|name| !allowed.contains(name.as_str()))
        {
            return Err(InvalidInput::new()
                .with(
                    name,
                    crate::localization::get(
                        "filament-actions::action.validation.unexpected_input",
                    ),
                )
                .into());
        }
        match rules.validate(&data).await {
            Ok(()) => Ok(data),
            Err(ValidationError::Invalid(errors)) => Err(errors.into()),
            Err(ValidationError::Failed(error)) => Err(error),
        }
    }
}
