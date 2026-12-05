use std::collections::{BTreeMap, BTreeSet};
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde::de::IgnoredAny;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::{CallbackFuture, Field, FieldBase, FormState, non_empty, validation_attribute};
use crate::Context;
use crate::schema::{Component, Inner, Method};

type OptionsFn = Arc<dyn Fn(Context) -> CallbackFuture<Vec<SelectOption>> + Send + Sync>;
type SearchFn = Arc<dyn Fn(Context, String) -> CallbackFuture<Vec<SelectOption>> + Send + Sync>;
type LabelFn = Arc<dyn Fn(Context, String) -> CallbackFuture<Option<String>> + Send + Sync>;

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
#[derive(Clone)]
pub struct Select {
    pub(super) field: FieldBase,
    pub(super) default: Option<String>,
    pub(super) placeholder: Option<String>,
    pub(super) multiple: bool,
    pub(super) searchable: bool,
    pub(super) depends_on: Vec<String>,
    pub(super) options: Vec<SelectOption>,
    pub(super) options_using: Option<OptionsFn>,
    pub(super) search: Option<SearchFn>,
    pub(super) option_label: Option<LabelFn>,
}

field_builders!(Select);

impl Select {
    /// Creates a select for the form value `name`. Until [`Select::label`] sets one, its label
    /// comes from the name, so `owner_id` is labelled "Owner id".
    #[must_use]
    pub fn make(name: impl Into<String>) -> Self {
        Self {
            field: FieldBase::new(name.into()),
            default: None,
            placeholder: None,
            multiple: false,
            searchable: false,
            depends_on: Vec::new(),
            options: Vec::new(),
            options_using: None,
            search: None,
            option_label: None,
        }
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
    /// Read the values from [`Context::state`]. When the options reload, they come from the
    /// browser unvalidated, so authorize with [`Context::request`] before querying with them.
    #[must_use]
    pub fn options_using<F, Fut>(mut self, options: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.options_using = Some(Arc::new(move |context| Box::pin(options(context))));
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
    /// The search and [`Context::state`] come from the browser unvalidated, so authorize with
    /// [`Context::request`] before querying with them.
    #[must_use]
    pub fn search_using<F, Fut>(mut self, search: F) -> Self
    where
        F: Fn(Context, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.searchable = true;
        self.search = Some(Arc::new(move |context, query| Box::pin(search(context, query))));
        self
    }

    /// Finds the label of a chosen value of a select that searches the server, such as its saved
    /// value. `None` means the value is invalid, so this callback is the select's validation: it
    /// must only accept the values that [`Select::search_using`] can return to this user.
    #[must_use]
    pub fn option_label_using<F, Fut>(mut self, label: F) -> Self
    where
        F: Fn(Context, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
    {
        self.option_label = Some(Arc::new(move |context, value| Box::pin(label(context, value))));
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

    /// What the select's React component calls: `options`, which loads the options for the
    /// form's values when a field named in [`Select::depends_on`] changes, and `search`, for a
    /// select with [`Select::search_using`], which takes `{ "search": "..." }`.
    pub(super) fn methods(&self) -> BTreeMap<String, Method> {
        #[derive(Deserialize)]
        struct Search {
            search: Option<String>,
        }

        let select = Arc::new(self.clone());
        let mut methods = BTreeMap::new();
        let options = Arc::clone(&select);

        methods.insert(
            "options".to_owned(),
            Method::new(move |context: Context, _: IgnoredAny| {
                let select = Arc::clone(&options);

                async move { select.resolve_options(&context, context.state()).await }
            }),
        );

        if let Some(search_using) = select.search.clone() {
            methods.insert(
                "search".to_owned(),
                Method::new(move |context: Context, arguments: Search| {
                    let search_using = Arc::clone(&search_using);

                    async move {
                        let Some(search) = arguments.search else {
                            return Err(InvalidInput::new()
                                .with("arguments.search", "The search field is required.")
                                .into());
                        };

                        search_using(context, search).await
                    }
                }),
            );
        }

        methods
    }

    pub(super) async fn resolve_options(
        &self,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<Vec<SelectOption>> {
        match &self.options_using {
            Some(options) => options(context.with_state(state.snapshot())).await,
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
            (Some(_), Some(label)) => label(context.with_state(state.snapshot()), value.to_owned()).await,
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
        let label = validation_attribute(&self.field.label);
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
            return Ok(self.field.required.then(|| format!("The {label} field is required.")));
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

        let value = state.get(&self.field.name);

        for value in Self::values(&value) {
            if let Some(label) = self.option_label(context, value, &options, state).await? {
                option_labels.insert(value.to_owned(), Value::String(label));
            }
        }

        Ok(json!({
            "placeholder": self.placeholder,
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
            .field("field", &self.field)
            .field("default", &self.default)
            .field("placeholder", &self.placeholder)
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
