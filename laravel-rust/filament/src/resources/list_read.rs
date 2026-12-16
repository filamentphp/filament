use std::future::IntoFuture;
use std::pin::Pin;

use laravel::db::{self, Builder, Condition, Direction, Expr};
use laravel::model::{Field, Model};
use laravel::pagination::Paginator;
use serde::Serialize;
use serde_json::Value;

use super::{Record, RecordRead, Resource, project};

/// A bounded list of records. Use `ListRead::default()` for the unnamed list.
#[derive(Debug)]
pub struct ListRead {
    pub(super) selection: RecordRead,
    conditions: Vec<Condition>,
    filters: Vec<&'static str>,
    sorts: Vec<&'static str>,
    default_sort: Option<&'static str>,
    default_direction: Direction,
    page_sizes: Vec<u64>,
}

impl ListRead {
    /// Creates a named list.
    ///
    /// # Panics
    ///
    /// Panics if the name is empty.
    #[must_use]
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            selection: RecordRead::new(name),
            ..Self::default()
        }
    }

    /// Narrows the resource's readable attributes for this list.
    #[must_use]
    pub fn only(mut self, names: impl IntoIterator<Item = &'static str>) -> Self {
        self.selection = self.selection.only(names);
        self
    }

    /// Removes the list's selection, keeping the resource's attribute restrictions.
    #[must_use]
    pub fn without_only(mut self) -> Self {
        self.selection = self.selection.without_only();
        self
    }

    /// Adds a condition to every query for this list, such as `Project::active.eq(true)`.
    #[must_use]
    pub fn filter(mut self, condition: Condition) -> Self {
        self.conditions.push(condition);
        self
    }

    /// Replaces the readable fields callers may filter by equality.
    #[must_use]
    pub fn filters(mut self, names: impl IntoIterator<Item = &'static str>) -> Self {
        self.filters = names.into_iter().collect();
        self
    }

    /// Replaces the readable fields callers may sort by.
    #[must_use]
    pub fn sorts(mut self, names: impl IntoIterator<Item = &'static str>) -> Self {
        self.sorts = names.into_iter().collect();
        self
    }

    /// Sorts by a readable field when the caller doesn't request a sort.
    #[must_use]
    pub fn default_sort(mut self, name: &'static str) -> Self {
        self.default_sort = Some(name);
        self.default_direction = Direction::Asc;
        self
    }

    /// Sets the direction for the default sort, including its primary-key tie-breaker.
    #[must_use]
    pub fn default_sort_direction(mut self, direction: Direction) -> Self {
        self.default_direction = direction;
        self
    }

    /// Restores ascending primary-key ordering when the caller doesn't request a sort.
    #[must_use]
    pub fn without_default_sort(mut self) -> Self {
        self.default_sort = None;
        self.default_direction = Direction::Asc;
        self
    }

    /// Replaces the permitted page sizes. The default size is 10 if allowed, otherwise the first.
    ///
    /// # Panics
    ///
    /// Panics if no sizes are given or a size isn't a positive database limit.
    #[must_use]
    pub fn paginated(mut self, sizes: impl IntoIterator<Item = u64>) -> Self {
        self.page_sizes = sizes.into_iter().collect();
        assert!(
            !self.page_sizes.is_empty()
                && self
                    .page_sizes
                    .iter()
                    .all(|size| (1..=i64::MAX as u64).contains(size)),
            "a list needs positive page sizes"
        );
        self
    }

    fn page_size(&self, page: u64, per_page: Option<u64>) -> laravel::Result<u64> {
        let size = per_page.unwrap_or_else(|| {
            if self.page_sizes.contains(&10) {
                10
            } else {
                self.page_sizes[0]
            }
        });
        // Laravel would silently clamp the page number to its supported range.
        if !self.page_sizes.contains(&size)
            || page == 0
            || u32::try_from(page).is_err()
            || page > i64::MAX as u64 / size
        {
            return Err(laravel::Error::msg("invalid resource page or page size"));
        }
        Ok(size)
    }
}

impl Default for ListRead {
    fn default() -> Self {
        Self {
            selection: RecordRead::default(),
            conditions: Vec::new(),
            filters: Vec::new(),
            sorts: Vec::new(),
            default_sort: None,
            default_direction: Direction::Asc,
            page_sizes: vec![5, 10, 25, 50],
        }
    }
}

/// A pending list read from [`Resource::paginate`].
#[derive(Debug)]
#[must_use = "the query only runs when awaited"]
pub struct Paginate<'a, M: Model, A> {
    resource: &'a Resource<M, A>,
    access: &'a A,
    read: Option<String>,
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
            read: None,
            filters: Vec::new(),
            sort: None,
            direction: Direction::Asc,
            page: 1,
            per_page: None,
        }
    }

    /// Selects a named list instead of the unnamed one.
    pub fn read(mut self, name: impl Into<String>) -> Self {
        self.read = Some(name.into());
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

    /// Sets the requested sort direction, ascending by default.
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

    fn query(
        &self,
        mut query: Builder<M>,
        list: &ListRead,
        attributes: &[&Field<M>],
    ) -> laravel::Result<Builder<M>> {
        // Resolve names through the model, never through caller-supplied SQL identifiers.
        let column = |name: &str| {
            attributes
                .iter()
                .find(|column| column.field == name)
                .ok_or_else(|| laravel::Error::msg("unavailable resource attribute"))
        };
        let qualified = |name: &str| db::col(format!("{}.{name}", M::META.table));
        for (name, value) in &self.filters {
            if !list.filters.contains(&name.as_str()) {
                return Err(laravel::Error::msg("invalid resource filter"));
            }
            query = query.filter(qualified(column(name)?.name).eq(scalar(value)?));
        }

        let (sort, direction) = match self.sort.as_deref() {
            Some(name) if list.sorts.contains(&name) => (Some(name), self.direction),
            Some(_) => return Err(laravel::Error::msg("invalid resource sort")),
            None => (list.default_sort, list.default_direction),
        };
        if let Some(name) = sort {
            let name = column(name)?.name;
            if name != M::META.key.name() {
                query = query.order_by(qualified(name).order(direction));
            }
        }
        Ok(query.order_by(M::META.key.expr().order(direction)))
    }
}

impl<'a, M: Model + Serialize, A: Sync> IntoFuture for Paginate<'a, M, A> {
    type Output = laravel::Result<Paginator<Record<M::Key>>>;
    type IntoFuture = Pin<Box<dyn Future<Output = Self::Output> + Send + 'a>>;

    fn into_future(self) -> Self::IntoFuture {
        Box::pin(async move {
            let list = self
                .resource
                .lists
                .get(&self.read)
                .ok_or_else(|| laravel::Error::msg("unknown list read"))?;
            let size = list.page_size(self.page, self.per_page)?;
            let attributes = self.resource.selected(self.access, &list.selection)?;
            let mut scope = self.resource.scoped(self.access).unordered();
            for condition in &list.conditions {
                scope = scope.filter(condition.clone());
            }
            let page = self
                .query(scope.clone(), list, &attributes)?
                .paginate(size)
                .page(self.page)
                .await?;

            let sort = self.sort.as_deref().or(list.default_sort);
            let checked = |model: &M| {
                let record = project(model, &attributes)?;
                if sort.is_some_and(|name| !record.attributes.contains_key(name))
                    || self
                        .filters
                        .iter()
                        .any(|(name, _)| !record.attributes.contains_key(name))
                {
                    return Err(laravel::Error::msg("unavailable resource attribute"));
                }
                Ok(record)
            };
            // Laravel's metadata doesn't expose Serde exclusions. Even an empty filtered page
            // could reveal a hidden field through its total. Check one scoped model in that case.
            if page.items().is_empty()
                && (!self.filters.is_empty() || sort.is_some())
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

fn scalar(value: &Value) -> laravel::Result<Expr> {
    match value {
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
