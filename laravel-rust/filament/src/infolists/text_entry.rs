mod aggregate;

use std::future::Future;
use std::sync::Arc;

use serde_json::{Value, json};

use super::Entry;
use super::entry::{Settings, item_context};
use crate::forms::{RichContent, SelectOption};
use crate::has_label::{TextStyle, option_for};
use crate::props::{Prop, Props, non_empty};
use crate::resources::AttributeName;
use crate::schemas::{Component, ComponentSchema, CustomComponent};
use crate::support::format;
use crate::support::text::{
    DateFormat, Format, FormatFn, FormattedState, TextFormatting, TextItem, text_builders,
};
use crate::{Attributes, Color, Context, HtmlString};
use aggregate::Operation;

/// Displays a labelled value, or a list of values, as text without registering a form field.
///
/// The server resolves formats, limits, `prefix()`, `suffix()`, `copyable_state()`,
/// `separator()`, `timezone()`, `html()`, `markdown()`, `line_clamp()`,
/// `limit_list()` and `expandable_limited_list()` once per render,
/// so they take fixed values or closures. An [`Expression`](crate::expression::Expression)
/// for any of them fails at startup, or on render inside a `schema()` callback.
#[derive(Clone, Debug)]
pub struct TextEntry {
    component: Entry,
}

crate::entry_builders!(TextEntry);
super::list_builders!(TextEntry, text_mut);
text_builders!(TextEntry);

impl TextEntry {
    /// The path supplies the default label and selects a value from a JSON subject or
    /// form state. It doesn't register a key or read attributes from arbitrary structs.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank.
    #[must_use]
    pub fn new(path: impl Into<AttributeName<String>>) -> Self {
        Self::custom(path, CustomComponent::new("text-entry", ()))
    }

    /// Selects the attribute that `case` describes by its field name, with the attribute's
    /// label.
    ///
    /// # Panics
    ///
    /// Panics if any segment of the name or the generated label is blank.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        Self::from_entry(Entry::custom_from_attribute(
            case,
            CustomComponent::new("text-entry", ()),
        ))
    }

    /// Adds the text entry's formatting and presentation settings to a custom component.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank.
    #[must_use]
    pub fn custom(path: impl Into<AttributeName<String>>, component: CustomComponent) -> Self {
        Self::from_entry(Entry::custom(path.into().name, component))
    }

    fn from_entry(mut component: Entry) -> Self {
        component.text_mut();
        Self { component }
    }

    fn text(&mut self) -> &mut TextSettings {
        self.component.text_mut()
    }

    fn formatting(&mut self) -> &mut TextFormatting {
        &mut self.text().formatting
    }

    fn set_date_tooltip(mut self, date: DateFormat) -> Self {
        self.component = self.component.date_tooltip(date);
        self
    }

    fn aggregate(mut self, operation: Operation, relationship: Prop<Value>) -> Self {
        self.component = self.component.with_state(operation.state(relationship));
        self
    }

    /// Counts rows already loaded on the current JSON subject. A callback may return a
    /// name or the rows as JSON. Missing or null collections give no state, not zero.
    #[must_use]
    pub fn counts(self, relationship: impl Into<Prop<Value>>) -> Self {
        self.aggregate(Operation::Count, relationship.into())
    }

    /// Sums the non-null values of a column in the rows described by [`Self::counts`].
    #[must_use]
    pub fn sum(
        self,
        relationship: impl Into<Prop<Value>>,
        column: impl Into<Prop<String>>,
    ) -> Self {
        self.aggregate(Operation::Sum(column.into()), relationship.into())
    }

    /// Averages the non-null values of a column in the rows described by [`Self::counts`].
    #[must_use]
    pub fn avg(
        self,
        relationship: impl Into<Prop<Value>>,
        column: impl Into<Prop<String>>,
    ) -> Self {
        self.aggregate(Operation::Avg(column.into()), relationship.into())
    }

    /// Takes the least non-null value of a column in the rows described by [`Self::counts`].
    #[must_use]
    pub fn min(
        self,
        relationship: impl Into<Prop<Value>>,
        column: impl Into<Prop<String>>,
    ) -> Self {
        self.aggregate(Operation::Min(column.into()), relationship.into())
    }

    /// Takes the greatest non-null value of a column in the rows described by [`Self::counts`].
    #[must_use]
    pub fn max(
        self,
        relationship: impl Into<Prop<Value>>,
        column: impl Into<Prop<String>>,
    ) -> Self {
        self.aggregate(Operation::Max(column.into()), relationship.into())
    }

    /// Formats each value on the server. The callback receives the value, which
    /// [`Context::entry_state`] also holds, and returns a scalar or [`HtmlString`].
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

    /// Adds an action before the value.
    #[must_use]
    pub fn prefix_action(self, action: impl Into<Component>) -> Self {
        self.prefix_actions([action.into()])
    }

    /// Adds actions before the value in registration order.
    #[must_use]
    pub fn prefix_actions<Kind>(mut self, actions: impl Into<ComponentSchema<Kind>>) -> Self {
        self.component = self.component.small_slot("prefixActions", actions);
        self
    }

    /// Adds an action after the value.
    #[must_use]
    pub fn suffix_action(self, action: impl Into<Component>) -> Self {
        self.suffix_actions([action.into()])
    }

    /// Adds actions after the value in registration order.
    #[must_use]
    pub fn suffix_actions<Kind>(mut self, actions: impl Into<ComponentSchema<Kind>>) -> Self {
        self.component = self.component.small_slot("suffixActions", actions);
        self
    }

    /// Renders HTML or a document with the editor's formatting and safety settings.
    #[must_use]
    pub fn rich_content(mut self, content: impl Into<RichContent>) -> Self {
        self.text().rich_content = Some(content.into());
        self
    }

    /// Returns to ordinary text entry formatting.
    #[must_use]
    pub fn without_rich_content(mut self) -> Self {
        self.text().rich_content = None;
        self
    }

    /// Sets whether HTML and Markdown use prose typography.
    #[must_use]
    pub fn prose(mut self, prose: impl Into<Prop<bool>>) -> Self {
        self.text().prose = prose.into();
        self
    }
}

impl From<TextEntry> for Component {
    fn from(entry: TextEntry) -> Self {
        entry.component.into_list_component()
    }
}

/// The settings a [`TextEntry`] adds to its [`Entry`].
#[derive(Clone, Debug)]
pub(super) struct TextSettings {
    formatting: TextFormatting,
    rich_content: Option<RichContent>,
    prose: Prop<bool>,
    style: TextStyle,
    wrap: Prop<bool>,
    list_with_line_breaks: Prop<bool>,
}

impl TextSettings {
    /// Whether the browser can display the state itself, so it can follow a state expression.
    pub(super) fn can_display_state_in_browser(&self) -> bool {
        self.rich_content.is_none() && !self.formatting.needs_formatting()
    }

    /// What's wrong with the first expression among the settings that only the server
    /// resolves, which the browser couldn't follow.
    pub(super) fn expression_problem(&self) -> Option<&'static str> {
        let settings = &self.formatting;
        let text =
            |setting: &Option<Prop<String>>| setting.as_ref().is_some_and(Prop::is_expression);
        let count = |setting: Option<&Prop<usize>>| setting.is_some_and(Prop::is_expression);

        [
            (
                matches!(&settings.format, Some(Format::Money(currency)) if currency.is_expression()),
                "a text entry's money() takes text or a closure, not an expression",
            ),
            (
                settings.date_formats.has_expression()
                    || settings.tooltip_date_formats.has_expression(),
                "a text entry's date formats take text or a closure, not an expression",
            ),
            (
                settings.numeric.has_expression(),
                "a text entry's numeric settings take values or closures, not expressions",
            ),
            (
                settings.money.has_expression(),
                "a text entry's money settings take values or closures, not expressions",
            ),
            (
                settings.timezone.is_expression(),
                "a text entry's timezone() takes text or a closure, not an expression",
            ),
            (
                count(settings.limit.as_ref()) || settings.limit_end.is_expression(),
                "a text entry's limit() and limit_end() take values or closures, not expressions",
            ),
            (
                count(settings.words.as_ref()) || settings.words_end.is_expression(),
                "a text entry's words() and words_end() take values or closures, not expressions",
            ),
            (
                text(&settings.prefix),
                "a text entry's prefix() takes text or a closure, not an expression",
            ),
            (
                text(&settings.suffix),
                "a text entry's suffix() takes text or a closure, not an expression",
            ),
            (
                text(&settings.copyable_state),
                "a text entry's copyable_state() takes text or a closure, not an expression",
            ),
            (
                text(&settings.separator),
                "a text entry's separator() takes text or a closure, not an expression",
            ),
            (
                settings.html.is_expression(),
                "a text entry's html() takes a bool or a closure, not an expression",
            ),
            (
                settings.markdown.is_expression(),
                "a text entry's markdown() takes a bool or a closure, not an expression",
            ),
            (
                settings.line_clamp.is_expression(),
                "a text entry's line_clamp() takes a count or a closure, not an expression",
            ),
            (
                settings.limit_list.is_expression(),
                "a text entry's limit_list() takes a count or a closure, not an expression",
            ),
            (
                settings.expandable_limited_list.is_expression(),
                "a text entry's expandable_limited_list() takes a bool or a closure, not an expression",
            ),
        ]
        .into_iter()
        .find_map(|(invalid, problem)| invalid.then_some(problem))
    }

    pub(super) fn supports_local_items(&self) -> bool {
        let settings = &self.formatting;
        self.can_display_state_in_browser()
            && settings.timezone.is_local()
            && settings.date_formats.is_local()
            && settings.html.is_local()
            && settings.markdown.is_local()
            && self.prose.is_local()
            && self.style.is_local()
            && settings.icon_color.is_local()
            && settings.icon_position.is_local()
            && settings.badge.is_local()
            && settings.size.is_local()
            && settings.weight.is_local()
            && settings.font_family.is_local()
            && settings.line_clamp.is_local()
            && self.wrap.is_local()
            && settings.copyable.is_local()
            && settings.copy_message.is_local()
            && self.list_with_line_breaks.is_local()
            && settings.bulleted.is_local()
            && settings.limit_list.is_local()
            && settings.expandable_limited_list.is_local()
    }

    pub(super) async fn split(&self, state: Value, context: &Context) -> laravel::Result<Value> {
        if let Some(content) = &self.rich_content {
            return Ok(non_empty(
                content
                    .renderer(state)
                    .to_html_with_context(context)
                    .await?,
            )
            .into());
        }
        self.formatting.split(state, context).await
    }

    #[expect(
        clippy::too_many_lines,
        reason = "the props follow Laravel PHP's order so the two stay easy to compare"
    )]
    pub(super) async fn props(
        &self,
        mut props: Props,
        context: &Context,
        state: &Value,
        entry: &Settings,
    ) -> laravel::Result<Props> {
        let settings = &self.formatting;
        let is_list = state.is_array();
        let options = entry.enum_options();
        let option = option_for(options, state);
        let markdown = self.rich_content.is_none() && settings.markdown.resolve(context).await?;
        let html = self.rich_content.is_some() || settings.html.resolve(context).await? || markdown;
        if self.rich_content.is_some() {
            props = props.insert("richContent", true);
        }
        let list_limit = if is_list {
            settings.list_limit(context).await?
        } else {
            None
        };

        props = if is_list {
            props
                .insert("tooltip", Value::Null)
                .insert("url", Value::Null)
        } else {
            let props = match &entry.tooltip_date {
                Some(date) => {
                    props.insert("tooltip", settings.date_text(*date, context, state).await?)
                }
                None => {
                    props
                        .prop_map("tooltip", &entry.tooltip, context, non_empty)
                        .await?
                }
            };
            props
                .prop_map("url", &entry.url, context, non_empty)
                .await?
        };
        props = props
            .prop("openUrlInNewTab", &entry.open_url_in_new_tab, context)
            .await?;

        props = if is_list {
            props
                .insert("color", Value::Null)
                .insert("icon", Value::Null)
                .insert("iconColor", Value::Null)
        } else {
            props
                .prop("color", &self.style.color(option), context)
                .await?
                .prop("icon", &self.style.icon(option), context)
                .await?
                .prop("iconColor", &settings.icon_color, context)
                .await?
        };

        let line_clamp = settings.line_clamp(context).await?;
        let copyable = settings.copyable.resolve(context).await?;
        let list_with_line_breaks = self.list_with_line_breaks.resolve(context).await?;
        let bulleted = settings.bulleted.resolve(context).await?;

        props = props
            .prop("iconPosition", &settings.icon_position, context)
            .await?
            .prop("badge", &settings.badge, context)
            .await?
            .prop("size", &settings.size, context)
            .await?
            .prop("weight", &settings.weight, context)
            .await?
            .prop("fontFamily", &settings.font_family, context)
            .await?
            .insert("lineClamp", line_clamp)
            .prop("wrap", &self.wrap, context)
            .await?
            .insert("html", html)
            .insert("markdown", markdown)
            .prop("prose", &self.prose, context)
            .await?
            .resolved("copyable", copyable, &settings.copyable, context);
        // The copy message is only needed while copying can be on.
        if copyable || settings.copyable.is_expression() {
            props = props
                .prop("copyMessage", &settings.copy_message, context)
                .await?;
        }
        props = props
            .resolved(
                "listWithLineBreaks",
                list_with_line_breaks,
                &self.list_with_line_breaks,
                context,
            )
            .resolved("bulleted", bulleted, &settings.bulleted, context);

        let count = state.as_array().map_or(0, Vec::len);
        let hidden = list_limit.map_or(0, |limit| count.saturating_sub(limit));
        let expandable = hidden > 0
            && (list_with_line_breaks
                || bulleted
                || self.list_with_line_breaks.is_expression()
                || settings.bulleted.is_expression())
            && settings.expandable_limited_list.resolve(context).await?;

        let items = match state {
            Value::Null => None,
            Value::Array(values) => {
                let shown = match list_limit {
                    Some(limit) if hidden > 0 && !expandable => &values[..limit],
                    _ => &values[..],
                };
                let mut items = Vec::with_capacity(shown.len());
                for value in shown {
                    items.push(
                        self.list_item(context, entry, value, html, option_for(options, value))
                            .await?,
                    );
                }
                Some(items)
            }
            _ if option.is_none() && self.can_display_state_in_browser() => None,
            // A single value takes its color, icon, link and tooltip from the entry's props,
            // which follow their expressions.
            _ => Some(vec![self.format_item(context, state, html, option).await?]),
        };

        // Items built on the server replace the state, which may hold text a formatter hides.
        if items.is_some() {
            props = props.insert("state", Value::Null);
        }
        props = props
            .insert("items", items)
            .insert("limitList", expandable.then_some(list_limit))
            .insert(
                "moreListItemsCount",
                (hidden > 0 && !expandable).then_some(hidden),
            );

        // Text settings are optional props, sent only when they differ from the default.
        for (name, default) in default_props() {
            if props.values.get(name) == Some(&default) {
                props.values.remove(name);
            }
        }

        Ok(props)
    }

    async fn list_item(
        &self,
        context: &Context,
        entry: &Settings,
        value: &Value,
        html: bool,
        option: Option<&SelectOption>,
    ) -> laravel::Result<TextItem> {
        let context = item_context(context, value);
        let tooltip = match &entry.tooltip_date {
            Some(date) => self.formatting.date_text(*date, &context, value).await?,
            None => non_empty(entry.tooltip.resolve(&context).await?),
        };

        Ok(TextItem {
            color: self.style.color(option).resolve(&context).await?,
            icon: self.style.icon(option).resolve(&context).await?,
            icon_color: self.formatting.icon_color.resolve(&context).await?,
            url: non_empty(entry.url.resolve(&context).await?),
            tooltip,
            ..self.format_item(&context, value, html, option).await?
        })
    }

    async fn format_item(
        &self,
        context: &Context,
        item: &Value,
        html: bool,
        option: Option<&SelectOption>,
    ) -> laravel::Result<TextItem> {
        // Rendered rich content is already HTML, which a formatter replaces.
        let text: Option<TextItem> = (self.rich_content.is_some()
            && self.formatting.format.is_none())
        .then(|| format::text(item).map(|html| HtmlString::new(html).into()))
        .transpose()?;
        self.formatting
            .format_item(context, item, html, option, text)
            .await
    }
}

impl Default for TextSettings {
    fn default() -> Self {
        Self {
            formatting: TextFormatting::default(),
            rich_content: None,
            prose: false.into(),
            style: TextStyle::default(),
            wrap: true.into(),
            list_with_line_breaks: false.into(),
        }
    }
}

fn default_props() -> [(&'static str, Value); 19] {
    [
        ("items", Value::Null),
        ("color", Value::Null),
        ("icon", Value::Null),
        ("iconColor", Value::Null),
        ("iconPosition", json!("before")),
        ("badge", json!(false)),
        ("size", Value::Null),
        ("weight", Value::Null),
        ("fontFamily", Value::Null),
        ("lineClamp", Value::Null),
        ("wrap", json!(true)),
        ("html", json!(false)),
        ("markdown", json!(false)),
        ("prose", json!(false)),
        ("copyable", json!(false)),
        ("listWithLineBreaks", json!(false)),
        ("bulleted", json!(false)),
        ("limitList", Value::Null),
        ("moreListItemsCount", Value::Null),
    ]
}
