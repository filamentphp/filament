#[cfg(feature = "database")]
mod cursor;
mod grouping;
#[cfg(feature = "database")]
mod links;
#[cfg(feature = "database")]
mod model_groups;
#[cfg(feature = "database")]
mod source;
mod summaries;

#[cfg(feature = "database")]
use std::any::Any;
#[cfg(feature = "database")]
use std::collections::BTreeMap;
use std::collections::BTreeSet;
use std::fmt;
#[cfg(feature = "database")]
use std::future::IntoFuture;
use std::marker::PhantomData;
#[cfg(feature = "database")]
use std::pin::Pin;
use std::sync::Arc;

#[cfg(feature = "database")]
use laravel::db::{self, Builder, Condition};
#[cfg(feature = "database")]
use laravel::model::Model;
#[cfg(feature = "database")]
use laravel::stream::TryStreamExt;
use laravel::validation::InvalidInput;
#[cfg(feature = "database")]
use serde::Serialize;
use serde_json::{Map, Value};

use super::filters::{BaseFilter, FilterDefaults, Filters, SelectFilter, choice, choice_text};
#[cfg(feature = "database")]
use super::pages::ListTab;
#[cfg(feature = "database")]
use super::reads::Reads;
use super::search::ListSearch;
#[cfg(feature = "database")]
use super::search::{SearchQuery, Targets};
use super::{AttributeName, IntoAttributeNames, IntoItems, Rule, invalid_selection};
#[cfg(feature = "database")]
use super::{
    Attributes, DisplayPlan, DisplaySource, Pagination, Record, RecordPage, Resource,
    ResourceRecord, SelectedField, matches_keys, project,
};
use crate::Context;
use crate::query_builder::Related;
use crate::tables::{Column, Direction, PaginationMode};
#[cfg(feature = "database")]
use crate::tables::{Picker, Reordering, Table};
use grouping::{DefaultGroup, Groups};
pub(crate) use grouping::{Grouping, GroupingRequest};
pub use grouping::{IntoDefaultGroup, IntoGroups};
#[cfg(feature = "database")]
use model_groups::GroupInput;
#[cfg(feature = "database")]
pub(crate) use source::check_no_summaries;
#[cfg(feature = "database")]
pub(crate) use summaries::is_summary_id;
#[cfg(feature = "database")]
pub(crate) use summaries::{
    GroupValues, GroupWindow, ListSummaries, ReadWithSummaries, RequestedSummaries, SummaryDisplay,
};
#[cfg(feature = "database")]
pub use summaries::{IntoSummaryIds, Summarize};

/// A field name, model column or callback returning either or `None`. `Kind` is inferred.
pub trait IntoDefaultSort<A, Kind> {
    #[doc(hidden)]
    fn into_default_sort(self) -> Rule<A, Option<AttributeName>>;
}

impl<A, N: Into<AttributeName>> IntoDefaultSort<A, ()> for N {
    fn into_default_sort(self) -> Rule<A, Option<AttributeName>> {
        let field = self.into();
        Rule(Box::new(move |_| Some(field)), None)
    }
}

impl<A, N: Into<AttributeName>, F: Fn(&A) -> N + Send + Sync + 'static> IntoDefaultSort<A, (N,)>
    for F
{
    fn into_default_sort(self) -> Rule<A, Option<AttributeName>> {
        Rule(Box::new(move |access| Some(self(access).into())), None)
    }
}

impl<A, N: Into<AttributeName>, F: Fn(&A) -> Option<N> + Send + Sync + 'static>
    IntoDefaultSort<A, Option<N>> for F
{
    fn into_default_sort(self) -> Rule<A, Option<AttributeName>> {
        Rule(Box::new(move |access| self(access).map(Into::into)), None)
    }
}

type DefaultSort<A> = (Rule<A, Option<AttributeName>>, Rule<A, Direction>);
type PageSizes<A> = Rule<A, laravel::Result<Arc<[u64]>>>;
type NamedSort<A> = (&'static str, Arc<Sort<A>>);

#[cfg(feature = "database")]
pub(crate) enum OrderMode {
    Group,
    GroupedSort,
    Sort,
}

#[cfg(feature = "database")]
type Order<A> =
    Box<dyn Fn(&A, &mut dyn Any, Direction, OrderMode) -> laravel::Result<()> + Send + Sync>;

pub(crate) enum Sort<A> {
    Provider(PhantomData<fn(&A)>),
    Fields(Vec<AttributeName>),
    #[cfg(feature = "database")]
    Query(Order<A>),
    #[cfg(feature = "database")]
    Related(Vec<String>),
}

#[cfg(feature = "database")]
impl<A> Sort<A> {
    pub(crate) fn by_query<M: Model>(
        order: impl Fn(&A, Builder<M>, Direction) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        Self::Query(Box::new(move |access, query, direction, mode| {
            let query = query
                .downcast_mut::<Builder<M>>()
                .ok_or_else(|| laravel::Error::msg("sort query belongs to a different model"))?;
            // The builder doesn't expose its orders separately. Constrain even a replacement
            // builder to the original connection and the keys matching every active filter.
            let mut ordered = order(access, query.clone(), direction);
            ordered.on.clone_from(&query.on);
            if matches!(mode, OrderMode::Group) {
                let before = query.clone().unordered().to_sql()?;
                let after = ordered.clone().unordered().to_sql()?;
                if before.text() != after.text() || before.bindings() != after.bindings() {
                    return Err(laravel::Error::msg(
                        "a group order may only change ordering",
                    ));
                }
                *query = ordered;
                return Ok(());
            }
            if matches!(mode, OrderMode::GroupedSort) {
                let before = query.to_sql()?;
                let after = ordered.to_sql()?;
                if !after
                    .text()
                    .strip_prefix(before.text())
                    .is_some_and(|rest| rest.is_empty() || rest.starts_with(", "))
                    || !after.bindings().starts_with(before.bindings())
                {
                    return Err(laravel::Error::msg(
                        "append the sort without removing the grouping order",
                    ));
                }
            }
            let keys = query.clone().unordered().select_column(M::META.key.expr());
            *query = ordered.filter(M::META.key.expr().is_in(keys));
            Ok(())
        }))
    }
}

impl<A> fmt::Debug for Sort<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Provider(_) => formatter.write_str("Provider"),
            Self::Fields(fields) => formatter.debug_tuple("Fields").field(fields).finish(),
            #[cfg(feature = "database")]
            Self::Query(_) => formatter.write_str("Query(..)"),
            #[cfg(feature = "database")]
            Self::Related(fields) => formatter.debug_tuple("Related").field(fields).finish(),
        }
    }
}

/// A bounded list of records. Named lists inherit unspecified settings from the default list.
#[derive(Debug)]
pub struct RecordList<A> {
    pub(super) only: Option<Vec<AttributeName>>,
    pub(crate) inferred_columns: Option<Vec<AttributeName>>,
    #[cfg(feature = "database")]
    conditions: Vec<Rule<A, Condition>>,
    filters: Option<Filters<A>>,
    searchable: Option<Vec<AttributeName>>,
    individually_searchable: Option<Vec<AttributeName>>,
    split_search_terms: Option<Arc<Rule<A, bool>>>,
    #[cfg(feature = "database")]
    search_using: Option<Arc<SearchQuery<A>>>,
    sorts: Option<Vec<AttributeName>>,
    named_sorts: Vec<NamedSort<A>>,
    default_sort: Option<DefaultSort<A>>,
    groups: Option<Groups<A>>,
    default_group: Option<DefaultGroup<A>>,
    mode: Option<Rule<A, PaginationMode>>,
    page_sizes: Option<PageSizes<A>>,
    default_page_size: Option<Rule<A, u64>>,
    summarizers: Vec<summaries::Declared<A>>,
    page_summary: Option<Rule<A, bool>>,
    all_table_summary: Option<Rule<A, bool>>,
}

impl<A> RecordList<A> {
    /// Creates a list without additional restrictions.
    #[must_use]
    pub fn new() -> Self {
        Self {
            only: None,
            inferred_columns: None,
            #[cfg(feature = "database")]
            conditions: Vec::new(),
            filters: None,
            searchable: None,
            individually_searchable: None,
            split_search_terms: None,
            #[cfg(feature = "database")]
            search_using: None,
            sorts: None,
            named_sorts: Vec::new(),
            default_sort: None,
            groups: None,
            default_group: None,
            mode: None,
            page_sizes: None,
            default_page_size: None,
            summarizers: Vec::new(),
            page_summary: None,
            all_table_summary: None,
        }
    }

    /// Narrows the resource's readable attributes for this list.
    #[must_use]
    pub fn only<Kind>(mut self, names: impl IntoAttributeNames<'static, Kind>) -> Self {
        self.only = Some(names.into_attribute_names());
        self
    }

    /// Restores the inherited selection or all readable attributes.
    #[must_use]
    pub fn without_only(mut self) -> Self {
        self.only = None;
        self
    }

    /// Adds a fixed or caller-dependent condition to every query for this list.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn filter(mut self, condition: impl Into<Rule<A, Condition>>) -> Self {
        self.conditions.push(condition.into());
        self
    }

    /// Replaces the filters or amends inherited filters for each caller.
    #[must_use]
    pub fn filters(mut self, filters: impl Into<Filters<A>>) -> Self {
        self.filters = Some(filters.into());
        self
    }

    /// Adds an order implemented by a records provider.
    #[must_use]
    pub fn sort(self, name: &'static str) -> Self {
        self.named_sort(name, Sort::Provider(PhantomData))
    }

    /// Adds a named order to the filtered model query.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn sort_query<M: Model>(
        self,
        name: &'static str,
        order: impl Fn(&A, Builder<M>, Direction) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.named_sort(name, Sort::by_query(order))
    }

    fn named_sort(mut self, name: &'static str, sort: Sort<A>) -> Self {
        assert!(
            !name.trim().is_empty() && !name.contains('.') && name.trim().parse::<f64>().is_err(),
            "expected a sort name"
        );
        if let Some((_, previous)) = self.named_sorts.iter_mut().find(|(key, _)| *key == name) {
            *previous = Arc::new(sort);
        } else {
            self.named_sorts.push((name, Arc::new(sort)));
        }
        self
    }

    /// Replaces the marked attributes used for global searches. Pass `[]` to disable them.
    #[must_use]
    pub fn searchable<Kind>(mut self, names: impl IntoAttributeNames<'static, Kind>) -> Self {
        self.searchable = Some(names.into_attribute_names());
        self
    }

    /// Restores the inherited global search or the attributes marked searchable.
    #[must_use]
    pub fn without_searchable(mut self) -> Self {
        self.searchable = None;
        self
    }

    /// Allows targeted searches of these readable attributes.
    #[must_use]
    pub fn individually_searchable<Kind>(
        mut self,
        names: impl IntoAttributeNames<'static, Kind>,
    ) -> Self {
        self.individually_searchable = Some(names.into_attribute_names());
        self
    }

    /// Restores inherited targeted searches, or none by default.
    #[must_use]
    pub fn without_individually_searchable(mut self) -> Self {
        self.individually_searchable = None;
        self
    }

    /// Matches words separately by default. Pass `false` to match the entire input.
    #[must_use]
    pub fn split_search_terms(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.split_search_terms = Some(Arc::new(condition.into()));
        self
    }

    /// Replaces global matching with a query receiving the entire trimmed search.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn search_using<M: Model>(
        mut self,
        modify: impl Fn(&A, Builder<M>, &str) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.search_using = Some(SearchQuery::new(modify));
        self
    }

    /// Restores inherited or built-in global matching.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_search_using(mut self) -> Self {
        self.search_using = None;
        self
    }

    /// Limits callers to a subset of sortable attributes and named orders.
    #[must_use]
    pub fn sorts<Kind>(mut self, names: impl IntoAttributeNames<'static, Kind>) -> Self {
        self.sorts = Some(names.into_attribute_names());
        self
    }

    /// Restores the inherited sort choices or all sortable attributes and named orders.
    #[must_use]
    pub fn without_sorts(mut self) -> Self {
        self.sorts = None;
        self
    }

    /// Uses a readable field or named order when the caller doesn't request a sort.
    /// A callback may return `None` to sort by primary key alone.
    #[must_use]
    pub fn default_sort<Kind>(mut self, name: impl IntoDefaultSort<A, Kind>) -> Self {
        self.default_sort = Some((name.into_default_sort(), Direction::Asc.into()));
        self
    }

    /// Sets the default direction, including the primary-key tie-breaker. Without a
    /// `default_sort()` on this list, this orders by primary key alone.
    #[must_use]
    pub fn default_sort_direction(mut self, direction: impl Into<Rule<A, Direction>>) -> Self {
        let field = self
            .default_sort
            .map_or_else(|| Rule(Box::new(|_| None), None), |(field, _)| field);
        self.default_sort = Some((field, direction.into()));
        self
    }

    /// Restores ascending primary-key ordering when the caller doesn't request a sort.
    #[must_use]
    pub fn without_default_sort(mut self) -> Self {
        self.default_sort = Some((Rule(Box::new(|_| None), None), Direction::Asc.into()));
        self
    }

    /// Chooses counted, simple or cursor pagination for this caller.
    #[must_use]
    pub fn pagination_mode(mut self, mode: impl Into<Rule<A, PaginationMode>>) -> Self {
        self.mode = Some(mode.into());
        self
    }

    /// Restores the inherited mode or counted pagination.
    #[must_use]
    pub fn without_pagination_mode(mut self) -> Self {
        self.mode = None;
        self
    }

    /// A shortcut for [`Self::pagination_page_options()`].
    ///
    /// # Panics
    ///
    /// Panics if fixed sizes are empty or a size isn't a positive database limit.
    #[must_use]
    pub fn paginated<I: IntoIterator<Item = u64>, Kind>(
        self,
        sizes: impl IntoItems<A, I, Kind>,
    ) -> Self {
        self.pagination_page_options(sizes)
    }

    /// Replaces the permitted page sizes with fixed or caller-dependent sizes.
    ///
    /// # Panics
    ///
    /// Panics if fixed sizes are empty or a size isn't a positive database limit.
    #[must_use]
    pub fn pagination_page_options<I: IntoIterator<Item = u64>, Kind>(
        mut self,
        sizes: impl IntoItems<A, I, Kind>,
    ) -> Self {
        self.page_sizes = Some(sizes.collect_using(|sizes| {
            let sizes = sizes.into_iter().collect::<Arc<[_]>>();
            if sizes.is_empty()
                || sizes
                    .iter()
                    .any(|size| !(1..=i64::MAX as u64).contains(size))
            {
                return Err(laravel::Error::msg("a list needs positive page sizes"));
            }
            Ok(sizes)
        }));
        self
    }

    /// Restores the inherited sizes or 5, 10, 25 and 50.
    #[must_use]
    pub fn without_pagination_page_options(mut self) -> Self {
        self.page_sizes = None;
        self
    }

    /// Chooses one of the permitted sizes as the default for this caller.
    #[must_use]
    pub fn default_pagination_page_option(mut self, size: impl Into<Rule<A, u64>>) -> Self {
        self.default_page_size = Some(size.into());
        self
    }

    /// Restores the inherited default, otherwise 10 if allowed or the first size.
    #[must_use]
    pub fn without_default_pagination_page_option(mut self) -> Self {
        self.default_page_size = None;
        self
    }
}

impl<A> Default for RecordList<A> {
    fn default() -> Self {
        Self::new()
    }
}

/// A resource's named list, if any, and its default list.
type NamedAndDefault<'a, A> = (Option<&'a RecordList<A>>, Option<&'a RecordList<A>>);

pub(crate) struct ListLayers<'a, A> {
    /// The list settings an API or data source applies over the resource's own.
    pub(crate) narrowed: Option<Arc<RecordList<A>>>,
    // Settings a page made on a table. Its columns only infer the attributes when neither
    // a list nor the resource's table selects them.
    pub(crate) page: Option<&'a RecordList<A>>,
    pub(crate) named: Option<&'a RecordList<A>>,
    pub(crate) default: Option<&'a RecordList<A>>,
    pub(crate) table: Option<&'a RecordList<A>>,
}

impl<A> ListLayers<'_, A> {
    #[cfg(feature = "database")]
    pub(crate) fn table_query<M: Model>(&self, access: &A, mut query: Builder<M>) -> Builder<M> {
        for condition in self
            .table
            .into_iter()
            .chain(self.page)
            .flat_map(|list| &list.conditions)
        {
            query = query.filter((condition.0)(access));
        }
        query
    }

    pub(super) fn allows(&self, name: &str, private: bool) -> bool {
        self.explicit()
            .chain(self.table)
            .find_map(|list| list.only.as_deref())
            .or_else(|| {
                if private {
                    None
                } else {
                    self.table?.inferred_columns.as_deref()
                }
            })
            .is_none_or(|fields| fields.iter().any(|field| field.name == name))
            && self
                .page
                .and_then(|list| list.only.as_deref())
                .is_none_or(|fields| fields.iter().any(|field| field.name == name))
    }

    /// Whether a data source may return a value, which only an explicit list or route
    /// selection narrows, never a table's inferred columns.
    pub(crate) fn selects(&self, name: &str) -> bool {
        self.allows(name, true)
            && self
                .narrowed
                .as_ref()
                .and_then(|list| list.only.as_deref())
                .is_none_or(|fields| fields.iter().any(|field| field.name == name))
    }

    /// Validates a standalone data source's request against the list and the attributes it
    /// offers, as names and whether each is sortable.
    #[cfg(feature = "database")]
    pub(super) async fn select(
        &self,
        access: &A,
        context: &Context,
        offered: &[(&'static str, bool)],
        only: Option<&[AttributeName]>,
        request: DataListRequest<'_>,
    ) -> laravel::Result<DataListSelection> {
        let mut list = self.resolve(
            access,
            request.page,
            request.per_page,
            &[5, 10, 25, 50],
            request.sort.is_none() || only.is_some() || self.narrowed.is_some(),
        )?;
        list.reject_relationship_filters()?;
        let allows = |fields: Option<&[AttributeName]>, name: &str| {
            fields.is_none_or(|fields| fields.iter().any(|field| field.name == name))
        };
        let explicit_only = self.explicit().find_map(|list| list.only.as_deref());
        let route_only = self.narrowed.as_ref().and_then(|list| list.only.as_deref());
        let attributes: Vec<_> = offered
            .iter()
            .filter(|(name, _)| {
                allows(explicit_only, name) && allows(only, name) && allows(route_only, name)
            })
            .copied()
            .collect();
        let offers = |name: &str| attributes.iter().any(|(attribute, _)| *attribute == name);

        list.custom_sorts
            .retain(|(name, _)| !request.declared.contains(name) || offers(name));
        if let Some(sort) = list.sort {
            if !request.declared.contains(sort.name) && list.custom_sort(sort.name).is_none() {
                return Err(laravel::Error::msg("unavailable default data source sort"));
            }
            if !offers(sort.name) && list.custom_sort(sort.name).is_none() {
                list.sort = None;
                list.direction = Direction::Asc;
            }
        }
        if request.mode == PaginationMode::Cursor {
            list.restrict_cursor_sorts(request.sort, |_| false)?;
        }
        let (sort, direction) = match request.sort {
            Some(name) => {
                if !self.sorts().all(|fields| allows(Some(fields), name))
                    || (list.custom_sort(name).is_none() && !attributes.contains(&(name, true)))
                {
                    return Err(invalid_selection("sort"));
                }
                (Some(name.to_owned()), request.direction)
            }
            None => (list.sort.map(|sort| sort.name.to_owned()), list.direction),
        };

        list.filters.retain(|filter| {
            filter
                .comparison()
                .is_none_or(|filter| offers(filter.attribute_name()))
        });
        list.resolve_filters(
            access,
            request.filters.clone(),
            context,
            false,
            &FilterDefaults::Named(BTreeSet::new()),
        )
        .await?;
        Ok(DataListSelection {
            attributes: attributes.into_iter().map(|(name, _)| name).collect(),
            filters: list.described_values(),
            sort,
            direction,
            per_page: list.size,
        })
    }

    fn explicit(&self) -> impl DoubleEndedIterator<Item = &RecordList<A>> {
        self.named.into_iter().chain(self.default)
    }

    #[cfg(feature = "database")]
    fn selected_columns(&self, include_table: bool) -> Option<&[AttributeName]> {
        let mut tables = self
            .table
            .filter(|_| include_table)
            .into_iter()
            .chain(self.page);
        self.explicit()
            .chain(tables.clone())
            .find_map(|list| list.only.as_deref())
            .or_else(|| tables.find_map(|list| list.inferred_columns.as_deref()))
    }

    pub(crate) fn sorts(&self) -> impl Iterator<Item = &[AttributeName]> {
        self.explicit()
            .find_map(|list| list.sorts.as_deref())
            .into_iter()
            .chain(self.table.and_then(|list| list.sorts.as_deref()))
            .chain(self.page.and_then(|list| list.sorts.as_deref()))
            .chain(
                self.narrowed
                    .as_ref()
                    .and_then(|list| list.sorts.as_deref()),
            )
    }

    fn named_sorts(&self) -> laravel::Result<Vec<NamedSort<A>>> {
        if self
            .narrowed
            .as_ref()
            .is_some_and(|list| !list.named_sorts.is_empty())
        {
            return Err(laravel::Error::msg(
                "define named sorts on the source list, then limit them with sorts()",
            ));
        }
        let mut seen = BTreeSet::new();
        Ok(self
            .all()
            .flat_map(|list| &list.named_sorts)
            .filter(|(name, _)| seen.insert(*name))
            .cloned()
            .collect())
    }

    #[cfg(feature = "database")]
    pub(super) async fn search<'a>(
        &self,
        access: &A,
        context: &Context,
        fields: impl Iterator<Item = (&'static str, Option<&'a crate::Attribute>)>,
        overrides: &BTreeMap<&'static str, Arc<Rule<A, bool>>>,
    ) -> laravel::Result<ListSearch<A>> {
        let global = self.explicit().find_map(|list| list.searchable.as_deref());
        let individual = self
            .explicit()
            .find_map(|list| list.individually_searchable.as_deref())
            .unwrap_or_default();
        let route = self.narrowed.as_deref();
        let allowed =
            |fields: &[AttributeName], name: &str| fields.iter().any(|field| field.name == name);
        let mut search =
            ListSearch::new(self.all().find_map(|list| list.split_search_terms.clone()));
        search.using = self.all().find_map(|list| list.search_using.clone());
        for (name, case) in fields {
            if name.contains('.') {
                continue;
            }
            if allowed(individual, name)
                && route
                    .and_then(|list| list.individually_searchable.as_deref())
                    .is_none_or(|fields| allowed(fields, name))
            {
                let mut targets = Targets::new(None);
                targets.columns.push(name);
                search.individual.insert(name, targets);
            }
            if route
                .and_then(|list| list.searchable.as_deref())
                .is_some_and(|fields| !allowed(fields, name))
            {
                continue;
            }
            let enabled = match (global, overrides.get(name), case) {
                (Some(fields), _, _) => allowed(fields, name),
                (_, Some(rule), _) => (rule.0)(access),
                (_, _, Some(case)) => case.searchable.resolve(context).await?,
                _ => false,
            };
            if enabled {
                search.global.columns.push(name);
            }
        }
        search.enabled = !search.global.is_empty();
        Ok(search)
    }

    fn all(&self) -> impl DoubleEndedIterator<Item = &RecordList<A>> {
        self.narrowed
            .as_deref()
            .into_iter()
            .chain(self.page)
            .chain(self.explicit())
            .chain(self.table)
    }

    pub(crate) fn pagination_mode(&self, access: &A) -> PaginationMode {
        self.all()
            .find_map(|list| list.mode.as_ref())
            .map_or_default(|mode| (mode.0)(access))
    }

    pub(crate) fn resolve(
        &self,
        access: &A,
        page: u64,
        per_page: Option<u64>,
        fallback_sizes: &[u64],
        resolve_default_sort: bool,
    ) -> laravel::Result<ResolvedList<A>> {
        let mut sizes = self
            .all()
            .find_map(|list| list.page_sizes.as_ref())
            .map(|sizes| (sizes.0)(access))
            .transpose()?
            .unwrap_or_else(|| fallback_sizes.into());
        if self
            .narrowed
            .as_ref()
            .is_some_and(|list| list.page_sizes.is_some())
            && let Some(limit) = self.explicit().find_map(|list| list.page_sizes.as_ref())
        {
            let allowed: BTreeSet<_> = (limit.0)(access)?.iter().copied().collect();
            sizes = sizes
                .iter()
                .copied()
                .filter(|size| allowed.contains(size))
                .collect();
            if sizes.is_empty() {
                return Err(laravel::Error::msg(
                    "a list needs at least one permitted page size",
                ));
            }
        }
        let allowed = if sizes.is_empty() {
            &[10][..]
        } else {
            sizes.as_ref()
        };
        let default = match self.all().find_map(|list| list.default_page_size.as_ref()) {
            Some(size) => (size.0)(access),
            None if allowed.contains(&10) => 10,
            None => allowed[0],
        };
        if !allowed.contains(&default) {
            return Err(laravel::Error::msg(
                "the default page size must be one of the permitted page sizes",
            ));
        }

        let size = per_page.unwrap_or(default);
        if !allowed.contains(&size) {
            return Err(invalid_selection("perPage"));
        }
        // Laravel would silently clamp the page number to its supported range.
        if (sizes.is_empty() && page != 1)
            || page == 0
            || u32::try_from(page).is_err()
            || page > i64::MAX as u64 / size
        {
            return Err(invalid_selection("page"));
        }
        let (sort, direction) = if resolve_default_sort
            && let Some((field, direction)) = self.all().find_map(|list| list.default_sort.as_ref())
        {
            ((field.0)(access), (direction.0)(access))
        } else {
            (None, Direction::Asc)
        };
        let inherited = self
            .explicit()
            .chain(self.table)
            .filter_map(|list| list.filters.as_ref());
        let filters = if let Some(filters) = self
            .narrowed
            .as_ref()
            .and_then(|list| list.filters.as_ref())
            && self.explicit().any(|list| list.filters.is_some())
        {
            filters.restricted_to(&Filters::resolve(inherited, access)?, access)?
        } else {
            Filters::resolve(self.all().filter_map(|list| list.filters.as_ref()), access)?
        };
        Ok(ResolvedList {
            size,
            sizes,
            sort,
            direction,
            grouping: Grouping::default(),
            filters,
            applied: Map::new(),
            filter_drafts: Map::new(),
            values: Map::new(),
            forms: Map::new(),
            sortable: BTreeSet::new(),
            custom_sorts: self.named_sorts()?,
            search: ListSearch::new(None),
            #[cfg(feature = "database")]
            search_overrides: BTreeMap::new(),
            fields: None,
            denied_columns: BTreeSet::new(),
            hidden_columns: BTreeSet::new(),
            row_only_columns: BTreeSet::new(),
        })
    }
}

pub(crate) struct ResolvedList<A> {
    pub size: u64,
    pub sizes: Arc<[u64]>,
    pub sort: Option<AttributeName>,
    pub direction: Direction,
    pub grouping: Grouping<A>,
    pub filters: Vec<BaseFilter<A>>,
    pub applied: Map<String, Value>,
    pub filter_drafts: Map<String, Value>,
    pub values: Map<String, Value>,
    pub forms: Map<String, Value>,
    pub sortable: BTreeSet<&'static str>,
    pub custom_sorts: Vec<NamedSort<A>>,
    pub search: ListSearch<A>,
    #[cfg(feature = "database")]
    search_overrides: BTreeMap<&'static str, Arc<Rule<A, bool>>>,
    pub fields: Option<BTreeSet<&'static str>>,
    pub denied_columns: BTreeSet<&'static str>,
    pub hidden_columns: BTreeSet<&'static str>,
    // Hidden without a record, but still eligible to render in an explicit layout.
    pub row_only_columns: BTreeSet<&'static str>,
}

impl<A> ResolvedList<A> {
    /// Rejects relationship filters, which records without a model query can't apply.
    pub(crate) fn reject_relationship_filters(&self) -> laravel::Result<()> {
        match self.filters.iter().find(|filter| {
            matches!(filter, BaseFilter::Select(SelectFilter(filter)) if filter.is_relationship())
        }) {
            Some(filter) => Err(laravel::Error::msg(format!(
                "the `{}` filter's relationship requires a model query",
                filter.name()
            ))),
            None => Ok(()),
        }
    }

    /// The validated filter values, with the rule descriptions that data sources other than
    /// models apply.
    pub(crate) fn described_values(&self) -> Map<String, Value> {
        let mut values = self.values.clone();
        for filter in &self.filters {
            if let BaseFilter::QueryBuilder(filter) = filter
                && let Some(value) = values.get_mut(filter.name())
            {
                *value = filter.describe(value);
            }
        }
        values
    }

    pub(crate) fn deny_column(&mut self, column: &Column<A>) {
        let name = column.cell.name.name;
        self.denied_columns.insert(name);
        self.sortable.remove(name);
        self.custom_sorts.retain(|(key, _)| *key != name);
        if self.sort.is_some_and(|sort| sort.name == name) {
            self.sort = None;
            self.direction = Direction::Asc;
        }
    }

    pub(crate) fn custom_sort(&self, name: &str) -> Option<&Sort<A>> {
        self.custom_sorts
            .iter()
            .find(|(key, _)| *key == name)
            .map(|(_, sort)| sort.as_ref())
    }

    // A cursor can seek by one stored field and the primary key. A provider only
    // receives the public name, so it can't use a model field mapping.
    pub(crate) fn restrict_cursor_sorts(
        &mut self,
        requested: Option<&str>,
        persisted: impl Fn(AttributeName) -> bool,
    ) -> laravel::Result<()> {
        for (name, sort) in &self.custom_sorts {
            if let Sort::Fields(fields) = sort.as_ref()
                && let [field] = fields.as_slice()
                && persisted(*field)
            {
                continue;
            }
            self.sortable.remove(name);
            if requested == Some(*name) {
                return Err(invalid_selection("sort"));
            }
            if requested.is_none() && self.sort.is_some_and(|sort| sort.name == *name) {
                return Err(laravel::Error::msg(
                    "cursor pagination needs a default sort on a single field",
                ));
            }
        }
        Ok(())
    }

    /// Disabled custom sorts must not fall back to sorting the attribute of the same name.
    pub(crate) fn column_sorts(
        &mut self,
        columns: &[Column<A>],
        access: &A,
    ) -> BTreeSet<&'static str> {
        let mut custom = self
            .custom_sorts
            .iter()
            .map(|(key, _)| *key)
            .collect::<BTreeSet<_>>();
        for column in columns {
            if let Some(sort) = &column.sort {
                let name = column.cell.name.name;
                custom.insert(name);
                self.custom_sorts.retain(|(key, _)| *key != name);
                self.custom_sorts.push((name, Arc::clone(sort)));
            }
        }
        self.custom_sorts.retain(|(name, _)| {
            let Some(column) = columns.iter().find(|column| column.cell.name.name == *name) else {
                return true;
            };
            column.sortable.as_ref().is_none_or(|rule| (rule.0)(access))
        });
        custom
    }

    #[cfg(feature = "database")]
    fn model_sorts<M: Model>(
        &mut self,
        attributes: &[SelectedField<M>],
        custom: &BTreeSet<&str>,
        bound: impl Fn(&str) -> bool,
        within_cap: impl Fn(&str) -> bool,
        allowed: impl Fn(&str) -> bool,
    ) -> laravel::Result<()> {
        let readable = |name: &str| attributes.iter().any(|field| field.column.field == name);
        self.custom_sorts
            .retain(|(name, _)| !bound(name) || (readable(name) && within_cap(name)));
        for (name, _) in &self.custom_sorts {
            if allowed(name) {
                self.sortable.insert(name);
            }
        }
        if let Some(sort) = self.sort {
            let name = sort.resolve::<M>()?;
            if !readable(name) && !custom.contains(name) {
                return Err(laravel::Error::msg("unavailable default resource sort"));
            }
            if (!within_cap(name) && bound(name))
                || (!readable(name) && self.custom_sort(name).is_none())
            {
                self.sort = None;
                self.direction = Direction::Asc;
            }
        }
        Ok(())
    }

    #[cfg(feature = "database")]
    fn restrict_display<M: Model + Serialize>(
        &mut self,
        attributes: &mut Vec<SelectedField<M>>,
        plan: &DisplayPlan<'_, M>,
    ) {
        let mut denied = BTreeSet::new();
        self.custom_sorts.retain_mut(|(name, sort)| {
            if !plan.related_columns.contains(name) {
                return true;
            }
            if let Sort::Fields(fields) = sort.as_ref() && name.contains('.') {
                let paths = fields.iter().map(|field| field.relative_to(name)).collect();
                *sort = Arc::new(Sort::Related(paths));
            }
            let restricted = matches!(sort.as_ref(), Sort::Related(paths) if paths.iter().any(|path| !plan.can_query(path)));
            if !plan.can_query(name) || restricted {
                denied.insert(*name);
                return false;
            }
            true
        });
        let visible = |name: &str| {
            if plan.related_columns.contains(name) {
                return !denied.contains(name) && plan.can_query(name);
            }
            plan.visible.contains(name)
                || (!plan.declared.contains(name)
                    && !attributes.iter().any(|field| field.column.field == name))
        };
        self.sortable.retain(|name| visible(name));
        if self.sort.is_some_and(|sort| !visible(sort.name)) {
            self.sort = None;
            self.direction = Direction::Asc;
        }
        attributes.retain(|field| plan.visible.contains(field.column.field));
        self.filters.retain(|filter| {
            filter
                .comparison()
                .is_none_or(|filter| plan.visible.contains(filter.attribute_name()))
        });
        self.fields = Some(plan.visible.clone());
    }

    pub(crate) async fn resolve_filters(
        &mut self,
        access: &A,
        mut input: Map<String, Value>,
        context: &Context,
        table: bool,
        filter_defaults: &FilterDefaults,
    ) -> laravel::Result<()> {
        input.retain(|name, _| !filter_defaults.includes(name));
        for filter in &mut self.filters {
            let name = filter.name();
            let defaults = filter_defaults.includes(name);
            let invalid = || invalid_selection(format!("filters.{name}"));
            let mut value = input.remove(name);
            let resolved = match filter {
                BaseFilter::QueryBuilder(filter) => {
                    let Some(raw) = &value else { continue };
                    filter.validate(context, raw, table).await?
                }
                BaseFilter::Text(filter) | BaseFilter::Select(SelectFilter(filter)) => {
                    if table && defaults {
                        value = filter.default_state(access)?;
                    }
                    let Some(raw) = &value else { continue };
                    let Some(resolved) = filter.resolve(access, context, raw).await? else {
                        if table && defaults {
                            continue;
                        }
                        return Err(invalid());
                    };
                    resolved
                }
                BaseFilter::Ternary(filter) => {
                    if table && defaults {
                        value = filter.default_state(access);
                    }
                    let Some(raw) = &value else { continue };
                    let resolved = choice(raw).ok_or_else(invalid)?;
                    // The table's select holds the same text as its options.
                    value = Some(choice_text(resolved));
                    Value::Bool(resolved)
                }
                BaseFilter::Filter(filter) if filter.has_form() => {
                    if !table && value.is_none() {
                        continue;
                    }
                    let context = context.for_filters();
                    let form = filter.resolve_form(&context).await?;
                    if table {
                        let mut rendered =
                            Box::pin(form.render(&context, &format!("filters.{name}"))).await?;
                        self.forms
                            .insert(name.to_owned(), serde_json::to_value(rendered.schema)?);
                        if defaults
                            && let Some(Value::Object(mut state)) = rendered.props.remove("state")
                        {
                            state.retain(|_, field| filled(field));
                            if !state.is_empty() {
                                value = Some(Value::Object(state));
                            }
                        }
                    }
                    let Some(raw) = &value else { continue };
                    let fields = raw.as_object().ok_or_else(invalid)?;
                    let data = match Box::pin(form.filter_input(&context, fields)).await {
                        Ok(data) => data,
                        Err(error)
                            if defaults && error.downcast_ref::<InvalidInput>().is_some() =>
                        {
                            self.filter_drafts.insert(name.to_owned(), raw.clone());
                            continue;
                        }
                        Err(error) => return Err(filter_error(error, name, table)),
                    };
                    if !data
                        .as_object()
                        .is_some_and(|fields| fields.values().any(filled))
                    {
                        continue;
                    }
                    data
                }
                BaseFilter::Filter(filter) => {
                    if defaults && (filter.default.0)(access) {
                        value = Some(Value::Bool(true));
                    }
                    let Some(raw) = &value else { continue };
                    if *raw == false || *raw == 0 || raw == "0" || raw == "false" {
                        continue;
                    }
                    if *raw != true && *raw != 1 && raw != "1" && raw != "true" {
                        return Err(invalid());
                    }
                    Value::Bool(true)
                }
            };
            self.applied
                .insert(name.to_owned(), value.expect("active input"));
            self.values.insert(name.to_owned(), resolved);
        }
        if let Some(name) = input.keys().next() {
            return Err(invalid_selection(format!("filters.{name}")));
        }
        Ok(())
    }
}

impl<A> ResolvedList<A> {
    /// Removes the filters built from an attribute that the caller may not view without a record.
    /// A query builder's number constraints may also compare the `related` values and aggregates
    /// that a model table reads.
    pub(crate) async fn retain_viewable_filters(
        &mut self,
        access: &A,
        allowed: impl Fn(AttributeName) -> laravel::Result<bool>,
        related: impl Fn(&str) -> Option<Related>,
    ) -> laravel::Result<()> {
        for mut filter in std::mem::take(&mut self.filters) {
            let case = match &mut filter {
                BaseFilter::QueryBuilder(builder) => {
                    if !builder.resolve(access, &allowed, &related).await? {
                        continue;
                    }
                    None
                }
                BaseFilter::Text(filter) | BaseFilter::Select(SelectFilter(filter)) => {
                    filter.attribute_case()
                }
                // Custom queries still need the caller to view the attribute.
                BaseFilter::Ternary(filter) => filter.attribute_case(),
                BaseFilter::Filter(_) => None,
            };
            if let Some(case) = case
                && !case
                    .view_authorization_response(None::<&()>)
                    .await?
                    .allowed()
            {
                continue;
            }
            self.filters.push(filter);
        }
        Ok(())
    }

    /// Leaves out the attributes that the caller may not view without a record, with their sorts
    /// and filters.
    #[cfg(feature = "database")]
    pub(super) async fn exclude_denied<M: Model + Serialize>(
        &mut self,
        access: &A,
        attributes: &mut Vec<SelectedField<M>>,
        display: Option<&DisplayPlan<'_, M>>,
        columns: &[Column<A>],
    ) -> laravel::Result<()> {
        let denied = SelectedField::denied(attributes, None).await?;
        if !denied.is_empty() {
            attributes.retain(|field| !denied.contains(field.column.field));
            self.sortable.retain(|name| !denied.contains(name));
            if let Some(fields) = &mut self.fields {
                fields.retain(|name| !denied.contains(name));
            }
            if self
                .sort
                .is_some_and(|sort| sort.resolve::<M>().is_ok_and(|name| denied.contains(name)))
            {
                self.sort = None;
                self.direction = Direction::Asc;
            }
            self.filters.retain(|filter| {
                filter
                    .comparison()
                    .is_none_or(|filter| !denied.contains(filter.attribute_name()))
            });
        }
        for filter in &mut self.filters {
            if let BaseFilter::QueryBuilder(builder) = filter {
                builder.infer(attributes, display, columns);
            }
        }
        self.retain_viewable_filters(
            access,
            |target| {
                let name = target.resolve::<M>()?;
                Ok(attributes.iter().any(|field| field.column.field == name))
            },
            |name| display.and_then(|plan| plan.related_value(name)),
        )
        .await
    }
}

pub(super) fn filter_error(error: laravel::Error, name: &str, table: bool) -> laravel::Error {
    let Some(errors) = error.downcast_ref::<InvalidInput>() else {
        return error;
    };
    if !table {
        return invalid_selection(format!("filters.{name}"));
    }
    let mut prefixed = InvalidInput::new();
    for (path, messages) in errors.errors() {
        for message in messages {
            prefixed.add(format!("arguments.filters.{name}.{path}"), message.clone());
        }
    }
    prefixed.into()
}

/// Whether a filter form field holds a value. An unchecked box is as blank as an empty field.
fn filled(value: &Value) -> bool {
    match value {
        Value::Null | Value::Bool(false) => false,
        Value::String(text) => !text.trim().is_empty(),
        Value::Array(items) => !items.is_empty(),
        Value::Object(fields) => !fields.is_empty(),
        _ => true,
    }
}

/// The list settings of a standalone data source's read.
#[cfg(feature = "database")]
#[derive(Clone, Copy)]
pub(super) struct DataListRequest<'a> {
    pub declared: &'a BTreeSet<&'static str>,
    pub filters: &'a Map<String, Value>,
    pub sort: Option<&'a str>,
    pub direction: Direction,
    pub mode: PaginationMode,
    pub page: u64,
    pub per_page: Option<u64>,
}

/// A standalone data source's validated read and the attributes it may return.
#[cfg(feature = "database")]
pub(super) struct DataListSelection {
    pub attributes: Vec<&'static str>,
    pub filters: Map<String, Value>,
    pub sort: Option<String>,
    pub direction: Direction,
    pub per_page: u64,
}

#[cfg(feature = "database")]
#[derive(Debug)]
pub(crate) enum ListSource<'a, M: ResourceRecord, A> {
    Resource(&'a Resource<M, A>),
    Query {
        table: &'a Table<A>,
        resource: Option<&'a Resource<M, A>>,
        query: Box<Builder<M>>,
        named: Option<&'a RecordList<A>>,
        tab: Option<(&'a str, Option<&'a str>)>,
    },
}

/// A pending list read from [`Resource::paginate`].
#[cfg(feature = "database")]
#[derive(Debug)]
#[must_use = "the query only runs when awaited"]
pub struct Paginate<'a, M: ResourceRecord, A> {
    source: ListSource<'a, M, A>,
    access: &'a A,
    list: Option<String>,
    filters: Vec<(AttributeName<String>, Value)>,
    sort: Option<AttributeName<String>>,
    direction: Direction,
    grouping: Option<AttributeName<String>>,
    grouping_direction: Option<Direction>,
    page: u64,
    cursor: Option<String>,
    per_page: Option<u64>,
    reads: Option<&'a Reads<A>>,
    search_term: Option<String>,
    column_searches: Vec<(AttributeName<String>, String)>,
    mode: Option<PaginationMode>,
    reordering: Option<Reordering>,
    context: Option<&'a Context>,
    pub(crate) filter_defaults: FilterDefaults,
    data: Option<DataSelection<'a, M, A>>,
}

/// How a data source reads a resource list.
#[cfg(feature = "database")]
#[derive(Debug)]
pub(super) struct DataSelection<'a, M: ResourceRecord, A> {
    pub declared: &'a BTreeSet<&'static str>,
    /// The attributes offered instead of the resource's, without the selection a table infers.
    pub attributes: &'a Attributes<A>,
    /// Only these records.
    pub keys: Option<Vec<M::Id>>,
    /// Orders by this field first and, with a search, matches it.
    pub title: Option<(&'static str, Option<String>)>,
    /// Option and label reads always use numbered lookahead, regardless of list mode.
    pub options: bool,
}

#[cfg(feature = "database")]
impl<'a, M: ResourceRecord, A> Paginate<'a, M, A> {
    pub(crate) fn new(source: ListSource<'a, M, A>, access: &'a A) -> Self {
        Self {
            source,
            access,
            list: None,
            filters: Vec::new(),
            sort: None,
            direction: Direction::Asc,
            grouping: None,
            grouping_direction: None,
            page: 1,
            cursor: None,
            per_page: None,
            reads: None,
            search_term: None,
            column_searches: Vec::new(),
            mode: None,
            reordering: None,
            context: None,
            filter_defaults: FilterDefaults::Named(BTreeSet::new()),
            data: None,
        }
    }

    pub(crate) fn with_context(mut self, context: &'a Context) -> Self {
        self.context = Some(context);
        self
    }

    pub(crate) fn with_mode(mut self, mode: PaginationMode) -> Self {
        self.mode = Some(mode);
        self
    }

    pub(crate) fn with_reordering(mut self, reordering: Option<Reordering>) -> Self {
        self.reordering = reordering;
        self
    }

    pub(super) fn narrowed_by(mut self, reads: &'a Reads<A>) -> Self {
        self.reads = Some(reads);
        self
    }

    fn is_api(&self) -> bool {
        self.reads.is_some() && self.data.is_none()
    }

    pub(super) fn for_data(mut self, data: DataSelection<'a, M, A>) -> Self {
        self.data = Some(data);
        self
    }

    /// Searches the list's globally searchable attributes.
    pub fn search(mut self, term: impl Into<String>) -> Self {
        self.search_term = Some(term.into());
        self
    }

    /// Searches one individually searchable field in addition to the other inputs.
    pub fn column_search(
        mut self,
        name: impl Into<AttributeName<String>>,
        term: impl Into<String>,
    ) -> Self {
        self.column_searches.push((name.into(), term.into()));
        self
    }

    /// Selects a named list instead of the default list.
    pub fn list(mut self, name: impl Into<String>) -> Self {
        self.list = Some(name.into());
        self
    }

    /// Requests a declared filter by name. A model column supplies its Rust field name.
    pub fn filter(
        mut self,
        name: impl Into<AttributeName<String>>,
        value: impl Into<Value>,
    ) -> Self {
        self.filters.push((name.into(), value.into()));
        self
    }

    /// Orders by a permitted field or named sort, breaking ties by primary key.
    pub fn sort(mut self, name: impl Into<AttributeName<String>>) -> Self {
        self.sort = Some(name.into());
        self
    }

    /// Sets the direction for `sort()`, ascending by default. Does not change the list's default order.
    pub fn direction(mut self, direction: Direction) -> Self {
        self.direction = direction;
        self
    }

    /// Requests one of the list's groupings. An empty name clears the default.
    pub fn grouping(mut self, id: impl Into<AttributeName<String>>) -> Self {
        self.grouping = Some(id.into());
        self
    }

    /// Chooses a direction for the requested grouping, ascending by default.
    pub fn grouping_direction(mut self, direction: Direction) -> Self {
        self.grouping_direction = Some(direction);
        self
    }

    pub(crate) fn with_grouping(mut self, request: GroupingRequest) -> Self {
        self.grouping = request.id.map(Into::into);
        self.grouping_direction = request.direction;
        self
    }

    /// Requests this page, starting at 1.
    pub fn page(mut self, page: u64) -> Self {
        self.page = page;
        self
    }

    /// Requests a previous or next page of the same cursor-paginated list.
    pub fn cursor(mut self, cursor: impl Into<String>) -> Self {
        self.cursor = Some(cursor.into());
        self
    }

    /// Requests one of the list's permitted page sizes.
    pub fn per_page(mut self, size: u64) -> Self {
        self.per_page = Some(size);
        self
    }
}

#[cfg(feature = "database")]
impl<M: Model, A> Paginate<'_, M, A> {
    fn query(
        &self,
        context: &Context,
        mut query: Builder<M>,
        list: &mut ResolvedList<A>,
        attributes: &[SelectedField<M>],
    ) -> laravel::Result<(Builder<M>, Vec<&'static str>)> {
        // Resolve names through the model, never through caller-supplied SQL identifiers.
        let column = |name: &str| {
            attributes
                .iter()
                .map(|field| field.column)
                .find(|column| column.field == name)
                .ok_or_else(|| laravel::Error::msg("unavailable resource attribute"))
        };
        let qualified = |name: &str| db::col(format!("{}.{name}", M::META.table));
        let mut required = Vec::new();
        if let Some(data) = &self.data {
            if let Some(keys) = &data.keys {
                query = query.filter(M::META.key.expr().is_in(keys.clone()));
            }
            if let Some((title, search)) = &data.title {
                let field = SelectedField::<M>::new((*title).into())?.column;
                required.push(field.field);
                if let Some(search) = search {
                    query = query.filter(qualified(field.name).contains(search));
                }
                query = query.order_by(qualified(field.name).order(Direction::Asc));
            }
        }
        for filter in &mut list.filters {
            if let BaseFilter::Ternary(filter) = filter {
                if let Some(comparison) = filter.comparison()
                    && let Some(&Value::Bool(value)) = list.values.get(filter.name())
                {
                    let field = column(comparison.attribute_name())?;
                    let column = qualified(field.name);
                    query = query.filter(match (filter.is_nullable(), value) {
                        (false, value) => column.eq(db::expr(value)),
                        (true, true) => column.is_not_null(),
                        (true, false) => column.is_null(),
                    });
                    required.push(field.field);
                }
                continue;
            }
            let Some(filter) = filter.comparison_mut() else {
                continue;
            };
            let Some(value) = list.applied.get(filter.name()) else {
                continue;
            };
            let field = column(filter.attribute_name())?;
            let attribute = qualified(field.name);
            query = query.filter(match value {
                // A resolved value is a list only for a multiple filter.
                Value::Array(items) => attribute.is_in(
                    items
                        .iter()
                        .map(|item| filter.bind(self.access, field, item))
                        .collect::<laravel::Result<Vec<_>>>()?,
                ),
                value => attribute.eq(filter.bind(self.access, field, value)?),
            });
            required.push(field.field);
        }
        for filter in &list.filters {
            if let BaseFilter::Select(SelectFilter(filter)) = filter
                && let Some(value) = list.values.get(filter.name())
                && let Some(condition) = filter.relationship_condition(context, value)?
            {
                query = query.filter(condition);
            }
        }

        Ok((query, required))
    }
}

#[cfg(feature = "database")]
impl<M: Model + Serialize, A: Sync> Paginate<'_, M, A> {
    pub(crate) fn layers(&self) -> laravel::Result<ListLayers<'_, A>> {
        let resource = match &self.source {
            ListSource::Resource(resource) => resource,
            ListSource::Query { table, named, .. } => return Ok(table.layers(*named)),
        };
        let (named, default) = resource.list_layers(self.list.as_deref())?;
        Ok(ListLayers {
            narrowed: self
                .reads
                .and_then(|reads| reads.list_settings(self.access, self.list.as_deref())),
            page: None,
            named,
            default,
            table: default
                .filter(|_| !self.is_api())
                .and(resource.table.as_ref())
                .map(|(table, _)| &table.defaults),
        })
    }

    fn sort_columns(&self) -> &[Column<A>] {
        match &self.source {
            ListSource::Query { table, .. } => &table.columns,
            ListSource::Resource(_) if self.is_api() => &[],
            ListSource::Resource(resource) => resource
                .table
                .as_ref()
                .map_or(&[], |(table, _)| table.columns.as_slice()),
        }
    }

    fn resolve_column_sorts(&self, list: &mut ResolvedList<A>) -> BTreeSet<&'static str> {
        let columns = self.sort_columns();
        let mut custom = list.column_sorts(columns, self.access);
        for column in columns.iter().filter(|column| column.cell.related()) {
            let name = column.cell.name.name;
            if !matches!(self.source, ListSource::Query { .. }) {
                list.custom_sorts.retain(|(key, _)| *key != name);
                custom.insert(name);
            } else if custom.insert(name)
                && column
                    .sortable
                    .as_ref()
                    .is_some_and(|rule| (rule.0)(self.access))
            {
                list.custom_sorts
                    .push((name, Arc::new(Sort::Related(vec![name.to_owned()]))));
            }
        }
        custom
    }

    pub(super) fn selection(
        &self,
        layers: &ListLayers<'_, A>,
        controls: Option<&(dyn Fn(&str) -> bool + Sync)>,
    ) -> laravel::Result<(ResolvedList<A>, Vec<SelectedField<M>>)> {
        let reads_only = self.reads.and_then(|reads| reads.only.as_deref());
        let route = layers.narrowed.as_deref();
        let mut list = layers.resolve(
            self.access,
            self.page,
            self.per_page,
            &[5, 10, 25, 50],
            self.sort.is_none() || reads_only.is_some() || route.is_some(),
        )?;
        let route_only = route.and_then(|list| list.only.as_deref());
        let only = layers.selected_columns(self.data.is_none());
        for field in [reads_only, route_only]
            .into_iter()
            .flatten()
            .chain(layers.sorts())
            .flatten()
            .chain(layers.all().flat_map(|list| {
                list.searchable
                    .iter()
                    .chain(&list.individually_searchable)
                    .flatten()
            }))
        {
            field.resolve::<M>()?;
        }
        let allows = |fields: Option<&[AttributeName]>, name: &str| {
            fields.is_none_or(|fields| fields.iter().any(|field| field.name == name))
        };
        let within_cap = |name: &str| allows(reads_only, name) && allows(route_only, name);
        let columns = self.sort_columns();
        let custom = self.resolve_column_sorts(&mut list);
        let allowed = |name: &str| {
            layers.sorts().all(|fields| allows(Some(fields), name))
                && controls.is_none_or(|check| check(name))
        };
        let selected = Attributes::selected::<M>(
            match (&self.data, &self.source) {
                (Some(data), _) => (Some(data.attributes), None),
                (None, ListSource::Resource(resource)) if self.is_api() => {
                    (resource.attributes.as_ref(), None)
                }
                (None, ListSource::Resource(resource)) => resource.readable_attributes(),
                (None, ListSource::Query { table, .. }) => (Some(&table.attributes), None),
            },
            self.access,
            only,
            |attribute| {
                let name = attribute.field.name;
                if !within_cap(name) {
                    // Validate the source default even when the API cap removes it. Other
                    // excluded names may be display-only aliases with no model column.
                    return list.sort.is_some_and(|sort| sort.name == name);
                }
                if let Some(rule) = &attribute.searchable {
                    list.search_overrides.insert(name, Arc::clone(rule));
                }
                true
            },
            |name| {
                (controls.is_some() || self.sort.as_ref().is_some_and(|sort| sort.name == name))
                    && within_cap(name)
                    && allowed(name)
                    && !custom.contains(name)
            },
        )?;
        let mut attributes = selected.fields;
        list.sortable = selected.sortable;
        let declared = self
            .data
            .as_ref()
            .map_or(&selected.declared, |data| data.declared);
        let bound = |name: &str| {
            declared.contains(name)
                || columns
                    .iter()
                    .any(|column| column.cell.name.name == name && column.cell.bound())
        };
        list.model_sorts(&attributes, &custom, bound, within_cap, allowed)?;
        attributes.retain(|field| within_cap(field.column.field));
        for filter in &list.filters {
            if let BaseFilter::Text(filter) | BaseFilter::Select(SelectFilter(filter)) = filter {
                filter.validate::<M>()?;
            }
        }
        list.filters.retain(|filter| {
            filter.comparison().is_none_or(|filter| {
                attributes
                    .iter()
                    .any(|field| field.column.field == filter.attribute_name())
            })
        });
        if controls.is_some() {
            list.fields = Some(attributes.iter().map(|field| field.column.field).collect());
        }
        Ok((list, attributes))
    }

    pub(super) async fn authorize_fields(
        &self,
        list: &mut ResolvedList<A>,
        attributes: &mut Vec<SelectedField<M>>,
        context: &Context,
        mode: PaginationMode,
        display: Option<&DisplayPlan<'_, M>>,
    ) -> laravel::Result<()> {
        list.exclude_denied(self.access, attributes, display, self.sort_columns())
            .await?;
        // Inferred table columns keep their own sorting settings.
        if matches!(self.source, ListSource::Resource(resource) if resource.attributes.is_some()) {
            for field in attributes {
                if field.check_case_sort
                    && let Some(case) = &field.case
                    && case.sortable.resolve(context).await?
                {
                    list.sortable.insert(field.column.field);
                }
            }
        }
        // Computed columns can have a mapped sort but no selected field to authorize. The
        // owner decides whether a pivot column shows at all.
        for column in self.sort_columns() {
            let cell = &column.cell;
            if (cell.is_editable() && !cell.bound() || cell.is_pivot())
                && !cell.can_view_column().await?
            {
                list.deny_column(column);
            }
        }
        if let ListSource::Query { table, .. } = &self.source {
            table.restrict_columns(context, list).await?;
        }
        if mode == PaginationMode::Cursor {
            list.restrict_cursor_sorts(
                self.sort.as_ref().map(|sort| sort.name.as_str()),
                |field| SelectedField::<M>::new(field).is_ok(),
            )?;
        } else if let Some((name, _)) = list
            .custom_sorts
            .iter()
            .find(|(_, sort)| matches!(sort.as_ref(), Sort::Provider(_)))
        {
            return Err(laravel::Error::msg(format!(
                "model sort [{name}] needs a query"
            )));
        }
        Ok(())
    }

    pub(super) async fn resolve_search(
        &self,
        layers: &ListLayers<'_, A>,
        list: &mut ResolvedList<A>,
        attributes: &[SelectedField<M>],
        context: &Context,
        display: Option<&DisplayPlan<'_, M>>,
    ) -> laravel::Result<()> {
        list.search = match self.source {
            ListSource::Query { table, .. } => {
                let plan = display.expect("table display");
                let visible = list.fields.as_ref().expect("table fields");
                let mut available = plan.searchable.clone();
                available.retain(|name| {
                    !plan.visible.contains(name.as_str()) || visible.contains(name.as_str())
                });
                table
                    .resolve_search(
                        self.access,
                        Some((&available, visible)),
                        &list.denied_columns,
                        &list.hidden_columns,
                    )
                    .await?
            }
            ListSource::Resource(_) => {
                layers
                    .search(
                        self.access,
                        context,
                        attributes
                            .iter()
                            .map(|field| (field.column.field, field.case.as_deref())),
                        &list.search_overrides,
                    )
                    .await?
            }
        };
        let mut columns = BTreeMap::new();
        for (field, value) in &self.column_searches {
            let name = field.resolve::<M>()?;
            if columns.insert(name.to_owned(), value.clone()).is_some() {
                return Err(invalid_selection(format!("columnSearches.{name}")));
            }
        }
        list.search
            .resolve(self.access, self.search_term.as_deref(), &columns)
    }

    async fn resolve_filter_input(
        &self,
        list: &mut ResolvedList<A>,
        context: &Context,
    ) -> laravel::Result<()> {
        let mut input = Map::new();
        for (field, value) in &self.filters {
            let invalid = || invalid_selection(format!("filters.{}", field.name));
            let name = field.resolve::<M>().map_err(|_| invalid())?;
            // The API sends a query builder group as a JSON string in its query string.
            let value = if self.is_api()
                && list.filters.iter().any(|filter| {
                    matches!(filter, BaseFilter::QueryBuilder(builder) if builder.name() == name)
                })
            {
                serde_json::from_str(value.as_str().ok_or_else(invalid)?).map_err(|_| invalid())?
            } else {
                value.clone()
            };
            if input.insert(name.to_owned(), value).is_some() {
                return Err(invalid());
            }
        }
        list.resolve_filters(
            self.access,
            input,
            context,
            matches!(self.source, ListSource::Query { .. }),
            &self.filter_defaults,
        )
        .await
    }

    /// Applies the active named conditions to the page query.
    #[expect(
        clippy::too_many_arguments,
        reason = "filters need the list's scope, fields and related values"
    )]
    fn match_filters(
        &self,
        mut query: Builder<M>,
        scope: &Builder<M>,
        mode: PaginationMode,
        list: &ResolvedList<A>,
        attributes: &[SelectedField<M>],
        display: Option<&DisplayPlan<'_, M>>,
        required: &mut Vec<&'static str>,
    ) -> laravel::Result<Builder<M>> {
        // Keep mandatory restrictions outside the callbacks, even when one returns a
        // replacement builder. Every `query()` callback shares one builder after all the
        // `base_query()` callbacks, so conditions on a shared join match the same joined row.
        let active: Vec<_> = list
            .filters
            .iter()
            .flat_map(|filter| match filter {
                BaseFilter::Filter(filter) => {
                    vec![(filter, list.values.get(filter.name()))]
                }
                BaseFilter::QueryBuilder(builder) => {
                    vec![(builder.filter.as_ref(), list.values.get(builder.name()))]
                }
                // A blank choice runs the blank query, with no value. The base query is a
                // separate condition without a `query()` callback.
                BaseFilter::Ternary(filter) => {
                    let value = list.values.get(filter.name());
                    let choice = value.and_then(Value::as_bool);
                    [filter.base_condition(choice), filter.query(choice)]
                        .into_iter()
                        .flatten()
                        .map(|condition| (condition, Some(value.unwrap_or(&Value::Null))))
                        .collect()
                }
                _ => Vec::new(),
            })
            .filter_map(|(filter, value)| Some((filter, value?)))
            .collect();
        let mut base = scope.clone();
        let mut base_modified = false;
        for &(filter, value) in &active {
            base_modified |= filter.apply(self.access, &mut base, value, true)?;
        }
        for filter in &list.filters {
            if let BaseFilter::QueryBuilder(builder) = filter
                && let Some(group) = list.values.get(builder.name())
                && let Some(condition) = builder.condition(
                    self.access,
                    &base,
                    mode,
                    group,
                    attributes,
                    display,
                    required,
                )?
            {
                query = query.filter(condition);
            }
        }
        let mut combined = base.clone();
        let mut queries = Vec::new();
        for &(filter, value) in &active {
            if filter.apply(self.access, &mut combined, value, false)? {
                queries.push((filter, value));
            }
        }
        if base_modified || !queries.is_empty() {
            // A `query()` callback may return a replacement builder that drops the other
            // conditions, so each one must also match on its own.
            let mut matches = vec![combined];
            if base_modified && !queries.is_empty() {
                matches.push(base.clone());
            }
            if queries.len() > 1 {
                for (filter, value) in queries {
                    let mut own = base.clone();
                    filter.apply(self.access, &mut own, value, false)?;
                    matches.push(own);
                }
            }
            for matching in matches {
                query = query.filter(matches_keys(matching, mode, None)?);
            }
        }
        Ok(query)
    }

    pub(crate) async fn prepare(
        &self,
        display: Option<&DisplayPlan<'_, M>>,
    ) -> laravel::Result<ListQuery<M, A>> {
        let prepared = self.prepare_page(display).await?;
        // Selections and exports consume the query without reading a page.
        if let Some(plan) = display {
            plan.project_related(&[], &mut [], false, None).await?;
        }
        Ok(prepared)
    }

    fn prepare_related_queries(
        list: &ResolvedList<A>,
        models: &Builder<M>,
        plan: &DisplayPlan<'_, M>,
    ) -> laravel::Result<Vec<db::Expr>> {
        let mut names = BTreeSet::new();
        if list.search.search.is_some() && list.search.using.is_none() {
            names.extend(list.search.global.names());
        }
        for name in list.search.column_searches.keys() {
            names.extend(list.search.individual[name.as_str()].names());
        }
        for filter in &list.filters {
            if let BaseFilter::QueryBuilder(builder) = filter
                && let Some(group) = list.values.get(builder.name())
            {
                names.extend(builder.related_targets(group));
            }
        }
        let mut order = &[][..];
        if let Some(sort) = list.sort {
            names.insert(sort.name);
            if let Some(Sort::Related(paths)) = list.custom_sort(sort.name) {
                order = paths.as_slice();
                names.extend(paths.iter().map(String::as_str));
            }
        }
        plan.prepare_related(models, names)?;
        order
            .iter()
            .map(|path| {
                plan.related_query(path)
                    .map(|query| query.order.clone())
                    .ok_or_else(|| invalid_selection("sort"))
            })
            .collect()
    }

    #[expect(
        clippy::too_many_lines,
        reason = "each step of preparing a page reads the previous step's list and fields"
    )]
    pub(crate) async fn prepare_page(
        &self,
        display: Option<&DisplayPlan<'_, M>>,
    ) -> laravel::Result<ListQuery<M, A>> {
        if let ListSource::Resource(resource) = &self.source {
            resource.authorize_view_any(self.access).await?;
        }
        let layers = self.layers()?;
        let (mut list, mut attributes) =
            self.selection(&layers, display.map(|_| &(|_: &str| true) as _))?;
        if let Some(plan) = display {
            list.restrict_display(&mut attributes, plan);
        }
        let current;
        let context = if let Some(context) = self.context {
            context
        } else {
            current = Context::current();
            &current
        };
        let mode = self.mode.unwrap_or_else(|| {
            if self.data.as_ref().is_some_and(|data| data.options) {
                PaginationMode::Simple
            } else {
                layers.pagination_mode(self.access)
            }
        });
        self.authorize_fields(&mut list, &mut attributes, context, mode, display)
            .await?;
        let group_input = if self.reordering.is_some() {
            None
        } else {
            self.resolve_grouping(&layers, &mut list, context, mode)
                .await?
        };
        if let Some(requested) = &self.sort {
            let name = requested
                .resolve::<M>()
                .map_err(|_| invalid_selection("sort"))?;
            let name = list
                .sortable
                .get(name)
                .ok_or_else(|| invalid_selection("sort"))?;
            list.sort = Some((*name).into());
            list.direction = self.direction;
        }
        self.resolve_filter_input(&mut list, context).await?;
        if matches!(self.source, ListSource::Query { .. })
            || self.search_term.is_some()
            || !self.column_searches.is_empty()
        {
            self.resolve_search(&layers, &mut list, &attributes, context, display)
                .await?;
        }
        if self.data.is_some() {
            list.fields = Some(attributes.iter().map(|field| field.column.field).collect());
        }

        // A resource table's query already contains the registered resource's conditions.
        let (scope, links) = match &self.source {
            ListSource::Resource(resource) => {
                let mut scope = resource.scoped_query(self.access, None, mode)?;
                for condition in layers.all().rev().flat_map(|list| &list.conditions) {
                    scope = scope.filter((condition.0)(self.access));
                }
                (scope, None)
            }
            ListSource::Query { table, query, .. } => {
                table.relationship_query(layers.table_query(self.access, (**query).clone()))
            }
        };
        let models = scoped_models(&scope, mode)?;
        let related_order = match display {
            Some(plan) => Self::prepare_related_queries(&list, &models, plan)?,
            None => Vec::new(),
        };
        let (query, mut required) = self.query(context, models, &mut list, &attributes)?;
        let query = self.match_filters(
            query,
            &scope,
            mode,
            &list,
            &attributes,
            display,
            &mut required,
        )?;
        let query = list
            .search
            .apply(query, self.access, mode, &mut required, display)?;
        let search_only = match display {
            Some(plan) => plan.select_fields(&mut attributes, &required)?,
            None => BTreeSet::new(),
        };
        let filtered =
            (self.reordering.is_none() && self.data.is_none() && layers.has_summarizers())
                .then(|| query.clone());
        Ok(ListQuery {
            filtered,
            query,
            links,
            link_keys: Vec::new(),
            related_order,
            mode,
            scope,
            group_input,
            required,
            search_only,
            attributes,
            list,
            tied_boundary: false,
        })
    }

    pub(crate) async fn read(
        self,
        display: Option<&DisplayPlan<'_, M>>,
    ) -> laravel::Result<(RecordPage<M::Key>, ListQuery<M, A>, Vec<M>)> {
        let prepared = self.prepare_page(display).await?;
        self.read_prepared(prepared, display, false, None).await
    }

    pub(crate) async fn read_prepared(
        self,
        prepared: ListQuery<M, A>,
        display: Option<&DisplayPlan<'_, M>>,
        controls_only: bool,
        picker: Option<&Picker>,
    ) -> laravel::Result<(RecordPage<M::Key>, ListQuery<M, A>, Vec<M>)> {
        let size = prepared.list.size;
        if controls_only {
            if let Some(plan) = display {
                plan.project_related(&[], &mut [], false, None).await?;
            }
            return Ok((
                RecordPage {
                    records: Vec::new(),
                    page: self.page,
                    size,
                    pagination: Pagination::Counted(0),
                },
                prepared,
                Vec::new(),
            ));
        }
        if self.cursor.is_some() && prepared.mode != PaginationMode::Cursor {
            return Err(invalid_selection("cursor"));
        }
        let mut prepared = match self.reordering {
            Some(reorder) => prepared.reorder(reorder),
            None => prepared.order(self.access)?,
        };
        if let Some(plan) = display {
            if let Some(projected) = &plan.projected {
                prepared.attributes.retain(|field| {
                    projected.contains(field.column.field)
                        || prepared.required.contains(&field.column.field)
                });
            }
            for field in &plan.private {
                if !prepared.search_only.remove(field.column.field) {
                    prepared.attributes.push(field.clone());
                }
            }
        }
        let (models, pagination) = self.read_models(&mut prepared, picker).await?;

        let checked = |model: &M| -> laravel::Result<_> {
            let mut record = prepared.checked(model)?;
            if let ListSource::Resource(resource) = &self.source {
                record.read_identifier = resource.read_identifier(self.access, model)?;
            }
            Ok(record)
        };
        if models.is_empty()
            && let Some(model) = prepared.visibility_sample().await?
        {
            let record = checked(&model)?;
            if let Some(input) = &prepared.group_input {
                input
                    .values(&self, &prepared.list.grouping, &[model], &[record], None)
                    .await?;
            }
        }

        let mut records = Vec::with_capacity(models.len());
        for model in &models {
            let mut record = checked(model)?;
            SelectedField::hide_denied(&prepared.attributes, model, &mut record.attributes).await?;
            records.push(record);
        }
        let grouped = if let Some(plan) = display {
            let relationship = prepared
                .list
                .grouping
                .active()
                .and_then(|group| group.field().name.split_once('.'))
                .map(|(name, _)| name);
            plan.project_related(&models, &mut records, self.data.is_some(), relationship)
                .await?
        } else {
            None
        };
        if let Some(input) = &prepared.group_input {
            input
                .describe(&self, &prepared.list, &models, &mut records, grouped)
                .await?;
        }
        Ok((
            RecordPage {
                records,
                pagination,
                size,
                page: self.page,
            },
            prepared,
            models,
        ))
    }

    // Per-record policies can't run in SQL. Count and skip only eligible records, keeping
    // just the requested page in memory and stopping at the lookahead for uncounted reads.
    async fn picker_window(
        &self,
        picker: &Picker,
        prepared: &ListQuery<M, A>,
        query: Builder<M>,
        skip: u64,
        limit: u64,
        count: bool,
    ) -> laravel::Result<(Vec<M>, u64)> {
        let ListSource::Query {
            table, resource, ..
        } = &self.source
        else {
            unreachable!("pickers are table reads")
        };
        let mut batches = query.chunk(100);
        let mut models = Vec::new();
        let mut total = 0;
        while let Some(batch) = batches.try_next().await? {
            let keys = batch
                .iter()
                .map(|model| M::META.key.get(model).to_string())
                .collect();
            let labels = (picker.labels)(keys).await?;
            for model in batch {
                if !labels.contains_key(&M::META.key.get(&model).to_string()) {
                    continue;
                }
                if let Some(resource) = resource
                    && !resource.can_view(self.access, &model).await?
                {
                    continue;
                }
                if let Some(check) = table.selectable_check()
                    && !check(
                        self.context.expect("picker context").clone(),
                        prepared.selectable_record(&model).await?,
                    )
                    .await?
                {
                    continue;
                }
                total += 1;
                if total > skip && (models.len() as u64) < limit {
                    models.push(model);
                }
                if !count && models.len() as u64 == limit {
                    return Ok((models, total));
                }
            }
        }
        Ok((models, total))
    }

    async fn read_models(
        &self,
        prepared: &mut ListQuery<M, A>,
        picker: Option<&Picker>,
    ) -> laravel::Result<(Vec<M>, Pagination)> {
        let size = prepared.list.size;
        if let Some(reorder) = self.reordering {
            if reorder.saving {
                let (models, tied_boundary) = reorder
                    .locked_records(&prepared.query, self.page, size)
                    .await?;
                prepared.tied_boundary = tied_boundary;
                return Ok((models, Pagination::Counted(0)));
            }
            if !reorder.paginated {
                let models = prepared.query.get().await?;
                let total = models.len() as u64;
                return Ok((models, Pagination::Counted(total)));
            }
        }
        if let Some(picker) = picker
            && prepared.mode != PaginationMode::Cursor
        {
            let count = prepared.mode == PaginationMode::Default;
            let skip = self.page.saturating_sub(1).saturating_mul(size);
            let limit = size.saturating_add(u64::from(!count));
            let (mut models, total) = self
                .picker_window(picker, prepared, prepared.query.clone(), skip, limit, count)
                .await?;
            let pagination = if count {
                Pagination::Counted(total)
            } else {
                let more = models.len() as u64 > size;
                if more {
                    models.pop();
                }
                Pagination::Simple(more)
            };
            return Ok((models, pagination));
        }
        if prepared.links.is_some() && prepared.mode != PaginationMode::Cursor {
            return prepared.link_page(self.page).await;
        }
        match prepared.mode {
            PaginationMode::Default => {
                let page = prepared.query.paginate(size).page(self.page).await?;
                let total = page.total();
                Ok((page.into_items(), Pagination::Counted(total)))
            }
            PaginationMode::Simple => {
                let page = prepared.query.simple_paginate(size).page(self.page).await?;
                let more = page.has_more_pages();
                Ok((page.into_items(), Pagination::Simple(more)))
            }
            PaginationMode::Cursor => self.cursor_page(prepared, picker).await,
        }
    }
}

#[cfg(feature = "database")]
pub(super) fn scoped_models<M: Model>(
    scope: &Builder<M>,
    mode: PaginationMode,
) -> laravel::Result<Builder<M>> {
    // Paginate the model's keys once even if the source joins multiple matching rows.
    // Comparing or grouping whole rows isn't portable for columns like PostgreSQL JSON.
    #[expect(
        clippy::disallowed_methods,
        reason = "restrict the outer query to keys from the tenant-scoped source"
    )]
    let models = Builder::new(scope.on.clone(), M::META.table.into()).filter(matches_keys(
        scope.clone(),
        mode,
        None,
    )?);
    Ok(models)
}

#[cfg(feature = "database")]
pub(crate) struct ListQuery<M: Model, A> {
    pub query: Builder<M>,
    links: Option<Builder>,
    pub(crate) link_keys: Vec<u64>,
    related_order: Vec<db::Expr>,
    mode: PaginationMode,
    scope: Builder<M>,
    group_input: Option<GroupInput<M>>,
    required: Vec<&'static str>,
    search_only: BTreeSet<&'static str>,
    attributes: Vec<SelectedField<M>>,
    pub list: ResolvedList<A>,
    pub tied_boundary: bool,
    /// The matching records before ordering, kept for a list with summaries.
    filtered: Option<Builder<M>>,
}

#[cfg(feature = "database")]
impl<M: Model + Serialize, A> ListQuery<M, A> {
    // Page and file reads need an order. A bulk selection depends on its filters and searches.
    pub(crate) fn order(mut self, access: &A) -> laravel::Result<Self> {
        if let Some(input) = &self.group_input {
            input.order(access, &self.list.grouping, &mut self.query)?;
        }
        let direction = self.list.direction;
        let by = |name: &str| db::col(format!("{}.{name}", M::META.table)).order(direction);
        if let Some(sort) = self.list.sort {
            let field = self
                .attributes
                .iter()
                .find(|field| field.column.field == sort.name);
            if let Some(field) = field {
                self.required.push(field.column.field);
            }
            match self.list.custom_sort(sort.name) {
                Some(Sort::Query(order)) => order(
                    access,
                    &mut self.query,
                    direction,
                    if self.group_input.is_some() {
                        OrderMode::GroupedSort
                    } else {
                        OrderMode::Sort
                    },
                )?,
                Some(Sort::Related(_)) => {
                    for expression in self.related_order.drain(..) {
                        self.query = self.query.order_by(expression.order(direction));
                    }
                }
                Some(Sort::Fields(fields)) => {
                    for name in fields {
                        let column = SelectedField::<M>::new(*name)?.column;
                        self.query = self.query.order_by(by(column.name));
                        if column.name == M::META.key.name() {
                            return Ok(self);
                        }
                    }
                }
                Some(Sort::Provider(_)) => unreachable!("model sorts need a query"),
                None => {
                    let column = field
                        .ok_or_else(|| laravel::Error::msg("unavailable resource attribute"))?
                        .column;
                    if column.name != M::META.key.name() {
                        self.query = self.query.order_by(by(column.name));
                    }
                }
            }
        }
        self.query = self.query.order_by(M::META.key.expr().order(direction));
        Ok(self)
    }

    fn reorder(mut self, reorder: Reordering) -> Self {
        let column = db::col(format!("{}.{}", M::META.table, reorder.database_column));
        self.query = self
            .query
            .unordered()
            .order_by(column.order(reorder.direction))
            .order_by(M::META.key.expr().order(reorder.direction));
        if !reorder.paginated {
            self.list.sizes = Arc::default();
        }
        self
    }

    pub(crate) fn without_filters(&mut self) -> laravel::Result<()> {
        self.query = scoped_models(&self.scope, self.mode)?;
        Ok(())
    }

    pub(crate) async fn selectable_record(&self, model: &M) -> laravel::Result<Record<String>> {
        let mut record = self.checked(model)?;
        SelectedField::hide_denied(&self.attributes, model, &mut record.attributes).await?;
        if let Some(fields) = &self.list.fields {
            record
                .attributes
                .retain(|name, _| fields.contains(name.as_str()));
        }
        Ok(Record {
            key: record.key.to_string(),
            attributes: record.attributes,
            read_identifier: None,
            group: None,
        })
    }

    // Laravel's metadata doesn't expose Serde exclusions. An empty page or selection could
    // still reveal a hidden field, so check one model from the scope before user filters.
    pub(super) async fn visibility_sample(&self) -> laravel::Result<Option<M>> {
        if self.required.is_empty() && self.group_input.is_none() {
            return Ok(None);
        }
        self.scope.first().await
    }

    pub(crate) fn checked(&self, model: &M) -> laravel::Result<Record<M::Key>> {
        let mut record = project(model, &self.attributes)?;
        if self
            .required
            .iter()
            .any(|name| !record.attributes.contains_key(*name))
        {
            return Err(laravel::Error::msg("unavailable resource attribute"));
        }
        for &name in &self.search_only {
            record.attributes.remove(name);
        }
        Ok(record)
    }
}

#[cfg(feature = "database")]
impl<M: Model, A> Resource<M, A> {
    pub(crate) fn list_layers(
        &self,
        name: Option<&str>,
    ) -> laravel::Result<NamedAndDefault<'_, A>> {
        let default = self.list.as_deref();
        let named = name
            .map(|name| {
                self.lists
                    .get(name)
                    .map(Arc::as_ref)
                    .ok_or_else(|| laravel::Error::msg("unknown resource list"))
            })
            .transpose()?;
        if default.is_none() && named.is_none() {
            return Err(laravel::Error::msg("resource has no default list"));
        }
        Ok((named, default))
    }

    /// The caller's records in a list, after checking resource access.
    pub(crate) async fn list_query<'a>(
        &'a self,
        access: &A,
        (named, default): NamedAndDefault<'a, A>,
        mode: PaginationMode,
        context: &Context,
        active: Option<&'a (String, ListTab)>,
    ) -> laravel::Result<(Builder<M>, DisplaySource<'a, M, A>)> {
        let only = named
            .into_iter()
            .chain(default)
            .find_map(|list| list.only.as_deref());
        let mut query = self.scoped_query(access, None, mode)?;
        for condition in default
            .into_iter()
            .chain(named)
            .flat_map(|list| &list.conditions)
        {
            query = query.filter((condition.0)(access));
        }
        if let Some(condition) = active.and_then(|(_, tab)| tab.condition.as_ref()) {
            query = query.filter(condition.resolve(context).await?);
        }
        Ok((
            query,
            DisplaySource {
                resource: self,
                only,
                named,
                tab: active.map(|(key, tab)| (key.as_str(), tab.list.as_deref())),
            },
        ))
    }
}

#[cfg(feature = "database")]
impl<'a, M: Model + Serialize, A: Sync> IntoFuture for Paginate<'a, M, A> {
    type Output = laravel::Result<RecordPage<M::Key>>;
    type IntoFuture = Pin<Box<dyn Future<Output = Self::Output> + Send + 'a>>;

    fn into_future(self) -> Self::IntoFuture {
        Box::pin(async move { Ok(self.read(None).await?.0) })
    }
}

#[cfg(all(test, feature = "database"))]
mod tests;
