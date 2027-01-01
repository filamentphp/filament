use serde_json::Value;

use super::Entry;
use super::entry::{Settings, item_context};
use crate::props::{Prop, Props, non_empty};
use crate::resources::AttributeName;
use crate::schemas::{Component, CustomComponent};
use crate::support::images::{ImageSettings, Signing, image_builders};
use crate::{Attributes, Context};

/// Displays the image at a disk path, or an image for each path in a list. A state can also
/// be an absolute `http` or `https` URL, or a `data:image/` URL. Each image's callbacks read
/// its path from [`Context::entry_state`].
#[derive(Clone, Debug)]
pub struct ImageEntry {
    component: Entry,
}

crate::entry_builders!(ImageEntry);
image_builders!(
    ImageEntry,
    images,
    "[`Context::entry_state`](crate::Context::entry_state)"
);

impl ImageEntry {
    /// Selects a path or typed model column.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank.
    #[must_use]
    pub fn new(path: impl Into<AttributeName<String>>) -> Self {
        Self::custom(path, CustomComponent::new("image-entry", ()))
    }

    /// Selects the field and label of an attribute.
    ///
    /// # Panics
    ///
    /// Panics if any segment of the name or the generated label is blank.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        let mut component =
            Entry::custom_from_attribute(case, CustomComponent::new("image-entry", ()));
        component.image_mut();
        Self { component }
    }

    /// Adds the image entry's settings to a custom component.
    ///
    /// # Panics
    ///
    /// Panics under the same conditions as [`Self::new`].
    #[must_use]
    pub fn custom(path: impl Into<AttributeName<String>>, component: CustomComponent) -> Self {
        let mut component = Entry::custom(path.into().name, component);
        component.image_mut();
        Self { component }
    }

    /// Sets whether the images wrap onto a new line when they don't fit. Defaults to `true`.
    #[must_use]
    pub fn wrap(mut self, wrap: impl Into<Prop<bool>>) -> Self {
        self.component.image_mut().wrap = wrap.into();
        self
    }

    fn images(&mut self) -> &mut ImageSettings {
        &mut self.component.image_mut().images
    }
}

impl From<ImageEntry> for Component {
    fn from(entry: ImageEntry) -> Self {
        entry.component.into_list_component()
    }
}

#[derive(Clone, Debug)]
pub(super) struct ImageEntrySettings {
    images: ImageSettings,
    wrap: Prop<bool>,
}

impl ImageEntrySettings {
    pub(super) fn expression_problem(&self) -> Option<&'static str> {
        self.images.expression_problem()
    }

    pub(super) async fn props(
        &self,
        props: Props,
        context: &Context,
        entry: &Settings,
        signing: Signing<'_>,
    ) -> laravel::Result<Props> {
        let props = props
            .insert("tooltip", Value::Null)
            .insert("url", Value::Null)
            .prop("openUrlInNewTab", &entry.open_url_in_new_tab, context)
            .await?
            .prop("wrap", &self.wrap, context)
            .await?;
        let images = context
            .entry_state()
            .as_array()
            .map_or(&[][..], Vec::as_slice);
        let mut props = self
            .images
            .props(
                props,
                context,
                images,
                item_context,
                signing,
                |props, context| async move {
                    props
                        .prop_map("tooltip", &entry.tooltip, &context, non_empty)
                        .await?
                        .prop_map("url", &entry.url, &context, non_empty)
                        .await
                },
            )
            .await?;

        // Without an image, the placeholder takes the entry's link and empty tooltip.
        if props
            .values
            .get("items")
            .and_then(Value::as_array)
            .is_some_and(Vec::is_empty)
        {
            props = props
                .prop_map("url", &entry.url, context, non_empty)
                .await?;
            if let Some(tooltip) = &entry.empty_tooltip {
                props = props
                    .prop_map("emptyTooltip", tooltip, context, non_empty)
                    .await?;
            }
        }
        Ok(props)
    }
}

impl Default for ImageEntrySettings {
    fn default() -> Self {
        Self {
            images: ImageSettings::default(),
            wrap: true.into(),
        }
    }
}
