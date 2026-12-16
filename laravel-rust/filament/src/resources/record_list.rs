use std::future::IntoFuture;
use std::pin::Pin;

use laravel::db::{self, Builder, Condition, Direction, Expr};
use laravel::model::{Field, Model};
use laravel::pagination::Paginator;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use super::filters::{Filter, Filters};
use super::{Record, Resource, Rule, project};

/// A bounded list of records. Named lists inherit unspecified settings from the default list.
#[derive(Debug)]
pub struct RecordList<A> {
    only: Option<Vec<&'static str>>,
    conditions: Vec<Rule<A, Condition>>,
    filters: Option<Filters<A>>,
    sorts: Option<Vec<&'static str>>,
    default_sort: Option<(Option<&'static str>, Direction)>,
    page_sizes: Option<Vec<u64>>,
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
        }
    }

    /// Narrows the resource's readable attributes for this list.
    #[must_use]
    pub fn only(mut self, names: impl IntoIterator<Item = &'static str>) -> Self {
        self.only = Some(names.into_iter().collect());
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
    pub fn sorts(mut self, names: impl IntoIterator<Item = &'static str>) -> Self {
        self.sorts = Some(names.into_iter().collect());
        self
    }

    /// Restores the inherited sort choices or all sortable attributes.
    #[must_use]
    pub fn without_sorts(mut self) -> Self {
        self.sorts = None;
        self
    }

    /// Sorts by a readable field when the caller doesn't request a sort.
    #[must_use]
    pub fn default_sort(mut self, name: &'static str) -> Self {
        self.default_sort = Some((Some(name), Direction::Asc));
        self
    }

    /// Sets the default direction, including the primary-key tie-breaker. Without a
    /// `default_sort()` on this list, this orders by primary key alone.
    #[must_use]
    pub fn default_sort_direction(mut self, direction: Direction) -> Self {
        self.default_sort.get_or_insert((None, Direction::Asc)).1 = direction;
        self
    }

    /// Restores ascending primary-key ordering when the caller doesn't request a sort.
    #[must_use]
    pub fn without_default_sort(mut self) -> Self {
        self.default_sort = Some((None, Direction::Asc));
        self
    }

    /// Replaces the permitted page sizes. The default size is 10 if allowed, otherwise the first.
    ///
    /// # Panics
    ///
    /// Panics if no sizes are given or a size isn't a positive database limit.
    #[must_use]
    pub fn paginated(mut self, sizes: impl IntoIterator<Item = u64>) -> Self {
        let sizes = sizes.into_iter().collect::<Vec<_>>();
        assert!(
            !sizes.is_empty()
                && sizes
                    .iter()
                    .all(|size| (1..=i64::MAX as u64).contains(size)),
            "a list needs positive page sizes"
        );
        self.page_sizes = Some(sizes);
        self
    }

    fn page_size(&self, defaults: &Self, page: u64, per_page: Option<u64>) -> laravel::Result<u64> {
        let sizes = self
            .page_sizes
            .as_deref()
            .or(defaults.page_sizes.as_deref())
            .unwrap_or(&[5, 10, 25, 50]);
        let size = per_page.unwrap_or_else(|| if sizes.contains(&10) { 10 } else { sizes[0] });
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
    filters: Vec<(String, Value)>,
    sort: Option<String>,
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

    /// Requires a permitted, readable field to equal a string, number, or boolean.
    pub fn filter(mut self, name: impl Into<String>, value: impl Into<Value>) -> Self {
        self.filters.push((name.into(), value.into()));
        self
    }

    /// Orders by a permitted, readable field, breaking ties by primary key.
    pub fn sort(mut self, name: impl Into<String>) -> Self {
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
        filters: &[Filter],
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
            let filter = filters
                .iter()
                .find(|filter| filter.name() == name)
                .ok_or_else(|| laravel::Error::msg("invalid resource filter"))?;
            let (attribute, value) = filter.target(value)?;
            let name = column(attribute)?.name;
            query = query.filter(qualified(name).eq(scalar::<M>(name, value)?));
            required.push(attribute);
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
            let size = list.page_size(defaults, self.page, self.per_page)?;
            let sorts = list.sorts.as_ref().or(defaults.sorts.as_ref());
            let (sort, direction) = match self.sort.as_deref() {
                Some(name) if sorts.is_none_or(|names| names.contains(&name)) => {
                    (Some(name), self.direction)
                }
                Some(_) => return Err(laravel::Error::msg("invalid resource sort")),
                None => list
                    .default_sort
                    .or(defaults.default_sort)
                    .unwrap_or((None, Direction::Asc)),
            };

            let only = list.only.as_deref().or(defaults.only.as_deref());
            let attributes =
                self.resource
                    .attributes
                    .selected(self.access, only, self.sort.as_deref())?;
            let filters = match (&list.filters, &defaults.filters) {
                (Some(filters), defaults) => filters.resolve(self.access, defaults.as_ref())?,
                (None, Some(filters)) => filters.resolve(self.access, None)?,
                (None, None) => Vec::new(),
            };

            let mut scope = self.resource.scoped(self.access, None).unordered();
            for condition in defaults.conditions.iter().chain(&list.conditions) {
                scope = scope.filter((condition.0)(self.access));
            }
            // Paginate the model's keys once even if the source joins multiple matching rows.
            // Comparing or grouping whole rows isn't portable for columns like PostgreSQL JSON.
            let keys = scope.clone().select_column(M::META.key.expr());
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

fn scalar<M: Model>(column: &str, value: &Value) -> laravel::Result<Expr> {
    match value {
        // Bind the native key, since PostgreSQL can't compare a UUID column with text.
        Value::String(_) | Value::Number(_) | Value::Bool(_) if column == M::META.key.name() => {
            Ok(db::expr(M::Key::deserialize(value)?))
        }
        Value::String(text) => Ok(db::expr(text)),
        Value::Bool(value) => Ok(db::expr(value)),
        Value::Number(number) => number
            .as_i64()
            .map(db::expr)
            .or_else(|| number.as_u64().map(db::expr))
            .or_else(|| number.as_f64().map(db::expr))
            .ok_or_else(|| laravel::Error::msg("invalid resource filter number")),
        _ => Err(laravel::Error::msg(
            "a resource filter needs a scalar value",
        )),
    }
}
