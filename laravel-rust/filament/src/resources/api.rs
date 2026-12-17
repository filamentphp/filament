use std::any::Any;
use std::collections::BTreeSet;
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
    AttributeName, IntoAttributeNames, InvalidSelection, Paginate, Record, Resource,
    request_extension, request_user,
};
use crate::forms::BoxFuture;

/// The record and list reads a resource exposes over HTTP.
#[derive(Clone, Debug)]
pub struct Api {
    enabled: bool,
    record: bool,
    default_list: bool,
    lists: Vec<&'static str>,
    only: Option<Vec<AttributeName>>,
}

impl Api {
    /// Enables record lookups and the default list, if present. Named lists are opt-in.
    #[must_use]
    pub fn new() -> Self {
        Self {
            enabled: true,
            record: true,
            default_list: true,
            lists: Vec::new(),
            only: None,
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

    /// Enables or disables the default list independently of named lists.
    #[must_use]
    pub fn default_list(mut self, condition: bool) -> Self {
        self.default_list = condition;
        self
    }

    /// Replaces the named lists available over HTTP.
    #[must_use]
    pub fn lists(mut self, lists: impl IntoIterator<Item = &'static str>) -> Self {
        self.lists = lists.into_iter().collect();
        self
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
}

impl Default for Api {
    fn default() -> Self {
        Self::new()
    }
}

pub trait ApiConfiguration {
    fn configure(self, current: Api) -> Api;
}

impl ApiConfiguration for Api {
    fn configure(self, _: Api) -> Api {
        self
    }
}

impl ApiConfiguration for bool {
    fn configure(self, current: Api) -> Api {
        current.enabled(self)
    }
}

impl<F: FnOnce(Api) -> Api> ApiConfiguration for F {
    fn configure(self, current: Api) -> Api {
        self(current.enabled(true))
    }
}

#[derive(Clone, Copy)]
enum Endpoint {
    Record,
    List(Option<&'static str>),
}

type Read<M, A> = for<'a> fn(&'a Resource<M, A>, &'a Request, Endpoint) -> BoxFuture<'a, Response>;

// Capture the typed read before registration erases the model and caller. Direct reads
// don't require an authenticated user type or a serializable model at registration.
pub(super) struct Exposure<M: Model, A> {
    settings: Api,
    read: Read<M, A>,
}

impl<M: Model + Serialize, A: Send + Sync + 'static> Resource<M, A> {
    /// Enables, disables or configures HTTP reads as the authenticated request user.
    /// A closure adjusts the current settings; an [`Api`] replaces them.
    #[must_use]
    pub fn api(self, api: impl ApiConfiguration) -> Self
    where
        A: Authenticatable,
    {
        self.with_api(api, |resource, request, endpoint| {
            Box::pin(async move {
                let user = request_user(request).await?;
                resource.read(&user, request, endpoint).await
            })
        })
    }

    /// Configures HTTP reads using verified access added to the request by middleware.
    /// An authenticated user is still required.
    #[must_use]
    pub fn api_from_extension(self, api: impl ApiConfiguration) -> Self {
        self.with_api(api, |resource, request, endpoint| {
            Box::pin(async move {
                let access = request_extension(request)?;
                resource.read(access, request, endpoint).await
            })
        })
    }

    fn with_api(mut self, api: impl ApiConfiguration, read: Read<M, A>) -> Self {
        let current = self.api.map_or_default(|api| api.settings);
        self.api = Some(Exposure {
            settings: api.configure(current),
            read,
        });
        self
    }

    async fn read(
        &self,
        access: &A,
        request: &Request,
        endpoint: Endpoint,
    ) -> laravel::Result<Response> {
        let only = &self.api.as_ref().expect("registered API").settings.only;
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
            }
        };
        if let Some(list) = list {
            let page = list
                .for_api(only.as_deref())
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

        let mut lookup = self.find(access, request.route_as("key")?);
        if let Some(only) = only {
            lookup = lookup.only(only.clone());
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
    fn validate_api(&self, panel: &str);
    fn api_routes(self: Arc<Self>, route: &mut Router, panel: &str);
}

impl<M: Model, A: 'static> Definition for Resource<M, A> {
    fn validate_api(&self, panel: &str) {
        let Some(api) = self.api.as_ref().filter(|api| api.settings.enabled) else {
            return;
        };
        let valid = |part: &str| {
            !part.is_empty()
                && part
                    .bytes()
                    .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'_' | b'-'))
        };
        assert!(valid(panel), "invalid API panel ID [{panel}]");
        assert!(
            valid(&self.slug) && is_json_api_member(&self.slug),
            "invalid API resource slug [{}]",
            self.slug
        );
        let mut seen = BTreeSet::new();
        for &name in &api.settings.lists {
            assert!(valid(name), "invalid API list name [{name}]");
            assert!(seen.insert(name), "duplicate API list [{name}]");
            assert!(self.lists.contains_key(name), "unknown API list [{name}]");
        }
    }

    fn api_routes(self: Arc<Self>, route: &mut Router, panel: &str) {
        let Some(api) = self.api.as_ref().filter(|api| api.settings.enabled) else {
            return;
        };
        let read = api.read;
        let mut register = |path: &str, endpoint| {
            let resource = Arc::clone(&self);
            route.get(path, move |request: Request| async move {
                read(&resource, &request, endpoint).await
            });
        };
        let base = format!("/{panel}/{}", self.slug);
        if api.settings.record {
            register(&format!("{base}/{{key}}"), Endpoint::Record);
        }
        if api.settings.default_list && self.list.is_some() {
            register(&base, Endpoint::List(None));
        }
        for &name in &api.settings.lists {
            register(&format!("{base}/lists/{name}"), Endpoint::List(Some(name)));
        }
    }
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
    let mut seen = BTreeSet::new();
    for (name, value) in form_urlencoded::parse(query.as_bytes()) {
        if name.is_empty() {
            return Err(invalid_parameter("query"));
        }
        let invalid = || invalid_parameter(name.as_ref());
        if !seen.insert(name.clone()) {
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
        if let Some(filter) = name
            .strip_prefix("filter[")
            .and_then(|name| name.strip_suffix(']'))
            .filter(|name| is_json_api_member(name))
        {
            list = Some(current.filter(filter, value.into_owned()));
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
    Ok(Selection { list, fields })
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
