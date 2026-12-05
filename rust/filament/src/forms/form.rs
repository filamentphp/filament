use std::future::Future;
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use super::{BoxFuture, Field, FormState, SelectOption};
use crate::schema::{Component, Inner};

type FillFn = Arc<dyn Fn() -> BoxFuture<Value> + Send + Sync>;
type SubmitFn = Arc<dyn Fn(Map<String, Value>) -> BoxFuture<()> + Send + Sync>;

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
    /// attributes. Fields without a value here use their defaults.
    ///
    /// # Panics
    ///
    /// The returned future panics when its value doesn't serialize to a JSON object.
    #[must_use]
    pub fn fill_using<T, F, Fut>(mut self, fill: F) -> Self
    where
        T: Serialize,
        F: Fn() -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    {
        self.fill = Some(Arc::new(move || {
            let future = fill();
            Box::pin(async move {
                let value = future.await?;
                Ok(serde_json::to_value(value).expect("form values serialize to JSON"))
            })
        }));
        self
    }

    /// Handles a valid submission. `T` receives the values of the form's fields, such as a
    /// struct with a field for each one. The page then reloads with the form's values.
    #[must_use]
    pub fn submit<T, F, Fut>(mut self, submit: F) -> Self
    where
        T: DeserializeOwned + Send + 'static,
        F: Fn(T) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        let submit = Arc::new(submit);
        self.submit = Some(Arc::new(move |values| {
            let submit = submit.clone();
            Box::pin(async move {
                let input = serde_json::from_value(Value::Object(values)).map_err(|error| {
                    InvalidInput::new().with("form", format!("The form's values don't fit: {error}"))
                })?;
                submit(input).await
            })
        }));
        self
    }

    fn fields(&self) -> Vec<&Field> {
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
    pub(crate) async fn initial_state(&self) -> laravel::Result<FormState> {
        let filled = match &self.fill {
            Some(fill) => fill().await?,
            None => Value::Null,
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

    pub(crate) fn props(&self, action: &str, state: &FormState) -> Value {
        json!({
            "action": action,
            "optionsUrl": format!("{action}/options"),
            "state": &*state.0,
            "submitLabel": self.submit_label,
        })
    }

    /// Validates submitted values and passes the fields' values to the submit handler.
    pub(crate) async fn handle_submit(&self, input: &Map<String, Value>) -> laravel::Result<()> {
        let state = FormState(Arc::new(input.clone()));
        let mut invalid = InvalidInput::new();
        let mut values = Map::new();

        for field in self.fields() {
            if field.is_disabled() {
                continue;
            }

            let value = input.get(field.name()).cloned().unwrap_or_else(|| field.default());

            match field.validate(&value, &state).await? {
                Some(message) => {
                    invalid.add(field.name(), message);
                }
                None => {
                    values.insert(field.name().to_owned(), value);
                }
            }
        }

        if !invalid.errors().is_empty() {
            return Err(invalid.into());
        }

        match &self.submit {
            Some(submit) => submit(values).await,
            None => Ok(()),
        }
    }

    /// The options of the select `name`: the ones matching `search` for a select that searches
    /// the server, otherwise its options for the current values.
    pub(crate) async fn options(
        &self,
        name: &str,
        search: Option<String>,
        state: FormState,
    ) -> laravel::Result<Option<Vec<SelectOption>>> {
        let Some(Field::Select(select)) = self.field(name) else {
            return Ok(None);
        };

        match (search, &select.search) {
            (Some(search), Some(search_using)) => Ok(Some(search_using(state, search).await?)),
            _ => Ok(Some(select.resolve_options(&state).await?)),
        }
    }
}

impl From<Form> for Component {
    fn from(form: Form) -> Self {
        Component(Inner::Form(form))
    }
}
