use serde_json::{Map, Value};

use super::Column;
use super::column::column_context;
use crate::props::{Prop, unless_empty};
use crate::resources::AttributeName;
use crate::support::format;
use crate::support::text::COPY_MESSAGE;
use crate::{Attributes, Context};

/// Displays a swatch for a CSS color, or a row of swatches for a list. The server sends each
/// value as trimmed text without checking it; the browser paints only literal CSS colors.
///
/// Callbacks read the whole value with [`Context::column_state`], except [`Self::tooltip`],
/// [`Self::copyable`], [`Self::copy_message`] and [`Self::copyable_state`], which receive each
/// color. They read the row with [`Context::column_record`], which holds other fields once
/// [`Self::requires`] selects them.
#[derive(Debug)]
pub struct ColorColumn<A = Context> {
    column: Column<A>,
}

impl<A> ColorColumn<A> {
    /// Accepts a field name or model column.
    ///
    /// # Panics
    /// Panics if the name gives a blank label.
    #[must_use]
    pub fn new(name: impl Into<AttributeName>) -> Self {
        Self::from_column(Column::custom(name, "color-column"))
    }

    /// Binds the column to the attribute that `case` describes, with the attribute's label.
    /// It's sortable when the attribute's `sortable()` is fixed at `true`.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        Self::from_column(Column::custom_from_attribute(case, "color-column"))
    }

    /// Shows the value of the attribute that `case` describes on the link to a relationship
    /// table's owner, with the attribute's label. It's shown only when the attribute's view
    /// decision allows it on the owner.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        Self::from_column(Column::custom_from_pivot_attribute(case, "color-column"))
    }

    fn from_column(mut column: Column<A>) -> Self {
        column.cell.color = Some(Box::default());
        Self { column }
    }

    fn settings(&mut self) -> &mut ColorSettings {
        self.column.cell.color.get_or_insert_default()
    }

    /// Sets the tooltip of each swatch. Blank text shows none.
    #[must_use]
    pub fn tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.settings().tooltip = Some(tooltip.into());
        self
    }

    /// Sets the tooltip of the placeholder while the cell has no value. Blank text shows none.
    #[must_use]
    pub fn empty_tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.settings().empty_tooltip = Some(tooltip.into());
        self
    }

    /// Sets whether the swatches wrap onto more lines. Defaults to `false`.
    #[must_use]
    pub fn wrap(mut self, wrap: impl Into<Prop<bool>>) -> Self {
        self.settings().wrap = wrap.into();
        self
    }

    /// Sets whether clicking a swatch copies its value.
    #[must_use]
    pub fn copyable(mut self, copyable: impl Into<Prop<bool>>) -> Self {
        self.settings().copyable = copyable.into();
        self
    }

    /// Copies this text instead of each swatch's value. Empty text removes it.
    #[must_use]
    pub fn copyable_state(mut self, state: impl Into<Prop<String>>) -> Self {
        self.settings().copyable_state = unless_empty(state.into());
        self
    }

    /// Sets the message shown after copying. Defaults to "Copied", which blank text restores.
    #[must_use]
    pub fn copy_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.settings().copy_message = message.into().or_translated_if_blank(COPY_MESSAGE);
        self
    }

    /// Splits text state into a list of colors at this separator. Empty text removes it.
    #[must_use]
    pub fn separator(mut self, separator: impl Into<Prop<String>>) -> Self {
        self.settings().separator = unless_empty(separator.into());
        self
    }
}

crate::column_builders!(ColorColumn);

/// The settings a [`ColorColumn`] adds to its [`Column`].
pub(super) struct ColorSettings {
    tooltip: Option<Prop<String>>,
    empty_tooltip: Option<Prop<String>>,
    wrap: Prop<bool>,
    copyable: Prop<bool>,
    copyable_state: Option<Prop<String>>,
    copy_message: Prop<String>,
    separator: Option<Prop<String>>,
}

impl Default for ColorSettings {
    fn default() -> Self {
        Self {
            tooltip: None,
            empty_tooltip: None,
            wrap: false.into(),
            copyable: false.into(),
            copyable_state: None,
            copy_message: Prop::translated(COPY_MESSAGE),
            separator: None,
        }
    }
}

impl ColorSettings {
    /// Whether any setting is an application callback, which may read the record.
    pub(super) fn uses_callbacks(&self) -> bool {
        !([
            &self.tooltip,
            &self.empty_tooltip,
            &self.copyable_state,
            &self.separator,
        ]
        .into_iter()
        .flatten()
        .all(Prop::is_local)
            && self.wrap.is_local()
            && self.copyable.is_local()
            && self.copy_message.is_local())
    }

    /// The cell's props. A cell without a filled color sends a `null` state and its empty
    /// tooltip, one color sends its swatch's props, and a list sends each swatch as an item.
    pub(super) async fn render(
        &self,
        context: &Context,
        state: Value,
    ) -> laravel::Result<Map<String, Value>> {
        let cell_context = column_context(context, &state);
        let colors = match (&self.separator, state) {
            (Some(separator), Value::String(text)) => {
                let separator = separator.resolve(&cell_context).await?;
                if separator.is_empty() {
                    Value::String(text)
                } else {
                    text.split(separator.as_str()).map(Value::from).collect()
                }
            }
            (_, state) => state,
        };

        // A list keeps its blank items as empty swatches, so each color stays in its place.
        let colors = match colors {
            Value::Array(items) => {
                Colors::List(items.iter().map(color_text).collect::<Result<_, _>>()?)
            }
            value => Colors::One(color_text(&value)?),
        };
        let filled = match &colors {
            Colors::List(items) => items.iter().any(Option::is_some),
            Colors::One(color) => color.is_some(),
        };
        if !filled {
            let mut props = Map::from_iter([("state".to_owned(), Value::Null)]);
            if let Some(tooltip) = &self.empty_tooltip
                && let Some(tooltip) = filled_text(
                    tooltip
                        .resolve(&column_context(context, &Value::Null))
                        .await?,
                )
            {
                props.insert("emptyTooltip".to_owned(), Value::String(tooltip));
            }
            return Ok(props);
        }

        let mut props = match colors {
            Colors::List(items) => {
                let mut swatches = Vec::with_capacity(items.len());
                for item in items {
                    swatches.push(Value::Object(self.item(context, item).await?));
                }
                Map::from_iter([
                    ("state".to_owned(), Value::Null),
                    ("items".to_owned(), Value::Array(swatches)),
                ])
            }
            Colors::One(color) => self.item(context, color).await?,
        };
        if self.wrap.resolve(&cell_context).await? {
            props.insert("wrap".to_owned(), Value::Bool(true));
        }
        Ok(props)
    }

    /// One swatch. An empty one has nothing to describe or copy.
    async fn item(
        &self,
        context: &Context,
        state: Option<String>,
    ) -> laravel::Result<Map<String, Value>> {
        let Some(state) = state else {
            return Ok(Map::from_iter([("state".to_owned(), Value::Null)]));
        };

        let context = column_context(context, &Value::String(state.clone()));
        let mut props = Map::from_iter([("state".to_owned(), Value::String(state))]);
        if let Some(tooltip) = &self.tooltip
            && let Some(tooltip) = filled_text(tooltip.resolve(&context).await?)
        {
            props.insert("tooltip".to_owned(), Value::String(tooltip));
        }
        if !self.copyable.resolve(&context).await? {
            return Ok(props);
        }

        props.insert("copyable".to_owned(), Value::Bool(true));
        props.insert(
            "copyMessage".to_owned(),
            Value::String(self.copy_message.resolve(&context).await?),
        );
        if let Some(copyable_state) = &self.copyable_state
            && let Some(copyable_state) = filled_text(copyable_state.resolve(&context).await?)
        {
            props.insert("copyableState".to_owned(), Value::String(copyable_state));
        }
        Ok(props)
    }
}

/// A cell's colors before each becomes a swatch.
enum Colors {
    One(Option<String>),
    List(Vec<Option<String>>),
}

/// One color as trimmed text, or `None` when it's blank. `false` is blank and `true` is `1`,
/// as Laravel PHP casts them.
fn color_text(value: &Value) -> laravel::Result<Option<String>> {
    let text = match value {
        Value::Array(_) | Value::Object(_) => {
            return Err(laravel::Error::msg(
                "a color column needs text, a list of text or null",
            ));
        }
        Value::Bool(true) => "1".to_owned(),
        Value::Bool(false) | Value::Null => String::new(),
        value => format::text(value)?,
    };
    Ok(filled_text(text.trim().to_owned()))
}

/// `text`, or `None` when it's blank.
fn filled_text(text: String) -> Option<String> {
    Some(text).filter(|text| !text.trim().is_empty())
}
