pub(crate) mod open_api;
mod source;
#[cfg(feature = "agents")]
pub(crate) mod tools;

use std::any::Any;
use std::collections::{BTreeMap, BTreeSet};
use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::db::Direction;
use laravel::http::{IntoResponse, Json, Request, Response};
use laravel::model::Model;
use laravel::routing::Router;
use laravel::validation::{InvalidInput, Rules, ValidationError};
use laravel_http::routing::parse_params;
use percent_encoding::percent_decode_str;
use serde::Serialize;
use serde_json::{Map, Value};
use url::form_urlencoded;

use super::reads::{Reads, read_builders};
use super::{
    AttributeName, Attributes, IntoAttributeNames, InvalidSelection, Paginate, ReadWithSummaries,
    Record, RequestedSummaries, Resource, ResourceRecord, SelectedField, is_summary_id,
    request_extension, request_user,
};
use crate::actions::{Action, Exposed};
use crate::forms::BoxFuture;
use crate::inspection::Inspector;
use crate::models::TenantOwnership;
use crate::panel::Settings;
use crate::panel::inspection::ResourceExposure;
use crate::persistence::ModelPersistence;
use crate::persistence::model::ColumnBinding;
use crate::tables::ResolveAccess;
use crate::{Context, Schema};

pub(crate) const MEDIA_TYPE: &str = "application/vnd.api+json";

/// The reads and writes a resource exposes over HTTP.
#[derive(Clone)]
pub struct Api<A> {
    pub(super) reads: Reads<A>,
    create: bool,
    update: bool,
    delete: bool,
    create_only: Option<Vec<AttributeName>>,
    update_only: Option<Vec<AttributeName>>,
    attribute_schemas: BTreeMap<&'static str, (AttributeName, Value)>,
}

read_builders!(Api);

impl<A> Api<A> {
    /// Enables record lookups and the default list, if present. Named lists are opt-in.
    #[must_use]
    pub fn new() -> Self {
        Self {
            reads: Reads::new(),
            create: false,
            update: false,
            delete: false,
            create_only: None,
            update_only: None,
            attribute_schemas: BTreeMap::new(),
        }
    }

    /// Exposes the registered `create` action on the collection.
    #[must_use]
    pub fn create(mut self, enabled: bool) -> Self {
        self.create = enabled;
        self
    }

    /// Exposes the registered `edit` action on a single record.
    #[must_use]
    pub fn update(mut self, enabled: bool) -> Self {
        self.update = enabled;
        self
    }

    /// Exposes the registered `delete` action on a single record.
    #[must_use]
    pub fn delete(mut self, enabled: bool) -> Self {
        self.delete = enabled;
        self
    }

    /// Narrows the writable attributes accepted on creation.
    #[must_use]
    pub fn create_only<Kind>(mut self, names: impl IntoAttributeNames<'static, Kind>) -> Self {
        self.create_only = Some(names.into_attribute_names());
        self
    }

    /// Accepts every writable attribute on creation again.
    #[must_use]
    pub fn without_create_only(mut self) -> Self {
        self.create_only = None;
        self
    }

    /// Narrows the writable attributes accepted on update.
    #[must_use]
    pub fn update_only<Kind>(mut self, names: impl IntoAttributeNames<'static, Kind>) -> Self {
        self.update_only = Some(names.into_attribute_names());
        self
    }

    /// Accepts every writable attribute on update again.
    #[must_use]
    pub fn without_update_only(mut self) -> Self {
        self.update_only = None;
        self
    }

    pub(super) fn writes(&self, attributes: bool) -> impl Iterator<Item = Write> {
        [
            (self.create && attributes).then_some(Write::Create),
            (self.update && attributes).then_some(Write::Update),
            self.delete.then_some(Write::Delete),
        ]
        .into_iter()
        .flatten()
    }

    pub(super) fn record_fields<M: ResourceRecord>(
        &self,
    ) -> laravel::Result<Option<Vec<AttributeName>>> {
        if let (Some(only), Some(record)) = (&self.reads.only, &self.reads.record_only) {
            for field in only.iter().chain(record) {
                field.resolve::<M>()?;
            }
        }
        Ok(self.reads.record_fields())
    }

    /// Describes a response attribute in `OpenAPI` without exposing or validating it.
    ///
    /// # Panics
    /// Panics if the JSON Schema isn't an object or a boolean.
    #[must_use]
    pub fn attribute_schema(mut self, name: impl Into<AttributeName>, schema: Value) -> Self {
        assert!(
            schema.is_object() || schema.is_boolean(),
            "invalid attribute schema"
        );
        let name = name.into();
        self.attribute_schemas.insert(name.name, (name, schema));
        self
    }

    /// Restores the inferred schema for an attribute.
    #[must_use]
    pub fn without_attribute_schema(mut self, name: impl Into<AttributeName>) -> Self {
        self.attribute_schemas.remove(name.into().name);
        self
    }

    pub(super) fn routes<M: ResourceRecord>(
        &self,
        base: &str,
        resource: &Resource<M, A>,
    ) -> Vec<(String, Endpoint)> {
        let mut routes = Vec::new();
        if resource.attributes.is_none() {
            return routes;
        }
        if resource.list.is_some() && self.reads.has_default_list() {
            routes.push((base.to_owned(), Endpoint::List(None)));
        }
        if self.reads.record && M::allows_lookup(&resource.query) {
            routes.push((format!("{base}/{{key}}"), Endpoint::Record));
        }
        for &name in &self.reads.lists {
            routes.push((format!("{base}/lists/{name}"), Endpoint::List(Some(name))));
        }
        routes
    }
}

impl<A> Default for Api<A> {
    fn default() -> Self {
        Self::new()
    }
}

impl<A> fmt::Debug for Api<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Api")
            .field("enabled", &self.reads.enabled)
            .field("record", &self.reads.record)
            .field("lists", &self.reads.lists)
            .finish_non_exhaustive()
    }
}

pub trait ApiConfiguration<A> {
    fn configure(self, current: Api<A>) -> Api<A>;
}

impl<A> ApiConfiguration<A> for Api<A> {
    fn configure(self, _: Api<A>) -> Api<A> {
        self
    }
}

impl<A> ApiConfiguration<A> for bool {
    fn configure(self, current: Api<A>) -> Api<A> {
        current.enabled(self)
    }
}

impl<A, F: FnOnce(Api<A>) -> Api<A>> ApiConfiguration<A> for F {
    fn configure(self, current: Api<A>) -> Api<A> {
        self(current.enabled(true))
    }
}

#[derive(Clone, Copy, PartialEq, Eq)]
pub(super) enum Endpoint {
    Record,
    List(Option<&'static str>),
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum Write {
    Create,
    Update,
    Delete,
}

impl Write {
    pub(crate) fn action(self) -> &'static str {
        match self {
            Self::Create => "create",
            Self::Update => "edit",
            Self::Delete => "delete",
        }
    }
}

type Read<M, A> = for<'a> fn(&'a Resource<M, A>, &'a Context, Endpoint) -> BoxFuture<'a, Response>;
type WriteHandler<M, A> =
    for<'a> fn(&'a Resource<M, A>, &'a Context, ResolveAccess<A>, Write) -> BoxFuture<'a, Response>;
type Describe<M, A> = for<'a> fn(
    &'a Resource<M, A>,
    &'a Context,
    &'a str,
    String,
    Vec<(String, Endpoint)>,
) -> BoxFuture<'a, Map<String, Value>>;

// Capture the typed read before registration erases the model and caller. Direct reads
// don't require an authenticated user type or a serializable model at registration.
pub(super) struct Exposure<M: ResourceRecord, A> {
    settings: Api<A>,
    access: ResolveAccess<A>,
    read: Read<M, A>,
    write: WriteHandler<M, A>,
    describe: Describe<M, A>,
}

impl<M: Model, A> Resource<M, A> {
    pub(super) fn api_write_path(&self, action: &Action) -> String {
        let Some(parent) = action.parent_slug(self) else {
            return format!("/{}", self.slug);
        };
        assert!(
            valid_segment(&parent),
            "invalid parent API resource slug [{parent}]"
        );
        format!("/{parent}/{{parent}}/{}", self.slug)
    }

    pub(super) async fn api_record_fields(
        &self,
        access: &A,
        only: Option<&[AttributeName<&str>]>,
    ) -> laravel::Result<Vec<SelectedField<M>>> {
        let mut fields = Attributes::record_fields((self.attributes.as_ref(), None), access, only)?;
        let denied = SelectedField::denied(&fields, None).await?;
        fields.retain(|field| !denied.contains(field.column.field));
        Ok(fields)
    }
}

impl<M: ResourceRecord, A> Resource<M, A> {
    /// The API settings, while the API is enabled.
    pub(super) fn enabled_api(&self) -> Option<&Api<A>> {
        self.api
            .as_ref()
            .map(|api| &api.settings)
            .filter(|api| api.reads.enabled)
    }

    /// The API settings whether or not the API is enabled, which agent tools also use.
    pub(super) fn api_settings(&self) -> &Api<A> {
        match &self.api {
            Some(api) => &api.settings,
            None => self.default_api.get_or_init(|| Box::new(Api::new())),
        }
    }
}

impl<M: Model + Serialize, A: Send + Sync + 'static> Resource<M, A> {
    pub(crate) fn filter_api_result(&self, data: &mut Map<String, Value>) -> laravel::Result<()> {
        let settings = self.api_settings();
        if let Some(only) = settings.record_fields::<M>()? {
            for field in &only {
                field.resolve::<M>()?;
            }
            data.retain(|name, _| only.iter().any(|field| field.name == name));
        }
        data.retain(|name, _| is_json_api_attribute(name));
        Ok(())
    }

    /// Enables, disables or configures the API as the authenticated request user.
    /// A closure adjusts the current settings; an [`Api`] replaces them.
    #[must_use]
    pub fn api(self, api: impl ApiConfiguration<A>) -> Self
    where
        A: Authenticatable,
    {
        self.with_api(
            api,
            super::request_user_access,
            |resource, context, endpoint| {
                Box::pin(async move {
                    let user = request_user(context.request()).await?;
                    resource.read(&user, context, endpoint).await
                })
            },
            |resource, context, panel, base, routes| {
                Box::pin(async move {
                    let user = request_user(context.request()).await?;
                    open_api::paths(resource, &user, context, panel, &base, routes).await
                })
            },
        )
    }

    /// Configures the API using verified access added to the request by middleware.
    /// An authenticated user is still required.
    #[must_use]
    pub fn api_from_extension(self, api: impl ApiConfiguration<A>) -> Self {
        self.with_api(
            api,
            super::request_extension_access,
            |resource, context, endpoint| {
                Box::pin(async move {
                    let access = request_extension(context.request())?;
                    resource.read(access, context, endpoint).await
                })
            },
            |resource, context, panel, base, routes| {
                Box::pin(async move {
                    let access = request_extension(context.request())?;
                    open_api::paths(resource, access, context, panel, &base, routes).await
                })
            },
        )
    }

    fn with_api(
        mut self,
        api: impl ApiConfiguration<A>,
        access: ResolveAccess<A>,
        read: Read<M, A>,
        describe: Describe<M, A>,
    ) -> Self {
        let current = self.api.map_or_default(|api| api.settings);
        #[cfg(feature = "agents")]
        {
            self.agent_tools = Some(tools::Handlers::new());
        }
        self.api = Some(Exposure {
            settings: api.configure(current),
            access,
            read,
            write: |resource, context, resolve, operation| {
                Box::pin(async move {
                    let access = resolve(context).await?;
                    resource.write_for_api(&access, context, operation).await
                })
            },
            describe,
        });
        self
    }
}

impl<M: ResourceRecord, A> Resource<M, A> {
    async fn read(
        &self,
        access: &A,
        context: &Context,
        endpoint: Endpoint,
    ) -> laravel::Result<Response>
    where
        M::Id: std::fmt::Display + serde::de::DeserializeOwned,
        for<'a> Paginate<'a, M, A>: ReadWithSummaries<'a, M::Id>,
        for<'a> super::Find<'a, M, A>: IntoFuture<Output = laravel::Result<Option<Record<M::Id>>>>,
    {
        let request = context.request();
        let key = match endpoint {
            Endpoint::Record => Some(request.route("key").or_abort(404)?),
            Endpoint::List(_) => None,
        };
        let query = request.uri().query().unwrap_or_default();
        let document = self
            .read_document(access, context, endpoint, key, query)
            .await?;
        Ok(Json(document).into_response())
    }

    /// Reads a record by `key`, or a list, from the parameters of an API query string.
    pub(super) async fn read_document(
        &self,
        access: &A,
        context: &Context,
        endpoint: Endpoint,
        key: Option<&str>,
        query: &str,
    ) -> laravel::Result<Value>
    where
        M::Id: std::fmt::Display + serde::de::DeserializeOwned,
        for<'a> Paginate<'a, M, A>: ReadWithSummaries<'a, M::Id>,
        for<'a> super::Find<'a, M, A>: IntoFuture<Output = laravel::Result<Option<Record<M::Id>>>>,
    {
        let api = self.api_settings();
        let list = match endpoint {
            Endpoint::Record => None,
            Endpoint::List(None) => Some(self.paginate(access)),
            Endpoint::List(Some(name)) => Some(self.paginate(access).list(name)),
        };
        let Selection {
            list,
            fields,
            summaries,
        } = selection(list, query, &self.slug)?;

        // Sparse fieldsets must not narrow the attributes available for sorting and filtering.
        let object = |record| self.api_object(record, fields.as_ref());
        if let Some(list) = list {
            let (page, summaries) = list
                .with_context(context)
                .narrowed_by(&api.reads)
                .read_with_summaries(summaries)
                .await
                .map_err(selection_error)?;
            let mut meta = Value::Object(Map::new());
            page.pagination.append_to(&mut meta, page.page, page.size);
            if let Some(summaries) = summaries {
                meta["summaries"] = summaries;
            }
            return Ok(serde_json::to_value(Payload {
                meta: Some(meta),
                data: page
                    .into_items()
                    .into_iter()
                    .map(object)
                    .collect::<Vec<_>>(),
            })?);
        }

        let key = parse_params(
            &[("key".to_owned(), key.or_abort(404)?.to_owned())],
            |error| format!("the `key` route parameter doesn't fit the model key: {error}"),
        )?;
        let lookup = self.api_lookup(access, key)?;
        Ok(serde_json::to_value(Payload {
            data: object(lookup.await?.or_abort(404)?),
            meta: None,
        })?)
    }
}

impl<M: Model + Serialize, A: Send + Sync + 'static> Resource<M, A> {
    pub(crate) async fn save_api_attributes(
        &self,
        access: &A,
        context: &Context,
        action: &Action,
        record: Option<M>,
        input: Map<String, Value>,
    ) -> laravel::Result<M> {
        let mut mapping = self
            .validate_api_attributes(access, context, record.as_ref(), &input)
            .await?;
        if let Some(parent) = action.parent(self, context, context.request().route("parent"))? {
            let owner = context.resource_by_identity::<M, A>(&self.identity)?;
            let resolve = self.api.as_ref().or_abort(404)?.access;
            mapping.parent = Some(Arc::new(move |context, record, operation| {
                let owner = Arc::clone(&owner);
                let parent = parent.clone();
                Box::pin(async move {
                    let access = resolve(&context).await?;
                    let records = crate::actions::ActionRecords {
                        resource: Some(owner.as_ref()),
                        access: &access,
                        context: &context,
                    };
                    parent.lock_for_save(&records, record, operation).await
                })
            }));
        }
        mapping.save_attributes(context, record, input).await
    }

    async fn validate_api_attributes(
        &self,
        access: &A,
        context: &Context,
        record: Option<&M>,
        input: &Map<String, Value>,
    ) -> laravel::Result<ModelPersistence<M>> {
        let mapping = match record {
            None => &self.create_write,
            Some(_) => &self.edit_write,
        };
        let mut mapping = mapping.as_deref().or_abort(404)?.clone();
        let writable: BTreeMap<_, _> = self
            .writable_api_attributes(access, context, record.is_none(), record, Some(input))
            .await?
            .into_iter()
            .map(|attribute| (attribute.name, (attribute.binding, attribute.case)))
            .collect();
        let context = context.for_record(record.cloned());
        let mut unexpected = InvalidInput::new();
        for name in input
            .keys()
            .filter(|name| !writable.contains_key(name.as_str()))
        {
            unexpected.add(
                name,
                crate::localization::get("filament-actions::action.validation.unexpected_input"),
            );
        }
        if !unexpected.errors().is_empty() {
            return Err(unexpected.into());
        }

        let context = context.with_state(input.clone());
        let mut rules = Rules::new();
        for (name, (binding, case)) in writable {
            if let Some(value) = input.get(name) {
                mapping.bind_attribute(name, &binding, value)?;
                if !value.is_null()
                    && let Some(options) = case.as_ref().and_then(|case| case.option_list())
                {
                    let options = options.resolve(&context).await?;
                    if !options
                        .iter()
                        .filter(|option| !option.is_disabled())
                        .flat_map(|option| {
                            option
                                .options()
                                .unwrap_or_else(|| std::slice::from_ref(option))
                        })
                        .any(|option| !option.is_disabled() && option.key() == value)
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
            if let Some(case) = case {
                rules = rules
                    .field(name, case.resolve_rules(&context).await?)
                    .nullable(name);
            }
        }
        match rules.validate(input).await {
            Ok(()) => Ok(mapping),
            Err(ValidationError::Invalid(errors)) => Err(errors.into()),
            Err(ValidationError::Failed(error)) => Err(error),
        }
    }

    /// The declared attributes the caller may write, in declaration order. An update with a
    /// `record` considers only the attributes in `input`.
    pub(super) async fn writable_api_attributes(
        &self,
        access: &A,
        context: &Context,
        creating: bool,
        record: Option<&M>,
        input: Option<&Map<String, Value>>,
    ) -> laravel::Result<Vec<WritableAttribute>> {
        let api = self.api_settings();
        let only = if creating {
            &api.create_only
        } else {
            &api.update_only
        };
        // Resource reads can override the ownership relationship used by persistence.
        let ownership = [
            self.tenant_ownership()?,
            TenantOwnership::<M>::for_model(context)?,
        ];
        let mut declared = Vec::new();
        Attributes::visit_declared::<M>(self.attributes.as_ref(), access, |attribute, name, _| {
            if let Some(binding) = &attribute.binding
                && is_json_api_attribute(name)
                && binding.name() != M::META.key.name()
                && ownership
                    .iter()
                    .flatten()
                    .all(|owner| owner.column != binding.name())
                && (record.is_none() || input.is_none_or(|input| input.contains_key(name)))
                && only
                    .as_ref()
                    .is_none_or(|names| names.iter().any(|item| item.name == name))
            {
                declared.push(WritableAttribute {
                    name: attribute.field.name,
                    field: attribute.field,
                    binding: binding.clone(),
                    case: attribute.case.clone(),
                });
            }
            Ok(())
        })?;
        let context = context.for_record(record.cloned());
        let mut writable = Vec::new();
        for attribute in declared {
            if let Some(case) = &attribute.case
                && !case.update_access(&context).await?.allowed()
            {
                continue;
            }
            writable.push(attribute);
        }
        Ok(writable)
    }
}

impl<M: ResourceRecord, A> Resource<M, A> {
    fn api_lookup<'a>(
        &'a self,
        access: &'a A,
        key: M::Id,
    ) -> laravel::Result<super::Find<'a, M, A>> {
        let mut lookup = self.find(access, key).for_api();
        if let Some(only) = self.api_settings().record_fields::<M>()? {
            lookup = lookup.only(only);
        }
        Ok(lookup)
    }
}

impl<M: Model + Serialize, A: Send + Sync + 'static> Resource<M, A> {
    pub(crate) async fn saved_for_api(
        &self,
        access: &A,
        key: M::Key,
    ) -> laravel::Result<Option<Value>> {
        let saved = self.api_lookup(access, key)?.use_write_connection().await?;
        Ok(saved.map(|record| serde_json::json!(self.api_object(record, None))))
    }
}

impl<M: ResourceRecord, A> Resource<M, A>
where
    M::Id: fmt::Display,
{
    pub(crate) fn api_object(
        &self,
        mut record: Record<M::Id>,
        fields: Option<&BTreeSet<String>>,
    ) -> ResourceObject<'_> {
        record.attributes.retain(|name, _| {
            is_json_api_attribute(name) && fields.is_none_or(|set| set.contains(name))
        });
        let mut meta = Map::new();
        if let Some(identifier) = record.read_identifier {
            meta.insert("readIdentifier".to_owned(), identifier.into());
        }
        if let Some(group) = record.group {
            meta.insert("group".to_owned(), serde_json::json!(group));
        }
        ResourceObject {
            r#type: &self.slug,
            id: record.key.to_string(),
            attributes: record.attributes,
            meta: (!meta.is_empty()).then_some(Value::Object(meta)),
        }
    }
}

#[derive(Serialize)]
pub(crate) struct ResourceObject<'a> {
    r#type: &'a str,
    id: String,
    attributes: Map<String, Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    meta: Option<Value>,
}

#[derive(Serialize)]
struct Payload<T> {
    data: T,
    #[serde(skip_serializing_if = "Option::is_none")]
    meta: Option<Value>,
}

pub(super) struct WritableAttribute {
    name: &'static str,
    #[cfg_attr(
        not(feature = "agents"),
        expect(dead_code, reason = "only agent tools describe the writable fields")
    )]
    field: AttributeName,
    binding: ColumnBinding,
    case: Option<Arc<crate::Attribute>>,
}

pub(crate) trait Definition: Any + fmt::Debug + Send + Sync {
    fn embedded_table<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Schema>;
    fn validate_api(&self, panel: &str);
    fn api_routes(self: Arc<Self>, route: &mut Router, prefix: &str, panel: &Arc<Settings>);
    fn data_routes(self: Arc<Self>, route: &mut Router, prefix: &str, panel: &Arc<Settings>);
    fn open_api_paths<'a>(
        &'a self,
        context: &'a Context,
        panel: &'a str,
        prefix: &str,
    ) -> BoxFuture<'a, Map<String, Value>>;
    fn exposes_api(&self) -> bool;
    /// The names of the agent tools for these operations, each with the tool when the caller
    /// may use it.
    #[cfg(feature = "agents")]
    fn agent_tools<'a>(
        &'a self,
        context: &'a Context,
        operations: &'a [tools::Operation],
    ) -> BoxFuture<'a, tools::Offered>;
    /// Runs an agent tool, returning the API's JSON:API document.
    #[cfg(feature = "agents")]
    fn call_agent_tool<'a>(
        &'a self,
        context: &'a Context,
        tool: &'a tools::Spec,
        arguments: Value,
    ) -> BoxFuture<'a, Value>;
    /// The default agent of the resource's pages.
    #[cfg(feature = "agents")]
    fn agent(&self) -> Option<&crate::agents::RegisteredAgent>;
    fn inspect<'a>(
        &'a self,
        inspector: &'a Inspector,
        exposure: &'a ResourceExposure<'a>,
    ) -> BoxFuture<'a, Map<String, Value>>;
}

trait ApiResource {
    fn validate_source(&self) {}
    fn write_path(&self, action: &Action) -> String;
    fn facts<'a>(
        &'a self,
        inspector: &'a Inspector,
        exposure: &'a ResourceExposure<'a>,
    ) -> BoxFuture<'a, Map<String, Value>>;
    #[cfg(feature = "agents")]
    fn agent_tools<'a>(
        &'a self,
        context: &'a Context,
        operations: &'a [tools::Operation],
    ) -> BoxFuture<'a, tools::Offered>;
    #[cfg(feature = "agents")]
    fn call_agent_tool<'a>(
        &'a self,
        context: &'a Context,
        tool: &'a tools::Spec,
        arguments: Value,
    ) -> BoxFuture<'a, Value>;
}

impl<M: Model, A: 'static> ApiResource for Resource<M, A> {
    fn write_path(&self, action: &Action) -> String {
        self.api_write_path(action)
    }

    fn facts<'a>(
        &'a self,
        inspector: &'a Inspector,
        exposure: &'a ResourceExposure<'a>,
    ) -> BoxFuture<'a, Map<String, Value>> {
        Box::pin(self.inspection_facts(inspector, exposure))
    }

    #[cfg(feature = "agents")]
    fn agent_tools<'a>(
        &'a self,
        context: &'a Context,
        operations: &'a [tools::Operation],
    ) -> BoxFuture<'a, tools::Offered> {
        match self.agent_tool_handlers() {
            Ok(handlers) => (handlers.offer)(self, context, operations),
            Err(error) => Box::pin(async { Err(error) }),
        }
    }

    #[cfg(feature = "agents")]
    fn call_agent_tool<'a>(
        &'a self,
        context: &'a Context,
        tool: &'a tools::Spec,
        arguments: Value,
    ) -> BoxFuture<'a, Value> {
        match self.agent_tool_handlers() {
            Ok(handlers) => (handlers.call)(self, context, tool, arguments),
            Err(error) => Box::pin(async { Err(error) }),
        }
    }
}

impl<M: ResourceRecord, A: 'static> Definition for Resource<M, A>
where
    Self: ApiResource,
{
    fn embedded_table<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Schema> {
        match self.embedded_table {
            Some(resolve) => resolve(self, context),
            None => Box::pin(async { Err(laravel::abort(404)) }),
        }
    }

    fn validate_api(&self, panel: &str) {
        for (name, action) in self.actions.iter() {
            assert!(
                !action.requires_read_identifier || self.version.is_some(),
                "configure read_identifier_using() for [{name}]"
            );
            assert!(
                action.api.is_none() || valid_segment(name),
                "invalid API action name [{name}]"
            );
        }
        self.validate_data_source();
        self.validate_source();
        let Some(api) = self.api.as_ref().filter(|api| api.settings.reads.enabled) else {
            return;
        };
        assert!(valid_segment(panel), "invalid API panel ID [{panel}]");
        assert!(
            valid_segment(&self.slug) && is_json_api_member(&self.slug),
            "invalid API resource slug [{}]",
            self.slug
        );
        for (attribute, _) in api.settings.attribute_schemas.values() {
            attribute
                .resolve::<M>()
                .unwrap_or_else(|error| panic!("{error}"));
        }
        for field in [&api.settings.create_only, &api.settings.update_only]
            .into_iter()
            .flatten()
        {
            for attribute in field {
                attribute
                    .resolve::<M>()
                    .unwrap_or_else(|error| panic!("{error}"));
            }
        }
        for operation in api.settings.writes(self.attributes.is_some()) {
            let registered = match operation {
                Write::Create => self.create_write.is_some(),
                Write::Update => self.edit_write.is_some(),
                Write::Delete => self.delete_write.is_some(),
            };
            let name = operation.action();
            assert!(
                registered,
                "register the prebuilt [{name}] action on [{}]",
                self.slug
            );
            let action = self.actions.definition(name).expect("registered action");
            assert!(
                !action.retryable || action.result_guard.is_some(),
                "retryable actions require authorize_result_using()"
            );
        }
        let mut seen = BTreeSet::new();
        for &name in &api.settings.reads.lists {
            assert!(valid_segment(name), "invalid API list name [{name}]");
            assert!(seen.insert(name), "duplicate API list [{name}]");
            assert!(self.lists.contains_key(name), "unknown API list [{name}]");
        }
    }

    fn data_routes(self: Arc<Self>, route: &mut Router, prefix: &str, panel: &Arc<Settings>) {
        Resource::data_routes(self, route, prefix, panel);
    }

    fn api_routes(self: Arc<Self>, route: &mut Router, prefix: &str, panel: &Arc<Settings>) {
        let Some(api) = self.api.as_ref().filter(|api| api.settings.reads.enabled) else {
            return;
        };
        let read = api.read;
        let base = format!("{prefix}/{}", self.slug);
        for operation in api.settings.writes(self.attributes.is_some()) {
            let name = operation.action();
            let action = self.actions.definition(name).expect("registered action");
            let base = &format!("{prefix}{}", self.write_path(action));
            let record = format!("{base}/{{key}}");
            let resource = Arc::clone(&self);
            let panel = Arc::clone(panel);
            let write = api.write;
            let access = api.access;
            let handle = move |request: Request| async move {
                write(&resource, &Context::new(request, panel), access, operation).await
            };
            if action.result_guard.is_some() {
                route.get(&action_results_path(base, name), handle.clone());
            }
            match operation {
                Write::Create => route.post(base, handle),
                Write::Update => route.patch(&record, handle),
                Write::Delete => route.delete(&record, handle),
            };
        }
        for (name, action) in self.actions.iter() {
            let Some(endpoint) = &action.api else {
                continue;
            };
            let exposed = Arc::clone(endpoint)
                .downcast::<Exposed<M, A>>()
                .expect("registered resource handler");
            let resource = Arc::clone(&self);
            let panel = Arc::clone(panel);
            let action = Arc::clone(action);
            let has_results = action.result_guard.is_some();
            let access = api.access;
            let handle = move |request: Request| async move {
                let context = Context::new(request, panel);
                (exposed.endpoint)(&resource, &context, access, &action).await
            };
            if has_results {
                route.get(&action_results_path(&base, name), handle.clone());
            }
            route.post(&action_path(&base, name), handle);
        }
        for (path, endpoint) in api.settings.routes(&base, &self) {
            let resource = Arc::clone(&self);
            let panel = Arc::clone(panel);
            route.get(&path, move |request: Request| async move {
                read(&resource, &Context::new(request, panel), endpoint).await
            });
        }
    }

    fn open_api_paths<'a>(
        &'a self,
        context: &'a Context,
        panel: &'a str,
        prefix: &str,
    ) -> BoxFuture<'a, Map<String, Value>> {
        if let Some(api) = self.api.as_ref().filter(|api| api.settings.reads.enabled) {
            let base = format!("{prefix}/{}", self.slug);
            let routes = api.settings.routes(&base, self);
            if !routes.is_empty() || self.actions.iter().any(|(_, action)| action.api.is_some()) {
                return (api.describe)(self, context, panel, base, routes);
            }
        }
        Box::pin(async { Ok(Map::new()) })
    }

    fn exposes_api(&self) -> bool {
        self.enabled_api().is_some_and(|api| {
            !api.routes("", self).is_empty()
                || api.writes(self.attributes.is_some()).next().is_some()
                || self.actions.iter().any(|(_, action)| action.api.is_some())
        })
    }

    #[cfg(feature = "agents")]
    fn agent_tools<'a>(
        &'a self,
        context: &'a Context,
        operations: &'a [tools::Operation],
    ) -> BoxFuture<'a, tools::Offered> {
        ApiResource::agent_tools(self, context, operations)
    }

    #[cfg(feature = "agents")]
    fn call_agent_tool<'a>(
        &'a self,
        context: &'a Context,
        tool: &'a tools::Spec,
        arguments: Value,
    ) -> BoxFuture<'a, Value> {
        ApiResource::call_agent_tool(self, context, tool, arguments)
    }

    #[cfg(feature = "agents")]
    fn agent(&self) -> Option<&crate::agents::RegisteredAgent> {
        self.default_agent()
    }

    fn inspect<'a>(
        &'a self,
        inspector: &'a Inspector,
        exposure: &'a ResourceExposure<'a>,
    ) -> BoxFuture<'a, Map<String, Value>> {
        self.facts(inspector, exposure)
    }
}

/// The route template that runs the action `name` on a record.
pub(super) fn action_path(base: &str, name: &str) -> String {
    format!("{base}/{{key}}/actions/{name}")
}

/// The route template that reads a stored result of the action `name`.
pub(super) fn action_results_path(base: &str, name: &str) -> String {
    format!("{base}/actions/{name}/results/{{requestId}}")
}

pub(crate) fn valid_segment(part: &str) -> bool {
    !part.is_empty()
        && part
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'_' | b'-'))
}

pub(crate) fn is_json_api_member(name: &str) -> bool {
    let global = |character: char| character.is_ascii_alphanumeric() || !character.is_ascii();
    name.starts_with(global)
        && name.ends_with(global)
        && name
            .chars()
            .all(|character| global(character) || matches!(character, '-' | '_' | ' '))
}

pub(crate) fn is_json_api_attribute(name: &str) -> bool {
    !matches!(name, "id" | "type") && is_json_api_member(name)
}

struct Selection<'a, M: ResourceRecord, A> {
    list: Option<Paginate<'a, M, A>>,
    fields: Option<BTreeSet<String>>,
    summaries: RequestedSummaries,
}

#[expect(
    clippy::too_many_lines,
    reason = "each query parameter narrows the list in turn"
)]
fn selection<'a, M: ResourceRecord, A>(
    mut list: Option<Paginate<'a, M, A>>,
    query: &str,
    slug: &str,
) -> laravel::Result<Selection<'a, M, A>> {
    // `form_urlencoded` would silently replace invalid UTF-8 in a filter value.
    if percent_decode_str(query).decode_utf8().is_err() {
        return Err(invalid_parameter("query"));
    }

    let fieldset = format!("fields[{slug}]");
    let mut fields = None;
    let mut summaries = RequestedSummaries::new();
    let mut filters = Map::new();
    let mut seen = BTreeSet::new();
    for (name, value) in form_urlencoded::parse(query.as_bytes()) {
        if name.is_empty() {
            return Err(invalid_parameter("query"));
        }
        let invalid = || invalid_parameter(name.as_ref());
        if !name.ends_with("[]") && !seen.insert(name.clone()) {
            return Err(invalid());
        }
        if name == fieldset {
            let mut requested = BTreeSet::new();
            if !value.is_empty() {
                for field in value.split(',') {
                    if !is_json_api_member(field) {
                        return Err(invalid());
                    }
                    requested.insert(field.to_owned());
                }
            }
            fields = Some(requested);
            continue;
        }

        let current = list.take().ok_or_else(invalid)?;
        if name.starts_with("filter[") {
            filter_parameter(&mut filters, &name, value.into_owned())?;
            list = Some(current);
            continue;
        }
        if let Some(scope) = ["all", "page", "groups"]
            .into_iter()
            .find(|scope| name == format!("summaries[{scope}]").as_str())
        {
            let mut ids: Vec<String> = Vec::new();
            for id in value.split(',') {
                if !is_summary_id(id) {
                    return Err(invalid());
                }
                if !ids.iter().any(|other| other == id) {
                    ids.push(id.to_owned());
                }
            }
            summaries.push((scope, ids));
            list = Some(current);
            continue;
        }
        if let Some(field) = name
            .strip_prefix("columnSearches[")
            .and_then(|name| name.strip_suffix(']'))
            .filter(|field| is_json_api_member(field))
        {
            list = Some(current.column_search(field, value.into_owned()));
            continue;
        }
        list = Some(match name.as_ref() {
            "searchTerm" => current.search(value.into_owned()),
            "groupBy" if value.is_empty() => current.grouping(""),
            "sort" | "groupBy" => {
                let (field, direction) = match value.strip_prefix('-') {
                    Some(field) => (field, Direction::Desc),
                    None => (value.as_ref(), Direction::Asc),
                };
                if name == "groupBy" && field.split('.').all(is_json_api_member) {
                    current.grouping(field).grouping_direction(direction)
                } else if name == "sort" && is_json_api_member(field) {
                    current.sort(field).direction(direction)
                } else {
                    return Err(invalid());
                }
            }
            "page[cursor]" => current.cursor(value),
            "page[number]" | "page[size]" => {
                let number = value
                    .parse::<u32>()
                    .ok()
                    .filter(|&number| number > 0 && !value.starts_with('+'))
                    .ok_or_else(invalid)?;
                if name == "page[number]" {
                    current.page(number.into())
                } else {
                    current.per_page(number.into())
                }
            }
            _ => return Err(invalid()),
        });
    }
    let list = list.map(|list| {
        filters
            .into_iter()
            .fold(list, |list, (name, value)| list.filter(name, value))
    });
    Ok(Selection {
        list,
        fields,
        summaries,
    })
}

fn filter_parameter(
    filters: &mut Map<String, Value>,
    name: &str,
    value: String,
) -> laravel::Result<()> {
    let invalid = || invalid_parameter(name);
    let array = name.strip_suffix("[]");
    let filter = array
        .unwrap_or(name)
        .strip_prefix("filter[")
        .and_then(|name| name.strip_suffix(']'))
        .ok_or_else(invalid)?;
    let Some((filter, field)) = filter.split_once("][") else {
        if array.is_some() || !is_json_api_member(filter) || filters.contains_key(filter) {
            return Err(invalid());
        }
        filters.insert(filter.to_owned(), value.into());
        return Ok(());
    };
    if !is_json_api_member(filter) || !is_json_api_member(field) {
        return Err(invalid());
    }
    let fields = filters
        .entry(filter)
        .or_insert_with(|| Value::Object(Map::new()))
        .as_object_mut()
        .ok_or_else(invalid)?;
    if array.is_some() {
        fields
            .entry(field)
            .or_insert_with(|| Value::Array(Vec::new()))
            .as_array_mut()
            .ok_or_else(invalid)?
            .push(value.into());
    } else if fields.insert(field.to_owned(), value.into()).is_some() {
        return Err(invalid());
    }
    Ok(())
}

fn invalid_parameter(parameter: &str) -> laravel::Error {
    laravel::Error::new(400, InvalidSelection(parameter.to_owned()))
}

fn selection_error(error: laravel::Error) -> laravel::Error {
    let Some(InvalidSelection(field)) = error.downcast_ref() else {
        return error;
    };
    if let Some(name) = field.strip_prefix("filters.") {
        return invalid_parameter(&format!("filter[{name}]"));
    }
    if let Some(name) = field.strip_prefix("columnSearches.") {
        return invalid_parameter(&format!("columnSearches[{name}]"));
    }
    if let Some(scope) = field.strip_prefix("summaries.") {
        return invalid_parameter(&format!("summaries[{scope}]"));
    }
    invalid_parameter(match field.as_str() {
        "search" => "searchTerm",
        "grouping" | "groupingDirection" => "groupBy",
        "page" => "page[number]",
        "cursor" => "page[cursor]",
        "perPage" => "page[size]",
        name => name,
    })
}
