use serde::Serialize;

use super::{Component, CustomComponent};
use crate::Context;
use crate::forms::non_empty;
use crate::props::{Prop, Props};

/// Groups components under a heading.
#[derive(Clone, Debug)]
pub struct Section {
    component: CustomComponent,
    heading: Prop<String>,
    description: Prop<String>,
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
}

impl From<Section> for Component {
    fn from(section: Section) -> Self {
        let Section {
            component,
            heading,
            description,
        } = section;

        let component = if let (Some(heading), Some(description)) = (heading.value(), description.value()) {
            component.props(SectionProps {
                heading: heading.clone(),
                description: non_empty(description.clone()),
            })
        } else {
            component.props(move |context: Context| {
                let (heading, description) = (heading.clone(), description.clone());

                async move {
                    Props::new()
                        .prop("heading", &heading, &context)
                        .await?
                        .prop_map("description", &description, &context, non_empty)
                        .await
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
}
