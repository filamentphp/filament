use serde::{Deserialize, Serialize};

use super::{Component, ComponentSchema, CustomComponent};
use crate::Context;
use crate::forms::non_empty;
use crate::props::{Prop, Props};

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
#[derive(Clone, Debug)]
pub struct Section {
    component: CustomComponent,
    heading: Prop<String>,
    description: Prop<String>,
    heading_level: Prop<HeadingLevel>,
    aside: Prop<bool>,
}

crate::component_builders!(Section);

impl Section {
    /// Creates a section with this heading.
    #[must_use]
    pub fn new(heading: impl Into<String>) -> Self {
        Self {
            component: CustomComponent::new("section", ()),
            heading: Prop::fixed(heading.into()),
            description: Prop::fixed(String::new()),
            heading_level: Prop::fixed(HeadingLevel::H2),
            aside: Prop::fixed(false),
        }
    }

    /// Sets the heading: text, a closure that works it out from the [`Context`] each time the
    /// section renders, such as from another field's value, or an [`Expression`](crate::expression::Expression)
    /// that the browser follows.
    #[must_use]
    pub fn heading(mut self, heading: impl Into<Prop<String>>) -> Self {
        self.heading = heading.into();
        self
    }

    /// Sets the text shown under the heading, as [`Section::heading`] takes it. An empty
    /// description is left out.
    #[must_use]
    pub fn description(mut self, description: impl Into<Prop<String>>) -> Self {
        self.description = description.into();
        self
    }

    /// Sets the semantic heading level, defaulting to [`HeadingLevel::H2`]: a level,
    /// a closure or an expression. This does not change the heading's appearance.
    #[must_use]
    pub fn heading_level(mut self, level: impl Into<Prop<HeadingLevel>>) -> Self {
        self.heading_level = level.into();
        self
    }

    /// Places the header beside the content when the section is at least 64rem
    /// wide, and above it otherwise: a flag, a closure or an expression. Defaults to false.
    #[must_use]
    pub fn aside(mut self, aside: impl Into<Prop<bool>>) -> Self {
        self.aside = aside.into();
        self
    }

    /// Sets schema content below the heading and description, inside the header.
    #[must_use]
    pub fn header<Kind>(mut self, components: impl Into<ComponentSchema<Kind>>) -> Self {
        self.component = self.component.slot("header", components);
        self
    }

    /// Sets schema content below the section body.
    #[must_use]
    pub fn footer<Kind>(mut self, components: impl Into<ComponentSchema<Kind>>) -> Self {
        self.component = self.component.slot("footer", components);
        self
    }
}

impl From<Section> for Component {
    fn from(section: Section) -> Self {
        let Section {
            component,
            heading,
            description,
            heading_level,
            aside,
        } = section;

        let component =
            if let (Some(heading), Some(description), Some(heading_level), Some(aside)) = (
                heading.value(),
                description.value(),
                heading_level.value(),
                aside.value(),
            ) {
                component.props(SectionProps {
                    heading: heading.clone(),
                    description: non_empty(description.clone()),
                    heading_level: (*heading_level != HeadingLevel::H2).then_some(*heading_level),
                    aside: aside.then_some(true),
                })
            } else {
                component.props(move |context: Context| {
                    let (heading, description, heading_level, aside) = (
                        heading.clone(),
                        description.clone(),
                        heading_level.clone(),
                        aside.clone(),
                    );

                    async move {
                        let mut props = Props::new()
                            .prop("heading", &heading, &context)
                            .await?
                            .prop_map("description", &description, &context, non_empty)
                            .await?;

                        if heading_level.value() != Some(&HeadingLevel::H2) {
                            props = props.prop("headingLevel", &heading_level, &context).await?;
                        }

                        if aside.value() != Some(&false) {
                            props = props.prop("aside", &aside, &context).await?;
                        }

                        Ok::<_, laravel::Error>(props)
                    }
                })
            };

        component.into()
    }
}

#[derive(Serialize)]
struct SectionProps {
    heading: String,
    description: Option<String>,
    #[serde(rename = "headingLevel", skip_serializing_if = "Option::is_none")]
    heading_level: Option<HeadingLevel>,
    #[serde(skip_serializing_if = "Option::is_none")]
    aside: Option<bool>,
}
