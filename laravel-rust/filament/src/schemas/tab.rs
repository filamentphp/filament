use std::fmt;
use std::marker::PhantomData;
use std::sync::Arc;

use serde::Serialize;
use serde::de::IgnoredAny;
use serde_json::Value;

use super::tabs::{Label, label_builders};
use super::{Component, CustomComponent, TextContent, trigger};
use crate::forms::{CallbackFuture, to_text};
use crate::props::{Prop, Props, attributes, non_empty};
use crate::{Color, Context, HtmlString, IconPosition};

/// One panel in a [`Tabs`](super::Tabs) group. Give a tab without a fixed plain label a key.
/// [`id()`](Self::id) identifies the panel, while [`extra_attributes()`](Self::extra_attributes)
/// applies to its header.
#[derive(Clone, Debug)]
pub struct Tab {
    component: CustomComponent,
    settings: Settings,
}

crate::component_builders!(Tab);
label_builders!(Tab);

macro_rules! badge_settings {
    ($($(#[$documentation:meta])* $name:ident, $remove:ident: $kind:ty $(; $html:literal)?),+ $(,)?) => {
        impl Tab {
            $($(#[$documentation])*
            #[must_use]
            pub fn $name<Kind>(mut self, value: impl Into<TabBadgeSetting<$kind, Kind $(, $html)?>>) -> Self {
                self.settings.$name = Some(value.into().0);
                self
            }

            #[doc = concat!("Clears the setting from `", stringify!($name), "()`.")]
            #[must_use]
            pub fn $remove(mut self) -> Self {
                self.settings.$name = None;
                self
            })+
        }
    };
}

badge_settings!(
    /// Sets the badge's color. Defaults to the primary color.
    badge_color, without_badge_color: Color,
    /// Sets the badge's icon.
    badge_icon, without_badge_icon: String,
    /// Places the badge's icon before or after its text.
    badge_icon_position, without_badge_icon_position: IconPosition,
    /// Sets the badge's tooltip. HTML contributes only its plain text.
    badge_tooltip, without_badge_tooltip: String; true,
);

impl Tab {
    /// Sets the tab's icon, such as a [`Heroicon`](crate::Heroicon).
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        let icon = icon.into();
        self.settings.icon = (!icon.value().is_some_and(String::is_empty)).then_some(icon);
        self
    }

    /// Removes the tab's icon.
    #[must_use]
    pub fn without_icon(mut self) -> Self {
        self.settings.icon = None;
        self
    }

    /// Places the icon before or after the label.
    #[must_use]
    pub fn icon_position(mut self, position: impl Into<Prop<IconPosition>>) -> Self {
        self.settings.icon_position = Some(position.into());
        self
    }

    /// Restores the default position before the label.
    #[must_use]
    pub fn without_icon_position(mut self) -> Self {
        self.settings.icon_position = None;
        self
    }

    /// Shows text or a number beside the label. A closure or expression may return null.
    #[must_use]
    pub fn badge(mut self, badge: impl Into<Prop<Value>>) -> Self {
        let badge = badge.into();
        self.settings.badge = (badge.value() != Some(&Value::Null)).then_some(badge);
        self
    }

    /// Removes the badge, keeping its presentation settings.
    #[must_use]
    pub fn without_badge(mut self) -> Self {
        self.settings.badge = None;
        self
    }

    /// Loads the badge separately when the tabs enter the viewport. Takes a flag or server closure.
    #[must_use]
    pub fn lazy_loaded_badge(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.lazy_loaded_badge = condition.into();
        self
    }
}

impl Default for Tab {
    fn default() -> Self {
        Self {
            component: CustomComponent::new("tab", ()),
            settings: Settings {
                label: Label::default(),
                panel_id: None,
                tab_key: None,
                icon: None,
                icon_position: None,
                badge: None,
                badge_color: None,
                badge_icon: None,
                badge_icon_position: None,
                badge_tooltip: None,
                lazy_loaded_badge: false.into(),
            },
        }
    }
}

impl From<Tab> for Component {
    fn from(tab: Tab) -> Self {
        let Tab {
            mut component,
            mut settings,
        } = tab;
        settings.label.infer_key(&mut component);
        settings.panel_id = component.id.take();
        settings.tab_key = component
            .get_key()
            .filter(|key| key.contains('.'))
            .map(str::to_owned);

        let invalid_lazy = settings.lazy_loaded_badge.is_expression();
        let invalid_badge = settings
            .badge
            .as_ref()
            .and_then(Prop::value)
            .is_some_and(|value| !badge_value(value));
        component = component.validate_using(move |component| {
            if component.get_key().is_none_or(|key| key.trim().is_empty()) {
                return Err(vec!["a tab needs key() or a fixed label".to_owned()]);
            }
            if invalid_badge {
                return Err(vec!["a tab badge must be text or a number".to_owned()]);
            }
            if invalid_lazy {
                return Err(vec![
                    "lazy_loaded_badge() does not accept an expression".to_owned(),
                ]);
            }
            Ok(())
        });

        let settings = Arc::new(settings);
        if settings.lazy_loaded_badge.value() != Some(&false) {
            let settings = Arc::clone(&settings);
            component = component.method("getBadge", move |context, _: IgnoredAny| {
                let settings = Arc::clone(&settings);
                async move {
                    if !settings.lazy_loaded_badge.resolve(&context).await? {
                        return Err(laravel::abort(404));
                    }
                    let badge = settings.badge_props(Props::new(), &context).await?;
                    Ok(badge.into_prepared())
                }
            });
        }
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
    label: Label,
    panel_id: Option<Box<Prop<String>>>,
    tab_key: Option<String>,
    icon: Option<Prop<String>>,
    icon_position: Option<Prop<IconPosition>>,
    badge: Option<Prop<Value>>,
    badge_color: Option<Decoration<Color>>,
    badge_icon: Option<Decoration<String>>,
    badge_icon_position: Option<Decoration<IconPosition>>,
    badge_tooltip: Option<Decoration<String>>,
    lazy_loaded_badge: Prop<bool>,
}

impl Settings {
    async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let mut props = self.label.props(context).await?;
        if let Some(key) = &self.tab_key {
            props = props.insert("tabKey", key);
        }
        if let Some(id) = &self.panel_id {
            let panel = attributes(&[], Some(id), context, context.state()).await?;
            if !panel.is_empty() {
                props = props.insert("extraPanelAttributes", panel);
            }
        }
        if let Some(icon) = &self.icon {
            props = props.prop_map("icon", icon, context, non_empty).await?;
        }
        if let Some(position) = &self.icon_position {
            props = props.prop("iconPosition", position, context).await?;
        }
        if self.lazy_loaded_badge.resolve(context).await? {
            return Ok(props.insert("lazyLoadedBadge", true));
        }
        self.badge_props(props, context).await
    }

    async fn badge_props(&self, mut props: Props, context: &Context) -> laravel::Result<Props> {
        let Some(badge) = &self.badge else {
            return Ok(props);
        };
        props = props.prop("badge", badge, context).await?;
        trigger::check(&props, "badge", Some(badge), &badge_value, false)?;
        let badge = to_text(props.values["badge"].clone());
        let badge = badge.as_str();
        if let Some(color) = &self.badge_color {
            props = color.render(props, "badgeColor", context, badge).await?;
        }
        if let Some(icon) = &self.badge_icon {
            props = icon.render(props, "badgeIcon", context, badge).await?;
        }
        if let Some(position) = &self.badge_icon_position {
            props = position
                .render(props, "badgeIconPosition", context, badge)
                .await?;
        }
        if let Some(tooltip) = &self.badge_tooltip {
            props = tooltip
                .render(props, "badgeTooltip", context, badge)
                .await?;
        }
        Ok(props)
    }
}

fn badge_value(value: &Value) -> bool {
    value.is_string() || value.is_number()
}

/// A fixed setting, expression or closure for a tab badge. A closure can take the resolved
/// badge as an `Option<String>` after the [`Context`]. `Kind` is inferred.
#[derive(Debug)]
pub struct TabBadgeSetting<T, Kind, const HTML: bool = false>(
    Decoration<T>,
    PhantomData<fn() -> Kind>,
);

impl<T, P: Into<Prop<T>>, const HTML: bool> From<P> for TabBadgeSetting<T, (), HTML> {
    fn from(value: P) -> Self {
        Self(Decoration::Prop(value.into()), PhantomData)
    }
}

impl<T, F, Fut, R, const HTML: bool> From<F> for TabBadgeSetting<T, (Fut, R), HTML>
where
    F: Fn(Context, Option<String>) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    R: Into<Option<T>>,
{
    fn from(callback: F) -> Self {
        Self(
            Decoration::Using(Arc::new(move |context, badge| {
                let result = callback(context, badge);
                Box::pin(async move { result.await.map(Into::into) })
            })),
            PhantomData,
        )
    }
}

impl<Kind, P: Into<TabBadgeSetting<HtmlString, Kind>>> From<P>
    for TabBadgeSetting<String, (Kind,), true>
{
    fn from(value: P) -> Self {
        let decoration = match value.into().0 {
            Decoration::Prop(html) => Decoration::Prop(Prop::from(move |context: Context| {
                let html = html.clone();
                async move { Ok(html.resolve(&context).await?.plain().to_owned()) }
            })),
            Decoration::Using(callback) => Decoration::Using(Arc::new(move |context, badge| {
                let result = callback(context, badge);
                Box::pin(async move { Ok(result.await?.map(|html| html.plain().to_owned())) })
            })),
        };
        Self(decoration, PhantomData)
    }
}

type BadgeCallback<T> =
    Arc<dyn Fn(Context, Option<String>) -> CallbackFuture<Option<T>> + Send + Sync>;

#[derive(Clone)]
enum Decoration<T> {
    Prop(Prop<T>),
    Using(BadgeCallback<T>),
}

impl<T: Clone + Send + Serialize + 'static> Decoration<T> {
    async fn render(
        &self,
        props: Props,
        name: &str,
        context: &Context,
        badge: Option<&str>,
    ) -> laravel::Result<Props> {
        match self {
            Self::Prop(prop) => props.prop(name, prop, context).await,
            Self::Using(callback) => {
                let context = context.with_state(context.state().snapshot());
                Ok(props.insert(name, callback(context, badge.map(str::to_owned)).await?))
            }
        }
    }
}

impl<T: fmt::Debug> fmt::Debug for Decoration<T> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Prop(prop) => prop.fmt(formatter),
            Self::Using(_) => formatter.debug_struct("Using").finish_non_exhaustive(),
        }
    }
}
