mod actions;
mod color;
mod custom_block;
mod html;
mod image;
mod mention;
mod merge_tag;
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
use crate::schemas::{Method, TextContent, TextSetting};
use crate::upload::SaveFile;
use crate::{Attributes, Context, Upload};
pub use color::TextColor;
use custom_block::{Blocks, Registrations};
pub use custom_block::{
    CustomBlock, CustomBlockData, RichContentCustomBlock, RichContentCustomBlocks,
};
pub use mention::{MentionItems, MentionProvider, MentionProviders};
pub use merge_tag::{MergeTagValue, MergeTags};
pub use plugin::{RichContentPlugin, RichContentPlugins, TipTapExtension};
pub use renderer::RichContentRenderer;
use toolbar::{Change, Toolbar};
pub use toolbar::{RichEditorTool, ToolbarButton, ToolbarButtonGroup};

const LOADING_PLACEHOLDER: &str = "filament::loading.label";
const UPLOADING_FILE_MESSAGE: &str =
    "filament-forms::components.rich_editor.uploading_file_message";
const NO_MERGE_TAGS: &str =
    "filament-forms::components.rich_editor.no_merge_tag_search_results_message";

fn valid_id(id: &str) -> bool {
    !id.trim().is_empty() && !id.contains(char::is_control) && !id.contains('\u{fffd}')
}

/// A formatted text field that submits HTML or a `TipTap` document.
#[derive(Clone, Debug)]
pub struct RichEditor {
    field: FieldBase,
    content: RichContent,
    upload: Option<Arc<Upload>>,
    save_attachment: Option<SaveFile>,
    file_attachments: Option<Prop<bool>>,
    resizable_images: Prop<bool>,
    uploading_file_message: Prop<String>,
    json: Option<Prop<bool>>,
    protocols: Option<Prop<Vec<String>>>,
    colors: Option<Prop<Vec<(String, TextColor)>>>,
    custom_colors: Option<Prop<bool>>,
    blocks: Option<RichContentCustomBlocks>,
    mentions: Option<MentionProviders>,
    merge_tags: Option<MergeTags>,
    no_merge_tags: TextSetting,
    active_panel: Prop<Option<String>>,
    sticky_panels: Prop<bool>,
    grid: Prop<bool>,
    searchable: Prop<bool>,
    minimal: Prop<bool>,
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
            upload: None,
            save_attachment: None,
            file_attachments: None,
            resizable_images: false.into(),
            uploading_file_message: Prop::translated(UPLOADING_FILE_MESSAGE),
            json: None,
            protocols: None,
            colors: None,
            custom_colors: None,
            blocks: None,
            mentions: None,
            merge_tags: None,
            no_merge_tags: TextSetting::Plain(Prop::translated(NO_MERGE_TAGS)),
            active_panel: Prop::fixed(None),
            sticky_panels: false.into(),
            grid: false.into(),
            searchable: false.into(),
            minimal: false.into(),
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

    /// Overrides the shared image upload policy for this field.
    #[must_use]
    pub fn upload(mut self, policy: Upload) -> Self {
        self.upload = Some(Arc::new(policy.for_attachments()));
        self
    }

    /// Inherits the shared upload policy again.
    #[must_use]
    pub fn without_upload(mut self) -> Self {
        self.upload = None;
        self
    }

    /// Saves each new image once after validation, returning its permanent ID.
    #[must_use]
    pub fn save_uploaded_file_attachment_using<F, Fut>(mut self, save: F) -> Self
    where
        F: Fn(Context, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.save_attachment = Some(SaveFile::new(save));
        self
    }

    /// Disables saving new images while keeping the policy for existing images.
    #[must_use]
    pub fn without_save_uploaded_file_attachment_using(mut self) -> Self {
        self.save_attachment = None;
        self
    }

    /// Enables or disables new uploads independently of the `attachFiles` toolbar button.
    #[must_use]
    pub fn file_attachments(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.file_attachments = Some(condition.into());
        self
    }

    /// Follows the toolbar again when deciding whether to accept uploads.
    #[must_use]
    pub fn without_file_attachments(mut self) -> Self {
        self.file_attachments = None;
        self
    }

    /// Allows users to change image widths.
    #[must_use]
    pub fn resizable_images(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.resizable_images = condition.into();
        self
    }

    /// Sets the message shown while uploading an image.
    #[must_use]
    pub fn uploading_file_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.uploading_file_message = message.into();
        self
    }

    /// Restores the translated upload message.
    #[must_use]
    pub fn without_uploading_file_message(mut self) -> Self {
        self.uploading_file_message = Prop::translated(UPLOADING_FILE_MESSAGE);
        self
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

    /// Overrides the shared blocks. A callback can return `None` to inherit them.
    #[must_use]
    pub fn custom_blocks(mut self, blocks: impl Into<RichContentCustomBlocks>) -> Self {
        self.blocks = Some(blocks.into());
        self
    }

    /// Inherits the shared blocks again.
    #[must_use]
    pub fn without_custom_blocks(mut self) -> Self {
        self.blocks = None;
        self
    }

    /// Replaces the shared providers. Pass `[]` to disable mentions or return `None` to inherit.
    #[must_use]
    pub fn mentions(mut self, providers: impl Into<MentionProviders>) -> Self {
        self.mentions = Some(providers.into());
        self
    }

    /// Inherits the shared providers again.
    #[must_use]
    pub fn without_mentions(mut self) -> Self {
        self.mentions = None;
        self
    }

    fn providers(&self) -> mention::Registrations {
        mention::Registrations {
            shared: self.content.mentions.clone(),
            local: self.mentions.clone(),
            shared_tags: !self.content.merge_tags.is_empty()
                || !self.content.merge_tag_labels.is_empty(),
            local_tags: self.merge_tags.clone(),
        }
    }

    /// Replaces the merge tag picker labels. A callback can return `None` to inherit them.
    #[must_use]
    pub fn merge_tags(mut self, tags: impl Into<MergeTags>) -> Self {
        self.merge_tags = Some(tags.into());
        self
    }

    /// Inherits the shared merge tag labels again.
    #[must_use]
    pub fn without_merge_tags(mut self) -> Self {
        self.merge_tags = None;
        self
    }

    async fn tag_labels(&self, context: &Context) -> laravel::Result<Vec<merge_tag::Label>> {
        if let Some(tags) = &self.merge_tags
            && let Some(labels) = tags.0.resolve(context).await?
        {
            return Ok(labels);
        }
        Ok(self
            .content
            .merge_tags
            .labels(&self.content.merge_tag_labels))
    }

    /// Sets the message shown when no merge tags match a search.
    #[must_use]
    pub fn no_merge_tag_search_results_message<Kind>(
        mut self,
        message: impl Into<TextContent<Kind>>,
    ) -> Self {
        self.no_merge_tags = message.into().0;
        self
    }

    /// Restores the translated no-results message.
    #[must_use]
    pub fn without_no_merge_tag_search_results_message(mut self) -> Self {
        self.no_merge_tags = TextSetting::Plain(Prop::translated(NO_MERGE_TAGS));
        self
    }

    /// Opens a panel such as `customBlocks` or `mergeTags` when the editor loads.
    #[must_use]
    pub fn active_panel(mut self, panel: impl Into<Prop<Option<String>>>) -> Self {
        self.active_panel = panel.into();
        self
    }

    /// Starts with the panels closed.
    #[must_use]
    pub fn without_active_panel(mut self) -> Self {
        self.active_panel = Prop::fixed(None);
        self
    }

    /// Keeps the side panels in view when scrolling.
    #[must_use]
    pub fn sticky_panels(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.sticky_panels = condition.into();
        self
    }

    /// Displays the block picker as a grid instead of a list.
    #[must_use]
    pub fn custom_blocks_grid(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.grid = condition.into();
        self
    }

    /// Searches the picker by block and group label.
    #[must_use]
    pub fn searchable_custom_blocks(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.searchable = condition.into();
        self
    }

    /// Uses compact controls beside block previews.
    #[must_use]
    pub fn minimal_custom_block_controls(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.minimal = condition.into();
        self
    }

    fn registrations(&self) -> Registrations {
        Registrations {
            shared: self.content.blocks.clone(),
            local: self.blocks.clone(),
        }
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
        let attachments = !self.has_custom_toolbar_buttons()
            && self.upload_policy().is_some()
            && self.attachment_preference(context).await? != Some(false);
        let blocks = !self.has_custom_toolbar_buttons()
            && !self.registrations().resolve(context).await?.is_empty();
        let tags =
            !self.has_custom_toolbar_buttons() && !self.tag_labels(context).await?.is_empty();
        self.toolbar
            .contains(&buttons, context, &plugins, attachments, blocks, tags)
            .await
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

    async fn attachment_preference(&self, context: &Context) -> laravel::Result<Option<bool>> {
        if !context.is_mounted()
            && self.upload_policy().is_some()
            && let Some(condition) = &self.file_attachments
        {
            return condition.resolve(context).await.map(Some);
        }
        Ok(None)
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
        if self.upload_policy().is_some() {
            defaults.insert(
                "attachFiles".to_owned(),
                actions::attach_files(self.resizable_images.clone()),
            );
        }
        for plugin in &self.content.plugins {
            defaults.extend(plugin.editor_actions());
        }
        let blocks = self.registrations();
        if blocks.configured()
            || self
                .plugins
                .iter()
                .any(|plugins| plugins.0.value().is_none())
        {
            let registrations = self.plugins.clone();
            self.field.default_actions(move |context: Context| {
                let mut defaults = defaults.clone();
                let registrations = registrations.clone();
                let blocks = blocks.clone();
                async move {
                    for registration in registrations {
                        for plugin in registration.0.resolve(&context).await? {
                            defaults.extend(plugin.editor_actions());
                        }
                    }
                    blocks
                        .resolve(&context)
                        .await?
                        .actions(&context, &mut defaults)
                        .await?;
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
        let blocks = self
            .blocks
            .as_ref()
            .and_then(|blocks| blocks.0.value())
            .and_then(Option::as_ref)
            .unwrap_or(&self.content.blocks);
        blocks.validate().map_err(|error| vec![error.to_owned()])?;
        self.providers().validate()?;
        if self
            .file_attachments
            .as_ref()
            .is_some_and(Prop::is_expression)
        {
            return Err(vec![
                "file_attachments() takes a bool or a closure, not an expression".to_owned(),
            ]);
        }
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

    fn methods(&self) -> BTreeMap<String, Method> {
        let mut methods = self.providers().methods();
        let blocks = self.registrations();
        if blocks.configured() {
            methods.insert("getCustomBlockPreviewsForJs".to_owned(), blocks.previews());
        }
        methods
    }

    fn upload_policy(&self) -> Option<&Upload> {
        self.upload.as_deref().or(self.content.upload.as_deref())
    }

    fn can_upload<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, bool> {
        Box::pin(async move {
            if context.is_mounted()
                || self.upload_policy().is_none()
                || self.save_attachment.is_none()
            {
                return Ok(false);
            }
            match self.attachment_preference(context).await? {
                Some(enabled) => Ok(enabled),
                None => self.has_toolbar_button(["attachFiles"], context).await,
            }
        })
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let settings = self.configuration(context).await?;
            let preference = self.attachment_preference(context).await?;
            let default_button = self.upload_policy().is_some() && preference != Some(false);
            let blocks = self.registrations().resolve(context).await?;
            let tags = self.tag_labels(context).await?;
            let mentions = self
                .providers()
                .resolve(context, Some(!tags.is_empty()))
                .await?
                .props(context)
                .await?;
            let (mut props, attach_files) = self
                .toolbar
                .props(
                    context,
                    &settings.plugins,
                    default_button,
                    !blocks.is_empty(),
                    !tags.is_empty(),
                )
                .await?;
            let groups = blocks.groups(context).await?;
            if !groups.is_empty() || !tags.is_empty() {
                props = props
                    .prop("activePanel", &self.active_panel, context)
                    .await?
                    .prop("stickyPanels", &self.sticky_panels, context)
                    .await?;
            }
            if !tags.is_empty() {
                props = props.insert("mergeTags", tags);
                let name = "noMergeTagSearchResultsMessage";
                props = match &self.no_merge_tags {
                    TextSetting::Plain(text) => props.prop(name, text, context).await?,
                    TextSetting::Html(html) => props.prop(name, html, context).await?,
                };
            }
            if !mentions.is_empty() {
                props = props.insert("mentions", mentions);
            }
            if !groups.is_empty() {
                props = props
                    .insert("customBlocks", groups)
                    .prop("customBlocksGrid", &self.grid, context)
                    .await?
                    .prop("searchableCustomBlocks", &self.searchable, context)
                    .await?
                    .prop("minimalCustomBlockControls", &self.minimal, context)
                    .await?;
            }
            if let Some(upload) = self.upload_policy() {
                let mut attachments = json!({
                    "enabled": !context.is_mounted() && self.save_attachment.is_some() && preference.unwrap_or(attach_files),
                    "resizableImages": self.resizable_images.resolve(context).await?,
                    "uploadingFileMessage": self.uploading_file_message.resolve(context).await?,
                    "acceptedFileTypes": upload.file_types(),
                    "minSize": upload.size_minimum(),
                    "maxSize": upload.size_limit(),
                    "direct": upload.is_direct(),
                    "chunkSize": upload.chunk_size_kilobytes(),
                });
                // A modal draft can't request metadata through the page's upload route.
                if context.is_mounted() {
                    let document = settings
                        .renderer(context.state().get(field.state_path()))
                        .storage_array();
                    let previews = image::previews(upload, context, &document).await?;
                    if !previews.is_empty() {
                        attachments["previews"] = json!(previews);
                    }
                }
                props = props.insert("fileAttachments", attachments);
            }
            props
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
                .storage_array();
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

    fn save_file_attachments<'a>(
        &'a self,
        context: &'a Context,
        value: Value,
    ) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            if let Some(save) = &self.save_attachment {
                return image::store(save, context, value).await;
            }
            Ok(value)
        })
    }

    fn validates_protected_state(&self) -> bool {
        true
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let settings = self.configuration(context).await?;
            let Some((text, document)) = settings.renderer(value.clone()).validation() else {
                return Ok(field.required_error(&Value::Null));
            };
            if !self
                .registrations()
                .allows_submission(context, field, &settings, &document)
                .await?
            {
                return Ok(Some(field.validation_message(
                    "custom_block",
                    "filament-forms::validation.rich_editor.custom_block",
                )));
            }
            if !self
                .providers()
                .allows_submission(context, field, &settings, &document)
                .await?
            {
                return Ok(Some(field.validation_message(
                    "mention",
                    "filament-forms::validation.rich_editor.mention",
                )));
            }
            let tampered = || {
                Ok(Some(field.validation_message(
                    "tampered",
                    "filament-forms::validation.tampered_file_path",
                )))
            };
            let ids = image::ids(&document);
            if !ids.is_empty() {
                if self.upload_policy().is_none() {
                    return tampered();
                }
                let upload = context.current_upload()?;
                for id in ids {
                    match upload.inspect(id).await {
                        Ok(_) => {}
                        Err(error) if matches!(error.status().as_u16(), 403 | 404 | 422) => {
                            return tampered();
                        }
                        Err(error) => return Err(error),
                    }
                }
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
    upload: Option<Arc<Upload>>,
    allowed: [bool; PROTOCOLS.len()],
    colors: Option<Arc<[(String, TextColor)]>>,
    custom_colors: bool,
    blocks: Blocks,
    mentions: mention::Providers,
    merge_tags: merge_tag::Values,
    merge_tag_labels: Arc<[merge_tag::Label]>,
    plugins: plugin::Plugins,
}

impl RichContent {
    /// Uses HTML storage and allows relative, HTTP, HTTPS, mail and telephone links.
    #[must_use]
    pub fn new() -> Self {
        Self {
            json: false,
            upload: None,
            allowed: [true; PROTOCOLS.len()],
            colors: None,
            custom_colors: false,
            blocks: Blocks::default(),
            mentions: mention::Providers::default(),
            merge_tags: merge_tag::Values::default(),
            merge_tag_labels: Arc::default(),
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

    /// Uses the policy to authorize image attachments for editors and saved content.
    #[must_use]
    pub fn upload(mut self, policy: Upload) -> Self {
        self.upload = Some(Arc::new(policy.for_attachments()));
        self
    }

    /// Removes the shared image upload policy.
    #[must_use]
    pub fn without_upload(mut self) -> Self {
        self.upload = None;
        self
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

    /// Registers the blocks available in the editor and when displaying saved content.
    ///
    /// # Panics
    /// Panics if the application registers an invalid or duplicate block ID.
    #[must_use]
    #[track_caller]
    pub fn custom_blocks(
        mut self,
        blocks: impl IntoIterator<Item = impl Into<CustomBlock>>,
    ) -> Self {
        self.blocks = Blocks::new(blocks);
        self
    }

    /// Removes all shared blocks.
    #[must_use]
    pub fn without_custom_blocks(mut self) -> Self {
        self.blocks = Blocks::default();
        self
    }

    /// Shares the providers used for editing, validation and display.
    ///
    /// # Panics
    /// Panics if an application registers a duplicate or invalid trigger.
    #[must_use]
    #[track_caller]
    pub fn mentions(mut self, providers: impl IntoIterator<Item = MentionProvider>) -> Self {
        self.mentions = mention::Providers::new(providers);
        self
    }

    /// Removes all shared providers.
    #[must_use]
    pub fn without_mentions(self) -> Self {
        self.mentions([])
    }

    /// Replaces the display values. Only IDs and picker labels reach the editor.
    #[must_use]
    pub fn merge_tags(
        mut self,
        tags: impl IntoIterator<Item = (impl Into<String>, impl Into<MergeTagValue>)>,
    ) -> Self {
        self.merge_tags = merge_tag::Values::new(tags);
        self
    }

    /// Removes shared replacements without changing explicit picker labels.
    #[must_use]
    pub fn without_merge_tags(mut self) -> Self {
        self.merge_tags = merge_tag::Values::default();
        self
    }

    /// Names tags in the editor. Each tag defaults to its ID.
    #[must_use]
    pub fn merge_tag_labels(
        mut self,
        labels: impl IntoIterator<Item = (impl Into<String>, impl Into<String>)>,
    ) -> Self {
        self.merge_tag_labels = labels
            .into_iter()
            .map(|(id, label)| merge_tag::Label {
                id: id.into(),
                label: label.into(),
            })
            .collect();
        self
    }

    /// Uses the replacement IDs as picker labels again.
    #[must_use]
    pub fn without_merge_tag_labels(mut self) -> Self {
        self.merge_tag_labels = Arc::default();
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
