use serde::{Deserialize, Serialize};

use super::{Component, CustomComponent};
use crate::props::{Prop, Props};
use crate::{Color, Context};

/// A schema text's font size.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum TextSize {
    /// Extra small text.
    Xs,
    /// Small text.
    #[default]
    Sm,
    /// Medium text.
    Md,
    /// Large text.
    Lg,
    /// Extra large text.
    Xl,
}

impl From<TextSize> for Prop<TextSize> {
    fn from(size: TextSize) -> Self {
        Self::fixed(size)
    }
}

/// A schema text's font weight.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum TextWeight {
    /// Normal weight.
    #[default]
    Normal,
    /// Medium weight.
    Medium,
    /// Semibold weight.
    Semibold,
    /// Bold weight.
    Bold,
}

impl From<TextWeight> for Prop<TextWeight> {
    fn from(weight: TextWeight) -> Self {
        Self::fixed(weight)
    }
}

/// Shows a paragraph of text.
#[derive(Clone, Debug)]
pub struct Text {
    component: CustomComponent,
    content: Prop<String>,
    color: Prop<Color>,
    size: Option<Prop<TextSize>>,
    weight: Option<Prop<TextWeight>>,
    badge: Prop<bool>,
}

crate::component_builders!(Text);

impl Text {
    /// Creates text with this content.
    #[must_use]
    pub fn new(content: impl Into<String>) -> Self {
        Self {
            component: CustomComponent::new("text", ()),
            content: Prop::fixed(content.into()),
            color: Color::Gray.into(),
            size: None,
            weight: None,
            badge: false.into(),
        }
    }

    /// Sets the content: text, a closure that works it out from the [`Context`] each time the
    /// text renders, such as a summary of the form's state, or an [`Expression`](crate::expression::Expression)
    /// that the browser follows as the user changes the form.
    #[must_use]
    pub fn content(mut self, content: impl Into<Prop<String>>) -> Self {
        self.content = content.into();
        self
    }

    /// Sets the color: a [`Color`], a closure that works it out from the [`Context`],
    /// or an [`Expression`](crate::expression::Expression) that the browser follows. Defaults to [`Color::Gray`].
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.color = color.into();
        self
    }

    /// Sets the font size: a [`TextSize`], a closure, or an expression.
    /// Without a size, ordinary text and badges use their shared typography defaults.
    #[must_use]
    pub fn size(mut self, size: impl Into<Prop<TextSize>>) -> Self {
        self.size = Some(size.into());
        self
    }

    /// Sets the font weight: a [`TextWeight`], a closure, or an expression.
    /// Without a weight, ordinary text and badges use their shared typography defaults.
    #[must_use]
    pub fn weight(mut self, weight: impl Into<Prop<TextWeight>>) -> Self {
        self.weight = Some(weight.into());
        self
    }

    /// Sets whether the text appears as a noninteractive badge. Defaults to `false`.
    #[must_use]
    pub fn badge(mut self, badge: impl Into<Prop<bool>>) -> Self {
        self.badge = badge.into();
        self
    }
}

impl From<Text> for Component {
    fn from(text: Text) -> Self {
        let Text {
            component,
            content,
            color,
            size,
            weight,
            badge,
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

        let component = if let (Some(content), Some(color), Some(badge)) =
            (content.value(), color.value(), badge.value())
            && size.as_ref().is_none_or(|size| size.value().is_some())
            && weight
                .as_ref()
                .is_none_or(|weight| weight.value().is_some())
        {
            component.props(TextProps {
                content: content.clone(),
                color: color.clone(),
                size: size.as_ref().and_then(Prop::value).copied(),
                weight: weight.as_ref().and_then(Prop::value).copied(),
                badge: *badge,
            })
        } else {
            component.props(move |context: Context| {
                let (content, color, size, weight, badge) = (
                    content.clone(),
                    color.clone(),
                    size.clone(),
                    weight.clone(),
                    badge.clone(),
                );

                async move {
                    let mut props = Props::new()
                        .insert("size", None::<TextSize>)
                        .insert("weight", None::<TextWeight>)
                        .prop("content", &content, &context)
                        .await?
                        .prop("color", &color, &context)
                        .await?
                        .prop("badge", &badge, &context)
                        .await?;

                    if let Some(size) = size {
                        props = props.prop("size", &size, &context).await?;
                    }
                    if let Some(weight) = weight {
                        props = props.prop("weight", &weight, &context).await?;
                    }

                    Ok(props)
                }
            })
        };

        component.into()
    }
}

#[derive(Serialize)]
struct TextProps {
    content: String,
    color: Color,
    size: Option<TextSize>,
    weight: Option<TextWeight>,
    badge: bool,
}
