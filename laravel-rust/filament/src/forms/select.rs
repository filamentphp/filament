use std::collections::{BTreeMap, BTreeSet, HashMap, HashSet};
use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;
use std::time::Duration;

use laravel::validation::InvalidInput;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

use super::item_count::ItemCount;
use super::{BoxFuture, CallbackFuture, Field, FieldBase, ResolvedField, to_text};
use crate::Context;
use crate::expression::Expression;
use crate::props::{Prop, Props, non_empty};
use crate::schemas::Method;

type SearchFn = Arc<dyn Fn(Context, String) -> CallbackFuture<Vec<SelectOption>> + Send + Sync>;
type ResolveFn =
    Arc<dyn Fn(Context, Vec<String>) -> CallbackFuture<Vec<SelectOption>> + Send + Sync>;
type DisableOptionFn = Arc<dyn Fn(Context, String, String) -> CallbackFuture<bool> + Send + Sync>;

/// One option of a [`Select`]: the value the form submits and the label the user sees.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct SelectOption {
    pub(super) value: String,
    pub(super) label: String,
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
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

    /// Sets whether the option shows without letting the user choose it. The form rejects a
    /// disabled option.
    #[must_use]
    pub fn disabled(mut self, disabled: bool) -> Self {
        self.disabled = disabled;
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

impl From<u32> for Prop<Option<u32>> {
    fn from(limit: u32) -> Self {
        Self::fixed(Some(limit))
    }
}

impl From<Option<u32>> for Prop<Option<u32>> {
    fn from(limit: Option<u32>) -> Self {
        Self::fixed(limit)
    }
}

impl From<Duration> for Prop<Duration> {
    fn from(debounce: Duration) -> Self {
        Self::fixed(debounce)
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
    pub(super) default: Option<Prop<Value>>,
    pub(super) placeholder: Prop<String>,
    pub(super) multiple: Prop<bool>,
    pub(super) searchable: Prop<bool>,
    pub(super) options: Prop<Vec<SelectOption>>,
    pub(super) search: Option<SearchFn>,
    resolve_options: Option<ResolveFn>,
    disable_option: Option<DisableOptionFn>,
    search_debounce: Prop<Duration>,
    options_limit: Prop<Option<u32>>,
    case_sensitive_search: Prop<bool>,
    pub(super) clearable: Prop<bool>,
    item_count: ItemCount,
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
    max_items: Prop<String>,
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
            max_items: text(),
        }
    }
}

/// The plural categories a result count's forms may use, as `Intl.PluralRules` names them.
const PLURAL_CATEGORIES: [&str; 6] = ["zero", "one", "two", "few", "many", "other"];

field_builders!(Select, own_default);

impl Select {
    /// Creates a select for the form value `name`. Until [`Select::label`] sets one, its label
    /// comes from the name, so `owner_id` is labelled "Owner id".
    #[must_use]
    pub fn new(name: impl Into<super::FieldName>) -> Self {
        Self {
            field: FieldBase::new("select", name),
            default: None,
            placeholder: Prop::fixed(String::new()),
            multiple: Prop::fixed(false),
            searchable: Prop::fixed(false),
            options: Prop::fixed(Vec::new()),
            search: None,
            resolve_options: None,
            disable_option: None,
            search_debounce: Prop::fixed(Duration::from_millis(300)),
            options_limit: Prop::fixed(None),
            case_sensitive_search: Prop::fixed(false),
            clearable: Prop::fixed(true),
            item_count: ItemCount::default(),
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

    /// Sets the message the list shows once a multiple select holds its
    /// [`max_items()`](Select::max_items), in which `:count` is the maximum.
    #[must_use]
    pub fn max_items_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.messages.max_items = message.into();
        self
    }

    /// Sets the options: a list, such as `[("draft", "Draft"), ("published", "Published")]`, a
    /// closure that loads them from the [`Context`] each time the form renders, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows as the user changes the form, such
    /// as a list for each country. A local select accepts only enabled options from this list.
    /// With [`Select::search_options_using`], this list appears when the search is empty and
    /// [`Select::resolve_options_using`] supplies selected labels and validates submitted values.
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

    /// Sets how long typing must pause before a server search runs, 300 milliseconds until you
    /// set it: a [`Duration`] or a closure. The browser reads it when the select first renders.
    #[must_use]
    pub fn search_debounce(mut self, debounce: impl Into<Prop<Duration>>) -> Self {
        self.search_debounce = debounce.into();
        self
    }

    /// Sets the most matching options the list shows while the user can filter it, such as
    /// `20`, `None` for every match, a closure, or an [`Expression`](crate::expression::Expression).
    /// It limits what the browser shows, not what a search callback returns, and chosen values
    /// keep their labels. A closure's `Some(0)` shows every match.
    #[must_use]
    pub fn options_limit(mut self, limit: impl Into<Prop<Option<u32>>>) -> Self {
        self.options_limit = limit.into();
        self
    }

    /// Sets whether filtering loaded options matches letter case, which it doesn't until this
    /// is `true`: a `bool`, a closure, or an [`Expression`](crate::expression::Expression). Default
    /// matching follows the user's language. A server search matches in its own callback.
    #[must_use]
    pub fn case_sensitive_search(mut self, case_sensitive: impl Into<Prop<bool>>) -> Self {
        self.case_sensitive_search = case_sensitive.into();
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

    /// Sets the fewest options a multiple select accepts, such as `1`, `None` for no minimum, a
    /// closure, or an [`Expression`](crate::expression::Expression) that the browser follows.
    /// An empty selection fails it even when the field isn't [`required()`](Select::required).
    /// A single select ignores it. Its message is `min_items` in
    /// [`validation_messages()`](Select::validation_messages), in which `:min` is the minimum.
    #[must_use]
    pub fn min_items(mut self, count: impl Into<Prop<Option<u32>>>) -> Self {
        self.item_count.min = count.into();
        self
    }

    /// Sets the most options a multiple select accepts, such as `3`, `None` for no maximum, a
    /// closure, or an [`Expression`](crate::expression::Expression) that the browser follows.
    /// At the maximum, the user can't choose the other options, and the server rejects more
    /// whatever the browser sends. A single select ignores it. Its message is `max_items` in
    /// [`validation_messages()`](Select::validation_messages), in which `:max` is the maximum.
    /// It doesn't raise the 100 values a select that searches the server accepts.
    #[must_use]
    pub fn max_items(mut self, count: impl Into<Prop<Option<u32>>>) -> Self {
        self.item_count.max = count.into();
        self
    }

    /// Sets the initial choice or ordered choices: text, a list of text, a closure, or an
    /// expression. Only a missing value uses the default; explicit null and empty lists don't.
    /// The current selection mode converts a list to its first choice or text to a one-item list.
    #[must_use]
    pub fn default<Kind>(mut self, value: impl Into<SelectDefault<Kind>>) -> Self {
        self.default = Some(value.into().0);
        self
    }

    /// Sets the text shown when nothing is chosen: text, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. An empty text shows none.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.placeholder = placeholder.into();
        self
    }

    async fn loaded_options(&self, context: &Context) -> laravel::Result<Vec<SelectOption>> {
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
            } else if self.search.is_some() {
                // Override any label remembered from an earlier search.
                option_labels.insert(value.to_owned(), Value::String(value.to_owned()));
            }
        }

        Ok(option_labels)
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

    fn supports_local_items(&self) -> bool {
        self.search.is_none()
            && self.resolve_options.is_none()
            && self.disable_option.is_none()
            && self.options.is_local()
            && self.multiple.is_local()
            && self.placeholder.is_local()
            && self.searchable.is_local()
            && self.search_debounce.value().is_some()
            && self.options_limit.is_local()
            && self.case_sensitive_search.is_local()
            && self.clearable.is_local()
            && self.item_count.min.is_local()
            && self.item_count.max.is_local()
            && self.messages.no_options.is_local()
            && self.messages.no_search_results.is_local()
            && self.messages.search_prompt.is_local()
            && self.messages.searching.is_local()
            && self.messages.search_failed.is_local()
            && self.messages.search_results.is_local()
            && self.messages.search_placeholder.is_local()
            && self.messages.search_input_label.is_local()
            && self.messages.remove_option_action_label.is_local()
            && self.messages.clear_action_label.is_local()
            && self.messages.max_items.is_local()
    }

    fn has_fixed_default(&self) -> bool {
        self.default
            .as_ref()
            .is_none_or(|value| value.value().is_some())
            && self.multiple.value().is_some()
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let debounce = self.search_debounce.resolve(context).await?;
            if !debounce.is_zero() && debounce < Duration::from_millis(1) {
                return Err(laravel::Error::msg(
                    "search debounce must be zero or at least one millisecond",
                ));
            }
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
                .insert("optionLabels", option_labels)
                .insert(
                    "searchDebounce",
                    u32::try_from(debounce.as_millis()).unwrap_or(u32::MAX),
                )
                .prop_map("optionsLimit", &self.options_limit, context, |limit| {
                    limit.filter(|limit| *limit > 0)
                })
                .await?
                .prop("caseSensitiveSearch", &self.case_sensitive_search, context)
                .await?
                .prop_map("maxItemsMessage", &messages.max_items, context, non_empty)
                .await?;
            let props = self.item_count.props(props, context).await?;

            let props = if self.search.is_some() {
                props.insert("searchable", true)
            } else {
                props.prop("searchable", &self.searchable, context).await?
            };

            Ok(if self.disable_option.is_some() {
                props.insert("options", options)
            } else {
                props.resolved("options", options, &self.options, context)
            })
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            if let Some(default) = &self.default {
                let value = default.resolve(context).await?;
                if self.field.fill_using.is_some() {
                    return Ok(value);
                }
                if value != "" {
                    return self.browser_state(context, value).await;
                }
            }

            self.browser_state(context, Value::Null).await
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
    /// select without a value, `""`, submits `null`.
    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(match value {
                Value::Null if self.multiple.resolve(context).await? => Value::Array(Vec::new()),
                Value::String(text)
                    if text.is_empty() && !self.multiple.resolve(context).await? =>
                {
                    Value::Null
                }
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
            let invalid = || {
                Ok(Some(field.validation_message(
                    "in",
                    "The selected :attribute is invalid.",
                )))
            };
            // A multiple select the browser still holds as `null`, such as when the field that
            // makes it multiple isn't live, is empty.
            let multiple = self.multiple.resolve(context).await?;
            let shape_fits = if multiple {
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
                return match field.required_error(&Value::Null) {
                    Some(required) => Ok(Some(required)),
                    None if multiple => self.item_count.error(context, field, 0).await,
                    None => Ok(None),
                };
            }

            // Checking duplicates first, and stopping at the first invalid value, keeps a long
            // list from running a label lookup for each item.
            let unique: BTreeSet<&str> = values.iter().copied().collect();

            if unique.len() != values.len() {
                return invalid();
            }

            // Resolving options may query the database, so a select that searches the server
            // accepts at most as many values as it labels when it renders, whatever
            // `max_items()` or its message says.
            if self.search.is_some() && values.len() > MAX_LABELS {
                return Ok(Some(format!(
                    "The {} field must not have more than {MAX_LABELS} items.",
                    field.validation_label()
                )));
            }

            if multiple
                && let Some(error) = self.item_count.error(context, field, values.len()).await?
            {
                return Ok(Some(error));
            }

            let options = self.selected_options(context, &values).await?;
            let labels = enabled_labels(&options);

            for value in values {
                if !labels.contains_key(value) {
                    return invalid();
                }
            }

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

    fn validate(&self) -> Result<(), Vec<String>> {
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

        if self.options_limit.value() == Some(&Some(0)) {
            problems.push("its options_limit() is 0; use None to show every match".to_owned());
        }

        problems.extend(self.item_count.problems());

        if self.search_debounce.is_expression() {
            problems.push(
                "search_debounce() takes a duration or a closure, not an expression".to_owned(),
            );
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

        if problems.is_empty() {
            Ok(())
        } else {
            Err(problems)
        }
    }
}

/// A scalar or ordered list accepted by [`Select::default`], directly, from an expression,
/// or from a callback. `Kind` distinguishes callbacks and is inferred at the call site.
///
/// Option definitions are not selected values:
/// ```compile_fail
/// use filament::forms::Select;
/// Select::new("tags").default([("b", "B")]);
/// ```
///
/// Convert application types to option-value strings before configuring a default:
/// ```compile_fail
/// use filament::forms::Select;
/// #[derive(Clone, serde::Serialize)]
/// enum Topic { News }
/// impl From<Topic> for String {
///     fn from(_: Topic) -> Self { "news".to_owned() }
/// }
/// Select::new("tags").default([Topic::News]);
/// ```
pub struct SelectDefault<Kind>(Prop<Value>, PhantomData<fn() -> Kind>);

impl<Kind> fmt::Debug for SelectDefault<Kind> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        self.0.fmt(formatter)
    }
}

impl From<String> for SelectDefault<()> {
    fn from(value: String) -> Self {
        Self(Prop::fixed(Value::String(value)), PhantomData)
    }
}

impl From<&str> for SelectDefault<()> {
    fn from(value: &str) -> Self {
        value.to_owned().into()
    }
}

impl From<Vec<String>> for SelectDefault<()> {
    fn from(values: Vec<String>) -> Self {
        Self(
            Prop::fixed(Value::Array(
                values.into_iter().map(Value::String).collect(),
            )),
            PhantomData,
        )
    }
}

impl From<Vec<&str>> for SelectDefault<()> {
    fn from(values: Vec<&str>) -> Self {
        values
            .into_iter()
            .map(str::to_owned)
            .collect::<Vec<_>>()
            .into()
    }
}

impl<S, const N: usize> From<[S; N]> for SelectDefault<()>
where
    Vec<S>: Into<SelectDefault<()>>,
{
    fn from(values: [S; N]) -> Self {
        Vec::from(values).into()
    }
}

impl<T: Into<SelectDefault<()>>> From<Expression<T>> for SelectDefault<()> {
    fn from(expression: Expression<T>) -> Self {
        Self(
            Prop::from(move |context: Context| {
                let node = expression.node.clone();
                async move { Ok(node.evaluate(&context)) }
            }),
            PhantomData,
        )
    }
}

impl<T, F, Fut> From<F> for SelectDefault<(T, Fut)>
where
    T: Into<SelectDefault<()>> + Serialize,
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<T>> + Send + 'static,
{
    fn from(callback: F) -> Self {
        Self(
            Prop::from(move |context: Context| {
                let value = callback(context);
                async move { Ok(serde_json::to_value(value.await?)?) }
            }),
            PhantomData,
        )
    }
}

impl<T> From<Prop<T>> for SelectDefault<()>
where
    T: Into<SelectDefault<()>> + Clone + Serialize + Send + Sync + 'static,
{
    fn from(value: Prop<T>) -> Self {
        Self(
            Prop::from(move |context: Context| {
                let value = value.clone();
                async move { Ok(serde_json::to_value(value.resolve(&context).await?)?) }
            }),
            PhantomData,
        )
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
