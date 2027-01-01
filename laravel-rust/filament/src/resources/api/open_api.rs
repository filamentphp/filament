use std::any::TypeId;
use std::collections::BTreeSet;
use std::slice;
use std::sync::Arc;

use laravel::db::Direction;
use laravel::http::StatusCode;
use laravel::model::Model;
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::{
    Api, Endpoint, MEDIA_TYPE, action_path, action_results_path, is_json_api_attribute,
    is_json_api_member,
};
use crate::actions::{Action, Description, Exposed, REQUEST_ID_PATTERN};
use crate::forms::SelectOption;
use crate::props::Prop;
use crate::resources::attribute::Scalar;
use crate::resources::filters::{BaseFilter, Filter, SelectFilter};
use crate::resources::search::MAX_SEARCH_LENGTH;
use crate::resources::{Registration, ResolvedList, Resource, SelectedField};
use crate::tables::summarizers::Settings;
use crate::tables::{Group, PaginationMode};
use crate::{Attribute, Context};

pub(crate) async fn document(
    context: &Context,
    panel: &str,
    resources: &[Registration],
    tenant_domain: Option<&str>,
) -> laravel::Result<Value> {
    let request = context.request();
    // Use the matched template, including the application's configured API prefix.
    let route = request.current_route().expect("matched route");
    let (prefix, _) = route.uri().rsplit_once('/').expect("panel path");

    // Route-model binding keys such as `{organization:slug}` aren't part of parameter names.
    let mut prefix = prefix.replace("{{", "%7B").replace("}}", "%7D");
    for (name, _) in route.params() {
        if let Some(start) = prefix.find(&format!("{{{name}:"))
            && let Some(end) = prefix[start..].find('}')
        {
            prefix.replace_range(start..=start + end, &format!("{{{name}}}"));
        }
    }

    let mut paths = Map::new();
    for resource in resources {
        paths.extend(
            resource
                .definition
                .open_api_paths(context, panel, &prefix)
                .await?,
        );
    }
    let mut document = json!({
        "openapi": "3.1.0",
        "info": {
            "title": format!("{panel} API"),
            "version": "1.0.0",
            "description": format!("Requires an authenticated panel user. Send Accept: {MEDIA_TYPE}."),
        },
        "components": {"schemas": {"Errors": {
            "type": "object", "required": ["errors"],
            "properties": {"errors": {
                "type": "array", "minItems": 1,
                "items": {
                    "type": "object", "required": ["status", "title"],
                    "properties": {
                        "status": {"type": "string"}, "title": {"type": "string"},
                        "detail": {"type": "string"},
                        "source": {"type": "object", "properties": {"parameter": {"type": "string"}}},
                    },
                },
            }},
        }}},
    });
    // Only actions use POST.
    if paths.values().any(|item| item.get("post").is_some()) {
        document["components"]["schemas"]["RejectedAction"] = json!({
            "type": "object", "required": ["errors"],
            "properties": {
                "meta": {
                    "type": "object", "required": ["outcome"],
                    "properties": {"outcome": {"type": "string"}},
                },
                "errors": {
                    "type": "array", "minItems": 1,
                    "items": {
                        "type": "object", "required": ["status"],
                        "properties": {
                            "status": {"type": "string"}, "code": {"type": "string"},
                            "title": {"type": "string"}, "detail": {"type": "string"},
                            "source": {"type": "object", "properties": {"pointer": {"type": "string"}}},
                        },
                    },
                },
            },
        });
    }
    document["paths"] = Value::Object(paths);
    // A tenant domain names the tenant in the host, so declare it as a server variable.
    if let Some(domain) = route.domain().or(tenant_domain) {
        let origin = url::Url::parse(&request.origin())?;
        let port = origin
            .port()
            .map_or_else(String::new, |port| format!(":{port}"));
        let mut server = json!({"url": format!("{}://{domain}{port}", origin.scheme())});
        for (name, _) in domain
            .split('{')
            .skip(1)
            .filter_map(|part| part.split_once('}'))
        {
            let current = route
                .param(name)
                .map_or_else(|| request.host(), str::to_owned);
            server["variables"][name] = json!({"default": current});
        }
        document["servers"] = json!([server]);
    }
    Ok(document)
}

pub(super) async fn paths<M: Model + Serialize, A: Send + Sync + 'static>(
    resource: &Resource<M, A>,
    access: &A,
    context: &Context,
    panel: &str,
    base: &str,
    routes: Vec<(String, Endpoint)>,
) -> laravel::Result<Map<String, Value>> {
    let mut paths = Map::new();
    if !resource.can_view_any(access).await? {
        return Ok(paths);
    }

    let api = &resource.api.as_ref().expect("registered API").settings;
    let slug = &resource.slug;
    let record_fields = || async {
        let only = api.record_fields::<M>()?;
        resource.api_record_fields(access, only.as_deref()).await
    };
    // A nested record's `meta.pivot` carries these values when the caller may view them.
    let mut pivot = Map::new();
    if let Some(attributes) = resource.parent_pivot_attributes() {
        for attribute in attributes.iter() {
            let schema = inferred_schema(Some(attribute), None, context).await?;
            pivot.insert(attribute.name().to_owned(), schema);
        }
    }
    for (path, endpoint) in routes {
        let operation = match endpoint {
            Endpoint::Record => "show".to_owned(),
            Endpoint::List(Some(name)) => format!("lists.{name}"),
            Endpoint::List(None) => "index".to_owned(),
        };
        let read = read_operation(resource, access, context, api, endpoint, &path).await?;
        let mut item = json!({"get": {"operationId": format!("{panel}.{slug}.{operation}")}});
        item["get"]["parameters"] = read.parameters;
        item["get"]["responses"] = responses(
            slug,
            &read.properties,
            read.mode,
            read.grouped,
            resource.version.is_some(),
            &pivot,
        );
        if let Some(summaries) = read.summaries {
            item["get"]["responses"]["200"]["content"][MEDIA_TYPE]["schema"]["properties"]["meta"]
                ["properties"]["summaries"] = summaries;
        }
        paths.insert(path, item);
    }

    for (name, action) in resource.actions.iter() {
        let Some(exposed) = action
            .api
            .as_ref()
            .and_then(|api| api.downcast_ref::<Exposed<M, A>>())
        else {
            continue;
        };
        let description = &exposed.description;
        let stored = || async {
            let properties = properties(api, &record_fields().await?, context).await?;
            Ok::<_, laravel::Error>(json!({
                "type": "object", "properties": properties, "additionalProperties": false,
            }))
        };
        let result = if action.retryable {
            Some(stored().await?)
        } else {
            action_result(description)
        };
        let accepts = action.result_guard.is_some();
        let path = action_path(base, name);
        let request = action_request(action, description, resource.version.is_some());
        let mut item = json!({"post": {
            "operationId": format!("{panel}.{slug}.actions.{name}"),
            "parameters": path_parameters(&path),
            "requestBody": {"required": true, "content": {(MEDIA_TYPE): {"schema": request}}},
        }});
        item["post"]["responses"] = action_responses(result.as_ref(), &["409", "422"], accepts);
        paths.insert(path, item);

        // Accepted work and retryable actions report the readable values they stored.
        if accepts {
            let path = action_results_path(base, name);
            let mut parameters = path_parameters(&path);
            parameters.last_mut().expect("request ID")["schema"] = request_id();
            let mut item = json!({"get": {
                "operationId": format!("{panel}.{slug}.results.{name}"),
                "parameters": parameters,
            }});
            item["get"]["responses"] = action_responses(Some(&stored().await?), &[], false);
            paths.insert(path, item);
        }
    }
    Ok(paths)
}

/// What a read route accepts and returns for the caller.
pub(super) struct ReadOperation {
    properties: Map<String, Value>,
    pub(super) parameters: Value,
    mode: Option<PaginationMode>,
    grouped: bool,
    /// The schema of `meta.summaries` when the list offers summaries.
    summaries: Option<Value>,
}

/// Describes a read route's parameters and attributes for the caller, as the API serves them.
pub(super) async fn read_operation<M: Model + Serialize, A: Send + Sync + 'static>(
    resource: &Resource<M, A>,
    access: &A,
    context: &Context,
    api: &Api<A>,
    endpoint: Endpoint,
    path: &str,
) -> laravel::Result<ReadOperation> {
    let mut summaries = Vec::new();
    let (list, fields) = match endpoint {
        Endpoint::Record => {
            let only = api.record_fields::<M>()?;
            (
                None,
                resource.api_record_fields(access, only.as_deref()).await?,
            )
        }
        Endpoint::List(name) => {
            let mut query = resource.paginate(access).narrowed_by(&api.reads);
            if let Some(name) = name {
                query = query.list(name);
            }
            let layers = query.layers()?;
            let (mut list, mut fields) = query.selection(&layers, Some(&is_json_api_member))?;
            let mode = layers.pagination_mode(access);
            query
                .authorize_fields(&mut list, &mut fields, context, mode, None)
                .await?;
            query
                .resolve_grouping(&layers, &mut list, context, mode)
                .await?;
            query
                .resolve_search(&layers, &mut list, &fields, context, None)
                .await?;
            let (offered, groups) = query
                .offered_summaries(&layers, &fields, &list, mode)
                .await?;
            if !offered.is_empty() {
                let page = layers.has_page_summary(access);
                let all = layers.has_all_table_summary(access, mode);
                for (scope, enabled) in [("all", all), ("page", page), ("groups", groups)] {
                    if enabled {
                        summaries.push((scope, offered.clone()));
                    }
                }
            }
            (Some((list, mode)), fields)
        }
    };
    let properties = properties(api, &fields, context).await?;
    let mode = list.as_ref().map(|(_, mode)| *mode);
    let grouped = list
        .as_ref()
        .is_some_and(|(list, _)| !list.grouping.groups.is_empty());
    let mut parameters = parameters(
        path,
        &resource.slug,
        &properties,
        list,
        |filter| {
            fields
                .iter()
                .find(|field| field.column.field == filter.attribute_name())
                .and_then(|field| filter.input_binding(field.column))
        },
        access,
        context,
    )
    .await?;
    let summaries = (!summaries.is_empty()).then(|| summary_schemas(&mut parameters, &summaries));
    Ok(ReadOperation {
        properties,
        parameters,
        mode,
        grouped,
        summaries,
    })
}

pub(super) async fn properties<M: Model, A>(
    api: &Api<A>,
    fields: &[SelectedField<M>],
    context: &Context,
) -> laravel::Result<Map<String, Value>> {
    let mut properties = Map::new();
    for field in fields {
        let name = field.column.field;
        if is_json_api_attribute(name) {
            let schema = match api.attribute_schemas.get(name) {
                Some((_, schema)) => schema.clone(),
                None => inferred_schema(field.case.as_deref(), field.value_type, context).await?,
            };
            properties.insert(name.to_owned(), schema);
        }
    }
    Ok(properties)
}

/// Describes the `meta.result` of `result_using()`, or `None` without one.
fn action_result(description: &Description) -> Option<Value> {
    description.has_result_using.then(|| {
        description
            .result_schema
            .clone()
            .unwrap_or_else(|| json!({}))
    })
}

pub(super) fn request_id() -> Value {
    json!({"type": "string", "pattern": REQUEST_ID_PATTERN, "not": {"enum": [".", ".."]}})
}

fn action_request(action: &Action, description: &Description, has_read_identifier: bool) -> Value {
    let mut properties = json!({"input": description.input(action)});
    let mut required = vec!["input"];
    if has_read_identifier {
        properties["readIdentifier"] = json!({"type": "string"});
        if action.requires_read_identifier && action.approval.is_none() {
            required.push("readIdentifier");
        }
    }
    if action.retryable {
        properties["requestId"] = request_id();
        required.push("requestId");
    }
    if let Some(approval) = &action.approval {
        properties["approvalId"] = json!({"type": "string", "format": "uuid"});
        if !approval.direct {
            required.push("approvalId");
        }
    }
    let mut meta = json!({
        "type": "object", "required": required, "additionalProperties": false,
        "properties": properties,
    });
    if action.requires_read_identifier && action.approval.as_ref().is_some_and(|rule| rule.direct) {
        meta["anyOf"] = json!([{"required": ["approvalId"]}, {"required": ["readIdentifier"]}]);
    }
    json!({
        "type": "object", "required": ["meta"], "additionalProperties": false,
        "properties": {"meta": meta},
    })
}

fn action_responses(result: Option<&Value>, rejections: &[&str], accepts: bool) -> Value {
    let mut meta = json!({"outcome": {"type": "string"}, "message": {"type": "string"}});
    if let Some(result) = result {
        meta["result"] = result.clone();
    }
    let schema = json!({
        "type": "object", "required": ["meta"],
        "properties": {"meta": {"type": "object", "required": ["outcome"], "properties": meta}},
    });
    let mut responses = json!({"200": {
        "description": "Read meta.outcome before meta.result.",
        "content": {(MEDIA_TYPE): {"schema": schema}},
    }});
    if accepts {
        responses["202"] = json!({
            "description": "Check the request ID for the outcome of background work.",
            "content": {(MEDIA_TYPE): {"schema": {
                "type": "object", "required": ["meta"],
                "properties": {"meta": {
                    "type": "object", "required": ["outcome", "requestId"],
                    "properties": {
                        "outcome": {"type": "string", "const": "accepted"},
                        "requestId": request_id(),
                    },
                }},
            }}},
        });
    }
    let statuses = ["400", "401", "403", "404", "406"]
        .iter()
        .chain(rejections)
        .chain(&["415", "500", "default"]);
    for &status in statuses {
        let component = if status == "500" || rejections.contains(&status) {
            "RejectedAction"
        } else {
            "Errors"
        };
        responses[status] = json!({
            "description": description(status),
            "content": {(MEDIA_TYPE): {"schema": {"$ref": format!("#/components/schemas/{component}")}}},
        });
    }
    responses
}

pub(super) async fn inferred_schema(
    case: Option<&Attribute>,
    value_type: Option<TypeId>,
    context: &Context,
) -> laravel::Result<Value> {
    let mut values: Vec<_> = case
        .and_then(Attribute::option_list)
        .and_then(Prop::value)
        .into_iter()
        .flatten()
        .flat_map(|option| option.options().unwrap_or(slice::from_ref(option)))
        .map(SelectOption::key)
        .cloned()
        .collect();
    let scalar = case
        .and_then(Attribute::value_type)
        .or(value_type)
        .and_then(Scalar::classify);
    let nullable = case
        .and_then(Attribute::is_nullable)
        .or(scalar.map(|(_, nullable)| nullable))
        .unwrap_or(true);
    let mut schema = json!({});
    let kind = scalar
        .map(|(kind, _)| match kind {
            Scalar::String | Scalar::Decimal => "string",
            Scalar::Boolean => "boolean",
            Scalar::Integer => "integer",
            Scalar::Float => "number",
        })
        .or_else(|| {
            if values.is_empty() {
                None
            } else if values.iter().all(Value::is_string) {
                Some("string")
            } else if values.iter().all(|value| value.is_i64() || value.is_u64()) {
                Some("integer")
            } else if values.iter().all(Value::is_boolean) {
                Some("boolean")
            } else {
                None
            }
        });
    if let Some(kind) = kind {
        // Serde JSON also emits null for non-finite floats.
        schema["type"] = if nullable || kind == "number" {
            json!([kind, "null"])
        } else {
            json!(kind)
        };
    }
    if !values.is_empty() {
        if nullable {
            values.push(Value::Null);
        }
        schema["enum"] = Value::Array(values);
    }
    if let Some(description) = case.and_then(|case| case.description.as_ref()) {
        schema["description"] = description.resolve(context).await?.into();
    }
    Ok(schema)
}

fn filter_schema(value_type: TypeId) -> Value {
    macro_rules! integers {
        ($($integer:ty),+) => {$(
            if value_type == TypeId::of::<$integer>() || value_type == TypeId::of::<Option<$integer>>() {
                return json!({"type": "integer", "minimum": <$integer>::MIN, "maximum": <$integer>::MAX});
            }
        )+};
    }
    integers!(i8, i16, i32, i64, u8, u16, u32, u64, usize);
    if value_type == TypeId::of::<bool>() || value_type == TypeId::of::<Option<bool>>() {
        return json!({"type": "string", "pattern": "^(true|false|0|1)$"});
    }
    if [
        TypeId::of::<f32>(),
        TypeId::of::<Option<f32>>(),
        TypeId::of::<f64>(),
        TypeId::of::<Option<f64>>(),
    ]
    .contains(&value_type)
    {
        return json!({"type": "number"});
    }
    json!({"type": "string"})
}

async fn condition_parameters<A>(
    parameters: &mut Vec<Value>,
    filter: &Filter<A>,
    context: &Context,
) -> laravel::Result<()> {
    let name = filter.name();
    if !filter.has_form() {
        parameters.push(json!({
            "name": format!("filter[{name}]"), "in": "query", "schema": {"type": "boolean"},
        }));
        return Ok(());
    }

    let context = context.for_filters();
    let form = filter.resolve_form(&context).await?;
    let rendered = Box::pin(form.render(&context, &format!("filters.{name}"))).await?;
    if let Some(Value::Object(state)) = rendered.props.get("state") {
        for (field, initial) in state.iter().filter(|(field, _)| is_json_api_member(field)) {
            let parameter = format!("filter[{name}][{field}]");
            parameters.push(if initial.is_array() {
                json!({
                    "name": format!("{parameter}[]"), "in": "query", "style": "form", "explode": true,
                    "schema": {"type": "array", "items": {"type": "string"}},
                })
            } else {
                json!({"name": parameter, "in": "query", "schema": {"type": "string"}})
            });
        }
    }
    Ok(())
}

#[expect(
    clippy::too_many_lines,
    reason = "each kind of filter describes its own query parameters"
)]
pub(super) async fn parameters<A>(
    path: &str,
    slug: &str,
    properties: &Map<String, Value>,
    list: Option<(ResolvedList<A>, PaginationMode)>,
    binding: impl Fn(
        &crate::resources::filters::TextFilter<A>,
    ) -> Option<(fn(&Value) -> laravel::Result<laravel::db::Expr>, TypeId)>,
    access: &A,
    context: &Context,
) -> laravel::Result<Value> {
    let mut parameters = path_parameters(path);
    if !properties.is_empty() {
        parameters.push(json!({
            "name": format!("fields[{slug}]"), "in": "query", "style": "form",
            "explode": false, "allowEmptyValue": true,
            "schema": {"type": "array", "items": {"type": "string", "enum": properties.keys().collect::<Vec<_>>() }},
        }));
    }
    let Some((list, mode)) = list else {
        return Ok(Value::Array(parameters));
    };
    for filter in list.filters {
        let name = filter.name();
        if !is_json_api_member(name) {
            continue;
        }
        let mut filter = match filter {
            BaseFilter::QueryBuilder(filter) => {
                parameters.push(json!({
                    "name": format!("filter[{name}]"), "in": "query",
                    "content": {"application/json": {"schema": {"type": "object"}}},
                    "x-constraints": filter.description(),
                }));
                continue;
            }
            BaseFilter::Filter(filter) => {
                condition_parameters(&mut parameters, &filter, context).await?;
                continue;
            }
            BaseFilter::Ternary(_) => {
                parameters.push(json!({
                    "name": format!("filter[{name}]"), "in": "query", "schema": {"type": "boolean"},
                }));
                continue;
            }
            BaseFilter::Text(filter) | BaseFilter::Select(SelectFilter(filter)) => filter,
        };
        let input = binding(&filter);
        let multiple = filter.is_multiple(context).await?;
        // Related records are checked when a caller chooses them, so they aren't listed.
        let schema = if filter.is_relationship() {
            json!({"type": "string"})
        } else if let Some(options) = filter.options(access)? {
            let mut seen = BTreeSet::new();
            let keys: Vec<_> = options
                .iter()
                .map(SelectOption::value)
                .filter(|key| seen.insert(*key))
                .filter(|key| input.is_none_or(|(check, _)| check(&json!(key)).is_ok()))
                .collect();
            if keys.is_empty() {
                continue;
            }
            json!({"type": "string", "enum": keys})
        } else {
            input.map_or_else(
                || json!({"type": "string"}),
                |(_, kind)| filter_schema(kind),
            )
        };
        parameters.push(if multiple {
            json!({"name": format!("filter[{name}][]"), "in": "query", "schema": {"type": "array", "items": schema}})
        } else {
            json!({"name": format!("filter[{name}]"), "in": "query", "schema": schema})
        });
    }
    let search = |name: &str| json!({"name": name, "in": "query", "schema": {"type": "string", "maxLength": MAX_SEARCH_LENGTH}});
    if list.search.enabled {
        parameters.push(search("searchTerm"));
    }
    for name in list.search.individual.keys() {
        if is_json_api_member(name) {
            parameters.push(search(&format!("columnSearches[{name}]")));
        }
    }
    let attributes = properties
        .keys()
        .map(String::as_str)
        .chain(
            list.sortable
                .iter()
                .copied()
                .filter(|name| matches!(*name, "id" | "type")),
        )
        .filter(|name| !list.custom_sorts.iter().any(|(key, _)| key == name));
    let sorts = list
        .custom_sorts
        .iter()
        .map(|(name, _)| *name)
        .chain(attributes)
        .filter(|name| list.sortable.contains(*name));
    if let Some(schema) = order_schema(
        sorts,
        list.sort.map(|field| field.name),
        list.direction,
        false,
    ) {
        parameters.push(json!({"name": "sort", "in": "query", "schema": schema}));
    }
    let groups = list
        .grouping
        .groups
        .iter()
        .map(Group::identifier)
        .filter(|id| id.split('.').all(is_json_api_member));
    if let Some(schema) = order_schema(groups, list.grouping.id, list.grouping.direction, true) {
        parameters
            .push(json!({"name":"groupBy", "in":"query", "allowEmptyValue":true, "schema":schema}));
    }
    page_parameters(&mut parameters, &list.sizes, list.size, mode);
    Ok(Value::Array(parameters))
}

/// The summaries a scope offers, by ID.
type Offered<A> = Vec<(String, Arc<Settings<A>>)>;

/// Adds the `summaries[scope]` parameters before the page parameters, and returns the schema of
/// `meta.summaries`.
fn summary_schemas<A>(parameters: &mut Value, scopes: &[(&str, Offered<A>)]) -> Value {
    let Value::Array(parameters) = parameters else {
        unreachable!("read parameters are an array");
    };
    let position = parameters
        .iter()
        .position(|parameter| {
            parameter["name"]
                .as_str()
                .is_some_and(|name| name.starts_with("page["))
        })
        .unwrap_or(parameters.len());
    let mut values = Map::new();
    for (index, (scope, offered)) in scopes.iter().enumerate() {
        let ids: Vec<_> = offered.iter().map(|(id, _)| id.as_str()).collect();
        parameters.insert(
            position + index,
            json!({
                "name": format!("summaries[{scope}]"), "in": "query", "style": "form",
                "explode": false,
                "schema": {
                    "type": "array", "items": {"type": "string", "enum": ids},
                    "minItems": 1, "uniqueItems": true,
                },
            }),
        );
        for (id, summarizer) in offered {
            values.insert(id.clone(), summarizer.api_schema());
        }
    }
    let object = json!({"type": "object", "properties": values, "additionalProperties": false});
    let mut properties = Map::new();
    for (scope, _) in scopes {
        properties.insert(
            (*scope).to_owned(),
            if *scope == "groups" {
                json!({"type": "array", "items": {
                    "type": "object", "required": ["id", "key", "values"],
                    "properties": {
                        "id": {"type": "string"}, "key": {"type": ["string", "null"]},
                        "values": object,
                    },
                }})
            } else {
                object.clone()
            },
        );
    }
    json!({"type": "object", "properties": properties, "additionalProperties": false})
}

fn order_schema<'a>(
    names: impl Iterator<Item = &'a str>,
    default: Option<&str>,
    direction: Direction,
    clearable: bool,
) -> Option<Value> {
    let mut choices = Vec::new();
    for name in names {
        choices.push(name.to_owned());
        choices.push(format!("-{name}"));
    }
    if choices.is_empty() {
        return None;
    }
    if clearable {
        choices.insert(0, String::new());
    }
    let mut schema = json!({"type": "string", "enum": choices});
    if let Some(name) = default
        && choices.iter().any(|choice| choice == name)
    {
        let prefix = if matches!(direction, Direction::Desc) {
            "-"
        } else {
            ""
        };
        schema["default"] = json!(format!("{prefix}{name}"));
    }
    Some(schema)
}

fn page_parameters(
    parameters: &mut Vec<Value>,
    options: &[u64],
    default_size: u64,
    mode: PaginationMode,
) {
    let mut seen = BTreeSet::new();
    let sizes: Vec<_> = options
        .iter()
        .filter_map(|&size| u32::try_from(size).ok())
        .filter(|size| seen.insert(*size))
        .collect();
    let smallest = sizes.iter().copied().min().map_or(default_size, u64::from);
    let maximum = u64::from(u32::MAX).min(i64::MAX as u64 / smallest);
    parameters.push(if mode == PaginationMode::Cursor {
        json!({"name": "page[cursor]", "in": "query", "schema": {"type": "string", "minLength": 1}})
    } else {
        json!({
            "name": "page[number]", "in": "query",
            "schema": {"type": "integer", "minimum": 1, "maximum": maximum, "default": 1},
        })
    });
    if !sizes.is_empty() {
        let mut schema = json!({"type": "integer", "enum": sizes});
        if let Ok(default) = u32::try_from(default_size) {
            schema["default"] = json!(default);
        }
        parameters.push(json!({"name": "page[size]", "in": "query", "schema": schema}));
    }
}

fn path_parameters(path: &str) -> Vec<Value> {
    path.split('{')
        .skip(1)
        .filter_map(|part| part.split_once('}'))
        .map(|(name, _)| {
            json!({"name": name, "in": "path", "required": true, "schema": {"type": "string"}})
        })
        .collect()
}

pub(super) fn responses(
    slug: &str,
    properties: &Map<String, Value>,
    mode: Option<PaginationMode>,
    grouped: bool,
    versioned: bool,
    pivot: &Map<String, Value>,
) -> Value {
    let mut record = json!({
        "type": "object", "required": ["type", "id", "attributes"],
        "properties": {
            "type": {"type": "string", "const": slug}, "id": {"type": "string"},
            "attributes": {"type": "object", "properties": properties, "additionalProperties": false},
        },
    });
    if grouped || versioned || !pivot.is_empty() {
        let mut meta = json!({"type":"object", "properties":{}});
        if versioned {
            meta["properties"]["readIdentifier"] = json!({"type":"string"});
        }
        if !pivot.is_empty() {
            meta["properties"]["pivot"] =
                json!({"type":"object", "properties":pivot, "additionalProperties":false});
        }
        if grouped {
            meta["properties"]["group"] = json!({
                "type":"object", "required":["id", "key", "title"],
                "properties":{
                    "id":{"type":"string"}, "key":{"type":["string", "null"]},
                    "title":{"type":"string"}, "description":{"type":"string"}
                }
            });
        }
        record["properties"]["meta"] = meta;
    }
    let schema = if let Some(mode) = mode {
        let mut meta = Map::new();
        if mode != PaginationMode::Cursor {
            meta.insert("page".to_owned(), json!({"type": "integer", "minimum": 1}));
        }
        meta.insert(
            "perPage".to_owned(),
            json!({"type": "integer", "minimum": 1}),
        );
        match mode {
            PaginationMode::Default => {
                meta.insert("total".to_owned(), json!({"type": "integer", "minimum": 0}));
            }
            PaginationMode::Simple => {
                meta.insert("hasMore".to_owned(), json!({"type": "boolean"}));
            }
            PaginationMode::Cursor => {
                for name in ["previousCursor", "nextCursor"] {
                    meta.insert(name.to_owned(), json!({"type": ["string", "null"]}));
                }
            }
        }
        json!({
            "type": "object", "required": ["data", "meta"],
            "properties": {
                "data": {"type": "array", "items": record},
                "meta": {
                    "type": "object", "required": meta.keys().collect::<Vec<_>>(),
                    "properties": meta,
                },
            },
        })
    } else {
        json!({"type": "object", "required": ["data"], "properties": {"data": record}})
    };
    let mut responses =
        json!({"200": {"description": "OK", "content": {(MEDIA_TYPE): {"schema": schema}}}});
    for status in ["400", "401", "403", "404", "406", "415", "default"] {
        responses[status] = json!({
            "description": description(status),
            "content": {(MEDIA_TYPE): {"schema": {"$ref": "#/components/schemas/Errors"}}},
        });
    }
    responses
}

fn description(status: &str) -> &'static str {
    // Laravel PHP names 422 as RFC 9110 does.
    if status == "422" {
        return "Unprocessable Content";
    }
    status
        .parse::<StatusCode>()
        .ok()
        .and_then(|status| status.canonical_reason())
        .unwrap_or("Error")
}
