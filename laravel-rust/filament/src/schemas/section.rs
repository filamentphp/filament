use std::sync::Arc;

use laravel::str::Str;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use super::{Component, CustomComponent, Inner};
use crate::expression::Node;
use crate::forms::ContentSlot;
use crate::props::{Prop, Props, non_empty};
use crate::{Color, Context, IconSize};

/// The semantic HTML heading element, independent of its appearance.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum HeadingLevel {
    /// A page's primary heading.
    H1,
    /// A section heading, the default.
    #[default]
    H2,
    /// A third-level heading.
    H3,
    /// A fourth-level heading.
    H4,
    /// A fifth-level heading.
    H5,
    /// A sixth-level heading.
    H6,
}

impl From<HeadingLevel> for Prop<HeadingLevel> {
    fn from(level: HeadingLevel) -> Self {
        Self::fixed(level)
    }
}

/// Groups components under a heading.
///
/// Without a [`key()`](Section::key), a section that needs one, such as to persist whether it's
/// collapsed or for content in its slots, infers it from a fixed heading and its state path,
/// such as `billing::section` or `billing::settings::section`. Other sections have no key.
#[derive(Clone, Debug)]
pub struct Section {
    component: CustomComponent,
    settings: Settings,
}

crate::component_builders!(Section);

impl Section {
    /// Creates a section with this heading: text, a closure or an expression, as
    /// [`heading()`](Self::heading) takes. An empty heading is left out.
    #[must_use]
    pub fn new(heading: impl Into<Prop<String>>) -> Self {
        Self {
            component: CustomComponent::new("section", ()),
            settings: Settings {
                heading: heading.into(),
                description: Prop::fixed(String::new()),
                label: Prop::fixed(String::new()),
                heading_level: Prop::fixed(HeadingLevel::H2),
                icon: Prop::fixed(String::new()),
                icon_color: None,
                icon_size: None,
                aside: Prop::fixed(false),
                content_before: Prop::fixed(false),
                collapsible: None,
                collapsed: Prop::fixed(false),
                persist_collapsed: Prop::fixed(false),
                compact: Prop::fixed(false),
                secondary: Prop::fixed(false),
                divided: Prop::fixed(false),
                contained: Prop::fixed(true),
            },
        }
    }

    /// Sets the heading: text, a closure that works it out from the [`Context`] each time the
    /// section renders, such as from another field's value, or an [`Expression`](crate::expression::Expression)
    /// that the browser follows. An empty heading is left out.
    #[must_use]
    pub fn heading(mut self, heading: impl Into<Prop<String>>) -> Self {
        self.settings.heading = heading.into();
        self
    }

    /// Sets the text shown under the heading, as [`Section::heading`] takes it. An empty
    /// description is left out.
    #[must_use]
    pub fn description(mut self, description: impl Into<Prop<String>>) -> Self {
        self.settings.description = description.into();
        self
    }

    /// Sets a label above the section, between the [`Section::before_label`] and
    /// [`Section::after_label`] slots, as [`Section::heading`] takes it. An empty label is left out.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.settings.label = label.into();
        self
    }

    /// Sets the semantic heading level, defaulting to [`HeadingLevel::H2`]: a level,
    /// a closure or an expression. This does not change the heading's appearance.
    #[must_use]
    pub fn heading_level(mut self, level: impl Into<Prop<HeadingLevel>>) -> Self {
        self.settings.heading_level = level.into();
        self
    }

    /// Sets the icon beside the heading: an icon name, such as a [`Heroicon`](crate::Heroicon),
    /// a closure or an expression. An empty name clears it.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.settings.icon = icon.into();
        self
    }

    /// Sets the icon's color: a [`Color`], a closure or an expression.
    #[must_use]
    pub fn icon_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.settings.icon_color = Some(color.into());
        self
    }

    /// Sets the icon's size: [`IconSize::Small`], [`IconSize::Medium`] or [`IconSize::Large`],
    /// a closure or an expression. Defaults to [`IconSize::Large`]. Rendering fails for another
    /// size, including any value an expression could give.
    #[must_use]
    pub fn icon_size(mut self, size: impl Into<Prop<IconSize>>) -> Self {
        self.settings.icon_size = Some(size.into());
        self
    }

    /// Places the header beside the content when the section is at least 64rem
    /// wide, and above it otherwise: a flag, a closure or an expression. Defaults to false.
    #[must_use]
    pub fn aside(mut self, aside: impl Into<Prop<bool>>) -> Self {
        self.settings.aside = aside.into();
        self
    }

    /// Places the content before the header when it is [`Section::aside`]: a flag, a closure or
    /// an expression. Defaults to false.
    #[must_use]
    pub fn content_before(mut self, content_before: impl Into<Prop<bool>>) -> Self {
        self.settings.content_before = content_before.into();
        self
    }

    /// Allows browser expansion and collapse, independently of the initial state.
    #[must_use]
    pub fn collapsible(mut self, collapsible: impl Into<Prop<bool>>) -> Self {
        self.settings.collapsible = Some(collapsible.into());
        self
    }

    /// Sets the initial presentation, without changing child form participation. It also makes
    /// the section collapsible unless [`Section::collapsible`] was set.
    #[must_use]
    pub fn collapsed(mut self, collapsed: impl Into<Prop<bool>>) -> Self {
        self.settings.collapsed = collapsed.into();
        self.settings
            .collapsible
            .get_or_insert_with(|| Prop::fixed(true));
        self
    }

    /// Remembers the user's choice in the browser, under the section's absolute key: a flag,
    /// a closure or an expression. Defaults to false.
    ///
    /// Startup validation reports a section without a [`key()`](Section::key) or a fixed
    /// heading to infer one from, unless persistence is a fixed `false`.
    #[must_use]
    pub fn persist_collapsed(mut self, persist: impl Into<Prop<bool>>) -> Self {
        self.settings.persist_collapsed = persist.into();
        self
    }

    /// Uses less padding: a flag, a closure or an expression. Defaults to false.
    #[must_use]
    pub fn compact(mut self, compact: impl Into<Prop<bool>>) -> Self {
        self.settings.compact = compact.into();
        self
    }

    /// Uses a less contrasting background: a flag, a closure or an expression. Defaults to false.
    #[must_use]
    pub fn secondary(mut self, secondary: impl Into<Prop<bool>>) -> Self {
        self.settings.secondary = secondary.into();
        self
    }

    /// Divides the content's components from each other: a flag, a closure or an expression.
    /// Defaults to false.
    #[must_use]
    pub fn divided(mut self, divided: impl Into<Prop<bool>>) -> Self {
        self.settings.divided = divided.into();
        self
    }

    /// Draws the section as a card: a flag, a closure or an expression. Defaults to true.
    #[must_use]
    pub fn contained(mut self, contained: impl Into<Prop<bool>>) -> Self {
        self.settings.contained = contained.into();
        self
    }

    /// Sets schema content after the heading and description, inside the header.
    #[must_use]
    pub fn after_header<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.component = self
            .component
            .with_slot("afterHeader", components.into().0, false);
        self
    }

    /// Removes the content after the heading and description.
    #[must_use]
    pub fn without_after_header(mut self) -> Self {
        self.component = self.component.without_slot("afterHeader");
        self
    }

    /// Sets schema content below the section body.
    #[must_use]
    pub fn footer<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.component = self
            .component
            .with_slot("footer", components.into().0, false);
        self
    }

    /// Removes the content below the section body.
    #[must_use]
    pub fn without_footer(mut self) -> Self {
        self.component = self.component.without_slot("footer");
        self
    }

    /// Sets schema content before the [`Section::label`].
    #[must_use]
    pub fn before_label<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.component = self
            .component
            .with_slot("beforeLabel", components.into().0, true);
        self
    }

    /// Removes the content before the [`Section::label`].
    #[must_use]
    pub fn without_before_label(mut self) -> Self {
        self.component = self.component.without_slot("beforeLabel");
        self
    }

    /// Sets schema content after the [`Section::label`].
    #[must_use]
    pub fn after_label<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.component = self
            .component
            .with_slot("afterLabel", components.into().0, true);
        self
    }

    /// Removes the content after the [`Section::label`].
    #[must_use]
    pub fn without_after_label(mut self) -> Self {
        self.component = self.component.without_slot("afterLabel");
        self
    }

    /// Sets schema content above the section, below its label.
    #[must_use]
    pub fn above_content<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.component = self
            .component
            .with_slot("aboveContent", components.into().0, true);
        self
    }

    /// Removes the content above the section.
    #[must_use]
    pub fn without_above_content(mut self) -> Self {
        self.component = self.component.without_slot("aboveContent");
        self
    }

    /// Sets schema content below the section.
    #[must_use]
    pub fn below_content<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.component = self
            .component
            .with_slot("belowContent", components.into().0, true);
        self
    }

    /// Removes the content below the section.
    #[must_use]
    pub fn without_below_content(mut self) -> Self {
        self.component = self.component.without_slot("belowContent");
        self
    }
}

impl From<Section> for Component {
    fn from(section: Section) -> Self {
        let Section {
            mut component,
            settings,
        } = section;

        if component.key.is_none()
            && settings.needs_key(&component)
            && let Some(slug) = settings
                .heading
                .value()
                .map(|heading| heading.ascii().slug())
                .filter(|slug| !slug.is_empty())
        {
            component.key = Some(match component.nested_state_path() {
                Some(path) if !path.is_empty() => format!("{slug}::{path}::section"),
                _ => format!("{slug}::section"),
            });
        }

        let persists_collapsed = settings.persist_collapsed.value() != Some(&false);
        component = component.validate_using(move |component| {
            if persists_collapsed && component.get_key().is_none_or(str::is_empty) {
                return Err(vec![
                    "it persists its collapsed state, so it needs key() or a fixed heading"
                        .to_owned(),
                ]);
            }

            Ok(())
        });

        component.supports_local_items = settings.is_local();

        for slot in &mut component.slots {
            if let Inner::Node(node) = Arc::make_mut(&mut slot.0)
                && matches!(node.get_key(), Some("beforeLabel" | "afterLabel"))
            {
                node.hidden = settings.label.is_blank();
            }
        }

        let component = if let Some(props) = settings.fixed() {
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

/// A section's settings, apart from those every component has.
#[derive(Clone, Debug)]
struct Settings {
    heading: Prop<String>,
    description: Prop<String>,
    label: Prop<String>,
    heading_level: Prop<HeadingLevel>,
    icon: Prop<String>,
    icon_color: Option<Prop<Color>>,
    icon_size: Option<Prop<IconSize>>,
    aside: Prop<bool>,
    content_before: Prop<bool>,
    /// `None` until [`Section::collapsible`] or [`Section::collapsed`] sets it.
    collapsible: Option<Prop<bool>>,
    collapsed: Prop<bool>,
    persist_collapsed: Prop<bool>,
    compact: Prop<bool>,
    secondary: Prop<bool>,
    divided: Prop<bool>,
    contained: Prop<bool>,
}

impl Settings {
    /// Whether the section uses a key to address itself or its content, which an ordinary
    /// section doesn't.
    fn needs_key(&self, component: &CustomComponent) -> bool {
        self.persist_collapsed.value() != Some(&false) || component.needs_key()
    }

    /// The flags sent only when they aren't a fixed `false`, by prop name.
    fn flags(&self) -> [(&'static str, &Prop<bool>); 7] {
        [
            ("aside", &self.aside),
            ("contentBefore", &self.content_before),
            ("collapsed", &self.collapsed),
            ("persistCollapsed", &self.persist_collapsed),
            ("compact", &self.compact),
            ("secondary", &self.secondary),
            ("divided", &self.divided),
        ]
    }

    /// Whether every setting renders without an application callback.
    fn is_local(&self) -> bool {
        self.heading.is_local()
            && self.description.is_local()
            && self.label.is_local()
            && self.heading_level.is_local()
            && self.icon.is_local()
            && self.icon_color.as_ref().is_none_or(Prop::is_local)
            && self.icon_size.as_ref().is_none_or(Prop::is_local)
            && self.collapsible.as_ref().is_none_or(Prop::is_local)
            && self.flags().iter().all(|(_, flag)| flag.is_local())
            && self.contained.is_local()
    }

    /// The props when every setting is fixed. An unsupported icon size renders through
    /// [`Settings::props`], which fails.
    fn fixed(&self) -> Option<SectionProps> {
        let flag = |flag: &Prop<bool>| flag.value().copied().map(|flag| flag.then_some(true));
        let icon_size = match &self.icon_size {
            Some(size) => Some(*size.value()?),
            None => None,
        };
        supported_icon_size(&json!(icon_size)).ok()?;

        Some(SectionProps {
            heading: non_empty(self.heading.value()?.clone()),
            description: non_empty(self.description.value()?.clone()),
            label: non_empty(self.label.value()?.clone()),
            heading_level: Some(*self.heading_level.value()?)
                .filter(|level| *level != HeadingLevel::H2),
            icon: non_empty(self.icon.value()?.clone()),
            icon_color: match &self.icon_color {
                Some(color) => Some(color.value()?.clone()),
                None => None,
            },
            icon_size,
            aside: flag(&self.aside)?,
            content_before: flag(&self.content_before)?,
            collapsible: match &self.collapsible {
                Some(collapsible) => flag(collapsible)?,
                None => None,
            },
            collapsed: flag(&self.collapsed)?,
            persist_collapsed: flag(&self.persist_collapsed)?,
            compact: flag(&self.compact)?,
            secondary: flag(&self.secondary)?,
            divided: flag(&self.divided)?,
            contained: (!*self.contained.value()?).then_some(false),
        })
    }

    async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let mut props = Props::new()
            .prop_map("heading", &self.heading, context, non_empty)
            .await?
            .prop_map("description", &self.description, context, non_empty)
            .await?;

        if self.label.value().is_none_or(|label| !label.is_empty()) {
            props = props
                .prop_map("label", &self.label, context, non_empty)
                .await?;
        }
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
        if let Some(icon_color) = &self.icon_color {
            props = props.prop("iconColor", icon_color, context).await?;
        }
        if let Some(icon_size) = &self.icon_size {
            if let Some(expression) = icon_size.expression_node_at(&[]) {
                supported_icon_sizes(&expression)?;
            }
            let resolved = icon_size.resolve(context).await?;
            supported_icon_size(&json!(resolved))?;
            props = props.resolved("iconSize", resolved, icon_size, context);
        }
        if let Some(collapsible) = &self.collapsible
            && collapsible.value() != Some(&false)
        {
            props = props.prop("collapsible", collapsible, context).await?;
        }
        for (name, flag) in self.flags() {
            if flag.value() != Some(&false) {
                props = props.prop(name, flag, context).await?;
            }
        }
        if self.contained.value() != Some(&true) {
            props = props.prop("contained", &self.contained, context).await?;
        }

        Ok(props)
    }
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct SectionProps {
    heading: Option<String>,
    description: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    label: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    heading_level: Option<HeadingLevel>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon_color: Option<Color>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon_size: Option<IconSize>,
    #[serde(skip_serializing_if = "Option::is_none")]
    aside: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    content_before: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    collapsible: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    collapsed: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    persist_collapsed: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    compact: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    secondary: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    divided: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    contained: Option<bool>,
}

/// Fails for an icon size other than none, small, medium or large, the sizes a section's icon
/// is drawn at.
fn supported_icon_size(size: &Value) -> laravel::Result<()> {
    if size.is_null() || matches!(size.as_str(), Some("sm" | "md" | "lg")) {
        Ok(())
    } else {
        Err(laravel::Error::msg(format!(
            "unsupported section icon size {size}"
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
