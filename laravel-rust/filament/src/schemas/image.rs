use std::sync::Arc;

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use super::{Component, CustomComponent};
use crate::props::{Prop, Props};
use crate::{Alignment, Context};

/// An image width or height, in pixels or as a CSS dimension.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(untagged)]
pub enum ImageDimension {
    /// A number of pixels.
    Pixels(u32),
    /// A CSS dimension, such as `"8rem"` or `"auto"`.
    Css(String),
}

impl From<u32> for ImageDimension {
    fn from(pixels: u32) -> Self {
        Self::Pixels(pixels)
    }
}

impl From<String> for ImageDimension {
    fn from(dimension: String) -> Self {
        Self::Css(dimension)
    }
}

impl From<&str> for ImageDimension {
    fn from(dimension: &str) -> Self {
        Self::Css(dimension.to_owned())
    }
}

impl From<ImageDimension> for Prop<ImageDimension> {
    fn from(dimension: ImageDimension) -> Self {
        Self::fixed(dimension)
    }
}

impl From<u32> for Prop<ImageDimension> {
    fn from(pixels: u32) -> Self {
        Self::fixed(pixels.into())
    }
}

impl From<String> for Prop<ImageDimension> {
    fn from(dimension: String) -> Self {
        Self::fixed(dimension.into())
    }
}

impl From<&str> for Prop<ImageDimension> {
    fn from(dimension: &str) -> Self {
        Self::fixed(dimension.into())
    }
}

/// Displays an image with required alternative text, or empty text for decoration.
#[derive(Clone, Debug)]
pub struct Image {
    component: CustomComponent,
    settings: Settings,
}

crate::component_builders!(Image);

impl Image {
    /// Creates an image. Pass empty alternative text for a decorative image.
    #[must_use]
    pub fn new(url: impl Into<Prop<String>>, alt: impl Into<Prop<String>>) -> Self {
        Self {
            component: CustomComponent::new("image", ()),
            settings: Settings {
                url: url.into(),
                alt: alt.into(),
                image_width: None,
                image_height: "8rem".into(),
                alignment: Alignment::Start.into(),
                tooltip: None,
                circular: false.into(),
            },
        }
    }

    /// Replaces the image URL with text, a callback or an expression.
    #[must_use]
    pub fn url(mut self, url: impl Into<Prop<String>>) -> Self {
        self.settings.url = url.into();
        self
    }

    /// Replaces the alternative text. Empty text marks a decorative image.
    #[must_use]
    pub fn alt(mut self, alt: impl Into<Prop<String>>) -> Self {
        self.settings.alt = alt.into();
        self
    }

    /// Sets the width in pixels or CSS units, from a value, callback or expression.
    #[must_use]
    pub fn image_width(mut self, width: impl Into<Prop<ImageDimension>>) -> Self {
        self.settings.image_width = Some(width.into());
        self
    }

    /// Restores automatic width.
    #[must_use]
    pub fn without_image_width(mut self) -> Self {
        self.settings.image_width = None;
        self
    }

    /// Sets the height in pixels or CSS units, from a value, callback or expression.
    #[must_use]
    pub fn image_height(mut self, height: impl Into<Prop<ImageDimension>>) -> Self {
        self.settings.image_height = height.into();
        self
    }

    /// Restores the default height of `8rem`.
    #[must_use]
    pub fn without_image_height(mut self) -> Self {
        self.settings.image_height = "8rem".into();
        self
    }

    /// Replaces both dimensions with the same value, callback or expression.
    #[must_use]
    pub fn image_size(self, size: impl Into<Prop<ImageDimension>>) -> Self {
        let size = size.into();
        self.image_width(size.clone()).image_height(size)
    }

    /// Sets horizontal alignment. Defaults to [`Alignment::Start`].
    #[must_use]
    pub fn alignment(mut self, alignment: impl Into<Prop<Alignment>>) -> Self {
        self.settings.alignment = alignment.into();
        self
    }

    /// Aligns the image to the logical start.
    #[must_use]
    pub fn align_start(self) -> Self {
        self.alignment(Alignment::Start)
    }

    /// Centers the image.
    #[must_use]
    pub fn align_center(self) -> Self {
        self.alignment(Alignment::Center)
    }

    /// Aligns the image to the logical end.
    #[must_use]
    pub fn align_end(self) -> Self {
        self.alignment(Alignment::End)
    }

    /// Aligns the image to the left.
    #[must_use]
    pub fn align_left(self) -> Self {
        self.alignment(Alignment::Left)
    }

    /// Aligns the image to the right.
    #[must_use]
    pub fn align_right(self) -> Self {
        self.alignment(Alignment::Right)
    }

    /// Sets tooltip text, a callback or an expression.
    #[must_use]
    pub fn tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.settings.tooltip = Some(tooltip.into());
        self
    }

    /// Removes the tooltip.
    #[must_use]
    pub fn without_tooltip(mut self) -> Self {
        self.settings.tooltip = None;
        self
    }

    /// Sets whether the image is circular. Defaults to `false`.
    #[must_use]
    pub fn circular(mut self, circular: impl Into<Prop<bool>>) -> Self {
        self.settings.circular = circular.into();
        self
    }
}

impl From<Image> for Component {
    fn from(image: Image) -> Self {
        let Image {
            mut component,
            settings,
        } = image;
        component.assert_leaf(&[]);
        component.supports_local_items = settings.is_local();

        if let Some(props) = settings.fixed() {
            return component.props(props).into();
        }

        let settings = Arc::new(settings);
        component
            .props(move |context: Context| {
                let settings = Arc::clone(&settings);
                async move { settings.props(&context).await }
            })
            .into()
    }
}

#[derive(Clone, Debug)]
struct Settings {
    url: Prop<String>,
    alt: Prop<String>,
    image_width: Option<Prop<ImageDimension>>,
    image_height: Prop<ImageDimension>,
    alignment: Prop<Alignment>,
    tooltip: Option<Prop<String>>,
    circular: Prop<bool>,
}

impl Settings {
    fn is_local(&self) -> bool {
        self.url.is_local()
            && self.alt.is_local()
            && self.image_width.as_ref().is_none_or(Prop::is_local)
            && self.image_height.is_local()
            && self.alignment.is_local()
            && self.tooltip.as_ref().is_none_or(Prop::is_local)
            && self.circular.is_local()
    }

    fn fixed(&self) -> Option<Value> {
        Some(json!({
            "url": self.url.value()?,
            "alt": self.alt.value()?,
            "imageWidth": match &self.image_width {
                Some(width) => Some(width.value()?),
                None => None,
            },
            "imageHeight": self.image_height.value()?,
            "alignment": self.alignment.value()?,
            "tooltip": match &self.tooltip {
                Some(tooltip) => Some(tooltip.value()?),
                None => None,
            },
            "circular": self.circular.value()?,
        }))
    }

    async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let mut props = Props::new()
            .insert("imageWidth", None::<ImageDimension>)
            .insert("tooltip", None::<String>)
            .prop("url", &self.url, context)
            .await?
            .prop("alt", &self.alt, context)
            .await?
            .prop("imageHeight", &self.image_height, context)
            .await?
            .prop("alignment", &self.alignment, context)
            .await?
            .prop("circular", &self.circular, context)
            .await?;
        if let Some(width) = &self.image_width {
            props = props.prop("imageWidth", width, context).await?;
        }
        if let Some(tooltip) = &self.tooltip {
            props = props.prop("tooltip", tooltip, context).await?;
        }
        Ok(props)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    #[should_panic(expected = "image does not support child schemas")]
    fn images_reject_child_schemas() {
        let image = Image::new("/image.png", "Image").schema(["Not a child"]);
        let _: Component = image.into();
    }

    #[test]
    #[should_panic(expected = "image does not support child schemas")]
    fn images_reject_slots() {
        let image = Image::new("/image.png", "Image").slot("footer", ["Not a child"]);
        let _: Component = image.into();
    }
}
