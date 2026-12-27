use std::sync::Arc;

use serde_json::{Value, json};

use super::{Component, CustomComponent};
use crate::props::{Prop, Props, non_empty};
use crate::{Color, Context, IconSize};

/// Shows a standalone icon without an action or form value.
#[derive(Clone, Debug)]
pub struct Icon {
    component: CustomComponent,
    settings: Settings,
}

crate::component_builders!(Icon);

impl Icon {
    /// Creates an icon with the name that [`icon()`](Self::icon) takes.
    #[must_use]
    pub fn new(icon: impl Into<Prop<String>>) -> Self {
        Self {
            component: CustomComponent::new("icon", ()),
            settings: Settings {
                icon: icon.into(),
                color: Color::Primary.into(),
                size: None,
                tooltip: None,
            },
        }
    }

    /// Sets an icon name, such as a [`Heroicon`](crate::Heroicon), a closure or an expression.
    /// An empty name hides the icon.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.settings.icon = icon.into();
        self
    }

    /// Sets a color, a closure or an expression. Defaults to [`Color::Primary`].
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.settings.color = color.into();
        self
    }

    /// Sets a size, a closure or an expression. Defaults to [`IconSize::Medium`].
    #[must_use]
    pub fn size(mut self, size: impl Into<Prop<IconSize>>) -> Self {
        self.settings.size = Some(size.into());
        self
    }

    /// Sets the text shown on hover and focus. It names the icon unless it already has a label.
    #[must_use]
    pub fn tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.settings.tooltip = Some(tooltip.into());
        self
    }
}

impl From<Icon> for Component {
    fn from(icon: Icon) -> Self {
        let Icon {
            component,
            settings,
        } = icon;
        component.assert_leaf(&[]);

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
    icon: Prop<String>,
    color: Prop<Color>,
    size: Option<Prop<IconSize>>,
    tooltip: Option<Prop<String>>,
}

impl Settings {
    fn fixed(&self) -> Option<Value> {
        let icon = self.icon.value()?;
        let mut props = json!({ "color": self.color.value()? });
        if !icon.is_empty() {
            props["icon"] = json!(icon);
        }
        if let Some(size) = &self.size {
            props["size"] = json!(size.value()?);
        }
        if let Some(tooltip) = &self.tooltip {
            props["tooltip"] = json!(tooltip.value()?);
        }
        Some(props)
    }

    async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let mut props = Props::new();
        if self.icon.value().is_none_or(|icon| !icon.is_empty()) {
            props = props
                .prop_map("icon", &self.icon, context, non_empty)
                .await?;
        }
        props = props.prop("color", &self.color, context).await?;
        if let Some(size) = &self.size {
            props = props.prop("size", size, context).await?;
        }
        if let Some(tooltip) = &self.tooltip {
            props = props.prop("tooltip", tooltip, context).await?;
        }
        Ok(props)
    }
}
