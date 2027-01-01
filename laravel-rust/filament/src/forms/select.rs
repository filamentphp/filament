mod actions;
#[cfg(feature = "database")]
mod modal_table_select;
#[cfg(feature = "database")]
pub(super) mod relationship;

use std::borrow::Cow;
use std::collections::{BTreeMap, BTreeSet, HashMap, HashSet};
use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::num::NonZeroU32;
use std::ptr;
use std::slice;
use std::sync::Arc;
use std::time::Duration;

use laravel::validation::InvalidInput;
use laravel_core::lang;
use serde::ser::SerializeMap;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::item_count::ItemCount;
use super::option_disabling::OptionDisabling;
use super::{Affixes, BoxFuture, CallbackFuture, Field, FieldBase, ResolvedField, fills, to_text};
use crate::expression::Expression;
use crate::props::{Prop, Props, default_label, non_empty};
use crate::schemas::Method;
use crate::{Attribute, Attributes, Context, HasLabel, HtmlString};
use actions::OptionActions;

pub use actions::SelectActionCustomizer;
#[cfg(feature = "database")]
pub use modal_table_select::{ModalTableSelect, TableConfiguration};
#[cfg(feature = "database")]
pub use relationship::Association;
#[cfg(feature = "database")]
pub(crate) use relationship::{EMPTY_RELATIONSHIP_OPTION_KEY, RecordSelect, SelectionKey};

/// A search flag, callback, expression, or list of relationship columns.
#[derive(Debug)]
pub struct SelectSearch {
    enabled: Prop<bool>,
    #[cfg(feature = "database")]
    columns: Vec<crate::resources::AttributeName<String>>,
}

impl<T: Into<Prop<bool>>> From<T> for SelectSearch {
    fn from(value: T) -> Self {
        Self {
            enabled: value.into(),
            #[cfg(feature = "database")]
            columns: Vec::new(),
        }
    }
}

type PageFn =
    dyn Fn(Context, Option<String>, u64, u64) -> CallbackFuture<SelectOptionPage> + Send + Sync;

#[derive(Clone)]
enum SearchFn {
    All(Arc<dyn Fn(Context, String) -> CallbackFuture<Vec<SelectOption>> + Send + Sync>),
    Paginated(Arc<PageFn>),
}

/// A local or remote source for [`Select::options`].
#[derive(Clone)]
pub struct SelectOptions {
    initial: Prop<Vec<SelectOption>>,
    search: Option<SearchFn>,
}

impl SelectOptions {
    /// Loads starting options with `None` and matches with `Some(search)`.
    #[must_use]
    pub fn remote<F, Fut>(options: F) -> Self
    where
        F: Fn(Context, Option<String>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        let options = Arc::new(options);
        let initial = Arc::clone(&options);
        Self {
            initial: Prop::from(move |context| initial(context, None)),
            search: Some(SearchFn::All(Arc::new(move |context, search| {
                Box::pin(options(context, Some(search)))
            }))),
        }
    }

    /// Loads pages on demand, with `None` for browsing or `Some(search)` for matches,
    /// a page number starting at 1 and [`Select::options_limit`].
    #[must_use]
    pub fn paginated<F, Fut>(options: F) -> Self
    where
        F: Fn(Context, Option<String>, u64, u64) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<SelectOptionPage>> + Send + 'static,
    {
        Self {
            initial: Prop::fixed(Vec::new()),
            search: Some(SearchFn::Paginated(Arc::new(
                move |context, search, page, per_page| {
                    Box::pin(options(context, search, page, per_page))
                },
            ))),
        }
    }
}

impl SelectOptions {
    /// Replaces the starting options, keeping the search.
    pub(crate) fn map_initial(
        mut self,
        map: impl FnOnce(Prop<Vec<SelectOption>>) -> Prop<Vec<SelectOption>>,
    ) -> Self {
        self.initial = map(self.initial);
        self
    }
}

impl<T: Into<Prop<Vec<SelectOption>>>> From<T> for SelectOptions {
    fn from(options: T) -> Self {
        Self {
            initial: options.into(),
            search: None,
        }
    }
}

impl fmt::Debug for SelectOptions {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("SelectOptions")
            .field("initial", &self.initial)
            .field("remote", &self.search.is_some())
            .finish()
    }
}

pub(crate) type ResolveFn =
    Arc<dyn Fn(Context, Vec<String>) -> CallbackFuture<Vec<SelectOption>> + Send + Sync>;

type BatchLabelsFn = Arc<dyn Fn(ResolveFn) -> ResolveFn + Send + Sync>;

/// One page of results from [`SelectOptions::paginated`].
#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct SelectOptionPage {
    /// Matching options, optionally grouped.
    pub options: Vec<SelectOption>,
    /// Whether the user can load another page.
    pub has_more: bool,
}

impl SelectOptionPage {
    /// Creates a page with at most [`Select::options_limit`] options, excluding group headings.
    #[must_use]
    pub fn new(options: impl IntoIterator<Item = impl Into<SelectOption>>, has_more: bool) -> Self {
        Self {
            options: options.into_iter().map(Into::into).collect(),
            has_more,
        }
    }
}

/// An option's literal text or explicitly marked HTML. Pass strings or [`HtmlString`]
/// directly to [`SelectOption::new`] or as the label in a tuple.
#[derive(Clone, Debug, PartialEq, Eq, Deserialize, Serialize)]
#[serde(untagged)]
pub enum SelectOptionLabel {
    /// Literal text, including any markup.
    Text(String),
    /// HTML with a plain text equivalent for matching and callbacks.
    Html(#[serde(deserialize_with = "deserialize_html")] HtmlString),
}

impl<T: Into<String>> From<T> for SelectOptionLabel {
    fn from(label: T) -> Self {
        Self::Text(label.into())
    }
}

impl From<HtmlString> for SelectOptionLabel {
    fn from(label: HtmlString) -> Self {
        Self::Html(label)
    }
}

fn deserialize_html<'de, D: serde::Deserializer<'de>>(
    deserializer: D,
) -> Result<HtmlString, D::Error> {
    #[derive(Deserialize)]
    struct Label {
        html: String,
    }
    Ok(HtmlString::new(Label::deserialize(deserializer)?.html))
}

// Fixed options live as long as the panel. Keep the variant, not a translation from startup.
#[derive(Clone)]
struct Variant(Arc<dyn HasLabel + Send + Sync>);

impl fmt::Debug for Variant {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("Variant(..)")
    }
}

impl PartialEq for Variant {
    fn eq(&self, other: &Self) -> bool {
        Arc::ptr_eq(&self.0, &other.0)
            || (self.0.label() == other.0.label() && self.0.description() == other.0.description())
    }
}

impl Eq for Variant {}

/// One option of a [`Select`] or [`Radio`](super::Radio): the value the form submits and the
/// label the user sees. Selects also accept a [group](SelectOption::group) under a label.
///
/// The browser holds the value as text, and the form submits the option's own value, such as a
/// number or an enum's variant.
///
/// An option serializes as `{ "value", "label", "description"?, "disabled"? }` and a group as
/// `{ "label", "options" }`, and both deserialize from those shapes, such as from an
/// [`Expression`](crate::expression::Expression) that returns options.
#[derive(Clone, Debug, PartialEq, Eq, Deserialize)]
#[serde(try_from = "SelectOptionData")]
pub struct SelectOption {
    pub(super) value: String,
    pub(crate) key: Value,
    pub(super) label: SelectOptionLabel,
    pub(super) description: Option<SelectOptionLabel>,
    variant: Option<Variant>,
    pub(super) disabled: bool,
    pub(super) options: Option<Vec<SelectOption>>,
}

impl SelectOption {
    /// Creates an option with literal text or an [`HtmlString`]. The value is text, a number,
    /// a bool, or anything that serializes as one, such as an enum's variant. The form submits
    /// it as it serializes, and the browser holds it as text.
    ///
    /// # Panics
    ///
    /// Panics when the value doesn't serialize as text, a number or a bool.
    #[must_use]
    pub fn new(value: impl Serialize, label: impl Into<SelectOptionLabel>) -> Self {
        let Ok(key @ (Value::String(_) | Value::Number(_) | Value::Bool(_))) =
            serde_json::to_value(value)
        else {
            panic!("a select option value must serialize as text, a number or a bool");
        };

        Self {
            value: to_text(key.clone()).as_str().unwrap_or_default().to_owned(),
            key,
            label: label.into(),
            description: None,
            variant: None,
            disabled: false,
            options: None,
        }
    }

    /// Creates a group that shows `options` together under `label`, such as
    /// `SelectOption::group("In process", [("draft", "Draft"), ("review", "In review")])`. A
    /// group's label is never a value the user can choose, and groups can't contain groups.
    #[must_use]
    pub fn group(
        label: impl Into<String>,
        options: impl IntoIterator<Item = impl Into<SelectOption>>,
    ) -> Self {
        Self {
            value: String::new(),
            key: Value::Null,
            label: SelectOptionLabel::Text(label.into()),
            description: None,
            variant: None,
            disabled: false,
            options: Some(options.into_iter().map(Into::into).collect()),
        }
    }

    /// Sets whether the option shows without letting the user choose it. The form rejects a
    /// disabled option.
    #[must_use]
    pub fn disabled(mut self, disabled: bool) -> Self {
        self.disabled = disabled;
        self
    }

    /// The option's value as the browser holds it, empty for a group.
    #[must_use]
    pub fn value(&self) -> &str {
        &self.value
    }

    /// The value a [`Select`] submits for the option, as [`SelectOption::new`] received it,
    /// `null` for a group.
    #[must_use]
    pub fn key(&self) -> &Value {
        &self.key
    }

    /// The option's plain text, also passed to [`Select::disable_option_when`].
    #[must_use]
    pub fn label(&self) -> Cow<'_, str> {
        if let Some(variant) = &self.variant {
            let label = variant.0.label();
            if !label.trim().is_empty() {
                return Cow::Owned(label);
            }
        }
        match &self.label {
            SelectOptionLabel::Text(text) => Cow::Borrowed(text),
            SelectOptionLabel::Html(html) => Cow::Borrowed(html.plain()),
        }
    }

    pub(crate) fn variant(&self) -> Option<&dyn HasLabel> {
        self.variant
            .as_ref()
            .map(|variant| variant.0.as_ref() as &dyn HasLabel)
    }

    pub(super) fn resolve_variant(&mut self) {
        if let Some(variant) = &self.variant {
            self.label = self.label().into_owned().into();
            self.description = variant
                .0
                .description()
                .filter(|text| !text.trim().is_empty())
                .map(Into::into);
            self.variant = None;
        }
    }

    /// Whether the user can't choose the option.
    #[must_use]
    pub fn is_disabled(&self) -> bool {
        self.disabled
    }

    /// The options of a group, or `None` for an option.
    #[must_use]
    pub fn options(&self) -> Option<&[SelectOption]> {
        self.options.as_deref()
    }
}

impl Serialize for SelectOption {
    fn serialize<S: serde::Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
        if self.variant.is_some() {
            let mut option = self.clone();
            option.resolve_variant();
            return option.serialize(serializer);
        }
        let mut map = serializer.serialize_map(None)?;

        if let Some(options) = &self.options {
            map.serialize_entry("label", &self.label)?;
            map.serialize_entry("options", options)?;
        } else {
            map.serialize_entry("value", &self.value)?;
            map.serialize_entry("label", &self.label)?;
            if let Some(description) = &self.description {
                map.serialize_entry("description", description)?;
            }
            if self.disabled {
                map.serialize_entry("disabled", &true)?;
            }
        }

        map.end()
    }
}

impl TryFrom<SelectOptionData> for SelectOption {
    type Error = &'static str;

    fn try_from(data: SelectOptionData) -> Result<Self, Self::Error> {
        match (data.options, data.value) {
            (Some(options), _) => match data.label {
                SelectOptionLabel::Text(label) => Ok(Self::group(label, options)),
                SelectOptionLabel::Html(_) => Err("a select option group needs a text label"),
            },
            (None, Some(value)) => Ok(Self {
                description: data.description,
                disabled: data.disabled,
                ..Self::new(value, data.label)
            }),
            (None, None) => Err("a select option needs a value, or options for a group"),
        }
    }
}

impl<V: Serialize, L: Into<SelectOptionLabel>> From<(V, L)> for SelectOption {
    fn from((value, label): (V, L)) -> Self {
        Self::new(value, label)
    }
}

/// An enum's variant, labelled by [`HasLabel`], such as in
/// `Select::new("status").options([OrderStatus::Pending])`.
impl<T: laravel::Enum + HasLabel + Serialize + Send + Sync> From<T> for SelectOption {
    fn from(variant: T) -> Self {
        let mut option = Self::new(&variant, "");
        option.label = default_label(&option.value).into();
        option.variant = Some(Variant(Arc::new(variant)));
        option
    }
}

/// The JSON shape of an option or a group, which [`SelectOption`] deserializes from.
#[derive(Deserialize)]
struct SelectOptionData {
    value: Option<String>,
    label: SelectOptionLabel,
    description: Option<SelectOptionLabel>,
    #[serde(default)]
    disabled: bool,
    options: Option<Vec<SelectOption>>,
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

/// An enum's variants, such as `OrderStatus::VARIANTS` or `&OrderStatus::VARIANTS[..1]`.
impl<T: laravel::Enum + HasLabel + Serialize + Clone + Send + Sync> From<&[T]>
    for Prop<Vec<SelectOption>>
{
    fn from(variants: &[T]) -> Self {
        Self::fixed(variants.iter().cloned().map(Into::into).collect())
    }
}

impl From<u32> for Prop<Option<u32>> {
    fn from(limit: u32) -> Self {
        Self::fixed(Some(limit))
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
    #[cfg(feature = "database")]
    relationship: Box<relationship::Settings>,
    pub(super) field: FieldBase,
    pub(super) default: Option<Prop<Value>>,
    pub(super) placeholder: Option<Prop<String>>,
    pub(super) affixes: Affixes,
    native: Prop<bool>,
    loading_placeholder: Prop<String>,
    actions: OptionActions,
    pub(super) multiple: Prop<bool>,
    pub(super) searchable: Prop<bool>,
    explicit_multiple: bool,
    explicit_searchable: bool,
    pub(super) options: Prop<Vec<SelectOption>>,
    search: Option<SearchFn>,
    get_option_labels: Option<ResolveFn>,
    disabling: OptionDisabling,
    search_debounce: Prop<Duration>,
    options_limit: Prop<u32>,
    search_labels: Prop<bool>,
    search_values: Prop<bool>,
    wrap_option_labels: Prop<bool>,
    pub(super) selectable_placeholder: Prop<bool>,
    item_count: ItemCount,
    pub(super) messages: Messages,
    pub(crate) boolean_labels: Option<(Prop<String>, Prop<String>)>,
    batch_labels: Option<BatchLabelsFn>,
}

/// The select's own text, each Classic's English until it's set, and again when it's blank.
#[derive(Clone, Debug)]
pub(super) struct Messages {
    no_options: Prop<String>,
    no_search_results: Prop<String>,
    search_prompt: Prop<String>,
    searching: Prop<String>,
    max_items: Prop<String>,
}

const NO_OPTIONS_MESSAGE: &str = "filament-forms::components.select.no_options_message";
const NO_SEARCH_RESULTS_MESSAGE: &str =
    "filament-forms::components.select.no_search_results_message";
const SEARCH_PROMPT: &str = "filament-forms::components.select.search_prompt";
const SEARCHING_MESSAGE: &str = "filament-forms::components.select.searching_message";
const MAX_ITEMS_MESSAGE: &str = "filament-forms::components.select.max_items_message";
const PLACEHOLDER: &str = "filament-forms::components.select.placeholder";

impl Default for Messages {
    fn default() -> Self {
        Self {
            no_options: Prop::translated(NO_OPTIONS_MESSAGE),
            no_search_results: Prop::translated(NO_SEARCH_RESULTS_MESSAGE),
            search_prompt: Prop::translated(SEARCH_PROMPT),
            searching: Prop::translated(SEARCHING_MESSAGE),
            max_items: Prop::translated(MAX_ITEMS_MESSAGE),
        }
    }
}

field_builders!(Select, own_default, attribute_only);
crate::affix_builders!(Select, affixes);

impl Select {
    /// Creates a select for the form value `name`. Until [`Select::label`] sets one, its label
    /// comes from the name, so `owner_id` is labelled "Owner id".
    #[must_use]
    pub fn new(name: impl Into<super::FieldName>) -> Self {
        Self {
            field: FieldBase::new("select", name),
            #[cfg(feature = "database")]
            relationship: Box::default(),
            default: None,
            placeholder: None,
            affixes: Affixes::default(),
            native: Prop::fixed(true),
            loading_placeholder: Prop::fixed(String::new()),
            actions: OptionActions::default(),
            multiple: Prop::fixed(false),
            searchable: Prop::fixed(false),
            explicit_multiple: false,
            explicit_searchable: false,
            options: Prop::fixed(Vec::new()),
            search: None,
            get_option_labels: None,
            disabling: OptionDisabling::default(),
            search_debounce: Prop::fixed(Duration::from_millis(1000)),
            options_limit: Prop::fixed(50),
            search_labels: Prop::fixed(true),
            search_values: Prop::fixed(false),
            wrap_option_labels: Prop::fixed(true),
            selectable_placeholder: Prop::fixed(true),
            item_count: ItemCount::default(),
            messages: Messages::default(),
            boolean_labels: None,
            batch_labels: None,
        }
    }

    /// Creates a select for the form value that `case` describes, with the attribute's label, rules
    /// and options. Settings you call afterwards replace the attribute's, and `rules()` adds to its
    /// rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        let field = super::from_attribute(case, Self::new);
        match field
            .field
            .attribute_case()
            .and_then(Attribute::option_list)
            .cloned()
        {
            Some(options) => field.options(options),
            None => field,
        }
    }

    /// Creates a select for a value stored on the link to the owner of a related record action,
    /// as [`from_pivot_attribute`](super::from_pivot_attribute) describes, with the attribute's
    /// options. Its state path is `pivot.` and the attribute's name.
    ///
    /// # Panics
    /// Panics unless the attribute defines its options, since the field's subject is the related
    /// record, not the link.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        let field = super::from_pivot_attribute(case, Self::new);
        let attribute = field.field.attribute_case().expect("a pivot attribute");
        let options = attribute.option_list().cloned().unwrap_or_else(|| {
            panic!(
                "define the options of pivot attribute [{}] on the attribute",
                attribute.name()
            )
        });
        field.options(options)
    }

    /// Uses a native select by default. Searchable, paginated and multiple selects and HTML
    /// option labels always use the enhanced control.
    #[must_use]
    pub fn native(mut self, native: impl Into<Prop<bool>>) -> Self {
        self.native = native.into();
        self
    }

    /// Sets the plain text shown while the enhanced control loads, before any search.
    #[must_use]
    pub fn loading_placeholder(mut self, text: impl Into<Prop<String>>) -> Self {
        self.loading_placeholder = text.into();
        self
    }

    /// Restores the enhanced control's default loading placeholder.
    #[must_use]
    pub fn without_loading_placeholder(self) -> Self {
        self.loading_placeholder("")
    }

    /// Sets whether the user can return a single select to its placeholder, nothing chosen,
    /// which it can unless this is `false`: a `bool`, a closure, or an [`Expression`](crate::expression::Expression) that the
    /// browser follows. This is separate from [`required()`](Select::required): a required
    /// select that the user clears fails validation on submit. A multiple select ignores it,
    /// since each chosen option has its own remove button.
    #[must_use]
    pub fn selectable_placeholder(mut self, selectable: impl Into<Prop<bool>>) -> Self {
        self.selectable_placeholder = selectable.into();
        self
    }

    /// Sets the message shown when the select has no options, "No options available." by
    /// default. Like every message of the select, it takes text, a closure or an
    /// [`Expression`](crate::expression::Expression), and a blank text keeps the default.
    #[must_use]
    pub fn no_options_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.messages.no_options = message.into().or_translated_if_blank(NO_OPTIONS_MESSAGE);
        self
    }

    /// Sets the message shown when no option matches the user's search, "No options match
    /// your search." by default.
    #[must_use]
    pub fn no_search_results_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.messages.no_search_results = message
            .into()
            .or_translated_if_blank(NO_SEARCH_RESULTS_MESSAGE);
        self
    }

    /// Sets the message a select that searches the server shows before the user types, "Start
    /// typing to search" by default.
    #[must_use]
    pub fn search_prompt(mut self, message: impl Into<Prop<String>>) -> Self {
        self.messages.search_prompt = message.into().or_translated_if_blank(SEARCH_PROMPT);
        self
    }

    /// Sets the message shown while a server search loads, "Searching..." by default.
    #[must_use]
    pub fn searching_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.messages.searching = message.into().or_translated_if_blank(SEARCHING_MESSAGE);
        self
    }

    /// Sets the message the list shows once a multiple select holds its
    /// [`max_items()`](Select::max_items), in which `:count` is the maximum, "Only :count can
    /// be selected." by default.
    #[must_use]
    pub fn max_items_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.messages.max_items = message.into().or_translated_if_blank(MAX_ITEMS_MESSAGE);
        self
    }

    /// Sets the options: a list, such as `[("draft", "Draft"), ("published", "Published")]`, a
    /// closure that loads them from the [`Context`] each time the form renders, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows as the user changes the form, such
    /// as a list for each country. The list may contain [groups](SelectOption::group) of
    /// options. A local select accepts only enabled options from this list, and never a group's
    /// label. With [`SelectOptions::remote`] or [`SelectOptions::paginated`], also set
    /// [`Select::get_option_labels_using`] to label and validate chosen values. Enable
    /// [`Select::searchable`] to accept typed searches.
    ///
    /// Make each field the options depend on [`live()`](Select::live). The search and
    /// [`Context::state`] come from the browser unvalidated, so authorize with
    /// [`Context::request`] before querying with them.
    ///
    /// Each option may hold a typed value, such as a number or an enum's variant, which the form
    /// submits. Pass an enum's variants, such as `OrderStatus::VARIANTS`, when it derives
    /// [`laravel::Enum`] and implements [`HasLabel`]. Replaces [`boolean()`](Self::boolean).
    #[must_use]
    pub fn options(mut self, options: impl Into<SelectOptions>) -> Self {
        #[cfg(feature = "database")]
        {
            self.relationship.custom_options = true;
        }
        let options = options.into();
        self.options = options.initial;
        self.search = options.search;
        self.boolean_labels = None;
        self
    }

    /// Replaces the options with Yes and No, submitting `true`, `false` or `null`. The browser
    /// holds `"1"` and `"0"`.
    #[must_use]
    pub fn boolean(mut self) -> Self {
        #[cfg(feature = "database")]
        {
            self.relationship.custom_options = true;
        }
        self.options = Prop::fixed(Vec::new());
        self.search = None;
        self.boolean_labels = Some((
            Prop::translated("filament-forms::components.select.boolean.true"),
            Prop::translated("filament-forms::components.select.boolean.false"),
        ));
        self
    }

    /// Replaces the Yes label of [`boolean()`](Self::boolean).
    #[must_use]
    pub fn boolean_true_label(mut self, label: impl Into<String>) -> Self {
        if let Some((yes, _)) = &mut self.boolean_labels {
            *yes = Prop::fixed(label.into());
        }
        self
    }

    /// Replaces the No label of [`boolean()`](Self::boolean).
    #[must_use]
    pub fn boolean_false_label(mut self, label: impl Into<String>) -> Self {
        if let Some((_, no)) = &mut self.boolean_labels {
            *no = Prop::fixed(label.into());
        }
        self
    }

    /// Sets whether the user can filter the options by typing: a `bool`, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. Until you set
    /// it, a select with local options or a relationship follows [`multiple()`](Self::multiple),
    /// and remote options don't search. For a relationship, pass an array of related columns to
    /// search instead of the title column.
    #[must_use]
    pub fn searchable(mut self, searchable: impl Into<SelectSearch>) -> Self {
        let searchable = searchable.into();
        #[cfg(feature = "database")]
        {
            self.relationship.columns = searchable.columns;
        }
        self.explicit_searchable = true;
        self.searchable = searchable.enabled;
        self
    }

    /// Removes the label resolver when replacing remote options with local options.
    #[must_use]
    pub fn without_option_labels_using(mut self) -> Self {
        self.get_option_labels = None;
        self
    }

    /// Replaces the label lookup, once the select is built and any relationship has set its
    /// own, with what `batch` returns for it.
    #[must_use]
    pub(crate) fn batch_option_labels(
        mut self,
        batch: impl Fn(ResolveFn) -> ResolveFn + Send + Sync + 'static,
    ) -> Self {
        self.batch_labels = Some(Arc::new(batch));
        self
    }

    /// Sets how long typing must pause before a server search runs, 1000 milliseconds until
    /// you set it: a [`Duration`] or a closure. The browser reads it when the select first
    /// renders.
    #[must_use]
    pub fn search_debounce(mut self, debounce: impl Into<Prop<Duration>>) -> Self {
        self.search_debounce = debounce.into();
        self
    }

    /// Sets the most matching options the list shows while the user can filter it, 50 until
    /// you set it: a positive number such as `20`, a closure, or an
    /// [`Expression`](crate::expression::Expression). For paginated searches this limits
    /// each page. Otherwise it only limits what the browser shows.
    #[must_use]
    pub fn options_limit(mut self, limit: impl Into<Prop<u32>>) -> Self {
        self.options_limit = limit.into();
        self
    }

    /// Sets whether filtering loaded options matches their labels, ignoring case and accents,
    /// which it does unless this is `false`: a `bool`, a closure, or an
    /// [`Expression`](crate::expression::Expression). A server search matches in its own
    /// callback.
    #[must_use]
    pub fn search_labels(mut self, search: impl Into<Prop<bool>>) -> Self {
        self.search_labels = search.into();
        self
    }

    /// Sets whether filtering loaded options matches their values, ignoring case and accents,
    /// which it doesn't until this is `true`: a `bool`, a closure, or an
    /// [`Expression`](crate::expression::Expression).
    #[must_use]
    pub fn search_values(mut self, search: impl Into<Prop<bool>>) -> Self {
        self.search_values = search.into();
        self
    }

    /// Sets whether long option labels wrap onto more lines, which they do unless this is
    /// `false`, when they're truncated: a `bool`, a closure, or an
    /// [`Expression`](crate::expression::Expression).
    #[must_use]
    pub fn wrap_option_labels(mut self, wrap: impl Into<Prop<bool>>) -> Self {
        self.wrap_option_labels = wrap.into();
        self
    }

    /// Labels up to 100 exact chosen values in one batch, including for a single select.
    /// Return canonical options in any order, or in groups, omitting unknown or unauthorized
    /// values. Missing and disabled options fail validation. Use the same access scope as the
    /// search.
    #[must_use]
    pub fn get_option_labels_using<F, Fut>(mut self, labels: F) -> Self
    where
        F: Fn(Context, Vec<String>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.get_option_labels = Some(Arc::new(move |context, values| {
            Box::pin(labels(context, values))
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
        self.disabling.disable_when(disable);
        self
    }

    /// Sets whether choosing an option in a repeater item removes it from the same select in the
    /// repeater's other items: a single select there loses its value, and a multiple select
    /// loses the chosen options. It takes a `bool`, or a closure that works it out from the
    /// [`Context`]. While it holds, it also makes the select [`distinct()`](Self::distinct) and
    /// [`live()`](Self::live).
    #[must_use]
    pub fn fix_indistinct_state(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        self.disabling
            .fix_indistinct_state(&mut self.field, condition.clone());
        self.live(condition)
    }

    /// Inside a repeater item, disables the options chosen in the same select in the repeater's
    /// other items, except the item's own choices, alongside
    /// [`disable_option_when()`](Self::disable_option_when). Also makes the select
    /// [`distinct()`](Self::distinct) and [`live()`](Self::live). The browser asks the server
    /// to add or duplicate an item, so every item renders again.
    #[must_use]
    pub fn disable_options_when_selected_in_sibling_repeater_items(mut self) -> Self {
        self.disabling.siblings = true;

        self.distinct().live(true)
    }

    /// Sets whether the user can choose several options, which makes the value a list: a
    /// `bool`, a closure that works it out from the [`Context`] each time the form renders,
    /// validates and fills, such as for some users only, or an [`Expression`](crate::expression::Expression) that
    /// the browser follows. A value of the other shape becomes this one: a list keeps its first
    /// value, and a value becomes a list of it. Until you set it, a relationship select is
    /// multiple for a belongs-to-many relationship.
    #[must_use]
    pub fn multiple(mut self, multiple: impl Into<Prop<bool>>) -> Self {
        self.explicit_multiple = true;
        self.multiple = multiple.into();
        self
    }

    /// Sets the fewest options a multiple select accepts, such as `1`, a closure that returns
    /// `None` for no minimum, or an [`Expression`](crate::expression::Expression) that the
    /// browser follows. Without it, there's no minimum.
    /// An empty selection fails it even when the field isn't [`required()`](Select::required).
    /// A single select ignores it. Its message is `min` in
    /// [`validation_messages()`](Select::validation_messages), in which `:min` is the minimum.
    #[must_use]
    pub fn min_items(mut self, count: impl Into<Prop<Option<u32>>>) -> Self {
        self.item_count.min = count.into();
        self
    }

    /// Sets the most options a multiple select accepts, such as `3`, a closure that returns
    /// `None` for no maximum, or an [`Expression`](crate::expression::Expression) that the
    /// browser follows. Without it, there's no maximum.
    /// At the maximum, the user can't choose the other options, and the server rejects more
    /// whatever the browser sends. A single select ignores it. Its message is `max` in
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
    /// Until it's set, it's "Select an option", or none while the select is disabled.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.placeholder = Some(placeholder.into());
        self
    }

    fn has_association(&self) -> bool {
        #[cfg(feature = "database")]
        return self.field.association.is_some();
        #[cfg(not(feature = "database"))]
        false
    }

    #[cfg(feature = "database")]
    async fn relationship_over_limit(&self, context: &Context) -> laravel::Result<bool> {
        let Some(association) = &self.field.association else {
            return Ok(false);
        };
        Ok(association
            .persisted_selection(context)
            .await?
            .as_deref()
            .is_some_and(Value::is_null))
    }

    async fn loaded_options(&self, context: &Context) -> laravel::Result<Vec<SelectOption>> {
        let options = if let Some((yes, no)) = &self.boolean_labels {
            vec![
                SelectOption {
                    key: Value::Bool(true),
                    ..SelectOption::new("1", yes.resolve(context).await?)
                },
                SelectOption {
                    key: Value::Bool(false),
                    ..SelectOption::new("0", no.resolve(context).await?)
                },
            ]
        } else {
            checked_groups(self.options.resolve(context).await?)?
        };

        self.disabling
            .apply(context, &self.field.name, options)
            .await
    }

    /// The options that may hold `values`, without groups: those the label callback returns for
    /// a select that searches the server, otherwise every option.
    async fn selected_options(
        &self,
        context: &Context,
        values: &[&str],
    ) -> laravel::Result<Vec<SelectOption>> {
        let Some(get_option_labels) = &self.get_option_labels else {
            return Ok(flatten(self.loaded_options(context).await?));
        };

        if values.is_empty() {
            return Ok(Vec::new());
        }

        let options = get_option_labels(
            context.with_state(context.state().snapshot()),
            values.iter().map(|value| (*value).to_owned()).collect(),
        )
        .await?;
        let mut options = flatten(checked_groups(options)?);
        let requested: HashSet<&str> = values.iter().copied().collect();
        options.retain(|option| requested.contains(option.value.as_str()));

        let mut matched = HashMap::new();

        for mut option in options {
            option.resolve_variant();
            if matched
                .get(&option.value)
                .is_some_and(|previous| previous != &option)
            {
                return Err(laravel::Error::msg(
                    "the select label callback returned conflicting options for the same value",
                ));
            }

            matched.insert(option.value.clone(), option);
        }

        let options = values
            .iter()
            .filter_map(|value| matched.remove(*value))
            .collect();

        self.disabling
            .apply(context, &self.field.name, options)
            .await
    }

    /// [`Self::selected_options`] for validating `values` and then submitting them, which runs
    /// the select's callbacks once while the form values stay the same.
    async fn valid_options(
        &self,
        context: &Context,
        values: &[&str],
    ) -> laravel::Result<Vec<SelectOption>> {
        if self.get_option_labels.is_none()
            && self.disabling.is_local()
            && !self.disabling.siblings
            && self.options.value().is_some()
        {
            return self.selected_options(context, values).await;
        }

        let key = (
            ptr::from_ref(self) as usize,
            [
                context.container().as_str(),
                &self.field.name,
                &values.join("\0"),
            ]
            .join("\0"),
        );

        context
            .memo()
            .remember(key, context.state(), || {
                self.selected_options(context, values)
            })
            .await
    }

    async fn option_labels(
        &self,
        context: &Context,
        field: &ResolvedField,
        options: &[SelectOption],
    ) -> laravel::Result<Map<String, Value>> {
        let mut option_labels = Map::new();

        let state = context.state().get(field.state_path());
        let values = first_unique_values(Self::values(&state));
        let selected_options = if self.search.is_some() {
            self.selected_options(context, &values).await?
        } else {
            flatten(options.to_vec())
        };
        let mut labels = enabled_labels(&selected_options);
        for option in &selected_options {
            labels.entry(option.value.as_str()).or_insert(&option.label);
        }

        for value in values {
            if let Some(label) = labels.get(value) {
                option_labels.insert(value.to_owned(), serde_json::to_value(label)?);
            } else if self.search.is_some() {
                // Override any label remembered from an earlier search.
                option_labels.insert(value.to_owned(), Value::String(value.to_owned()));
            }
        }

        Ok(option_labels)
    }

    async fn ensure_searchable(&self, context: &Context) -> laravel::Result<()> {
        if !self.searchable.resolve(context).await? {
            return Err(InvalidInput::new()
                .with(
                    "arguments.search",
                    crate::localization::get("filament-forms::validation.select.not_searchable"),
                )
                .into());
        }
        Ok(())
    }

    /// The search debounce in milliseconds, unless it's under a millisecond without being zero.
    async fn search_debounce_millis(&self, context: &Context) -> laravel::Result<u32> {
        let debounce = self.search_debounce.resolve(context).await?;
        if !debounce.is_zero() && debounce < Duration::from_millis(1) {
            return Err(laravel::Error::msg(
                "search debounce must be zero or at least one millisecond",
            ));
        }

        Ok(u32::try_from(debounce.as_millis()).unwrap_or(u32::MAX))
    }

    async fn positive_options_limit(&self, context: &Context) -> laravel::Result<u32> {
        let limit = self.options_limit.resolve(context).await?;
        if limit < 1 {
            return Err(laravel::Error::msg(
                "options_limit() must be a positive integer",
            ));
        }

        Ok(limit)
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
            .field("selectable_placeholder", &self.selectable_placeholder)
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

    fn configure(&mut self) {
        #[cfg(feature = "database")]
        self.configure_relationship();
        if let Some(batch) = self.batch_labels.take()
            && let Some(labels) = self.get_option_labels.take()
        {
            self.get_option_labels = Some(batch(labels));
        }
        // As in Classic, a multiple select is searchable until `searchable(false)`.
        if !self.explicit_searchable && self.search.is_none() {
            self.searchable = self.multiple.clone();
        }
        self.configure_option_actions();
    }

    fn supports_local_items(&self) -> bool {
        self.search.is_none()
            && self.get_option_labels.is_none()
            && self.disabling.is_local()
            && !self.actions.enabled()
            && self.native.is_local()
            && self.loading_placeholder.is_local()
            && self.options.is_local()
            && self.affixes.is_local()
            && self.multiple.is_local()
            && self.placeholder.as_ref().is_none_or(Prop::is_local)
            && self.searchable.is_local()
            && self.search_debounce.value().is_some()
            && self.options_limit.is_local()
            && self.search_labels.is_local()
            && self.search_values.is_local()
            && self.wrap_option_labels.is_local()
            && self.selectable_placeholder.is_local()
            && self.item_count.min.is_local()
            && self.item_count.max.is_local()
            && self.messages.no_options.is_local()
            && self.messages.no_search_results.is_local()
            && self.messages.search_prompt.is_local()
            && self.messages.searching.is_local()
            && self.messages.max_items.is_local()
    }

    fn depends_on_sibling_items(&self) -> bool {
        self.disabling.siblings
    }

    fn has_fixed_default(&self) -> bool {
        self.default
            .as_ref()
            .is_none_or(|value| value.value().is_some())
            && self.multiple.value().is_some()
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let debounce = self.search_debounce_millis(context).await?;
            let options_limit = self.positive_options_limit(context).await?;
            let (options, option_labels) = if field.relationship_over_limit() {
                (Vec::new(), Map::new())
            } else {
                let options = self.loaded_options(context).await?;
                let labels = self.option_labels(context, field, &options).await?;
                (options, labels)
            };
            let messages = &self.messages;
            // As in Classic, a disabled select has no default placeholder.
            let placeholder = self.placeholder.clone().unwrap_or_else(|| {
                Prop::fixed(if field.disabled {
                    String::new()
                } else {
                    crate::localization::get(PLACEHOLDER)
                })
            });
            let props = self
                .affixes
                .props(Props::new(), context)
                .await?
                .prop_map("placeholder", &placeholder, context, non_empty)
                .await?
                .prop("native", &self.native, context)
                .await?
                .prop_map(
                    "loadingPlaceholder",
                    &self.loading_placeholder,
                    context,
                    non_empty,
                )
                .await?
                .prop(
                    "selectablePlaceholder",
                    &self.selectable_placeholder,
                    context,
                )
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
                .prop("multiple", &self.multiple, context)
                .await?
                .insert("searchesServer", self.search.is_some())
                .insert("optionLabels", option_labels)
                .insert("searchDebounce", debounce)
                .resolved("optionsLimit", options_limit, &self.options_limit, context)
                .prop("searchLabels", &self.search_labels, context)
                .await?
                .prop("searchValues", &self.search_values, context)
                .await?
                .prop("wrapOptionLabels", &self.wrap_option_labels, context)
                .await?
                .prop_map("maxItemsMessage", &messages.max_items, context, non_empty)
                .await?;
            let mut props = self.item_count.props(props, context).await?;
            if self.actions.enabled() {
                props = props.insert("managesOptions", true);
            }
            if matches!(self.search, Some(SearchFn::Paginated(_))) {
                props = props.insert("searchesPages", true);
            }

            // The server decides whether a relationship's first page is empty, so it resolves
            // the setting rather than letting the browser follow an expression.
            let props = if self.has_association() {
                props.insert("searchable", self.searchable.resolve(context).await?)
            } else {
                props.prop("searchable", &self.searchable, context).await?
            };

            Ok(if field.relationship_over_limit() {
                props.insert("options", options).insert("multiple", true)
            } else if self.disabling.configured() {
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

    /// A filled number or boolean becomes its option's text, `"1"` or `"0"` for a bool in a
    /// [`Select::boolean`], so a record's integer ID finds its option, and a value of the other
    /// shape becomes this one's: a list keeps its first value, and a value becomes a list of
    /// it. Other shapes are left for validation to reject.
    fn browser_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let multiple = self.multiple.resolve(context).await?;
            let value = if self.boolean_labels.is_some() {
                boolean_text(value)
            } else {
                value
            };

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
            if (self.search.is_some() || self.has_association()) && values.len() > MAX_LABELS {
                return Ok(Some(lang::replace(
                    &lang::translate("The :attribute field must not have more than :max items."),
                    &[
                        (
                            "attribute",
                            lang::translate(&field.validation_label()).into_owned(),
                        ),
                        ("max", MAX_LABELS.to_string()),
                    ],
                )));
            }

            if multiple
                && let Some(error) = self.item_count.error(context, field, values.len()).await?
            {
                return Ok(Some(error));
            }

            let options = self.valid_options(context, &values).await?;
            let labels = enabled_labels(&options);

            for value in values {
                if !labels.contains_key(value) {
                    return invalid();
                }
            }

            Ok(None)
        })
    }

    fn inspected_settings(&self) -> Vec<(&'static str, &Prop<bool>)> {
        vec![
            ("required", &self.field.required),
            ("hidden", &self.field.hidden),
            ("disabled", &self.field.disabled),
            ("multiple", &self.multiple),
        ]
    }

    /// A fixed multiple select with a fixed minimum number of items rejects a missing value.
    fn requires_value(&self) -> bool {
        self.multiple.value() == Some(&true)
            && self
                .item_count
                .min
                .value()
                .copied()
                .flatten()
                .is_some_and(|min| min > 0)
    }

    fn has_default(&self) -> bool {
        self.default
            .as_ref()
            .is_some_and(|default| default.value().is_none_or(fills))
    }

    /// Lists fixed options unless the server searches or labels them. A required multiple
    /// select needs at least one.
    fn json_schema(&self, required: bool) -> Value {
        let Some(&multiple) = self.multiple.value() else {
            return json!({});
        };
        let mut value = json!({"type": "string"});
        if self.search.is_none()
            && self.get_option_labels.is_none()
            && let Some(values) = fixed_values(
                self.options.value().map(Vec::as_slice),
                self.boolean_labels.is_some(),
            )
        {
            value["enum"] = json!(values);
        }
        if !multiple {
            return value;
        }

        let mut schema = json!({"type": "array", "items": value, "uniqueItems": true});
        let min = self.item_count.min.value().copied().flatten().unwrap_or(0);
        let min = min.max(u32::from(required));
        if min > 0 {
            schema["minItems"] = json!(min);
        }
        if let Some(max) = self.item_count.max.value().copied().flatten() {
            schema["maxItems"] = json!(max);
        }
        schema
    }

    /// Each chosen value becomes its enabled option's [`SelectOption::key`], or a bool for
    /// [`Select::boolean`]. It converts after validation, so rules compare the text the browser
    /// holds. A value that isn't an option's stays as it is.
    fn submit_value<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let mut values = Self::values(&value);
            if values.is_empty() {
                return Ok(value);
            }

            // Validation bounds the values, but a repeater item's snapshot submits without it.
            if self.search.is_some() {
                values = first_unique_values(values);
            }

            let options = self.valid_options(context, &values).await?;
            Ok(match value {
                Value::Array(items) => Value::Array(submitted_choices(items, options)),
                value => submitted_choice(value, options),
            })
        })
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        #[derive(Deserialize)]
        struct Search {
            search: Option<String>,
        }

        #[derive(Deserialize)]
        struct SearchPage {
            #[serde(deserialize_with = "Option::deserialize")]
            search: Option<String>,
            page: NonZeroU32,
        }

        let mut methods = BTreeMap::new();

        if let Some(SearchFn::All(search_using)) = self.search.clone() {
            let select = self.clone();
            methods.insert(
                "search".to_owned(),
                Method::new(move |context: Context, arguments: Search| {
                    let search_using = Arc::clone(&search_using);
                    let select = select.clone();

                    async move {
                        let Some(search) = arguments.search else {
                            return Err(InvalidInput::new()
                                .with(
                                    "arguments.search",
                                    lang::replace(
                                        &lang::translate("The :attribute field is required."),
                                        &[("attribute", lang::translate("search").into_owned())],
                                    ),
                                )
                                .into());
                        };

                        select.ensure_searchable(&context).await?;
                        #[cfg(feature = "database")]
                        if select.relationship_over_limit(&context).await? {
                            return Ok(Vec::new());
                        }
                        let options =
                            search_using(context.with_state(context.state().snapshot()), search)
                                .await?;
                        select
                            .disabling
                            .apply(&context, &select.field.name, checked_groups(options)?)
                            .await
                    }
                }),
            );
        }

        if let Some(SearchFn::Paginated(search_using)) = self.search.clone() {
            let select = self.clone();
            methods.insert(
                "optionsPage".to_owned(),
                Method::new(move |context: Context, arguments: SearchPage| {
                    let search_using = Arc::clone(&search_using);
                    let select = select.clone();

                    async move {
                        if arguments.search.is_some() {
                            select.ensure_searchable(&context).await?;
                        }
                        #[cfg(feature = "database")]
                        if select.relationship_over_limit(&context).await? {
                            return Ok(SelectOptionPage::new(Vec::<SelectOption>::new(), false));
                        }
                        let per_page = select.positive_options_limit(&context).await?;
                        let results = search_using(
                            context.with_state(context.state().snapshot()),
                            arguments.search,
                            arguments.page.get().into(),
                            per_page.into(),
                        )
                        .await?;
                        let options = checked_groups(results.options)?;
                        let count: usize = options
                            .iter()
                            .map(|option| option.options().map_or(1, <[_]>::len))
                            .sum();
                        if count > per_page as usize {
                            return Err(laravel::Error::msg(
                                "a search page cannot exceed options_limit()",
                            ));
                        }

                        Ok(SelectOptionPage {
                            options: select
                                .disabling
                                .apply(&context, &select.field.name, options)
                                .await?,
                            has_more: results.has_more,
                        })
                    }
                }),
            );
        }

        methods
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        let mut problems = Vec::new();

        #[cfg(feature = "database")]
        if self.relationship.requires_relationship() {
            problems.push("relationship option settings require relationship() or relationship_without_title()".to_owned());
        }

        if self.search.is_some() != self.get_option_labels.is_some() {
            problems.push("a select must configure remote options() and get_option_labels_using() together; the label callback validates chosen values".to_owned());
        }

        if self
            .options
            .value()
            .is_some_and(|options| has_nested_groups(options))
        {
            problems.push(
                "its options() has a group inside a group; groups cannot contain groups".to_owned(),
            );
        }

        if self.options_limit.value() == Some(&0) {
            problems.push("options_limit() must be a positive integer".to_owned());
        }

        problems.extend(self.item_count.problems());

        if self.search_debounce.is_expression() {
            problems.push(
                "search_debounce() takes a duration or a closure, not an expression".to_owned(),
            );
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

impl<Kind> SelectDefault<Kind> {
    pub(super) fn into_prop(self) -> Prop<Value> {
        self.0
    }
}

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
pub(super) const MAX_LABELS: usize = 100;

/// The label of each enabled option, by value, so a list of chosen values finds theirs without
/// scanning the options for each. The first enabled option with a value gives its label.
fn enabled_labels(options: &[SelectOption]) -> HashMap<&str, &SelectOptionLabel> {
    let mut labels = HashMap::new();

    for option in options.iter().filter(|option| !option.disabled) {
        labels.entry(option.value.as_str()).or_insert(&option.label);
    }

    labels
}

/// The distinct values of fixed options that aren't disabled, in order, or `None` when a callback
/// or expression supplies them. Ignores `disable_option_when()` conditions, which may depend on
/// the form.
pub(super) fn fixed_values(options: Option<&[SelectOption]>, boolean: bool) -> Option<Vec<String>> {
    if boolean {
        return Some(vec!["1".to_owned(), "0".to_owned()]);
    }
    let mut seen = BTreeSet::new();
    Some(
        options?
            .iter()
            .flat_map(|option| option.options.as_deref().unwrap_or(slice::from_ref(option)))
            .filter(|option| !option.disabled && seen.insert(option.value.as_str()))
            .map(|option| option.value.clone())
            .collect(),
    )
}

/// The first [`MAX_LABELS`] distinct values, in order. The browser decides which values the
/// state holds, and each label lookup may query the database.
fn first_unique_values(mut values: Vec<&str>) -> Vec<&str> {
    let mut seen = BTreeSet::new();
    values.retain(|value| seen.insert(*value));
    values.truncate(MAX_LABELS);

    values
}

pub(super) fn submitted_choice(value: Value, options: Vec<SelectOption>) -> Value {
    // An enabled option wins a shared value, but a field submitted while disabled or
    // hidden can hold a disabled option's value without validation.
    options
        .into_iter()
        .filter(|option| value == option.value)
        .min_by_key(|option| option.disabled)
        .map_or(value, |option| option.key)
}

/// Each of `items` as its option's [`SelectOption::key`], or unchanged when it isn't an option's
/// value.
pub(super) fn submitted_choices(items: Vec<Value>, mut options: Vec<SelectOption>) -> Vec<Value> {
    // An enabled option wins a shared value, but a field submitted while disabled or hidden can
    // hold a disabled option's value without validation.
    options.sort_by_key(|option| option.disabled);
    let mut keys = HashMap::new();
    for option in options {
        keys.entry(option.value).or_insert(option.key);
    }

    items
        .into_iter()
        .map(|item| match item.as_str().and_then(|text| keys.get(text)) {
            Some(key) => key.clone(),
            None => item,
        })
        .collect()
}

/// A bool, or each bool in a list, as `"1"` or `"0"`.
pub(super) fn boolean_text(value: Value) -> Value {
    match value {
        Value::Bool(boolean) => Value::String(u8::from(boolean).to_string()),
        Value::Array(values) => Value::Array(values.into_iter().map(boolean_text).collect()),
        value => value,
    }
}

/// `options`, unless a group contains a group.
fn checked_groups(options: Vec<SelectOption>) -> laravel::Result<Vec<SelectOption>> {
    if has_nested_groups(&options) {
        return Err(laravel::Error::msg(
            "a select option group contains a group; groups cannot contain groups",
        ));
    }

    Ok(options)
}

/// Whether a group in `options` contains a group.
fn has_nested_groups(options: &[SelectOption]) -> bool {
    options
        .iter()
        .filter_map(SelectOption::options)
        .flatten()
        .any(|option| option.options.is_some())
}

/// The options of `options` with each group replaced by its own options.
fn flatten(options: Vec<SelectOption>) -> Vec<SelectOption> {
    options
        .into_iter()
        .flat_map(|option| match option.options {
            Some(group) => group,
            None => vec![option],
        })
        .collect()
}
