use std::collections::BTreeSet;
use std::future::Future;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Map, Value, json};

use super::{BoxFuture, Field, FormState, non_empty};
use crate::Context;
use crate::schema::{Component, Inner};

type OptionsFn = Arc<dyn Fn(Context, FormState) -> BoxFuture<Vec<SelectOption>> + Send + Sync>;
type SearchFn = Arc<dyn Fn(Context, FormState, String) -> BoxFuture<Vec<SelectOption>> + Send + Sync>;
type LabelFn = Arc<dyn Fn(Context, FormState, String) -> BoxFuture<Option<String>> + Send + Sync>;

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
        F: Fn(Context, FormState) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.options_using = Some(Arc::new(move |context, state| Box::pin(options(context, state))));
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
        F: Fn(Context, FormState, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.searchable = true;
        self.search = Some(Arc::new(move |context, state, query| {
            Box::pin(search(context, state, query))
        }));
        self
    }

    /// Finds the label of a chosen value of a select that searches the server, such as its saved
    /// value. `None` means the value is invalid, so this callback is the select's validation: it
    /// must only accept the values that [`Select::search_using`] can return to this user.
    #[must_use]
    pub fn option_label_using<F, Fut>(mut self, label: F) -> Self
    where
        F: Fn(Context, FormState, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
    {
        self.option_label = Some(Arc::new(move |context, state, value| {
            Box::pin(label(context, state, value))
        }));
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
        self.default = non_empty(value.into());
        self
    }

    /// Sets the text shown when nothing is chosen.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<String>) -> Self {
        self.placeholder = non_empty(placeholder.into());
        self
    }

    /// Sets the text shown under the select.
    #[must_use]
    pub fn helper_text(mut self, text: impl Into<String>) -> Self {
        self.helper_text = non_empty(text.into());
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

    /// Why the select can't work as configured, checked when its panel registers.
    pub(crate) fn misconfiguration(&self) -> Option<String> {
        match (&self.search, &self.option_label) {
            (Some(_), None) => Some(format!(
                "The select `{}` searches the server, so it needs `option_label_using()`.",
                self.name
            )),
            (None, Some(_)) => Some(format!(
                "The select `{}` has `option_label_using()` without `search_using()`, which is the only kind of select that uses it.",
                self.name
            )),
            _ => None,
        }
    }

    pub(super) async fn resolve_options(
        &self,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Vec<SelectOption>> {
        match &self.options_using {
            Some(options) => options(context.clone(), state.clone()).await,
            None => Ok(self.options.clone()),
        }
    }

    /// The options the page shows: none for a select that searches the server, since they come
    /// from each search.
    async fn loaded_options(&self, context: &Context, state: &FormState) -> laravel::Result<Vec<SelectOption>> {
        if self.search.is_some() {
            return Ok(Vec::new());
        }

        self.resolve_options(context, state).await
    }

    pub(super) fn values(value: &Value) -> Vec<&str> {
        match value {
            Value::String(value) if !value.is_empty() => vec![value],
            Value::Array(values) => values.iter().filter_map(Value::as_str).collect(),
            _ => Vec::new(),
        }
    }

    /// The label of a chosen value: from [`Select::option_label_using`] for a select that searches
    /// the server, otherwise from its enabled options. `None` means the value is invalid.
    async fn option_label(
        &self,
        context: &Context,
        value: &str,
        options: &[SelectOption],
        state: &FormState,
    ) -> laravel::Result<Option<String>> {
        match (&self.search, &self.option_label) {
            (Some(_), Some(label)) => label(context.clone(), state.clone(), value.to_owned()).await,
            _ => Ok(options
                .iter()
                .find(|option| option.value == value && !option.disabled)
                .map(|option| option.label.clone())),
        }
    }

    pub(super) async fn validate(
        &self,
        context: &Context,
        value: &Value,
        state: &FormState,
    ) -> laravel::Result<Option<String>> {
        let label = self.label.to_lowercase();
        let invalid = || Ok(Some(format!("The selected {label} is invalid.")));
        let shape_fits = if self.multiple {
            value
                .as_array()
                .is_some_and(|values| values.iter().all(Value::is_string))
        } else {
            value.is_null() || value.is_string()
        };

        if !shape_fits {
            return invalid();
        }

        let values = Self::values(value);

        if values.is_empty() {
            return Ok(self.required.then(|| format!("The {label} field is required.")));
        }

        // Checking duplicates first, and stopping at the first invalid value, keeps a long list
        // from running a label lookup for each item.
        let unique: BTreeSet<&str> = values.iter().copied().collect();

        if unique.len() != values.len() {
            return invalid();
        }

        let options = self.loaded_options(context, state).await?;

        for value in values {
            if self.option_label(context, value, &options, state).await?.is_none() {
                return invalid();
            }
        }

        Ok(None)
    }

    pub(super) async fn props(&self, context: &Context, state: &FormState) -> laravel::Result<Value> {
        let options = self.loaded_options(context, state).await?;
        let mut option_labels = Map::new();

        for value in Self::values(state.get(&self.name)) {
            if let Some(label) = self.option_label(context, value, &options, state).await? {
                option_labels.insert(value.to_owned(), Value::String(label));
            }
        }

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
