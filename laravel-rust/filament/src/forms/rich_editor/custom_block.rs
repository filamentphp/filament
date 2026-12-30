use std::collections::{BTreeMap, HashMap, HashSet};
use std::fmt::{self, Write as _};
use std::sync::Arc;

use bigdecimal::ToPrimitive;
use laravel::str::Str;
use laravel_core::html::escape;
use serde_json::{Number, Value, json};

use super::{ResolvedField, RichContent, renderer};
use crate::actions::{Action, ActionFormModal};
use crate::localization;
use crate::props::Prop;
use crate::schemas::{Method, Modal};
use crate::{Context, Width};

/// An application block stored as an ID and untrusted settings. Escape user input in both
/// HTML methods: the renderer and editor trust the returned application markup.
pub trait RichContentCustomBlock: Send + Sync + 'static {
    /// The stable identifier stored in the document.
    fn id(&self) -> &str;

    /// The picker label, derived from the ID by default.
    fn label(&self) -> String {
        self.id().headline()
    }

    /// An optional registered icon name.
    fn icon(&self) -> Option<String> {
        None
    }

    /// Set an action schema to collect settings before insertion and allow editing.
    fn configure_editor_action(&self, action: Action) -> Action {
        action
    }

    /// The label for this instance in the editor.
    fn preview_label(&self, _config: &Value) -> String {
        self.label()
    }

    /// Trusted markup for the editor, or `None` to show just the label.
    fn to_preview_html(&self, _config: &Value) -> Option<String> {
        None
    }

    /// Whether the preview uses the editor's typography.
    fn should_apply_prose_styling_to_preview(&self, _config: &Value) -> bool {
        false
    }

    /// Trusted markup for display, with additional server-only data.
    fn to_html(&self, _config: &Value, _data: &Value) -> Option<String> {
        None
    }

    /// Groups this block under a picker heading.
    #[must_use]
    fn group(self, label: impl Into<String>) -> CustomBlock
    where
        Self: Sized,
    {
        CustomBlock::from(self).group(label)
    }

    /// Supplies fixed or lazy data for display only.
    #[must_use]
    fn data(self, data: impl Into<CustomBlockData>) -> CustomBlock
    where
        Self: Sized,
    {
        CustomBlock::from(self).data(data)
    }
}

/// Additional data passed to a block's `to_html()`, never its editor preview.
#[derive(Clone)]
pub struct CustomBlockData(Arc<dyn Fn() -> Value + Send + Sync>);

impl fmt::Debug for CustomBlockData {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("CustomBlockData")
            .finish_non_exhaustive()
    }
}

impl From<Value> for CustomBlockData {
    fn from(data: Value) -> Self {
        Self(Arc::new(move || data.clone()))
    }
}

impl<F: Fn() -> Value + Send + Sync + 'static> From<F> for CustomBlockData {
    fn from(data: F) -> Self {
        Self(Arc::new(data))
    }
}

/// A registration for combining different block types, picker groups and render data.
#[derive(Clone)]
pub struct CustomBlock {
    block: Arc<dyn RichContentCustomBlock>,
    group: String,
    data: Option<CustomBlockData>,
}

impl CustomBlock {
    /// Changes the group heading. An empty heading places the block first, without a group.
    #[must_use]
    pub fn group(mut self, label: impl Into<String>) -> Self {
        self.group = label.into();
        self
    }

    /// Replaces the JSON object or closure supplying data when this block is rendered.
    #[must_use]
    pub fn data(mut self, data: impl Into<CustomBlockData>) -> Self {
        self.data = Some(data.into());
        self
    }

    fn action(&self) -> Action {
        let mut name = "customBlock_".to_owned();
        for byte in self.block.id().bytes() {
            let _ = write!(name, "{byte:02x}");
        }
        let submit = |context: Context| async move {
            let editing = context.arguments().get("mode").and_then(Value::as_str) == Some("edit");
            Ok(localization::get(if editing {
                "filament-forms::components.rich_editor.actions.custom_block.modal.actions.save.label"
            } else {
                "filament-forms::components.rich_editor.actions.custom_block.modal.actions.insert.label"
            }))
        };
        self.block.configure_editor_action(
            Action::new(name)
                .label(self.block.label())
                .modal(Modal::new().width(Width::Large).submit_action_label(submit))
                .fill_form_from_argument("config")
                .action(Method::write(|_, data: Value| async move { Ok(data) })),
        )
    }
}

impl fmt::Debug for CustomBlock {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("CustomBlock")
            .field("id", &self.block.id())
            .field("group", &self.group)
            .finish_non_exhaustive()
    }
}

impl<B: RichContentCustomBlock> From<B> for CustomBlock {
    fn from(block: B) -> Self {
        Self {
            block: Arc::new(block),
            group: String::new(),
            data: None,
        }
    }
}

#[derive(Clone, Debug, Default)]
pub(super) struct Blocks(Arc<[CustomBlock]>);

impl Blocks {
    #[track_caller]
    pub(super) fn new(blocks: impl IntoIterator<Item = impl Into<CustomBlock>>) -> Self {
        let blocks = Self::collect(blocks);
        if let Err(error) = blocks.validate() {
            panic!("{error}");
        }
        blocks
    }

    // Fields report configuration errors at startup or when resolving a dynamic list.
    fn collect(blocks: impl IntoIterator<Item = impl Into<CustomBlock>>) -> Self {
        Self(blocks.into_iter().map(Into::into).collect())
    }

    pub(super) fn is_empty(&self) -> bool {
        self.0.is_empty()
    }

    pub(super) fn validate(&self) -> Result<(), &'static str> {
        let mut seen = HashSet::new();
        for registration in self.0.iter() {
            let id = registration.block.id();
            if !valid_id(id) || !seen.insert(id) {
                return Err("each custom block needs a unique, non-empty ID");
            }
        }
        Ok(())
    }

    pub(super) async fn actions(
        &self,
        context: &Context,
        defaults: &mut BTreeMap<String, Modal>,
    ) -> laravel::Result<()> {
        for registration in self.0.iter() {
            if let ActionFormModal::Dialog { name, modal } =
                registration.action().action_form_modal(context).await?
            {
                defaults.insert(name, *modal);
            }
        }
        Ok(())
    }

    pub(super) async fn groups(&self, context: &Context) -> laravel::Result<Vec<Value>> {
        let mut groups = vec![("", Vec::new())];
        for registration in self.0.iter() {
            let action = registration.action();
            let modal = action.action_form_modal(context).await?;
            if matches!(modal, ActionFormModal::Unavailable) {
                continue;
            }
            let block = &registration.block;
            let mut item = json!({"id":block.id(), "label":block.label(), "icon":block.icon()});
            if let ActionFormModal::Dialog { name, .. } = modal {
                item["action"] = name.into();
                if !action.has_action_schema() {
                    item["confirmationOnly"] = true.into();
                }
            }
            if let Some((_, items)) = groups
                .iter_mut()
                .find(|(label, _)| *label == registration.group)
            {
                items.push(item);
            } else {
                groups.push((&registration.group, vec![item]));
            }
        }
        Ok(groups
            .into_iter()
            .filter(|(_, items)| !items.is_empty())
            .map(|(label, blocks)| json!({"label":label, "blocks":blocks}))
            .collect())
    }

    fn availability(&self) -> Availability<'_> {
        Availability(
            self.0
                .iter()
                .map(|registration| (registration.block.id(), (registration, None)))
                .collect(),
        )
    }

    async fn previews(&self, context: &Context, items: &[Value]) -> laravel::Result<Vec<Value>> {
        let mut previews = Vec::new();
        let mut available = self.availability();
        for item in items {
            let (Some(id), Some(key)) = (item["id"].as_str(), item["key"].as_i64()) else {
                continue;
            };
            let settings = &item["config"];
            if !settings.is_null() && !settings.is_object() && !settings.is_array() {
                continue;
            }
            let Some(registration) = available.get(context, id).await? else {
                continue;
            };
            let block = &registration.block;
            let config = configuration(settings);
            previews.push(json!({
                "key":key, "label":block.preview_label(&config), "preview":block.to_preview_html(&config),
                "shouldApplyProseStylingToPreview":block.should_apply_prose_styling_to_preview(&config),
            }));
        }
        Ok(previews)
    }

    pub(super) fn html(&self, attrs: &Value, storage: bool) -> Option<String> {
        let id = attrs["id"].as_str()?;
        let config = &attrs["config"];
        if storage {
            return Some(format!(
                r#"<div data-type="customBlock" data-id="{}" data-config="{}"></div>"#,
                escape(id),
                escape(&config.to_string())
            ));
        }
        let registration = self
            .0
            .iter()
            .find(|registration| registration.block.id() == id)?;
        let data = registration
            .data
            .as_ref()
            .map_or_else(|| json!({}), |data| (data.0)());
        registration.block.to_html(config, &data)
    }
}

struct Availability<'a>(HashMap<&'a str, (&'a CustomBlock, Option<bool>)>);

impl<'a> Availability<'a> {
    async fn get(
        &mut self,
        context: &Context,
        id: &str,
    ) -> laravel::Result<Option<&'a CustomBlock>> {
        let Some((registration, allowed)) = self.0.get_mut(id) else {
            return Ok(None);
        };
        if allowed.is_none() {
            *allowed = Some(!matches!(
                registration.action().action_form_modal(context).await?,
                ActionFormModal::Unavailable
            ));
        }
        Ok((*allowed == Some(true)).then_some(*registration))
    }
}

/// Fixed or contextual block registrations on a rich editor.
#[derive(Clone, Debug)]
pub struct RichContentCustomBlocks(pub(super) Prop<Option<Blocks>>);

impl<B: Into<CustomBlock>, const N: usize> From<[B; N]> for RichContentCustomBlocks {
    fn from(blocks: [B; N]) -> Self {
        Self(Prop::fixed(Some(Blocks::collect(blocks))))
    }
}

impl<B: Into<CustomBlock>> From<Vec<B>> for RichContentCustomBlocks {
    fn from(blocks: Vec<B>) -> Self {
        Self(Prop::fixed(Some(Blocks::collect(blocks))))
    }
}

struct Selection(Option<Blocks>);

impl<B: Into<CustomBlock>> From<Vec<B>> for Selection {
    fn from(blocks: Vec<B>) -> Self {
        Self(Some(Blocks::collect(blocks)))
    }
}

impl<B: Into<CustomBlock>> From<Option<Vec<B>>> for Selection {
    fn from(blocks: Option<Vec<B>>) -> Self {
        Self(blocks.map(Blocks::collect))
    }
}

impl<F, Fut, B> From<F> for RichContentCustomBlocks
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<B>> + Send + 'static,
    B: Into<Selection>,
{
    fn from(callback: F) -> Self {
        Self(Prop::from(move |context| {
            let blocks = callback(context);
            async move { Ok(blocks.await?.into().0) }
        }))
    }
}

#[derive(Clone, Debug, Default)]
pub(super) struct Registrations {
    pub shared: Blocks,
    pub local: Option<RichContentCustomBlocks>,
}

impl Registrations {
    pub(super) fn configured(&self) -> bool {
        self.local.is_some() || !self.shared.is_empty()
    }

    pub(super) async fn resolve(&self, context: &Context) -> laravel::Result<Blocks> {
        let blocks = match &self.local {
            Some(local) => local.0.resolve(context).await?,
            None => None,
        }
        .unwrap_or_else(|| self.shared.clone());
        blocks.validate().map_err(laravel::Error::msg)?;
        Ok(blocks)
    }

    pub(super) async fn allows_submission(
        &self,
        context: &Context,
        field: &ResolvedField,
        content: &RichContent,
        document: &Value,
    ) -> laravel::Result<bool> {
        let mut submitted = settings(document).peekable();
        if submitted.peek().is_none() {
            return Ok(true);
        }
        let Some(initial) = field.initial_value() else {
            return Ok(true);
        };
        let blocks = self.resolve(context).await?;
        let mut available = blocks.availability();
        // `Value` hashes and compares objects independently of key order, but preserves list order.
        let mut unavailable = HashMap::new();
        for (id, config) in submitted {
            if available.get(context, id).await?.is_none() {
                *unavailable
                    .entry((id, comparison_value(config)))
                    .or_insert(0_usize) += 1;
            }
        }
        if unavailable.is_empty() {
            return Ok(true);
        }

        let original = content.renderer(initial.await?).to_array();
        for (id, config) in settings(&original) {
            if let Some(count) = unavailable.get_mut(&(id, comparison_value(config))) {
                *count = count.saturating_sub(1);
            }
        }
        Ok(unavailable.values().all(|&count| count == 0))
    }

    pub(super) fn previews(self) -> Method {
        Method::new(move |context, arguments: Value| {
            let registrations = self.clone();
            async move {
                let items = arguments["customBlocks"]
                    .as_array()
                    .filter(|items| items.len() <= 100)
                    .ok_or_else(|| laravel::abort(422))?;
                registrations
                    .resolve(&context)
                    .await?
                    .previews(&context, items)
                    .await
            }
        })
    }
}

fn settings(document: &Value) -> impl Iterator<Item = (&str, &Value)> {
    renderer::nodes(document)
        .filter(|node| node["type"] == "customBlock")
        .filter_map(|node| Some((node["attrs"]["id"].as_str()?, &node["attrs"]["config"])))
}

// The browser writes `2.0` as `2`. Convert whole floats, never integers to floats:
// adjacent large integer IDs must remain distinct.
fn comparison_value(value: &Value) -> Value {
    match value {
        Value::Object(fields) => Value::Object(
            fields
                .iter()
                .map(|(key, value)| (key.clone(), comparison_value(value)))
                .collect(),
        ),
        Value::Array(items) => Value::Array(items.iter().map(comparison_value).collect()),
        Value::Number(number)
            if number.is_f64()
                && let Some(float) = number.as_f64()
                && float.fract() == 0.0
                && let Some(whole) = float.to_i128().and_then(Number::from_i128) =>
        {
            Value::Number(whole)
        }
        _ => value.clone(),
    }
}

pub(super) fn valid_id(id: &str) -> bool {
    !id.trim().is_empty() && !id.contains(char::is_control) && !id.contains('\u{fffd}')
}

pub(super) fn configuration(value: &Value) -> Value {
    fn fits(value: &Value, depth: usize) -> bool {
        match value {
            Value::Array(values) => depth < 63 && values.iter().all(|item| fits(item, depth + 1)),
            Value::Object(values) => {
                depth < 63 && values.values().all(|item| fits(item, depth + 1))
            }
            _ => true,
        }
    }
    if value.is_object() && fits(value, 0) {
        value.clone()
    } else {
        json!({})
    }
}
