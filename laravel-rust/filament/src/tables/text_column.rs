use std::future::Future;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Map, Value};

use super::Column;
use super::column::column_context;
use crate::expression::blank;
use crate::forms::SelectOption;
use crate::has_label::{TextStyle, option_for};
use crate::props::{Prop, browser_number, non_empty};
use crate::resources::AttributeName;
use crate::schemas::{TextContent, TextSetting as Content};
use crate::support::text::{
    DateFormat, Format, FormatFn, FormattedState, TextFormatting, text_builders,
};
use crate::{Attributes, Color, Context, IconPosition};

/// Displays an attribute or computed value as text or badges, formatted on the server with
/// the same settings as a [`TextEntry`](crate::infolists::TextEntry). Formatting changes only
/// what the cell shows: sorting, filtering and searching keep using the raw value.
///
/// Callbacks read the value with [`Context::column_state`] and the row with
/// [`Context::column_record`], which holds other fields once [`Self::requires`] selects them.
#[derive(Debug)]
pub struct TextColumn<A = Context> {
    column: Column<A>,
}

impl<A> TextColumn<A> {
    /// Accepts a field name or model column.
    ///
    /// # Panics
    /// Panics if the name gives a blank label.
    #[must_use]
    pub fn new(name: impl Into<AttributeName>) -> Self {
        Self::from_column(Column::custom(name, "text-column"))
    }

    /// Binds the column to the attribute that `case` describes, with the attribute's label.
    /// It's sortable when the attribute's `sortable()` is fixed at `true`.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        Self::from_column(Column::custom_from_attribute(case, "text-column"))
    }

    /// Shows the value of the attribute that `case` describes on the link to a relationship
    /// table's owner, such as a member's role on a team, with the attribute's label. It's shown
    /// only when the attribute's view decision allows it on the owner.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        Self::from_column(Column::custom_from_pivot_attribute(case, "text-column"))
    }

    fn from_column(mut column: Column<A>) -> Self {
        column.cell.text = Some(Box::default());
        Self { column }
    }

    fn text(&mut self) -> &mut TextSettings {
        self.column.cell.text.get_or_insert_default()
    }

    fn formatting(&mut self) -> &mut TextFormatting {
        &mut self.text().formatting
    }

    fn set_date_tooltip(mut self, date: DateFormat) -> Self {
        let text = self.text();
        text.tooltip = None;
        text.tooltip_date = Some(date);
        self
    }

    /// Formats each value on the server. The callback receives the value, which
    /// [`Context::column_state`] also holds, and returns a scalar or [`HtmlString`](crate::HtmlString).
    /// Replaces [`Self::date`], [`Self::numeric`], [`Self::money`] and the other formats.
    #[must_use]
    pub fn format_state_using<F, Fut, T>(mut self, callback: F) -> Self
    where
        F: Fn(Context, Value) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
        T: Into<FormattedState>,
    {
        let callback: FormatFn = Arc::new(move |context, state| {
            let future = callback(context, state);
            Box::pin(async move { future.await.map(Into::into) })
        });
        self.formatting().format = Some(Format::Using(callback));
        self
    }

    /// Sets the color of each value. A callback reads the value with [`Context::column_state`].
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.text().style.color = Some(color.into().optional());
        self
    }

    /// Removes the text color, including one supplied by an enum.
    #[must_use]
    pub fn without_color(mut self) -> Self {
        self.text().style.color = Some(Prop::fixed(None));
        self
    }

    /// Sets the icon of each value. A callback reads the value with [`Context::column_state`].
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.text().style.icon = Some(icon.into().optional());
        self
    }

    /// Removes the icon, including one supplied by an enum.
    #[must_use]
    pub fn without_icon(mut self) -> Self {
        self.text().style.icon = Some(Prop::fixed(None));
        self
    }

    /// Sets the tooltip of each value. Empty text shows none. Replaces a date tooltip.
    #[must_use]
    pub fn tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        let text = self.text();
        text.tooltip = Some(tooltip.into());
        text.tooltip_date = None;
        self
    }

    /// Sets whether the text wraps onto more lines. Defaults to `false`.
    #[must_use]
    pub fn wrap(mut self, wrap: impl Into<Prop<bool>>) -> Self {
        self.text().wrap = wrap.into();
        self
    }

    /// Sets whether each value of a list sits on its own line.
    #[must_use]
    pub fn list_with_line_breaks(mut self, enabled: impl Into<Prop<bool>>) -> Self {
        self.text().list_with_line_breaks = enabled.into();
        self
    }

    /// Shows smaller plain text or an [`HtmlString`](crate::HtmlString) below the value, or a
    /// closure that returns either. Empty text shows none. Keeps
    /// [`Self::description_above`].
    #[must_use]
    pub fn description<Kind>(mut self, description: impl Into<TextContent<Kind>>) -> Self {
        self.text().description_below = Some(description.into().0);
        self
    }

    /// Shows smaller text above the value, as [`Self::description`] takes it below.
    #[must_use]
    pub fn description_above<Kind>(mut self, description: impl Into<TextContent<Kind>>) -> Self {
        self.text().description_above = Some(description.into().0);
        self
    }
}

crate::column_builders!(@base TextColumn);
crate::column_builders!(@placeholder TextColumn);
crate::column_builders!(@click TextColumn);
text_builders!(TextColumn<A>, A);

impl<A> From<TextColumn<A>> for Column<A> {
    fn from(column: TextColumn<A>) -> Self {
        column.column
    }
}

/// The settings a [`TextColumn`] adds to its [`Column`].
pub(super) struct TextSettings {
    pub(super) formatting: TextFormatting,
    pub(super) style: TextStyle,
    tooltip: Option<Prop<String>>,
    /// Replaces `tooltip` with the value formatted as a date.
    tooltip_date: Option<DateFormat>,
    wrap: Prop<bool>,
    list_with_line_breaks: Prop<bool>,
    description_above: Option<Content>,
    description_below: Option<Content>,
}

impl Default for TextSettings {
    fn default() -> Self {
        Self {
            formatting: TextFormatting::default(),
            style: TextStyle::default(),
            tooltip: None,
            tooltip_date: None,
            wrap: false.into(),
            list_with_line_breaks: false.into(),
            description_above: None,
            description_below: None,
        }
    }
}

impl TextSettings {
    /// Whether any setting is an application callback, which may read the record.
    pub(super) fn uses_callbacks(&self) -> bool {
        !(self.formatting.is_local()
            && self.style.is_local()
            && self.tooltip.as_ref().is_none_or(Prop::is_local)
            && self.wrap.is_local()
            && self.list_with_line_breaks.is_local()
            && [&self.description_above, &self.description_below]
                .into_iter()
                .flatten()
                .all(|description| match description {
                    Content::Plain(text) => text.is_local(),
                    Content::Html(html) => html.is_local(),
                }))
    }

    /// The cell's props. A blank value or an empty list leaves only a `null` state, and settings
    /// at their defaults are left out.
    pub(super) async fn render(
        &self,
        context: &Context,
        state: Value,
        options: &[SelectOption],
    ) -> laravel::Result<Map<String, Value>> {
        let settings = &self.formatting;
        let state = settings
            .split(state.clone(), &column_context(context, &state))
            .await?;
        let state = match state {
            Value::Array(values) => {
                let values: Vec<_> = values.into_iter().filter(|value| !blank(value)).collect();
                if values.is_empty() {
                    Value::Null
                } else {
                    Value::Array(values)
                }
            }
            value if blank(&value) => Value::Null,
            value => value,
        };
        if state.is_null() {
            return Ok(Map::from_iter([("state".to_owned(), Value::Null)]));
        }

        let context = column_context(context, &state);
        let markdown = settings.markdown.resolve(&context).await?;
        let html = markdown || settings.html.resolve(&context).await?;
        let list_with_line_breaks = self.list_with_line_breaks.resolve(&context).await?;
        let bulleted = settings.bulleted.resolve(&context).await?;
        let mut props = self.cell_props(&context, markdown, html).await?;
        for (name, value) in [
            ("listWithLineBreaks", list_with_line_breaks),
            ("bulleted", bulleted),
        ] {
            if value {
                props.insert(name.to_owned(), Value::Bool(true));
            }
        }

        let Value::Array(values) = &state else {
            let option = option_for(options, &state);
            props.extend(self.item(&context, &state, html, option).await?);
            return Ok(props);
        };
        let limit = settings.list_limit(&context).await?;
        let hidden = limit.map_or(0, |limit| values.len().saturating_sub(limit));
        let expandable = hidden > 0
            && (list_with_line_breaks || bulleted)
            && settings.expandable_limited_list.resolve(&context).await?;
        let shown = match limit {
            Some(limit) if hidden > 0 && !expandable => {
                props.insert("moreListItemsCount".to_owned(), hidden.into());
                &values[..limit]
            }
            Some(limit) if expandable => {
                props.insert("limitList".to_owned(), limit.into());
                &values[..]
            }
            _ => &values[..],
        };
        let mut items = Vec::with_capacity(shown.len());
        for value in shown {
            let option = option_for(options, value);
            items.push(Value::Object(
                self.item(&context, value, html, option).await?,
            ));
        }
        props.insert("state".to_owned(), Value::Null);
        props.insert("items".to_owned(), Value::Array(items));
        Ok(props)
    }

    /// The settings of the whole cell that differ from their defaults, apart from lists.
    async fn cell_props(
        &self,
        context: &Context,
        markdown: bool,
        html: bool,
    ) -> laravel::Result<Map<String, Value>> {
        let settings = &self.formatting;
        let copyable = settings.copyable.resolve(context).await?;
        let mut props = Map::new();
        for (name, value) in [
            ("badge", settings.badge.resolve(context).await?),
            ("wrap", self.wrap.resolve(context).await?),
            ("html", html),
            ("markdown", markdown),
            ("copyable", copyable),
        ] {
            if value {
                props.insert(name.to_owned(), Value::Bool(true));
            }
        }
        let icon_position = settings.icon_position.resolve(context).await?;
        if icon_position != IconPosition::Before {
            props.insert(
                "iconPosition".to_owned(),
                serde_json::to_value(icon_position)?,
            );
        }
        insert(&mut props, "size", settings.size.resolve(context).await?)?;
        insert(
            &mut props,
            "weight",
            settings.weight.resolve(context).await?,
        )?;
        insert(
            &mut props,
            "fontFamily",
            settings.font_family.resolve(context).await?,
        )?;
        insert(&mut props, "lineClamp", settings.line_clamp(context).await?)?;
        if copyable {
            props.insert(
                "copyMessage".to_owned(),
                settings.copy_message.resolve(context).await?.into(),
            );
        }
        for (name, description) in [
            ("descriptionAbove", &self.description_above),
            ("descriptionBelow", &self.description_below),
        ] {
            insert(
                &mut props,
                name,
                description_text(description.as_ref(), context).await?,
            )?;
        }
        Ok(props)
    }

    /// One displayed value. The browser displays a plain one as it is.
    async fn item(
        &self,
        context: &Context,
        value: &Value,
        html: bool,
        option: Option<&SelectOption>,
    ) -> laravel::Result<Map<String, Value>> {
        if value.is_array() || value.is_object() {
            return Err(laravel::Error::msg(
                "a table cell needs a scalar value or null",
            ));
        }
        let context = column_context(context, value);
        let settings = &self.formatting;
        let mut item = Map::new();
        if option.is_none() && !settings.needs_formatting() {
            item.insert("state".to_owned(), browser_number(value.clone()));
        } else {
            let formatted = settings
                .format_item(&context, value, html, option, None)
                .await?;
            item.insert("state".to_owned(), formatted.text);
            insert(&mut item, "prefix", formatted.prefix)?;
            insert(&mut item, "suffix", formatted.suffix)?;
            insert(&mut item, "numberLocale", formatted.number_locale)?;
            insert(&mut item, "currency", formatted.currency)?;
            insert(&mut item, "copyableState", formatted.copyable_state)?;
        }
        let tooltip = match (&self.tooltip_date, &self.tooltip) {
            (Some(date), _) => settings.date_text(*date, &context, value).await?,
            (None, Some(tooltip)) => non_empty(tooltip.resolve(&context).await?),
            (None, None) => None,
        };
        insert(
            &mut item,
            "color",
            self.style.color(option).resolve(&context).await?,
        )?;
        insert(
            &mut item,
            "icon",
            self.style.icon(option).resolve(&context).await?,
        )?;
        insert(
            &mut item,
            "iconColor",
            settings.icon_color.resolve(&context).await?,
        )?;
        insert(&mut item, "tooltip", tooltip)?;
        Ok(item)
    }
}

fn insert<T: Serialize>(
    props: &mut Map<String, Value>,
    name: &str,
    value: Option<T>,
) -> laravel::Result<()> {
    if let Some(value) = value {
        props.insert(name.to_owned(), serde_json::to_value(value)?);
    }
    Ok(())
}

/// The description's text, or `None` when it's blank.
async fn description_text(
    description: Option<&Content>,
    context: &Context,
) -> laravel::Result<Option<Value>> {
    Ok(match description {
        Some(Content::Plain(text)) => non_empty(text.resolve(context).await?).map(Value::from),
        Some(Content::Html(html)) => {
            let html = html.resolve(context).await?;
            (!html.as_str().trim().is_empty())
                .then(|| serde_json::to_value(html))
                .transpose()?
        }
        None => None,
    })
}
