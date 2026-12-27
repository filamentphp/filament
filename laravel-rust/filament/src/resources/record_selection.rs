use std::collections::{BTreeMap, HashSet};
use std::future::IntoFuture;
use std::sync::Arc;

use laravel::auth::Authenticatable;
use laravel::db;
use laravel::model::Model;
use laravel::stream::TryStreamExt;
use serde::Serialize;
use serde_json::Value;

use super::filters::TextFilter;
use super::record_list::ListQuery;
use super::{AttributeName, RecordCheck, Resource, invalid_selection};
use crate::forms::BoxFuture;
use crate::panel::{CurrentPanel, tenancy::Verified};
use crate::tables::PaginationMode;

type Filters = Vec<(AttributeName<String>, Value)>;
type Values = BTreeMap<String, (Option<&'static str>, Value)>;

/// A server-side snapshot of the permitted keys and their original reads.
#[derive(Debug)]
pub struct RecordSelection<M: Model, A: Authenticatable> {
    resource: Arc<()>,
    actor: A::Id,
    panel: Option<String>,
    tenant: Option<String>,
    pub(crate) connection: Option<String>,
    list: Option<String>,
    filters: Filters,
    values: Values,
    pub(crate) targets: BTreeMap<String, (M::Key, Option<String>)>,
}

impl<M: Model + Serialize, A: Authenticatable> RecordSelection<M, A> {
    async fn query(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        filters: Option<&Filters>,
    ) -> laravel::Result<ListQuery<M, A>> {
        if !Arc::ptr_eq(&self.resource, &resource.identity)
            || access.auth_id() != self.actor
            || CurrentPanel::id() != self.panel
            || Verified::current().map(|tenant| tenant.key) != self.tenant
        {
            return Err(invalid_selection("scope"));
        }
        let (query, values) = resource
            .selection_query(
                access,
                self.list.as_deref(),
                filters.unwrap_or(&self.filters),
            )
            .await?;
        if values != self.values {
            return Err(invalid_selection("filters"));
        }
        Ok(query)
    }

    pub(crate) async fn verify(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        filters: Option<&Filters>,
    ) -> laravel::Result<()> {
        self.query(resource, access, filters).await?;
        if let Some(name) = &self.connection
            && db::connection(name)?.in_transaction()
        {
            return Err(laravel::Error::msg(
                "bulk actions require independent transactions",
            ));
        }
        Ok(())
    }

    pub(crate) async fn run(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        key: &M::Key,
        required: bool,
        identifier: Option<&str>,
        run: impl AsyncFnOnce(M) -> laravel::Result<()>,
    ) -> laravel::Result<()> {
        let prepared = self.query(resource, access, None).await?;
        resource
            .action_transaction(
                access,
                key.clone(),
                RecordCheck {
                    required,
                    identifier,
                    lock: true,
                },
                Some(prepared.query.clone()),
                async |model| {
                    if M::META.key.get(&model) != key
                        || model.__connection().name() != self.connection.as_deref()
                    {
                        return Err(laravel::abort(404));
                    }
                    if !resource.can_view(access, &model).await? {
                        return Err(laravel::abort(403));
                    }
                    prepared.checked(&model)?;
                    run(model).await
                },
            )
            .await
    }
}

impl<M: Model + Serialize, A: Authenticatable> Resource<M, A> {
    /// Selects the permitted records with these keys across all pages.
    pub fn select_records<'a>(
        &'a self,
        access: &'a A,
        keys: impl IntoIterator<Item = M::Key>,
    ) -> SelectRecords<'a, M, A, false> {
        SelectRecords {
            resource: self,
            access,
            keys: keys.into_iter().collect(),
            list: None,
            filters: Vec::new(),
        }
    }

    /// Selects all currently permitted matches, optionally excluding specific keys.
    pub fn select_all_records<'a>(&'a self, access: &'a A) -> SelectRecords<'a, M, A, true> {
        SelectRecords {
            resource: self,
            access,
            keys: HashSet::new(),
            list: None,
            filters: Vec::new(),
        }
    }

    async fn selection_query(
        &self,
        access: &A,
        list: Option<&str>,
        filters: &Filters,
    ) -> laravel::Result<(ListQuery<M, A>, Values)> {
        let mut read = self.paginate(access);
        if let Some(list) = list {
            read = read.list(list);
        }
        for (name, value) in filters {
            read = read.filter(name.clone(), value.clone());
        }
        let query = read
            .with_mode(PaginationMode::Default)
            .prepare(None)
            .await?;
        let mut values = Values::new();
        for filter in &query.list.filters {
            let name = filter.name();
            let Some(value) = query.list.values.get(name) else {
                continue;
            };
            // Bind the resolved option and its destination, not just the caller's string key.
            let attribute = filter.comparison().map(TextFilter::attribute_name);
            values.insert(name.to_owned(), (attribute, value.clone()));
        }
        Ok((query, values))
    }
}

/// A pending selection. Await it to freeze the matching keys.
#[derive(Debug)]
#[must_use = "the selection is captured only when awaited"]
pub struct SelectRecords<'a, M: Model, A, const ALL: bool> {
    resource: &'a Resource<M, A>,
    access: &'a A,
    keys: HashSet<M::Key>,
    list: Option<String>,
    filters: Filters,
}

impl<M: Model, A, const ALL: bool> SelectRecords<'_, M, A, ALL> {
    /// Selects from a named list instead of the default list.
    pub fn list(mut self, name: impl Into<String>) -> Self {
        self.list = Some(name.into());
        self
    }

    /// Applies a declared list filter.
    pub fn filter(
        mut self,
        name: impl Into<AttributeName<String>>,
        value: impl Into<Value>,
    ) -> Self {
        self.filters.push((name.into(), value.into()));
        self
    }
}

impl<M: Model, A> SelectRecords<'_, M, A, true> {
    /// Excludes these keys from the snapshot.
    pub fn except(mut self, keys: impl IntoIterator<Item = M::Key>) -> Self {
        self.keys = keys.into_iter().collect();
        self
    }
}

impl<'a, M: Model + Serialize, A: Authenticatable, const ALL: bool> IntoFuture
    for SelectRecords<'a, M, A, ALL>
{
    type Output = laravel::Result<RecordSelection<M, A>>;
    type IntoFuture = BoxFuture<'a, RecordSelection<M, A>>;

    fn into_future(self) -> Self::IntoFuture {
        Box::pin(async move {
            let (prepared, values) = self
                .resource
                .selection_query(self.access, self.list.as_deref(), &self.filters)
                .await?;
            let mut selection = RecordSelection {
                resource: Arc::clone(&self.resource.identity),
                actor: self.access.auth_id(),
                panel: CurrentPanel::id(),
                tenant: Verified::current().map(|tenant| tenant.key),
                connection: None,
                list: self.list,
                filters: self.filters,
                values,
                targets: BTreeMap::new(),
            };
            let query = prepared.query.clone().unordered();
            let included: Vec<_> = self.keys.iter().filter(|_| !ALL).cloned().collect();
            let batches = included.chunks(250).map(Some).chain(ALL.then_some(None));
            for batch in batches {
                let mut matches = query.clone();
                if let Some(keys) = batch {
                    matches = matches.filter(M::META.key.expr().is_in(keys.iter().cloned()));
                }
                // Release the reader between batches so a policy can query the same connection.
                let mut models = matches.lazy_by_id(250);
                while let Some(model) = models.try_next().await? {
                    let key = M::META.key.get(&model);
                    if self.keys.contains(key) == ALL
                        || !self.resource.can_view(self.access, &model).await?
                    {
                        continue;
                    }
                    prepared.checked(&model)?;
                    if selection.connection.is_none() {
                        selection.connection = model.__connection().name().map(str::to_owned);
                    }
                    let identifier = self.resource.read_identifier(self.access, &model)?;
                    selection
                        .targets
                        .insert(key.to_string(), (key.clone(), identifier));
                }
            }
            if selection.targets.is_empty()
                && let Some(model) = prepared.visibility_sample().await?
            {
                prepared.checked(&model)?;
            }
            Ok(selection)
        })
    }
}
