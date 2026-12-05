use serde::Serialize;

use super::Component;
use crate::forms::non_empty;

/// Groups components under a heading.
#[derive(Clone, Debug)]
pub struct Section {
    heading: String,
    description: Option<String>,
    schema: Vec<Component>,
}

impl Section {
    /// Creates a section with this heading.
    #[must_use]
    pub fn make(heading: impl Into<String>) -> Self {
        Self {
            heading: heading.into(),
            description: None,
            schema: Vec::new(),
        }
    }

    /// Sets the text shown under the heading. An empty description is left out.
    #[must_use]
    pub fn description(mut self, description: impl Into<String>) -> Self {
        self.description = non_empty(description.into());
        self
    }

    /// Sets the components inside the section. Components of different types need `.into()`.
    #[must_use]
    pub fn schema(mut self, schema: impl IntoIterator<Item = impl Into<Component>>) -> Self {
        self.schema = schema.into_iter().map(Into::into).collect();
        self
    }
}

#[derive(Serialize)]
struct SectionProps {
    heading: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    description: Option<String>,
}

impl From<Section> for Component {
    fn from(section: Section) -> Self {
        Component::new(
            "section",
            SectionProps {
                heading: section.heading,
                description: section.description,
            },
        )
        .schema(section.schema)
    }
}
