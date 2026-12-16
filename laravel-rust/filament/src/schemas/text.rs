use std::borrow::Cow;
use std::marker::PhantomData;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Value, json};

use super::{Component, CustomComponent, NodeProps};
use crate::expression::Node;
use crate::props::{Prop, Props, non_empty};
use crate::{Color, Context, FontFamily, FontWeight, HtmlString, IconPosition, IconSize, TextSize};

/// How many milliseconds the copy message shows when [`Text::copy_message_duration`] isn't set.
const COPY_MESSAGE_DURATION: usize = 2000;

/// Shows a paragraph of text.
#[derive(Clone, Debug)]
pub struct Text {
    component: CustomComponent,
    settings: Settings,
}

crate::component_builders!(Text);

impl Text {
    /// Creates text with the same content that [`content()`](Self::content) takes.
    #[must_use]
    pub fn new<Kind>(content: impl Into<TextContent<Kind>>) -> Self {
        Self {
            component: CustomComponent::new("text", ()),
            settings: Settings {
                content: content.into().0,
                color: Color::Gray.into(),
                size: None,
                weight: None,
                font_family: None,
                badge: false.into(),
                icon: None,
                icon_position: None,
                icon_size: None,
                tooltip: None,
                copyable: false.into(),
                copy_message: None,
                copy_message_duration: None,
            },
        }
    }

    /// Sets plain text or an [`HtmlString`], or a closure that returns either from the [`Context`].
    /// A string [`Expression`](crate::expression::Expression) follows the form's state in the browser.
    /// Pass `""` to clear the content.
    #[must_use]
    pub fn content<Kind>(mut self, content: impl Into<TextContent<Kind>>) -> Self {
        self.settings.content = content.into().0;
        self
    }

    /// Sets the color: a [`Color`], a closure that works it out from the [`Context`],
    /// or an [`Expression`](crate::expression::Expression) that the browser follows. Defaults to [`Color::Gray`].
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.settings.color = color.into();
        self
    }

    /// Sets the font size: a [`TextSize`], a closure, or an expression.
    /// Without a size, ordinary text and badges use their shared typography defaults.
    #[must_use]
    pub fn size(mut self, size: impl Into<Prop<TextSize>>) -> Self {
        self.settings.size = Some(size.into());
        self
    }

    /// Sets the font weight: a [`FontWeight`], a closure, or an expression.
    /// Without a weight, ordinary text and badges use their shared typography defaults.
    #[must_use]
    pub fn weight(mut self, weight: impl Into<Prop<FontWeight>>) -> Self {
        self.settings.weight = Some(weight.into());
        self
    }

    /// Sets the font family: a [`FontFamily`], a closure, or an expression.
    /// Without a family, the text uses the panel's font.
    #[must_use]
    pub fn font_family(mut self, family: impl Into<Prop<FontFamily>>) -> Self {
        self.settings.font_family = Some(family.into());
        self
    }

    /// Sets whether the text appears as a noninteractive badge. Defaults to `false`.
    #[must_use]
    pub fn badge(mut self, badge: impl Into<Prop<bool>>) -> Self {
        self.settings.badge = badge.into();
        self
    }

    /// Sets the icon inside the badge: an icon name, such as a [`Heroicon`](crate::Heroicon),
    /// a closure or an expression. Only a [`badge()`](Self::badge) shows it; plain text shows no
    /// icon, as in Classic. Empty text removes it.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.settings.icon = Some(icon.into());
        self
    }

    /// Sets whether the badge's icon sits before or after the text: an [`IconPosition`], a
    /// closure or an expression. Without a position, the icon sits before the text.
    #[must_use]
    pub fn icon_position(mut self, position: impl Into<Prop<IconPosition>>) -> Self {
        self.settings.icon_position = Some(position.into());
        self
    }

    /// Sets the badge icon's size: [`IconSize::Small`], [`IconSize::Medium`] or
    /// [`IconSize::Large`], a closure or an expression. Rendering fails for another size.
    #[must_use]
    pub fn icon_size(mut self, size: impl Into<Prop<IconSize>>) -> Self {
        self.settings.icon_size = Some(size.into());
        self
    }

    /// Sets the tooltip shown on hover and focus: text, a closure or an expression.
    #[must_use]
    pub fn tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.settings.tooltip = Some(tooltip.into());
        self
    }

    /// Sets whether clicking the text copies it: a `bool`, a closure or an expression.
    /// Defaults to `false`.
    #[must_use]
    pub fn copyable(mut self, copyable: impl Into<Prop<bool>>) -> Self {
        self.settings.copyable = copyable.into();
        self
    }

    /// Sets the message shown after copying: text, a closure or an expression.
    /// Without a message, the browser shows its default one.
    #[must_use]
    pub fn copy_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.settings.copy_message = Some(message.into());
        self
    }

    /// Sets how many milliseconds the copy message shows: a count or a closure, not an
    /// expression. Defaults to 2000. Zero fails at render time.
    #[must_use]
    pub fn copy_message_duration(mut self, milliseconds: impl Into<Prop<usize>>) -> Self {
        self.settings.copy_message_duration = Some(milliseconds.into());
        self
    }
}

impl From<Text> for Component {
    fn from(text: Text) -> Self {
        let Text {
            mut component,
            settings,
        } = text;

        assert!(
            component.slots.is_empty()
                && component.columns.is_none()
                && component.spacing == crate::schemas::Spacing::default()
                && component.schema.value().is_some_and(
                    |schema| schema.components.is_empty() && schema.layout.is_default()
                ),
            "text does not support child schemas"
        );

        let component = if settings
            .copy_message_duration
            .as_ref()
            .is_some_and(Prop::is_expression)
        {
            component.props = NodeProps::Invalid(
                "a text's copy_message_duration() takes a duration or a closure, not an expression",
            );
            component
        } else if let Some(props) = settings.fixed() {
            component.props(props)
        } else {
            let settings = Arc::new(settings);

            component.props(move |context: Context| {
                let settings = Arc::clone(&settings);

                async move { settings.props(&context).await }
            })
        };

        component.into()
    }
}

impl From<&str> for Component {
    fn from(text: &str) -> Self {
        Text::new(text).into()
    }
}

impl From<&String> for Component {
    fn from(text: &String) -> Self {
        text.as_str().into()
    }
}

impl From<Cow<'_, str>> for Component {
    fn from(text: Cow<'_, str>) -> Self {
        text.into_owned().into()
    }
}

impl From<String> for Component {
    fn from(text: String) -> Self {
        Text::new(text).into()
    }
}

impl From<HtmlString> for Component {
    fn from(html: HtmlString) -> Self {
        Text::new(html).into()
    }
}

/// The plain or HTML setting that [`Text::content`] accepts. `Kind` is inferred.
#[derive(Debug)]
pub struct TextContent<Kind>(Content, PhantomData<fn() -> Kind>);

impl<T: Into<Prop<String>>> From<T> for TextContent<String> {
    fn from(text: T) -> Self {
        Self(Content::Plain(text.into()), PhantomData)
    }
}

impl<T: Into<Prop<HtmlString>>> From<T> for TextContent<HtmlString> {
    fn from(html: T) -> Self {
        Self(Content::Html(html.into()), PhantomData)
    }
}

#[derive(Clone, Debug)]
enum Content {
    Plain(Prop<String>),
    Html(Prop<HtmlString>),
}

/// A text's settings, apart from those every component has.
#[derive(Clone, Debug)]
struct Settings {
    content: Content,
    color: Prop<Color>,
    size: Option<Prop<TextSize>>,
    weight: Option<Prop<FontWeight>>,
    font_family: Option<Prop<FontFamily>>,
    badge: Prop<bool>,
    icon: Option<Prop<String>>,
    icon_position: Option<Prop<IconPosition>>,
    icon_size: Option<Prop<IconSize>>,
    tooltip: Option<Prop<String>>,
    copyable: Prop<bool>,
    copy_message: Option<Prop<String>>,
    copy_message_duration: Option<Prop<usize>>,
}

impl Settings {
    /// The icon, unless it's a fixed empty text, which is no icon.
    fn icon(&self) -> Option<&Prop<String>> {
        self.icon
            .as_ref()
            .filter(|icon| icon.value().is_none_or(|icon| !icon.is_empty()))
    }

    /// Whether the copy settings are sent: unless copying is a fixed `false`.
    fn sends_copy(&self) -> bool {
        self.copyable.value() != Some(&false)
    }

    /// The props when every setting is fixed. An unsupported icon size or a zero copy message
    /// duration renders through [`Settings::props`], which fails.
    fn fixed(&self) -> Option<TextProps> {
        #[expect(
            clippy::option_option,
            reason = "the outer `None` is a setting that isn't fixed, the inner one an unset setting"
        )]
        fn fixed<T: Clone + Send + 'static>(setting: Option<&Prop<T>>) -> Option<Option<T>> {
            match setting {
                Some(setting) => Some(Some(setting.value()?.clone())),
                None => Some(None),
            }
        }

        let icon_size = fixed(self.icon_size.as_ref())?;
        supported_icon_size(&json!(icon_size)).ok()?;

        let copy = if self.sends_copy() {
            let duration =
                fixed(self.copy_message_duration.as_ref())?.unwrap_or(COPY_MESSAGE_DURATION);
            if duration == 0 {
                return None;
            }

            Some(CopyProps {
                copyable: *self.copyable.value()?,
                copy_message: fixed(self.copy_message.as_ref())?,
                copy_message_duration: duration,
            })
        } else {
            None
        };

        Some(TextProps {
            content: match &self.content {
                Content::Plain(text) => Value::String(text.value()?.clone()),
                Content::Html(html) => json!(html.value()?),
            },
            color: self.color.value()?.clone(),
            size: fixed(self.size.as_ref())?,
            weight: fixed(self.weight.as_ref())?,
            badge: *self.badge.value()?,
            font_family: fixed(self.font_family.as_ref())?,
            icon: fixed(self.icon())?,
            icon_position: fixed(self.icon_position.as_ref())?,
            icon_size,
            tooltip: fixed(self.tooltip.as_ref())?,
            copy,
        })
    }

    async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let props = Props::new()
            .insert("size", None::<TextSize>)
            .insert("weight", None::<FontWeight>);
        let mut props = match &self.content {
            Content::Plain(text) => props.prop("content", text, context).await?,
            Content::Html(html) => props.prop("content", html, context).await?,
        }
        .prop("color", &self.color, context)
        .await?
        .prop("badge", &self.badge, context)
        .await?;

        if let Some(size) = &self.size {
            props = props.prop("size", size, context).await?;
        }
        if let Some(weight) = &self.weight {
            props = props.prop("weight", weight, context).await?;
        }
        if let Some(font_family) = &self.font_family {
            props = props.prop("fontFamily", font_family, context).await?;
        }
        if let Some(icon) = self.icon() {
            props = props.prop_map("icon", icon, context, non_empty).await?;
        }
        if let Some(icon_position) = &self.icon_position {
            props = props.prop("iconPosition", icon_position, context).await?;
        }
        if let Some(icon_size) = &self.icon_size {
            if let Some(expression) = icon_size.expression_node_at(&[]) {
                supported_icon_sizes(&expression)?;
            }
            let resolved = icon_size.resolve(context).await?;
            supported_icon_size(&json!(resolved))?;
            props = props.resolved("iconSize", resolved, icon_size, context);
        }
        if let Some(tooltip) = &self.tooltip {
            props = props.prop("tooltip", tooltip, context).await?;
        }
        if self.sends_copy() {
            let duration = match &self.copy_message_duration {
                Some(duration) => duration.resolve(context).await?,
                None => COPY_MESSAGE_DURATION,
            };
            if duration == 0 {
                return Err(laravel::Error::msg(
                    "a text's copy message duration must be a positive number of milliseconds",
                ));
            }

            props = props.prop("copyable", &self.copyable, context).await?;
            props = match &self.copy_message {
                Some(message) => props.prop("copyMessage", message, context).await?,
                None => props.insert("copyMessage", None::<String>),
            };
            props = props.insert("copyMessageDuration", duration);
        }

        Ok(props)
    }
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct TextProps {
    content: Value,
    color: Color,
    size: Option<TextSize>,
    weight: Option<FontWeight>,
    badge: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    font_family: Option<FontFamily>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon_position: Option<IconPosition>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon_size: Option<IconSize>,
    #[serde(skip_serializing_if = "Option::is_none")]
    tooltip: Option<String>,
    #[serde(flatten, skip_serializing_if = "Option::is_none")]
    copy: Option<CopyProps>,
}

/// The copy settings, sent together once copying is configured.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct CopyProps {
    copyable: bool,
    copy_message: Option<String>,
    copy_message_duration: usize,
}

/// Fails for an icon size other than none, small, medium or large, the sizes a text's badge
/// icon is drawn at.
fn supported_icon_size(size: &Value) -> laravel::Result<()> {
    if size.is_null() || matches!(size.as_str(), Some("sm" | "md" | "lg")) {
        Ok(())
    } else {
        Err(laravel::Error::msg(format!(
            "unsupported text icon size {size}"
        )))
    }
}

/// Fails when any result of an icon size expression is unsupported, whichever the browser
/// would reach.
fn supported_icon_sizes(expression: &Node) -> laravel::Result<()> {
    match expression {
        Node::Value(size) => supported_icon_size(size),
        Node::If(_, then, otherwise) => {
            supported_icon_sizes(then)?;
            supported_icon_sizes(otherwise)
        }
        Node::Switch {
            cases, otherwise, ..
        } => {
            for (_, then) in cases {
                supported_icon_sizes(then)?;
            }
            supported_icon_sizes(otherwise)
        }
        _ => Ok(()),
    }
}
