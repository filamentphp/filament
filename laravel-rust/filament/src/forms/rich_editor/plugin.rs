use std::collections::BTreeMap;
use std::fmt::{self, Debug};
use std::sync::Arc;

use serde_json::{Map, Value};

use super::{RichEditorTool, ToolbarButton, color, renderer};
use crate::Context;
use crate::props::Prop;
use crate::schemas::Modal;

/// Extends the document schema, editor commands and toolbar together.
pub trait RichContentPlugin: Debug + Send + Sync + 'static {
    /// Native document nodes and marks.
    fn tiptap_rust_extensions(&self) -> Vec<TipTapExtension> {
        Vec::new()
    }

    /// Names registered in the browser.
    fn tiptap_js_extensions(&self) -> Vec<String> {
        Vec::new()
    }

    /// Tools available by name on this editor.
    fn editor_tools(&self) -> Vec<RichEditorTool> {
        Vec::new()
    }

    /// Modal actions opened by tools.
    fn editor_actions(&self) -> BTreeMap<String, Modal> {
        BTreeMap::new()
    }

    /// Buttons added before the editor's changes.
    fn enabled_toolbar_buttons(&self) -> Vec<ToolbarButton> {
        Vec::new()
    }

    /// Buttons removed before the editor's changes.
    fn disabled_toolbar_buttons(&self) -> Vec<String> {
        Vec::new()
    }
}

pub(super) type Plugins = Vec<Arc<dyn RichContentPlugin>>;

/// Fixed or contextual registrations for a rich editor.
#[derive(Clone, Debug)]
pub struct RichContentPlugins(pub(super) Prop<Plugins>);

impl<P: RichContentPlugin, const N: usize> From<[P; N]> for RichContentPlugins {
    fn from(plugins: [P; N]) -> Self {
        Self(Prop::fixed(collect(plugins)))
    }
}

impl<P: RichContentPlugin> From<Vec<P>> for RichContentPlugins {
    fn from(plugins: Vec<P>) -> Self {
        Self(Prop::fixed(collect(plugins)))
    }
}

impl<F, Fut, P> From<F> for RichContentPlugins
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Vec<P>>> + Send + 'static,
    P: RichContentPlugin,
{
    fn from(callback: F) -> Self {
        Self(Prop::from(move |context| {
            let plugins = callback(context);
            async move { Ok(collect(plugins.await?)) }
        }))
    }
}

pub(super) fn collect(plugins: impl IntoIterator<Item = impl RichContentPlugin>) -> Plugins {
    plugins
        .into_iter()
        .map(|plugin| Arc::new(plugin) as Arc<dyn RichContentPlugin>)
        .collect()
}

type Parse = dyn Fn(&Map<String, Value>) -> Option<Map<String, Value>> + Send + Sync;
type Render = dyn Fn(&Value, &str) -> String + Send + Sync;

/// A native `TipTap` node or mark. Only declared, safe scalar attributes survive import.
#[derive(Clone)]
pub struct TipTapExtension {
    pub(super) name: String,
    pub(super) tag: String,
    pub(super) mark: bool,
    attributes: Vec<String>,
    pub(super) parse: Option<Arc<Parse>>,
    pub(super) render: Option<Arc<Render>>,
}

impl TipTapExtension {
    /// Maps a document node to an HTML element.
    #[must_use]
    pub fn node(name: impl Into<String>, tag: impl Into<String>) -> Self {
        Self {
            name: name.into(),
            tag: tag.into(),
            mark: false,
            attributes: Vec::new(),
            parse: None,
            render: None,
        }
    }

    /// Maps an inline mark to an HTML element.
    #[must_use]
    pub fn mark(name: impl Into<String>, tag: impl Into<String>) -> Self {
        Self {
            mark: true,
            ..Self::node(name, tag)
        }
    }

    /// Enables a separate, validated background color for each highlight.
    #[must_use]
    pub fn highlight() -> Self {
        Self::mark("highlight", "mark")
            .attributes(["color"])
            .parse_html_using(|attributes| {
                let mut parsed = Map::new();
                if let Some(color) = attributes.get("data-color") {
                    parsed.insert("color".to_owned(), color.clone());
                }
                Some(parsed)
            })
            .render_html_using(|node, content| match node["attrs"]["color"].as_str() {
                Some(color) => format!(
                    r#"<mark data-color="{color}" style="background-color: {color};">{content}</mark>"#
                ),
                None => format!("<mark>{content}</mark>"),
            })
    }

    /// Declares attributes that may be stored in the document.
    #[must_use]
    pub fn attributes(mut self, names: impl IntoIterator<Item = impl Into<String>>) -> Self {
        self.attributes = names.into_iter().map(Into::into).collect();
        self
    }

    /// Maps HTML attributes to document attributes, or rejects a non-matching tag with `None`.
    #[must_use]
    pub fn parse_html_using(
        mut self,
        parse: impl Fn(&Map<String, Value>) -> Option<Map<String, Value>> + Send + Sync + 'static,
    ) -> Self {
        self.parse = Some(Arc::new(parse));
        self
    }

    /// Renders a node or mark and its inner HTML. Filament filters the resulting HTML.
    #[must_use]
    pub fn render_html_using(
        mut self,
        render: impl Fn(&Value, &str) -> String + Send + Sync + 'static,
    ) -> Self {
        self.render = Some(Arc::new(render));
        self
    }

    pub(super) fn copy_attributes(&self, source: &Value, node: &mut Value) {
        for key in &self.attributes {
            let name = key.to_ascii_lowercase();
            if name.starts_with("on")
                || name.starts_with("src")
                || matches!(
                    name.as_str(),
                    "style"
                        | "href"
                        | "class"
                        | "formaction"
                        | "__proto__"
                        | "prototype"
                        | "constructor"
                )
            {
                continue;
            }
            let value = &source[key];
            let valid = if matches!(name.as_str(), "color" | "data-color") {
                value.as_str().is_some_and(color::valid)
            } else {
                value.is_boolean()
                    || value
                        .as_i64()
                        .is_some_and(|number| number.unsigned_abs() <= 2_147_483_647)
                    || value
                        .as_str()
                        .is_some_and(|text| text.len() <= 256 && valid_text(text))
            };
            if valid {
                node["attrs"][key] = value.clone();
            }
        }
    }
}

impl Debug for TipTapExtension {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("TipTapExtension")
            .field("name", &self.name)
            .field("tag", &self.tag)
            .finish_non_exhaustive()
    }
}

// Declared text is document data. Escape and filter the extension's HTML separately.
pub(super) fn valid_text(text: &str) -> bool {
    !text.is_empty() && !text.contains(char::is_control)
}

pub(super) fn extensions(plugins: &Plugins) -> Vec<TipTapExtension> {
    let mut extensions: Vec<TipTapExtension> = Vec::new();
    for extension in plugins
        .iter()
        .flat_map(|plugin| plugin.tiptap_rust_extensions())
    {
        let name = extension.name.as_str();
        if matches!(
            name,
            "heading"
                | "text"
                | "doc"
                | "hardBreak"
                | "image"
                | "link"
                | "textColor"
                | "code"
                | "mention"
                | "mergeTag"
                | "rawHtmlMergeTag"
        ) || renderer::BLOCKS.iter().any(|&(kind, _)| name == kind)
            || (!extension.mark && renderer::MARKS.iter().any(|&(kind, _)| name == kind))
        {
            continue;
        }
        if let Some(existing) = extensions.iter_mut().find(|item| item.name == name) {
            *existing = extension;
        } else {
            extensions.push(extension);
        }
    }
    extensions
}
