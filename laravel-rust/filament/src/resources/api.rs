pub(crate) mod open_api;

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
use percent_encoding::percent_decode_str;
use serde::Serialize;
use serde_json::{Map, Value};
use url::form_urlencoded;

use super::{
    AttributeName, IntoAttributeNames, InvalidSelection, Paginate, Record, RecordList, Resource,
    request_extension, request_user,
};
use crate::actions::Exposed;
use crate::forms::BoxFuture;
use crate::inspection::Inspector;
use crate::panel::Settings;
use crate::panel::inspection::ResourceExposure;
use crate::tables::ResolveAccess;
use crate::{Context, Schema};

pub(crate) const MEDIA_TYPE: &str = "application/vnd.api+json";

type ListModifier<A> = Arc<dyn Fn(&A, RecordList<A>) -> RecordList<A> + Send + Sync>;

/// The record and list reads a resource exposes over HTTP.
#[derive(Clone)]
pub struct Api<A> {
    enabled: bool,
    record: bool,
    record_only: Option<Vec<AttributeName>>,
    default_list: DefaultList<A>,
    lists: Vec<&'static str>,
    list_modifiers: BTreeMap<&'static str, ListModifier<A>>,
    pub(super) only: Option<Vec<AttributeName>>,
    attribute_schemas: BTreeMap<&'static str, (AttributeName, Value)>,
}

impl<A> Api<A> {
    /// Enables record lookups and the default list, if present. Named lists are opt-in.
    #[must_use]
    pub fn new() -> Self {
        Self {
            enabled: true,
            record: true,
            record_only: None,
            default_list: DefaultList::Enabled(true),
            lists: Vec::new(),
            list_modifiers: BTreeMap::new(),
            only: None,
            attribute_schemas: BTreeMap::new(),
        }
    }

    /// Enables or disables all routes without changing their settings.
    #[must_use]
    pub fn enabled(mut self, condition: bool) -> Self {
        self.enabled = condition;
        self
    }

    /// Enables or disables lookup by primary key.
    #[must_use]
    pub fn record(mut self, condition: bool) -> Self {
        self.record = condition;
        self
    }

    /// Further limits lookups by primary key without affecting lists.
    #[must_use]
    pub fn record_only<Kind>(mut self, names: impl IntoAttributeNames<'static, Kind>) -> Self {
        self.record_only = Some(names.into_attribute_names());
        self
    }

    /// Restores the attributes allowed by the resource and API for lookups.
    #[must_use]
    pub fn without_record_only(mut self) -> Self {
        self.record_only = None;
        self
    }

    pub(super) fn record_fields<M: Model>(&self) -> laravel::Result<Option<Vec<AttributeName>>> {
        let (Some(only), Some(record)) = (&self.only, &self.record_only) else {
            return Ok(self.record_only.as_ref().or(self.only.as_ref()).cloned());
        };
        for field in only.iter().chain(record) {
            field.resolve::<M>()?;
        }
        Ok(Some(
            only.iter()
                .copied()
                .filter(|field| record.iter().any(|requested| requested.name == field.name))
                .collect(),
        ))
    }

    /// Customizes the default list with fixed settings or a callback receiving the caller
    /// and a fresh list. A boolean clears the override and enables or disables the route.
    #[must_use]
    pub fn default_list(mut self, list: impl Into<DefaultList<A>>) -> Self {
        self.default_list = list.into();
        self
    }

    /// Replaces the named lists available over HTTP.
    #[must_use]
    pub fn lists(mut self, lists: impl IntoIterator<Item = &'static str>) -> Self {
        self.lists = lists.into_iter().collect();
        self
    }

    /// Configures a named list each time its route is read or described, without publishing it.
    #[must_use]
    pub fn modify_list_using(
        mut self,
        name: &'static str,
        modify: impl Fn(&A, RecordList<A>) -> RecordList<A> + Send + Sync + 'static,
    ) -> Self {
        self.list_modifiers.insert(name, Arc::new(modify));
        self
    }

    /// Restores a named list's settings without changing its route.
    #[must_use]
    pub fn without_modify_list_using(mut self, name: &str) -> Self {
        self.list_modifiers.remove(name);
        self
    }

    pub(super) fn list_settings(
        &self,
        access: &A,
        name: Option<&str>,
    ) -> Option<Arc<RecordList<A>>> {
        let modify = match name {
            Some(name) => self.list_modifiers.get(name)?,
            None => match &self.default_list {
                DefaultList::Enabled(_) => return None,
                DefaultList::Custom(list) => return Some(Arc::clone(list)),
                DefaultList::Using(modify) => modify,
            },
        };
        Some(Arc::new(modify(access, RecordList::new())))
    }

    /// Limits both lookups and lists to these readable fields or model columns.
    #[must_use]
    pub fn only<Kind>(mut self, names: impl IntoAttributeNames<'static, Kind>) -> Self {
        self.only = Some(names.into_attribute_names());
        self
    }

    /// Restores the attributes allowed by the resource and list.
    #[must_use]
    pub fn without_only(mut self) -> Self {
        self.only = None;
        self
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

    /// Whether a callback adjusts the named list's route, or the default list's for `None`.
    pub(super) fn has_list_modifier(&self, name: Option<&str>) -> bool {
        match name {
            Some(name) => self.list_modifiers.contains_key(name),
            None => matches!(self.default_list, DefaultList::Using(_)),
        }
    }

    /// The fields that a list route's fixed settings narrow its response to, if any.
    pub(super) fn route_only(&self, name: Option<&str>) -> Option<&[AttributeName]> {
        match (name, &self.default_list) {
            (None, DefaultList::Custom(list)) => list.only.as_deref(),
            _ => None,
        }
    }

    pub(super) fn routes(&self, base: &str, has_list: bool) -> Vec<(String, Endpoint)> {
        let mut routes = Vec::new();
        if has_list && !matches!(self.default_list, DefaultList::Enabled(false)) {
            routes.push((base.to_owned(), Endpoint::List(None)));
        }
        if self.record {
            routes.push((format!("{base}/{{key}}"), Endpoint::Record));
        }
        for &name in &self.lists {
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
            .field("enabled", &self.enabled)
            .field("record", &self.record)
            .field("lists", &self.lists)
            .finish_non_exhaustive()
    }
}

#[derive(Clone)]
pub enum DefaultList<A> {
    Enabled(bool),
    Custom(Arc<RecordList<A>>),
    Using(ListModifier<A>),
}

impl<A: fmt::Debug> fmt::Debug for DefaultList<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Enabled(enabled) => formatter.debug_tuple("Enabled").field(enabled).finish(),
            Self::Custom(list) => formatter.debug_tuple("Custom").field(list).finish(),
            Self::Using(_) => formatter.write_str("Using(..)"),
        }
    }
}

impl<A> From<bool> for DefaultList<A> {
    fn from(enabled: bool) -> Self {
        Self::Enabled(enabled)
    }
}

impl<A> From<RecordList<A>> for DefaultList<A> {
    fn from(list: RecordList<A>) -> Self {
        Self::Custom(Arc::new(list))
    }
}

impl<A, F: Fn(&A, RecordList<A>) -> RecordList<A> + Send + Sync + 'static> From<F>
    for DefaultList<A>
{
    fn from(modify: F) -> Self {
        Self::Using(Arc::new(modify))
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

type Read<M, A> = for<'a> fn(&'a Resource<M, A>, &'a Context, Endpoint) -> BoxFuture<'a, Response>;
type Describe<M, A> = for<'a> fn(
    &'a Resource<M, A>,
    &'a Context,
    &'a str,
    String,
    Vec<(String, Endpoint)>,
) -> BoxFuture<'a, Map<String, Value>>;

// Capture the typed read before registration erases the model and caller. Direct reads
// don't require an authenticated user type or a serializable model at registration.
pub(super) struct Exposure<M: Model, A> {
    settings: Api<A>,
    access: ResolveAccess<A>,
    read: Read<M, A>,
    describe: Describe<M, A>,
}

impl<M: Model, A> Resource<M, A> {
    /// The API settings, while the API is enabled.
    pub(super) fn enabled_api(&self) -> Option<&Api<A>> {
        self.api
            .as_ref()
            .map(|api| &api.settings)
            .filter(|api| api.enabled)
    }
}

impl<M: Model + Serialize, A: Send + Sync + 'static> Resource<M, A> {
    pub(crate) fn filter_api_result(&self, data: &mut Map<String, Value>) -> laravel::Result<()> {
        let settings = &self.api.as_ref().expect("registered API").settings;
        if let Some(only) = settings.record_fields::<M>()? {
            for field in &only {
                field.resolve::<M>()?;
            }
            data.retain(|name, _| only.iter().any(|field| field.name == name));
        }
        data.retain(|name, _| is_json_api_attribute(name));
        Ok(())
    }

    /// Enables, disables or configures HTTP reads as the authenticated request user.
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

    /// Configures HTTP reads using verified access added to the request by middleware.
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
        self.api = Some(Exposure {
            settings: api.configure(current),
            access,
            read,
            describe,
        });
        self
    }

    async fn read(
        &self,
        access: &A,
        context: &Context,
        endpoint: Endpoint,
    ) -> laravel::Result<Response> {
        let request = context.request();
        let api = &self.api.as_ref().expect("registered API").settings;
        let query = request.uri().query().unwrap_or_default();
        let list = match endpoint {
            Endpoint::Record => None,
            Endpoint::List(None) => Some(self.paginate(access)),
            Endpoint::List(Some(name)) => Some(self.paginate(access).list(name)),
        };
        let Selection { list, fields } = selection(list, query, &self.slug)?;

        // Sparse fieldsets must not narrow the attributes available for sorting and filtering.
        let object = |mut record: Record<M::Key>| {
            record.attributes.retain(|name, _| {
                is_json_api_attribute(name) && fields.as_ref().is_none_or(|set| set.contains(name))
            });
            ResourceObject {
                r#type: &self.slug,
                id: record.key.to_string(),
                attributes: record.attributes,
                meta: record
                    .read_identifier
                    .map(|identifier| serde_json::json!({"readIdentifier": identifier})),
            }
        };
        if let Some(list) = list {
            let page = list
                .with_context(context, false)
                .for_api(api)
                .await
                .map_err(selection_error)?
                .map(object);
            return Ok(Json(Payload {
                data: page.items(),
                meta: Some(Meta {
                    page: page.current_page(),
                    per_page: page.per_page(),
                    total: page.total(),
                }),
            })
            .into_response());
        }

        let mut lookup = self.find(access, request.route_as("key")?).for_api();
        if let Some(only) = api.record_fields::<M>()? {
            lookup = lookup.only(only);
        }
        Ok(Json(Payload {
            data: object(lookup.await?.or_abort(404)?),
            meta: None,
        })
        .into_response())
    }
}

#[derive(Serialize)]
struct ResourceObject<'a> {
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
    meta: Option<Meta>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Meta {
    page: u64,
    per_page: u64,
    total: u64,
}

pub(crate) trait Definition: Any + fmt::Debug + Send + Sync {
    fn embedded_table<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Schema>;
    fn validate_api(&self, panel: &str);
    fn api_routes(self: Arc<Self>, route: &mut Router, prefix: &str, panel: &Arc<Settings>);
    fn open_api_paths<'a>(
        &'a self,
        context: &'a Context,
        panel: &'a str,
        prefix: &str,
    ) -> BoxFuture<'a, Map<String, Value>>;
    fn exposes_api(&self) -> bool;
    fn inspect<'a>(
        &'a self,
        inspector: &'a Inspector,
        exposure: &'a ResourceExposure<'a>,
    ) -> BoxFuture<'a, Map<String, Value>>;
}

impl<M: Model, A: 'static> Definition for Resource<M, A> {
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
        let Some(api) = self.api.as_ref().filter(|api| api.settings.enabled) else {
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
        let mut seen = BTreeSet::new();
        for &name in &api.settings.lists {
            assert!(valid_segment(name), "invalid API list name [{name}]");
            assert!(seen.insert(name), "duplicate API list [{name}]");
            assert!(self.lists.contains_key(name), "unknown API list [{name}]");
        }
    }

    fn api_routes(self: Arc<Self>, route: &mut Router, prefix: &str, panel: &Arc<Settings>) {
        let Some(api) = self.api.as_ref().filter(|api| api.settings.enabled) else {
            return;
        };
        let read = api.read;
        let base = format!("{prefix}/{}", self.slug);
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
        for (path, endpoint) in api.settings.routes(&base, self.list.is_some()) {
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
        if let Some(api) = self.api.as_ref().filter(|api| api.settings.enabled) {
            let base = format!("{prefix}/{}", self.slug);
            let routes = api.settings.routes(&base, self.list.is_some());
            if !routes.is_empty() || self.actions.iter().any(|(_, action)| action.api.is_some()) {
                return (api.describe)(self, context, panel, base, routes);
            }
        }
        Box::pin(async { Ok(Map::new()) })
    }

    fn exposes_api(&self) -> bool {
        self.enabled_api().is_some()
    }

    fn inspect<'a>(
        &'a self,
        inspector: &'a Inspector,
        exposure: &'a ResourceExposure<'a>,
    ) -> BoxFuture<'a, Map<String, Value>> {
        Box::pin(self.inspection_facts(inspector, exposure))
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

struct Selection<'a, M: Model, A> {
    list: Option<Paginate<'a, M, A>>,
    fields: Option<BTreeSet<String>>,
}

fn selection<'a, M: Model, A>(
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
        list = Some(match name.as_ref() {
            "sort" => {
                let (field, direction) = match value.strip_prefix('-') {
                    Some(field) => (field, Direction::Desc),
                    None => (value.as_ref(), Direction::Asc),
                };
                if !is_json_api_member(field) {
                    return Err(invalid());
                }
                current.sort(field).direction(direction)
            }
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
    Ok(Selection { list, fields })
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
    invalid_parameter(match field.as_str() {
        "page" => "page[number]",
        "perPage" => "page[size]",
        name => name,
    })
}
