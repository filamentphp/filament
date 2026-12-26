use std::mem;
use std::sync::Arc;

use serde_json::{Value, json};

use super::text::Content;
use super::{
    Button, Component, ComponentSchema, CustomComponent, HeadingLevel, IconButton, Inner,
    TextContent, hint,
};
use crate::forms::ContentSlot;
use crate::icon_size;
use crate::props::{Prop, Props, non_empty};
use crate::{Alignment, Color, Context, IconSize, Schema, Size};

/// Highlights instructions or feedback alongside the content they concern.
#[derive(Clone, Debug)]
pub struct Callout {
    component: CustomComponent,
    settings: Settings,
    footer_actions: Vec<Prop<Schema>>,
    footer_actions_alignment: Prop<Alignment>,
    control_actions: Vec<Prop<Schema>>,
}

crate::component_builders!(Callout);

impl Callout {
    /// Creates a callout with the given [`heading()`](Self::heading). Empty text omits it.
    #[must_use]
    pub fn new<Kind>(heading: impl Into<TextContent<Kind>>) -> Self {
        Self {
            component: CustomComponent::new("callout", ()),
            settings: Settings {
                heading: heading.into().0,
                description: Content::Plain(String::new().into()),
                heading_level: HeadingLevel::H2.into(),
                status: None,
                color: None,
                icon: String::new().into(),
                icon_color: None,
                icon_size: None,
            },
            footer_actions: Vec::new(),
            footer_actions_alignment: Alignment::Start.into(),
            control_actions: Vec::new(),
        }
    }

    /// Sets plain text, an [`HtmlString`](crate::HtmlString), a closure returning either
    /// from the [`Context`], or a string expression the browser follows.
    #[must_use]
    pub fn heading<Kind>(mut self, heading: impl Into<TextContent<Kind>>) -> Self {
        self.settings.heading = heading.into().0;
        self
    }

    /// Sets the semantic heading level without changing its appearance. Defaults to [`HeadingLevel::H2`].
    #[must_use]
    pub fn heading_level(mut self, level: impl Into<Prop<HeadingLevel>>) -> Self {
        self.settings.heading_level = level.into();
        self
    }

    /// Sets the text below the heading, as [`Self::heading`] takes it.
    #[must_use]
    pub fn description<Kind>(mut self, description: impl Into<TextContent<Kind>>) -> Self {
        self.settings.description = description.into().0;
        self
    }

    /// Sets the status that supplies the default color and icon. Empty text clears it.
    #[must_use]
    pub fn status(mut self, status: impl Into<Prop<String>>) -> Self {
        self.settings.status = Some(status.into());
        self
    }

    /// Sets the danger status.
    #[must_use]
    pub fn danger(self) -> Self {
        self.status("danger")
    }

    /// Sets the info status.
    #[must_use]
    pub fn info(self) -> Self {
        self.status("info")
    }

    /// Sets the success status.
    #[must_use]
    pub fn success(self) -> Self {
        self.status("success")
    }

    /// Sets the warning status.
    #[must_use]
    pub fn warning(self) -> Self {
        self.status("warning")
    }

    /// Overrides the status's background color.
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.settings.color = Some(color.into().optional());
        self
    }

    /// Removes the background tint without changing the status or icon.
    #[must_use]
    pub fn without_color(mut self) -> Self {
        self.settings.color = Some(Prop::fixed(None));
        self
    }

    /// Overrides the status icon with an icon name, such as a [`Heroicon`](crate::Heroicon).
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.settings.icon = icon.into();
        self
    }

    /// Overrides the icon color, which defaults to the status or the callout color.
    #[must_use]
    pub fn icon_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.settings.icon_color = Some(color.into());
        self
    }

    /// Sets the icon size to [`IconSize::Small`], [`IconSize::Medium`] or the default [`IconSize::Large`].
    #[must_use]
    pub fn icon_size(mut self, size: impl Into<Prop<IconSize>>) -> Self {
        self.settings.icon_size = Some(size.into());
        self
    }

    /// Adds actions to the footer, like [`Self::footer_actions`].
    #[must_use]
    pub fn actions<Kind>(self, actions: impl Into<ComponentSchema<Kind>>) -> Self {
        self.footer_actions(actions)
    }

    /// Appends actions to the default footer.
    #[must_use]
    pub fn footer_actions<Kind>(mut self, actions: impl Into<ComponentSchema<Kind>>) -> Self {
        self.footer_actions.push(actions.into().0);
        self
    }

    /// Aligns the default footer actions. Defaults to [`Alignment::Start`].
    #[must_use]
    pub fn footer_actions_alignment(mut self, alignment: impl Into<Prop<Alignment>>) -> Self {
        self.footer_actions_alignment = alignment.into();
        self
    }

    /// Appends actions to the default controls in the top corner.
    #[must_use]
    pub fn control_actions<Kind>(mut self, actions: impl Into<ComponentSchema<Kind>>) -> Self {
        self.control_actions.push(actions.into().0);
        self
    }

    /// Replaces the default footer with other schema content.
    #[must_use]
    pub fn footer<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.footer_actions.clear();
        self.component = self
            .component
            .with_slot("footer", components.into().0, false);
        self
    }

    /// Removes the footer, including its actions.
    #[must_use]
    pub fn without_footer(mut self) -> Self {
        self.footer_actions.clear();
        self.component = self.component.without_slot("footer");
        self
    }

    /// Replaces the default controls with other schema content.
    #[must_use]
    pub fn controls<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.control_actions.clear();
        self.component = self
            .component
            .with_slot("controls", components.into().0, false);
        self
    }

    /// Removes the controls, including their actions.
    #[must_use]
    pub fn without_controls(mut self) -> Self {
        self.control_actions.clear();
        self.component = self.component.without_slot("controls");
        self
    }
}

impl From<Callout> for Component {
    fn from(callout: Callout) -> Self {
        let Callout {
            mut component,
            settings,
            footer_actions,
            footer_actions_alignment,
            control_actions,
        } = callout;
        component.assert_leaf(&["footer", "controls"]);

        let with_triggers = |name: &str, schema: Prop<Schema>| -> Component {
            let slot = CustomComponent::content_slot(name, schema);
            if name == "controls" {
                slot.default_triggers(
                    Button::new().size(Size::Small).into(),
                    IconButton::new().size(Size::Small).into(),
                )
            } else {
                slot.small_action_triggers(name)
            }
            .into()
        };

        // Content slots keep the order they were set in, and action slots follow them.
        let mut names = Vec::new();
        for slot in mem::take(&mut component.slots) {
            if let Inner::Node(node) = &*slot.0
                && let Some(name) = node.get_key()
            {
                names.push(name.to_owned());
                component
                    .slots
                    .push(with_triggers(name, node.schema.clone()));
            }
        }
        for (name, actions, alignment) in [
            ("footer", footer_actions, footer_actions_alignment),
            ("controls", control_actions, Alignment::Start.into()),
        ] {
            if actions.is_empty() || names.iter().any(|existing| existing == name) {
                continue;
            }
            component.slots.push(with_triggers(
                name,
                aligned_actions(hint::action_schema(&actions), alignment),
            ));
        }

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

fn aligned_actions(actions: Prop<Schema>, alignment: Prop<Alignment>) -> Prop<Schema> {
    let align = |schema: Schema, alignment| match alignment {
        Alignment::End | Alignment::Right => Schema::end(schema),
        Alignment::Center => Schema::center(schema),
        Alignment::Between | Alignment::Justify => Schema::between(schema),
        _ => Schema::start(schema),
    };
    if let (Some(schema), Some(alignment)) = (actions.value(), alignment.value()) {
        return Prop::fixed(align(schema.clone(), *alignment));
    }
    Prop::from(move |context: Context| {
        let actions = actions.clone();
        let alignment = alignment.clone();
        async move {
            Ok(align(
                actions.resolve(&context).await?,
                alignment.resolve(&context).await?,
            ))
        }
    })
}

#[derive(Clone, Debug)]
struct Settings {
    heading: Content,
    description: Content,
    heading_level: Prop<HeadingLevel>,
    status: Option<Prop<String>>,
    color: Option<Prop<Option<Color>>>,
    icon: Prop<String>,
    icon_color: Option<Prop<Color>>,
    icon_size: Option<Prop<IconSize>>,
}

impl Settings {
    fn fixed(&self) -> Option<Value> {
        let mut props = json!({
            "heading": Some(self.heading.fixed()?).filter(|text| text != ""),
            "description": Some(self.description.fixed()?).filter(|text| text != ""),
        });
        if *self.heading_level.value()? != HeadingLevel::H2 {
            props["headingLevel"] = json!(self.heading_level.value()?);
        }
        if let Some(status) = &self.status {
            props["status"] = json!(non_empty(status.value()?.clone()));
        }
        if let Some(color) = &self.color {
            props["color"] = json!(color.value()?);
        }
        if !self.icon.value()?.is_empty() {
            props["icon"] = json!(self.icon.value()?);
        }
        if let Some(color) = &self.icon_color {
            props["iconColor"] = json!(color.value()?);
        }
        if let Some(size) = &self.icon_size {
            props["iconSize"] = json!(size.value()?);
            icon_size::check_standard(&props["iconSize"], "callout").ok()?;
        }
        Some(props)
    }

    async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let mut props = Props::new();
        for (name, content) in [
            ("heading", &self.heading),
            ("description", &self.description),
        ] {
            props = match content {
                Content::Plain(text) => props.prop_map(name, text, context, non_empty).await?,
                Content::Html(html) => props.prop(name, html, context).await?,
            };
        }
        if self.heading_level.value() != Some(&HeadingLevel::H2) {
            props = props
                .prop("headingLevel", &self.heading_level, context)
                .await?;
        }
        if let Some(status) = &self.status {
            props = props.prop_map("status", status, context, non_empty).await?;
        }
        if let Some(color) = &self.color {
            props = props.prop("color", color, context).await?;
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
            let resolved = icon_size::resolve_standard(size, context, "callout").await?;
            props = props.resolved("iconSize", resolved, size, context);
        }
        Ok(props)
    }
}
