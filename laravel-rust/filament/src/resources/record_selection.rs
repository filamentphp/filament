use std::collections::{BTreeMap, HashSet};
use std::fmt;
use std::future::IntoFuture;
use std::sync::Arc;

use laravel::auth::Authenticatable;
use laravel::db;
use laravel::model::Model;
use laravel::stream::TryStreamExt;
use laravel::validation::InvalidInput;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use super::filters::TextFilter;
use super::record_list::{ListQuery, ResolvedList};
use super::search;
use super::{AttributeName, Record, RecordCheck, Resource, invalid_selection};
use crate::Context;
use crate::forms::{BoxFuture, CallbackFuture};
use crate::panel::{CurrentPanel, tenancy::Verified};
use crate::tables::{PaginationMode, TableRequest};

type Filters = Vec<(AttributeName<String>, Value)>;
pub(crate) type Selectable =
    Arc<dyn Fn(Context, Record<String>) -> CallbackFuture<bool> + Send + Sync>;

#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub(crate) struct SelectionValues {
    filters: BTreeMap<String, (Option<String>, Value)>,
    pub(crate) search: Option<String>,
    pub(crate) column_searches: BTreeMap<String, String>,
}

#[derive(PartialEq, Serialize, Deserialize)]
struct SearchTargets {
    columns: Vec<String>,
    queries: Vec<Option<String>>,
}

impl<A> From<&search::Targets<A>> for SearchTargets {
    fn from(targets: &search::Targets<A>) -> Self {
        Self {
            columns: targets
                .columns
                .iter()
                .map(|&name| name.to_owned())
                .chain(targets.mapped.iter().cloned())
                .collect(),
            queries: targets
                .queries
                .iter()
                .map(|(name, _)| name.map(str::to_owned))
                .collect(),
        }
    }
}

#[derive(Default, Serialize, Deserialize)]
pub(crate) struct Destinations {
    filters: BTreeMap<String, Option<String>>,
    global: Option<SearchTargets>,
    individual: BTreeMap<String, SearchTargets>,
}

impl Destinations {
    pub(crate) fn include<A>(&mut self, list: &ResolvedList<A>, values: &SelectionValues) {
        for (name, (attribute, _)) in &values.filters {
            self.filters.insert(name.clone(), attribute.clone());
        }
        if values.search.is_some() {
            self.global = Some((&list.search.global).into());
        }
        for name in values.column_searches.keys() {
            self.individual.insert(
                name.clone(),
                (&list.search.individual[name.as_str()]).into(),
            );
        }
    }
}

impl<A> ResolvedList<A> {
    // Bind each resolved option and its destination, not just the caller's string key.
    pub(crate) fn selection_values(&self) -> SelectionValues {
        let filters = self
            .filters
            .iter()
            .filter_map(|filter| {
                let name = filter.name();
                let value = self.values.get(name)?;
                let attribute = filter
                    .comparison()
                    .map(TextFilter::attribute_name)
                    .map(str::to_owned);
                Some((name.to_owned(), (attribute, value.clone())))
            })
            .collect();
        SelectionValues {
            filters,
            search: self.search.search.clone(),
            column_searches: self.search.column_searches.clone(),
        }
    }

    // A captured filter or search binds its keys even after the user removes it.
    pub(crate) fn keeps_destinations(&self, captured: &Destinations) -> bool {
        captured.global.as_ref().is_none_or(|targets| {
            self.search.enabled && *targets == SearchTargets::from(&self.search.global)
        }) && captured.individual.iter().all(|(name, targets)| {
            self.search
                .individual
                .get(name.as_str())
                .is_some_and(|current| *targets == SearchTargets::from(current))
        }) && captured.filters.iter().all(|(name, attribute)| {
            self.filters.iter().any(|filter| {
                filter.name() == name
                    && filter.comparison().map(TextFilter::attribute_name) == attribute.as_deref()
            })
        })
    }
}

pub(crate) fn selection_limit(limit: usize) -> laravel::Error {
    InvalidInput::new()
        .with(
            "arguments.selection",
            crate::localization::replace(
                "filament-tables::validation.max_selectable_records",
                &[("max", limit.to_string())],
            ),
        )
        .into()
}

#[derive(Serialize, Deserialize)]
pub(crate) struct Targets<K> {
    pub(crate) connection: Option<String>,
    pub(crate) keys: BTreeMap<String, (K, Option<String>)>,
}

impl<M: Model + Serialize, A: Sync> ListQuery<M, A> {
    pub(crate) async fn collect_targets(
        &self,
        resource: Option<&Resource<M, A>>,
        access: &A,
        keys: &HashSet<M::Key>,
        all: bool,
        selectable: Option<(&Context, &Selectable)>,
        maximum: Option<usize>,
    ) -> laravel::Result<Targets<M::Key>> {
        let mut targets = Targets {
            connection: None,
            keys: BTreeMap::new(),
        };
        self.matching_models(
            resource,
            access,
            keys,
            all,
            selectable,
            |model, identifier| {
                if targets.connection.is_none() {
                    targets.connection = model.__connection().name().map(str::to_owned);
                }
                let key = M::META.key.get(&model);
                targets
                    .keys
                    .insert(key.to_string(), (key.clone(), identifier));
                if let Some(limit) = maximum
                    && targets.keys.len() > limit
                {
                    return Err(selection_limit(limit));
                }
                Ok(())
            },
        )
        .await?;
        if targets.keys.is_empty()
            && let Some(model) = self.visibility_sample().await?
        {
            self.checked(&model)?;
        }
        Ok(targets)
    }

    pub(crate) async fn matching_models(
        &self,
        resource: Option<&Resource<M, A>>,
        access: &A,
        keys: &HashSet<M::Key>,
        all: bool,
        selectable: Option<(&Context, &Selectable)>,
        mut include: impl FnMut(M, Option<String>) -> laravel::Result<()> + Send,
    ) -> laravel::Result<()> {
        let query = self.query.clone().unordered();
        let included: Vec<_> = keys.iter().filter(|_| !all).cloned().collect();
        let batches = included.chunks(250).map(Some).chain(all.then_some(None));
        for batch in batches {
            let mut matches = query.clone();
            if let Some(keys) = batch {
                matches = matches.filter(M::META.key.expr().is_in(keys.iter().cloned()));
            }
            // Release the reader between batches so a policy can query the same connection.
            let mut models = matches.lazy_by_id(250);
            while let Some(model) = models.try_next().await? {
                let key = M::META.key.get(&model);
                if keys.contains(key) == all {
                    continue;
                }
                if let Some(resource) = resource
                    && !resource.can_view(access, &model).await?
                {
                    continue;
                }
                if let Some((context, check)) = selectable {
                    if !check(context.clone(), self.selectable_record(&model).await?).await? {
                        continue;
                    }
                } else {
                    self.checked(&model)?;
                }
                let identifier = resource
                    .map(|resource| resource.read_identifier(access, &model))
                    .transpose()?
                    .flatten();
                include(model, identifier)?;
            }
        }
        Ok(())
    }
}

/// A server-side snapshot of the permitted keys and their original reads.
pub struct RecordSelection<M: Model, A: Authenticatable> {
    resource: Arc<()>,
    actor: A::Id,
    panel: Option<String>,
    tenant: Option<String>,
    parents: Vec<(String, String)>,
    pub(crate) connection: Option<String>,
    list: Option<String>,
    filters: Filters,
    values: SelectionValues,
    pub(crate) destinations: Destinations,
    table: Option<Arc<TableRequest>>,
    /// Whether a table keeps keys that no longer match its applied filters or searches.
    retained: bool,
    selectable: Option<(Context, Selectable)>,
    pub(crate) targets: BTreeMap<String, (M::Key, Option<String>)>,
}

impl<M: Model + Serialize, A: Authenticatable> RecordSelection<M, A> {
    #[expect(
        clippy::too_many_arguments,
        reason = "a table selection binds the request, its filters and the snapshot together"
    )]
    pub(crate) fn for_table(
        resource: &Resource<M, A>,
        access: &A,
        request: Arc<TableRequest>,
        list: &ResolvedList<A>,
        destinations: Destinations,
        retained: bool,
        targets: Targets<M::Key>,
        selectable: Option<Selectable>,
    ) -> Self {
        Self {
            resource: Arc::clone(&resource.identity),
            actor: access.auth_id(),
            panel: CurrentPanel::id(),
            tenant: Verified::current().map(|tenant| tenant.key),
            parents: resource.parent_route_keys(),
            connection: targets.connection,
            list: None,
            filters: list
                .applied
                .iter()
                .map(|(name, value)| (name.into(), value.clone()))
                .collect(),
            values: list.selection_values(),
            destinations,
            selectable: selectable.map(|check| (request.context.clone(), check)),
            table: Some(request),
            retained,
            targets: targets.keys,
        }
    }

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
            || resource.parent_route_keys() != self.parents
        {
            return Err(invalid_selection("scope"));
        }
        let mut query = if let Some(request) = &self.table {
            if filters.is_some() {
                return Err(invalid_selection("filters"));
            }
            request
                .selection_query(resource, access, &self.filters, &self.values)
                .await?
        } else {
            resource
                .selection_query(
                    access,
                    self.list.as_deref(),
                    filters.unwrap_or(&self.filters),
                )
                .await?
        };
        if query.list.selection_values() != self.values
            || !query.list.keeps_destinations(&self.destinations)
        {
            return Err(invalid_selection("filters"));
        }
        if self.retained {
            // Retained keys need not match the current filters or searches, once authorized.
            query.without_filters()?;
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
                    self.check(resource, access, &prepared, key, &model).await?;
                    run(model).await
                },
            )
            .await
    }

    pub(crate) async fn run_together(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        required: bool,
        run: impl AsyncFnOnce(Vec<M>) -> laravel::Result<()>,
    ) -> laravel::Result<()> {
        let Some(name) = &self.connection else {
            return Err(laravel::abort(404));
        };
        db::connection(name)?
            .transaction(async |_| {
                let prepared = self.query(resource, access, None).await?;
                let mut models = Vec::with_capacity(self.targets.len());
                for (key, identifier) in self.targets.values() {
                    let model = prepared
                        .query
                        .clone()
                        .lock_for_update()
                        .find_or_fail(key.clone())
                        .await?;
                    self.check(resource, access, &prepared, key, &model).await?;
                    if required || identifier.is_some() {
                        resource.check_read_identifier(access, &model, identifier.as_deref())?;
                    }
                    models.push(model);
                }
                run(models).await
            })
            .await
    }

    async fn check(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        prepared: &ListQuery<M, A>,
        key: &M::Key,
        model: &M,
    ) -> laravel::Result<()> {
        if M::META.key.get(model) != key
            || model.__connection().name() != self.connection.as_deref()
        {
            return Err(laravel::abort(404));
        }
        if !resource.can_view(access, model).await? {
            return Err(laravel::abort(403));
        }
        if let Some((context, check)) = &self.selectable {
            if !check(context.clone(), prepared.selectable_record(model).await?).await? {
                return Err(laravel::abort(403));
            }
        } else {
            prepared.checked(model)?;
        }
        Ok(())
    }
}

impl<M: Model, A: Authenticatable> fmt::Debug for RecordSelection<M, A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("RecordSelection")
            .field("count", &self.targets.len())
            .finish_non_exhaustive()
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
    ) -> laravel::Result<ListQuery<M, A>> {
        let mut read = self.paginate(access);
        if let Some(list) = list {
            read = read.list(list);
        }
        for (name, value) in filters {
            read = read.filter(name.clone(), value.clone());
        }
        read.with_mode(PaginationMode::Default).prepare(None).await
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
            let prepared = self
                .resource
                .selection_query(self.access, self.list.as_deref(), &self.filters)
                .await?;
            let targets = prepared
                .collect_targets(
                    Some(self.resource),
                    self.access,
                    &self.keys,
                    ALL,
                    None,
                    None,
                )
                .await?;
            Ok(RecordSelection {
                resource: Arc::clone(&self.resource.identity),
                actor: self.access.auth_id(),
                panel: CurrentPanel::id(),
                tenant: Verified::current().map(|tenant| tenant.key),
                parents: self.resource.parent_route_keys(),
                connection: targets.connection,
                list: self.list,
                filters: self.filters,
                values: prepared.list.selection_values(),
                destinations: Destinations::default(),
                table: None,
                retained: false,
                selectable: None,
                targets: targets.keys,
            })
        })
    }
}
