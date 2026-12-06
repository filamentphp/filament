use serde::Serialize;

use super::Component;
use crate::forms::non_empty;

/// Groups components under a heading.
#[derive(Clone, Debug)]
pub struct Section {
    key: Option<String>,
    state_path: Option<String>,
    heading: String,
    description: Option<String>,
    schema: Vec<Component>,
}

impl Section {
    /// Creates a section with this heading.
    #[must_use]
    pub fn make(heading: impl Into<String>) -> Self {
        Self {
            key: None,
            state_path: None,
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

    /// Sets the key that addresses the section and nests the keys of the components inside it,
    /// as [`Component::key`] does. A section only needs one to be rendered again on its own.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.key = Some(key.into());
        self
    }

    /// Nests the state of the fields inside the section under `path`, as
    /// [`Component::state_path`] does.
    #[must_use]
    pub fn state_path(mut self, path: impl Into<String>) -> Self {
        self.state_path = Some(path.into());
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
        let mut component = Component::new(
            "section",
            SectionProps {
                heading: section.heading,
                description: section.description,
            },
        )
        .schema(section.schema);

        if let Some(key) = section.key {
            component = component.key(key);
        }

        if let Some(path) = section.state_path {
            component = component.state_path(path);
        }

        component
    }
}
