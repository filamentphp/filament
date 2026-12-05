use std::collections::BTreeSet;
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Map, Value, json};

use super::{CallbackFuture, Field, FormState, default_label, non_empty, validation_attribute};
use crate::Context;
use crate::schema::{Component, Inner};

type OptionsFn = Arc<dyn Fn(Context, FormState) -> CallbackFuture<Vec<SelectOption>> + Send + Sync>;
type SearchFn = Arc<dyn Fn(Context, FormState, String) -> CallbackFuture<Vec<SelectOption>> + Send + Sync>;
type LabelFn = Arc<dyn Fn(Context, FormState, String) -> CallbackFuture<Option<String>> + Send + Sync>;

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
#[expect(
    clippy::struct_excessive_bools,
    reason = "each flag is an independent option of the builder"
)]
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
    /// Creates a select for the form value `name`. Until [`Select::label`] sets one, its label
    /// comes from the name, so `owner_id` is labelled "Owner id".
    #[must_use]
    pub fn make(name: impl Into<String>) -> Self {
        let name = name.into();

        Self {
            label: default_label(&name),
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
    ///
    /// On the route that loads options, the state comes from the browser unvalidated, so
    /// authorize with the request in `Context` before querying with it.
    #[must_use]
    pub fn options_using<F, Fut>(mut self, options: F) -> Self
    where
        F: Fn(Context, FormState) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.options_using = Some(Arc::new(move |context, state| Box::pin(options(context, state))));
        self
    }

    /// Reloads the options when the field `name` of the same form changes. Browsers can't see
    /// what an [`Select::options_using`] callback reads, so call this once for each field it
    /// reads.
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
    ///
    /// The search and the state come from the browser unvalidated, so authorize with the request
    /// in `Context` before querying with them.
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

    /// Sets the value the select starts with when the form has none. A multiple select can't
    /// have one.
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

    /// What's wrong with the select's setup, given the names of its form's fields.
    pub(super) fn problems(&self, field_names: &[&str]) -> Vec<String> {
        let mut problems = Vec::new();

        match (&self.search, &self.option_label) {
            (Some(_), None) => problems.push(
                "it searches the server, so it needs option_label_using(), which labels and validates chosen values"
                    .to_owned(),
            ),
            (None, Some(_)) => problems.push(
                "it has option_label_using() without search_using(), which is the only kind of select that uses it"
                    .to_owned(),
            ),
            _ => {}
        }

        for name in &self.depends_on {
            if !field_names.contains(&name.as_str()) {
                problems.push(format!(
                    "depends_on() names \"{name}\", which isn't a field in the form"
                ));
            }
        }

        if self.multiple && self.default.is_some() {
            problems.push("it has default(), which a multiple select doesn't support".to_owned());
        }

        problems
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
        let label = validation_attribute(&self.label);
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

impl fmt::Debug for Select {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Select")
            .field("name", &self.name)
            .field("label", &self.label)
            .field("default", &self.default)
            .field("placeholder", &self.placeholder)
            .field("helper_text", &self.helper_text)
            .field("required", &self.required)
            .field("disabled", &self.disabled)
            .field("multiple", &self.multiple)
            .field("searchable", &self.searchable)
            .field("depends_on", &self.depends_on)
            .field("options", &self.options)
            .finish_non_exhaustive()
    }
}

impl From<Select> for Component {
    fn from(select: Select) -> Self {
        Component(Inner::Field(Field::Select(select)))
    }
}
