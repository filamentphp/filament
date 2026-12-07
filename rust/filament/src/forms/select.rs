use std::collections::{BTreeMap, BTreeSet};
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::{BoxFuture, CallbackFuture, Field, FieldBase, Prop, ResolvedField, non_empty};
use crate::Context;
use crate::schema::Method;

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

    /// The value the form submits for the option.
    #[must_use]
    pub fn value(&self) -> &str {
        &self.value
    }

    /// The label the user sees.
    #[must_use]
    pub fn label(&self) -> &str {
        &self.label
    }

    /// Whether the user can't choose the option.
    #[must_use]
    pub fn is_disabled(&self) -> bool {
        self.disabled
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
/// user types. Options that depend on another field follow it when that field is
/// [`live()`](Select::live).
#[derive(Clone)]
pub struct Select {
    pub(super) field: FieldBase,
    pub(super) default: Prop<Option<String>>,
    pub(super) placeholder: Prop<Option<String>>,
    pub(super) multiple: Prop<bool>,
    pub(super) searchable: Prop<bool>,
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
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            field: FieldBase::new("select", name),
            default: Prop::fixed(None),
            placeholder: Prop::fixed(None),
            multiple: Prop::fixed(false),
            searchable: Prop::fixed(false),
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

    /// Loads the options from the [`Context`] each time the form renders, including after a
    /// [`live()`](Select::live) field changes, so make each field it reads live. A submitted
    /// value must be one of them.
    ///
    /// Read the values from [`Context::state`]. After the page loads, they come from the browser
    /// unvalidated, so authorize with [`Context::request`] before querying with them.
    #[must_use]
    pub fn options_using<F, Fut>(mut self, options: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.options_using = Some(Arc::new(move |context| Box::pin(options(context))));
        self
    }

    /// Lets the user filter the options by typing.
    #[must_use]
    pub fn searchable(mut self) -> Self {
        self.searchable = Prop::fixed(true);
        self
    }

    /// Lets the user filter the options by typing when `searchable` returns `true`, from the
    /// [`Context`] each time the form renders. A select that searches the server always does.
    #[must_use]
    pub fn searchable_using<F, Fut>(mut self, searchable: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
    {
        self.searchable = Prop::using(searchable);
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
        self.multiple = Prop::fixed(true);
        self
    }

    /// Lets the user choose several options when `multiple` returns `true`, from the
    /// [`Context`] each time the form renders, validates and fills, such as for some users
    /// only. A value of the other shape becomes this one: a list keeps its first value, and a
    /// value becomes a list of it.
    #[must_use]
    pub fn multiple_using<F, Fut>(mut self, multiple: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
    {
        self.multiple = Prop::using(multiple);
        self
    }

    /// Sets the value the select starts with when the form has none. A multiple select can't
    /// have one.
    #[must_use]
    pub fn default(mut self, value: impl Into<String>) -> Self {
        self.default = Prop::fixed(non_empty(value.into()));
        self
    }

    /// Works out the value the select starts with when the form has none from the
    /// [`Context`], such as from the user's settings. An empty text chooses none, and a
    /// multiple select ignores it.
    #[must_use]
    pub fn default_using<F, Fut>(mut self, value: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.default = Prop::using_map(value, non_empty);
        self
    }

    /// Sets the text shown when nothing is chosen.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<String>) -> Self {
        self.placeholder = Prop::fixed(non_empty(placeholder.into()));
        self
    }

    /// Works out the text shown when nothing is chosen from the [`Context`] each time the form
    /// renders. An empty text shows none.
    #[must_use]
    pub fn placeholder_using<F, Fut>(mut self, placeholder: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.placeholder = Prop::using_map(placeholder, non_empty);
        self
    }

    /// The options the page shows: none for a select that searches the server, since they come
    /// from each search.
    async fn loaded_options(&self, context: &Context) -> laravel::Result<Vec<SelectOption>> {
        if self.search.is_some() {
            return Ok(Vec::new());
        }

        match &self.options_using {
            Some(options) => options(context.with_state(context.state().snapshot())).await,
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

    /// The label of a chosen value: from [`Select::option_label_using`] for a select that searches
    /// the server, otherwise from its enabled options. `None` means the value is invalid.
    async fn option_label(
        &self,
        context: &Context,
        value: &str,
        options: &[SelectOption],
    ) -> laravel::Result<Option<String>> {
        match (&self.search, &self.option_label) {
            (Some(_), Some(label)) => label(context.with_state(context.state().snapshot()), value.to_owned()).await,
            _ => Ok(options
                .iter()
                .find(|option| option.value == value && !option.disabled)
                .map(|option| option.label.clone())),
        }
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
            .field("options", &self.options)
            .finish_non_exhaustive()
    }
}

impl Field for Select {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let options = self.loaded_options(context).await?;
            let mut option_labels = Map::new();

            // The browser decides which values the state holds, and each label may query the
            // database, so each value is looked up once, and only the first ones.
            let state = context.state().get(field.state_path());
            let mut values = Self::values(&state);
            let mut seen = BTreeSet::new();
            values.retain(|value| seen.insert(*value));

            for value in values.into_iter().take(MAX_LABELS) {
                if let Some(label) = self.option_label(context, value, &options).await? {
                    option_labels.insert(value.to_owned(), Value::String(label));
                }
            }

            Ok(json!({
                "placeholder": self.placeholder.resolve(context).await?,
                "multiple": self.multiple.resolve(context).await?,
                "searchable": self.search.is_some() || self.searchable.resolve(context).await?,
                "searchesServer": self.search.is_some(),
                "options": options,
                "optionLabels": option_labels,
            }))
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            if self.multiple.resolve(context).await? {
                return Ok(Value::Array(Vec::new()));
            }

            Ok(self.default.resolve(context).await?.map_or(Value::Null, Value::String))
        })
    }

    /// A filled number or boolean becomes the text the select submits for it, so a record's
    /// integer ID submits unchanged and finds its option's label, and a value of the other
    /// shape becomes this one's: a list keeps its first value, and a value becomes a list of
    /// it. Other shapes are left for validation to reject.
    fn browser_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let multiple = self.multiple.resolve(context).await?;

            Ok(match value {
                Value::Null if multiple => Value::Array(Vec::new()),
                Value::String(text) if multiple && text.is_empty() => Value::Array(Vec::new()),
                Value::Array(values) if multiple => Value::Array(values.into_iter().map(to_string).collect()),
                Value::Array(values) => values.into_iter().next().map_or(Value::Null, to_string),
                value if multiple => Value::Array(vec![to_string(value)]),
                value => to_string(value),
            })
        })
    }

    /// A multiple select the browser still holds as `null` submits an empty list.
    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(match value {
                Value::Null if self.multiple.resolve(context).await? => Value::Array(Vec::new()),
                value => value,
            })
        })
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let invalid = || Ok(Some(format!("The selected {} is invalid.", field.validation_label())));
            // A multiple select the browser still holds as `null`, such as when the field that
            // makes it multiple isn't live, is empty.
            let shape_fits = if self.multiple.resolve(context).await? {
                value.is_null()
                    || value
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
                return Ok(field.required_error(&Value::Null));
            }

            // Checking duplicates first, and stopping at the first invalid value, keeps a long
            // list from running a label lookup for each item.
            let unique: BTreeSet<&str> = values.iter().copied().collect();

            if unique.len() != values.len() {
                return invalid();
            }

            // Each label from `option_label_using()` may query the database, so a select that
            // searches the server accepts at most as many values as it labels when it renders.
            if self.search.is_some() && values.len() > MAX_LABELS {
                return Ok(Some(format!(
                    "The {} field must not have more than {MAX_LABELS} items.",
                    field.validation_label()
                )));
            }

            let options = self.loaded_options(context).await?;

            for value in values {
                if self.option_label(context, value, &options).await?.is_none() {
                    return invalid();
                }
            }

            Ok(None)
        })
    }

    /// What the select's React component calls: `search`, for a select with
    /// [`Select::search_using`], which takes `{ "search": "..." }`.
    fn methods(&self) -> BTreeMap<String, Method> {
        #[derive(Deserialize)]
        struct Search {
            search: Option<String>,
        }

        let mut methods = BTreeMap::new();

        if let Some(search_using) = self.search.clone() {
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

    fn problems(&self) -> Vec<String> {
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

        if self.multiple.value() == Some(&true) && self.default.value().is_some_and(Option::is_some) {
            problems.push("it has default(), which a multiple select doesn't support".to_owned());
        }

        problems
    }
}

/// The most chosen values a select looks up labels for when it renders, and the most a select
/// that searches the server accepts.
const MAX_LABELS: usize = 100;

/// A number or boolean as the string a select submits for it.
fn to_string(value: Value) -> Value {
    match value {
        Value::Number(number) => Value::String(number.to_string()),
        Value::Bool(boolean) => Value::String(boolean.to_string()),
        value => value,
    }
}
