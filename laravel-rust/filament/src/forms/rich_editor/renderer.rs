use std::fmt::Write as _;

use laravel_core::html::escape_into;
use serde::Deserialize;
use serde_json::{Deserializer, Value, json};

use super::{RichContent, html};
use crate::HtmlString;
use crate::props::Prop;

pub(super) const MAX_DEPTH: usize = 100;
pub(super) const TRIM_CHARACTERS: [char; 6] = [' ', '\t', '\r', '\n', '\x0b', '\0'];

pub(super) const MARKS: [(&str, &str); 6] = [
    ("link", "a"),
    ("bold", "strong"),
    ("italic", "em"),
    ("underline", "u"),
    ("strike", "s"),
    ("code", "code"),
];
pub(super) const BLOCKS: [(&str, &str); 7] = [
    ("paragraph", "p"),
    ("blockquote", "blockquote"),
    ("bulletList", "ul"),
    ("orderedList", "ol"),
    ("listItem", "li"),
    ("codeBlock", "pre"),
    ("horizontalRule", "hr"),
];

/// Renders only supported nodes, marks and attributes from untrusted HTML or a `TipTap` document.
#[derive(Clone, Debug, Default)]
pub struct RichContentRenderer {
    value: Value,
    configuration: RichContent,
    protocols: Option<RichContent>,
}

impl RichContentRenderer {
    /// Reads HTML, a decoded document or the editor's raw field state.
    #[must_use]
    pub fn new(content: impl Into<Value>) -> Self {
        Self::default().content(content)
    }

    /// Replaces the content without changing the renderer's settings.
    #[must_use]
    pub fn content(mut self, content: impl Into<Value>) -> Self {
        self.value = content.into();
        self
    }

    /// Clears the document without changing the renderer's settings.
    #[must_use]
    pub fn without_content(self) -> Self {
        self.content(Value::Null)
    }

    /// Shares settings with an editor.
    #[must_use]
    pub fn rich_content(mut self, content: RichContent) -> Self {
        self.configuration = content;
        self
    }

    /// Overrides the shared link protocols for this renderer.
    #[must_use]
    pub fn link_protocols(mut self, protocols: impl IntoIterator<Item = impl AsRef<str>>) -> Self {
        self.protocols = Some(RichContent::new().link_protocols(protocols));
        self
    }

    /// Inherits the shared link protocols again.
    #[must_use]
    pub fn without_link_protocols(mut self) -> Self {
        self.protocols = None;
        self
    }

    /// Returns a sanitized `TipTap` document, including an empty `content` list when blank.
    #[must_use]
    pub fn to_array(&self) -> Value {
        document(&self.value, self.protocols.unwrap_or(self.configuration))
    }

    /// Returns HTML with escaped text and link attributes.
    #[must_use]
    pub fn to_html(&self) -> String {
        render(&self.to_array(), true)
    }

    /// Returns plain text with line breaks between blocks.
    #[must_use]
    pub fn to_text(&self) -> String {
        render(&self.to_array(), false)
    }
}

impl From<RichContentRenderer> for Prop<HtmlString> {
    fn from(renderer: RichContentRenderer) -> Self {
        HtmlString::new(renderer.to_html()).into()
    }
}

pub(super) fn document(value: &Value, configuration: RichContent) -> Value {
    let parsed;
    let source = if let Some(markup) = value.as_str() {
        parsed = html::parse(markup).unwrap_or_default();
        &parsed
    } else if let Some(document) = browser_document(value) {
        parsed = document;
        &parsed
    } else {
        value
    };
    let mut document = json!({"type": "doc", "content": []});
    if source["type"] == "doc" {
        document["content"] = Value::Array(children(source, configuration, 0));
    }
    document
}

pub(super) fn browser_document(value: &Value) -> Option<Value> {
    if value.as_object()?.len() != 1 {
        return None;
    }
    let encoded = value["document"].as_str()?;

    // Each level has a node and a content list, plus marks and attributes at the leaf.
    // Bound the nesting before lifting serde_json's 128-level limit for this field only.
    let mut depth = 0_usize;
    let mut quoted = false;
    let mut bytes = encoded.bytes();
    while let Some(byte) = bytes.next() {
        match byte {
            b'\\' if quoted => {
                bytes.next()?;
            }
            b'"' => quoted = !quoted,
            b'[' | b'{' if !quoted => {
                depth += 1;
                if depth >= 2 * MAX_DEPTH + 10 {
                    return None;
                }
            }
            b']' | b'}' if !quoted => depth = depth.checked_sub(1)?,
            _ => {}
        }
    }

    let mut decoder = Deserializer::from_str(encoded);
    decoder.disable_recursion_limit();
    let value = Value::deserialize(&mut decoder).ok()?;
    decoder.end().ok()?;
    (value["type"] == "doc" && value["content"].is_array()).then_some(value)
}

fn inline(kind: &str) -> bool {
    matches!(kind, "paragraph" | "heading" | "codeBlock")
}

// Both storage formats pass through the same schema. Never pass through a node's attributes.
fn children(parent: &Value, configuration: RichContent, depth: usize) -> Vec<Value> {
    let mut nodes = Vec::new();
    let kind = parent["type"].as_str().unwrap_or_default();
    let list = matches!(kind, "bulletList" | "orderedList");
    let mut paragraph = Vec::new();
    if depth >= MAX_DEPTH {
        return nodes;
    }
    for child in parent["content"].as_array().into_iter().flatten() {
        let Some(name) = child["type"].as_str() else {
            continue;
        };
        if matches!(name, "text" | "hardBreak") {
            if list || (kind == "codeBlock" && name != "text") {
                continue;
            }
            let mut node = json!({"type": name});
            if name == "text" {
                let Some(text) = child["text"].as_str() else {
                    continue;
                };
                if text.is_empty()
                    || (!inline(kind)
                        && paragraph.is_empty()
                        && text.trim_matches(TRIM_CHARACTERS).is_empty())
                {
                    continue;
                }
                node["text"] = text.into();
            }
            if kind != "codeBlock" {
                let marks = marks(&child["marks"], configuration);
                if !marks.is_empty() {
                    node["marks"] = Value::Array(marks);
                }
            }
            if inline(kind) {
                nodes.push(node);
            } else {
                paragraph.push(node);
            }
            continue;
        }
        if inline(kind)
            || list != (name == "listItem")
            || (name != "heading" && !BLOCKS.iter().any(|&(block, _)| name == block))
        {
            continue;
        }
        if !paragraph.is_empty() {
            nodes.push(json!({"type": "paragraph", "content": paragraph}));
            paragraph.clear();
        }
        let mut node = json!({"type": name});
        if name == "heading" {
            let level = child["attrs"]["level"]
                .as_u64()
                .filter(|level| (1..=6).contains(level))
                .unwrap_or(1);
            node["attrs"] = json!({"level": level});
        } else if name == "orderedList" {
            let start = child["attrs"]["start"]
                .as_i64()
                .filter(|start| start.unsigned_abs() <= 2_147_483_647)
                .unwrap_or(1);
            node["attrs"] = json!({"start": start});
        }
        if name != "horizontalRule" {
            let mut nested = children(child, configuration, depth + 1);
            if nested.is_empty() && matches!(name, "bulletList" | "orderedList" | "blockquote") {
                continue;
            }
            if name == "listItem"
                && nested
                    .first()
                    .is_none_or(|first| first["type"] != "paragraph")
            {
                nested.insert(0, json!({"type": "paragraph"}));
            }
            if !nested.is_empty() {
                node["content"] = Value::Array(nested);
            }
        }
        nodes.push(node);
    }
    if !paragraph.is_empty() {
        nodes.push(json!({"type": "paragraph", "content": paragraph}));
    }
    nodes
}

fn marks(source: &Value, configuration: RichContent) -> Vec<Value> {
    let mut ordered = [const { None }; MARKS.len()];
    for mark in source.as_array().into_iter().flatten() {
        let Some(index) = MARKS.iter().position(|&(name, _)| mark["type"] == name) else {
            continue;
        };
        let name = MARKS[index].0;
        if name == "code" {
            return vec![json!({"type": "code"})];
        }
        let mut node = json!({"type": name});
        if name == "link" {
            let Some(url) = mark["attrs"]["href"].as_str() else {
                continue;
            };
            if !configuration.allows_link(url) {
                continue;
            }
            let target = (mark["attrs"]["target"] == "_blank").then_some("_blank");
            node["attrs"] = json!({"href": url, "target": target});
        }
        ordered[index] = Some(node);
    }
    ordered.into_iter().flatten().collect()
}

pub(super) fn render(document: &Value, html: bool) -> String {
    let mut output = String::new();
    render_node(document, html, &mut output);
    output
}

fn render_node(node: &Value, html: bool, output: &mut String) {
    let kind = node["type"].as_str().unwrap_or_default();
    if matches!(kind, "text" | "hardBreak") {
        if !html {
            output.push_str(node["text"].as_str().unwrap_or("\n"));
            return;
        }
        let marks = node["marks"].as_array().into_iter().flatten();
        let tag = |mark: &Value| {
            MARKS
                .iter()
                .find(|&&(name, _)| mark["type"] == name)
                .map(|&(_, tag)| tag)
        };
        for mark in marks.clone() {
            if let Some(tag) = tag(mark) {
                let _ = write!(output, "<{tag}");
                if let Some(url) = mark["attrs"]["href"].as_str() {
                    output.push_str(" href=\"");
                    escape_into(url, output);
                    output.push('"');
                    if mark["attrs"]["target"] == "_blank" {
                        output.push_str(" target=\"_blank\" rel=\"noopener noreferrer\"");
                    }
                }
                output.push('>');
            }
        }
        if let Some(text) = node["text"].as_str() {
            escape_into(text, output);
        } else {
            output.push_str("<br>");
        }
        for tag in marks.rev().filter_map(tag) {
            let _ = write!(output, "</{tag}>");
        }
        return;
    }
    let tag = if html && kind == "heading" {
        match node["attrs"]["level"].as_u64() {
            Some(2) => "h2",
            Some(3) => "h3",
            Some(4) => "h4",
            Some(5) => "h5",
            Some(6) => "h6",
            _ => "h1",
        }
    } else if html {
        BLOCKS
            .iter()
            .find(|&&(name, _)| name == kind)
            .map_or("", |&(_, tag)| tag)
    } else {
        ""
    };
    match tag {
        "" => {}
        "hr" => return output.push_str("<hr>"),
        "pre" => output.push_str("<pre><code>"),
        "ol" if node["attrs"]["start"] != 1 => {
            let _ = write!(output, "<ol start=\"{}\">", node["attrs"]["start"]);
        }
        _ => {
            let _ = write!(output, "<{tag}>");
        }
    }
    for (index, child) in node["content"].as_array().into_iter().flatten().enumerate() {
        if index > 0 && !html && !inline(kind) {
            output.push('\n');
        }
        render_node(child, html, output);
    }
    if tag == "pre" {
        output.push_str("</code>");
    }
    if !tag.is_empty() {
        let _ = write!(output, "</{tag}>");
    }
}
