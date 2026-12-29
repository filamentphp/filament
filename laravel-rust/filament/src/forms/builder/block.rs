use std::borrow::Cow;
use std::collections::HashSet;
use std::sync::Arc;

use laravel::auth::Access;
use serde_json::{Map, Value};

use crate::forms::{IntoRepeaterLabel, get_path};
use crate::props::{Prop, default_label};
use crate::schemas::{ComponentSchema, GridSetting, InvalidArguments, Layout};
use crate::{Context, HtmlString, Schema, localization};

/// A named block type in a [`Builder`](super::Builder), or a picker group of block types.
#[derive(Clone, Debug)]
pub struct Block {
    pub(super) name: String,
    children: Option<Vec<Self>>,
    configured: bool,
    pub(super) schema: Prop<Schema>,
    layout: Layout,
    label: Prop<String>,
    translate_label: Prop<bool>,
    pub(super) hidden_label: Prop<bool>,
    pub(super) icon: Prop<Option<String>>,
    pub(super) preview: Prop<Option<String>>,
    pub(super) hidden: Prop<bool>,
    authorization: Prop<Access>,
    pub(super) maximum: Prop<Option<u32>>,
}

impl Block {
    /// The unique type stored with each item. The label defaults to the name in sentence case.
    #[must_use]
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            name: name.into(),
            children: None,
            configured: false,
            schema: Prop::fixed(Schema::default()),
            layout: Layout::default(),
            label: Prop::fixed(String::new()),
            translate_label: false.into(),
            hidden_label: false.into(),
            icon: Prop::fixed(None),
            preview: Prop::fixed(None),
            hidden: false.into(),
            authorization: Access::allow().into(),
            maximum: Prop::fixed(None),
        }
    }

    /// Groups blocks under a picker heading. Apply settings to individual blocks, not the group.
    #[must_use]
    pub fn group(label: impl Into<String>, blocks: impl IntoIterator<Item = Self>) -> Self {
        Self {
            children: Some(blocks.into_iter().collect()),
            ..Self::new(label)
        }
    }

    // A group cannot silently discard a block's settings, especially authorization.
    fn settings(&mut self) -> &mut Self {
        self.configured = true;
        self
    }

    /// Sets the fields and layout, fixed or resolved inside this block's `data`.
    #[must_use]
    pub fn schema<Kind>(mut self, schema: impl Into<ComponentSchema<Kind>>) -> Self {
        self.settings().schema = schema.into().0;
        self
    }

    /// Overrides the block schema's columns, merging breakpoints as in [`Schema::columns`].
    ///
    /// # Panics
    ///
    /// Panics for a zero count or an empty array.
    #[must_use]
    pub fn columns(mut self, columns: impl Into<GridSetting<usize>>) -> Self {
        self.settings().layout.columns.merge(columns.into());
        self
    }

    crate::component_builders!(@spacing self, self.settings().layout);

    pub(super) async fn resolved_schema(&self, context: &Context) -> laravel::Result<Schema> {
        let mut schema = self.schema.resolve(context).await?;
        schema.layout.apply_overrides(&self.layout);
        Ok(schema)
    }

    /// Sets the picker and header label. A blank label falls back to the block name.
    #[must_use]
    pub fn label<Kind>(mut self, label: impl IntoBlockText<Kind>) -> Self {
        self.settings().label = label.into_block_text();
        self
    }

    /// Looks up the resolved label in the request's language.
    #[must_use]
    pub fn translate_label(mut self, translate: impl Into<Prop<bool>>) -> Self {
        self.settings().translate_label = translate.into();
        self
    }

    /// Hides this block's header label without hiding its picker label.
    #[must_use]
    pub fn hidden_label(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.settings().hidden_label = hidden.into();
        self
    }

    /// Sets a registered icon name or a Heroicon.
    #[must_use]
    pub fn icon<Kind>(mut self, icon: impl IntoRepeaterLabel<Kind>) -> Self {
        self.settings().icon = icon.into_repeater_label();
        self
    }

    /// Clears the icon.
    #[must_use]
    pub fn without_icon(mut self) -> Self {
        self.settings().icon = Prop::fixed(None);
        self
    }

    /// Sets the name of a registered React preview. Return `None` to show the fields inline.
    #[must_use]
    pub fn preview(mut self, preview: impl Into<Prop<Option<String>>>) -> Self {
        self.settings().preview = preview.into();
        self
    }

    /// Shows the fields inline even when previews are enabled.
    #[must_use]
    pub fn without_preview(mut self) -> Self {
        self.settings().preview = Prop::fixed(None);
        self
    }

    /// Hides the block without discarding existing items or restricting access.
    #[must_use]
    pub fn hidden(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.settings().hidden = hidden.into();
        self
    }

    /// Shows the block while the condition holds. Replaces [`Self::hidden`].
    #[must_use]
    pub fn visible(self, visible: impl Into<Prop<bool>>) -> Self {
        self.hidden(!visible.into())
    }

    /// Checks access before resolving the schema, including for existing items.
    #[must_use]
    pub fn authorize(mut self, decision: impl Into<Prop<Access>>) -> Self {
        self.settings().authorization = decision.into();
        self
    }

    /// The application's decision, retaining any denial message and status.
    ///
    /// # Errors
    /// Returns failures from the authorization callback.
    pub async fn authorization_response(&self, context: &Context) -> laravel::Result<Access> {
        self.authorization.resolve(context).await
    }

    /// Limits this type independently of the total. Zero allows no items of this type.
    #[must_use]
    pub fn max_items(mut self, maximum: impl Into<Prop<Option<u32>>>) -> Self {
        self.settings().maximum = maximum.into();
        self
    }

    /// Removes the per-type limit.
    #[must_use]
    pub fn without_max_items(mut self) -> Self {
        self.settings().maximum = Prop::fixed(None);
        self
    }

    pub(super) async fn resolved_label(&self, context: &Context) -> laravel::Result<String> {
        let label = self.label.resolve(context).await?;
        let label = if label.trim().is_empty() {
            default_label(&self.name)
        } else {
            label
        };
        Ok(if self.translate_label.resolve(context).await? {
            localization::get(&label)
        } else {
            label
        })
    }

    pub(super) async fn at_limit(&self, context: &Context, path: &str) -> laravel::Result<bool> {
        let Some(maximum) = self.maximum.resolve(context).await? else {
            return Ok(false);
        };
        let state = context.state().snapshot();
        Ok(self.count(get_path(&state, path).and_then(Value::as_object)) >= maximum as usize)
    }

    pub(super) fn count(&self, items: Option<&Map<String, Value>>) -> usize {
        items
            .into_iter()
            .flat_map(Map::values)
            .filter(|item| item["type"] == self.name)
            .count()
    }
}

impl From<Vec<Block>> for Prop<Vec<Block>> {
    fn from(blocks: Vec<Block>) -> Self {
        Self::fixed(blocks)
    }
}

impl<const N: usize> From<[Block; N]> for Prop<Vec<Block>> {
    fn from(blocks: [Block; N]) -> Self {
        Self::fixed(blocks.into())
    }
}

/// Plain text or the text of an HTML label. `Kind` is inferred.
pub trait IntoBlockText<Kind> {
    #[doc(hidden)]
    fn into_block_text(self) -> Prop<String>;
}

impl<T: Into<Prop<String>>> IntoBlockText<String> for T {
    fn into_block_text(self) -> Prop<String> {
        self.into()
    }
}

impl<T: Into<Prop<HtmlString>>> IntoBlockText<HtmlString> for T {
    fn into_block_text(self) -> Prop<String> {
        let html = self.into();
        Prop::from(move |context: Context| {
            let html = html.clone();
            async move { Ok(html.resolve(&context).await?.plain().to_owned()) }
        })
    }
}

/// Slots and item schemas share fixed definitions without copying the catalogue per item.
#[derive(Clone, Debug)]
pub(super) struct Catalogue(pub(super) Arc<Prop<Vec<Block>>>);

impl Catalogue {
    pub(super) fn entries(blocks: &[Block]) -> impl Iterator<Item = (&Block, Option<&str>)> {
        blocks
            .iter()
            .filter(|block| block.children.is_none())
            .map(|block| (block, None))
            .chain(blocks.iter().flat_map(|group| {
                group
                    .children
                    .iter()
                    .flatten()
                    .map(|block| (block, Some(group.name.as_str())))
            }))
    }

    pub(super) fn validate(blocks: &[Block]) -> Result<(), &'static str> {
        if blocks
            .iter()
            .any(|block| block.children.is_some() && block.configured)
        {
            return Err("apply builder block settings to individual blocks, not a group");
        }
        let mut names = HashSet::new();
        for (block, _) in Self::entries(blocks) {
            if block.children.is_some() {
                return Err("builder groups cannot contain groups");
            }
            if block.name.trim().is_empty() || !names.insert(&block.name) {
                return Err("each builder block needs a unique nonblank name");
            }
            if block.preview.is_expression() {
                return Err("preview() does not accept an expression");
            }
        }
        Ok(())
    }

    pub(super) async fn resolve(&self, context: &Context) -> laravel::Result<Cow<'_, [Block]>> {
        if let Some(blocks) = self.0.value() {
            return Ok(Cow::Borrowed(blocks));
        }
        let blocks = self.0.resolve(context).await?;
        Self::validate(&blocks).map_err(laravel::Error::msg)?;
        Ok(Cow::Owned(blocks))
    }

    pub(super) async fn select(
        &self,
        context: &Context,
        name: Option<&str>,
    ) -> laravel::Result<Block> {
        let blocks = self.resolve(context).await?;
        let block = Self::entries(&blocks)
            .find_map(|(block, _)| (Some(block.name.as_str()) == name).then_some(block))
            .ok_or_else(|| {
                InvalidArguments("filament-forms::validation.builder.invalid_block").error(context)
            })?;
        block.authorization_response(context).await?.authorize()?;
        Ok(block.clone())
    }
}
