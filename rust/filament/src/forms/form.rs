mod hooks;
mod values;

use std::fmt;
use std::future::Future;
use std::iter;
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use super::{
    AfterStateUpdated, CallbackFuture, FormState, Prop, ResolvedField, get_path, item_keys, relative, set_path,
    skeleton,
};
use crate::Context;
use crate::panel::MethodRequest;
use crate::schema::{Component, Inner, Node};
use crate::tree::{self, Mode, SUBMIT, Tree};
use hooks::{Changed, last_changes};
use values::inside;

pub(crate) use values::{RESOLVE_LIMIT, keyed_items};

type FillFn = Arc<dyn Fn(Context) -> CallbackFuture<Value> + Send + Sync>;
type SubmitFn = Arc<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<()> + Send + Sync>;

/// The most items a form's fields with items hold together from a request, unless
/// [`Form::max_items`] sets another.
pub const DEFAULT_FORM_MAX_ITEMS: usize = 500;

/// A form in a page's schema. Its `submit` method, which the browser calls when the user saves,
/// runs the hooks of the changes not yet sent, validates the fields' values and passes them to
/// [`Form::submit`].
#[derive(Clone)]
pub struct Form {
    pub(crate) key: String,
    pub(crate) schema: Arc<Vec<Component>>,
    submit_label: Prop<String>,
    pub(crate) max_items: Prop<usize>,
    fill: Option<FillFn>,
    submit: Option<SubmitFn>,
}

impl Form {
    /// Creates a form. `key` addresses it and, after it, the components inside it, such as
    /// `settings.city`. Its fields' state starts again from the form, which holds it.
    #[must_use]
    pub fn new(key: impl Into<String>) -> Self {
        Self {
            key: key.into(),
            schema: Arc::default(),
            submit_label: Prop::fixed("Save".to_owned()),
            max_items: Prop::fixed(DEFAULT_FORM_MAX_ITEMS),
            fill: None,
            submit: None,
        }
    }

    /// Sets the fields and other components inside the form. Components of different types need
    /// `.into()`.
    #[must_use]
    pub fn schema(mut self, schema: impl IntoIterator<Item = impl Into<Component>>) -> Self {
        self.schema = Arc::new(schema.into_iter().map(Into::into).collect());
        self
    }

    /// Sets the most items the form's fields with items, such as nested repeaters, hold together
    /// from a request, [`DEFAULT_FORM_MAX_ITEMS`] until it's set. A request with more fails with
    /// a `422`. Each field's own [`Field::max_items`](super::Field::max_items) applies too.
    #[must_use]
    pub fn max_items(mut self, max: usize) -> Self {
        self.max_items = Prop::fixed(max);
        self
    }

    /// Works out the most items the form's fields with items hold together from the
    /// [`Context`] each time a request needs it, as [`Form::max_items`] sets it.
    #[must_use]
    pub fn max_items_using<F, Fut>(mut self, max: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<usize>> + Send + 'static,
    {
        self.max_items = Prop::using(max);
        self
    }

    /// Sets the label of the submit button.
    #[must_use]
    pub fn submit_label(mut self, label: impl Into<String>) -> Self {
        self.submit_label = Prop::fixed(label.into());
        self
    }

    /// Works out the label of the submit button from the [`Context`] and the form's initial
    /// state each time the page renders, such as "Create" or "Save" for a new or an existing
    /// record.
    #[must_use]
    pub fn submit_label_using<F, Fut>(mut self, label: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.submit_label = Prop::using(label);
        self
    }

    /// Loads the form's initial values each time the page renders, such as a record's
    /// attributes. `T` serializes to a JSON object, such as a struct with a field for each form
    /// field. Fields without a value here use their defaults. Filled numbers and booleans become
    /// the strings the browser sends back, such as a select's integer ID, and `null` stays `null`.
    /// Returning a value that isn't an object or `null` fails the request with a `500`.
    #[must_use]
    pub fn fill_using<T, F, Fut>(mut self, fill: F) -> Self
    where
        T: Serialize,
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    {
        self.fill = Some(Arc::new(move |context| {
            let future = fill(context);
            Box::pin(async move {
                let value = future.await?;
                serde_json::to_value(value).map_err(|error| {
                    laravel::Error::msg(format!("the form's state doesn't serialize to JSON: {error}"))
                })
            })
        }));
        self
    }

    /// Handles a valid submission. `T` receives the values of the form's enabled, visible
    /// fields, nested by state path, such as a struct with a field for each one, and so does
    /// [`Context::state`], without disabled and hidden fields. The form then shows the values
    /// that [`Form::fill_using`] loads.
    ///
    /// An empty text input and an empty select submit `null`, so their fields in `T` need an
    /// `Option` unless they're required. A disabled field isn't submitted, so its field in `T`
    /// needs `#[serde(default)]` or an `Option`, and so does a field that can be hidden.
    /// Otherwise the request fails with a `500`.
    ///
    /// An error the handler returns fails the request, such as `laravel::abort(409)`, except an
    /// [`InvalidInput`], whose messages show under the fields whose state paths it names, as
    /// validation messages do.
    #[must_use]
    pub fn submit<T, F, Fut>(mut self, submit: F) -> Self
    where
        T: DeserializeOwned,
        F: Fn(Context, T) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.submit = Some(Arc::new(move |context, values| {
            match serde_json::from_value(Value::Object(values)) {
                Ok(input) => Box::pin(submit(context, input)),
                // The handler's type doesn't match the fields: a bug in the app, not invalid input.
                Err(error) => Box::pin(async move {
                    Err(laravel::Error::msg(format!(
                        "the form's state doesn't fit its submit handler's type: {error}"
                    )))
                }),
            }
        }));
        self
    }

    /// The form's components resolved for `state`, the values of the form whose absolute key
    /// is `key`. Two components with the same key, which only a `schema_using()` callback can
    /// make once the app started, fail the request.
    pub(crate) async fn tree(&self, context: &Context, key: &str, state: &FormState) -> laravel::Result<Arc<Tree>> {
        if let Some(tree) = context.memo().tree(key, state) {
            return Ok(tree);
        }

        let tree = Arc::new(tree::resolve(&self.schema, &levels(key), &[], Mode::Live { context, state }).await?);

        if let Some(repeated) = tree.duplicate_keys().first() {
            return Err(laravel::Error::msg(format!(
                "more than one component of the form `{key}` has the key `{repeated}`"
            )));
        }

        context.memo().keep_tree(key, Arc::clone(&tree));

        Ok(tree)
    }

    /// The form as the frontend receives it, with its initial values.
    pub(crate) async fn render(&self, context: &Context, key: &str) -> laravel::Result<Node> {
        let state = self.initial_state(context, key).await?;
        let tree = self.tree(context, key, &state).await?;

        Ok(Node {
            kind: "form".to_owned(),
            key: Some(key.to_owned()).filter(|key| !key.is_empty()),
            hidden: false,
            props: json!({
                "state": Self::flat(&tree, &state),
                "submitLabel": self.submit_label.resolve_in(context, &state).await?,
            }),
            schema: tree.render_all(&tree.roots, context, &state).await?,
        })
    }

    /// Validates `state` and passes the values of the enabled, visible fields that are submitted,
    /// and of the hidden or disabled ones that opt in, to the submit handler, each after its
    /// `submitted_state_using()` callback, and each repeater's as a list of its items. Returns
    /// the validation messages by state path, or `None` once the handler succeeded.
    pub(crate) async fn handle_submit(
        &self,
        context: &Context,
        key: &str,
        state: &FormState,
    ) -> laravel::Result<Option<Map<String, Value>>> {
        let tree = self.tree(context, key, state).await?;
        let mut invalid = Map::new();
        let mut values = Map::new();
        let mut left_out: Vec<&str> = Vec::new();
        let mut skipped: Vec<&str> = Vec::new();
        let mut repeaters = Vec::new();

        for (index, field, path) in tree.fields() {
            // The fields inside a hidden or disabled repeater that isn't submitted aren't
            // either, even when they opt in, since it doesn't submit their items.
            if skipped.iter().any(|outer| inside(path, outer)) {
                continue;
            }

            let resolved = tree.resolve_field(index, context, state).await?;

            if (resolved.disabled || resolved.hidden)
                && !submitted_anyway(&tree, index, &resolved, context, state).await?
            {
                if field.item_schema().is_some() {
                    skipped.push(path);
                }

                continue;
            }

            // Each callback reads the form's state, in its own copy.
            let at = context.with_state(state.snapshot()).at(&tree.entries[index].container);
            let value = state.get(path);

            // A disabled path holds the value the server has for it, which the user can't
            // change, so there's nothing to validate. One a field that isn't disabled shares
            // holds the browser's value, which is.
            if !(resolved.disabled && tree.path_disabled(path, context, state).await?)
                && let Some(message) = field.validate(&at, &value, state, &resolved).await?
            {
                invalid.insert(path.to_owned(), Value::String(message));
                continue;
            }

            // The fields inside a repeater that isn't submitted aren't either.
            if left_out.iter().any(|outer| inside(path, outer)) {
                continue;
            }

            if !field.is_submitted(&at, state).await? {
                left_out.push(path);
                continue;
            }

            if field.item_schema().is_some() {
                set_path(&mut values, path, skeleton(item_keys(&value)));
                repeaters.push((index, field, path));
            } else {
                let value = field.submitted_state(&at, value).await?;
                let value = field.apply_submitted_state(&at, value).await?;
                set_path(&mut values, path, value);
            }
        }

        if !invalid.is_empty() {
            return Ok(Some(invalid));
        }

        // Repeaters inside others become lists first, while the outer ones' items still have
        // their keys.
        for (index, field, path) in repeaters.into_iter().rev() {
            let items = match get_path(&values, path) {
                Some(Value::Object(items)) => items.values().cloned().collect(),
                _ => Vec::new(),
            };
            let at = context.with_state(state.snapshot()).at(&tree.entries[index].container);
            let value = field.apply_submitted_state(&at, Value::Array(items)).await?;
            set_path(&mut values, path, value);
        }

        if let Some(submit) = &self.submit
            && let Err(error) = submit(context.with_state(values.clone()), values).await
        {
            // The handler's own validation errors show under the fields they name, as the
            // form's do.
            let Some(handler_invalid) = error.downcast_ref::<InvalidInput>().filter(|input| !input.is_empty()) else {
                return Err(error);
            };

            for (path, messages) in handler_invalid.errors() {
                if let Some(message) = messages.first() {
                    invalid
                        .entry(path.clone())
                        .or_insert_with(|| Value::String(message.clone()));
                }
            }

            return Ok(Some(invalid));
        }

        Ok(None)
    }

    /// Runs a method of the form, whose absolute key is `key`, or of a component inside it, for
    /// `request`, with the values the browser sent, and returns the response, or `None` when
    /// the form has no such component or method, or the component is hidden.
    ///
    /// A reading method, such as a select's `search`, may run alongside the form's other
    /// requests, so its changes to the values are dropped, and the response holds only its
    /// `result`.
    ///
    /// The form's `afterStateUpdated` and `submit`, and the writing methods of the components
    /// inside it, such as a repeater's `add`, send the user's changes: the
    /// `after_state_updated()` hooks of the fields in `request.updated` run in order, then the
    /// writing method, then the hooks of the components around what changed, each once. The
    /// response holds the `state` they changed, by state path. The form renders again, as its
    /// `schema`, or as `nodes` by absolute key when everything that changed renders partially.
    /// `submit` then validates the values and returns `errors` by state path, or runs the
    /// form's submit handler and returns `submitted` with the form's state and schema as they load
    /// again. A disabled component's writing method, before or after the hooks, and the form's
    /// own methods when a component around the form disables it, fail with a `403`.
    pub(crate) async fn call(
        &self,
        context: &Context,
        key: &str,
        request: MethodRequest,
    ) -> laravel::Result<Option<Value>> {
        let input = request.state.unwrap_or_default();
        let state = self.submitted_state(context, key, &input, true).await?;
        let tree = self.tree(context, key, &state).await?;
        let is_form = request.component == key;

        let method = if is_form {
            if request.method != AfterStateUpdated::METHOD && request.method != SUBMIT {
                return Ok(None);
            }

            // A form inside a disabled component can't change, so it can't send changes or
            // save, which would pass its handler none of its fields.
            if context.disabled_outside() {
                return Err(disabled_component());
            }

            None
        } else {
            let Some(index) = tree.index_of(&request.component) else {
                return Ok(None);
            };
            let Some(method) = tree.entries[index].methods().remove(&request.method) else {
                return Ok(None);
            };
            let (hidden, disabled) = tree.hidden_disabled(index, context, &state).await?;

            // A hidden component can't be used. Its changes still reach the server through the
            // form, whose `run_hooks()` skips its hook, as it does a disabled one's.
            if hidden {
                return Ok(None);
            }

            if !method.writes {
                let at = context.at(&tree.entries[index].container).with_state(state.snapshot());
                let result = method.call(at, request.arguments.unwrap_or_default()).await?;

                return Ok(Some(json!({ "result": result })));
            }

            if disabled {
                return Err(disabled_component());
            }

            Some(method)
        };

        let called = context.with_state(state.snapshot());
        // A field changed more than once counts in the place of its last change.
        let updated = last_changes(&tree, &request.updated.unwrap_or_default());
        self.run_hooks(&called, key, &updated, &request.old.unwrap_or_default())
            .await?;
        let mut bubbling: Vec<Changed> = updated.iter().cloned().map(Changed::Path).collect();

        let mut render = Render::after(&tree, &updated, &called).await?;

        let mut result = Value::Null;

        if let Some(method) = method {
            // The hooks may have changed the components, so the method's is found again.
            let tree = self.tree(context, key, called.state()).await?;
            let Some(index) = tree.index_of(&request.component) else {
                return Ok(None);
            };
            // The hooks may also have hidden or disabled it.
            let (hidden, disabled) = tree.hidden_disabled(index, context, called.state()).await?;

            if hidden {
                return Ok(None);
            }

            if disabled {
                return Err(disabled_component());
            }

            let entry = &tree.entries[index];
            let before = called.state().snapshot();
            result = method
                .call(called.at(&entry.container), request.arguments.unwrap_or_default())
                .await?;

            // A method that changed nothing, such as deleting an item another request already
            // deleted, runs no hooks.
            if !called.state().holds(&before) {
                bubbling.push(Changed::Component(request.component.clone()));
            }

            // A field's method, such as a repeater's, changes only the field, unless hooks
            // change more.
            render = render.and(if entry.field().is_some() && !tree.has_hooks(index) {
                Some(vec![request.component.clone()])
            } else {
                None
            });
        }

        self.run_bubbled(&called, key, &bubbling).await?;
        self.complete(context, key, called.state()).await?;

        let changes = self.changed_state(context, key, &input, &state, called.state()).await?;
        let mut response = json!({ "result": result });

        if !changes.is_empty() {
            response["state"] = Value::Object(changes.clone());
        }

        if is_form && request.method == SUBMIT {
            // Disabled fields keep their values whatever the hooks set.
            let after = self.tree(context, key, called.state()).await?;
            let submitted = self
                .submitted_state(context, key, &Self::flat(&after, called.state()), false)
                .await?;

            if let Some(errors) = self.handle_submit(context, key, &submitted).await? {
                response["errors"] = Value::Object(errors);
            } else {
                context.memo().forget();
                let reloaded = self.initial_state(context, key).await?;
                let tree = self.tree(context, key, &reloaded).await?;

                response["submitted"] = json!({
                    "state": Self::flat(&tree, &reloaded),
                    "schema": tree.render_all(&tree.roots, context, &reloaded).await?,
                });

                return Ok(Some(response));
            }
        }

        let mut held = Self::flat(&tree, &state);
        held.extend(changes);
        self.render_into(&mut response, render, context, key, &held).await?;

        Ok(Some(response))
    }

    /// Adds what `render` asks for to `response`: the form's `schema`, or its `nodes` by
    /// absolute key, with `held`, the values the browser holds once it sets the changes.
    async fn render_into(
        &self,
        response: &mut Value,
        render: Render,
        context: &Context,
        key: &str,
        held: &Map<String, Value>,
    ) -> laravel::Result<()> {
        if matches!(render, Render::Nothing) {
            return Ok(());
        }

        let rendered = self.submitted_state(context, key, held, false).await?;
        let tree = self.tree(context, key, &rendered).await?;

        match render {
            Render::Keys(keys) if keys.iter().all(|key| tree.index_of(key).is_some()) => {
                response["nodes"] = Value::Object(tree.render_keys(&keys, context, &rendered).await?);
            }
            // A component that the change removed renders with the whole form.
            _ => {
                response["schema"] = serde_json::to_value(tree.render_all(&tree.roots, context, &rendered).await?)
                    .map_err(|error| laravel::Error::msg(format!("the form doesn't serialize to JSON: {error}")))?;
            }
        }

        Ok(())
    }

    /// What's wrong with the setup of the form and its fields, each with its location, such as
    /// `field "owner": ...`. `key` is the form's absolute key. Components that only a
    /// `schema_using()` callback returns aren't checked, and a repeater's items show as `*`.
    pub(crate) async fn problems(&self, key: &str) -> laravel::Result<Vec<String>> {
        let tree = tree::resolve(&self.schema, &levels(key), &[], Mode::Static).await?;
        let keys: Vec<&str> = tree.entries.iter().filter_map(|entry| entry.key.as_deref()).collect();
        let fields: Vec<_> = tree.fields().collect();
        let mut problems = Vec::new();

        for (index, field, path) in &fields {
            let entry = &tree.entries[*index];

            for problem in field.problems() {
                problems.push(format!("field \"{path}\": {problem}"));
            }

            let renders_only = field.renders_only().value().map(|keys| keys.components.as_slice());

            for name in renders_only.unwrap_or_default() {
                let wanted = relative(&entry.keys, &tree.root_keys, name);

                if !keys.contains(&wanted.as_str()) && !tree.may_be_dynamic(&wanted) {
                    problems.push(format!(
                        "field \"{path}\": renders_only() names \"{name}\", which isn't a component in the form"
                    ));
                }
            }

            // A value can't be both a field's and an object holding others', except a
            // repeater's, which holds its items'.
            if field.item_schema().is_none() {
                for (_, _, inner) in &fields {
                    if inside(inner, path) {
                        problems.push(format!(
                            "field \"{path}\": the field \"{inner}\" is inside its state path, so their values would replace each other"
                        ));
                    }
                }
            }
        }

        Ok(problems)
    }
}

impl fmt::Debug for Form {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Form")
            .field("key", &self.key)
            .field("schema", &self.schema)
            .field("submit_label", &self.submit_label)
            .finish_non_exhaustive()
    }
}

impl From<Form> for Component {
    fn from(form: Form) -> Self {
        Component(Arc::new(Inner::Form(form)))
    }
}

/// What a request renders again of a form. Everything in the request that changes the form
/// asks for the whole form, or only some keys, and the requests combine: one that asks for the
/// whole form wins, and otherwise the keys add up.
enum Render {
    Nothing,
    Keys(Vec<String>),
    Form,
}

impl Render {
    /// What renders again once the fields at the state paths `updated` changed, for the state
    /// in `context` after the request's hooks: each asks for its form, or only some keys.
    async fn after(tree: &Tree, updated: &[String], context: &Context) -> laravel::Result<Self> {
        let mut render = Self::Nothing;

        for path in updated {
            for (index, field) in tree.fields_at(path) {
                let entry = &tree.entries[index];
                let renders_only = field.renders_only().resolve(&context.at(&entry.container)).await?;
                render = render.and(renders_only.keys(field.key()).map(|names| {
                    names
                        .iter()
                        .map(|name| relative(&entry.keys, &tree.root_keys, name))
                        .collect()
                }));
            }
        }

        Ok(render)
    }

    /// This render combined with a request for `keys`, or the whole form for `None`.
    fn and(self, keys: Option<Vec<String>>) -> Self {
        match (self, keys) {
            (Render::Form, _) | (_, None) => Render::Form,
            (Render::Nothing, Some(keys)) => Render::Keys(keys),
            (Render::Keys(mut all), Some(keys)) => {
                for key in keys {
                    if !all.contains(&key) {
                        all.push(key);
                    }
                }
                Render::Keys(all)
            }
        }
    }
}

/// The `403` for a writing method, or a form's change or submission, that a disabled component
/// can't take.
pub(crate) fn disabled_component() -> laravel::Error {
    laravel::abort_with(403, "This component is disabled.")
}

/// The levels of a form's absolute key `key`, which the keys inside it start from: one level,
/// or none for a form without a key.
fn levels(key: &str) -> Vec<String> {
    if key.is_empty() {
        Vec::new()
    } else {
        vec![key.to_owned()]
    }
}

/// Whether the field at `index`, hidden or disabled as `resolved` says, is submitted anyway: for
/// each, whether it or a field around it, such as a repeater, opts in.
async fn submitted_anyway(
    tree: &Tree,
    index: usize,
    resolved: &ResolvedField,
    context: &Context,
    state: &FormState,
) -> laravel::Result<bool> {
    let (mut hidden, mut disabled) = (!resolved.hidden, !resolved.disabled);

    for at in iter::once(index).chain(tree.ancestors(index)) {
        let entry = &tree.entries[at];
        let Some(field) = entry.field() else {
            continue;
        };
        let here = context.at(&entry.container);
        hidden = hidden || field.base().submitted_when_hidden.resolve_in(&here, state).await?;
        disabled = disabled || field.base().submitted_when_disabled.resolve_in(&here, state).await?;

        if hidden && disabled {
            return Ok(true);
        }
    }

    Ok(false)
}
