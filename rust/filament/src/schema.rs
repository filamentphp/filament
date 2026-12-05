//! Schemas: trees of components that make up a page's content.

use serde::Serialize;
use serde_json::Value;

/// One component of a schema, as the frontend receives it: the `type` that selects its React
/// component, that component's props, and any child components.
///
/// Build components with [`Section`] and [`Text`], or with [`Component::new`] for a custom one.
#[derive(Clone, Debug, Serialize)]
pub struct Component {
    #[serde(rename = "type")]
    kind: String,
    props: Value,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    schema: Vec<Component>,
}

impl Component {
    /// Creates a component of the frontend `kind`, such as `section`, with these props.
    ///
    /// # Panics
    ///
    /// Panics when `props` can't be serialized to JSON, such as a map with non-string keys.
    #[must_use]
    pub fn new(kind: impl Into<String>, props: impl Serialize) -> Self {
        Self {
            kind: kind.into(),
            props: serde_json::to_value(props).expect("schema component props serialize to JSON"),
            schema: Vec::new(),
        }
    }

    /// Sets the components inside this one.
    #[must_use]
    pub fn schema(mut self, schema: impl IntoIterator<Item = impl Into<Component>>) -> Self {
        self.schema = schema.into_iter().map(Into::into).collect();
        self
    }
}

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

    /// Sets the text shown under the heading.
    #[must_use]
    pub fn description(mut self, description: impl Into<String>) -> Self {
        self.description = Some(description.into());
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

/// Shows a paragraph of text.
#[derive(Clone, Debug)]
pub struct Text {
    content: String,
}

impl Text {
    /// Creates text with this content.
    #[must_use]
    pub fn make(content: impl Into<String>) -> Self {
        Self {
            content: content.into(),
        }
    }
}

#[derive(Serialize)]
struct TextProps {
    content: String,
}

impl From<Text> for Component {
    fn from(text: Text) -> Self {
        Component::new("text", TextProps { content: text.content })
    }
}
