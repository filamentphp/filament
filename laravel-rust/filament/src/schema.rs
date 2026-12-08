//! Schemas: trees of components that make up a page's content.

mod section;
mod text;

use std::collections::BTreeMap;
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value};

use crate::forms::{AfterStateUpdated, CallbackFuture, Field, Form, IntoProps, Prop, Props};
use crate::{Binding, Context};

pub use section::Section;
pub use text::Text;

/// Adds the builders that every component shares, which
/// [`CustomComponent`](crate::schema::CustomComponent) has, to `$type`: `key()`, `state_path()`,
/// `schema()`, `schema_using()`, `after_state_updated()`, `hidden()`, `visible()` and
/// `disabled()`. `$type` keeps them in a `component` field holding a `CustomComponent`, and sets
/// its props with [`CustomComponent::props`](crate::schema::CustomComponent::props) or
/// [`CustomComponent::props_using`](crate::schema::CustomComponent::props_using) when it
/// converts into a [`Component`](crate::schema::Component). They're inherent methods, so apps
/// call them without importing a trait. Filament's [`Section`](crate::schema::Section) and
/// [`Text`](crate::schema::Text) use it, and so do custom components:
///
/// ```no_run
/// # use filament_laravel::Context;
/// # use filament_laravel::forms::{Prop, Props};
/// # use filament_laravel::schema::{Component, CustomComponent};
/// #[derive(Clone, Debug)]
/// pub struct Callout {
///     component: CustomComponent,
///     tone: Prop<String>,
/// }
///
/// filament_laravel::component_builders!(Callout);
///
/// impl Callout {
///     pub fn new() -> Self {
///         Self { component: CustomComponent::new("callout", ()), tone: Prop::fixed("info".to_owned()) }
///     }
///
///     /// Sets the tone: text, a closure, or an [`Expr`](filament_laravel::expr::Expr) that the browser
///     /// follows.
///     pub fn tone(mut self, tone: impl Into<Prop<String>>) -> Self {
///         self.tone = tone.into();
///         self
///     }
/// }
///
/// impl From<Callout> for Component {
///     fn from(callout: Callout) -> Self {
///         let tone = callout.tone;
///
///         callout
///             .component
///             .props_using(move |context: Context| {
///                 let tone = tone.clone();
///                 async move { Props::new().prop("tone", &tone, &context).await }
///             })
///             .into()
///     }
/// }
/// ```
#[macro_export]
macro_rules! component_builders {
    ($type:ty) => {
        impl $type {
            /// Replaces the inherited model and record for this scope.
            #[must_use]
            pub fn binding(mut self, binding: $crate::Binding) -> Self {
                self.component = self.component.binding(binding);
                self
            }

            /// Sets the key that addresses the component on its page and nests the keys of the
            /// components inside it, as [`CustomComponent::key`]($crate::schema::CustomComponent::key)
            /// does.
            #[must_use]
            pub fn key(mut self, key: impl Into<String>) -> Self {
                self.component = self.component.key(key);
                self
            }

            /// Nests the state of the fields inside the component under `path`, as
            /// [`CustomComponent::state_path`]($crate::schema::CustomComponent::state_path) does.
            #[must_use]
            pub fn state_path(mut self, path: impl Into<String>) -> Self {
                self.component = self.component.state_path(path);
                self
            }

            /// Sets the components inside this one. Components of different types need `.into()`.
            #[must_use]
            pub fn schema(
                mut self,
                components: impl IntoIterator<Item = impl Into<$crate::schema::Component>>,
            ) -> Self {
                self.component = self.component.schema(components);
                self
            }

            /// Works out the components inside this one from the [`Context`]($crate::Context)
            /// each time the form renders, submits or runs a method, as
            /// [`CustomComponent::schema_using`]($crate::schema::CustomComponent::schema_using)
            /// does. The values it reads come from the browser, so decide what the user may
            /// change from [`Context::request`]($crate::Context::request), never from the form's
            /// state alone.
            #[must_use]
            pub fn schema_using<F, Fut, C>(mut self, schema: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<Vec<C>>> + Send + 'static,
                C: Into<$crate::schema::Component>,
            {
                self.component = self.component.schema_using(schema);
                self
            }

            /// Runs `hook` after a field inside the component changes, as
            /// [`CustomComponent::after_state_updated`]($crate::schema::CustomComponent::after_state_updated)
            /// does.
            #[must_use]
            pub fn after_state_updated<F, Fut>(mut self, hook: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<()>> + Send + 'static,
            {
                self.component = self.component.after_state_updated(hook);
                self
            }

            /// Sets whether the component and everything inside it are hidden: a `bool`, a
            /// closure, or an [`Expr`]($crate::expr::Expr) that the browser follows as the user
            /// changes the form, such as `!state("has_company").is_true()`, as
            /// [`CustomComponent::hidden`]($crate::schema::CustomComponent::hidden) describes.
            #[must_use]
            pub fn hidden(mut self, hidden: impl Into<$crate::forms::Prop<bool>>) -> Self {
                self.component = self.component.hidden(hidden);
                self
            }

            /// Sets whether the component shows, the opposite of `hidden()`.
            #[must_use]
            pub fn visible(mut self, visible: impl Into<$crate::forms::Prop<bool>>) -> Self {
                self.component = self.component.visible(visible);
                self
            }

            /// Sets whether every field inside the component is disabled, as
            /// [`CustomComponent::disabled`]($crate::schema::CustomComponent::disabled) takes it.
            #[must_use]
            pub fn disabled(mut self, disabled: impl Into<$crate::forms::Prop<bool>>) -> Self {
                self.component = self.component.disabled(disabled);
                self
            }
        }
    };
}

/// One component of a schema: a layout component such as [`Section`], content such as [`Text`],
/// a [`CustomComponent`], a [`Form`], or a field inside one. Each converts into it with `From`,
/// so a schema of components of different types takes `.into()`.
#[derive(Clone, Debug)]
pub struct Component(pub(crate) Arc<Inner>);

#[derive(Clone, Debug)]
pub(crate) enum Inner {
    Node(CustomComponent),
    Form(Form),
    Field(Arc<dyn Field>),
}

/// A component of the frontend's own type, rendered by the React component registered under it,
/// which [`Section`] and [`Text`] are built on too.
///
/// Build one with [`CustomComponent::new`], or with [`CustomComponent::render_using`] when its
/// props depend on the request or the form's state. Give it methods that its React component
/// calls on the server with [`CustomComponent::method`].
#[derive(Clone, Debug)]
pub struct CustomComponent {
    pub(crate) binding: Option<Binding>,
    pub(crate) kind: String,
    pub(crate) key: Option<String>,
    /// The state path the components inside it nest their state under.
    pub(crate) state_path: Option<String>,
    pub(crate) props: NodeProps,
    pub(crate) schema: Arc<Vec<Component>>,
    /// Works out the components inside it from the form's state, instead of `schema`.
    pub(crate) schema_using: Option<SchemaUsing>,
    pub(crate) methods: BTreeMap<String, Method>,
    pub(crate) after_state_updated: Option<AfterStateUpdated>,
    /// Whether it's hidden, with everything inside it.
    pub(crate) hidden: Prop<bool>,
    /// Whether it's disabled, with every field inside it.
    pub(crate) disabled: Prop<bool>,
}

impl CustomComponent {
    /// Creates a component of the frontend `kind`, such as `rating-summary`, with these props:
    /// a value that serializes to a JSON object, such as a struct, or `()` for none.
    ///
    /// # Panics
    ///
    /// Panics when `props` doesn't serialize to a JSON object, such as a map with non-string
    /// keys.
    #[must_use]
    pub fn new(kind: impl Into<String>, props: impl Serialize) -> Self {
        Self::with_props(kind.into(), NodeProps::fixed(props))
    }

    /// Creates a component of the frontend `kind` whose props `render` returns each time the page
    /// renders, from its [`Context`]: the request and the values of the form around it, which are
    /// empty outside a form. It returns [`Props`], or any value that serializes to a JSON object,
    /// such as a struct; send a [`Prop`] with [`Props::prop`] so the browser follows its
    /// [`Expr`](crate::expr::Expr), as [`Section`] does:
    ///
    /// ```no_run
    /// # use filament_laravel::Context;
    /// # use filament_laravel::schema::CustomComponent;
    /// # use serde_json::json;
    /// CustomComponent::render_using("greeting", |context: Context| async move {
    ///     Ok(json!({ "path": context.request().path() }))
    /// });
    /// ```
    #[must_use]
    pub fn render_using<F, Fut, P>(kind: impl Into<String>, render: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<P>> + Send + 'static,
        P: IntoProps,
    {
        Self::with_props(kind.into(), NodeProps::render(render))
    }

    /// Replaces the component's props with these, as [`CustomComponent::new`] takes them, such
    /// as once a type built on it with [`component_builders!`](crate::component_builders) knows
    /// its settings.
    ///
    /// # Panics
    ///
    /// Panics when `props` doesn't serialize to a JSON object, such as a map with non-string
    /// keys.
    #[must_use]
    pub fn props(mut self, props: impl Serialize) -> Self {
        self.props = NodeProps::fixed(props);
        self
    }

    /// Replaces the component's props with those `render` returns each time the page renders,
    /// as [`CustomComponent::render_using`] takes them.
    #[must_use]
    pub fn props_using<F, Fut, P>(mut self, render: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<P>> + Send + 'static,
        P: IntoProps,
    {
        self.props = NodeProps::render(render);
        self
    }

    fn with_props(kind: String, props: NodeProps) -> Self {
        Self {
            binding: None,
            kind,
            key: None,
            state_path: None,
            props,
            schema: Arc::default(),
            schema_using: None,
            methods: BTreeMap::new(),
            after_state_updated: None,
            hidden: Prop::fixed(false),
            disabled: Prop::fixed(false),
        }
    }

    /// Sets whether the component and everything inside it are hidden: a `bool`, a closure that
    /// works it out from the [`Context`] each time the form renders, submits or runs a method, or
    /// an [`Expr`](crate::expr::Expr) that the browser follows as the user changes the form.
    /// Hidden components don't render, their fields aren't validated or submitted, and their
    /// methods can't be called. They keep their place, so they show there again.
    #[must_use]
    pub fn hidden(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.hidden = hidden.into();
        self
    }

    /// Replaces the inherited model and record. Use [`Binding::data_only`]
    /// to stop inheritance. State paths never select records.
    #[must_use]
    pub fn binding(mut self, binding: Binding) -> Self {
        self.binding = Some(binding);
        self
    }

    /// Sets whether the component shows, the opposite of [`CustomComponent::hidden`].
    #[must_use]
    pub fn visible(mut self, visible: impl Into<Prop<bool>>) -> Self {
        self.hidden = !visible.into();
        self
    }

    /// Sets whether every field inside the component, and its writing methods, are disabled, as
    /// a field's `disabled()` does, and takes what [`CustomComponent::hidden`] takes. The form's
    /// state comes from the browser, so decide from [`Context::request`], such as the user's
    /// permissions, when it protects values.
    #[must_use]
    pub fn disabled(mut self, disabled: impl Into<Prop<bool>>) -> Self {
        self.disabled = disabled.into();
        self
    }

    /// Sets the key that addresses the component on its page, for its methods and for partial
    /// renders. Keys nest: a component's absolute key is the keys of the keyed components around it,
    /// such as a form or a section with a key, each followed by a `.`, and then its own, such as
    /// `settings.preview`. Components without a key, such as most sections, add nothing to the
    /// keys inside them. The frontend receives the absolute key as the node's `key`.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.key = Some(key.into());
        self
    }

    /// Nests the state of the fields inside the component under `path`, so a `city` field inside
    /// a component with `state_path("address")` has the state path `address.city`. State paths
    /// nest like keys, but only inside a form, whose state they shape.
    #[must_use]
    pub fn state_path(mut self, path: impl Into<String>) -> Self {
        self.state_path = Some(path.into());
        self
    }

    /// Adds a method that the component's React component calls on the server after the page
    /// renders, such as to load data as the user types. It needs [`CustomComponent::key`]. The
    /// method receives a [`Context`], with the request and the values of the form around the
    /// component (empty outside a form), and the JSON arguments the browser sent, decoded into
    /// `A`, such as a struct with a field for each one; arguments that don't fit `A` fail with a
    /// `422`. A method without arguments takes `serde::de::IgnoredAny`. The browser receives the
    /// result as JSON. Methods only read: they may run alongside the form's other requests, so
    /// changes to [`Context::state`] are dropped, the user's pending changes stay pending, and
    /// nothing renders again.
    ///
    /// The state and the arguments come from the browser unvalidated, so authorize with
    /// [`Context::request`] before querying with them:
    ///
    /// ```no_run
    /// # use filament_laravel::Context;
    /// # use filament_laravel::schema::CustomComponent;
    /// # use serde_json::json;
    /// #[derive(serde::Deserialize)]
    /// struct Preview {
    ///     text: String,
    /// }
    ///
    /// CustomComponent::new("markdown-preview", ())
    ///     .key("preview")
    ///     .method("render", |_: Context, preview: Preview| async move {
    ///         Ok(json!({ "html": preview.text.to_uppercase() }))
    ///     });
    /// ```
    #[must_use]
    pub fn method<A, R, F, Fut>(mut self, name: impl Into<String>, method: F) -> Self
    where
        A: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, A) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        self.methods.insert(name.into(), Method::new(method));
        self
    }

    /// Adds a method that changes the form's state, such as to fill fields from a template.
    /// Like [`CustomComponent::method`], it needs [`CustomComponent::key`] and takes the JSON
    /// arguments the browser sent. It runs in turn with the form's other changes: the hooks of
    /// the user's pending changes run first, then the method, which sets values through
    /// [`Context::set`] or [`Context::state`], then the hooks of the components around it.
    /// The browser receives the values that changed and the form rendered again.
    ///
    /// Outside a form it has no values to change.
    #[must_use]
    pub fn write_method<A, R, F, Fut>(mut self, name: impl Into<String>, method: F) -> Self
    where
        A: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, A) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        self.methods.insert(name.into(), Method::write(method));
        self
    }

    /// Runs `hook` after a field inside the component changes, once that field's own hooks ran. It
    /// reads and sets values as a field's `after_state_updated()` does, relative to where the
    /// component is, and its [`Context::old`] is `null`. It runs once in a request, however many
    /// fields inside it changed, after their own hooks and before those of the components around
    /// it.
    #[must_use]
    pub fn after_state_updated<F, Fut>(mut self, hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.after_state_updated = Some(AfterStateUpdated::new(hook));
        self
    }

    /// Works out the components inside this one from the [`Context`] each time the form renders,
    /// submits or runs a method, instead of [`CustomComponent::schema`], such as different fields
    /// for each type of account. Make the fields it reads `live()` to show the change at once.
    ///
    /// A field that appears starts with its default, and one that disappears leaves the form's
    /// state, validation and submission. Its components' keys can't be checked when the app starts,
    /// so two with the same key fail the request instead.
    ///
    /// The values it reads come from the browser, so a user can make any of its branches appear,
    /// submit the values of its fields and call their methods. Decide what the user may change from
    /// [`Context::request`], such as their permissions, never from the form's state alone.
    #[must_use]
    pub fn schema_using<F, Fut, C>(mut self, schema: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<C>>> + Send + 'static,
        C: Into<Component>,
    {
        let schema = Arc::new(schema);
        self.schema_using = Some(SchemaUsing(Arc::new(move |context| {
            let future = schema(context);
            Box::pin(async move { Ok(future.await?.into_iter().map(Into::into).collect()) })
        })));
        self
    }

    /// Sets the components inside this one. Components of different types need `.into()`.
    #[must_use]
    pub fn schema(mut self, components: impl IntoIterator<Item = impl Into<Component>>) -> Self {
        self.schema = Arc::new(components.into_iter().map(Into::into).collect());
        self
    }
}

impl From<CustomComponent> for Component {
    fn from(component: CustomComponent) -> Self {
        Self(Arc::new(Inner::Node(component)))
    }
}

pub(crate) type RenderFn = Arc<dyn Fn(Context) -> CallbackFuture<Props> + Send + Sync>;

/// A callback that works out the components inside a component from the form's state.
#[derive(Clone)]
pub(crate) struct SchemaUsing(pub(crate) Arc<dyn Fn(Context) -> CallbackFuture<Vec<Component>> + Send + Sync>);

impl fmt::Debug for SchemaUsing {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("SchemaUsing").finish_non_exhaustive()
    }
}

pub(crate) type MethodFn = Arc<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<Value> + Send + Sync>;

/// A method of a component that its React component calls on the server, which takes its JSON
/// arguments and returns its JSON result: one that reads, made with [`Method::new`], or one
/// that changes the form's state, made with [`Method::write`]. Custom fields return theirs
/// from [`Field::methods`](crate::forms::Field::methods()).
#[derive(Clone)]
pub struct Method {
    function: MethodFn,
    pub(crate) writes: bool,
}

impl Method {
    /// A method that only reads, as [`CustomComponent::method`] describes: it receives the
    /// [`Context`] and the JSON arguments decoded into `A`, failing with a `422` when they
    /// don't fit it, and returns a result the browser receives as JSON.
    pub fn new<A, R, F, Fut>(method: F) -> Self
    where
        A: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, A) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        Self::decoding(false, method)
    }

    /// A method that changes the form's state, as [`CustomComponent::write_method`] describes,
    /// such as a repeater's `add`. A disabled field's writing methods fail with a `403`.
    pub fn write<A, R, F, Fut>(method: F) -> Self
    where
        A: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, A) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        Self::decoding(true, method)
    }

    fn decoding<A, R, F, Fut>(writes: bool, method: F) -> Self
    where
        A: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, A) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        let function: MethodFn = Arc::new(move |context, arguments| {
            let arguments = match serde_json::from_value::<A>(Value::Object(arguments)) {
                Ok(arguments) => arguments,
                Err(error) => {
                    // Where they didn't fit stays in the log, but not serde's message, which
                    // may quote what the user sent, such as a password.
                    tracing::debug!(
                        category = ?error.classify(),
                        line = error.line(),
                        column = error.column(),
                        "A component method's arguments are invalid."
                    );
                    let invalid = InvalidInput::new().with("arguments", "The arguments are invalid.");
                    return Box::pin(async move { Err(invalid.into()) });
                }
            };
            let future = method(context, arguments);

            Box::pin(async move {
                let result = future.await?;
                serde_json::to_value(result).map_err(|error| {
                    laravel::Error::msg(format!("the method's result doesn't serialize to JSON: {error}"))
                })
            })
        });

        Self { function, writes }
    }

    pub(crate) fn call(&self, context: Context, arguments: Map<String, Value>) -> CallbackFuture<Value> {
        (self.function)(context, arguments)
    }
}

impl fmt::Debug for Method {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Method").finish_non_exhaustive()
    }
}

/// A custom component's props: fixed, or rendered for each request.
#[derive(Clone)]
pub(crate) enum NodeProps {
    Static(Map<String, Value>),
    Render(RenderFn),
}

impl NodeProps {
    /// Fixed props, from a value that serializes to a JSON object.
    ///
    /// # Panics
    ///
    /// Panics when `props` doesn't serialize to a JSON object.
    pub(crate) fn fixed(props: impl Serialize) -> Self {
        Self::Static(
            props
                .into_props()
                .expect("a component's props serialize to a JSON object")
                .values,
        )
    }

    /// Props that `render` returns from the [`Context`] each time the component renders.
    pub(crate) fn render<F, Fut, P>(render: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<P>> + Send + 'static,
        P: IntoProps,
    {
        Self::Render(Arc::new(move |context| {
            let future = render(context);
            Box::pin(async move { future.await?.into_props() })
        }))
    }
}

impl fmt::Debug for NodeProps {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            NodeProps::Static(props) => formatter.debug_tuple("Static").field(props).finish(),
            NodeProps::Render(_) => formatter.debug_struct("Render").finish_non_exhaustive(),
        }
    }
}

/// A component as the frontend receives it: the `type` that selects its React component, that
/// component's props, and any child components.
#[derive(Serialize)]
pub(crate) struct Node {
    #[serde(rename = "type")]
    pub(crate) kind: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub(crate) key: Option<String>,
    /// Whether the component is hidden, so the frontend keeps its place for when it shows.
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub(crate) hidden: bool,
    /// The expression that hides the component in the browser as the user changes the form.
    #[serde(rename = "hiddenWhen", skip_serializing_if = "Option::is_none")]
    pub(crate) hidden_when: Option<Value>,
    pub(crate) props: Map<String, Value>,
    /// The expressions of its props, by name, which the browser follows.
    #[serde(skip_serializing_if = "Map::is_empty")]
    pub(crate) expressions: Map<String, Value>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub(crate) schema: Vec<Node>,
}
