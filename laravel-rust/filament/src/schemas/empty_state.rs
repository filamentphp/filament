use std::fmt;
use std::marker::PhantomData;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Value, json};

use super::text::Content;
use super::{Component, CustomComponent, HeadingLevel, TextContent};
use crate::forms::{CallbackFuture, ContentSlot};
use crate::icon_size;
use crate::props::{Prop, Props, non_empty};
use crate::{Color, Context, IconSize};

/// Explains why a schema has no content and what the user can do next.
#[derive(Clone, Debug)]
pub struct EmptyState {
    component: CustomComponent,
    settings: Settings,
}

crate::component_builders!(EmptyState);

impl EmptyState {
    /// Creates an empty state with the given [`heading()`](Self::heading).
    #[must_use]
    pub fn new<Kind>(heading: impl Into<TextContent<Kind>>) -> Self {
        Self {
            component: CustomComponent::new("empty-state", ()),
            settings: Settings {
                heading: heading.into().0,
                description: Content::Plain(String::new().into()),
                heading_level: HeadingLevel::H2.into(),
                icon: String::new().into(),
                icon_color: None,
                icon_size: None,
                compact: false.into(),
                contained: true.into(),
            },
        }
    }

    /// Sets plain text, an [`HtmlString`](crate::HtmlString), a closure returning either
    /// from the [`Context`], or a string expression the browser follows.
    #[must_use]
    pub fn heading<Kind>(mut self, heading: impl Into<TextContent<Kind>>) -> Self {
        self.settings.heading = heading.into().0;
        self
    }

    /// Sets the text below the heading, as [`Self::heading`] takes it. Empty text clears it.
    #[must_use]
    pub fn description<Kind>(mut self, description: impl Into<TextContent<Kind>>) -> Self {
        self.settings.description = description.into().0;
        self
    }

    /// Sets the semantic heading level without changing its appearance. Defaults to [`HeadingLevel::H2`].
    #[must_use]
    pub fn heading_level(mut self, level: impl Into<Prop<HeadingLevel>>) -> Self {
        self.settings.heading_level = level.into();
        self
    }

    /// Sets an icon name, such as a [`Heroicon`](crate::Heroicon). An empty name clears it.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.settings.icon = icon.into();
        self
    }

    /// Sets the icon's color. Defaults to the primary color.
    #[must_use]
    pub fn icon_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.settings.icon_color = Some(color.into());
        self
    }

    /// Sets the icon's size to [`IconSize::Small`], [`IconSize::Medium`] or the default
    /// [`IconSize::Large`]. Rendering fails for another size.
    #[must_use]
    pub fn icon_size(mut self, size: impl Into<Prop<IconSize>>) -> Self {
        self.settings.icon_size = Some(size.into());
        self
    }

    /// Places the icon beside the text and reduces the padding. Defaults to false.
    #[must_use]
    pub fn compact(mut self, compact: impl Into<Prop<bool>>) -> Self {
        self.settings.compact = compact.into();
        self
    }

    /// Draws the empty state as a card. Defaults to true.
    #[must_use]
    pub fn contained(mut self, contained: impl Into<Prop<bool>>) -> Self {
        self.settings.contained = contained.into();
        self
    }

    /// Sets the actions or other schema content below the description.
    #[must_use]
    pub fn footer<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.component = self
            .component
            .with_slot("footer", components.into().0, false);
        self
    }

    /// Removes the footer.
    #[must_use]
    pub fn without_footer(mut self) -> Self {
        self.component = self.component.without_slot("footer");
        self
    }
}

impl From<EmptyState> for Component {
    fn from(state: EmptyState) -> Self {
        let EmptyState {
            component,
            settings,
        } = state;

        component.assert_leaf(&["footer"]);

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
    heading: Content,
    description: Content,
    heading_level: Prop<HeadingLevel>,
    icon: Prop<String>,
    icon_color: Option<Prop<Color>>,
    icon_size: Option<Prop<IconSize>>,
    compact: Prop<bool>,
    contained: Prop<bool>,
}

impl Settings {
    fn fixed(&self) -> Option<EmptyStateProps> {
        let icon_size = match &self.icon_size {
            Some(size) => Some(*size.value()?),
            None => None,
        };
        icon_size::check_standard(&json!(icon_size), "empty state").ok()?;

        Some(EmptyStateProps {
            heading: self.heading.fixed()?,
            description: Some(self.description.fixed()?).filter(|text| text != ""),
            heading_level: Some(*self.heading_level.value()?)
                .filter(|level| *level != HeadingLevel::H2),
            icon: non_empty(self.icon.value()?.clone()),
            icon_color: match &self.icon_color {
                Some(color) => Some(color.value()?.clone()),
                None => None,
            },
            icon_size,
            compact: self.compact.value()?.then_some(true),
            contained: (!*self.contained.value()?).then_some(false),
        })
    }

    async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let props = self
            .heading
            .render(Props::new(), "heading", context)
            .await?;
        let mut props = match &self.description {
            Content::Plain(text) => {
                props
                    .prop_map("description", text, context, non_empty)
                    .await?
            }
            Content::Html(html) => props.prop("description", html, context).await?,
        };

        if self.heading_level.value() != Some(&HeadingLevel::H2) {
            props = props
                .prop("headingLevel", &self.heading_level, context)
                .await?;
        }
        if self.icon.value().is_none_or(|icon| !icon.is_empty()) {
            props = props
                .prop_map("icon", &self.icon, context, non_empty)
                .await?;
        }
        if let Some(color) = &self.icon_color {
            props = props.prop("iconColor", color, context).await?;
        }
        if let Some(size) = &self.icon_size {
            let resolved = icon_size::resolve_standard(size, context, "empty state").await?;
            props = props.resolved("iconSize", resolved, size, context);
        }
        if self.compact.value() != Some(&false) {
            props = props.prop("compact", &self.compact, context).await?;
        }
        if self.contained.value() != Some(&true) {
            props = props.prop("contained", &self.contained, context).await?;
        }

        Ok(props)
    }
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct EmptyStateProps {
    heading: Value,
    description: Option<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    heading_level: Option<HeadingLevel>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon_color: Option<Color>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon_size: Option<IconSize>,
    #[serde(skip_serializing_if = "Option::is_none")]
    compact: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    contained: Option<bool>,
}

pub(crate) enum EmptyStateSource {
    Fixed(Component),
    Using(Box<dyn Fn(Context, EmptyState) -> CallbackFuture<Component> + Send + Sync>),
}

/// A component or a callback that customizes the default [`EmptyState`]. `Kind` is inferred.
pub struct EmptyStateContent<Kind>(pub(crate) EmptyStateSource, PhantomData<fn() -> Kind>);

impl<Kind> fmt::Debug for EmptyStateContent<Kind> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("EmptyStateContent")
            .finish_non_exhaustive()
    }
}

impl<C: Into<Component>> From<C> for EmptyStateContent<()> {
    fn from(component: C) -> Self {
        Self(EmptyStateSource::Fixed(component.into()), PhantomData)
    }
}

impl<F, Fut, C> From<F> for EmptyStateContent<(Fut, C)>
where
    F: Fn(Context, EmptyState) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<C>> + Send + 'static,
    C: Into<Component>,
{
    fn from(configure: F) -> Self {
        Self(
            EmptyStateSource::Using(Box::new(move |context, default| {
                let future = configure(context, default);
                Box::pin(async move { future.await.map(Into::into) })
            })),
            PhantomData,
        )
    }
}
