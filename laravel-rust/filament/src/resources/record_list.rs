use std::future::IntoFuture;
use std::pin::Pin;
use std::sync::Arc;

use laravel::db::{self, Builder, Condition, Direction};
use laravel::model::{Field, Model};
use laravel::pagination::Paginator;
use serde::Serialize;
use serde_json::Value;

use super::filters::{Filter, Filters};
use super::{AttributeName, IntoAttributeNames, IntoItems, Record, Resource, Rule, project};

/// A field name, model column or callback returning either or `None`. `Kind` is inferred.
pub trait IntoDefaultSort<A, Kind> {
    #[doc(hidden)]
    fn into_default_sort(self) -> Rule<A, Option<AttributeName>>;
}

impl<A, N: Into<AttributeName>> IntoDefaultSort<A, ()> for N {
    fn into_default_sort(self) -> Rule<A, Option<AttributeName>> {
        let field = self.into();
        Rule(Box::new(move |_| Some(field)))
    }
}

impl<A, N: Into<AttributeName>, F: Fn(&A) -> N + Send + Sync + 'static> IntoDefaultSort<A, (N,)>
    for F
{
    fn into_default_sort(self) -> Rule<A, Option<AttributeName>> {
        Rule(Box::new(move |access| Some(self(access).into())))
    }
}

impl<A, N: Into<AttributeName>, F: Fn(&A) -> Option<N> + Send + Sync + 'static>
    IntoDefaultSort<A, Option<N>> for F
{
    fn into_default_sort(self) -> Rule<A, Option<AttributeName>> {
        Rule(Box::new(move |access| self(access).map(Into::into)))
    }
}

type DefaultSort<A> = (Rule<A, Option<AttributeName>>, Rule<A, Direction>);
type PageSizes<A> = Rule<A, laravel::Result<Arc<[u64]>>>;

/// A bounded list of records. Named lists inherit unspecified settings from the default list.
#[derive(Debug)]
pub struct RecordList<A> {
    only: Option<Vec<AttributeName>>,
    conditions: Vec<Rule<A, Condition>>,
    filters: Option<Filters<A>>,
    sorts: Option<Vec<AttributeName>>,
    default_sort: Option<DefaultSort<A>>,
    page_sizes: Option<PageSizes<A>>,
    default_page_size: Option<Rule<A, u64>>,
}

impl<A> RecordList<A> {
    /// Creates a list without additional restrictions.
    #[must_use]
    pub fn new() -> Self {
        Self {
            only: None,
            conditions: Vec::new(),
            filters: None,
            sorts: None,
            default_sort: None,
            page_sizes: None,
            default_page_size: None,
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

    /// Limits callers to a subset of sortable attributes.
    #[must_use]
    pub fn sorts<Kind>(mut self, names: impl IntoAttributeNames<'static, Kind>) -> Self {
        self.sorts = Some(names.into_attribute_names());
        self
    }

    /// Restores the inherited sort choices or all sortable attributes.
    #[must_use]
    pub fn without_sorts(mut self) -> Self {
        self.sorts = None;
        self
    }

    /// Sorts by a readable field when the caller doesn't request a sort.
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
            .map_or_else(|| Rule(Box::new(|_| None)), |(field, _)| field);
        self.default_sort = Some((field, direction.into()));
        self
    }

    /// Restores ascending primary-key ordering when the caller doesn't request a sort.
    #[must_use]
    pub fn without_default_sort(mut self) -> Self {
        self.default_sort = Some((Rule(Box::new(|_| None)), Direction::Asc.into()));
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

    fn page_size(
        &self,
        defaults: &Self,
        access: &A,
        page: u64,
        per_page: Option<u64>,
    ) -> laravel::Result<u64> {
        let sizes = self
            .page_sizes
            .as_ref()
            .or(defaults.page_sizes.as_ref())
            .map(|sizes| (sizes.0)(access))
            .transpose()?;
        let sizes = sizes.as_deref().unwrap_or(&[5, 10, 25, 50]);
        let default = match self
            .default_page_size
            .as_ref()
            .or(defaults.default_page_size.as_ref())
        {
            Some(size) => (size.0)(access),
            None if sizes.contains(&10) => 10,
            None => sizes[0],
        };
        if !sizes.contains(&default) {
            return Err(laravel::Error::msg(
                "the default page size must be one of the permitted page sizes",
            ));
        }

        let size = per_page.unwrap_or(default);
        // Laravel would silently clamp the page number to its supported range.
        if !sizes.contains(&size)
            || page == 0
            || u32::try_from(page).is_err()
            || page > i64::MAX as u64 / size
        {
            return Err(laravel::Error::msg("invalid resource page or page size"));
        }
        Ok(size)
    }
}

impl<A> Default for RecordList<A> {
    fn default() -> Self {
        Self::new()
    }
}

/// A pending list read from [`Resource::paginate`].
#[derive(Debug)]
#[must_use = "the query only runs when awaited"]
pub struct Paginate<'a, M: Model, A> {
    resource: &'a Resource<M, A>,
    access: &'a A,
    list: Option<String>,
    filters: Vec<(AttributeName<String>, Value)>,
    sort: Option<AttributeName<String>>,
    direction: Direction,
    page: u64,
    per_page: Option<u64>,
}

impl<'a, M: Model, A> Paginate<'a, M, A> {
    pub(super) fn new(resource: &'a Resource<M, A>, access: &'a A) -> Self {
        Self {
            resource,
            access,
            list: None,
            filters: Vec::new(),
            sort: None,
            direction: Direction::Asc,
            page: 1,
            per_page: None,
        }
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

    /// Orders by a permitted, readable field, breaking ties by primary key.
    pub fn sort(mut self, name: impl Into<AttributeName<String>>) -> Self {
        self.sort = Some(name.into());
        self
    }

    /// Sets the direction for `sort()`, ascending by default. Does not change the list's default order.
    pub fn direction(mut self, direction: Direction) -> Self {
        self.direction = direction;
        self
    }

    /// Requests this page, starting at 1.
    pub fn page(mut self, page: u64) -> Self {
        self.page = page;
        self
    }

    /// Requests one of the list's permitted page sizes.
    pub fn per_page(mut self, size: u64) -> Self {
        self.per_page = Some(size);
        self
    }

    fn query<'s>(
        &self,
        mut query: Builder<M>,
        filters: &[Filter<A>],
        sort: Option<&'s str>,
        direction: Direction,
        attributes: &[&Field<M>],
    ) -> laravel::Result<(Builder<M>, Vec<&'s str>)> {
        // Resolve names through the model, never through caller-supplied SQL identifiers.
        let column = |name: &str| {
            attributes
                .iter()
                .find(|column| column.field == name)
                .ok_or_else(|| laravel::Error::msg("unavailable resource attribute"))
        };
        let qualified = |name: &str| db::col(format!("{}.{name}", M::META.table));
        let mut required = Vec::new();
        for (name, value) in &self.filters {
            let name = name.resolve::<M>()?;
            let filter = filters
                .iter()
                .find(|filter| filter.name() == name)
                .ok_or_else(|| laravel::Error::msg("invalid resource filter"))?;
            let field = column(filter.attribute_name())?;
            query =
                query.filter(qualified(field.name).eq(filter.bind(self.access, field, value)?));
            required.push(field.field);
        }

        if let Some(name) = sort {
            required.push(name);
            let name = column(name)?.name;
            if name != M::META.key.name() {
                query = query.order_by(qualified(name).order(direction));
            }
        }
        Ok((
            query.order_by(M::META.key.expr().order(direction)),
            required,
        ))
    }
}

impl<'a, M: Model + Serialize, A: Sync> IntoFuture for Paginate<'a, M, A> {
    type Output = laravel::Result<Paginator<Record<M::Key>>>;
    type IntoFuture = Pin<Box<dyn Future<Output = Self::Output> + Send + 'a>>;

    fn into_future(self) -> Self::IntoFuture {
        Box::pin(async move {
            self.resource.authorize_view_any(self.access).await?;

            let empty = RecordList::new();
            let default = self.resource.list.as_ref();
            let (list, defaults) = match self.list.as_deref() {
                Some(name) => (
                    self.resource
                        .lists
                        .get(name)
                        .ok_or_else(|| laravel::Error::msg("unknown resource list"))?,
                    default.unwrap_or(&empty),
                ),
                None => (
                    default.ok_or_else(|| laravel::Error::msg("resource has no default list"))?,
                    &empty,
                ),
            };
            let size = list.page_size(defaults, self.access, self.page, self.per_page)?;
            let requested = self
                .sort
                .as_ref()
                .map(AttributeName::resolve::<M>)
                .transpose()?;
            let (sort, direction) = if let Some(name) = requested {
                if let Some(sorts) = list.sorts.as_ref().or(defaults.sorts.as_ref()) {
                    for field in sorts {
                        field.resolve::<M>()?;
                    }
                    if !sorts.iter().any(|field| field.name == name) {
                        return Err(laravel::Error::msg("invalid resource sort"));
                    }
                }
                (Some(name), self.direction)
            } else if let Some((field, direction)) = list
                .default_sort
                .as_ref()
                .or(defaults.default_sort.as_ref())
            {
                let direction = (direction.0)(self.access);
                let field = (field.0)(self.access);
                if let Some(field) = field {
                    field.resolve::<M>()?;
                }
                (field.map(|field| field.name), direction)
            } else {
                (None, Direction::Asc)
            };

            let only = list.only.as_deref().or(defaults.only.as_deref());
            let attributes = self
                .resource
                .attributes
                .selected(self.access, only, requested)?;
            let filters = match (&list.filters, &defaults.filters) {
                (Some(filters), defaults) => {
                    filters.resolve::<M>(self.access, defaults.as_ref())?
                }
                (None, Some(filters)) => filters.resolve::<M>(self.access, None)?,
                (None, None) => Vec::new(),
            };

            let mut scope = self.resource.scoped(self.access, None)?.unordered();
            for condition in defaults.conditions.iter().chain(&list.conditions) {
                scope = scope.filter((condition.0)(self.access));
            }
            // Paginate the model's keys once even if the source joins multiple matching rows.
            // Comparing or grouping whole rows isn't portable for columns like PostgreSQL JSON.
            let keys = scope.clone().select_column(M::META.key.expr());
            #[expect(
                clippy::disallowed_methods,
                reason = "restrict the outer query to keys from the tenant-scoped resource"
            )]
            let models = Builder::new(scope.on.clone(), M::META.table.into())
                .filter(M::META.key.expr().is_in(keys));
            let (query, required) = self.query(models, &filters, sort, direction, &attributes)?;
            let page = query.paginate(size).page(self.page).await?;

            let checked = |model: &M| {
                let record = project(model, &attributes)?;
                if required
                    .iter()
                    .any(|name| !record.attributes.contains_key(*name))
                {
                    return Err(laravel::Error::msg("unavailable resource attribute"));
                }
                Ok(record)
            };
            // Laravel's metadata doesn't expose Serde exclusions. Even an empty filtered page
            // could reveal a hidden field through its total. Check one scoped model in that case.
            if page.items().is_empty()
                && !required.is_empty()
                && let Some(model) = scope.first().await?
            {
                checked(&model)?;
            }

            let records = page
                .items()
                .iter()
                .map(checked)
                .collect::<laravel::Result<_>>()?;
            Ok(Paginator::new(records, page.total(), size, self.page))
        })
    }
}
