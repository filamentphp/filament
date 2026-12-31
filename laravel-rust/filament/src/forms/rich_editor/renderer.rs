use std::collections::HashMap;
use std::fmt::{self, Write as _};
use std::iter;
use std::sync::Arc;

use laravel_core::html::{escape, escape_into};
use serde::Deserialize;
use serde_json::{Deserializer, Value, json};

use super::image::{self, Images};
use super::plugin::Plugins;
use super::{
    Blocks, CustomBlock, MentionProvider, MergeTagValue, RichContent, RichContentPlugin, TextColor,
    TipTapExtension, color, custom_block, html, mention, merge_tag, plugin, valid_id,
};
use crate::props::Prop;
use crate::{Context, HtmlString};

pub(super) const MAX_DEPTH: usize = 100;
pub(super) const TRIM_CHARACTERS: [char; 6] = [' ', '\t', '\r', '\n', '\x0b', '\0'];

pub(super) const MARKS: [(&str, &str); 11] = [
    ("link", "a"),
    ("bold", "strong"),
    ("italic", "em"),
    ("underline", "u"),
    ("strike", "s"),
    ("code", "code"),
    ("subscript", "sub"),
    ("superscript", "sup"),
    ("small", "small"),
    ("highlight", "mark"),
    ("textColor", "span.color"),
];
pub(super) const BLOCKS: [(&str, &str); 18] = [
    ("paragraph", "p"),
    ("blockquote", "blockquote"),
    ("bulletList", "ul"),
    ("orderedList", "ol"),
    ("listItem", "li"),
    ("codeBlock", "pre"),
    ("horizontalRule", "hr"),
    ("lead", "div.lead"),
    ("grid", "div.grid-layout"),
    ("gridColumn", "div.grid-layout-col"),
    ("customBlock", "div.customBlock"),
    ("details", "details"),
    ("detailsSummary", "summary"),
    ("detailsContent", "div.detailsContent"),
    ("table", "table"),
    ("tableRow", "tr"),
    ("tableCell", "td"),
    ("tableHeader", "th"),
];

type Processor = Arc<dyn Fn(&mut Value) + Send + Sync>;

/// Renders only supported nodes, marks and attributes from untrusted HTML or a `TipTap` document.
#[derive(Clone, Default)]
pub struct RichContentRenderer {
    value: Value,
    configuration: RichContent,
    protocols: Option<RichContent>,
    colors: Option<Vec<(String, TextColor)>>,
    blocks: Option<Blocks>,
    mentions: Option<mention::Providers>,
    merge_tags: Option<merge_tag::Values>,
    replacements: merge_tag::Replacements,
    plugins: Plugins,
    processors: Vec<Processor>,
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
        self.replacements = merge_tag::Replacements::default();
        self
    }

    /// Clears the document without changing the renderer's settings.
    #[must_use]
    pub fn without_content(self) -> Self {
        self.content(Value::Null)
    }

    /// Shares settings with an editor.
    #[must_use]
    pub fn rich_content(mut self, content: impl Into<RichContent>) -> Self {
        self.configuration = content.into();
        self.replacements = merge_tag::Replacements::default();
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

    /// Overrides the shared palette.
    #[must_use]
    pub fn text_colors(
        mut self,
        colors: impl IntoIterator<Item = (impl Into<String>, impl Into<TextColor>)>,
    ) -> Self {
        self.colors = Some(
            colors
                .into_iter()
                .map(|(name, color)| (name.into(), color.into()))
                .collect(),
        );
        self
    }

    /// Inherits the shared palette again.
    #[must_use]
    pub fn without_text_colors(mut self) -> Self {
        self.colors = None;
        self
    }

    /// Overrides the blocks used to render saved content.
    ///
    /// # Panics
    /// Panics if the application registers an invalid or duplicate block ID.
    #[must_use]
    #[track_caller]
    pub fn custom_blocks(
        mut self,
        blocks: impl IntoIterator<Item = impl Into<CustomBlock>>,
    ) -> Self {
        self.blocks = Some(Blocks::new(blocks));
        self
    }

    /// Inherits the shared blocks again.
    #[must_use]
    pub fn without_custom_blocks(mut self) -> Self {
        self.blocks = None;
        self
    }

    /// Overrides the providers used for display.
    ///
    /// # Panics
    /// Panics if an application registers a duplicate or invalid trigger.
    #[must_use]
    #[track_caller]
    pub fn mentions(mut self, providers: impl IntoIterator<Item = MentionProvider>) -> Self {
        self.mentions = Some(mention::Providers::new(providers));
        self
    }

    /// Inherits the shared providers again.
    #[must_use]
    pub fn without_mentions(mut self) -> Self {
        self.mentions = None;
        self
    }

    fn providers(&self) -> &mention::Providers {
        self.mentions
            .as_ref()
            .unwrap_or(&self.configuration.mentions)
    }

    /// Overrides the shared replacements for this document.
    #[must_use]
    pub fn merge_tags(
        mut self,
        tags: impl IntoIterator<Item = (impl Into<String>, impl Into<MergeTagValue>)>,
    ) -> Self {
        self.merge_tags = Some(merge_tag::Values::new(tags));
        self.replacements = merge_tag::Replacements::default();
        self
    }

    /// Inherits the shared replacements again.
    #[must_use]
    pub fn without_merge_tags(mut self) -> Self {
        self.merge_tags = None;
        self.replacements = merge_tag::Replacements::default();
        self
    }

    fn replace_tags(&self, document: &mut Value) {
        self.replacements.apply(
            self.merge_tags
                .as_ref()
                .unwrap_or(&self.configuration.merge_tags),
            document,
        );
    }

    /// Adds plugins after those on the shared content.
    #[must_use]
    pub fn plugins(mut self, plugins: impl IntoIterator<Item = impl RichContentPlugin>) -> Self {
        self.plugins.extend(plugin::collect(plugins));
        self
    }

    /// Modifies each node before rendering HTML, without changing stored content.
    #[must_use]
    pub fn process_nodes_using(
        mut self,
        process: impl Fn(&mut Value) + Send + Sync + 'static,
    ) -> Self {
        self.processors.push(Arc::new(process));
        self
    }

    /// Returns the display document, including configured merge tag replacements.
    #[must_use]
    pub fn to_array(&self) -> Value {
        let mut document = self.storage_array();
        self.replace_tags(&mut document);
        document
    }

    pub(super) fn storage_array(&self) -> Value {
        Format::new(self).document(&self.value)
    }

    /// Uses fixed mention items and image alternative text without running request callbacks.
    #[must_use]
    pub fn to_html(&self) -> String {
        let mut format = Format::new(self);
        format.mentions = self.providers().fixed();
        format.html(&self.processed(&format), Images::default())
    }

    /// Resolves saved images, mention labels and mention links for this request.
    /// Denied or unavailable images render as escaped alternative text.
    ///
    /// # Errors
    /// Returns failures from storage or application callbacks.
    pub async fn to_html_with_context(&self, context: &Context) -> laravel::Result<String> {
        let mut format = Format::new(self);
        let document = self.processed(&format);
        format.mentions = self
            .providers()
            .resolve(context, mention::pairs(&document), true)
            .await?;
        let mut images = Images::default();
        if let Some(upload) = &self.configuration.upload {
            images.previews = image::previews(upload, context, &document).await?;
        }
        Ok(format.html(&document, images))
    }

    fn processed(&self, format: &Format<'_>) -> Value {
        let mut document = format.document(&self.value);
        for processor in &self.processors {
            process(&mut document, processor, 0);
            document = format.document(&document);
        }
        self.replace_tags(&mut document);
        document
    }

    /// Returns plain text with fixed mention labels and line breaks between blocks.
    #[must_use]
    pub fn to_text(&self) -> String {
        text(&self.to_array(), &self.providers().fixed())
    }

    /// Resolves mention labels for plain text without generating URLs.
    ///
    /// # Errors
    /// Returns failures from the providers' callbacks.
    pub async fn to_text_with_context(&self, context: &Context) -> laravel::Result<String> {
        let document = self.to_array();
        let mentions = self
            .providers()
            .resolve(context, mention::pairs(&document), false)
            .await?;
        Ok(text(&document, &mentions))
    }

    pub(super) fn validation(&self) -> Option<(String, Value)> {
        let format = Format::new(self);
        let document = format.document(&self.value);
        format
            .has_content(&document)
            .then(|| (text(&document, &format.mentions), document))
    }

    pub(super) fn submitted(self) -> Value {
        let format = Format::new(&self);
        let document = format.document(&self.value);
        if !format.has_content(&document) {
            Value::Null
        } else if self.configuration.is_json() {
            document
        } else {
            Value::String(format.html(
                &document,
                Images {
                    storage: true,
                    ..Images::default()
                },
            ))
        }
    }
}

impl fmt::Debug for RichContentRenderer {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("RichContentRenderer")
            .field("configuration", &self.configuration)
            .finish_non_exhaustive()
    }
}

impl From<RichContentRenderer> for Prop<HtmlString> {
    fn from(renderer: RichContentRenderer) -> Self {
        HtmlString::new(renderer.to_html()).into()
    }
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

struct Format<'a> {
    links: &'a RichContent,
    blocks: &'a Blocks,
    mentions: mention::Resolved,
    colors: &'a [(String, TextColor)],
    extensions: Vec<TipTapExtension>,
}

impl<'a> Format<'a> {
    fn new(renderer: &'a RichContentRenderer) -> Self {
        let mut plugins = renderer.configuration.plugins.clone();
        plugins.extend_from_slice(&renderer.plugins);
        Self {
            mentions: mention::Resolved::default(),
            blocks: renderer
                .blocks
                .as_ref()
                .unwrap_or(&renderer.configuration.blocks),
            links: renderer
                .protocols
                .as_ref()
                .unwrap_or(&renderer.configuration),
            colors: renderer
                .colors
                .as_deref()
                .unwrap_or_else(|| renderer.configuration.palette()),
            extensions: plugin::extensions(&plugins),
        }
    }

    fn document(&self, value: &Value) -> Value {
        let parsed;
        let source = if let Some(markup) = value.as_str() {
            parsed = html::parse(markup, &self.extensions).unwrap_or_default();
            &parsed
        } else if let Some(document) = browser_document(value) {
            parsed = document;
            &parsed
        } else {
            value
        };
        let mut document = json!({"type": "doc", "content": []});
        if source["type"] == "doc" {
            document["content"] = Value::Array(self.children("doc", contents(source), 0));
        }
        document
    }

    // Non-text blocks are meaningful even when every paragraph in them is empty.
    fn has_content(&self, node: &Value) -> bool {
        match node["type"].as_str() {
            Some("text") => node["text"]
                .as_str()
                .is_some_and(|text| !text.trim().is_empty()),
            Some(
                "table" | "grid" | "horizontalRule" | "details" | "image" | "customBlock"
                | "mention" | "mergeTag",
            ) => true,
            Some(name) if self.extension(name, false).is_some() => true,
            _ => contents(node).iter().any(|child| self.has_content(child)),
        }
    }

    // Both storage formats pass through the same schema. Never pass through a node's attributes.
    #[expect(
        clippy::too_many_lines,
        reason = "the schema handles each allowed child node in one place"
    )]
    fn children(&self, kind: &str, source: &[Value], depth: usize) -> Vec<Value> {
        let mut nodes = Vec::new();
        if depth >= MAX_DEPTH {
            return nodes;
        }
        let allowed: &[&str] = match kind {
            "bulletList" | "orderedList" => &["listItem"],
            "grid" => &["gridColumn"],
            "table" => &["tableRow"],
            "tableRow" => &["tableCell", "tableHeader"],
            _ => &[],
        };
        let mut paragraph = Vec::new();
        let mut summary = false;
        let inline_only = inline(kind);
        let accepts_inline = inline_only || self.extension(kind, false).is_some();
        for child in source {
            let Some(mut name) = child["type"].as_str() else {
                continue;
            };
            if name == "renderedCustomBlock" || (name == "customBlock" && inline_only) {
                continue;
            }
            if name == "rawHtmlMergeTag" {
                name = "mergeTag";
            }
            // Discard unusable images before they can create empty layout wrappers.
            let image = if name == "image" {
                let Some(attrs) = image::attributes(&child["attrs"]) else {
                    continue;
                };
                Some(attrs)
            } else {
                None
            };
            if !allowed.is_empty() && !allowed.contains(&name) {
                if name == "text"
                    && child["text"]
                        .as_str()
                        .is_none_or(|value| value.trim_matches(TRIM_CHARACTERS).is_empty())
                {
                    continue;
                }
                if let Some(wrapper) =
                    self.block(allowed[0], &Value::Null, std::slice::from_ref(child), depth)
                {
                    nodes.push(wrapper);
                }
                continue;
            }
            if name == "detailsSummary" {
                if kind != "details" || summary {
                    name = "paragraph";
                }
                summary = true;
            }
            if matches!(
                name,
                "text" | "hardBreak" | "image" | "mention" | "mergeTag"
            ) {
                if kind == "codeBlock" && name != "text" {
                    continue;
                }
                let mut node = json!({"type":name});
                if name == "text" {
                    let Some(text) = child["text"].as_str() else {
                        continue;
                    };
                    if text.is_empty()
                        || (!accepts_inline
                            && paragraph.is_empty()
                            && text.trim_matches(TRIM_CHARACTERS).is_empty())
                    {
                        continue;
                    }
                    node["text"] = text.into();
                } else if let Some(attrs) = image {
                    node["attrs"] = attrs;
                } else if matches!(name, "mention" | "mergeTag") {
                    let Some(attrs) = reference_attributes(name, &child["attrs"]) else {
                        continue;
                    };
                    node["attrs"] = attrs;
                }
                if kind != "codeBlock" {
                    let marks = self.marks(&child["marks"], name == "mention");
                    if !marks.is_empty() {
                        node["marks"] = Value::Array(marks);
                    }
                }
                if accepts_inline {
                    nodes.push(node);
                } else {
                    paragraph.push(node);
                }
                continue;
            }
            flush(&mut paragraph, &mut nodes);
            if (allowed.is_empty()
                && matches!(
                    name,
                    "listItem" | "tableRow" | "tableHeader" | "tableCell" | "gridColumn"
                ))
                || (kind != "details" && name == "detailsContent")
                || (self.extension(name, false).is_none()
                    && (inline_only
                        || (name != "heading" && !BLOCKS.iter().any(|&(block, _)| name == block))))
            {
                if !matches!(
                    name,
                    "script" | "style" | "template" | "noscript" | "svg" | "math"
                ) {
                    nodes.extend(self.children(kind, contents(child), depth + 1));
                }
            } else if let Some(node) = self.block(name, &child["attrs"], contents(child), depth) {
                nodes.push(node);
            }
        }
        flush(&mut paragraph, &mut nodes);
        nodes
    }

    #[expect(
        clippy::too_many_lines,
        reason = "the schema handles each allowed block in one place"
    )]
    fn block(&self, name: &str, attrs: &Value, source: &[Value], depth: usize) -> Option<Value> {
        let mut node = json!({"type":name});
        match name {
            "customBlock" => {
                let id = attrs["id"].as_str().filter(|id| valid_id(id))?;
                node["attrs"]["id"] = id.into();
                node["attrs"]["config"] = custom_block::configuration(&attrs["config"]);
                return Some(node);
            }
            "heading" => {
                node["attrs"]["level"] = attrs["level"]
                    .as_u64()
                    .filter(|level| (1..=6).contains(level))
                    .unwrap_or(1)
                    .into();
            }
            "orderedList" => {
                node["attrs"]["start"] = attrs["start"]
                    .as_i64()
                    .filter(|start| start.unsigned_abs() <= 2_147_483_647)
                    .unwrap_or(1)
                    .into();
            }
            "grid" => {
                node["attrs"]["data-cols"] = attrs["data-cols"]
                    .as_u64()
                    .filter(|cols| (1..=24).contains(cols))
                    .unwrap_or(2)
                    .into();
                node["attrs"]["data-from-breakpoint"] = attrs["data-from-breakpoint"]
                    .as_str()
                    .filter(|value| matches!(*value, "default" | "sm" | "md" | "lg" | "xl" | "2xl"))
                    .unwrap_or("md")
                    .into();
            }
            "gridColumn" => {
                node["attrs"]["data-col-span"] = attrs["data-col-span"]
                    .as_u64()
                    .filter(|span| (1..=12).contains(span))
                    .unwrap_or(1)
                    .into();
            }
            "tableCell" | "tableHeader" => {
                for key in ["rowspan", "colspan"] {
                    if let Some(span @ 2..=100) = attrs[key].as_u64() {
                        node["attrs"][key] = span.into();
                    }
                }
                if let Some(widths) = attrs["colwidth"].as_array()
                    && widths.len() as u64 == node["attrs"]["colspan"].as_u64().unwrap_or(1)
                    && widths
                        .iter()
                        .all(|width| matches!(width.as_u64(), Some(0..=10000)))
                {
                    node["attrs"]["colwidth"] = Value::Array(widths.clone());
                }
            }
            "horizontalRule" => return Some(node),
            _ => {
                if let Some(extension) = self.extension(name, false) {
                    extension.copy_attributes(attrs, &mut node);
                }
            }
        }
        if matches!(name, "paragraph" | "heading")
            && matches!(
                attrs["textAlign"].as_str(),
                Some("start" | "center" | "end" | "justify" | "left" | "right")
            )
        {
            node["attrs"]["textAlign"] = attrs["textAlign"].clone();
        }
        let mut nested = self.children(name, source, depth + 1);
        if nested.is_empty()
            && matches!(
                name,
                "bulletList" | "orderedList" | "blockquote" | "table" | "grid"
            )
        {
            return None;
        }
        if (name == "table" && !table_fits(&nested)) || (name == "grid" && nested.len() > 12) {
            node["content"] = Value::Array(nested);
            let text = text(&node, &mention::Resolved::default());
            return (!text.is_empty())
                .then(|| json!({"type":"paragraph","content":[{"type":"text","text":text}]}));
        }
        if name == "details" {
            nested = details(nested);
        }
        if (nested.is_empty()
            && matches!(
                name,
                "tableCell" | "tableHeader" | "gridColumn" | "detailsContent" | "lead"
            ))
            || (name == "listItem"
                && nested
                    .first()
                    .is_none_or(|child| child["type"] != "paragraph"))
        {
            nested.insert(0, json!({"type":"paragraph"}));
        }
        if !nested.is_empty() {
            node["content"] = Value::Array(nested);
        }
        Some(node)
    }

    fn extension(&self, name: &str, mark: bool) -> Option<&TipTapExtension> {
        self.extensions
            .iter()
            .find(|extension| extension.name == name && extension.mark == mark)
    }

    fn marks(&self, source: &Value, is_mention: bool) -> Vec<Value> {
        let Some(marks) = source.as_array() else {
            return Vec::new();
        };
        let mut ordered = vec![None; MARKS.len() + self.extensions.len()];
        for mark in marks {
            let Some(name) = mark["type"].as_str() else {
                continue;
            };
            if is_mention && name == "link" {
                continue;
            }
            if name == "code" {
                return vec![json!({"type":"code"})];
            }
            let Some(index) = MARKS
                .iter()
                .map(|&(kind, _)| kind)
                .chain(
                    self.extensions
                        .iter()
                        .filter(|extension| extension.mark)
                        .map(|extension| extension.name.as_str()),
                )
                .position(|kind| kind == name)
            else {
                continue;
            };
            let mut node = json!({"type":name});
            if name == "link" {
                let Some(url) = mark["attrs"]["href"]
                    .as_str()
                    .filter(|url| self.links.allows_link(url))
                else {
                    continue;
                };
                let target = (mark["attrs"]["target"] == "_blank").then_some("_blank");
                node["attrs"] = json!({"href":url,"target":target});
            } else if name == "textColor" {
                let Some(value) = mark["attrs"]["data-color"].as_str() else {
                    continue;
                };
                if !(color::valid(value)
                    || (!value.is_empty()
                        && value.len() <= 128
                        && value.bytes().all(|byte| {
                            byte.is_ascii_alphanumeric() || matches!(byte, b'-' | b'_')
                        })
                        && self.colors.iter().any(|(key, _)| key == value)))
                {
                    continue;
                }
                node["attrs"]["data-color"] = value.into();
            } else if let Some(extension) = self.extension(name, true) {
                extension.copy_attributes(&mark["attrs"], &mut node);
            }
            ordered[index] = Some(node);
        }
        ordered.into_iter().flatten().collect()
    }

    fn html(&self, document: &Value, mut images: Images) -> String {
        let mut output = String::new();
        let mut blocks = HashMap::new();
        self.render(document, &mut images, &mut blocks, &mut output);
        if self.extensions.is_empty() {
            output
        } else {
            html::sanitize(&output, self.links, &images.placeholders, &blocks)
        }
    }

    #[expect(
        clippy::too_many_lines,
        reason = "the renderer writes each node type in one place"
    )]
    fn render(
        &self,
        node: &Value,
        images: &mut Images,
        blocks: &mut HashMap<String, String>,
        output: &mut String,
    ) {
        let kind = node["type"].as_str().unwrap_or_default();
        if kind == "customBlock" {
            if let Some(html) = self.blocks.html(&node["attrs"], images.storage) {
                if self.extensions.is_empty() {
                    output.push_str(&html);
                } else {
                    // Keep application HTML separate from raw plugin output until after filtering.
                    let token = laravel::str::random(32);
                    let _ = write!(output, r#"<div data-block="{token}"></div>"#);
                    blocks.insert(token, html);
                }
            }
            return;
        }
        if matches!(
            kind,
            "text" | "hardBreak" | "image" | "mergeTag" | "rawHtmlMergeTag" | "mention"
        ) {
            let mut content = String::new();
            if kind == "image" {
                images.render(&node["attrs"], !self.extensions.is_empty(), &mut content);
            } else if matches!(kind, "mention" | "mergeTag" | "rawHtmlMergeTag") {
                let html = match kind {
                    "mention" => self
                        .mentions
                        .html(&node["attrs"], images.storage, self.links),
                    // Only `replace_tags()` can create this node after sanitization.
                    "rawHtmlMergeTag" => node["html"].as_str().unwrap_or_default().to_owned(),
                    _ => format!(
                        r#"<span data-type="mergeTag" data-id="{}">{}</span>"#,
                        escape(node["attrs"]["id"].as_str().unwrap_or_default()),
                        escape(node["content"][0]["text"].as_str().unwrap_or_default())
                    ),
                };
                if self.extensions.is_empty() {
                    content = html;
                } else {
                    let token = laravel::str::random(32);
                    let _ = write!(content, r#"<span data-reference="{token}"></span>"#);
                    blocks.insert(token, html);
                }
            } else if let Some(text) = node["text"].as_str() {
                escape_into(text, &mut content);
            } else {
                content.push_str("<br>");
            }
            for mark in node["marks"].as_array().into_iter().flatten().rev() {
                let name = mark["type"].as_str().unwrap_or_default();
                if let Some(extension) = self.extension(name, true) {
                    content = render_extension(extension, mark, &content);
                } else if let Some(&(_, tag)) = MARKS.iter().find(|&&(kind, _)| kind == name) {
                    let tag = tag.split('.').next().unwrap_or_default();
                    let mut wrapped = format!("<{tag}");
                    if let Some(url) = mark["attrs"]["href"].as_str() {
                        wrapped.push_str(" href=\"");
                        escape_into(url, &mut wrapped);
                        wrapped.push('"');
                        if mark["attrs"]["target"] == "_blank" {
                            wrapped.push_str(" target=\"_blank\" rel=\"noopener noreferrer\"");
                        }
                    } else if let Some(value) = mark["attrs"]["data-color"].as_str() {
                        let (color, dark) = self
                            .colors
                            .iter()
                            .rev()
                            .find(|(key, _)| key == value)
                            .map_or((value, value), |(_, color)| color.shades(value));
                        if color::valid(color) && color::valid(dark) {
                            let _ = write!(
                                wrapped,
                                r#" data-color="{value}" class="color" style="--color: {color}; --dark-color: {dark}""#
                            );
                        }
                    }
                    let _ = write!(wrapped, ">{content}</{tag}>");
                    content = wrapped;
                }
            }
            output.push_str(&content);
            return;
        }
        if let Some(extension) = self.extension(kind, false) {
            let mut content = String::new();
            for child in contents(node) {
                self.render(child, images, blocks, &mut content);
            }
            output.push_str(&render_extension(extension, node, &content));
            return;
        }
        let attrs = &node["attrs"];
        let tag = if kind == "heading" {
            match attrs["level"].as_u64() {
                Some(2) => "h2",
                Some(3) => "h3",
                Some(4) => "h4",
                Some(5) => "h5",
                Some(6) => "h6",
                _ => "h1",
            }
        } else {
            BLOCKS
                .iter()
                .find(|&&(name, _)| kind == name)
                .and_then(|&(_, tag)| tag.split('.').next())
                .unwrap_or_default()
        };
        if tag == "hr" {
            output.push_str("<hr>");
            return;
        }
        if !tag.is_empty() {
            let _ = write!(output, "<{tag}");
            render_attributes(kind, attrs, output);
            output.push('>');
        }
        if tag == "pre" {
            output.push_str("<code>");
        }
        if tag == "table" {
            output.push_str("<tbody>");
        }
        for child in contents(node) {
            self.render(child, images, blocks, output);
        }
        if tag == "table" {
            output.push_str("</tbody>");
        }
        if tag == "pre" {
            output.push_str("</code>");
        }
        if !tag.is_empty() {
            let _ = write!(output, "</{tag}>");
        }
    }
}

fn reference_attributes(kind: &str, attrs: &Value) -> Option<Value> {
    let id = match &attrs["id"] {
        Value::String(id) if valid_id(id) => id.clone(),
        Value::Number(id) if id.is_i64() || id.is_u64() => id.to_string(),
        _ => return None,
    };
    let mut result = json!({"id":id});
    if kind == "mention" {
        let trigger = match attrs.get("char") {
            None => "@",
            Some(value) => value.as_str().filter(|trigger| valid_id(trigger))?,
        };
        result["char"] = trigger.into();
    }
    Some(result)
}

fn render_attributes(kind: &str, attrs: &Value, output: &mut String) {
    match kind {
        "paragraph" | "heading" => {
            if let Some(alignment) = attrs["textAlign"]
                .as_str()
                .filter(|value| *value != "start")
            {
                let _ = write!(output, r#" style="text-align: {alignment};""#);
            }
        }
        "lead" => output.push_str(" class=\"lead\""),
        "detailsContent" => output.push_str(" data-type=\"detailsContent\""),
        "orderedList" if attrs["start"] != 1 => {
            let _ = write!(output, " start=\"{}\"", attrs["start"]);
        }
        "grid" => {
            let cols = &attrs["data-cols"];
            let _ = write!(
                output,
                r#" class="grid-layout" data-cols="{cols}" style="--cols: repeat({cols}, minmax(0, 1fr));" data-from-breakpoint={}"#,
                attrs["data-from-breakpoint"]
            );
        }
        "gridColumn" => {
            let span = &attrs["data-col-span"];
            let _ = write!(
                output,
                r#" class="grid-layout-col" data-col-span="{span}" style="--col-span: span {span} / span {span};""#
            );
        }
        "tableCell" | "tableHeader" => {
            for key in ["colspan", "rowspan"] {
                if let Some(value) = attrs[key].as_u64() {
                    let _ = write!(output, " {key}=\"{value}\"");
                }
            }
            if let Some(widths) = attrs["colwidth"].as_array() {
                let widths = widths
                    .iter()
                    .map(ToString::to_string)
                    .collect::<Vec<_>>()
                    .join(",");
                let _ = write!(output, " data-colwidth=\"{widths}\"");
            }
        }
        _ => {}
    }
}

fn render_extension(extension: &TipTapExtension, node: &Value, content: &str) -> String {
    if let Some(render) = &extension.render {
        return render(node, content);
    }
    let tag = &extension.tag;
    let mut output = format!("<{tag}");
    for (name, value) in node["attrs"].as_object().into_iter().flatten() {
        let _ = write!(output, " {name}=\"");
        if let Some(text) = value.as_str() {
            escape_into(text, &mut output);
        } else {
            let _ = write!(output, "{value}");
        }
        output.push('"');
    }
    let _ = write!(output, ">{content}</{tag}>");
    output
}

fn contents(node: &Value) -> &[Value] {
    node["content"].as_array().map_or(&[], Vec::as_slice)
}

pub(super) fn nodes(document: &Value) -> impl Iterator<Item = &Value> {
    let mut stack = vec![document];
    iter::from_fn(move || {
        let node = stack.pop()?;
        stack.extend(contents(node).iter().rev());
        Some(node)
    })
}

fn flush(paragraph: &mut Vec<Value>, nodes: &mut Vec<Value>) {
    if !paragraph.is_empty() {
        let mut node = json!({"type":"paragraph"});
        node["content"] = Value::Array(std::mem::take(paragraph));
        nodes.push(node);
    }
}

fn details(children: Vec<Value>) -> Vec<Value> {
    let mut summary = json!({"type":"detailsSummary"});
    let mut blocks = Vec::new();
    for mut child in children {
        match child["type"].as_str() {
            Some("detailsSummary") => summary = child,
            Some("detailsContent") => {
                if let Some(content) = child["content"].as_array_mut() {
                    blocks.append(content);
                }
            }
            _ => blocks.push(child),
        }
    }
    if blocks.is_empty() {
        blocks.push(json!({"type":"paragraph"}));
    }
    let mut body = json!({"type":"detailsContent"});
    body["content"] = Value::Array(blocks);
    vec![summary, body]
}

// Limit the expanded table, including holes and cells spanning later rows.
fn table_fits(rows: &[Value]) -> bool {
    let mut expires = [0u64; 101];
    let mut carried = 0;
    let mut width = 0;
    let mut height = rows.len() as u64;
    for (index, row) in rows.iter().enumerate() {
        carried -= expires[index % 101];
        expires[index % 101] = 0;
        for cell in contents(row) {
            let span = cell["attrs"]["colspan"].as_u64().unwrap_or(1);
            let end = index as u64 + cell["attrs"]["rowspan"].as_u64().unwrap_or(1);
            height = height.max(end);
            expires[(end % 101) as usize] += span;
            carried += span;
        }
        width = width.max(carried);
        if width > 100 || width * height > 10_000 {
            return false;
        }
    }
    width > 0
}

fn process(node: &mut Value, processor: &Processor, depth: usize) {
    if depth >= MAX_DEPTH {
        return;
    }
    if let Some(children) = node.get_mut("content").and_then(Value::as_array_mut) {
        for child in children {
            processor(child);
            process(child, processor, depth + 1);
        }
    }
}

fn inline(kind: &str) -> bool {
    matches!(
        kind,
        "paragraph" | "heading" | "codeBlock" | "detailsSummary"
    )
}

fn text(node: &Value, mentions: &mention::Resolved) -> String {
    let kind = node["type"].as_str().unwrap_or_default();
    if kind == "mention" {
        return mentions.text(&node["attrs"]);
    }
    if kind == "rawHtmlMergeTag" {
        return HtmlString::new(node["html"].as_str().unwrap_or_default())
            .plain()
            .to_owned();
    }
    if kind == "image" {
        return node["attrs"]["alt"].as_str().unwrap_or_default().to_owned();
    }
    if matches!(kind, "text" | "hardBreak") {
        return node["text"].as_str().unwrap_or("\n").to_owned();
    }
    let separate_blocks = !inline(kind) && !matches!(kind, "table" | "tableRow");
    let mut output = String::new();
    let mut previous_inline = false;
    for (index, child) in contents(node).iter().enumerate() {
        let is_inline = matches!(
            child["type"].as_str(),
            Some("text" | "hardBreak" | "image" | "mention" | "mergeTag" | "rawHtmlMergeTag")
        );
        if index > 0 && separate_blocks && !(previous_inline && is_inline) {
            output.push('\n');
        }
        output.push_str(&text(child, mentions));
        previous_inline = is_inline;
    }
    output
}
