//! Schemas: trees of components that make up a page's content.

use std::fmt;
use std::future::Future;
use std::pin::Pin;
use std::sync::Arc;

use serde::Serialize;
use serde_json::Value;

use crate::Context;
use crate::forms::{CallbackFuture, Field, Form, FormState};

mod section;
mod text;

pub use section::Section;
pub use text::Text;

/// One component of a schema: a layout component such as [`Section`], content such as [`Text`],
/// a [`Form`], or a field inside one.
///
/// Build custom components with [`Component::new`], or with [`Component::render_using`] when
/// their props depend on the request or the form's values.
#[derive(Clone, Debug)]
pub struct Component(pub(crate) Inner);

#[derive(Clone, Debug)]
pub(crate) enum Inner {
    Node {
        kind: String,
        props: Props,
        schema: Vec<Component>,
    },
    Form(Form),
    Field(Field),
}

type RenderFn = Arc<dyn Fn(Context, FormState) -> CallbackFuture<Value> + Send + Sync>;

/// A custom component's props: fixed, or rendered for each request.
#[derive(Clone)]
pub(crate) enum Props {
    Static(Value),
    Render(RenderFn),
}

impl fmt::Debug for Props {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Props::Static(props) => formatter.debug_tuple("Static").field(props).finish(),
            Props::Render(_) => formatter.debug_struct("Render").finish_non_exhaustive(),
        }
    }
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

/// What components render with: the request, the page's URL for forms' routes, and the values
/// of the form around them.
pub(crate) struct Scope<'a> {
    pub(crate) context: &'a Context,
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
            props: Props::Static(serde_json::to_value(props).expect("schema component props serialize to JSON")),
            schema: Vec::new(),
        })
    }

    /// Creates a component of the frontend `kind` whose props `render` returns each time the page
    /// renders, from the request and the values of the form around it, or empty values outside a
    /// form:
    ///
    /// ```no_run
    /// # use filament::Context;
    /// # use filament::forms::FormState;
    /// # use filament::schema::Component;
    /// # use serde_json::json;
    /// Component::render_using("greeting", |context: Context, _: FormState| async move {
    ///     Ok(json!({ "path": context.request().path() }))
    /// });
    /// ```
    #[must_use]
    pub fn render_using<F, Fut, P>(kind: impl Into<String>, render: F) -> Self
    where
        F: Fn(Context, FormState) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<P>> + Send + 'static,
        P: Serialize,
    {
        let render: RenderFn = Arc::new(move |context, state| {
            let future = render(context, state);
            Box::pin(async move {
                let props = future.await?;
                serde_json::to_value(props).map_err(|error| {
                    laravel::Error::msg(format!("The component's props don't serialize to JSON: {error}"))
                })
            })
        });

        Self(Inner::Node {
            kind: kind.into(),
            props: Props::Render(render),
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
                    props: match props {
                        Props::Static(props) => props.clone(),
                        Props::Render(render) => {
                            render(scope.context.clone(), scope.state.cloned().unwrap_or_default()).await?
                        }
                    },
                    schema: render_all(schema, scope).await?,
                }),
                Inner::Form(form) => {
                    let action = format!("{}/forms/{}", scope.url, form.key);
                    let state = form.initial_state(scope.context).await?;
                    let inner = Scope {
                        context: scope.context,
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
                    let (kind, props) = field.props(scope.context, scope.state.unwrap_or(&empty)).await?;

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
