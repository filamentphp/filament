use std::fmt;
use std::future::Future;
use std::sync::Arc;

use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use laravel::validation::InvalidInput;

use super::{CallbackFuture, Field, FormState, get_path, set_path};
use crate::Context;
use crate::schema::{Component, Inner};

type FillFn = Arc<dyn Fn(Context) -> CallbackFuture<Value> + Send + Sync>;
type SubmitFn = Arc<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<()> + Send + Sync>;

/// A form in a page's schema. Its `submit` method, which the browser calls when the user saves,
/// runs the hooks of the changes not yet sent, validates the fields' values and passes them to
/// [`Form::submit`].
#[derive(Clone)]
pub struct Form {
    pub(crate) key: String,
    /// The full key on the page, which `schema::assign` sets.
    pub(crate) absolute_key: String,
    pub(crate) schema: Vec<Component>,
    submit_label: String,
    fill: Option<FillFn>,
    submit: Option<SubmitFn>,
}

impl Form {
    /// Creates a form. `key` addresses it and, after it, the components inside it, such as
    /// `settings.city`. Its fields' state starts again from the form, which holds it.
    #[must_use]
    pub fn make(key: impl Into<String>) -> Self {
        let key = key.into();

        Self {
            absolute_key: key.clone(),
            key,
            schema: Vec::new(),
            submit_label: "Save".to_owned(),
            fill: None,
            submit: None,
        }
    }

    /// Sets the fields and other components inside the form. Components of different types need
    /// `.into()`.
    #[must_use]
    pub fn schema(mut self, schema: impl IntoIterator<Item = impl Into<Component>>) -> Self {
        self.schema = schema.into_iter().map(Into::into).collect();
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

    pub(crate) fn fields(&self) -> Vec<&Field> {
        fn collect<'a>(components: &'a [Component], fields: &mut Vec<&'a Field>) {
            for component in components {
                match &component.0 {
                    Inner::Field(field) => fields.push(field),
                    Inner::Node { schema, .. } => collect(schema, fields),
                    Inner::Form(_) => {}
                }
            }
        }

        let mut fields = Vec::new();
        collect(&self.schema, &mut fields);
        fields
    }

    /// The keys of the components inside the form, relative to it, such as `city` or
    /// `address.city`.
    pub(crate) fn keys(&self) -> Vec<String> {
        fn collect(components: &[Component], form: &str, keys: &mut Vec<String>) {
            for component in components {
                match &component.0 {
                    Inner::Field(field) => keys.push(field.relative_key(form).to_owned()),
                    Inner::Node {
                        absolute_key, schema, ..
                    } => {
                        if let Some(absolute_key) = absolute_key {
                            keys.push(relative(absolute_key, form).to_owned());
                        }
                        collect(schema, form, keys);
                    }
                    Inner::Form(_) => {}
                }
            }
        }

        let mut keys = Vec::new();
        collect(&self.schema, &self.absolute_key, &mut keys);
        keys
    }

    /// What's wrong with the setup of the form and its fields, each with its location, such as
    /// `field "owner": ...`. Two components with one full key get the page's check, so two
    /// fields may share a state path when their keys differ.
    pub(crate) fn problems(&self) -> Vec<String> {
        let keys = self.keys();
        let mut problems = Vec::new();

        let fields = self.fields();

        for field in &fields {
            let name = field.state_path();

            for problem in field.problems(&keys) {
                problems.push(format!("field \"{name}\": {problem}"));
            }

            // A value can't be both a field's and an object holding others'.
            for inner in &fields {
                if inner
                    .state_path()
                    .strip_prefix(name)
                    .is_some_and(|rest| rest.starts_with('.'))
                {
                    problems.push(format!(
                        "field \"{name}\": the field \"{}\" is inside its state path, so their values would replace each other",
                        inner.state_path()
                    ));
                }
            }
        }

        problems
    }

    /// The form's initial values: each field's default, replaced by any filled value.
    pub(crate) async fn initial_state(&self, context: &Context) -> laravel::Result<FormState> {
        let filled = match &self.fill {
            Some(fill) => match fill(context.with_state(Map::new())).await? {
                Value::Object(values) => values,
                Value::Null => Map::new(),
                _ => {
                    return Err(laravel::Error::msg(format!(
                        "The values of the form `{}` aren't a JSON object.",
                        self.key
                    )));
                }
            },
            None => Map::new(),
        };
        let mut values = Map::new();

        for field in self.fields() {
            let value = match get_path(&filled, field.state_path()) {
                Some(value) => field.hydrate(value.clone()),
                None => field.default(),
            };
            set_path(&mut values, field.state_path(), value);
        }

        Ok(FormState::new(values))
    }

    /// The values that validation and callbacks see for a submission: each enabled field's
    /// submitted value or default, and each disabled field's initial value, since the user can't
    /// change it. `input` is keyed by state path, as the browser sends it, and keys that aren't
    /// fields' are dropped. Whether a field is disabled is worked out from the submitted values.
    pub(crate) async fn submitted_state(
        &self,
        context: &Context,
        input: &Map<String, Value>,
    ) -> laravel::Result<FormState> {
        let fields = self.fields();
        let mut values = Map::new();

        for field in &fields {
            let value = input
                .get(field.state_path())
                .cloned()
                .unwrap_or_else(|| field.default());
            set_path(&mut values, field.state_path(), value);
        }

        let submitted = FormState::new(values);
        let mut disabled: Vec<&str> = Vec::new();
        let mut initial = None;

        // Resetting a disabled field can disable another, whose callback read the value the
        // browser sent, so this repeats until no more fields are disabled.
        loop {
            let mut newly = Vec::new();

            for field in &fields {
                let path = field.state_path();

                if !disabled.contains(&path)
                    && !newly.contains(&path)
                    && self.path_disabled(context, path, &submitted).await?
                {
                    newly.push(path);
                }
            }

            if newly.is_empty() {
                return Ok(submitted);
            }

            if initial.is_none() {
                initial = Some(self.initial_state(context).await?);
            }

            for name in newly {
                submitted.set(name, initial.as_ref().map_or(Value::Null, |initial| initial.get(name)));
                disabled.push(name);
            }
        }
    }

    /// Runs the `after_state_updated()` hooks of the fields named in `updated`, in the order of
    /// their last change, each with `context` and so with the values the ones before it set, and
    /// with its field's value in `old` as [`Context::old`]. Hooks of fields that are disabled or
    /// hidden for the current values, or that aren't in the form, are skipped.
    pub(crate) async fn run_hooks(
        &self,
        context: &Context,
        updated: &[String],
        old: &Map<String, Value>,
    ) -> laravel::Result<()> {
        let fields = self.fields();

        for (index, name) in updated.iter().enumerate() {
            // A field changed more than once runs once, in the place of its last change.
            if updated[index + 1..].contains(name) {
                continue;
            }

            // Fields that share the state path each run their own hook.
            for field in fields.iter().filter(|field| field.state_path() == name) {
                let Some(hook) = field.after_state_updated() else {
                    continue;
                };
                let resolved = field.resolve(context, context.state()).await?;

                if !resolved.disabled && !resolved.hidden {
                    // Without an old value, a hook gets `null`, even for a multiple select.
                    let old = old
                        .get(name)
                        .filter(|old| !old.is_null())
                        .map_or(Value::Null, |old| field.hydrate(old.clone()));
                    hook.run(context.with_old(old)).await?;
                }
            }
        }

        Ok(())
    }

    /// The form's fields at the state path `path`.
    pub(crate) fn fields_at(&self, path: &str) -> Vec<&Field> {
        self.fields()
            .into_iter()
            .filter(|field| field.state_path() == path)
            .collect()
    }

    /// Whether the user can't change the value at the state path `path` for `state`: whether
    /// every field there that's shown is disabled, or every field there when none is. Fields
    /// share a state path when only one of them shows at a time.
    async fn path_disabled(&self, context: &Context, path: &str, state: &FormState) -> laravel::Result<bool> {
        let fields = self.fields_at(path);
        let mut all = Vec::new();
        let mut shown = Vec::new();

        for field in &fields {
            let disabled = field.is_disabled(context, state).await?;
            all.push(disabled);

            // A field alone at its path is disabled or not, whether it shows.
            if fields.len() == 1 {
                break;
            }

            if !field.is_hidden(context, state).await? {
                shown.push(disabled);
            }
        }

        let considered = if shown.is_empty() { all } else { shown };

        Ok(!considered.is_empty() && considered.iter().all(|disabled| *disabled))
    }

    /// The values in `after` that the browser should set, by state path: those of the form's
    /// fields that differ from `before` and aren't disabled for `after`, in the type the
    /// frontend sends, as filled values are. The user can't change a disabled field, so neither
    /// can a hook.
    pub(crate) async fn changed_state(
        &self,
        context: &Context,
        before: &FormState,
        after: &FormState,
    ) -> laravel::Result<Map<String, Value>> {
        let values = after.snapshot();
        let mut changes = Map::new();

        for field in self.fields() {
            let Some(value) = get_path(&values, field.state_path()) else {
                continue;
            };
            let value = field.hydrate(value.clone());

            if value != field.hydrate(before.get(field.state_path()))
                && !self.path_disabled(context, field.state_path(), after).await?
            {
                changes.insert(field.state_path().to_owned(), value);
            }
        }

        Ok(changes)
    }

    /// The form's values as the browser holds them: each field's, by state path.
    pub(crate) fn flat(&self, state: &FormState) -> Map<String, Value> {
        self.fields()
            .into_iter()
            .map(|field| (field.state_path().to_owned(), state.get(field.state_path())))
            .collect()
    }

    pub(crate) fn props(&self, state: &FormState) -> Value {
        json!({
            "state": self.flat(state),
            "submitLabel": self.submit_label,
        })
    }

    /// Validates `state` and passes the enabled, visible fields' values to the submit handler.
    /// Returns the validation messages by state path, or `None` once the handler ran.
    pub(crate) async fn handle_submit(
        &self,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Option<Map<String, Value>>> {
        let mut invalid = Map::new();
        let mut values = Map::new();

        for field in self.fields() {
            let resolved = field.resolve(context, state).await?;

            if resolved.disabled || resolved.hidden {
                continue;
            }

            let value = state.get(field.state_path());

            match field.validate(context, &value, state, &resolved).await? {
                Some(message) => {
                    invalid.insert(field.state_path().to_owned(), Value::String(message));
                }
                None => set_path(&mut values, field.state_path(), field.dehydrate(value)),
            }
        }

        if !invalid.is_empty() {
            return Ok(Some(invalid));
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
        Component(Inner::Form(form))
    }
}

/// The absolute key `absolute_key` without the form's key `form` before it.
fn relative<'a>(absolute_key: &'a str, form: &str) -> &'a str {
    absolute_key
        .strip_prefix(form)
        .and_then(|rest| rest.strip_prefix('.'))
        .unwrap_or(absolute_key)
}
