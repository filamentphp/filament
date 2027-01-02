use std::collections::BTreeMap;
use std::sync::Arc;
use std::time::Duration;

use laravel::auth::Access;
#[cfg(feature = "database")]
use laravel::db::Builder;
#[cfg(feature = "database")]
use laravel::model::{Model, Relation};
use laravel::validation::Rule;
use serde::de::DeserializeOwned;
use serde_json::Value;

use super::Column;
use super::editable_column::{EditableColumn, editable_column_builders, page_key};
#[cfg(feature = "database")]
use crate::forms::SelectOptionLabel;
use crate::forms::{
    Field, FormState, ResolveFn, Select, SelectOption, SelectOptions, SelectSearch,
};
use crate::props::Prop;
use crate::resources::AttributeName;
use crate::{Attribute, Attributes, Context};

/// The props of the select that a cell shows, leaving out its field wrapper.
const SELECT_PROPS: &[&str] = &[
    "placeholder",
    "native",
    "loadingPlaceholder",
    "searchable",
    "searchesServer",
    "searchesPages",
    "options",
    "optionLabels",
    "searchDebounce",
    "optionsLimit",
    "searchLabels",
    "searchValues",
    "wrapOptionLabels",
    "selectablePlaceholder",
    "noOptionsMessage",
    "noSearchResultsMessage",
    "searchPrompt",
    "searchingMessage",
];

/// A select that saves one option on its own row when changed.
///
/// A closure's options, and a remote source's starting options, load once per request for the
/// column, for each combination of the values of the fields its attribute depends on.
#[derive(Debug)]
pub struct SelectColumn<A = Context> {
    column: Column<A>,
    edit: EditableColumn<Select>,
    /// Whether the column replaces the attribute's options.
    has_options: bool,
    /// The column's own options, unless they come from a relationship.
    options: Option<SelectOptions>,
    remember_options: Option<Prop<bool>>,
}

editable_column_builders!(@methods SelectColumn, Select, "select-column", [T: DeserializeOwned + 'static,], T, [has_options, options, remember_options]);

impl<A> SelectColumn<A> {
    /// Sets the options as [`Select::options`] does, replacing the attribute's. With
    /// [`SelectOptions::remote`] or [`SelectOptions::paginated`], also set
    /// [`get_option_labels_using()`](Self::get_option_labels_using).
    #[must_use]
    pub fn options(mut self, options: impl Into<SelectOptions>) -> Self {
        self.has_options = true;
        self.options = Some(options.into());
        self
    }

    /// Uses a native select, which it does by default. Searchable selects always use the
    /// enhanced control.
    #[must_use]
    pub fn native(mut self, native: impl Into<Prop<bool>>) -> Self {
        self.edit.field = self.edit.field.native(native);
        self
    }

    /// Sets whether the user can filter the options by typing, as [`Select::searchable`] does.
    /// For a relationship, pass an array of related columns to search.
    #[must_use]
    pub fn searchable_options(mut self, searchable: impl Into<SelectSearch>) -> Self {
        self.edit.field = self.edit.field.searchable(searchable);
        self
    }

    /// Labels the chosen values of options that search the server, as
    /// [`Select::get_option_labels_using`] does. Missing and disabled options fail validation.
    #[must_use]
    pub fn get_option_labels_using<F, Fut>(mut self, labels: F) -> Self
    where
        F: Fn(Context, Vec<String>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.edit.field = self.edit.field.get_option_labels_using(labels);
        self
    }

    /// Removes the label callback.
    #[must_use]
    pub fn without_option_labels_using(mut self) -> Self {
        self.edit.field = self.edit.field.without_option_labels_using();
        self
    }

    /// Sets the message shown when there are no options.
    #[must_use]
    pub fn no_options_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.edit.field = self.edit.field.no_options_message(message);
        self
    }

    /// Sets the message shown when no option matches the search.
    #[must_use]
    pub fn no_options_search_results_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.edit.field = self.edit.field.no_search_results_message(message);
        self
    }

    /// Sets the message shown before the user types in a select that searches the server.
    #[must_use]
    pub fn options_search_prompt(mut self, message: impl Into<Prop<String>>) -> Self {
        self.edit.field = self.edit.field.search_prompt(message);
        self
    }

    /// Sets the message shown while a server search loads.
    #[must_use]
    pub fn options_searching_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.edit.field = self.edit.field.searching_message(message);
        self
    }

    /// Sets how long typing must pause before a server search runs, 1000 milliseconds by
    /// default.
    #[must_use]
    pub fn options_search_debounce(mut self, debounce: impl Into<Prop<Duration>>) -> Self {
        self.edit.field = self.edit.field.search_debounce(debounce);
        self
    }

    /// Sets whether filtering the loaded options matches their labels, which it does by default.
    #[must_use]
    pub fn search_option_labels(mut self, search: impl Into<Prop<bool>>) -> Self {
        self.edit.field = self.edit.field.search_labels(search);
        self
    }

    /// Sets whether filtering the loaded options matches their values.
    #[must_use]
    pub fn search_option_values(mut self, search: impl Into<Prop<bool>>) -> Self {
        self.edit.field = self.edit.field.search_values(search);
        self
    }

    /// Sets whether a relationship search ignores case, which it does by default.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn force_options_search_case_insensitive(
        mut self,
        insensitive: impl Into<Prop<bool>>,
    ) -> Self {
        self.edit.field = self.edit.field.force_search_case_insensitive(insensitive);
        self
    }

    /// Sets the most matching options the list shows, 50 by default.
    #[must_use]
    pub fn options_limit(mut self, limit: impl Into<Prop<u32>>) -> Self {
        self.edit.field = self.edit.field.options_limit(limit);
        self
    }

    /// Sets whether long option labels wrap, which they do by default.
    #[must_use]
    pub fn wrap_option_labels(mut self, wrap: impl Into<Prop<bool>>) -> Self {
        self.edit.field = self.edit.field.wrap_option_labels(wrap);
        self
    }

    /// Sets whether the user can return the cell to its placeholder, which they can by default.
    #[must_use]
    pub fn selectable_placeholder(mut self, selectable: impl Into<Prop<bool>>) -> Self {
        self.edit.field = self.edit.field.selectable_placeholder(selectable);
        self
    }

    /// Sets the text shown when nothing is chosen, "Select an option" by default.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.edit.field = self.edit.field.placeholder(placeholder);
        self
    }

    /// Disables each option when the callback returns true for its value and label.
    #[must_use]
    pub fn disable_option_when<F, Fut>(mut self, disable: F) -> Self
    where
        F: Fn(Context, String, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
    {
        self.edit.field = self.edit.field.disable_option_when(disable);
        self
    }

    /// Chooses a related record of a belongs-to relationship, as [`Select::relationship`] does,
    /// with `title` as each option's label.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn options_relationship<M: Model, N: Model, R>(
        mut self,
        relation: R,
        title: impl Into<Prop<AttributeName<String>>>,
    ) -> Self
    where
        R: Relation<M, Related = N>,
    {
        self.has_options = true;
        self.options = None;
        self.edit.field = self.edit.field.relationship(relation, title);
        self
    }

    /// Chooses a related record as [`options_relationship()`](Self::options_relationship) does,
    /// labelled by [`get_option_label_from_record_using()`](Self::get_option_label_from_record_using).
    #[cfg(feature = "database")]
    #[must_use]
    pub fn options_relationship_without_title<M: Model, N: Model, R>(mut self, relation: R) -> Self
    where
        R: Relation<M, Related = N>,
    {
        self.has_options = true;
        self.options = None;
        self.edit.field = self.edit.field.relationship_without_title(relation);
        self
    }

    /// Changes the query for the relationship's options, their labels and the check on save.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn options_relationship_modify_query_using<N: Model, F, Fut>(mut self, modify: F) -> Self
    where
        F: Fn(Context, Builder<N>, Option<String>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Builder<N>>> + Send + 'static,
    {
        self.edit.field = self.edit.field.relationship_modify_query_using(modify);
        self
    }

    /// Decides whether a related record may be shown and chosen.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn authorize_option_using<N: Model, F, Fut, D>(mut self, authorize: F) -> Self
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<D>> + Send + 'static,
        D: Into<Access>,
    {
        self.edit.field = self.edit.field.authorize_option_using(authorize);
        self
    }

    /// Removes the `authorize_option_using()` restriction.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_authorize_option_using(mut self) -> Self {
        self.edit.field = self.edit.field.without_authorize_option_using();
        self
    }

    /// Builds each option's label from its related record instead of the title column.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn get_option_label_from_record_using<N: Model, F, Fut, L>(mut self, label: F) -> Self
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<L>> + Send + 'static,
        L: Into<SelectOptionLabel>,
    {
        self.edit.field = self.edit.field.get_option_label_from_record_using(label);
        self
    }

    /// Restores the relationship's title column as the label.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_get_option_label_from_record_using(mut self) -> Self {
        self.edit.field = self.edit.field.without_get_option_label_from_record_using();
        self
    }

    /// Loads the first page of a searchable relationship's options before the user types.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn preload_options(mut self, preload: impl Into<Prop<bool>>) -> Self {
        self.edit.field = self.edit.field.preload(preload);
        self
    }

    /// Sets whether a closure's options load once per request for the column, which they do
    /// by default. Pass `false` when they depend on the row's record or the cell's own value.
    #[must_use]
    pub fn remember_options(mut self, remember: impl Into<Prop<bool>>) -> Self {
        self.remember_options = Some(remember.into());
        self
    }
}

impl<A> From<SelectColumn<A>> for Column<A> {
    fn from(mut column: SelectColumn<A>) -> Self {
        let attribute = column.column.cell.attribute_case.clone();
        let source = if column.has_options {
            column.options
        } else {
            attribute
                .as_deref()
                .and_then(Attribute::option_list)
                .cloned()
                .map(SelectOptions::from)
        };
        let dependencies = attribute
            .as_deref()
            .map_or_default(|attribute| attribute.dependencies.clone());
        let remember = column.remember_options;
        // The rows' chosen labels load together, with one lookup for the page.
        let page = Arc::new(0);
        column.edit.page = Some(Arc::clone(&page));
        let own = column.edit.field.base().name.clone();
        column.edit.field = column.edit.field.batch_option_labels({
            let remember = remember.clone();
            let dependencies: Vec<String> = dependencies
                .iter()
                .filter(|name| **name != own)
                .cloned()
                .collect();
            move |labels| {
                batched(
                    labels,
                    Arc::clone(&page),
                    remember.clone(),
                    dependencies.clone(),
                )
            }
        });
        if let Some(source) = source {
            // A remote source loads only its starting options once; each search still runs.
            column.edit.field = column.edit.field.options(source.map_initial(|initial| {
                if initial.is_local() {
                    initial
                } else {
                    remembered(initial, remember, dependencies)
                }
            }));
        }
        // A cell holds one value.
        column.edit.field = column.edit.field.multiple(false);
        column.edit.props = SELECT_PROPS;
        let cell = &mut column.column.cell;
        column.edit.build(cell);
        if let Some(edit) = &cell.editable
            && let Err(problems) = edit.field.validate()
        {
            panic!(
                "select column [{}]: {}",
                cell.name.name,
                problems.join("; ")
            );
        }
        column.column
    }
}

/// `labels`, labelling at once the chosen values of every cell of the page that `page`
/// identifies with the same `dependencies`' values, unless `remember` is `false`.
fn batched(
    labels: ResolveFn,
    page: Arc<u8>,
    remember: Option<Prop<bool>>,
    dependencies: Vec<String>,
) -> ResolveFn {
    Arc::new(move |context: Context, values: Vec<String>| {
        let labels = Arc::clone(&labels);
        let page = Arc::clone(&page);
        let remember = remember.clone();
        let dependencies = dependencies.clone();
        Box::pin(async move {
            if let Some(remember) = &remember
                && !remember.resolve(&context).await?
            {
                return labels(context, values).await;
            }
            let state = dependencies
                .iter()
                .map(|name| (name.clone(), context.state().get(name)))
                .collect();
            let (id, key) = page_key(&page, state);
            let Some(chosen) = context
                .memo()
                .recall::<Vec<String>>(&(id, key.clone()))
                .filter(|chosen| values.iter().all(|value| chosen.contains(value)))
            else {
                return labels(context, values).await;
            };
            context
                .memo()
                .remember(
                    (id, format!("{key}\0labels")),
                    &FormState::default(),
                    || labels(context.clone(), chosen),
                )
                .await
        })
    })
}

/// `source`, loaded once per request for each combination of the `dependencies`' values, unless
/// `remember` is `false`.
fn remembered(
    source: Prop<Vec<SelectOption>>,
    remember: Option<Prop<bool>>,
    dependencies: Vec<String>,
) -> Prop<Vec<SelectOption>> {
    let source = Arc::new(source);
    Prop::from(move |context: Context| {
        let source = Arc::clone(&source);
        let remember = remember.clone();
        let dependencies = dependencies.clone();
        async move {
            if let Some(remember) = &remember
                && !remember.resolve(&context).await?
            {
                return source.resolve(&context).await;
            }
            let values: Vec<Value> = dependencies
                .iter()
                .map(|name| context.state().get(name))
                .collect();
            let key = (
                Arc::as_ptr(&source) as usize,
                format!("select-column\0{}", Value::Array(values)),
            );
            context
                .memo()
                .remember(key, &FormState::default(), || source.resolve(&context))
                .await
        }
    })
}
