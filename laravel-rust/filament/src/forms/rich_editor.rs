mod html;
mod renderer;

use std::future::ready;

use laravel::validation::{Field as RuleField, InvalidInput, Rule, RuleError, ValidationRule};
use serde_json::{Value, json};

use super::text_lengths::TextLengths;
use super::{BoxFuture, Checkbox, Field, FieldBase, FieldName, Form, ResolvedField, TextInput};
use crate::props::{Prop, Props, non_empty};
use crate::schemas::Modal;
use crate::{Attributes, Context, Width};
pub use renderer::RichContentRenderer;

const LOADING_PLACEHOLDER: &str = "Loading…";

/// A formatted text field that submits HTML or a `TipTap` document.
#[derive(Clone, Debug)]
pub struct RichEditor {
    field: FieldBase,
    content: RichContent,
    json: Option<Prop<bool>>,
    protocols: Option<Prop<Vec<String>>>,
    placeholder: Prop<String>,
    loading_placeholder: Prop<String>,
    lengths: TextLengths,
}

crate::field_builders!(RichEditor, own_json);

impl RichEditor {
    /// Creates an editor for a form value or model column.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("rich-editor", name),
            content: RichContent::new(),
            json: None,
            protocols: None,
            placeholder: "".into(),
            loading_placeholder: LOADING_PLACEHOLDER.into(),
            lengths: TextLengths::default(),
        }
    }

    /// Creates an editor with the attribute's label and rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        super::from_attribute(case, Self::new)
    }

    /// Shares settings with other editors and renderers. Field overrides take precedence.
    #[must_use]
    pub fn rich_content(mut self, content: RichContent) -> Self {
        self.content = content;
        self
    }

    /// Restores the default settings, keeping the field's overrides.
    #[must_use]
    pub fn without_rich_content(self) -> Self {
        self.rich_content(RichContent::new())
    }

    /// Submits a document instead of HTML when the condition holds.
    #[must_use]
    pub fn json(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.json = Some(condition.into());
        self
    }

    /// Inherits the shared storage format again.
    #[must_use]
    pub fn without_json(mut self) -> Self {
        self.json = None;
        self
    }

    /// Overrides the allowed protocols with a fixed list or a closure.
    #[must_use]
    pub fn link_protocols(mut self, protocols: impl Into<Prop<Vec<String>>>) -> Self {
        self.protocols = Some(protocols.into());
        self
    }

    /// Inherits the shared link protocols again.
    #[must_use]
    pub fn without_link_protocols(mut self) -> Self {
        self.protocols = None;
        self
    }

    /// Sets the text shown while the editor is empty.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.placeholder = placeholder.into();
        self
    }

    /// Sets the message shown while the editor loads.
    #[must_use]
    pub fn loading_placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.loading_placeholder = placeholder.into().or_if_blank(LOADING_PLACEHOLDER);
        self
    }

    /// Restores the default loading message.
    #[must_use]
    pub fn without_loading_placeholder(self) -> Self {
        self.loading_placeholder("")
    }

    /// Requires exactly this many visible characters, including line breaks.
    #[must_use]
    pub fn length(mut self, length: impl Into<Prop<usize>>) -> Self {
        self.lengths = TextLengths::exact(length.into());
        self
    }

    /// Requires at least this many visible characters.
    #[must_use]
    pub fn min_length(mut self, length: impl Into<Prop<usize>>) -> Self {
        self.lengths.min = length.into();
        self
    }

    /// Limits the visible text to this many characters.
    #[must_use]
    pub fn max_length(mut self, length: impl Into<Prop<usize>>) -> Self {
        self.lengths.max = length.into();
        self
    }

    async fn configuration(&self, context: &Context) -> laravel::Result<RichContent> {
        self.content.resolve(context, self.protocols.as_ref()).await
    }
}

impl Field for RichEditor {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn configure(&mut self) {
        if self.field.surfaces.contains("link") {
            return;
        }
        let content = self.content;
        let protocols = self.protocols.clone();
        let modal = Modal::new()
            .heading("Link")
            .width(Width::Large)
            .submit_action_label("Apply")
            .lazy(true)
            .schema(move |context: Context| {
                let protocols = protocols.clone();
                async move {
                    let content = content.resolve(&context, protocols.as_ref()).await?;
                    Ok([link_form(content)])
                }
            })
            .apply_using("link", |_, data: Value| async move { Ok(data) });
        self.field.surface("link".to_owned(), Some(modal));
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        if self.protocols.as_ref().is_some_and(Prop::is_expression) {
            return Err(vec![
                "link_protocols() takes a fixed value or a closure, not an expression".to_owned(),
            ]);
        }
        Ok(())
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let settings = self.configuration(context).await?;
            Props::new()
                .insert("linkProtocols", settings.protocols().collect::<Vec<_>>())
                .prop_map("placeholder", &self.placeholder, context, non_empty)
                .await?
                .prop("loadingPlaceholder", &self.loading_placeholder, context)
                .await
        })
    }

    fn browser_state_format(&self) -> Option<&'static str> {
        Some("tiptap")
    }

    fn validate_browser_state(&self, path: &str, value: &Value) -> laravel::Result<()> {
        if value.is_null() || renderer::browser_document(value).is_some() {
            return Ok(());
        }
        Err(InvalidInput::new()
            .with(path, "The editor value must be a document.")
            .into())
    }

    fn browser_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let document = self
                .configuration(context)
                .await?
                .renderer(value)
                .to_array();
            Ok(if document["content"][0].is_null() {
                Value::Null
            } else {
                // A document counts as one field value, regardless of the number of paragraphs.
                json!({"document": document.to_string()})
            })
        })
    }

    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let settings = self.configuration(context).await?;
            let document = settings.renderer(value).to_array();
            if renderer::render(&document, false).trim().is_empty() {
                return Ok(Value::Null);
            }
            let json = match &self.json {
                Some(condition) => condition.resolve(context).await?,
                None => settings.is_json(),
            };
            Ok(if json {
                document
            } else {
                Value::String(renderer::render(&document, true))
            })
        })
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let text = renderer::render(&renderer::document(value, RichContent::new()), false);
            if text.trim().is_empty() {
                return Ok(field.required_error(&Value::Null));
            }
            self.lengths
                .error(context, field, Some(text.chars().count()), false)
                .await
        })
    }
}

fn link_form(content: RichContent) -> Form {
    Form::new("link")
        .submit_action_label("")
        .fill_using(|context| async move {
            let arguments = context.arguments();
            Ok(json!({
                "url": arguments.get("url").and_then(Value::as_str).unwrap_or_default(),
                "shouldOpenInNewTab": arguments.get("shouldOpenInNewTab").and_then(Value::as_bool).unwrap_or_default(),
            }))
        })
        .schema((
            TextInput::new("url")
                .label("URL")
                .input_mode("url")
                .autofocus(true)
                .trim(true)
                .rule(Rule::custom(ValidLink(content))),
            Checkbox::new("shouldOpenInNewTab").label("Open in a new tab"),
        ))
}

struct ValidLink(RichContent);

impl ValidationRule for ValidLink {
    fn validate(&self, field: &RuleField<'_>) -> impl Future<Output = Result<(), RuleError>> {
        ready(match field.value.and_then(|value| value.as_str()) {
            Some(url) if !self.0.allows_link(url) => Err(field.reject("Enter a valid link.")),
            _ => Ok(()),
        })
    }
}

const PROTOCOLS: [&str; 4] = ["http", "https", "mailto", "tel"];

/// Storage and link settings shared by editors and renderers.
#[derive(Clone, Copy, Debug)]
pub struct RichContent {
    json: bool,
    allowed: [bool; PROTOCOLS.len()],
}

impl RichContent {
    /// Uses HTML storage and allows relative, HTTP, HTTPS, mail and telephone links.
    #[must_use]
    pub fn new() -> Self {
        Self {
            json: false,
            allowed: [true; PROTOCOLS.len()],
        }
    }

    /// Sets whether editors submit a document instead of HTML.
    #[must_use]
    pub fn json(mut self, condition: bool) -> Self {
        self.json = condition;
        self
    }

    /// Whether editors submit a document by default.
    #[must_use]
    pub fn is_json(self) -> bool {
        self.json
    }

    /// Restricts links to a subset of `http`, `https`, `mailto` and `tel`, plus relative URLs.
    #[must_use]
    pub fn link_protocols(mut self, protocols: impl IntoIterator<Item = impl AsRef<str>>) -> Self {
        self.allowed.fill(false);
        for protocol in protocols {
            if let Some(index) = PROTOCOLS.iter().position(|&name| name == protocol.as_ref()) {
                self.allowed[index] = true;
            }
        }
        self
    }

    /// Whether a URL can be used in this content.
    #[must_use]
    pub fn allows_link(self, url: &str) -> bool {
        if url.is_empty()
            || url.starts_with("//")
            || url.contains([' ', '\\'])
            || url.contains(char::is_control)
        {
            return false;
        }
        let prefix = url.split(['/', '?', '#']).next().unwrap_or_default();
        prefix.split_once(':').is_none_or(|(scheme, _)| {
            self.protocols()
                .any(|name| name.eq_ignore_ascii_case(scheme))
        })
    }

    /// Renders stored HTML, a decoded `TipTap` document or the editor's raw field state.
    #[must_use]
    pub fn renderer(self, value: impl Into<Value>) -> RichContentRenderer {
        RichContentRenderer::new(value).rich_content(self)
    }

    fn protocols(self) -> impl Iterator<Item = &'static str> {
        PROTOCOLS
            .into_iter()
            .zip(self.allowed)
            .filter_map(|(name, allowed)| allowed.then_some(name))
    }

    async fn resolve(
        self,
        context: &Context,
        protocols: Option<&Prop<Vec<String>>>,
    ) -> laravel::Result<Self> {
        match protocols {
            Some(protocols) => Ok(self.link_protocols(protocols.resolve(context).await?)),
            None => Ok(self),
        }
    }
}

impl Default for RichContent {
    fn default() -> Self {
        Self::new()
    }
}
