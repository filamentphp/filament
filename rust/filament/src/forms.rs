//! Forms: fields in a page's schema whose values the panel validates and submits.
//!
//! Callbacks receive the form's current values as a [`FormState`] argument instead of having
//! values injected, so a select's options can depend on another field.

use std::collections::BTreeSet;
use std::future::Future;
use std::pin::Pin;
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use crate::schema::{Component, Inner};

type BoxFuture<T> = Pin<Box<dyn Future<Output = laravel::Result<T>> + Send>>;
type FillFn = Arc<dyn Fn() -> BoxFuture<Value> + Send + Sync>;
type SubmitFn = Arc<dyn Fn(Map<String, Value>) -> BoxFuture<()> + Send + Sync>;
type OptionsFn = Arc<dyn Fn(FormState) -> BoxFuture<Vec<SelectOption>> + Send + Sync>;
type SearchFn = Arc<dyn Fn(FormState, String) -> BoxFuture<Vec<SelectOption>> + Send + Sync>;
type LabelFn = Arc<dyn Fn(FormState, String) -> BoxFuture<Option<String>> + Send + Sync>;

/// The values of a form's fields, as the user last sent them.
#[derive(Clone, Debug, Default)]
pub struct FormState(Arc<Map<String, Value>>);

impl FormState {
    /// The value of the field `name`, or `null` when the form has no such value.
    #[must_use]
    pub fn get(&self, name: &str) -> &Value {
        self.0.get(name).unwrap_or(&Value::Null)
    }

    /// The text value of the field `name`, or `None` when it's empty or not text.
    #[must_use]
    pub fn get_str(&self, name: &str) -> Option<&str> {
        self.get(name).as_str().filter(|value| !value.is_empty())
    }
}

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

#[derive(Clone)]
pub(crate) enum Field {
    TextInput(TextInput),
    Select(Select),
}

impl Field {
    pub(crate) fn name(&self) -> &str {
        match self {
            Field::TextInput(input) => &input.name,
            Field::Select(select) => &select.name,
        }
    }

    fn is_disabled(&self) -> bool {
        match self {
            Field::TextInput(input) => input.disabled,
            Field::Select(select) => select.disabled,
        }
    }

    fn default(&self) -> Value {
        match self {
            Field::TextInput(input) => Value::String(input.default.clone().unwrap_or_default()),
            Field::Select(select) if select.multiple => Value::Array(Vec::new()),
            Field::Select(select) => select.default.clone().map_or(Value::Null, Value::String),
        }
    }

    /// The validation message for `value`, or `None` when it's valid.
    async fn validate(&self, value: &Value, state: &FormState) -> laravel::Result<Option<String>> {
        match self {
            Field::TextInput(input) => Ok(input.validate(value)),
            Field::Select(select) => select.validate(value, state).await,
        }
    }

    pub(crate) async fn props(&self, state: &FormState) -> laravel::Result<(&'static str, Value)> {
        match self {
            Field::TextInput(input) => Ok(("text-input", input.props())),
            Field::Select(select) => Ok(("select", select.props(state).await?)),
        }
    }
}

/// A single-line text field.
#[derive(Clone)]
pub struct TextInput {
    name: String,
    label: String,
    kind: &'static str,
    default: Option<String>,
    placeholder: Option<String>,
    helper_text: Option<String>,
    prefix: Option<String>,
    suffix: Option<String>,
    required: bool,
    disabled: bool,
    max_length: Option<usize>,
}

impl TextInput {
    /// Creates a text input for the form value `name`, labelled with the name until
    /// [`TextInput::label`] sets one.
    #[must_use]
    pub fn make(name: impl Into<String>) -> Self {
        let name = name.into();

        Self {
            label: name.clone(),
            name,
            kind: "text",
            default: None,
            placeholder: None,
            helper_text: None,
            prefix: None,
            suffix: None,
            required: false,
            disabled: false,
            max_length: None,
        }
    }

    /// Sets the label shown above the input.
    #[must_use]
    pub fn label(mut self, label: impl Into<String>) -> Self {
        self.label = label.into();
        self
    }

    /// Accepts only email addresses, and shows the email keyboard on phones.
    #[must_use]
    pub fn email(mut self) -> Self {
        self.kind = "email";
        self
    }

    /// Sets the value the input starts with when the form has none.
    #[must_use]
    pub fn default(mut self, value: impl Into<String>) -> Self {
        self.default = Some(value.into());
        self
    }

    /// Sets the text shown in the empty input.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<String>) -> Self {
        self.placeholder = Some(placeholder.into());
        self
    }

    /// Sets the text shown under the input.
    #[must_use]
    pub fn helper_text(mut self, text: impl Into<String>) -> Self {
        self.helper_text = Some(text.into());
        self
    }

    /// Shows text before the input, such as `https://`.
    #[must_use]
    pub fn prefix(mut self, prefix: impl Into<String>) -> Self {
        self.prefix = Some(prefix.into());
        self
    }

    /// Shows text after the input, such as a unit.
    #[must_use]
    pub fn suffix(mut self, suffix: impl Into<String>) -> Self {
        self.suffix = Some(suffix.into());
        self
    }

    /// Requires a value.
    #[must_use]
    pub fn required(mut self) -> Self {
        self.required = true;
        self
    }

    /// Stops the user changing the value. The form doesn't submit it.
    #[must_use]
    pub fn disabled(mut self) -> Self {
        self.disabled = true;
        self
    }

    /// Limits the value to this many characters.
    #[must_use]
    pub fn max_length(mut self, length: usize) -> Self {
        self.max_length = Some(length);
        self
    }

    fn validate(&self, value: &Value) -> Option<String> {
        let label = self.label.to_lowercase();
        let Some(text) = value.as_str().or_else(|| value.is_null().then_some("")) else {
            return Some(format!("The {label} field must be a string."));
        };

        if text.trim().is_empty() {
            return self.required.then(|| format!("The {label} field is required."));
        }

        if let Some(max) = self.max_length.filter(|max| text.chars().count() > *max) {
            return Some(format!("The {label} field must not be greater than {max} characters."));
        }

        if self.kind == "email" && !is_email(text) {
            return Some(format!("The {label} field must be a valid email address."));
        }

        None
    }

    fn props(&self) -> Value {
        json!({
            "name": self.name,
            "label": self.label,
            "type": self.kind,
            "placeholder": self.placeholder,
            "helperText": self.helper_text,
            "prefix": self.prefix,
            "suffix": self.suffix,
            "required": self.required,
            "disabled": self.disabled,
            "maxLength": self.max_length,
        })
    }
}

fn is_email(text: &str) -> bool {
    let mut parts = text.split('@');
    matches!(
        (parts.next(), parts.next(), parts.next()),
        (Some(local), Some(domain), None)
            if !local.is_empty() && domain.contains('.') && !text.chars().any(char::is_whitespace)
    )
}

impl From<TextInput> for Component {
    fn from(input: TextInput) -> Self {
        Component(Inner::Field(Field::TextInput(input)))
    }
}

/// One option of a [`Select`]: the value the form submits and the label the user sees.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct SelectOption {
    value: String,
    label: String,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    disabled: bool,
}

impl SelectOption {
    /// Creates an option.
    #[must_use]
    pub fn new(value: impl Into<String>, label: impl Into<String>) -> Self {
        Self {
            value: value.into(),
            label: label.into(),
            disabled: false,
        }
    }

    /// Shows the option without letting the user choose it.
    #[must_use]
    pub fn disabled(mut self) -> Self {
        self.disabled = true;
        self
    }
}

impl<V: Into<String>, L: Into<String>> From<(V, L)> for SelectOption {
    fn from((value, label): (V, L)) -> Self {
        Self::new(value, label)
    }
}

/// A field for choosing one option, or several with [`Select::multiple`].
///
/// Options can be fixed, depend on other fields' values, or come from a server search as the
/// user types.
// Each flag is an independent option of the builder.
#[allow(clippy::struct_excessive_bools)]
#[derive(Clone)]
pub struct Select {
    name: String,
    label: String,
    default: Option<String>,
    placeholder: Option<String>,
    helper_text: Option<String>,
    required: bool,
    disabled: bool,
    multiple: bool,
    searchable: bool,
    depends_on: Vec<String>,
    options: Vec<SelectOption>,
    options_using: Option<OptionsFn>,
    search: Option<SearchFn>,
    option_label: Option<LabelFn>,
}

impl Select {
    /// Creates a select for the form value `name`, labelled with the name until
    /// [`Select::label`] sets one.
    #[must_use]
    pub fn make(name: impl Into<String>) -> Self {
        let name = name.into();

        Self {
            label: name.clone(),
            name,
            default: None,
            placeholder: None,
            helper_text: None,
            required: false,
            disabled: false,
            multiple: false,
            searchable: false,
            depends_on: Vec::new(),
            options: Vec::new(),
            options_using: None,
            search: None,
            option_label: None,
        }
    }

    /// Sets the label shown above the select.
    #[must_use]
    pub fn label(mut self, label: impl Into<String>) -> Self {
        self.label = label.into();
        self
    }

    /// Sets the fixed options, such as `[("draft", "Draft"), ("published", "Published")]`.
    #[must_use]
    pub fn options(mut self, options: impl IntoIterator<Item = impl Into<SelectOption>>) -> Self {
        self.options = options.into_iter().map(Into::into).collect();
        self
    }

    /// Loads the options from the form's current values each time the page renders and whenever
    /// a field named in [`Select::depends_on`] changes. A submitted value must be one of them.
    #[must_use]
    pub fn options_using<F, Fut>(mut self, options: F) -> Self
    where
        F: Fn(FormState) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.options_using = Some(Arc::new(move |state| Box::pin(options(state))));
        self
    }

    /// Reloads the options when the field `name` changes. Browsers can't see what an
    /// [`Select::options_using`] callback reads, so each dependency is named here.
    #[must_use]
    pub fn depends_on(mut self, name: impl Into<String>) -> Self {
        self.depends_on.push(name.into());
        self
    }

    /// Lets the user filter the options by typing.
    #[must_use]
    pub fn searchable(mut self) -> Self {
        self.searchable = true;
        self
    }

    /// Searches the server for options as the user types, such as records in a large table.
    /// Also set [`Select::option_label_using`], which labels and validates chosen values.
    #[must_use]
    pub fn search_using<F, Fut>(mut self, search: F) -> Self
    where
        F: Fn(FormState, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.searchable = true;
        self.search = Some(Arc::new(move |state, query| Box::pin(search(state, query))));
        self
    }

    /// Finds the label of a chosen value that isn't among the loaded options, such as the
    /// saved value of a select that searches the server. `None` means the value is invalid.
    #[must_use]
    pub fn option_label_using<F, Fut>(mut self, label: F) -> Self
    where
        F: Fn(FormState, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
    {
        self.option_label = Some(Arc::new(move |state, value| Box::pin(label(state, value))));
        self
    }

    /// Lets the user choose several options. The value becomes a list.
    #[must_use]
    pub fn multiple(mut self) -> Self {
        self.multiple = true;
        self
    }

    /// Sets the value the select starts with when the form has none.
    #[must_use]
    pub fn default(mut self, value: impl Into<String>) -> Self {
        self.default = Some(value.into());
        self
    }

    /// Sets the text shown when nothing is chosen.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<String>) -> Self {
        self.placeholder = Some(placeholder.into());
        self
    }

    /// Sets the text shown under the select.
    #[must_use]
    pub fn helper_text(mut self, text: impl Into<String>) -> Self {
        self.helper_text = Some(text.into());
        self
    }

    /// Requires a choice.
    #[must_use]
    pub fn required(mut self) -> Self {
        self.required = true;
        self
    }

    /// Stops the user changing the value. The form doesn't submit it.
    #[must_use]
    pub fn disabled(mut self) -> Self {
        self.disabled = true;
        self
    }

    async fn resolve_options(&self, state: &FormState) -> laravel::Result<Vec<SelectOption>> {
        match &self.options_using {
            Some(options) => options(state.clone()).await,
            None => Ok(self.options.clone()),
        }
    }

    fn values(value: &Value) -> Vec<&str> {
        match value {
            Value::String(value) if !value.is_empty() => vec![value],
            Value::Array(values) => values.iter().filter_map(Value::as_str).collect(),
            _ => Vec::new(),
        }
    }

    /// Labels each chosen value, from the options or [`Select::option_label_using`]. Values
    /// without a label are invalid.
    async fn labels(
        &self,
        values: &[&str],
        options: &[SelectOption],
        state: &FormState,
    ) -> laravel::Result<Vec<(String, Option<String>)>> {
        let mut labels = Vec::new();

        for value in values {
            let label = match options.iter().find(|option| option.value == *value && !option.disabled) {
                Some(option) => Some(option.label.clone()),
                None => match &self.option_label {
                    Some(label) => label(state.clone(), (*value).to_owned()).await?,
                    None => None,
                },
            };
            labels.push(((*value).to_owned(), label));
        }

        Ok(labels)
    }

    async fn validate(&self, value: &Value, state: &FormState) -> laravel::Result<Option<String>> {
        let label = self.label.to_lowercase();
        let shape_fits = if self.multiple {
            value
                .as_array()
                .is_some_and(|values| values.iter().all(Value::is_string))
        } else {
            value.is_null() || value.is_string()
        };

        if !shape_fits {
            return Ok(Some(format!("The selected {label} is invalid.")));
        }

        let values = Self::values(value);

        if values.is_empty() {
            return Ok(self.required.then(|| format!("The {label} field is required.")));
        }

        let unique: BTreeSet<&str> = values.iter().copied().collect();
        let options = if self.search.is_some() {
            Vec::new()
        } else {
            self.resolve_options(state).await?
        };
        let labels = self.labels(&values, &options, state).await?;

        if unique.len() != values.len() || labels.iter().any(|(_, label)| label.is_none()) {
            return Ok(Some(format!("The selected {label} is invalid.")));
        }

        Ok(None)
    }

    async fn props(&self, state: &FormState) -> laravel::Result<Value> {
        assert!(
            self.search.is_none() || self.option_label.is_some(),
            "the select `{}` searches the server, so it needs `option_label_using()`",
            self.name
        );

        let options = if self.search.is_some() {
            Vec::new()
        } else {
            self.resolve_options(state).await?
        };
        let values = Self::values(state.get(&self.name));
        let option_labels: Map<String, Value> = self
            .labels(&values, &options, state)
            .await?
            .into_iter()
            .filter_map(|(value, label)| Some((value, Value::String(label?))))
            .collect();

        Ok(json!({
            "name": self.name,
            "label": self.label,
            "placeholder": self.placeholder,
            "helperText": self.helper_text,
            "required": self.required,
            "disabled": self.disabled,
            "multiple": self.multiple,
            "searchable": self.searchable,
            "searchesServer": self.search.is_some(),
            "dependsOn": self.depends_on,
            "options": options,
            "optionLabels": option_labels,
        }))
    }
}

impl From<Select> for Component {
    fn from(select: Select) -> Self {
        Component(Inner::Field(Field::Select(select)))
    }
}

pub(crate) fn state_from(values: Map<String, Value>) -> FormState {
    FormState(Arc::new(values))
}
