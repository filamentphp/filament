use std::collections::{BTreeMap, BTreeSet, HashMap, HashSet};
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

use super::{BoxFuture, CallbackFuture, Field, FieldBase, ResolvedField, non_empty, to_text};
use crate::props::{Prop, Props};
use crate::schema::Method;
use crate::tree::SelectLookup;
use crate::{Context, HasLabel, Variants, VariantsOf};

type SearchFn = Arc<dyn Fn(Context, String) -> CallbackFuture<Vec<SelectOption>> + Send + Sync>;
type ResolveFn =
    Arc<dyn Fn(Context, Vec<String>) -> CallbackFuture<Vec<SelectOption>> + Send + Sync>;
type DisableOptionFn = Arc<dyn Fn(Context, String, String) -> CallbackFuture<bool> + Send + Sync>;

/// One option of a [`Select`]: the value the form submits and the label the user sees.
///
/// The value is text, a number, a `bool`, or a fieldless enum that serializes to one of them.
/// The browser holds it as text, such as `"true"`, and the select submits the value itself.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct SelectOption {
    pub(super) value: String,
    pub(super) label: String,
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub(super) disabled: bool,
    /// The value as JSON, which the select submits, or `null` for an option the browser sent,
    /// which submits its text.
    #[serde(skip)]
    submitted: Value,
}

impl SelectOption {
    /// Creates an option. `value` is text, a number, a `bool`, or a fieldless enum that
    /// serializes to one of them, which the select submits for it.
    ///
    /// # Panics
    ///
    /// When `value` serializes to anything else, such as `null`, a list or an object.
    #[must_use]
    pub fn new(value: impl Serialize, label: impl Into<String>) -> Self {
        let submitted = serde_json::to_value(value)
            .ok()
            .filter(|value| value.is_string() || value.is_number() || value.is_boolean())
            .expect("a select option's value serializes to text, a number or a bool");
        let Value::String(value) = to_text(submitted.clone()) else {
            unreachable!("text, numbers and bools convert to text")
        };

        Self {
            value,
            label: label.into(),
            disabled: false,
            submitted,
        }
    }

    /// Sets whether the option shows without letting the user choose it. The form rejects a
    /// disabled option.
    #[must_use]
    pub fn disabled(mut self, disabled: bool) -> Self {
        self.disabled = disabled;
        self
    }

    /// The option's value as the browser holds it: text, such as `"true"` for `true`.
    #[must_use]
    pub fn value(&self) -> &str {
        &self.value
    }

    /// The value the form submits for the option, as JSON.
    fn submitted(&self) -> Value {
        if self.submitted.is_null() {
            Value::String(self.value.clone())
        } else {
            self.submitted.clone()
        }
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

impl<V: Serialize, L: Into<String>> From<(V, L)> for SelectOption {
    fn from((value, label): (V, L)) -> Self {
        Self::new(value, label)
    }
}

/// A value with a label, such as an enum variant, is an option that submits it.
impl<T: HasLabel + Serialize> From<T> for SelectOption {
    fn from(value: T) -> Self {
        let label = value.label();

        Self::new(value, label)
    }
}

impl<O: Into<SelectOption>> From<Vec<O>> for Prop<Vec<SelectOption>> {
    fn from(options: Vec<O>) -> Self {
        Self::fixed(options.into_iter().map(Into::into).collect())
    }
}

impl<O: Into<SelectOption>, const N: usize> From<[O; N]> for Prop<Vec<SelectOption>> {
    fn from(options: [O; N]) -> Self {
        Self::fixed(options.into_iter().map(Into::into).collect())
    }
}

/// A slice, such as some of an enum's [`VARIANTS`](Variants::VARIANTS).
impl<O: Clone + Into<SelectOption>> From<&[O]> for Prop<Vec<SelectOption>> {
    fn from(options: &[O]) -> Self {
        Self::fixed(options.iter().cloned().map(Into::into).collect())
    }
}

/// Every variant of an enum, as `.options(Status)` passes the constant that
/// `#[derive(Variants)]` names like it.
impl<T: Variants + HasLabel + Serialize + Clone> From<VariantsOf<T>> for Prop<Vec<SelectOption>> {
    fn from(_: VariantsOf<T>) -> Self {
        T::VARIANTS.into()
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
    pub(super) default: Prop<String>,
    pub(super) placeholder: Prop<String>,
    pub(super) multiple: Prop<bool>,
    pub(super) searchable: Prop<bool>,
    pub(super) options: Prop<Vec<SelectOption>>,
    pub(super) search: Option<SearchFn>,
    resolve_options: Option<ResolveFn>,
    disable_option: Option<DisableOptionFn>,
    pub(super) clearable: Prop<bool>,
    pub(super) messages: Messages,
}

/// The select's own text, each sent as `null` until it's set, which keeps the browser's English.
#[derive(Clone, Debug)]
pub(super) struct Messages {
    no_options: Prop<String>,
    no_search_results: Prop<String>,
    search_prompt: Prop<String>,
    searching: Prop<String>,
    search_failed: Prop<String>,
    search_results: Prop<BTreeMap<String, String>>,
    search_placeholder: Prop<String>,
    search_input_label: Prop<String>,
    remove_option_action_label: Prop<String>,
    clear_action_label: Prop<String>,
}

impl Default for Messages {
    fn default() -> Self {
        let text = || Prop::fixed(String::new());

        Self {
            no_options: text(),
            no_search_results: text(),
            search_prompt: text(),
            searching: text(),
            search_failed: text(),
            search_results: Prop::fixed(BTreeMap::new()),
            search_placeholder: text(),
            search_input_label: text(),
            remove_option_action_label: text(),
            clear_action_label: text(),
        }
    }
}

/// The plural categories a result count's forms may use, as `Intl.PluralRules` names them.
const PLURAL_CATEGORIES: [&str; 6] = ["zero", "one", "two", "few", "many", "other"];

field_builders!(Select);

impl Select {
    /// Creates a select for the form value `name`. Until [`Select::label`] sets one, its label
    /// comes from the name, so `owner_id` is labelled "Owner id".
    #[must_use]
    pub fn new(name: impl Into<super::FieldName>) -> Self {
        Self {
            field: FieldBase::new("select", name),
            default: Prop::fixed(String::new()),
            placeholder: Prop::fixed(String::new()),
            multiple: Prop::fixed(false),
            searchable: Prop::fixed(false),
            options: Prop::fixed(Vec::new()),
            search: None,
            resolve_options: None,
            disable_option: None,
            clearable: Prop::fixed(true),
            messages: Messages::default(),
        }
    }

    /// Sets whether the user can clear a single select back to nothing chosen, which it can
    /// unless this is `false`: a `bool`, a closure, or an [`Expression`](crate::expression::Expression) that the
    /// browser follows. Clearing is separate from [`required()`](Select::required): a required
    /// select that the user clears fails validation on submit. A multiple select ignores it,
    /// since each chosen option has its own remove button.
    #[must_use]
    pub fn clearable(mut self, clearable: impl Into<Prop<bool>>) -> Self {
        self.clearable = clearable.into();
        self
    }

    /// Sets the message shown when the select has no options. Like every message and label of
    /// the select, it takes text, a closure, such as one that translates it for the user's
    /// locale, or an [`Expression`](crate::expression::Expression), and an empty text keeps the English one.
    #[must_use]
    pub fn no_options_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.messages.no_options = message.into();
        self
    }

    /// Sets the message shown when no option matches the user's search.
    #[must_use]
    pub fn no_search_results_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.messages.no_search_results = message.into();
        self
    }

    /// Sets the message a select that searches the server shows before the user types.
    #[must_use]
    pub fn search_prompt(mut self, message: impl Into<Prop<String>>) -> Self {
        self.messages.search_prompt = message.into();
        self
    }

    /// Sets the message shown while a server search loads.
    #[must_use]
    pub fn searching_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.messages.searching = message.into();
        self
    }

    /// Sets the message shown when a server search fails.
    #[must_use]
    pub fn search_failed_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.messages.search_failed = message.into();
        self
    }

    /// Sets the message that counts a server search's results, with a form for each plural
    /// category the language uses (`zero`, `one`, `two`, `few`, `many` and `other`), in which
    /// `:count` is the number, such as `[("one", ":count result"), ("other", ":count results")]`.
    /// Set the optional `locale` entry to the text's language, including after translation
    /// fallback. The browser selects a cardinal form and formats `:count` in that language,
    /// or the page's language when omitted, then uses `other`, which every message needs.
    /// An empty map keeps the English one.
    #[must_use]
    pub fn search_results_message(
        mut self,
        message: impl Into<Prop<BTreeMap<String, String>>>,
    ) -> Self {
        self.messages.search_results = message.into();
        self
    }

    /// Sets the placeholder of a single select's search field.
    #[must_use]
    pub fn search_placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.messages.search_placeholder = placeholder.into();
        self
    }

    /// Sets the accessible label of a single select's search field, in which `:label` is the
    /// field's label.
    #[must_use]
    pub fn search_input_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.messages.search_input_label = label.into();
        self
    }

    /// Sets the accessible label of the button that removes a chosen option from a multiple
    /// select, in which `:label` is the option's label.
    #[must_use]
    pub fn remove_option_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.messages.remove_option_action_label = label.into();
        self
    }

    /// Sets the accessible label of the button that clears the select, in which `:label` is the
    /// field's label.
    #[must_use]
    pub fn clear_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.messages.clear_action_label = label.into();
        self
    }

    /// Sets the options: a list, such as `[("draft", "Draft"), ("published", "Published")]`, a
    /// closure that loads them from the [`Context`] each time the form renders, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows as the user changes the form, such
    /// as a list for each country. A submitted value must be one of them.
    ///
    /// An option's value may be text, a number or a `bool`, such as `[(1, "Low"), (2, "High")]`,
    /// or a value that implements [`HasLabel`] and serializes to one, such as each variant of an
    /// enum that derives [`Variants`]: `.options(Status)` lists them all, and
    /// `.options(&Status::VARIANTS[..2])` some. The browser holds each as text, and the form
    /// submits the chosen option's value, so `false` stays distinct from nothing chosen. Options
    /// from an expression submit their text.
    ///
    /// A closure runs again only when a [`live()`](Select::live) field changes, so make each
    /// field it reads live. It reads the values from [`Context::state`]; after the page loads,
    /// they come from the browser unvalidated, so authorize with [`Context::request`] before
    /// querying with them.
    #[must_use]
    pub fn options(mut self, options: impl Into<Prop<Vec<SelectOption>>>) -> Self {
        self.options = options.into();
        self
    }

    /// Sets the options to `true` and `false`, labelled `true_label` and `false_label`, which
    /// the form submits as booleans, and `null` when nothing is chosen. Replaces the options,
    /// like [`options()`](Select::options), which takes `[(true, "Yes"), (false, "No")]` too,
    /// such as for a closure that translates the labels.
    #[must_use]
    pub fn boolean(self, true_label: impl Into<String>, false_label: impl Into<String>) -> Self {
        self.options([(true, true_label.into()), (false, false_label.into())])
    }

    /// Sets whether the user can filter the options by typing: a `bool`, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. A select that searches the server
    /// always can.
    #[must_use]
    pub fn searchable(mut self, searchable: impl Into<Prop<bool>>) -> Self {
        self.searchable = searchable.into();
        self
    }

    /// Searches the server for options as the user types, such as records in a large table.
    /// Also set [`Select::resolve_options_using`], which resolves and validates chosen values.
    ///
    /// The search and [`Context::state`] come from the browser unvalidated, so authorize with
    /// [`Context::request`] before querying with them.
    #[must_use]
    pub fn search_options_using<F, Fut>(mut self, search: F) -> Self
    where
        F: Fn(Context, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.search = Some(Arc::new(move |context, query| {
            Box::pin(search(context, query))
        }));
        self
    }

    /// Resolves up to 100 exact chosen IDs in one batch, including for a single select.
    /// Return canonical options in any order, omitting unknown or unauthorized IDs. Missing
    /// and disabled options fail validation. Use the same access scope as the search.
    #[must_use]
    pub fn resolve_options_using<F, Fut>(mut self, resolve: F) -> Self
    where
        F: Fn(Context, Vec<String>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.resolve_options = Some(Arc::new(move |context, values| {
            Box::pin(resolve(context, values))
        }));
        self
    }

    /// Disables each option when the callback returns true, in addition to its explicit flag.
    /// Receives isolated field context, the exact option value and label. Replaces the previous
    /// predicate. Options expressions resolve only on the server while this is configured.
    #[must_use]
    pub fn disable_option_when<F, Fut>(mut self, disable: F) -> Self
    where
        F: Fn(Context, String, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
    {
        self.disable_option = Some(Arc::new(move |context, value, label| {
            Box::pin(disable(context, value, label))
        }));
        self
    }

    /// Sets whether the user can choose several options, which makes the value a list: a
    /// `bool`, a closure that works it out from the [`Context`] each time the form renders,
    /// validates and fills, such as for some users only, or an [`Expression`](crate::expression::Expression) that
    /// the browser follows. A value of the other shape becomes this one: a list keeps its first
    /// value, and a value becomes a list of it.
    #[must_use]
    pub fn multiple(mut self, multiple: impl Into<Prop<bool>>) -> Self {
        self.multiple = multiple.into();
        self
    }

    /// Sets the value the select starts with when the form has none: text, or a closure that
    /// works it out from the [`Context`], such as from the user's settings. An empty text chooses
    /// none. A multiple select starts with no values, ignores a closure's, and can't have a fixed
    /// one.
    #[must_use]
    pub fn default(mut self, value: impl Into<Prop<String>>) -> Self {
        self.default = value.into();
        self
    }

    /// Sets the text shown when nothing is chosen: text, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. An empty text shows none.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.placeholder = placeholder.into();
        self
    }

    /// The options the page shows: none for a select that searches the server, since they come
    /// from each search.
    async fn loaded_options(&self, context: &Context) -> laravel::Result<Vec<SelectOption>> {
        if self.search.is_some() {
            return Ok(Vec::new());
        }

        self.apply_option_disabling(context, self.options.resolve(context).await?)
            .await
    }

    async fn apply_option_disabling(
        &self,
        context: &Context,
        mut options: Vec<SelectOption>,
    ) -> laravel::Result<Vec<SelectOption>> {
        if let Some(disable) = &self.disable_option {
            for option in &mut options {
                if !option.disabled {
                    option.disabled = disable(
                        context.with_state(context.state().snapshot()),
                        option.value.clone(),
                        option.label.clone(),
                    )
                    .await?;
                }
            }
        }
        Ok(options)
    }

    async fn selected_options(
        &self,
        context: &Context,
        values: &[&str],
    ) -> laravel::Result<Vec<SelectOption>> {
        if let Some(resolve) = &self.resolve_options {
            if values.is_empty() {
                return Ok(Vec::new());
            }

            let mut options = resolve(
                context.with_state(context.state().snapshot()),
                values.iter().map(|value| (*value).to_owned()).collect(),
            )
            .await?;
            let requested: HashSet<&str> = values.iter().copied().collect();
            options.retain(|option| requested.contains(option.value.as_str()));

            let mut matched = HashMap::new();

            for option in options {
                if matched
                    .get(&option.value)
                    .is_some_and(|previous| previous != &option)
                {
                    return Err(laravel::Error::msg(
                        "the select resolver returned conflicting options for the same value",
                    ));
                }

                matched.insert(option.value.clone(), option);
            }

            let options = values
                .iter()
                .filter_map(|value| matched.remove(*value))
                .collect();
            return self.apply_option_disabling(context, options).await;
        }

        self.loaded_options(context).await
    }

    async fn option_labels(
        &self,
        context: &Context,
        field: &ResolvedField,
        options: &[SelectOption],
    ) -> laravel::Result<Map<String, Value>> {
        let mut option_labels = Map::new();

        // The browser decides which values the state holds, and each label may query the
        // database, so each value is looked up once, and only the first ones.
        let state = context.state().get(field.state_path());
        let mut values = Self::values(&state);
        let mut seen = BTreeSet::new();
        values.retain(|value| seen.insert(*value));
        values.truncate(MAX_LABELS);
        let resolved_options;
        let selected_options = if self.search.is_some() {
            resolved_options = self.selected_options(context, &values).await?;
            &resolved_options
        } else {
            options
        };
        let mut labels = enabled_labels(selected_options);
        for option in selected_options {
            labels
                .entry(option.value.as_str())
                .or_insert(option.label.as_str());
        }

        for value in values {
            if let Some(label) = labels.get(value) {
                option_labels.insert(value.to_owned(), Value::String((*label).to_owned()));
            }
        }

        Ok(option_labels)
    }

    /// The select in the resolved form `context` is for, with `values` chosen.
    fn lookup(&self, context: &Context, values: &[&str]) -> SelectLookup {
        (
            std::ptr::from_ref(self).addr(),
            context.container_levels().to_vec(),
            values.iter().map(|value| (*value).to_owned()).collect(),
        )
    }

    fn values(value: &Value) -> Vec<&str> {
        match value {
            Value::String(value) if !value.is_empty() => vec![value],
            Value::Array(values) => values.iter().filter_map(Value::as_str).collect(),
            _ => Vec::new(),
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
            .field("clearable", &self.clearable)
            .field("messages", &self.messages)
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

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let options = self.loaded_options(context).await?;
            let option_labels = self.option_labels(context, field, &options).await?;
            let messages = &self.messages;
            let props = Props::new()
                .prop_map("placeholder", &self.placeholder, context, non_empty)
                .await?
                .prop("clearable", &self.clearable, context)
                .await?
                .prop_map("noOptionsMessage", &messages.no_options, context, non_empty)
                .await?
                .prop_map(
                    "noSearchResultsMessage",
                    &messages.no_search_results,
                    context,
                    non_empty,
                )
                .await?
                .prop_map("searchPrompt", &messages.search_prompt, context, non_empty)
                .await?
                .prop_map("searchingMessage", &messages.searching, context, non_empty)
                .await?
                .prop_map(
                    "searchFailedMessage",
                    &messages.search_failed,
                    context,
                    non_empty,
                )
                .await?
                .prop_map(
                    "searchResultsMessage",
                    &messages.search_results,
                    context,
                    |forms| Some(forms).filter(|forms| !forms.is_empty()),
                )
                .await?
                .prop_map(
                    "searchPlaceholder",
                    &messages.search_placeholder,
                    context,
                    non_empty,
                )
                .await?
                .prop_map(
                    "searchInputLabel",
                    &messages.search_input_label,
                    context,
                    non_empty,
                )
                .await?
                .prop_map(
                    "removeOptionActionLabel",
                    &messages.remove_option_action_label,
                    context,
                    non_empty,
                )
                .await?
                .prop_map(
                    "clearActionLabel",
                    &messages.clear_action_label,
                    context,
                    non_empty,
                )
                .await?
                .prop("multiple", &self.multiple, context)
                .await?
                .insert("searchesServer", self.search.is_some())
                .insert("optionLabels", option_labels);

            // A select that searches the server always filters, and its options come from each
            // search.
            if self.search.is_some() {
                return Ok(props.insert("searchable", true).insert("options", options));
            }

            let props = props.prop("searchable", &self.searchable, context).await?;
            Ok(if self.disable_option.is_some() {
                props.insert("options", options)
            } else {
                props.resolved("options", options, &self.options, context)
            })
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            if self.multiple.resolve(context).await? {
                return Ok(Value::Array(Vec::new()));
            }

            Ok(non_empty(self.default.resolve(context).await?).map_or(Value::Null, Value::String))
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
                // A filled value repeated, such as `[1, 1]`, holds it once, so the form submits
                // unchanged. The browser can't send one repeated: validation rejects it. Values
                // that aren't text are left for validation too.
                Value::Array(values) if multiple => {
                    let mut seen = HashSet::new();

                    Value::Array(
                        values
                            .into_iter()
                            .map(to_text)
                            .filter(|value| match value {
                                Value::String(text) => seen.insert(text.clone()),
                                _ => true,
                            })
                            .collect(),
                    )
                }
                Value::Array(values) => values.into_iter().next().map_or(Value::Null, to_text),
                value if multiple => Value::Array(vec![to_text(value)]),
                value => to_text(value),
            })
        })
    }

    /// A multiple select the browser still holds as `null` submits an empty list, and a single
    /// select without a value, `""`, submits `null`. Each chosen value submits its option's
    /// value, such as `true` for `"true"`, and a value that isn't an option's stays as it is.
    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let value = match value {
                Value::Null if self.multiple.resolve(context).await? => {
                    return Ok(Value::Array(Vec::new()));
                }
                Value::String(text)
                    if text.is_empty() && !self.multiple.resolve(context).await? =>
                {
                    return Ok(Value::Null);
                }
                value => value,
            };

            let values = Self::values(&value);

            // Validation rejects more values than a select that searches the server labels,
            // without resolving them.
            if values.is_empty() || self.search.is_some() && values.len() > MAX_LABELS {
                return Ok(value);
            }

            // The options that validated the values, so a resolver runs once per submission.
            // A value that wasn't validated, such as one the server holds for a disabled field,
            // looks them up. Disabled options keep their values too, since validation rejects
            // them.
            let options = match context
                .memo()
                .select_options(&self.lookup(context, &values))
            {
                Some(options) => options,
                None => match &self.resolve_options {
                    Some(resolve) => {
                        let unique: BTreeSet<&str> = values.iter().copied().collect();

                        resolve(
                            context.with_state(context.state().snapshot()),
                            unique.into_iter().map(str::to_owned).collect(),
                        )
                        .await?
                    }
                    None => self.options.resolve(context).await?,
                },
            };

            let mut submitted = HashMap::new();

            for option in options
                .iter()
                .filter(|option| !option.disabled)
                .chain(&options)
            {
                submitted
                    .entry(option.value.as_str())
                    .or_insert_with(|| option.submitted());
            }

            let submit = |value: Value| match &value {
                Value::String(text) => submitted.get(text.as_str()).cloned().unwrap_or(value),
                _ => value,
            };

            Ok(match value {
                Value::Array(values) => Value::Array(values.into_iter().map(submit).collect()),
                value => submit(value),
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
            let invalid = || {
                Ok(Some(field.validation_message(
                    "in",
                    "The selected :attribute is invalid.",
                )))
            };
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

            // Resolving options may query the database, so a select that
            // searches the server accepts at most as many values as it labels when it renders.
            if self.search.is_some() && values.len() > MAX_LABELS {
                return Ok(Some(
                    field
                        .validation_message(
                            "max_items",
                            "The :attribute field must not have more than :max items.",
                        )
                        .replace(":max", &MAX_LABELS.to_string()),
                ));
            }

            let options = self.selected_options(context, &values).await?;
            let labels = enabled_labels(&options);

            for value in &values {
                if !labels.contains_key(value) {
                    return invalid();
                }
            }

            context
                .memo()
                .keep_select_options(self.lookup(context, &values), options);

            Ok(None)
        })
    }

    /// What the select's React component calls: `search`, for a select with
    /// [`Select::search_options_using`], which takes `{ "search": "..." }`.
    fn methods(&self) -> BTreeMap<String, Method> {
        #[derive(Deserialize)]
        struct Search {
            search: Option<String>,
        }

        let mut methods = BTreeMap::new();

        if let Some(search_using) = self.search.clone() {
            let select = self.clone();
            methods.insert(
                "search".to_owned(),
                Method::new(move |context: Context, arguments: Search| {
                    let search_using = Arc::clone(&search_using);
                    let select = select.clone();

                    async move {
                        let Some(search) = arguments.search else {
                            return Err(InvalidInput::new()
                                .with("arguments.search", "The search field is required.")
                                .into());
                        };

                        let options =
                            search_using(context.with_state(context.state().snapshot()), search)
                                .await?;
                        select.apply_option_disabling(&context, options).await
                    }
                }),
            );
        }

        methods
    }

    fn problems(&self) -> Vec<String> {
        let mut problems = Vec::new();

        match (&self.search, &self.resolve_options) {
            (Some(_), None) => problems.push(
                "it searches the server, so it needs resolve_options_using(), which resolves and validates chosen values"
                    .to_owned(),
            ),
            (None, Some(_)) => problems.push(
                "it has resolve_options_using() without search_options_using(), which is the only kind of select that uses it"
                    .to_owned(),
            ),
            _ => {}
        }

        if self.multiple.value() == Some(&true)
            && self.default.value().is_some_and(|value| !value.is_empty())
        {
            problems.push("it has default(), which a multiple select doesn't support".to_owned());
        }

        if let Some(forms) = self
            .messages
            .search_results
            .value()
            .filter(|forms| !forms.is_empty())
        {
            for category in forms.keys().filter(|category| {
                category.as_str() != "locale" && !PLURAL_CATEGORIES.contains(&category.as_str())
            }) {
                problems.push(format!(
                    "its search_results_message() has the form \"{category}\", which isn't one of {}",
                    PLURAL_CATEGORIES.join(", ")
                ));
            }

            if !forms.contains_key("other") {
                problems.push(
                    "its search_results_message() has no \"other\" form, which every language uses"
                        .to_owned(),
                );
            }
        }

        problems
    }
}

/// The most chosen values a select looks up labels for when it renders, and the most a select
/// that searches the server accepts.
const MAX_LABELS: usize = 100;

/// The label of each enabled option, by value, so a list of chosen values finds theirs without
/// scanning the options for each. The first enabled option with a value gives its label.
fn enabled_labels(options: &[SelectOption]) -> HashMap<&str, &str> {
    let mut labels = HashMap::new();

    for option in options.iter().filter(|option| !option.disabled) {
        labels
            .entry(option.value.as_str())
            .or_insert(option.label.as_str());
    }

    labels
}
