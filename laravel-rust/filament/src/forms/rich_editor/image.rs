use std::collections::hash_map::Entry;
use std::collections::{BTreeMap, HashMap, HashSet};
use std::fmt::Write as _;

use laravel_core::html::{decode, escape_into};
use serde_json::{Value, json};

use crate::upload::SaveFile;
use crate::{Context, Upload};

pub(super) fn valid_id(id: &str) -> bool {
    !id.is_empty()
        && id.trim() == id
        && !id.contains(['\u{feff}', '\u{fffd}'])
        && !id.contains(char::is_control)
}

pub(super) fn attributes(source: &Value) -> Option<Value> {
    let id = source["id"].as_str().filter(|id| valid_id(id))?;
    let alt: String = source["alt"]
        .as_str()
        .unwrap_or_default()
        .replace("\r\n", "\n")
        .replace('\r', "\n")
        .replace('\0', "\u{fffd}")
        .chars()
        .take(1000)
        .collect();
    let mut attributes = json!({"id": id, "alt": alt});
    if let Some(width @ 1..=10000) = source["width"].as_u64() {
        attributes["width"] = width.into();
    }
    Some(attributes)
}

/// Visit each distinct image ID in document order, including nested blocks.
pub(super) fn ids(document: &Value) -> Vec<&str> {
    let mut stack = vec![document];
    let mut seen = HashSet::new();
    let mut ids = Vec::new();
    while let Some(node) = stack.pop() {
        if node["type"] == "image"
            && let Some(id) = node["attrs"]["id"].as_str()
            && seen.insert(id)
        {
            ids.push(id);
        }
        if let Some(children) = node["content"].as_array() {
            stack.extend(children.iter().rev());
        }
    }
    ids
}

pub(super) async fn store(
    save: &SaveFile,
    context: &Context,
    mut value: Value,
) -> laravel::Result<Value> {
    let mut stored = HashMap::new();
    if let Value::String(html) = &mut value {
        // Do not reimport canonical HTML: doing so normalizes text and plugin markup.
        let mut remaining = html.as_str();
        let mut output = String::new();
        while let Some((before, after)) = remaining.split_once("<img data-id=\"tmp:") {
            let Some((token, rest)) = after.split_once('"') else {
                break;
            };
            let replacement = match stored.entry(format!("tmp:{}", decode(token))) {
                Entry::Occupied(entry) => entry.into_mut(),
                Entry::Vacant(entry) => {
                    let replacement = store_id(save, context, entry.key()).await?;
                    entry.insert(replacement)
                }
            };
            output.push_str(before);
            output.push_str("<img data-id=\"");
            escape_into(replacement, &mut output);
            output.push('"');
            remaining = rest;
        }
        if !stored.is_empty() {
            output.push_str(remaining);
            *html = output;
        }
    } else if value.is_object() {
        for id in ids(&value).into_iter().filter(|id| id.starts_with("tmp:")) {
            stored.insert(id.to_owned(), store_id(save, context, id).await?);
        }
        if !stored.is_empty() {
            replace(&mut value, &stored);
        }
    }
    Ok(value)
}

async fn store_id(save: &SaveFile, context: &Context, id: &str) -> laravel::Result<String> {
    context.current_upload()?;
    let replacement = save.save(context, id).await?;
    if !valid_id(&replacement) {
        return Err(laravel::Error::msg(
            "save_uploaded_file_attachment_using() must return a valid attachment ID",
        ));
    }
    Ok(replacement)
}

fn replace(node: &mut Value, stored: &HashMap<String, String>) {
    if node["type"] == "image"
        && let Some(id) = node["attrs"]["id"].as_str().and_then(|id| stored.get(id))
    {
        node["attrs"]["id"] = id.clone().into();
    }
    if let Some(children) = node.get_mut("content").and_then(Value::as_array_mut) {
        for child in children {
            replace(child, stored);
        }
    }
}

pub(super) async fn previews(
    upload: &Upload,
    context: &Context,
    document: &Value,
) -> laravel::Result<BTreeMap<String, String>> {
    let mut previews = BTreeMap::new();
    for id in ids(document) {
        match upload.attachment_url(context, id).await {
            Ok(Some(url)) if safe_url(&url) => {
                previews.insert(id.to_owned(), url);
            }
            Ok(_) => {}
            Err(error) if matches!(error.status().as_u16(), 403 | 404 | 422) => {}
            Err(error) => return Err(error),
        }
    }
    Ok(previews)
}

fn safe_url(url: &str) -> bool {
    if url.is_empty()
        || url.starts_with("//")
        || url.contains('\\')
        || url.contains(char::is_control)
        || url.contains(char::is_whitespace)
    {
        return false;
    }
    let prefix = url.split(['/', '?', '#']).next().unwrap_or_default();
    !prefix.contains(':')
        || url.split_once("://").is_some_and(|(scheme, rest)| {
            (scheme.eq_ignore_ascii_case("http") || scheme.eq_ignore_ascii_case("https"))
                && !rest.is_empty()
                && !rest.starts_with(['/', '?', '#'])
        })
}

#[derive(Default)]
pub(super) struct Images {
    pub storage: bool,
    pub previews: BTreeMap<String, String>,
    pub placeholders: HashMap<String, String>,
}

impl Images {
    pub(super) fn render(&mut self, attrs: &Value, sanitize: bool, output: &mut String) {
        let id = attrs["id"].as_str().unwrap_or_default();
        let alt = attrs["alt"].as_str().unwrap_or_default();
        let (key, source) = if self.storage {
            ("data-id", id)
        } else if let Some(url) = self.previews.get(id) {
            ("src", url.as_str())
        } else {
            escape_into(alt, output);
            return;
        };
        let mut html = format!("<img {key}=\"");
        escape_into(source, &mut html);
        html.push_str("\" alt=\"");
        escape_into(alt, &mut html);
        html.push('"');
        if let Some(width) = attrs["width"].as_u64() {
            let _ = write!(html, " width=\"{width}\"");
        }
        html.push('>');
        if sanitize {
            // Only images emitted here may survive sanitizing raw plugin HTML.
            let token = laravel::str::random(32);
            let _ = write!(output, "<img data-image=\"{token}\">");
            self.placeholders.insert(token, html);
        } else {
            output.push_str(&html);
        }
    }
}
