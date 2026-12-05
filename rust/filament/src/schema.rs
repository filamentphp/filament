//! Schemas: trees of components that make up a page's content.

use std::future::Future;
use std::pin::Pin;

use serde::Serialize;
use serde_json::Value;

use crate::forms::{Field, Form, FormState};

/// One component of a schema: a layout component such as [`Section`], content such as [`Text`],
/// a [`Form`], or a field inside one.
///
/// Build custom components with [`Component::new`].
#[derive(Clone)]
pub struct Component(pub(crate) Inner);

#[derive(Clone)]
pub(crate) enum Inner {
    Node {
        kind: String,
        props: Value,
        schema: Vec<Component>,
    },
    Form(Form),
    Field(Field),
}

/// A component as the frontend receives it: the `type` that selects its React component, that
/// component's props, and any child components.
#[derive(Serialize)]
pub(crate) struct Node {
    #[serde(rename = "type")]
    kind: String,
    props: Value,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    schema: Vec<Node>,
}

/// What components render with: the page's URL, for forms' routes, and the values of the form
/// around them.
pub(crate) struct Scope<'a> {
    pub(crate) url: &'a str,
    pub(crate) state: Option<&'a FormState>,
}

type RenderFuture<'a> = Pin<Box<dyn Future<Output = laravel::Result<Node>> + Send + 'a>>;

impl Component {
    /// Creates a component of the frontend `kind`, such as `section`, with these props.
    ///
    /// # Panics
    ///
    /// Panics when `props` can't be serialized to JSON, such as a map with non-string keys.
    #[must_use]
    pub fn new(kind: impl Into<String>, props: impl Serialize) -> Self {
        Self(Inner::Node {
            kind: kind.into(),
            props: serde_json::to_value(props).expect("schema component props serialize to JSON"),
            schema: Vec::new(),
        })
    }

    /// Sets the components inside this one. It has no effect on forms and fields.
    #[must_use]
    pub fn schema(mut self, components: impl IntoIterator<Item = impl Into<Component>>) -> Self {
        if let Inner::Node { schema, .. } = &mut self.0 {
            *schema = components.into_iter().map(Into::into).collect();
        }
        self
    }

    /// The forms in this component and the components inside it.
    pub(crate) fn forms(&self) -> Vec<&Form> {
        match &self.0 {
            Inner::Form(form) => vec![form],
            Inner::Node { schema, .. } => schema.iter().flat_map(Component::forms).collect(),
            Inner::Field(_) => Vec::new(),
        }
    }

    pub(crate) fn render<'a>(&'a self, scope: &'a Scope<'a>) -> RenderFuture<'a> {
        Box::pin(async move {
            match &self.0 {
                Inner::Node { kind, props, schema } => Ok(Node {
                    kind: kind.clone(),
                    props: props.clone(),
                    schema: render_all(schema, scope).await?,
                }),
                Inner::Form(form) => {
                    let action = format!("{}/forms/{}", scope.url, form.key);
                    let state = form.initial_state().await?;
                    let inner = Scope {
                        url: scope.url,
                        state: Some(&state),
                    };

                    Ok(Node {
                        kind: "form".to_owned(),
                        props: form.props(&action, &state),
                        schema: render_all(&form.schema, &inner).await?,
                    })
                }
                Inner::Field(field) => {
                    let empty = FormState::default();
                    let (kind, props) = field.props(scope.state.unwrap_or(&empty)).await?;

                    Ok(Node {
                        kind: kind.to_owned(),
                        props,
                        schema: Vec::new(),
                    })
                }
            }
        })
    }
}

pub(crate) async fn render_all(components: &[Component], scope: &Scope<'_>) -> laravel::Result<Vec<Node>> {
    let mut nodes = Vec::with_capacity(components.len());

    for component in components {
        nodes.push(component.render(scope).await?);
    }

    Ok(nodes)
}

/// Groups components under a heading.
#[derive(Clone)]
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
#[derive(Clone)]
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
