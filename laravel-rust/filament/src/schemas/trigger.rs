use std::fmt;
use std::sync::Arc;

use serde_json::Value;

use super::{Badge, Breakpoint, Button, DropdownItem, IconButton, Link};
use crate::expression::Node;
use crate::props::{Prop, Props};
use crate::{Color, Context, IconPosition, IconSize, Size};

/// The settings of every trigger kind. Each kind offers setters for its own.
#[derive(Clone, Debug, Default)]
pub(crate) struct TriggerSettings {
    pub(crate) tooltip: Option<Prop<String>>,
    pub(crate) size: Option<Prop<Size>>,
    pub(crate) outlined: Option<Prop<bool>>,
    pub(crate) hidden_label: Option<Prop<bool>>,
    pub(crate) icon_position: Option<Prop<IconPosition>>,
    pub(crate) icon_size: Option<Prop<IconSize>>,
    pub(crate) labeled_from: Option<Prop<Breakpoint>>,
    pub(crate) badge: Option<Prop<String>>,
    pub(crate) badge_color: Option<Prop<Color>>,
}

impl TriggerSettings {
    /// Adds the settings that are set, failing for an icon size or breakpoint the UI can't
    /// draw, including any result an expression could send the browser.
    async fn render(&self, mut props: Props, context: &Context) -> laravel::Result<Props> {
        const ICON_SIZES: &[&str] = &["sm", "md", "lg"];

        macro_rules! render {
            ($($field:ident => $name:literal),+) => {
                $(if let Some(value) = &self.$field {
                    props = props.prop($name, value, context).await?;
                })+
            };
        }
        render!(
            tooltip => "tooltip",
            size => "size",
            icon_size => "iconSize",
            icon_position => "iconPosition",
            labeled_from => "labeledFrom",
            badge => "badge",
            badge_color => "badgeColor",
            outlined => "outlined",
            hidden_label => "hiddenLabel"
        );

        check(
            &props,
            "iconSize",
            self.icon_size.as_ref(),
            &|value| {
                value
                    .as_str()
                    .is_some_and(|size| ICON_SIZES.contains(&size))
            },
            false,
        )?;
        check(
            &props,
            "labeledFrom",
            self.labeled_from.as_ref(),
            &|value| value != "default" && Breakpoint::is_viewport(value),
            false,
        )?;
        Ok(props)
    }
}

/// Adds a trigger kind's setters for the named settings.
macro_rules! trigger_setters {
    ($owner:ident: $($field:ident),+ $(,)?) => {
        impl $owner {
            $($crate::schemas::trigger::trigger_setters!(@setter $field);)+
        }
    };
    (@setter tooltip) => {
        /// Sets the tooltip.
        #[must_use]
        pub fn tooltip(mut self, tooltip: impl Into<$crate::props::Prop<String>>) -> Self {
            self.settings.tooltip = Some(tooltip.into());
            self
        }
    };
    (@setter icon_size) => {
        /// Sets the icon size: small, medium or large. Any other size fails the render.
        #[must_use]
        pub fn icon_size(mut self, size: impl Into<$crate::props::Prop<$crate::IconSize>>) -> Self {
            self.settings.icon_size = Some(size.into());
            self
        }
    };
    (@setter size) => {
        /// Sets the size.
        #[must_use]
        pub fn size(mut self, size: impl Into<$crate::props::Prop<$crate::Size>>) -> Self {
            self.settings.size = Some(size.into());
            self
        }
    };
    (@setter outlined) => {
        /// Uses an outlined button.
        #[must_use]
        pub fn outlined(mut self, outlined: impl Into<$crate::props::Prop<bool>>) -> Self {
            self.settings.outlined = Some(outlined.into());
            self
        }
    };
    (@setter hidden_label) => {
        /// Hides the visible label, which stays the accessible name.
        #[must_use]
        pub fn hidden_label(mut self, hidden: impl Into<$crate::props::Prop<bool>>) -> Self {
            self.settings.hidden_label = Some(hidden.into());
            self
        }
    };
    (@setter icon_position) => {
        /// Positions the icon before or after the label.
        #[must_use]
        pub fn icon_position(
            mut self,
            position: impl Into<$crate::props::Prop<$crate::IconPosition>>,
        ) -> Self {
            self.settings.icon_position = Some(position.into());
            self
        }
    };
    (@setter labeled_from) => {
        /// Shows the label from this breakpoint upwards, and only the icon below it.
        #[must_use]
        pub fn labeled_from(
            mut self,
            breakpoint: impl Into<$crate::props::Prop<$crate::schemas::Breakpoint>>,
        ) -> Self {
            self.settings.labeled_from = Some(breakpoint.into());
            self
        }
    };
    (@setter badge) => {
        /// Sets the badge text.
        #[must_use]
        pub fn badge(mut self, badge: impl Into<$crate::props::Prop<String>>) -> Self {
            self.settings.badge = Some(badge.into());
            self
        }
    };
    (@setter badge_color) => {
        /// Sets the badge color.
        #[must_use]
        pub fn badge_color(mut self, color: impl Into<$crate::props::Prop<$crate::Color>>) -> Self {
            self.settings.badge_color = Some(color.into());
            self
        }
    };
}
pub(crate) use trigger_setters;

/// How an action or an action group is drawn: a [`Button`], [`Link`], [`IconButton`],
/// [`Badge`] or [`DropdownItem`]. Settings that only change the drawing live on the trigger.
/// The label, color and icon stay on the action, since they also present its modal.
///
/// Each kind converts into a `Trigger`, and [`tooltip()`](Self::tooltip) and
/// [`icon_size()`](Self::icon_size) work on any kind, so a callback can set them without
/// knowing which trigger the action ends up with.
#[derive(Clone, Debug)]
pub enum Trigger {
    /// A button, the default for an action.
    Button(Button),
    /// A text link.
    Link(Link),
    /// Only the icon, with the label as its accessible name. The default for an action group.
    IconButton(IconButton),
    /// A badge.
    Badge(Badge),
    /// An item in a dropdown menu, which an action group draws each of its actions with.
    DropdownItem(DropdownItem),
}

impl Trigger {
    /// Sets the tooltip.
    #[must_use]
    pub fn tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.settings_mut().tooltip = Some(tooltip.into());
        self
    }

    /// Sets the icon size: small, medium or large. Any other size fails the render.
    #[must_use]
    pub fn icon_size(mut self, size: impl Into<Prop<IconSize>>) -> Self {
        self.settings_mut().icon_size = Some(size.into());
        self
    }

    fn settings(&self) -> &TriggerSettings {
        match self {
            Self::Button(trigger) => &trigger.settings,
            Self::Link(trigger) => &trigger.settings,
            Self::IconButton(trigger) => &trigger.settings,
            Self::Badge(trigger) => &trigger.settings,
            Self::DropdownItem(trigger) => &trigger.settings,
        }
    }

    fn settings_mut(&mut self) -> &mut TriggerSettings {
        match self {
            Self::Button(trigger) => &mut trigger.settings,
            Self::Link(trigger) => &mut trigger.settings,
            Self::IconButton(trigger) => &mut trigger.settings,
            Self::Badge(trigger) => &mut trigger.settings,
            Self::DropdownItem(trigger) => &mut trigger.settings,
        }
    }

    /// The wire name of its kind.
    pub(crate) fn kind(&self) -> &'static str {
        match self {
            Self::Button(_) => "button",
            Self::Link(_) => "link",
            Self::IconButton(_) => "iconButton",
            Self::Badge(_) => "badge",
            Self::DropdownItem(_) => "dropdownItem",
        }
    }
}

macro_rules! trigger_kinds {
    ($($kind:ident => $name:literal),+) => {
        $(
            impl From<$kind> for Trigger {
                fn from(trigger: $kind) -> Self {
                    Self::$kind(trigger)
                }
            }

            impl<F> TriggerConfiguration<fn($kind)> for F
            where
                F: Fn($kind) -> $kind + Send + Sync + 'static,
            {
                fn into_change(self) -> TriggerChange {
                    TriggerChange(Change::Customize(Arc::new(move |trigger| match trigger {
                        Trigger::$kind(trigger) => Ok(self(trigger).into()),
                        other => Err(laravel::Error::msg(format!(
                            "a trigger callback for a {} received a {} trigger",
                            $name,
                            other.kind()
                        ))),
                    })))
                }
            }
        )+
    };
}

trigger_kinds!(
    Button => "button",
    Link => "link",
    IconButton => "iconButton",
    Badge => "badge",
    DropdownItem => "dropdownItem"
);

/// A replacement or a customization passed to `trigger()` on an
/// [`Action`](crate::actions::Action) or an [`ActionGroup`](crate::actions::ActionGroup).
///
/// Pass a trigger, such as `Link::new()`, to replace the trigger and drop earlier
/// customizations. Pass a closure that takes and returns a [`Trigger`], or one kind such as
/// [`Link`], to customize the trigger the action ends up with when it renders, after
/// shortcuts such as `link()` and the default from the slot it's in. A closure for one kind
/// fails the render when the action ends up with another. `Kind` is inferred.
pub trait TriggerConfiguration<Kind> {
    #[doc(hidden)]
    fn into_change(self) -> TriggerChange;
}

#[doc(hidden)]
pub struct TriggerChange(Change);

impl fmt::Debug for TriggerChange {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match &self.0 {
            Change::Replace(trigger) => formatter.debug_tuple("Replace").field(trigger).finish(),
            Change::Customize(_) => formatter.debug_struct("Customize").finish_non_exhaustive(),
        }
    }
}

type TriggerCallback = Arc<dyn Fn(Trigger) -> laravel::Result<Trigger> + Send + Sync>;

enum Change {
    Replace(Trigger),
    Customize(TriggerCallback),
}

impl<T: Into<Trigger>> TriggerConfiguration<Trigger> for T {
    fn into_change(self) -> TriggerChange {
        TriggerChange(Change::Replace(self.into()))
    }
}

impl<F> TriggerConfiguration<fn(Trigger)> for F
where
    F: Fn(Trigger) -> Trigger + Send + Sync + 'static,
{
    fn into_change(self) -> TriggerChange {
        TriggerChange(Change::Customize(Arc::new(move |trigger| {
            Ok(self(trigger))
        })))
    }
}

/// An action's or a group's explicit trigger, its default and the callbacks that customize
/// whichever one wins.
#[derive(Clone, Default)]
pub(crate) struct Triggers {
    explicit: Option<Trigger>,
    default: Option<Trigger>,
    callbacks: Vec<TriggerCallback>,
}

impl fmt::Debug for Triggers {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Triggers")
            .field("explicit", &self.explicit)
            .field("default", &self.default)
            .field("callbacks", &self.callbacks.len())
            .finish()
    }
}

impl Triggers {
    pub(crate) fn is_configured(&self) -> bool {
        self.explicit.is_some() || self.default.is_some() || !self.callbacks.is_empty()
    }

    pub(crate) fn configure(&mut self, change: TriggerChange) {
        match change.0 {
            Change::Replace(trigger) => {
                self.explicit = Some(trigger);
                self.callbacks.clear();
            }
            Change::Customize(callback) => self.callbacks.push(callback),
        }
    }

    /// Replaces the explicit trigger, keeping the callbacks, as shortcuts such as `link()` do.
    pub(crate) fn set(&mut self, trigger: impl Into<Trigger>) {
        self.explicit = Some(trigger.into());
    }

    pub(crate) fn set_default(&mut self, trigger: Trigger) {
        self.default = Some(trigger);
    }

    /// The trigger an action (or, with `group`, an action group) is drawn with in `context`:
    /// in a dropdown menu, always a dropdown item; otherwise the explicit trigger, its own
    /// default, its slot's default or the built-in one, in that order, taking the size of the
    /// first one after it that sets a size unless it sets its own, then customized by the
    /// callbacks in the order they were added.
    fn resolve(&self, context: &Context, group: bool) -> laravel::Result<Trigger> {
        let mut trigger = if context.in_menu {
            [&self.explicit, &self.default]
                .into_iter()
                .flatten()
                .find(|trigger| matches!(trigger, Trigger::DropdownItem(_)))
                .cloned()
                .unwrap_or_else(|| DropdownItem::new().into())
        } else {
            let slot =
                context.default_triggers.as_deref().map(
                    |(action, action_group)| {
                        if group { action_group } else { action }
                    },
                );
            let mut candidates = [self.explicit.as_ref(), self.default.as_ref(), slot]
                .into_iter()
                .flatten();
            let mut trigger = candidates.next().cloned().unwrap_or_else(|| {
                if group {
                    IconButton::new().into()
                } else {
                    Button::new().into()
                }
            });
            // A slot's small size also applies to a trigger that replaces its default.
            if trigger.settings().size.is_none() {
                trigger.settings_mut().size =
                    candidates.find_map(|candidate| candidate.settings().size.clone());
            }
            trigger
        };
        for callback in &self.callbacks {
            trigger = callback(trigger)?;
        }
        match (context.in_menu, matches!(trigger, Trigger::DropdownItem(_))) {
            (true, false) => Err(laravel::Error::msg(
                "an action in a dropdown menu must use a dropdown item trigger",
            )),
            (false, true) => Err(laravel::Error::msg(
                "a dropdown item trigger must be in an action group's dropdown menu",
            )),
            _ => Ok(trigger),
        }
    }

    /// Adds the resolved trigger's kind and settings, returning the kind.
    pub(crate) async fn render(
        &self,
        props: Props,
        context: &Context,
        group: bool,
    ) -> laravel::Result<(Props, &'static str)> {
        let trigger = self.resolve(context, group)?;
        let props = props.insert("trigger", trigger.kind());
        let props = trigger.settings().render(props, context).await?;
        Ok((props, trigger.kind()))
    }
}

/// Fails when the rendered prop `name`, or any result its expression could send the browser,
/// is neither `null` nor a value `allowed` accepts. With `literal`, an expression may only
/// choose between fixed results, not send one it reads from state.
pub(crate) fn check<T: Clone + Send + 'static>(
    props: &Props,
    name: &str,
    setting: Option<&Prop<T>>,
    allowed: &dyn Fn(&Value) -> bool,
    literal: bool,
) -> laravel::Result<()> {
    if let Some(expression) = setting.and_then(|setting| setting.expression_node_at(&[])) {
        supported(&expression, name, allowed, literal)?;
    }
    if let Some(value) = props.values.get(name) {
        supported(&Node::Value(value.clone()), name, allowed, literal)?;
    }
    Ok(())
}

fn supported(
    node: &Node,
    name: &str,
    allowed: &dyn Fn(&Value) -> bool,
    literal: bool,
) -> laravel::Result<()> {
    match node {
        Node::Value(value) if value.is_null() || allowed(value) => Ok(()),
        Node::Value(value) => Err(laravel::Error::msg(format!("unsupported {name} {value}"))),
        Node::If(_, then, otherwise) => {
            supported(then, name, allowed, literal)?;
            supported(otherwise, name, allowed, literal)
        }
        Node::Switch {
            cases, otherwise, ..
        } => {
            for (_, then) in cases {
                supported(then, name, allowed, literal)?;
            }
            supported(otherwise, name, allowed, literal)
        }
        _ if literal => Err(laravel::Error::msg(format!("{name} can't come from state"))),
        _ => Ok(()),
    }
}
