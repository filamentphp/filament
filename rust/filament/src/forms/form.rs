use std::collections::BTreeSet;
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use laravel::validation::InvalidInput;

use super::field::skeleton;
use super::{AfterStateUpdated, CallbackFuture, Field, FormState, get_path, item_keys, relative, set_path};
use crate::Context;
use crate::panel::MethodRequest;
use crate::schema::{Component, Inner, Node};
use crate::tree::{self, Entry, Mode, SUBMIT, Tree};

type FillFn = Arc<dyn Fn(Context) -> CallbackFuture<Value> + Send + Sync>;
type SubmitFn = Arc<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<()> + Send + Sync>;

/// A form in a page's schema. Its `submit` method, which the browser calls when the user saves,
/// runs the hooks of the changes not yet sent, validates the fields' values and passes them to
/// [`Form::submit`].
#[derive(Clone)]
pub struct Form {
    pub(crate) key: String,
    pub(crate) schema: Arc<Vec<Component>>,
    submit_label: String,
    fill: Option<FillFn>,
    submit: Option<SubmitFn>,
}

impl Form {
    /// Creates a form. `key` addresses it and, after it, the components inside it, such as
    /// `settings.city`. Its fields' state starts again from the form, which holds it.
    #[must_use]
    pub fn make(key: impl Into<String>) -> Self {
        Self {
            key: key.into(),
            schema: Arc::default(),
            submit_label: "Save".to_owned(),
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

    /// Sets the label of the submit button.
    #[must_use]
    pub fn submit_label(mut self, label: impl Into<String>) -> Self {
        self.submit_label = label.into();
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
                serde_json::to_value(value)
                    .map_err(|error| laravel::Error::msg(format!("The form's values don't serialize to JSON: {error}")))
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
    /// needs `#[serde(default)]` or an `Option`, and so does a field that can be hidden. Otherwise the request fails with a `500`.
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
                        "The form's values don't fit its submit handler's type: {error}"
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
                "More than one component of the form `{key}` has the key `{repeated}`."
            )));
        }

        context.memo().keep_tree(key, Arc::clone(&tree));

        Ok(tree)
    }

    /// Gives each field of the form that has no value in `values` the one `source` returns for
    /// it, or its default, until the fields that appear for the new values have one too. Returns
    /// the form's components for the final values.
    async fn fill_missing(
        &self,
        context: &Context,
        key: &str,
        values: &mut Map<String, Value>,
        mut source: impl FnMut(&Field, &str) -> Option<Value> + Send,
    ) -> laravel::Result<Arc<Tree>> {
        for _ in 0..RESOLVE_LIMIT {
            let tree = self.tree(context, key, &FormState::new(values.clone())).await?;
            let mut changed = false;

            for (_, field, path) in tree.fields() {
                if get_path(values, path).is_none() {
                    let value = source(field, path).unwrap_or_else(|| field.default());
                    set_path(values, path, value);
                    changed = true;
                }
            }

            if !changed {
                return Ok(tree);
            }
        }

        Err(unstable(key))
    }

    /// The form's initial values, as [`Form::initial_state`] returns them, which a request loads
    /// once, however many times it needs them, as filling them may query the database.
    async fn filled(&self, context: &Context, key: &str) -> laravel::Result<Map<String, Value>> {
        if let Some(values) = context.memo().fill(key) {
            return Ok(values);
        }

        let values = self.initial_state(context, key).await?.snapshot();
        context.memo().keep_fill(key, values.clone());

        Ok(values)
    }

    /// The form's initial values: each field's default, replaced by any filled value. A
    /// repeater filled with a list gets the keys `0`, `1` and so on, so its items have the
    /// same keys each time the form fills.
    pub(crate) async fn initial_state(&self, context: &Context, key: &str) -> laravel::Result<FormState> {
        let mut filled = match &self.fill {
            Some(fill) => match fill(context.with_state(Map::new())).await? {
                Value::Object(values) => values,
                Value::Null => Map::new(),
                _ => {
                    return Err(laravel::Error::msg(format!(
                        "The values of the form `{key}` aren't a JSON object."
                    )));
                }
            },
            None => Map::new(),
        };
        let mut values = Map::new();
        let tree = self
            .fill_missing(context, key, &mut values, |field, path| {
                let value = get_path(&filled, path)?.clone();

                if field.item_schema().is_none() {
                    return Some(field.hydrate(value));
                }

                // The items' fields find their values under the keys given here.
                let keyed = keyed(value);
                set_path(&mut filled, path, keyed.clone());
                Some(field.hydrate(keyed))
            })
            .await?;

        Ok(FormState::new(collect(&tree, &values)))
    }

    /// The values that validation and callbacks see for a request: each field's value in
    /// `input`, which is keyed by state path as the browser holds it, or its default, and each
    /// disabled field's initial value, since the user can't change it. Keys that aren't the
    /// fields' are dropped. Which fields there are, and which are disabled, is worked out from
    /// these values, so this repeats until they settle.
    pub(crate) async fn submitted_state(
        &self,
        context: &Context,
        key: &str,
        input: &Map<String, Value>,
    ) -> laravel::Result<FormState> {
        let mut values = Map::new();
        let mut disabled = BTreeSet::new();
        let mut initial = None;

        for _ in 0..RESOLVE_LIMIT {
            let tree = self
                .fill_missing(context, key, &mut values, |field, path| {
                    // A repeater's item keys become the items its fields' values nest under.
                    let value = input.get(path)?.clone();
                    Some(if field.item_schema().is_some() {
                        field.hydrate(value)
                    } else {
                        value
                    })
                })
                .await?;
            let state = FormState::new(values.clone());
            let mut newly = Vec::new();

            for (_, _, path) in tree.fields() {
                if !disabled.contains(path)
                    && !newly.contains(&path)
                    && tree.path_disabled(path, context, &state).await?
                {
                    newly.push(path);
                }
            }

            // The fields inside a disabled repeater reset with it, and the next pass finds
            // those of its initial items.
            let outer = newly.clone();
            newly.retain(|path| !outer.iter().any(|outer| inside(path, outer)));

            if newly.is_empty() {
                return Ok(FormState::new(collect(&tree, &values)));
            }

            if initial.is_none() {
                initial = Some(self.filled(context, key).await?);
            }

            for path in newly {
                // A field that wasn't there when the form filled, such as one in an item the
                // user added, starts with its default.
                let value = initial
                    .as_ref()
                    .and_then(|initial| get_path(initial, path).cloned())
                    .or_else(|| tree.fields_at(path).next().map(|(_, field)| field.default()))
                    .unwrap_or(Value::Null);
                set_path(&mut values, path, value);
                disabled.insert(path.to_owned());
            }
        }

        Err(unstable(key))
    }

    /// Gives each field without a value in `state` its default, such as those of a repeater's
    /// new item, or of fields that a `schema_using()` callback returns for the new values.
    pub(crate) async fn complete(&self, context: &Context, key: &str, state: &FormState) -> laravel::Result<()> {
        let before = state.snapshot();
        let mut values = before.clone();
        let tree = self.fill_missing(context, key, &mut values, |_, _| None).await?;

        for (_, field, path) in tree.fields() {
            if field.item_schema().is_none() && get_path(&before, path).is_none() {
                state.set(path, get_path(&values, path).cloned().unwrap_or(Value::Null));
            }
        }

        Ok(())
    }

    /// Runs the `after_state_updated()` hooks of the fields at the state paths in `updated`,
    /// in the order of their last change, each with `context` and so with the values the ones
    /// before it set, and with its field's value in `old` as [`Context::old`]. Hooks of fields
    /// that are disabled or hidden for the current values, or that aren't in the form, are
    /// skipped. Returns the components around those fields that have hooks,
    /// which run once these did, with [`Form::run_bubbled`].
    pub(crate) async fn run_hooks(
        &self,
        context: &Context,
        key: &str,
        updated: &[String],
        old: &Map<String, Value>,
    ) -> laravel::Result<Vec<Bubbled>> {
        let mut bubbled = Vec::new();

        for (position, path) in updated.iter().enumerate() {
            // A field changed more than once runs once, in the place of its last change.
            if updated[position + 1..].contains(path) {
                continue;
            }

            // The hooks before may have changed which fields there are.
            let tree = self.tree(context, key, context.state()).await?;
            let indexes: Vec<usize> = tree.fields_at(path).map(|(index, _)| index).collect();

            // Fields that share the state path each run their own hook.
            for index in indexes {
                let (hidden, disabled) = tree.hidden_disabled(index, context, context.state()).await?;

                if hidden || disabled {
                    continue;
                }

                let entry = &tree.entries[index];
                let field = entry.field().expect("the entry is a field");

                if let Some(hook) = field.after_state_updated() {
                    // Without an old value, a hook gets `null`, even for a multiple select.
                    let old = old
                        .get(path)
                        .filter(|old| !old.is_null())
                        .map_or(Value::Null, |old| field.hydrate(old.clone()));
                    hook.run(context.at(&entry.container).with_old(old)).await?;
                }

                bubble(&tree, tree.ancestors(index), &mut bubbled);
            }
        }

        Ok(bubbled)
    }

    /// Runs the hooks of the `bubbled` components once each, those deepest inside the form
    /// first, skipping those no longer in the form, hidden or disabled. A component that an
    /// earlier hook replaced, such as by changing what a `schema_using()` callback returns, is
    /// no longer there, even in the same place.
    pub(crate) async fn run_bubbled(
        &self,
        context: &Context,
        key: &str,
        mut bubbled: Vec<Bubbled>,
    ) -> laravel::Result<()> {
        bubbled.sort_by_key(|found| std::cmp::Reverse(found.location.matches('/').count()));

        for found in bubbled {
            let tree = self.tree(context, key, context.state()).await?;
            let Some(index) = tree.entries.iter().position(|entry| Bubbled::of(entry) == found) else {
                continue;
            };
            let entry = &tree.entries[index];
            let Some(hook) = entry.hook() else {
                continue;
            };
            let (hidden, disabled) = tree.hidden_disabled(index, context, context.state()).await?;

            if !hidden && !disabled {
                hook.run(context.at(&entry.container)).await?;
            }
        }

        Ok(())
    }

    /// The values in `after` that the browser should set, by state path: those of the form's
    /// fields that differ from what it sent in `input` and aren't disabled for `after`, and
    /// those it has none for, a disabled one's as `before` holds it, in the
    /// type the frontend sends, as filled values are, and a repeater's as its item keys. The
    /// user can't change a disabled field, so neither can a hook.
    pub(crate) async fn changed_state(
        &self,
        context: &Context,
        key: &str,
        input: &Map<String, Value>,
        before: &FormState,
        after: &FormState,
    ) -> laravel::Result<Map<String, Value>> {
        let tree = self.tree(context, key, after).await?;
        let before = before.snapshot();
        let mut changes = Map::new();

        for (_, field, path) in tree.fields() {
            let sent = input.get(path).map(|sent| field.flat(field.hydrate(sent.clone())));
            let disabled = tree.path_disabled(path, context, after).await?;

            // The user can't change a disabled field, so neither can a hook: its value only
            // reaches the browser when it doesn't have one, as the request left it.
            let value = match get_path(&before, path) {
                Some(value) if disabled => value.clone(),
                _ => after.get(path),
            };
            let value = field.flat(field.hydrate(value));

            if sent.as_ref() != Some(&value) && (sent.is_none() || !disabled) {
                changes.insert(path.to_owned(), value);
            }
        }

        Ok(changes)
    }

    /// The form's values as the browser holds them: each field's, by state path, and a
    /// repeater's as its item keys in order.
    pub(crate) fn flat(tree: &Tree, state: &FormState) -> Map<String, Value> {
        tree.fields()
            .map(|(_, field, path)| (path.to_owned(), field.flat(state.get(path))))
            .collect()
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
                "submitLabel": self.submit_label,
            }),
            schema: tree.render_roots(context, &state).await?,
        })
    }

    /// Validates `state` and passes the values of the enabled, visible fields that are saved
    /// to the submit handler, each after its `dehydrate_state_using()` callback, and each
    /// repeater's as a list of its items. Returns the validation messages by state path, or
    /// `None` once the handler ran.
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
        let mut repeaters = Vec::new();

        for (index, field, path) in tree.fields() {
            let resolved = tree.resolve_field(index, context, state).await?;

            if resolved.disabled || resolved.hidden {
                continue;
            }

            let at = context.at(&tree.entries[index].container);
            let value = state.get(path);

            if let Some(message) = field.validate(&at, &value, state, &resolved).await? {
                invalid.insert(path.to_owned(), Value::String(message));
                continue;
            }

            // The fields inside a repeater that isn't saved aren't either.
            if left_out.iter().any(|outer| inside(path, outer)) {
                continue;
            }

            if !field.is_saved(&at, state).await? {
                left_out.push(path);
                continue;
            }

            if field.item_schema().is_some() {
                set_path(&mut values, path, skeleton(item_keys(&value)));
                repeaters.push((index, field, path));
            } else {
                let value = field.dehydrate_using(&at, field.dehydrate(value)).await?;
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
            let at = context.at(&tree.entries[index].container);
            let value = field.dehydrate_using(&at, Value::Array(items)).await?;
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
    /// form's submit handler and returns `saved` with the form's values and schema as they load
    /// again. A disabled component's writing method fails with a `403`.
    pub(crate) async fn call(
        &self,
        context: &Context,
        key: &str,
        request: MethodRequest,
    ) -> laravel::Result<Option<Value>> {
        let input = request.state.unwrap_or_default();
        let state = self.submitted_state(context, key, &input).await?;
        let tree = self.tree(context, key, &state).await?;
        let is_form = request.component == key;

        let method = if is_form {
            if request.method != AfterStateUpdated::METHOD && request.method != SUBMIT {
                return Ok(None);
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
                return Err(laravel::abort(403));
            }

            Some(method)
        };

        let called = context.with_state(state.snapshot());
        let updated = request.updated.unwrap_or_default();
        let mut bubbled = self
            .run_hooks(&called, key, &updated, &request.old.unwrap_or_default())
            .await?;

        // Each changed field asks for its form, or only some keys, to render again.
        let mut render = Render::Nothing;

        for path in &updated {
            for (index, field) in tree.fields_at(path) {
                let keys = &tree.entries[index].keys;
                render = render.and(
                    field
                        .partial_render()
                        .keys(field.key())
                        .map(|names| names.iter().map(|name| relative(keys, &tree.root_keys, name)).collect()),
                );
            }
        }

        let mut result = Value::Null;

        if let Some(method) = method {
            // The hooks may have changed the components, so the method's is found again.
            let tree = self.tree(context, key, called.state()).await?;
            let Some(index) = tree.index_of(&request.component) else {
                return Ok(None);
            };
            let entry = &tree.entries[index];
            result = method
                .call(called.at(&entry.container), request.arguments.unwrap_or_default())
                .await?;
            bubble(&tree, std::iter::once(index).chain(tree.ancestors(index)), &mut bubbled);

            // A field's method, such as a repeater's, changes only the field, unless hooks
            // change more.
            render = render.and(if entry.field().is_some() && !tree.has_hooks(index) {
                Some(vec![request.component.clone()])
            } else {
                None
            });
        }

        self.run_bubbled(&called, key, bubbled).await?;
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
                .submitted_state(context, key, &Self::flat(&after, called.state()))
                .await?;

            if let Some(errors) = self.handle_submit(context, key, &submitted).await? {
                response["errors"] = Value::Object(errors);
            } else {
                context.memo().forget();
                let saved = self.initial_state(context, key).await?;
                let tree = self.tree(context, key, &saved).await?;

                response["saved"] = json!({
                    "state": Self::flat(&tree, &saved),
                    "schema": tree.render_roots(context, &saved).await?,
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

        let rendered = self.submitted_state(context, key, held).await?;
        let tree = self.tree(context, key, &rendered).await?;

        match render {
            Render::Keys(keys) if keys.iter().all(|key| tree.index_of(key).is_some()) => {
                response["nodes"] = Value::Object(tree.render_keys(&keys, context, &rendered).await?);
            }
            // A component that the change removed renders with the whole form.
            _ => {
                response["schema"] = serde_json::to_value(tree.render_roots(context, &rendered).await?)
                    .map_err(|error| laravel::Error::msg(format!("The form doesn't serialize to JSON: {error}")))?;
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

            for name in &field.partial_render().components {
                let wanted = relative(&entry.keys, &tree.root_keys, name);

                if !keys.contains(&wanted.as_str()) && !tree.may_be_dynamic(&wanted) {
                    problems.push(format!(
                        "field \"{path}\": partially_render_components_after_state_updated() names \"{name}\", which isn't a component in the form"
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
        Component(std::sync::Arc::new(Inner::Form(form)))
    }
}

/// How many times a form's components may be resolved again as their values fill in.
const RESOLVE_LIMIT: usize = 32;

fn unstable(key: &str) -> laravel::Error {
    laravel::Error::msg(format!(
        "The components of the form `{key}` kept changing as their values filled in."
    ))
}

/// Whether the state path `path` is inside the state path `outer`.
fn inside(path: &str, outer: &str) -> bool {
    path.strip_prefix(outer).is_some_and(|rest| rest.starts_with('.'))
}

/// A component whose hook runs once the hooks of the fields inside it did: where it was, and
/// its key and type, which tell whether the component there is still the same one.
#[derive(PartialEq)]
pub(crate) struct Bubbled {
    location: String,
    key: Option<String>,
    kind: String,
    /// A layout component's fixed props, such as a section's heading.
    props: Option<Value>,
}

impl Bubbled {
    fn of(entry: &Entry) -> Self {
        Self {
            location: entry.location.clone(),
            key: entry.key.clone(),
            kind: entry.kind().to_owned(),
            props: entry.static_props().cloned(),
        }
    }
}

/// Adds the components among `indexes` that have hooks to `bubbled`, once each.
fn bubble(tree: &Tree, indexes: impl IntoIterator<Item = usize>, bubbled: &mut Vec<Bubbled>) {
    for index in indexes {
        let entry = &tree.entries[index];

        let found = Bubbled::of(entry);

        if entry.hook().is_some() && !bubbled.contains(&found) {
            bubbled.push(found);
        }
    }
}

/// A repeater's filled value keyed by item: a list gets the keys `0`, `1` and so on, and an
/// object keeps its keys, in sorted order, since a `HashMap` an app serializes has none. An
/// item that isn't an object is empty.
fn keyed(value: Value) -> Value {
    let item = |value: Value| {
        if value.is_object() {
            value
        } else {
            Value::Object(Map::new())
        }
    };

    match value {
        Value::Array(items) => Value::Object(
            items
                .into_iter()
                .enumerate()
                .map(|(index, value)| (index.to_string(), item(value)))
                .collect(),
        ),
        Value::Object(items) => {
            let mut items: Vec<_> = items.into_iter().collect();
            items.sort_by(|(left, _), (right, _)| left.cmp(right));

            Value::Object(items.into_iter().map(|(key, value)| (key, item(value))).collect())
        }
        _ => Value::Object(Map::new()),
    }
}

/// The values in `from` of the fields of `tree`, without those of fields no longer there.
fn collect(tree: &Tree, from: &Map<String, Value>) -> Map<String, Value> {
    let mut values = Map::new();

    for (_, field, path) in tree.fields() {
        let value = get_path(from, path).cloned().unwrap_or(Value::Null);
        let value = if field.item_schema().is_some() {
            skeleton(item_keys(&value))
        } else {
            value
        };
        set_path(&mut values, path, value);
    }

    values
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

/// The levels of a form's absolute key `key`, which the keys inside it start from: one level,
/// or none for a form without a key.
fn levels(key: &str) -> Vec<String> {
    if key.is_empty() {
        Vec::new()
    } else {
        vec![key.to_owned()]
    }
}
