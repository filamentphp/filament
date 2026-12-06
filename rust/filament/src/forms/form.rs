use std::collections::BTreeSet;
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use super::{CallbackFuture, Field, FormState};
use crate::Context;
use crate::schema::{Component, Inner};

type FillFn = Arc<dyn Fn(Context) -> CallbackFuture<Value> + Send + Sync>;
type SubmitFn = Arc<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<()> + Send + Sync>;

/// A form in a page's schema. Its panel serves a route that validates the fields' values and
/// passes them to [`Form::submit`].
#[derive(Clone)]
pub struct Form {
    pub(crate) key: String,
    pub(crate) schema: Vec<Component>,
    submit_label: String,
    fill: Option<FillFn>,
    submit: Option<SubmitFn>,
}

impl Form {
    /// Creates a form. `key` tells the page's forms apart in their URLs, and addresses the
    /// methods of the components inside it, such as `settings.city`.
    #[must_use]
    pub fn make(key: impl Into<String>) -> Self {
        Self {
            key: key.into(),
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
    /// fields, such as a struct with a field for each one, and so does [`Context::state`],
    /// without disabled and hidden fields. The page then reloads with the form's values.
    ///
    /// An empty text input and an empty select submit `null`, so their fields in `T` need an
    /// `Option` unless they're required. A disabled field isn't submitted, so its field in `T`
    /// needs `#[serde(default)]` or an `Option`, and so does a field that can be hidden. Otherwise the request fails with a `500`.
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

    /// The keys of the components inside the form: its fields' names and custom components'
    /// keys.
    pub(crate) fn keys(&self) -> Vec<&str> {
        fn collect<'a>(components: &'a [Component], keys: &mut Vec<&'a str>) {
            for component in components {
                match &component.0 {
                    Inner::Field(field) => keys.push(field.name()),
                    Inner::Node { key, schema, .. } => {
                        keys.extend(key.as_deref());
                        collect(schema, keys);
                    }
                    Inner::Form(_) => {}
                }
            }
        }

        let mut keys = Vec::new();
        collect(&self.schema, &mut keys);
        keys
    }

    /// The keys of the custom components inside the form, each with whether it has methods.
    fn custom_keys(&self) -> Vec<(&str, bool)> {
        fn collect<'a>(components: &'a [Component], keys: &mut Vec<(&'a str, bool)>) {
            for component in components {
                if let Inner::Node {
                    key, schema, methods, ..
                } = &component.0
                {
                    keys.extend(key.as_deref().map(|key| (key, !methods.is_empty())));
                    collect(schema, keys);
                }
            }
        }

        let mut keys = Vec::new();
        collect(&self.schema, &mut keys);
        keys
    }

    /// What's wrong with the setup of the form and its fields, each with its location, such as
    /// `field "owner": ...`.
    pub(crate) fn problems(&self) -> Vec<String> {
        let fields = self.fields();
        let keys = self.keys();
        let mut seen = BTreeSet::new();
        let mut problems = Vec::new();

        for field in &fields {
            let name = field.name();

            if !seen.insert(name) {
                problems.push(format!("field \"{name}\": another field in the form has the same name"));
            }

            for problem in field.problems(&keys) {
                problems.push(format!("field \"{name}\": {problem}"));
            }
        }

        // A partial render finds components by key, so a custom component can't share a field's.
        let mut reported = BTreeSet::new();

        for (key, callable) in self.custom_keys() {
            // Two callable components at one address get the page's address check instead.
            let clashes = fields
                .iter()
                .any(|field| field.name() == key && (!callable || field.methods().is_empty()));

            if clashes && reported.insert(key) {
                problems.push(format!("component \"{key}\": a field in the form has the same name"));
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
        let values = self
            .fields()
            .into_iter()
            .map(|field| {
                let value = match filled.get(field.name()) {
                    Some(value) => field.hydrate(value.clone()),
                    None => field.default(),
                };
                (field.name().to_owned(), value)
            })
            .collect();

        Ok(FormState::new(values))
    }

    /// The values that validation and callbacks see for a submission: each enabled field's
    /// submitted value or default, and each disabled field's initial value, since the user can't
    /// change it. Keys that aren't fields are dropped. Whether a field is disabled is worked out
    /// from the submitted values.
    pub(crate) async fn submitted_state(
        &self,
        context: &Context,
        input: &Map<String, Value>,
    ) -> laravel::Result<FormState> {
        let fields = self.fields();
        let submitted = FormState::new(
            fields
                .iter()
                .map(|field| {
                    let value = input.get(field.name()).cloned().unwrap_or_else(|| field.default());
                    (field.name().to_owned(), value)
                })
                .collect(),
        );
        let mut disabled: Vec<&str> = Vec::new();
        let mut initial = None;

        // Resetting a disabled field can disable another, whose callback read the value the
        // browser sent, so this repeats until no more fields are disabled.
        loop {
            let mut newly = Vec::new();

            for field in &fields {
                if !disabled.contains(&field.name()) && field.is_disabled(context, &submitted).await? {
                    newly.push(field.name());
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

            let Some(field) = fields.iter().find(|field| field.name() == name) else {
                continue;
            };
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

        Ok(())
    }

    /// The values in `after` that the browser should set: those of the form's fields that
    /// differ from `before` and aren't disabled for `after`, whose value submitting keeps, in the type the frontend sends, as
    /// filled values are. The user can't change a disabled field, so neither can a method.
    pub(crate) async fn changed_state(
        &self,
        context: &Context,
        before: &FormState,
        after: &FormState,
    ) -> laravel::Result<Map<String, Value>> {
        let values = after.snapshot();
        let mut changes = Map::new();

        for field in self.fields() {
            let Some(value) = values.get(field.name()) else {
                continue;
            };
            let value = field.hydrate(value.clone());

            if value != field.hydrate(before.get(field.name())) && !field.is_disabled(context, after).await? {
                changes.insert(field.name().to_owned(), value);
            }
        }

        Ok(changes)
    }

    pub(crate) fn props(&self, action: &str, state: &FormState) -> Value {
        json!({
            "action": action,
            "schemaKey": self.key,
            "state": state.snapshot(),
            "submitLabel": self.submit_label,
        })
    }

    /// Validates submitted values and passes the enabled fields' values to the submit handler.
    pub(crate) async fn handle_submit(&self, context: Context, input: &Map<String, Value>) -> laravel::Result<()> {
        let state = self.submitted_state(&context, input).await?;
        let mut invalid = InvalidInput::new();
        let mut values = Map::new();

        for field in self.fields() {
            let resolved = field.resolve(&context, &state).await?;

            if resolved.disabled || resolved.hidden {
                continue;
            }

            let value = state.get(field.name());

            match field.validate(&context, &value, &state, &resolved).await? {
                Some(message) => {
                    invalid.add(field.name(), message);
                }
                None => {
                    values.insert(field.name().to_owned(), field.dehydrate(value));
                }
            }
        }

        if !invalid.is_empty() {
            return Err(invalid.into());
        }

        match &self.submit {
            Some(submit) => submit(context.with_state(values.clone()), values).await,
            None => Ok(()),
        }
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
