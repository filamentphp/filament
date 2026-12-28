mod actions;
mod color;
mod html;
mod plugin;
mod renderer;
mod toolbar;

use std::collections::BTreeMap;
use std::future::ready;
use std::sync::Arc;

use laravel::validation::{Field as RuleField, InvalidInput, Rule, RuleError, ValidationRule};
use serde_json::{Value, json};

use super::text_lengths::TextLengths;
use super::{BoxFuture, Checkbox, Field, FieldBase, FieldName, Form, ResolvedField, TextInput};
use crate::localization;
use crate::props::{Prop, Props, non_empty};
use crate::{Attributes, Context};
pub use color::TextColor;
pub use plugin::{RichContentPlugin, RichContentPlugins, TipTapExtension};
pub use renderer::RichContentRenderer;
use toolbar::{Change, Toolbar};
pub use toolbar::{RichEditorTool, ToolbarButton, ToolbarButtonGroup};

const LOADING_PLACEHOLDER: &str = "filament::loading.label";

/// A formatted text field that submits HTML or a `TipTap` document.
#[derive(Clone, Debug)]
pub struct RichEditor {
    field: FieldBase,
    content: RichContent,
    json: Option<Prop<bool>>,
    protocols: Option<Prop<Vec<String>>>,
    colors: Option<Prop<Vec<(String, TextColor)>>>,
    custom_colors: Option<Prop<bool>>,
    plugins: Vec<RichContentPlugins>,
    toolbar: Toolbar,
    min_height: Prop<Option<String>>,
    max_height: Prop<Option<String>>,
    sticky: Prop<bool>,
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
            colors: None,
            custom_colors: None,
            plugins: Vec::new(),
            toolbar: Toolbar::default(),
            min_height: "10rem".into(),
            max_height: Prop::fixed(None),
            sticky: false.into(),
            placeholder: "".into(),
            loading_placeholder: Prop::translated(LOADING_PLACEHOLDER),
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
    pub fn rich_content(mut self, content: impl Into<RichContent>) -> Self {
        self.content = content.into();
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
        self.loading_placeholder = placeholder
            .into()
            .or_translated_if_blank(LOADING_PLACEHOLDER);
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

    /// Sets the minimum height of the editing area.
    #[must_use]
    pub fn min_height(mut self, height: impl Into<Prop<String>>) -> Self {
        self.min_height = height.into().optional();
        self
    }

    /// Removes the minimum height, including the default of `10rem`.
    #[must_use]
    pub fn without_min_height(mut self) -> Self {
        self.min_height = Prop::fixed(None);
        self
    }

    /// Sets the maximum height before the editing area scrolls.
    #[must_use]
    pub fn max_height(mut self, height: impl Into<Prop<String>>) -> Self {
        self.max_height = height.into().optional();
        self
    }

    /// Removes the maximum height.
    #[must_use]
    pub fn without_max_height(mut self) -> Self {
        self.max_height = Prop::fixed(None);
        self
    }

    /// Keeps the toolbar visible while scrolling.
    #[must_use]
    pub fn sticky_toolbar(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.sticky = condition.into();
        self
    }

    /// Replaces the toolbar and clears previous changes.
    #[must_use]
    pub fn toolbar_buttons(mut self, buttons: impl Into<Prop<Vec<ToolbarButton>>>) -> Self {
        self.toolbar.buttons = Some(buttons.into());
        self.toolbar.changes.clear();
        self
    }

    /// Restores the default toolbar and clears previous changes.
    #[must_use]
    pub fn without_toolbar_buttons(mut self) -> Self {
        self.toolbar.buttons = None;
        self.toolbar.changes.clear();
        self
    }

    /// Whether an explicit toolbar replaces the default layout.
    #[must_use]
    pub fn has_custom_toolbar_buttons(&self) -> bool {
        self.toolbar.buttons.is_some()
    }

    /// Checks for any of the named buttons, including those inside dropdowns.
    ///
    /// # Errors
    ///
    /// Returns an error if the toolbar or plugins cannot be resolved.
    pub async fn has_toolbar_button(
        &self,
        buttons: impl Into<Prop<Vec<String>>>,
        context: &Context,
    ) -> laravel::Result<bool> {
        let buttons = buttons.into().resolve(context).await?;
        let plugins = self.resolve_plugins(context).await?;
        self.toolbar.contains(&buttons, context, &plugins).await
    }

    /// Appends buttons not already on the toolbar.
    #[must_use]
    pub fn enable_toolbar_buttons(mut self, buttons: impl Into<Prop<Vec<ToolbarButton>>>) -> Self {
        self.toolbar.changes.push(Change::Enable(buttons.into()));
        self
    }

    /// Removes named tools from the toolbar and its dropdowns.
    #[must_use]
    pub fn disable_toolbar_buttons(mut self, buttons: impl Into<Prop<Vec<ToolbarButton>>>) -> Self {
        self.toolbar.changes.push(Change::Disable(buttons.into()));
        self
    }

    /// Removes all buttons enabled so far when the condition holds.
    #[must_use]
    pub fn disable_all_toolbar_buttons(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.toolbar.changes.push(Change::Clear(condition.into()));
        self
    }

    /// Replaces the floating toolbars in keyboard navigation order.
    #[must_use]
    pub fn floating_toolbars(
        mut self,
        toolbars: impl Into<Prop<Vec<(String, Vec<ToolbarButton>)>>>,
    ) -> Self {
        self.toolbar.floating = Some(toolbars.into());
        self
    }

    /// Restores the default table and grid toolbars.
    #[must_use]
    pub fn without_floating_toolbars(mut self) -> Self {
        self.toolbar.floating = None;
        self
    }

    /// Overrides the shared palette.
    #[must_use]
    pub fn text_colors(mut self, colors: impl Into<Prop<Vec<(String, TextColor)>>>) -> Self {
        self.colors = Some(colors.into());
        self
    }

    /// Inherits the shared palette again.
    #[must_use]
    pub fn without_text_colors(mut self) -> Self {
        self.colors = None;
        self
    }

    /// Allows a custom hex color in the text color dialog.
    #[must_use]
    pub fn custom_text_colors(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.custom_colors = Some(condition.into());
        self
    }

    /// Inherits custom color support again.
    #[must_use]
    pub fn without_custom_text_colors(mut self) -> Self {
        self.custom_colors = None;
        self
    }

    /// Registers additional tools by name.
    #[must_use]
    pub fn tools(mut self, tools: impl Into<Prop<Vec<RichEditorTool>>>) -> Self {
        self.toolbar.tools.push(tools.into());
        self
    }

    /// Adds plugins after the shared content's plugins.
    #[must_use]
    pub fn plugins(mut self, plugins: impl Into<RichContentPlugins>) -> Self {
        self.plugins.push(plugins.into());
        self
    }

    async fn resolve_plugins(&self, context: &Context) -> laravel::Result<plugin::Plugins> {
        let mut plugins = self.content.plugins.clone();
        for registration in &self.plugins {
            plugins.extend(registration.0.resolve(context).await?);
        }
        Ok(plugins)
    }

    async fn configuration(&self, context: &Context) -> laravel::Result<RichContent> {
        let mut settings = self
            .content
            .clone()
            .resolve(context, self.protocols.as_ref())
            .await?;
        if let Some(colors) = &self.colors {
            settings.colors = Some(colors.resolve(context).await?.into());
        }
        settings.plugins = self.resolve_plugins(context).await?;
        Ok(settings)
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
        let content = self.content.clone();
        let protocols = self.protocols.clone();
        let modal = actions::modal("link")
            .schema(move |context: Context| {
                let protocols = protocols.clone();
                let content = content.clone();
                async move {
                    let content = content.resolve(&context, protocols.as_ref()).await?;
                    Ok([link_form(content)])
                }
            })
            .apply_using("link", |_, data: Value| async move { Ok(data) });
        let mut defaults = BTreeMap::from([
            ("link".to_owned(), modal),
            ("grid".to_owned(), actions::grid()),
            (
                "textColor".to_owned(),
                actions::text_color(
                    self.content.clone(),
                    self.colors.clone(),
                    self.custom_colors.clone(),
                ),
            ),
        ]);
        for plugin in &self.content.plugins {
            defaults.extend(plugin.editor_actions());
        }
        if self
            .plugins
            .iter()
            .any(|plugins| plugins.0.value().is_none())
        {
            let registrations = self.plugins.clone();
            self.field.default_actions(move |context: Context| {
                let mut defaults = defaults.clone();
                let registrations = registrations.clone();
                async move {
                    for registration in registrations {
                        for plugin in registration.0.resolve(&context).await? {
                            defaults.extend(plugin.editor_actions());
                        }
                    }
                    Ok(defaults)
                }
            });
        } else {
            for plugin in self
                .plugins
                .iter()
                .filter_map(|plugins| plugins.0.value())
                .flatten()
            {
                defaults.extend(plugin.editor_actions());
            }
            self.field.default_actions(defaults);
        }
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        if self.protocols.as_ref().is_some_and(Prop::is_expression) {
            return Err(vec![
                "link_protocols() takes a fixed value or a closure, not an expression".to_owned(),
            ]);
        }
        if self
            .toolbar
            .changes
            .iter()
            .any(|change| matches!(change,Change::Clear(condition) if condition.is_expression()))
        {
            return Err(vec![
                "disable_all_toolbar_buttons() takes a bool or a closure, not an expression"
                    .to_owned(),
            ]);
        }
        Ok(())
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let settings = self.configuration(context).await?;
            self.toolbar
                .props(context, &settings.plugins)
                .await?
                .insert("textColors", color::props(settings.palette()))
                .prop("minHeight", &self.min_height, context)
                .await?
                .prop("maxHeight", &self.max_height, context)
                .await?
                .prop("stickyToolbar", &self.sticky, context)
                .await?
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
            .with(
                path,
                localization::get("filament-forms::validation.rich_editor.document"),
            )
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
            let mut settings = self.configuration(context).await?;
            if let Some(json) = &self.json {
                settings.json = json.resolve(context).await?;
            }
            Ok(settings.renderer(value).submitted())
        })
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let Some(text) = self
                .configuration(context)
                .await?
                .renderer(value.clone())
                .validation_text()
            else {
                return Ok(field.required_error(&Value::Null));
            };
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
                .label(actions::form_text("link", "url.label"))
                .input_mode("url")
                .autofocus(true)
                .trim(true)
                .rule(Rule::custom(ValidLink(content))),
            Checkbox::new("shouldOpenInNewTab")
                .label(actions::form_text("link", "should_open_in_new_tab.label")),
        ))
}

struct ValidLink(RichContent);

impl ValidationRule for ValidLink {
    fn validate(&self, field: &RuleField<'_>) -> impl Future<Output = Result<(), RuleError>> {
        ready(match field.value.and_then(|value| value.as_str()) {
            Some(url) if !self.0.allows_link(url) => Err(field.reject(localization::get(
                "filament-forms::validation.rich_editor.link",
            ))),
            _ => Ok(()),
        })
    }
}

const PROTOCOLS: [&str; 4] = ["http", "https", "mailto", "tel"];

/// Storage, formatting and plugin settings shared by editors and renderers.
#[derive(Clone, Debug)]
pub struct RichContent {
    json: bool,
    allowed: [bool; PROTOCOLS.len()],
    colors: Option<Arc<[(String, TextColor)]>>,
    custom_colors: bool,
    plugins: plugin::Plugins,
}

impl RichContent {
    /// Uses HTML storage and allows relative, HTTP, HTTPS, mail and telephone links.
    #[must_use]
    pub fn new() -> Self {
        Self {
            json: false,
            allowed: [true; PROTOCOLS.len()],
            colors: None,
            custom_colors: false,
            plugins: Vec::new(),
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
    pub fn is_json(&self) -> bool {
        self.json
    }

    /// Sets the shared palette by stored name or CSS color.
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

    /// Restores the default palette.
    #[must_use]
    pub fn without_text_colors(mut self) -> Self {
        self.colors = None;
        self
    }

    /// Allows custom hex colors in the text color dialog.
    #[must_use]
    pub fn custom_text_colors(mut self, condition: bool) -> Self {
        self.custom_colors = condition;
        self
    }

    /// Adds plugins for editing and rendering.
    #[must_use]
    pub fn plugins(mut self, plugins: impl IntoIterator<Item = impl RichContentPlugin>) -> Self {
        self.plugins.extend(plugin::collect(plugins));
        self
    }

    fn palette(&self) -> &[(String, TextColor)] {
        self.colors.as_deref().unwrap_or(&color::DEFAULTS)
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
    pub fn allows_link(&self, url: &str) -> bool {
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
    pub fn renderer(&self, value: impl Into<Value>) -> RichContentRenderer {
        RichContentRenderer::new(value).rich_content(self)
    }

    fn protocols(&self) -> impl Iterator<Item = &'static str> {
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

impl From<&RichContent> for RichContent {
    fn from(content: &RichContent) -> Self {
        content.clone()
    }
}
