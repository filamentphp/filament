use serde_json::{Map, Value};

use super::Column;
use super::column::column_context;
use crate::props::{Prop, Props};
use crate::resources::AttributeName;
use crate::support::images::{ImageSettings, Signing, image_builders};
use crate::{Attributes, Context};

/// Displays the image at a disk path, or an image for each path in a list. A value can also be
/// an absolute `http` or `https` URL, or a `data:image/` URL.
///
/// The server signs a private image for every path the column reads from a record or a
/// `state()` callback. Each image's callbacks read its path with [`Context::column_state`],
/// settings of the whole cell read the list, and all of them read the row with
/// [`Context::column_record`].
#[derive(Debug)]
pub struct ImageColumn<A = Context> {
    column: Column<A>,
}

image_builders!(
    <A> ImageColumn<A>,
    images,
    "[`Context::column_state`](crate::Context::column_state)"
);

impl<A> ImageColumn<A> {
    /// Accepts a field name or model column.
    ///
    /// # Panics
    /// Panics if the name gives a blank label.
    #[must_use]
    pub fn new(name: impl Into<AttributeName>) -> Self {
        Self::from_column(Column::custom(name, "image-column"))
    }

    /// Binds the column to the attribute that `case` describes, with the attribute's label. It's
    /// sortable when the attribute's `sortable()` is fixed at `true`.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        Self::from_column(Column::custom_from_attribute(case, "image-column"))
    }

    /// Shows the value of the attribute that `case` describes on the link to a relationship
    /// table's owner, with the attribute's label. It's shown only when the attribute's view
    /// decision allows it on the owner.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        Self::from_column(Column::custom_from_pivot_attribute(case, "image-column"))
    }

    fn from_column(mut column: Column<A>) -> Self {
        column.cell.image = Some(Box::default());
        Self { column }
    }

    fn settings(&mut self) -> &mut ImageColumnSettings {
        self.column.cell.image.get_or_insert_default()
    }

    fn images(&mut self) -> &mut ImageSettings {
        &mut self.settings().images
    }

    /// Shows text on hover and keyboard focus of each image, which names an image without alt
    /// text. Empty text shows none.
    #[must_use]
    pub fn tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.settings().tooltip = Some(tooltip.into());
        self
    }

    /// Sets the tooltip of the placeholder while the cell has no image. Blank text shows none.
    #[must_use]
    pub fn empty_tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.settings().empty_tooltip = Some(tooltip.into());
        self
    }

    /// Sets whether the images wrap onto more lines. Defaults to `false`.
    #[must_use]
    pub fn wrap(mut self, wrap: impl Into<Prop<bool>>) -> Self {
        self.settings().wrap = wrap.into();
        self
    }
}

crate::column_builders!(@base ImageColumn);
crate::column_builders!(@placeholder ImageColumn);
crate::column_builders!(@click ImageColumn);

impl<A> From<ImageColumn<A>> for Column<A> {
    fn from(column: ImageColumn<A>) -> Self {
        column.column
    }
}

/// The settings an [`ImageColumn`] adds to its [`Column`].
pub(super) struct ImageColumnSettings {
    images: ImageSettings,
    tooltip: Option<Prop<String>>,
    empty_tooltip: Option<Prop<String>>,
    wrap: Prop<bool>,
}

impl Default for ImageColumnSettings {
    fn default() -> Self {
        Self {
            images: ImageSettings::default(),
            tooltip: None,
            empty_tooltip: None,
            wrap: false.into(),
        }
    }
}

impl ImageColumnSettings {
    /// Whether any setting is an application callback, which may read the record.
    pub(super) fn uses_callbacks(&self) -> bool {
        self.images.uses_callbacks()
            || [&self.tooltip, &self.empty_tooltip]
                .into_iter()
                .flatten()
                .any(|tooltip| !tooltip.is_local())
            || !self.wrap.is_local()
    }

    /// The cell's props, with `items` and only the settings that differ from the browser's
    /// defaults, and whether the cell has no images. Every image is signed, since the server
    /// read them all.
    pub(super) async fn render(
        &self,
        context: &Context,
        state: Value,
    ) -> laravel::Result<(Map<String, Value>, bool)> {
        if let Some(problem) = self.images.expression_problem() {
            return Err(laravel::Error::msg(problem));
        }
        let state = ImageSettings::normalize(state)?;
        let context = column_context(context, &state);
        let images = state.as_array().map_or(&[][..], Vec::as_slice);
        let tooltip = self.tooltip.as_ref();
        let props = self
            .images
            .props(
                Props::new(),
                &context,
                images,
                column_context,
                Signing::Any,
                |props, context| async move {
                    let Some(tooltip) = tooltip else {
                        return Ok(props);
                    };
                    let tooltip = tooltip.resolve(&context).await?;
                    Ok(if tooltip.trim().is_empty() {
                        props
                    } else {
                        props.insert("tooltip", tooltip)
                    })
                },
            )
            .await?;
        let mut props = props.values;
        if self.wrap.resolve(&context).await? {
            props.insert("wrap".to_owned(), Value::Bool(true));
        }
        props.retain(|name, value| {
            name == "items" || !matches!(value, Value::Null | Value::Bool(false))
        });
        let missing = props
            .get("items")
            .and_then(Value::as_array)
            .is_some_and(Vec::is_empty);
        if missing && let Some(tooltip) = &self.empty_tooltip {
            let tooltip = tooltip
                .resolve(&column_context(&context, &Value::Null))
                .await?;
            if !tooltip.trim().is_empty() {
                props.insert("emptyTooltip".to_owned(), Value::String(tooltip));
            }
        }
        Ok((props, missing))
    }
}
