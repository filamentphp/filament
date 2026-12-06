//! Schemas: trees of components that make up a page's content.

use std::collections::BTreeMap;
use std::fmt;
use std::future::Future;
use std::pin::Pin;
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value};

use crate::Context;
use crate::forms::{CallbackFuture, Field, Form, FormState, join};

mod section;
mod text;

pub use section::Section;
pub use text::Text;

/// One component of a schema: a layout component such as [`Section`], content such as [`Text`],
/// a [`Form`], or a field inside one.
///
/// Build custom components with [`Component::new`], or with [`Component::render_using`] when
/// their props depend on the request or the form's values. Give them methods that their React
/// component calls on the server with [`Component::method`].
#[derive(Clone, Debug)]
pub struct Component(pub(crate) Inner);

#[derive(Clone, Debug)]
pub(crate) enum Inner {
    Node {
        kind: String,
        key: Option<String>,
        /// The key after the keys of the components around it, such as `settings.preview`,
        /// which [`assign`] sets once the page has its schema.
        absolute_key: Option<String>,
        /// The state path the components inside it nest their state under.
        state_path: Option<String>,
        props: Props,
        schema: Vec<Component>,
        methods: BTreeMap<String, Method>,
    },
    Form(Form),
    Field(Field),
}

type RenderFn = Arc<dyn Fn(Context) -> CallbackFuture<Value> + Send + Sync>;

pub(crate) type MethodFn = Arc<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<Value> + Send + Sync>;

/// A method of a component, which takes its JSON arguments and returns its JSON result.
#[derive(Clone)]
pub(crate) struct Method(pub(crate) MethodFn);

impl Method {
    /// A method whose arguments decode into `A`, failing with a `422` when they don't fit it.
    pub(crate) fn new<A, R, F, Fut>(method: F) -> Self
    where
        A: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, A) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        Self(Arc::new(move |context, arguments| {
            let arguments = match serde_json::from_value::<A>(Value::Object(arguments)) {
                Ok(arguments) => arguments,
                Err(error) => {
                    let invalid = InvalidInput::new().with("arguments", format!("The arguments are invalid: {error}"));
                    return Box::pin(async move { Err(invalid.into()) });
                }
            };
            let future = method(context, arguments);

            Box::pin(async move {
                let result = future.await?;
                serde_json::to_value(result).map_err(|error| {
                    laravel::Error::msg(format!("The method's result doesn't serialize to JSON: {error}"))
                })
            })
        }))
    }

    pub(crate) fn call(&self, context: Context, arguments: Map<String, Value>) -> CallbackFuture<Value> {
        (self.0)(context, arguments)
    }
}

impl fmt::Debug for Method {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Method").finish_non_exhaustive()
    }
}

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
    #[serde(skip_serializing_if = "Option::is_none")]
    key: Option<String>,
    /// Whether the component is hidden, so the frontend keeps its place for when it shows.
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    hidden: bool,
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
            key: None,
            absolute_key: None,
            state_path: None,
            props: Props::Static(serde_json::to_value(props).expect("schema component props serialize to JSON")),
            schema: Vec::new(),
            methods: BTreeMap::new(),
        })
    }

    /// Creates a component of the frontend `kind` whose props `render` returns each time the page
    /// renders, from its [`Context`]: the request and the values of the form around it, which are
    /// empty outside a form:
    ///
    /// ```no_run
    /// # use filament::Context;
    /// # use filament::schema::Component;
    /// # use serde_json::json;
    /// Component::render_using("greeting", |context: Context| async move {
    ///     Ok(json!({ "path": context.request().path() }))
    /// });
    /// ```
    #[must_use]
    pub fn render_using<F, Fut, P>(kind: impl Into<String>, render: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<P>> + Send + 'static,
        P: Serialize,
    {
        let render: RenderFn = Arc::new(move |context| {
            let future = render(context);
            Box::pin(async move {
                let props = future.await?;
                serde_json::to_value(props).map_err(|error| {
                    laravel::Error::msg(format!("The component's props don't serialize to JSON: {error}"))
                })
            })
        });

        Self(Inner::Node {
            kind: kind.into(),
            key: None,
            absolute_key: None,
            state_path: None,
            props: Props::Render(render),
            schema: Vec::new(),
            methods: BTreeMap::new(),
        })
    }

    /// Sets the key that addresses the component on its page, for its methods and for partial
    /// renders. Keys nest: a component's full key is the keys of the keyed components around it,
    /// such as a form or a section with a key, each followed by a `.`, and then its own, such as
    /// `settings.preview`. Components without a key, such as most sections, add nothing to the
    /// keys inside them. The frontend receives the full key as the node's `key`. It has no
    /// effect on forms and fields, which have their own `key()`.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        if let Inner::Node {
            key: current,
            absolute_key,
            ..
        } = &mut self.0
        {
            let key = key.into();
            *absolute_key = Some(key.clone());
            *current = Some(key);
        }
        self
    }

    /// Nests the state of the fields inside the component under `path`, so a `city` field inside
    /// a component with `state_path("address")` has the state path `address.city`. State paths
    /// nest like keys, but only inside a form, whose state they shape. It has no effect on forms
    /// and fields, whose state path is their name.
    #[must_use]
    pub fn state_path(mut self, path: impl Into<String>) -> Self {
        if let Inner::Node { state_path, .. } = &mut self.0 {
            *state_path = Some(path.into());
        }
        self
    }

    /// Adds a method that the component's React component calls on the server after the page
    /// renders, such as to load data as the user types. It needs [`Component::key`]. The method
    /// receives a [`Context`], with the request and the values of the form around the component
    /// (empty outside a form), and the JSON arguments the browser sent, decoded into `A`, such
    /// as a struct with a field for each one; arguments that don't fit `A` fail with a `422`. A
    /// method without arguments takes `serde::de::IgnoredAny`. The browser receives the result
    /// as JSON. Methods only read: they may run alongside the form's other requests, so changes
    /// to [`Context::state`] are dropped, the user's pending changes stay pending, and nothing
    /// renders again.
    ///
    /// The state and the arguments come from the browser unvalidated, so authorize with
    /// [`Context::request`] before querying with them:
    ///
    /// ```no_run
    /// # use filament::Context;
    /// # use filament::schema::Component;
    /// # use serde_json::json;
    /// #[derive(serde::Deserialize)]
    /// struct Preview {
    ///     text: String,
    /// }
    ///
    /// Component::new("markdown-preview", json!({}))
    ///     .key("preview")
    ///     .method("render", |_: Context, preview: Preview| async move {
    ///         Ok(json!({ "html": preview.text.to_uppercase() }))
    ///     });
    /// ```
    ///
    /// It has no effect on forms and fields.
    #[must_use]
    pub fn method<A, R, F, Fut>(mut self, name: impl Into<String>, method: F) -> Self
    where
        A: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, A) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        if let Inner::Node { methods, .. } = &mut self.0 {
            methods.insert(name.into(), Method::new(method));
        }
        self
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
                Inner::Node {
                    kind,
                    absolute_key,
                    props,
                    schema,
                    ..
                } => Ok(Node {
                    kind: kind.clone(),
                    key: absolute_key.clone(),
                    hidden: false,
                    props: match props {
                        Props::Static(props) => props.clone(),
                        Props::Render(render) => {
                            render(
                                scope
                                    .context
                                    .with_state(scope.state.map_or_else(Map::new, FormState::snapshot)),
                            )
                            .await?
                        }
                    },
                    schema: render_all(schema, scope).await?,
                }),
                Inner::Form(form) => {
                    let state = form.initial_state(scope.context).await?;
                    let inner = Scope {
                        context: scope.context,
                        url: scope.url,
                        state: Some(&state),
                    };

                    Ok(Node {
                        kind: "form".to_owned(),
                        key: Some(form.absolute_key.clone()),
                        hidden: false,
                        props: form.props(&state),
                        schema: render_all(&form.schema, &inner).await?,
                    })
                }
                Inner::Field(field) => {
                    let empty = FormState::default();
                    let (kind, props) = field.props(scope.context, scope.state.unwrap_or(&empty)).await?;

                    Ok(Node {
                        kind: kind.to_owned(),
                        key: Some(field.absolute_key().to_owned()),
                        hidden: props.is_none(),
                        props: props.unwrap_or_else(|| Value::Object(Map::new())),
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

/// Renders the components among `components` and those inside them whose full keys are in
/// `keys`, by full key.
pub(crate) async fn render_keys(
    components: &[Component],
    keys: &[String],
    scope: &Scope<'_>,
) -> laravel::Result<Map<String, Value>> {
    fn find<'a>(components: &'a [Component], keys: &[String], found: &mut Vec<(&'a str, &'a Component)>) {
        for component in components {
            let key = match &component.0 {
                Inner::Field(field) => Some(field.absolute_key()),
                Inner::Node { absolute_key, .. } => absolute_key.as_deref(),
                Inner::Form(form) => Some(form.absolute_key.as_str()),
            };

            match key {
                Some(key) if keys.iter().any(|wanted| wanted == key) => found.push((key, component)),
                _ => match &component.0 {
                    Inner::Node { schema, .. } => find(schema, keys, found),
                    Inner::Form(form) => find(&form.schema, keys, found),
                    Inner::Field(_) => {}
                },
            }
        }
    }

    let mut found = Vec::new();
    find(components, keys, &mut found);
    let mut nodes = Map::new();

    for (key, component) in found {
        let node = component.render(scope).await?;
        let node = serde_json::to_value(node)
            .map_err(|error| laravel::Error::msg(format!("A component doesn't serialize to JSON: {error}")))?;
        nodes.insert(key.to_owned(), node);
    }

    Ok(nodes)
}

/// Gives each component among `components`, and those inside them, its full key and each field
/// its state path: `keys` and `state` are those of the component around them, empty at the top
/// of a page. A form's fields' state paths start again from the form, which holds their state.
pub(crate) fn assign(components: &mut [Component], keys: &str, state: &str) {
    for component in components {
        match &mut component.0 {
            Inner::Node {
                key,
                absolute_key,
                state_path,
                schema,
                ..
            } => {
                *absolute_key = key.as_deref().filter(|key| !key.is_empty()).map(|key| join(keys, key));
                let inner_state = state_path
                    .as_deref()
                    .map_or_else(|| state.to_owned(), |path| join(state, path));
                assign(schema, absolute_key.as_deref().unwrap_or(keys), &inner_state);
            }
            Inner::Form(form) => {
                form.absolute_key = join(keys, &form.key);
                assign(&mut form.schema, &form.absolute_key, "");
            }
            Inner::Field(field) => field.assign(keys, state),
        }
    }
}
