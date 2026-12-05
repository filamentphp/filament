use std::collections::BTreeSet;
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use super::{CallbackFuture, Field, FormState, SelectOption};
use crate::Context;
use crate::schema::{Component, Inner};

type FillFn = Arc<dyn Fn(Context) -> CallbackFuture<Value> + Send + Sync>;
type SubmitFn = Arc<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<()> + Send + Sync>;

/// A form in a page's schema. Its panel serves a route that validates the fields' values and
/// passes them to [`Form::submit`], and a route that loads select options.
#[derive(Clone)]
pub struct Form {
    pub(crate) key: String,
    pub(crate) schema: Vec<Component>,
    submit_label: String,
    fill: Option<FillFn>,
    submit: Option<SubmitFn>,
}

impl Form {
    /// Creates a form. `key` tells the page's forms apart in their URLs.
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

    /// Handles a valid submission. `T` receives the values of the form's enabled fields, such as
    /// a struct with a field for each one. The page then reloads with the form's values.
    ///
    /// An empty text input and an empty select submit `null`, so their fields in `T` need an
    /// `Option` unless they're required. A disabled field isn't submitted, so its field in `T`
    /// needs `#[serde(default)]` or an `Option`. Otherwise the request fails with a `500`.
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

    fn field(&self, name: &str) -> Option<&Field> {
        self.fields().into_iter().find(|field| field.name() == name)
    }

    /// What's wrong with the setup of the form and its fields, each with its location, such as
    /// `field "owner": ...`.
    pub(crate) fn problems(&self) -> Vec<String> {
        let fields = self.fields();
        let names: Vec<&str> = fields.iter().map(|field| field.name()).collect();
        let mut seen = BTreeSet::new();
        let mut problems = Vec::new();

        for field in &fields {
            let name = field.name();

            if !seen.insert(name) {
                problems.push(format!("field \"{name}\": another field in the form has the same name"));
            }

            for problem in field.problems(&names) {
                problems.push(format!("field \"{name}\": {problem}"));
            }
        }

        problems
    }

    /// The form's initial values: each field's default, replaced by any filled value.
    pub(crate) async fn initial_state(&self, context: &Context) -> laravel::Result<FormState> {
        let filled = match &self.fill {
            Some(fill) => match fill(context.clone()).await? {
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

        Ok(FormState(Arc::new(values)))
    }

    /// The values that validation and callbacks see for a submission: each enabled field's
    /// submitted value or default, and each disabled field's initial value, since the user can't
    /// change it. Keys that aren't fields are dropped.
    async fn submitted_state(&self, context: &Context, input: &Map<String, Value>) -> laravel::Result<FormState> {
        let fields = self.fields();
        let initial = if fields.iter().any(|field| field.is_disabled()) {
            Some(self.initial_state(context).await?)
        } else {
            None
        };
        let values = fields
            .into_iter()
            .map(|field| {
                let value = match &initial {
                    Some(initial) if field.is_disabled() => initial.get(field.name()).clone(),
                    _ => input.get(field.name()).cloned().unwrap_or_else(|| field.default()),
                };
                (field.name().to_owned(), value)
            })
            .collect();

        Ok(FormState(Arc::new(values)))
    }

    pub(crate) fn props(&self, action: &str, state: &FormState) -> Value {
        json!({
            "action": action,
            "optionsUrl": format!("{action}/options"),
            "state": &*state.0,
            "submitLabel": self.submit_label,
        })
    }

    /// Validates submitted values and passes the enabled fields' values to the submit handler.
    pub(crate) async fn handle_submit(&self, context: Context, input: &Map<String, Value>) -> laravel::Result<()> {
        let state = self.submitted_state(&context, input).await?;
        let mut invalid = InvalidInput::new();
        let mut values = Map::new();

        for field in self.fields() {
            if field.is_disabled() {
                continue;
            }

            let value = state.get(field.name()).clone();

            match field.validate(&context, &value, &state).await? {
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
            Some(submit) => submit(context, values).await,
            None => Ok(()),
        }
    }

    /// The options of the select `name` for the submitted values `input`: the ones matching
    /// `search` for a select that searches the server, otherwise its options for those values.
    pub(crate) async fn options(
        &self,
        context: &Context,
        name: &str,
        search: Option<String>,
        input: &Map<String, Value>,
    ) -> laravel::Result<Option<Vec<SelectOption>>> {
        let Some(Field::Select(select)) = self.field(name) else {
            return Ok(None);
        };
        let state = self.submitted_state(context, input).await?;

        match (search, &select.search) {
            (Some(search), Some(search_using)) => Ok(Some(search_using(context.clone(), state, search).await?)),
            _ => Ok(Some(select.resolve_options(context, &state).await?)),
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
