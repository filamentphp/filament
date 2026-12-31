use serde::Serialize;

use super::Table;
use crate::Context;
use crate::actions::ActionGroupItem;
use crate::forms::ContentSlot;
use crate::props::{Prop, Props};
use crate::schemas::{Component, HeadingLevel, TextContent, TextSetting};

/// Where actions appear relative to the table heading.
#[derive(Clone, Copy, Debug, Default, Eq, PartialEq, Serialize)]
#[serde(rename_all = "lowercase")]
pub enum HeaderActionsPosition {
    /// Beside the heading when there is enough room, otherwise below it.
    #[default]
    Adaptive,
    /// Always below the heading.
    Bottom,
}

impl From<HeaderActionsPosition> for Prop<HeaderActionsPosition> {
    fn from(position: HeaderActionsPosition) -> Self {
        Self::fixed(position)
    }
}

#[derive(Default)]
pub(super) struct Header {
    pub(super) heading: Option<TextSetting>,
    description: Option<TextSetting>,
    level: Option<Prop<HeadingLevel>>,
    position: Option<Prop<HeaderActionsPosition>>,
    pub(super) actions: Vec<Component>,
    pub(super) toolbar: Vec<Component>,
}

impl Header {
    pub(super) async fn props(
        &self,
        context: &Context,
        mut props: Props,
    ) -> laravel::Result<Props> {
        for (name, setting) in [
            ("heading", &self.heading),
            ("description", &self.description),
        ] {
            match setting {
                Some(TextSetting::Plain(text)) => {
                    props = props.prop(name, text, context).await?;
                    if props.values[name] == "" {
                        props.values.remove(name);
                    }
                }
                Some(TextSetting::Html(html)) => props = props.prop(name, html, context).await?,
                None => {}
            }
        }
        if let Some(level) = &self.level
            && level.value() != Some(&HeadingLevel::H2)
        {
            props = props.prop("headingLevel", level, context).await?;
        }
        if let Some(position) = &self.position
            && position.resolve(context).await? == HeaderActionsPosition::Bottom
        {
            props = props.insert("headerActionsPosition", HeaderActionsPosition::Bottom);
        }
        Ok(props)
    }
}

impl<A> Table<A> {
    /// Replaces everything above the records with schema content or a callback.
    #[must_use]
    pub fn header<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.component = self
            .component
            .with_slot("header", components.into().0, false);
        self
    }

    /// Restores the default header layout.
    #[must_use]
    pub fn without_header(mut self) -> Self {
        self.component = self.component.without_slot("header");
        self
    }

    /// Replaces the pagination area below the records with schema content or a callback.
    #[must_use]
    pub fn footer<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.component = self
            .component
            .with_slot("footer", components.into().0, false);
        self
    }

    /// Restores the default footer layout.
    #[must_use]
    pub fn without_footer(mut self) -> Self {
        self.component = self.component.without_slot("footer");
        self
    }

    /// Sets the table heading to plain text or HTML.
    #[must_use]
    pub fn heading<Kind>(mut self, heading: impl Into<TextContent<Kind>>) -> Self {
        self.header.heading = Some(heading.into().0);
        self
    }

    /// Removes the heading without changing the description or actions.
    #[must_use]
    pub fn without_heading(mut self) -> Self {
        self.header.heading = None;
        self
    }

    /// Sets the supporting text or HTML below the heading.
    #[must_use]
    pub fn description<Kind>(mut self, description: impl Into<TextContent<Kind>>) -> Self {
        self.header.description = Some(description.into().0);
        self
    }

    /// Removes the description.
    #[must_use]
    pub fn without_description(mut self) -> Self {
        self.header.description = None;
        self
    }

    /// Sets the semantic level of the table heading, defaulting to [`HeadingLevel::H2`].
    #[must_use]
    pub fn heading_level(mut self, level: impl Into<Prop<HeadingLevel>>) -> Self {
        self.header.level = Some(level.into());
        self
    }

    /// Replaces the actions and groups beside the heading.
    #[must_use]
    pub fn header_actions(
        self,
        actions: impl IntoIterator<Item = impl Into<ActionGroupItem>>,
    ) -> Self {
        self.without_header_actions().push_header_actions(actions)
    }

    /// Appends actions and groups after the current header actions.
    #[must_use]
    pub fn push_header_actions(
        mut self,
        actions: impl IntoIterator<Item = impl Into<ActionGroupItem>>,
    ) -> Self {
        self.header
            .actions
            .extend(actions.into_iter().map(|item| item.into().into_component()));
        self
    }

    /// Removes the header actions without changing their position.
    #[must_use]
    pub fn without_header_actions(mut self) -> Self {
        self.header.actions.clear();
        self
    }

    /// Positions header actions relative to the heading.
    #[must_use]
    pub fn header_actions_position(
        mut self,
        position: impl Into<Prop<HeaderActionsPosition>>,
    ) -> Self {
        self.header.position = Some(position.into());
        self
    }

    /// Restores the adaptive header actions position.
    #[must_use]
    pub fn without_header_actions_position(mut self) -> Self {
        self.header.position = None;
        self
    }

    /// Replaces the actions and groups alongside the table controls.
    #[must_use]
    pub fn toolbar_actions(
        self,
        actions: impl IntoIterator<Item = impl Into<ActionGroupItem>>,
    ) -> Self {
        self.without_toolbar_actions().push_toolbar_actions(actions)
    }

    /// Appends actions and groups after the current toolbar actions.
    #[must_use]
    pub fn push_toolbar_actions(
        mut self,
        actions: impl IntoIterator<Item = impl Into<ActionGroupItem>>,
    ) -> Self {
        self.header
            .toolbar
            .extend(actions.into_iter().map(|item| item.into().into_component()));
        self
    }

    /// Removes all toolbar actions.
    #[must_use]
    pub fn without_toolbar_actions(mut self) -> Self {
        self.header.toolbar.clear();
        self
    }
}
