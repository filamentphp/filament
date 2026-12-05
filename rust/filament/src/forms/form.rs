use std::future::Future;
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use super::{BoxFuture, Field, FormState, SelectOption};
use crate::Context;
use crate::schema::{Component, Inner};

type FillFn = Arc<dyn Fn(Context) -> BoxFuture<Value> + Send + Sync>;
type SubmitFn = Arc<dyn Fn(Context, Map<String, Value>) -> BoxFuture<()> + Send + Sync>;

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
    /// field. Fields without a value here use their defaults.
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
        T: DeserializeOwned + Send + 'static,
        F: Fn(Context, T) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        let submit = Arc::new(submit);
        self.submit = Some(Arc::new(move |context, values| {
            let submit = submit.clone();
            Box::pin(async move {
                let input = serde_json::from_value(Value::Object(values)).map_err(|error| {
                    // The handler's type doesn't match the fields: a bug in the app, not invalid input.
                    laravel::Error::msg(format!(
                        "The form's values don't fit its submit handler's type: {error}"
                    ))
                })?;
                submit(context, input).await
            })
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
                let value = filled.get(field.name()).cloned().unwrap_or_else(|| field.default());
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

        if !invalid.errors().is_empty() {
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

impl From<Form> for Component {
    fn from(form: Form) -> Self {
        Component(Inner::Form(form))
    }
}

#[cfg(test)]
mod tests {
    use std::sync::Mutex;
    use std::sync::atomic::{AtomicUsize, Ordering};

    use laravel::http::Request;
    use serde_json::{Map, Value, json};

    use super::*;
    use crate::forms::Select;

    fn context() -> Context {
        Context::new(Request::from_http(http::Request::new(axum::body::Body::empty())))
    }

    fn object(value: Value) -> Map<String, Value> {
        match value {
            Value::Object(map) => map,
            _ => unreachable!(),
        }
    }

    #[tokio::test]
    async fn a_disabled_field_keeps_its_filled_value_and_unknown_keys_are_dropped() {
        let submitted = Arc::new(Mutex::new(None));
        let saved = submitted.clone();
        let form = Form::make("settings")
            .fill_using(|_| async { Ok(json!({ "country": "fr" })) })
            .submit(move |_, values: Value| {
                *saved.lock().unwrap() = Some(values);
                async { Ok(()) }
            })
            .schema([
                Select::make("country")
                    .options([("fr", "France"), ("us", "United States")])
                    .disabled(),
                Select::make("city")
                    .depends_on("country")
                    .options_using(|_, state: FormState| async move {
                        Ok(match state.get_str("country") {
                            Some("fr") => vec![SelectOption::new("Paris", "Paris")],
                            _ => vec![SelectOption::new("New York", "New York")],
                        })
                    }),
            ]);

        // The city is checked against the filled country, not the one the request claims.
        let forged = object(json!({ "country": "us", "city": "New York" }));
        assert!(form.handle_submit(context(), &forged).await.is_err());
        assert!(submitted.lock().unwrap().is_none());

        let options = form.options(&context(), "city", None, &forged).await.unwrap().unwrap();
        assert_eq!(options, vec![SelectOption::new("Paris", "Paris")]);

        let valid = object(json!({ "country": "us", "city": "Paris", "is_admin": true }));
        form.handle_submit(context(), &valid).await.unwrap();
        assert_eq!(*submitted.lock().unwrap(), Some(json!({ "city": "Paris" })));
    }

    #[tokio::test]
    async fn only_a_select_that_searches_the_server_uses_its_label_callback() {
        let select = Select::make("status")
            .options([
                SelectOption::new("draft", "Draft"),
                SelectOption::new("archived", "Archived").disabled(),
            ])
            .option_label_using(|_, _, value: String| async move { Ok(Some(value)) });
        let state = FormState::default();

        assert!(select.misconfiguration().is_some());
        assert!(
            select
                .validate(&context(), &json!("draft"), &state)
                .await
                .unwrap()
                .is_none()
        );
        assert!(
            select
                .validate(&context(), &json!("archived"), &state)
                .await
                .unwrap()
                .is_some()
        );
        assert!(
            select
                .validate(&context(), &json!("other"), &state)
                .await
                .unwrap()
                .is_some()
        );
    }

    #[tokio::test]
    async fn a_multiple_select_stops_looking_up_labels_at_the_first_invalid_value() {
        let lookups = Arc::new(AtomicUsize::new(0));
        let counted = lookups.clone();
        let select = Select::make("owners")
            .multiple()
            .search_using(|_, _, _| async { Ok(Vec::new()) })
            .option_label_using(move |_, _, value: String| {
                counted.fetch_add(1, Ordering::SeqCst);
                async move { Ok((value != "nope").then(|| format!("Person {value}"))) }
            });
        let state = FormState::default();

        let duplicates = Value::Array(vec![json!("1"); 1000]);
        assert!(
            select
                .validate(&context(), &duplicates, &state)
                .await
                .unwrap()
                .is_some()
        );
        assert_eq!(lookups.load(Ordering::SeqCst), 0);

        let mut values = vec![json!("1"), json!("nope")];
        values.extend((2..1000).map(|id| json!(id.to_string())));
        assert!(
            select
                .validate(&context(), &Value::Array(values), &state)
                .await
                .unwrap()
                .is_some()
        );
        assert_eq!(lookups.load(Ordering::SeqCst), 2);

        assert!(
            select
                .validate(&context(), &json!(["1", "2"]), &state)
                .await
                .unwrap()
                .is_none()
        );
    }
}
