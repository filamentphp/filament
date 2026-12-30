use std::collections::BTreeMap;

use laravel::http::Request;
use serde_json::{Map, Value};

use super::super::search::column_searches;
use super::super::{GroupingRequest, InvalidSelection, invalid_selection, valid_segment};
use crate::panel::is_json;
use crate::tables::Direction;

const INPUTS: [&str; 15] = [
    "key",
    "list",
    "attributes",
    "filters",
    "search",
    "columnSearches",
    "sort",
    "direction",
    "grouping",
    "groupingDirection",
    "page",
    "perPage",
    "cursor",
    "options",
    "optionLabels",
];

const MAX_ATTRIBUTES: usize = 100;

const MAX_TEXT: usize = 255;

/// One validated read from a data source.
#[derive(Debug)]
pub(crate) struct DataRequest {
    pub key: Option<String>,
    pub list: Option<String>,
    pub attributes: Option<Vec<String>>,
    pub filters: Map<String, Value>,
    pub sort: Option<String>,
    pub direction: Direction,
    pub grouping: GroupingRequest,
    pub page: u64,
    pub per_page: Option<u64>,
    pub cursor: Option<String>,
    pub has_options: bool,
    pub option_search: Option<String>,
    pub search: Option<String>,
    pub column_searches: BTreeMap<String, String>,
    pub option_labels: Option<Vec<String>>,
}

impl DataRequest {
    /// Reads a JSON object body, naming the first input it rejects.
    #[expect(
        clippy::too_many_lines,
        reason = "inputs are checked in a fixed order, so every implementation rejects the same one"
    )]
    pub(crate) fn from_request(request: &Request) -> laravel::Result<Self> {
        let body = is_json(request)
            .then(|| serde_json::from_slice::<Value>(request.content()?).ok())
            .flatten();
        let body = match body {
            Some(Value::Object(body)) => body,
            Some(Value::Array(items)) if items.is_empty() => Map::new(),
            _ => return Err(invalid_selection("body")),
        };
        if let Some(name) = body.keys().find(|name| !INPUTS.contains(&name.as_str())) {
            return Err(invalid_selection(name.as_str()));
        }

        let is_lookup = body.contains_key("key");
        let has_options = body.contains_key("options");
        let has_labels = body.contains_key("optionLabels");
        let cursor = match body.get("cursor") {
            None => None,
            Some(Value::String(cursor)) if !is_lookup && !has_options && !has_labels => {
                Some(cursor.clone())
            }
            Some(_) => return Err(invalid_selection("cursor")),
        };
        if usize::from(is_lookup) + usize::from(has_options) + usize::from(has_labels) > 1 {
            return Err(invalid_selection(if is_lookup { "key" } else { "options" }));
        }
        let key = if is_lookup {
            Some(record_key(&body["key"]).ok_or_else(|| invalid_selection("key"))?)
        } else {
            None
        };
        let forbidden: &[&str] = if is_lookup {
            &[
                "list",
                "filters",
                "sort",
                "direction",
                "grouping",
                "groupingDirection",
                "page",
                "perPage",
            ]
        } else if has_options || has_labels {
            &[
                "attributes",
                "filters",
                "sort",
                "direction",
                "grouping",
                "groupingDirection",
                "page",
                "perPage",
            ]
        } else {
            &[]
        };
        if let Some(name) = forbidden.iter().find(|name| body.contains_key(**name)) {
            return Err(invalid_selection(*name));
        }

        let list = match present(&body, "list") {
            None => None,
            Some(Value::String(list)) if valid_segment(list) => Some(list.clone()),
            Some(_) => return Err(invalid_selection("list")),
        };
        let attributes = match present(&body, "attributes") {
            None => None,
            Some(names) => {
                Some(attribute_names(names).ok_or_else(|| invalid_selection("attributes"))?)
            }
        };
        let mut filters = match present(&body, "filters") {
            None => Map::new(),
            Some(Value::Array(items)) if items.is_empty() => Map::new(),
            Some(Value::Object(filters)) => filters.clone(),
            Some(_) => return Err(invalid_selection("filters")),
        };
        // The list validates each value, as a table read does.
        for (name, value) in &mut filters {
            if !filter_value(value) {
                return Err(invalid_selection(format!("filters.{name}")));
            }
        }

        let sort = match present(&body, "sort") {
            None => None,
            Some(Value::String(sort)) => Some(sort.clone()),
            Some(_) => return Err(invalid_selection("sort")),
        };
        let direction = match present(&body, "direction").map(Value::as_str) {
            _ if body.contains_key("direction") && sort.is_none() => {
                return Err(invalid_selection("direction"));
            }
            None | Some(Some("asc")) => Direction::Asc,
            Some(Some("desc")) => Direction::Desc,
            Some(_) => return Err(invalid_selection("direction")),
        };
        let grouping = GroupingRequest::parse(body.get("grouping"), body.get("groupingDirection"))?;
        let mut page =
            number(present(&body, "page"), 1).ok_or_else(|| invalid_selection("page"))?;
        let per_page = match present(&body, "perPage") {
            None => None,
            per_page => Some(number(per_page, 1).ok_or_else(|| invalid_selection("perPage"))?),
        };

        let search = match body.get("search") {
            None => None,
            Some(Value::String(term)) if !is_lookup && !has_options && !has_labels => {
                Some(term.clone())
            }
            _ => return Err(invalid_selection("search")),
        };
        if body.contains_key("columnSearches") && (is_lookup || has_options || has_labels) {
            return Err(invalid_selection("columnSearches"));
        }
        let column_searches = column_searches(body.get("columnSearches"))?;
        let mut option_search = None;
        if has_options {
            let options = match &body["options"] {
                Value::Object(options) => options.clone(),
                Value::Array(items) if items.is_empty() => Map::new(),
                _ => return Err(invalid_selection("options")),
            };
            if options
                .keys()
                .any(|name| name != "search" && name != "page")
            {
                return Err(invalid_selection("options"));
            }
            option_search = match present(&options, "search") {
                None => None,
                Some(Value::String(text)) if text.chars().count() <= MAX_TEXT => Some(text.clone()),
                Some(_) => return Err(invalid_selection("options.search")),
            };
            page = number(present(&options, "page"), 1)
                .ok_or_else(|| invalid_selection("options.page"))?;
        }

        let option_labels = if has_labels {
            let Value::Array(values) = &body["optionLabels"] else {
                return Err(invalid_selection("optionLabels"));
            };
            if values.is_empty() {
                return Err(invalid_selection("optionLabels"));
            }
            let mut labels: Vec<String> = Vec::new();
            for value in values {
                let key = record_key(value).ok_or_else(|| invalid_selection("optionLabels"))?;
                if !labels.contains(&key) {
                    labels.push(key);
                }
            }
            Some(labels)
        } else {
            None
        };

        Ok(Self {
            key,
            list,
            attributes,
            filters,
            sort,
            direction,
            grouping,
            page,
            per_page,
            cursor,
            has_options,
            option_search,
            search,
            column_searches,
            option_labels,
        })
    }

    /// Narrows the offered attributes to the requested ones, in the requested order.
    pub(crate) fn select_attributes(
        &self,
        offered: &[&'static str],
    ) -> laravel::Result<Vec<&'static str>> {
        let Some(requested) = &self.attributes else {
            return Ok(offered.to_vec());
        };
        requested
            .iter()
            .map(|name| {
                offered
                    .iter()
                    .copied()
                    .find(|offered| offered == name)
                    .ok_or_else(|| invalid_selection("attributes"))
            })
            .collect()
    }
}

/// The parameter a `422` response names.
pub(crate) fn rejected(error: &laravel::Error) -> Option<&str> {
    error
        .downcast_ref::<InvalidSelection>()
        .map(|InvalidSelection(parameter)| parameter.as_str())
}

/// An input that is present and not `null`.
fn present<'a>(input: &'a Map<String, Value>, name: &str) -> Option<&'a Value> {
    input.get(name).filter(|value| !value.is_null())
}

fn number(value: Option<&Value>, default: u64) -> Option<u64> {
    value
        .map_or(Some(default), Value::as_u64)
        .filter(|&number| number > 0)
}

fn record_key(value: &Value) -> Option<String> {
    match value {
        Value::String(key) if !key.is_empty() && key.chars().count() <= MAX_TEXT => {
            Some(key.clone())
        }
        Value::Number(number) if number.is_i64() || number.is_u64() => Some(number.to_string()),
        _ => None,
    }
}

/// Whether a value suits one filter: a scalar, or a filter form's fields, each holding a
/// scalar, `null` or, for a multiple select, a list of scalars. Laravel PHP decodes `[]` and
/// `{}` alike, so an empty one reads as an empty form, or an empty list in a form field.
fn filter_value(value: &mut Value) -> bool {
    if value.as_array().is_some_and(Vec::is_empty) {
        *value = Value::Object(Map::new());
    }
    match value {
        Value::Null | Value::Array(_) => false,
        Value::Object(fields) => {
            fields.len() <= MAX_ATTRIBUTES
                && fields.values_mut().all(|field| {
                    if field.as_object().is_some_and(Map::is_empty) {
                        *field = Value::Array(Vec::new());
                    }
                    match field {
                        Value::Array(items) => {
                            items.len() <= MAX_ATTRIBUTES
                                && items
                                    .iter()
                                    .all(|item| !item.is_null() && is_filter_field(item))
                        }
                        field => is_filter_field(field),
                    }
                })
        }
        value => is_filter_field(value),
    }
}

fn is_filter_field(value: &Value) -> bool {
    match value {
        Value::Null | Value::Bool(_) | Value::Number(_) => true,
        Value::String(text) => text.chars().count() <= MAX_TEXT,
        Value::Array(_) | Value::Object(_) => false,
    }
}

fn attribute_names(value: &Value) -> Option<Vec<String>> {
    let Value::Array(names) = value else {
        return None;
    };
    if names.len() > MAX_ATTRIBUTES {
        return None;
    }
    let mut unique = Vec::with_capacity(names.len());
    for name in names {
        let name = name.as_str().filter(|name| is_attribute_name(name))?;
        if unique.iter().any(|seen| seen == name) {
            return None;
        }
        unique.push(name.to_owned());
    }
    Some(unique)
}

/// A field name, optionally after one relationship name, such as `organization.name`.
fn is_attribute_name(name: &str) -> bool {
    let segments: Vec<_> = name.split('.').collect();
    segments.len() <= 2
        && segments.iter().all(|segment| {
            segment
                .bytes()
                .next()
                .is_some_and(|byte| byte.is_ascii_alphabetic() || byte == b'_')
                && segment
                    .bytes()
                    .all(|byte| byte.is_ascii_alphanumeric() || byte == b'_')
        })
}
