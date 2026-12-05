use std::collections::BTreeSet;
use std::future::Future;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Map, Value, json};

use super::{BoxFuture, Field, FormState};
use crate::schema::{Component, Inner};

type OptionsFn = Arc<dyn Fn(FormState) -> BoxFuture<Vec<SelectOption>> + Send + Sync>;
type SearchFn = Arc<dyn Fn(FormState, String) -> BoxFuture<Vec<SelectOption>> + Send + Sync>;
type LabelFn = Arc<dyn Fn(FormState, String) -> BoxFuture<Option<String>> + Send + Sync>;

/// One option of a [`Select`]: the value the form submits and the label the user sees.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct SelectOption {
    pub(super) value: String,
    pub(super) label: String,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub(super) disabled: bool,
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
    pub(super) name: String,
    pub(super) label: String,
    pub(super) default: Option<String>,
    pub(super) placeholder: Option<String>,
    pub(super) helper_text: Option<String>,
    pub(super) required: bool,
    pub(super) disabled: bool,
    pub(super) multiple: bool,
    pub(super) searchable: bool,
    pub(super) depends_on: Vec<String>,
    pub(super) options: Vec<SelectOption>,
    pub(super) options_using: Option<OptionsFn>,
    pub(super) search: Option<SearchFn>,
    pub(super) option_label: Option<LabelFn>,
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

    pub(super) async fn resolve_options(&self, state: &FormState) -> laravel::Result<Vec<SelectOption>> {
        match &self.options_using {
            Some(options) => options(state.clone()).await,
            None => Ok(self.options.clone()),
        }
    }

    pub(super) fn values(value: &Value) -> Vec<&str> {
        match value {
            Value::String(value) if !value.is_empty() => vec![value],
            Value::Array(values) => values.iter().filter_map(Value::as_str).collect(),
            _ => Vec::new(),
        }
    }

    /// Labels each chosen value, from the options or [`Select::option_label_using`]. Values
    /// without a label are invalid.
    pub(super) async fn labels(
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

    pub(super) async fn validate(&self, value: &Value, state: &FormState) -> laravel::Result<Option<String>> {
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

    pub(super) async fn props(&self, state: &FormState) -> laravel::Result<Value> {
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
