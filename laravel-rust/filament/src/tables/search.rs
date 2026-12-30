use std::collections::BTreeSet;
use std::sync::Arc;
use std::time::Duration;

#[cfg(feature = "database")]
use laravel::{db::Builder, model::Model};
use serde_json::Value;

use super::{Column, Table};
use crate::Context;
use crate::props::Prop;
#[cfg(feature = "database")]
use crate::resources::search::SearchQuery;
use crate::resources::search::{ListSearch, Targets};
use crate::resources::{AttributeName, IntoAttributeNames, Rule};

const DEFAULT_PLACEHOLDER: &str = "filament-tables::table.fields.search.placeholder";
const DEFAULT_DEBOUNCE: Duration = Duration::from_millis(500);

/// A column's search flag, caller-dependent rule, field or list of fields. `Kind` is inferred.
pub trait IntoSearchable<A, Kind> {
    #[doc(hidden)]
    fn into_searchable(self) -> (Rule<A, bool>, Option<Vec<AttributeName>>);
}

impl<A, T: Into<Rule<A, bool>>> IntoSearchable<A, ()> for T {
    fn into_searchable(self) -> (Rule<A, bool>, Option<Vec<AttributeName>>) {
        (self.into(), None)
    }
}

impl<A, T: Into<AttributeName>> IntoSearchable<A, AttributeName> for T {
    fn into_searchable(self) -> (Rule<A, bool>, Option<Vec<AttributeName>>) {
        (true.into(), Some(vec![self.into()]))
    }
}

impl<A, T: IntoAttributeNames<'static, Kind>, Kind> IntoSearchable<A, (Kind,)> for T {
    fn into_searchable(self) -> (Rule<A, bool>, Option<Vec<AttributeName>>) {
        (true.into(), Some(self.into_attribute_names()))
    }
}

pub(super) struct ColumnSearch<A> {
    enabled: Rule<A, bool>,
    columns: Option<Vec<AttributeName>>,
    global: bool,
    individual: bool,
    #[cfg(feature = "database")]
    query: Option<Arc<SearchQuery<A>>>,
}

impl<A> Default for ColumnSearch<A> {
    fn default() -> Self {
        Self {
            enabled: true.into(),
            columns: None,
            global: true,
            individual: false,
            #[cfg(feature = "database")]
            query: None,
        }
    }
}

impl<A> Column<A> {
    /// Enables search or chooses alternative fields, replacing earlier search settings.
    #[must_use]
    pub fn searchable<Kind>(mut self, condition: impl IntoSearchable<A, Kind>) -> Self {
        let (enabled, columns) = condition.into_searchable();
        self.search = Some(ColumnSearch {
            enabled,
            columns,
            ..ColumnSearch::default()
        });
        self
    }

    /// Adds an individual search input for this column.
    #[must_use]
    pub fn searchable_is_individual(mut self, condition: bool) -> Self {
        self.search.get_or_insert_default().individual = condition;
        self
    }

    /// Includes this column in global searches, enabled by default for searchable columns.
    #[must_use]
    pub fn searchable_is_global(mut self, condition: bool) -> Self {
        self.search.get_or_insert_default().global = condition;
        self
    }

    #[cfg(feature = "database")]
    pub(crate) fn mapped_search_columns(&self) -> impl Iterator<Item = AttributeName> + '_ {
        self.search
            .as_ref()
            .filter(|search| search.query.is_none())
            .and_then(|search| search.columns.as_ref())
            .into_iter()
            .flatten()
            .copied()
    }

    /// Matches this column with a custom query for each search word.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn searchable_query<M: Model>(
        mut self,
        modify: impl Fn(&A, Builder<M>, &str) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.search.get_or_insert_default().query = Some(SearchQuery::new(modify));
        self
    }

    /// Overrides word splitting for this column's individual search only.
    #[must_use]
    pub fn split_individual_search_terms(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.split_individual_search_terms = Some(Arc::new(condition.into()));
        self
    }

    /// Restores the table's word splitting setting.
    #[must_use]
    pub fn without_split_individual_search_terms(mut self) -> Self {
        self.split_individual_search_terms = None;
        self
    }
}

/// A table's global search flag or list of additional fields. `Kind` is inferred.
pub trait IntoTableSearchable<Kind> {
    #[doc(hidden)]
    fn into_table_searchable(self) -> (bool, Option<Vec<AttributeName>>);
}

impl IntoTableSearchable<()> for bool {
    fn into_table_searchable(self) -> (bool, Option<Vec<AttributeName>>) {
        (self, (!self).then(Vec::new))
    }
}

impl<T: IntoAttributeNames<'static, Kind>, Kind> IntoTableSearchable<(Kind,)> for T {
    fn into_table_searchable(self) -> (bool, Option<Vec<AttributeName>>) {
        let columns = self.into_attribute_names();
        (!columns.is_empty(), Some(columns))
    }
}

pub(super) struct TableSearch<A> {
    enabled: Option<bool>,
    extra: Vec<AttributeName>,
    #[cfg(feature = "database")]
    queries: Vec<Arc<SearchQuery<A>>>,
    #[cfg(feature = "database")]
    using: Option<Arc<SearchQuery<A>>>,
    split: Option<Arc<Rule<A, bool>>>,
    placeholder: Prop<String>,
    debounce: Prop<Duration>,
    on_blur: Rule<A, bool>,
}

impl<A> Default for TableSearch<A> {
    fn default() -> Self {
        Self {
            enabled: None,
            extra: Vec::new(),
            #[cfg(feature = "database")]
            queries: Vec::new(),
            #[cfg(feature = "database")]
            using: None,
            split: None,
            placeholder: Prop::translated(DEFAULT_PLACEHOLDER),
            debounce: DEFAULT_DEBOUNCE.into(),
            on_blur: false.into(),
        }
    }
}

impl<A> TableSearch<A> {
    pub async fn render(
        &self,
        context: &Context,
        access: &A,
        search: &ListSearch<A>,
        result: &mut Value,
    ) -> laravel::Result<()> {
        if search.enabled {
            if self.placeholder.is_expression() {
                return Err(laravel::Error::msg(
                    "search_placeholder() takes a string or a closure, not an expression",
                ));
            }
            result["searchable"] = true.into();
            result["searchPlaceholder"] = self.placeholder.resolve(context).await?.into();
        }
        if search.enabled || !search.individual.is_empty() {
            if self.debounce.is_expression() {
                return Err(laravel::Error::msg(
                    "search_debounce() takes a duration or a closure, not an expression",
                ));
            }
            let delay = self.debounce.resolve(context).await?;
            let milliseconds = u64::try_from(delay.as_millis())
                .ok()
                .filter(|&value| Duration::from_millis(value) == delay)
                .ok_or_else(|| laravel::Error::msg("search debounce must be whole milliseconds"))?;
            result["searchDebounce"] = milliseconds.into();
            result["searchOnBlur"] = (self.on_blur.0)(access).into();
        }
        if let Some(term) = &search.search {
            result["search"] = term.clone().into();
        }
        if !search.column_searches.is_empty() {
            result["columnSearches"] = serde_json::to_value(&search.column_searches)?;
        }
        Ok(())
    }
}

impl<A> Table<A> {
    /// Controls global search or sets its extra fields. `false` and `[]` clear extra targets.
    #[must_use]
    pub fn searchable<Kind>(mut self, condition: impl IntoTableSearchable<Kind>) -> Self {
        let (enabled, columns) = condition.into_table_searchable();
        self.search.enabled = Some(enabled);
        if let Some(columns) = columns {
            self.search.extra = columns;
            #[cfg(feature = "database")]
            self.search.queries.clear();
        }
        self
    }

    /// Adds another per-word alternative to the global search.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn searchable_query<M: Model>(
        mut self,
        modify: impl Fn(&A, Builder<M>, &str) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.search.enabled = Some(true);
        self.search.queries.push(SearchQuery::new(modify));
        self
    }

    /// Replaces global matching with a query receiving the entire trimmed search.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn search_using<M: Model>(
        mut self,
        modify: impl Fn(&A, Builder<M>, &str) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.search.using = Some(SearchQuery::new(modify));
        self
    }

    /// Restores built-in global matching.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_search_using(mut self) -> Self {
        self.search.using = None;
        self
    }

    /// Matches words separately by default. Pass `false` to match the entire input.
    #[must_use]
    pub fn split_search_terms(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.search.split = Some(Arc::new(condition.into()));
        self
    }

    /// Replaces the global search input's placeholder.
    #[must_use]
    pub fn search_placeholder(mut self, value: impl Into<Prop<String>>) -> Self {
        self.search.placeholder = value.into();
        self
    }

    /// Restores the default global search placeholder.
    #[must_use]
    pub fn without_search_placeholder(self) -> Self {
        self.search_placeholder(Prop::translated(DEFAULT_PLACEHOLDER))
    }

    /// Sets the delay after typing for all search inputs in whole milliseconds, including zero.
    #[must_use]
    pub fn search_debounce(mut self, delay: impl Into<Prop<Duration>>) -> Self {
        self.search.debounce = delay.into();
        self
    }

    /// Restores the default delay of 500 milliseconds.
    #[must_use]
    pub fn without_search_debounce(self) -> Self {
        self.search_debounce(DEFAULT_DEBOUNCE)
    }

    /// Waits for the user to leave the input or press Enter before searching.
    #[must_use]
    pub fn search_on_blur(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.search.on_blur = condition.into();
        self
    }

    #[cfg(feature = "database")]
    pub(crate) fn search_columns(&self) -> impl Iterator<Item = AttributeName> + '_ {
        self.search
            .extra
            .iter()
            .chain(
                self.columns
                    .iter()
                    .filter(|column| {
                        column.search.is_some() && (column.cell.bound() || column.cell.related())
                    })
                    .map(|column| &column.cell.name),
            )
            .chain(
                self.columns
                    .iter()
                    .filter_map(|column| {
                        let search = column.search.as_ref()?;
                        if search.query.is_some()
                            || column.cell.related() && column.cell.name.name.contains('.')
                        {
                            return None;
                        }
                        search.columns.as_ref()
                    })
                    .flatten(),
            )
            .copied()
    }

    #[cfg(feature = "database")]
    pub(crate) async fn narrow_source_search(
        &self,
        access: &A,
        list: &mut crate::resources::ResolvedList<A>,
    ) -> laravel::Result<()> {
        let selected = self
            .resolve_search(access, None, &list.denied_columns, &list.hidden_columns)
            .await?;
        let search = &mut list.search;
        if selected.using.is_some()
            || !selected.global.queries.is_empty()
            || selected
                .global
                .columns
                .iter()
                .any(|name| !search.global.columns.contains(name))
            || selected.individual.iter().any(|(name, targets)| {
                !targets.queries.is_empty()
                    || targets.columns != [*name]
                    || !search.individual.contains_key(name)
            })
            || self.search.enabled == Some(true) && !search.enabled
        {
            return Err(laravel::Error::msg("unsupported data source search"));
        }
        if self.search.enabled == Some(false) {
            search.global.columns.clear();
        } else if selected.enabled {
            search
                .global
                .columns
                .retain(|name| selected.global.columns.contains(name));
        }
        if !selected.individual.is_empty() {
            search
                .individual
                .retain(|name, _| selected.individual.contains_key(name));
        }
        Ok(())
    }

    pub(crate) async fn resolve_search(
        &self,
        access: &A,
        fields: Option<(&BTreeSet<String>, &BTreeSet<&str>)>,
        denied: &BTreeSet<&str>,
        hidden: &BTreeSet<&str>,
    ) -> laravel::Result<ListSearch<A>> {
        let mut search = ListSearch::new(self.search.split.clone());
        // Standalone providers may search undeclared fields, but aliases and extra targets
        // must respect the same denials as the bound columns they refer to.
        let allowed = |name: &str| {
            !denied.contains(name) && fields.is_none_or(|(available, _)| available.contains(name))
        };
        for column in &self.columns {
            let Some(setting) = &column.search else {
                continue;
            };
            let name = column.cell.name.name;
            #[cfg(feature = "database")]
            let related = fields.is_some() && column.cell.related();
            #[cfg(not(feature = "database"))]
            let related = false;
            if denied.contains(name)
                || hidden.contains(name)
                || related && !allowed(name)
                || column.cell.bound()
                    && fields.is_some_and(|(available, visible)| {
                        !available.contains(name) || !visible.contains(name)
                    })
                || !(setting.enabled.0)(access)
            {
                continue;
            }
            if fields.is_some() && !column.cell.bound() && !column.cell.can_view_column().await? {
                continue;
            }
            let mut targets = Targets::new(column.split_individual_search_terms.clone());
            #[cfg(feature = "database")]
            if let Some(query) = &setting.query {
                targets.queries.push((Some(name), Arc::clone(query)));
            }
            if targets.is_empty() {
                if let Some(columns) = &setting.columns {
                    #[cfg(feature = "database")]
                    if related && name.contains('.') {
                        targets.mapped.extend(
                            columns
                                .iter()
                                .map(|field| field.relative_to(name))
                                .filter(|name| allowed(name)),
                        );
                    }
                    if !related || !name.contains('.') {
                        targets.columns.extend(
                            columns
                                .iter()
                                .map(|field| field.name)
                                .filter(|name| allowed(name)),
                        );
                    }
                } else if column.cell.bound() || related {
                    targets.columns.push(name);
                }
            }
            if setting.global {
                search.global.columns.extend_from_slice(&targets.columns);
                search.global.mapped.extend_from_slice(&targets.mapped);
                #[cfg(feature = "database")]
                search
                    .global
                    .queries
                    .extend(targets.queries.iter().cloned());
            }
            if setting.individual && !targets.is_empty() {
                search.individual.insert(name, targets);
            }
        }
        search.global.columns.extend(
            self.search
                .extra
                .iter()
                .map(|field| field.name)
                .filter(|name| allowed(name)),
        );
        let custom = self.records.is_some() && self.search.extra.is_empty();
        #[cfg(feature = "database")]
        let custom = {
            search.global.queries.extend(
                self.search
                    .queries
                    .iter()
                    .map(|query| (None, Arc::clone(query))),
            );
            search.using.clone_from(&self.search.using);
            custom || search.using.is_some()
        };
        let enabled = self.search.enabled;
        search.enabled = enabled != Some(false)
            && (!search.global.is_empty() || enabled == Some(true) && custom);
        Ok(search)
    }
}
