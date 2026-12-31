use laravel::http::{
    HeaderValue, IntoResponse, Json, Next, Request, Response, StatusCode, header, middleware,
};
use laravel_http::error::ErrorInternals;
use laravel_http::errors::Handled;
use serde_json::{Value, json};

use crate::actions::ActionResponse;
use crate::resources::{InvalidSelection, MEDIA_TYPE};

#[middleware]
pub(super) async fn document(request: Request, next: Next) -> Response {
    json_response(next.run(request).await, false)
        .with_header(header::CONTENT_TYPE, "application/json")
        .with_header(header::CACHE_CONTROL, "private, no-store")
}

#[middleware]
pub(super) async fn negotiate(request: Request, next: Next) -> Response {
    let write = request.method() == "PATCH"
        || request.method() == "DELETE"
        || (request.method() == "POST" && request.route("key").is_none());
    let response = if !supported_content_type(&request) {
        Response::default().with_status(StatusCode::UNSUPPORTED_MEDIA_TYPE)
    } else if !acceptable(&request) {
        Response::default().with_status(StatusCode::NOT_ACCEPTABLE)
    } else {
        next.run(request).await
    };
    json_response(response, write).with_header(header::CONTENT_TYPE, MEDIA_TYPE)
}

/// The JSON:API document for an error, as an API response renders it.
#[cfg(feature = "agents")]
pub(crate) fn error_document(error: &laravel::Error, write: bool) -> Value {
    error_body(error.status(), Some(error), write)
}

fn error_body(status: StatusCode, error: Option<&laravel::Error>, write: bool) -> Value {
    let mut body = json!({"errors": [error_object(status, error)]});
    if write {
        body["meta"] =
            json!({"outcome": if status.is_client_error() { "rejected" } else { "unknown" }});
    }
    body
}

fn json_response(mut response: Response, write: bool) -> Response {
    if (response.status().is_client_error() || response.status().is_server_error())
        && response.extensions().get::<ActionResponse>().is_none()
    {
        // Laravel has already reported and rendered the error. Keep its headers and extensions,
        // but never forward the rendered body, which can include debugging information.
        let error = response
            .extensions()
            .get::<Handled>()
            .map(|handled| &*handled.error);
        let body = error_body(response.status(), error, write);
        *response.body_mut() = Json(body).into_response().into_http().into_body();
        for header in [
            header::CONTENT_LENGTH,
            header::CONTENT_ENCODING,
            header::ETAG,
        ] {
            response.headers_mut().remove(header);
        }
    }
    response
        .headers_mut()
        .append(header::VARY, HeaderValue::from_static("Accept"));
    response
}

fn error_object(status: StatusCode, error: Option<&laravel::Error>) -> Value {
    let title = status.canonical_reason().unwrap_or("Error");
    let mut object = json!({"status": status.as_str(), "title": title});
    if let Some(error) = error {
        if status == StatusCode::BAD_REQUEST
            && let Some(InvalidSelection(parameter)) = error.downcast_ref()
        {
            object["title"] = json!(crate::localization::get(
                "filament-panels::resources/validation.invalid_selection"
            ));
            object["source"] = json!({"parameter": parameter});
        } else if status == StatusCode::FORBIDDEN && error.status() == status && error.is_abort() {
            // `Access::deny` uses an HTTP abort. Context added to an error is for developers.
            let message = error.without_context().to_string();
            if !message.is_empty() && message != title && message != "This action is unauthorized."
            {
                object["detail"] = Value::String(message);
            }
        }
    }
    object
}

fn supported_content_type(request: &Request) -> bool {
    request
        .headers()
        .get_all(header::CONTENT_TYPE)
        .iter()
        .all(|value| {
            let mut parts = split(value.to_str().unwrap_or_default(), ';');
            let kind = parts.next().unwrap_or_default();
            !kind.eq_ignore_ascii_case(MEDIA_TYPE) || supported_parameters(parts, false)
        })
}

fn acceptable(request: &Request) -> bool {
    if !request.headers().contains_key(header::ACCEPT) {
        return true;
    }

    // Laravel's `acceptable_types()` drops parameters and zero weights. A more specific
    // exclusion overrides a wildcard, and an unsupported JSON:API offer needs a valid alternative.
    let mut vendor = None;
    let mut application = None;
    let mut wildcard = false;
    for header in request.headers().get_all(header::ACCEPT) {
        for range in split(header.to_str().unwrap_or_default(), ',') {
            let mut parts = split(range, ';');
            let kind = parts.next().unwrap_or_default();
            if kind.eq_ignore_ascii_case(MEDIA_TYPE) {
                *vendor.get_or_insert(false) |= supported_parameters(parts, true);
            } else if kind.eq_ignore_ascii_case("application/*") {
                *application.get_or_insert(false) |= supported_parameters(parts, true);
            } else if kind == "*/*" {
                wildcard |= supported_parameters(parts, true);
            }
        }
    }
    vendor.or(application).unwrap_or(wildcard)
}

fn supported_parameters<'a>(parts: impl Iterator<Item = &'a str>, accept: bool) -> bool {
    let mut profile = false;
    let mut quality = false;
    for part in parts {
        let Some((name, value)) = part.split_once('=') else {
            return false;
        };
        let value = value.trim();
        if !profile && name.trim().eq_ignore_ascii_case("profile") {
            let Some(uris) = value
                .strip_prefix('"')
                .and_then(|text| text.strip_suffix('"'))
            else {
                return false;
            };
            if uris.is_empty() || uris.contains('"') {
                return false;
            }
            profile = true;
        } else if accept && !quality && name.trim().eq_ignore_ascii_case("q") {
            let (whole, fraction) = value.split_once('.').unwrap_or((value, ""));
            if fraction.len() > 3 || !fraction.bytes().all(|digit| digit.is_ascii_digit()) {
                return false;
            }
            let nonzero = fraction.bytes().any(|digit| digit != b'0');
            if !matches!((whole, nonzero), ("1", false) | ("0", true)) {
                return false;
            }
            quality = true;
        } else {
            return false;
        }
    }
    true
}

// Commas and semicolons inside quoted profile and extension URIs aren't delimiters.
fn split(value: &str, delimiter: char) -> impl Iterator<Item = &str> {
    let mut quoted = false;
    let mut escaped = false;
    value
        .split(move |character| {
            if escaped {
                escaped = false;
            } else if quoted && character == '\\' {
                escaped = true;
            } else if character == '"' {
                quoted = !quoted;
            }
            !quoted && character == delimiter
        })
        .map(str::trim)
}
