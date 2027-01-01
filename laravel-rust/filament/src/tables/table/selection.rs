use std::any::{Any, type_name};
use std::collections::{BTreeMap, BTreeSet, HashSet};
use std::sync::Arc;

use laravel::auth::{Access, Authenticatable};
use laravel::db::{self, Builder};
use laravel::model::Model;
use laravel::time::ToSpan;
use laravel::{OrAbort, cache, str};
use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::{Arguments, Caller, ColumnManager, Picker, SelectedRecords, Table, TableRequest};
use crate::Context;
use crate::actions::{ActionFailed, ActionRecords, BulkResult, BulkStatus, StaleRecord};
use crate::forms::BoxFuture;
use crate::panel::tenancy::Verified;
use crate::props::Prop;
use crate::resources::{
    AttributeName, Destinations, DisplayPlan, DisplaySource, ListLayers, ListQuery, ListSource,
    Paginate, Record, RecordCheck, RecordPage, RecordSelection, ResolvedList, Resource, Selectable,
    SelectionValues, Targets, invalid_selection, selection_limit,
};
use crate::support::state::sha256_hex;
use crate::tables::PaginationMode;

impl TableRequest {
    /// The selection of a table whose caller is `A`, or `None` for a table of another caller type.
    pub(crate) async fn bulk_selection<M: Model + Serialize, A: Send + Sync + 'static>(
        &self,
    ) -> laravel::Result<Option<BulkSelection<'_, M, A>>> {
        self.validate_owner()?;
        match (&*self.table as &dyn Any).downcast_ref::<Table<A>>() {
            Some(table) => BulkSelection::new(self, table).await.map(Some),
            None => Ok(None),
        }
    }

    /// Resolve the table before pagination. Only validated list inputs travel to a worker.
    pub(crate) async fn export_query<'a, M: Model + Serialize, A: Sync + 'static>(
        &'a self,
        resource: Option<&'a Resource<M, A>>,
        access: &A,
        selected: bool,
        visible_only: bool,
    ) -> laravel::Result<(
        ListQuery<M, A>,
        Map<String, Value>,
        Vec<&'static str>,
        ListLayers<'a, A>,
        Option<&'a [AttributeName]>,
    )> {
        let table = self.owner::<A>()?;
        let list = table
            .component
            .resource_reads
            .first()
            .and_then(|(_, list)| list.as_deref());
        if !selected && self.input.contains_key("selection") {
            return Err(laravel::abort(404));
        }
        let context = &self.context;
        let mut input = self.input.clone();
        input.retain(|name, _| {
            matches!(
                name.as_str(),
                "tab"
                    | "sort"
                    | "direction"
                    | "grouping"
                    | "groupingDirection"
                    | "filters"
                    | "search"
                    | "columnSearches"
                    | "columnState"
            )
        });
        if selected
            && !table.selection.clear.resolve(context).await?
            && !table.selection.page_only.resolve(context).await?
        {
            // A retained selection can span several different filters and searches.
            input.insert("filters".to_owned(), json!({}));
            input.remove("search");
            input.remove("columnSearches");
        }
        let mut arguments: Arguments =
            serde_json::from_value(Value::Object(input)).map_err(|_| laravel::abort(422))?;
        arguments.rendering = visible_only;
        let (query, tab, layers, only) = table
            .filtered_query(resource, context, access, &mut arguments)
            .await?;
        let mut query = query.order(access)?;
        let mut state = Map::new();
        state.insert("component".to_owned(), self.input["component"].clone());
        state.insert(
            "filters".to_owned(),
            Value::Object(query.list.applied.clone()),
        );
        if let Some(search) = &query.list.search.search {
            state.insert("search".to_owned(), search.clone().into());
        }
        if !query.list.search.column_searches.is_empty() {
            state.insert(
                "columnSearches".to_owned(),
                json!(query.list.search.column_searches),
            );
        }
        state.insert("list".to_owned(), json!(tab.map_or(list, |(_, list)| list)));
        if let Some((key, _)) = tab {
            state.insert("tab".to_owned(), key.into());
        }
        // Export defaults use visibility without a record, even for explicit layouts.
        query.list.row_only_columns.clear();
        let manager = ColumnManager::resolve(context, table, &query.list, &arguments).await?;
        let visible = manager
            .visible
            .iter()
            .map(|&index| table.columns[index].cell.name.name)
            .collect();
        // A server default need not be a sort the user can request.
        if let Some(sort) = arguments.sort {
            state.insert("sort".to_owned(), sort.into());
            state.insert("direction".to_owned(), arguments.direction.into());
        }
        Ok((query, state, visible, layers, only))
    }

    pub(crate) async fn selectable<M: Model + Serialize, A: 'static>(
        &self,
        query: &ListQuery<M, A>,
        model: &M,
    ) -> laravel::Result<bool> {
        match &self.owner::<A>()?.selection.check {
            Some(check) => check(self.context.clone(), query.selectable_record(model).await?).await,
            None => Ok(true),
        }
    }

    // Earlier writes can change a resource or list restriction. Rebuild it for each
    // target without fetching a new page or allowing any new keys into the selection.
    pub(crate) async fn selection_query<M: Model + Serialize, A: Authenticatable>(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        filters: &[(AttributeName<String>, Value)],
        values: &SelectionValues,
    ) -> laravel::Result<ListQuery<M, A>> {
        resource.authorize_view_any(access).await?;
        let table = self.owner::<A>()?;
        let (_, list) = table.component.resource_reads.first().or_abort(404)?;
        // The request names its tab, so every write replays that tab's list and condition.
        let arguments = Arguments {
            tab: self.input.get("tab").cloned(),
            ..Arguments::default()
        };
        let (source, display, mode) = table
            .resource_source(resource, &self.context, access, &arguments, list.as_deref())
            .await?;
        let tab = display.tab;
        let named = if tab.is_some() {
            display.named
        } else {
            table.named.as_deref()
        };
        let plan = DisplayPlan::new(
            &self.context,
            Some(&display),
            access,
            table,
            &table.layers(named),
        )
        .await?;
        let source = ListSource::Query {
            table,
            resource: Some(resource),
            query: Box::new(source),
            named,
            tab,
        };
        let mut read = Paginate::new(source, access)
            .with_context(&self.context)
            .with_mode(mode);
        for (name, value) in filters {
            read = read.filter(name.clone(), value.clone());
        }
        if let Some(term) = &values.search {
            read = read.search(term);
        }
        for (name, term) in &values.column_searches {
            read = read.column_search(name, term);
        }
        read.prepare(Some(&plan)).await
    }
}

pub(super) struct SelectionSettings {
    pub(super) check: Option<Selectable>,
    maximum: Prop<Option<usize>>,
    page_only: Prop<bool>,
    clear: Prop<bool>,
}

impl Default for SelectionSettings {
    fn default() -> Self {
        Self {
            check: None,
            maximum: Prop::fixed(None),
            page_only: false.into(),
            clear: true.into(),
        }
    }
}

impl<A> Table<A> {
    pub(super) fn resource<'a, M: Model>(
        &self,
        context: &'a Context,
    ) -> laravel::Result<Option<&'a Resource<M, A>>>
    where
        A: 'static,
    {
        self.component
            .resource_reads
            .first()
            .map(|(slug, _)| context.resource(slug))
            .transpose()
    }

    pub(super) fn tab(
        &self,
        arguments: &Arguments,
        context: &Context,
    ) -> laravel::Result<Option<(&str, Option<&str>)>> {
        self.tabs
            .as_ref()
            .map(|tabs| {
                let (key, tab) = arguments.active_tab(context, tabs)?;
                Ok((key.as_str(), tab.list.as_deref()))
            })
            .transpose()
    }

    async fn action_source<'a, M: Model>(
        &'a self,
        resource: Option<&'a Resource<M, A>>,
        context: &Context,
        access: &A,
        arguments: &mut Arguments,
    ) -> laravel::Result<(Builder<M>, Option<DisplaySource<'a, M, A>>, PaginationMode)> {
        match (resource, self.component.resource_reads.first()) {
            (Some(resource), Some((slug, list))) if *slug == resource.slug => {
                resource.authorize_view_any(access).await?;
                let (source, display, mode) = self
                    .resource_source(resource, context, access, arguments, list.as_deref())
                    .await?;
                Ok((source, Some(display), mode))
            }
            (None, None) => {
                let (source, mode) = self.query_source(context, access, arguments).await?;
                Ok((source, None, mode))
            }
            _ => Err(laravel::abort(404)),
        }
    }

    /// Every record the tab, filters and searches in `arguments` match on every page, before
    /// ordering. Exports and page table queries share it.
    pub(super) async fn filtered_query<'a, M: Model + Serialize>(
        &'a self,
        resource: Option<&'a Resource<M, A>>,
        context: &Context,
        access: &A,
        arguments: &mut Arguments,
    ) -> laravel::Result<(
        ListQuery<M, A>,
        Option<(&'a str, Option<&'a str>)>,
        ListLayers<'a, A>,
        Option<&'a [AttributeName]>,
    )>
    where
        A: Sync + 'static,
    {
        let (source, display, mode) = self
            .action_source(resource, context, access, arguments)
            .await?;
        let only = display.as_ref().and_then(|source| source.only);
        let tab = self.tab(arguments, context)?;
        let named = if tab.is_some() {
            display.as_ref().and_then(|source| source.named)
        } else {
            self.named.as_deref()
        };
        let layers = self.layers(named);
        let plan = DisplayPlan::new(context, display.as_ref(), access, self, &layers).await?;
        let source = ListSource::Query {
            table: self,
            resource,
            query: Box::new(source),
            named,
            tab,
        };
        let read = Paginate::new(source, access)
            .with_context(context)
            .with_mode(mode);
        let query = arguments.apply(read)?.prepare(Some(&plan)).await?;
        Ok((query, tab, layers, only))
    }

    /// Checks a projected record both when selecting and before running the handler.
    #[must_use]
    pub fn check_if_record_is_selectable_using<Fut>(
        mut self,
        check: impl Fn(Context, Record<String>) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
    {
        self.selection.check = Some(Arc::new(move |context, record| {
            Box::pin(check(context, record))
        }));
        self
    }

    /// Restores selection of every viewable record.
    #[must_use]
    pub fn without_check_if_record_is_selectable_using(mut self) -> Self {
        self.selection.check = None;
        self
    }

    /// Limits the selection across pages. A limit of one replaces the previous selection.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed count or a context callback.
    #[must_use]
    pub fn max_selectable_records(mut self, count: impl Into<Prop<Option<usize>>>) -> Self {
        let count = count.into();
        assert!(
            !count.is_expression(),
            "selection limits do not support form expressions"
        );
        self.selection.maximum = count;
        self
    }

    /// Removes the selection limit.
    #[must_use]
    pub fn without_max_selectable_records(mut self) -> Self {
        self.selection.maximum = Prop::fixed(None);
        self
    }

    /// Restricts the selection to records on the current page.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn select_current_page_only(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "page selection does not support form expressions"
        );
        self.selection.page_only = condition;
        self
    }

    /// Clears the selection when applied filters or searches change, by default.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn deselect_all_records_when_filtered(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "deselection does not support form expressions"
        );
        self.selection.clear = condition;
        self
    }

    async fn selection_scope<M: Model>(
        &self,
        context: &Context,
        arguments: &Arguments,
        tab: Option<(&str, Option<&str>)>,
        page: &RecordPage<M::Key>,
        query: &ListQuery<M, A>,
    ) -> laravel::Result<SelectionScope> {
        let maximum = self.selection.maximum.resolve(context).await?;
        if maximum == Some(0) {
            return Err(laravel::Error::msg(
                "the maximum number of selectable records must be positive",
            ));
        }
        Ok(SelectionScope {
            binding: self
                .selection_binding(
                    context,
                    tab,
                    (type_name::<M>(), M::META.table, M::META.connection),
                )
                .await?,
            maximum,
            page_only: self.selection.page_only.resolve(context).await?,
            clear: self.selection.clear.resolve(context).await?,
            position: Position {
                page: page.current_page(),
                cursor: arguments.cursor.clone(),
                size: page.per_page(),
            },
            values: query.list.selection_values(),
        })
    }

    async fn selection_binding(
        &self,
        context: &Context,
        tab: Option<(&str, Option<&str>)>,
        model: impl Serialize,
    ) -> laravel::Result<String> {
        let viewer = context.viewer_key().await?.or_abort(401)?;
        let resource = self.component.resource_reads.first();
        // Only the resolved tab and the list it reads are bound, so no token outlives a
        // change of tab or of the tab's list, and other tabs can change freely.
        let (tab, list) = match tab {
            Some((key, list)) => (Some(key), list),
            None => (None, resource.and_then(|(_, list)| list.as_deref())),
        };
        Ok(sha256_hex(serde_json::to_vec(&(
            viewer,
            context.panel_id(),
            Verified::current().map(|tenant| tenant.identity),
            context.request().host(),
            context.request().uri().path(),
            context.table_definition_key.as_deref(),
            context.surface_path.as_ref(),
            context.component_key.as_deref(),
            context.container(),
            (resource.map(|(slug, _)| slug), tab, list),
            model,
        ))?))
    }

    pub(super) async fn selection_controls<M: Model + Serialize>(
        &self,
        context: &Context,
        access: &A,
        arguments: &Arguments,
        tab: Option<(&str, Option<&str>)>,
        page: &RecordPage<M::Key>,
        query: &ListQuery<M, A>,
    ) -> laravel::Result<Controls>
    where
        A: Sync + 'static,
    {
        let resource = self.resource::<M>(context)?;
        let scope = self
            .selection_scope(context, arguments, tab, page, query)
            .await?;
        let changes = &arguments.changes;
        let mut snapshot = scope
            .restore::<M::Key, A>(changes.selection.as_deref(), &query.list)
            .await?;
        let updates = changes.validate(scope.page_only)?;
        if updates && changes.selection.is_some() && snapshot.is_none() {
            return Err(invalid_selection("selection"));
        }

        let all = changes.select_all == Some(true);
        let keys = if all {
            HashSet::new()
        } else {
            page.items().iter().map(|row| row.key.clone()).collect()
        };
        let available = query
            .collect_targets(
                resource,
                access,
                &keys,
                all,
                self.selection.check.as_ref().map(|check| (context, check)),
                if all { scope.maximum } else { None },
            )
            .await?;
        let mut rows: Vec<_> = page
            .items()
            .iter()
            .map(|row| (available.keys.contains_key(&row.key.to_string()), false))
            .collect();
        if all {
            snapshot = Some(scope.capture(available, true, &query.list));
        } else if updates {
            if scope.maximum == Some(1) && changes.select.is_some() {
                snapshot = None;
            }
            let snapshot = snapshot.get_or_insert_with(|| {
                scope.capture(
                    Targets {
                        connection: available.connection.clone(),
                        keys: BTreeMap::new(),
                    },
                    false,
                    &query.list,
                )
            });
            snapshot.change(changes, available)?;
        }
        let mut summary = None;
        if let Some(mut snapshot) = snapshot {
            if scope.page_only {
                let count = snapshot.targets.keys.len();
                snapshot
                    .targets
                    .keys
                    .retain(|_, (key, _)| keys.contains(key));
                if snapshot.targets.keys.len() != count {
                    snapshot.token = None;
                }
            }
            if !snapshot.targets.keys.is_empty() {
                scope.check_limit(&snapshot)?;
                for (row, (_, selected)) in page.items().iter().zip(&mut rows) {
                    *selected = snapshot.targets.keys.contains_key(&row.key.to_string());
                }
                summary = Some(scope.store(&snapshot).await?);
            }
        }
        Ok(Controls {
            rows,
            summary,
            maximum: scope.maximum,
            page_only: scope.page_only,
            options: None,
        })
    }

    #[expect(
        clippy::too_many_arguments,
        reason = "model and custom record sources share the same snapshot and option checks"
    )]
    pub(super) async fn picker_controls<
        K: Serialize + DeserializeOwned + Clone + Eq,
        R: ToString,
    >(
        &self,
        context: &Context,
        arguments: &Arguments,
        picker: &Picker,
        model: Option<&str>,
        list: &ResolvedList<A>,
        rows: &mut Vec<Record<R>>,
        collect: impl AsyncFnOnce(Vec<String>) -> laravel::Result<Targets<K>>,
    ) -> laravel::Result<Controls> {
        let scope = SelectionScope {
            binding: self.selection_binding(context, None, model).await?,
            maximum: picker.maximum,
            page_only: false,
            clear: false,
            position: Position {
                page: Some(arguments.page),
                cursor: arguments.cursor.clone(),
                size: list.size,
            },
            values: list.selection_values(),
        };
        let changes = &arguments.changes;
        let updates = changes.validate(true)?;
        let restored = scope
            .restore::<K, A>(changes.selection.as_deref(), list)
            .await?;
        if changes.selection.is_some() && restored.is_none() {
            return Err(invalid_selection("selection"));
        }
        let mut chosen = restored
            .as_ref()
            .map_or_else(|| picker.initial.clone(), |snapshot| snapshot.order.clone());
        let keys = chosen
            .iter()
            .cloned()
            .chain(rows.iter().map(|row| row.key.to_string()))
            .collect::<BTreeSet<_>>();
        let mut targets = collect(keys.into_iter().collect()).await?;
        let labels = (picker.labels)(targets.keys.keys().cloned().collect()).await?;
        targets.keys.retain(|key, _| labels.contains_key(key));
        if chosen.iter().any(|key| !targets.keys.contains_key(key))
            || restored.as_ref().is_some_and(|snapshot| {
                snapshot.targets.connection != targets.connection
                    || snapshot
                        .targets
                        .keys
                        .iter()
                        .any(|(key, target)| targets.keys.get(key) != Some(target))
            })
        {
            return Err(invalid_selection("selection"));
        }
        let mut snapshot = restored.unwrap_or_else(|| {
            scope.capture(
                Targets {
                    connection: targets.connection.clone(),
                    keys: chosen
                        .iter()
                        .map(|key| (key.clone(), targets.keys[key].clone()))
                        .collect(),
                },
                false,
                list,
            )
        });
        rows.retain(|row| targets.keys.contains_key(&row.key.to_string()));
        if updates {
            let visible: HashSet<_> = rows.iter().map(|row| row.key.to_string()).collect();
            targets.keys.retain(|key, _| visible.contains(key));
            if let Some(select) = &changes.select {
                if scope.maximum == Some(1) {
                    snapshot.targets.keys.clear();
                    chosen.clear();
                }
                chosen.extend(select.iter().cloned());
            }
            snapshot.change(changes, targets)?;
        }
        scope.check_limit(&snapshot)?;
        let mut seen = HashSet::new();
        chosen.retain(|key| snapshot.targets.keys.contains_key(key) && seen.insert(key.clone()));
        snapshot.order = chosen;
        let options = snapshot
            .order
            .iter()
            .map(|key| json!({"value": key, "label": labels[key]}))
            .collect();
        let summary = if snapshot.order.is_empty() || arguments.controls_only {
            None
        } else {
            Some(scope.store(&snapshot).await?)
        };
        Ok(Controls {
            rows: rows
                .iter()
                .map(|row| {
                    (
                        true,
                        snapshot.targets.keys.contains_key(&row.key.to_string()),
                    )
                })
                .collect(),
            summary,
            maximum: scope.maximum,
            page_only: false,
            options: Some(options),
        })
    }
}

impl<A: Sync + 'static> Table<A> {
    async fn snapshot<M: Model + Serialize>(
        request: &TableRequest,
        resource: Option<&Resource<M, A>>,
        access: &A,
    ) -> laravel::Result<(ListQuery<M, A>, Snapshot<M::Key>, bool)> {
        let context = &request.context;
        let table = request.owner::<A>()?;
        let mut arguments: Arguments = serde_json::from_value(Value::Object(request.input.clone()))
            .map_err(|_| invalid_selection("selection"))?;
        if arguments.changes.selection.is_none() {
            return Err(laravel::abort(409));
        }
        let (source, display, mode) = table
            .action_source(resource, context, access, &mut arguments)
            .await?;
        let tab = table.tab(&arguments, context)?;
        let SelectedRecords { page, query, .. } = table
            .selected_records(context, source, &mut arguments, access, display, mode)
            .await?;
        let scope = table
            .selection_scope(context, &arguments, tab, &page, &query)
            .await?;
        let snapshot = scope
            .restore::<M::Key, A>(arguments.changes.selection.as_deref(), &query.list)
            .await?
            .or_abort(409)?;
        if snapshot.targets.keys.is_empty()
            || (scope.page_only
                && snapshot
                    .targets
                    .keys
                    .values()
                    .any(|(key, _)| !page.items().iter().any(|row| row.key == *key)))
        {
            return Err(laravel::abort(409));
        }
        scope.check_limit(&snapshot)?;
        Ok((query, snapshot, !(scope.clear || scope.page_only)))
    }

    pub(crate) async fn export_targets<M: Model + Serialize>(
        request: &TableRequest,
        resource: Option<&Resource<M, A>>,
        access: &A,
    ) -> laravel::Result<(Targets<M::Key>, Destinations)> {
        let (_, snapshot, _) = Self::snapshot(request, resource, access).await?;
        Ok((snapshot.targets, snapshot.destinations))
    }

    pub(super) fn inline_selection<'a, M: Model + Serialize>(
        request: &'a TableRequest,
        run: InlineRun<'a>,
    ) -> BoxFuture<'a, Vec<BulkResult>>
    where
        A: Send,
    {
        Box::pin(async move {
            let InlineRun {
                name,
                authorize,
                chunk_size,
                handle,
            } = run;
            let table = request.owner::<A>()?;
            if table
                .resource::<M>(&request.context)?
                .is_some_and(|resource| resource.actions.definition(name).is_some())
            {
                return Err(laravel::Error::msg(format!(
                    "a bulk callback cannot replace the registered action [{name}]"
                )));
            }
            let selection = BulkSelection::<M, A>::new(request, table).await?;
            let (context, access) = (selection.context, &*selection.access);
            let (results, _) = selection
                .run_callback(
                    chunk_size,
                    |model| {
                        Box::pin(async move {
                            match authorize {
                                Some(authorize) => authorize(context, access, &model).await,
                                None => Ok(Access::allow()),
                            }
                        })
                    },
                    |models| handle(Box::new(models)),
                )
                .await?;
            Ok(results)
        })
    }
}

/// Checks one selected record for a bulk callback, given the request, the table's caller and the
/// model.
pub(crate) type RecordAuthorization = Arc<
    dyn for<'a> Fn(
            &'a Context,
            &'a (dyn Any + Send + Sync),
            &'a (dyn Any + Send + Sync),
        ) -> BoxFuture<'a, Access>
        + Send
        + Sync,
>;

/// An inline bulk callback's settings and its handler, which receives a `Vec` of the table's
/// models.
pub(crate) struct InlineRun<'a> {
    pub(crate) name: &'a str,
    pub(crate) authorize: Option<&'a RecordAuthorization>,
    pub(crate) chunk_size: Option<usize>,
    pub(crate) handle: &'a mut (dyn FnMut(Box<dyn Any + Send>) -> BoxFuture<'static, ()> + Send),
}

/// A table's selection, resolved for a run that checks every selected record again.
pub(crate) struct BulkSelection<'a, M: Model, A> {
    pub(crate) context: &'a Context,
    pub(crate) access: Caller<'a, A>,
    pub(crate) resource: Option<&'a Resource<M, A>>,
    query: ListQuery<M, A>,
    targets: Targets<M::Key>,
    selectable: Option<&'a Selectable>,
}

impl<'a, M: Model + Serialize, A: Send + Sync + 'static> BulkSelection<'a, M, A> {
    async fn new(request: &'a TableRequest, table: &'a Table<A>) -> laravel::Result<Self> {
        let context = &request.context;
        let access = table.caller(context).await?;
        let resource = table.resource::<M>(context)?;
        let (mut query, snapshot, retained) = Table::snapshot(request, resource, &access).await?;
        if retained {
            query.without_filters()?;
        }
        Ok(Self {
            context,
            access,
            resource,
            query,
            targets: snapshot.targets,
            selectable: table.selection.check.as_ref(),
        })
    }

    /// The selected keys, as strings, in the order of their results.
    pub(crate) fn keys(&self) -> impl Iterator<Item = &String> {
        self.targets.keys.keys()
    }

    pub(crate) fn ensure_independent(&self) -> laravel::Result<()> {
        if let Some(name) = &self.targets.connection
            && db::connection(name)?.in_transaction()
        {
            return Err(laravel::Error::msg(
                "bulk actions require independent transactions",
            ));
        }
        Ok(())
    }

    /// Runs `run` in its own transaction on the locked record, once it still belongs to the
    /// selection. `required` checks the read identifier it had when selected.
    pub(crate) async fn run(
        &self,
        name: &str,
        required: bool,
        run: impl AsyncFnOnce(M) -> laravel::Result<()>,
    ) -> laravel::Result<()> {
        let (key, identifier) = self.targets.keys.get(name).or_abort(404)?;
        let checked = async |model: M| {
            self.check(key, &model).await?;
            run(model).await
        };
        match self.resource {
            Some(resource) => {
                let read = RecordCheck {
                    required,
                    identifier: identifier.as_deref().filter(|_| required),
                    lock: true,
                };
                resource
                    .action_transaction(
                        &self.access,
                        key.clone(),
                        read,
                        Some(self.query.query.clone()),
                        checked,
                    )
                    .await
            }
            None if required => Err(laravel::Error::new(409, StaleRecord)),
            None => {
                ActionRecords::<M, A>::transaction(
                    self.query.query.clone(),
                    key.clone(),
                    true,
                    true,
                    checked,
                )
                .await
            }
        }
    }

    /// Calls `handle` once with the matching records that `authorize` allows, or once for each
    /// `chunk_size` selected keys. Returns the results and the number of denied records.
    ///
    /// Without chunks, an error from `handle` fails the request. With chunks, it is the result of
    /// the chunk's records, and an unknown outcome leaves the later chunks unattempted. Once a
    /// chunk has run, an error loading or checking a later chunk is reported and leaves that
    /// chunk and the rest unattempted, so the committed results are kept.
    pub(crate) async fn run_callback<'f>(
        &self,
        chunk_size: Option<usize>,
        authorize: impl Fn(M) -> BoxFuture<'f, Access>,
        mut handle: impl FnMut(Vec<M>) -> BoxFuture<'static, ()>,
    ) -> laravel::Result<(Vec<BulkResult>, usize)> {
        let names: Vec<&String> = self.keys().collect();
        let mut results = Vec::with_capacity(names.len());
        let mut denied = 0;
        let mut running = true;
        let mut ran = false;
        for chunk in names.chunks(chunk_size.unwrap_or(names.len()).max(1)) {
            let unattempted = |results: &mut Vec<BulkResult>| {
                results.extend(chunk.iter().map(|&name| BulkResult {
                    key: name.clone(),
                    status: BulkStatus::Unattempted,
                }));
            };
            if !running {
                unattempted(&mut results);
                continue;
            }
            let checked = async {
                // tenantquery:allow load: Load selected keys through the scoped selection, not a model relationship.
                let mut records = self.load(chunk).await?;
                let mut passed = Vec::with_capacity(records.len());
                let mut refused = 0;
                for &name in chunk {
                    if let Some(model) = records.remove(name) {
                        if authorize(model.clone()).await?.allowed() {
                            passed.push((name, model));
                        } else {
                            refused += 1;
                        }
                    }
                }
                Ok::<_, laravel::Error>((passed, refused))
            };
            let passed = match checked.await {
                Ok((passed, refused)) => {
                    denied += refused;
                    passed
                }
                Err(error) if !ran => return Err(error),
                // Earlier chunks have committed, so keep their results.
                Err(error) => {
                    laravel::report(error);
                    running = false;
                    unattempted(&mut results);
                    continue;
                }
            };
            if passed.is_empty() {
                results.extend(chunk.iter().map(|&name| BulkResult {
                    key: name.clone(),
                    status: BulkStatus::Rejected,
                }));
                continue;
            }
            let (keys, models): (BTreeSet<_>, Vec<_>) = passed.into_iter().unzip();
            ran = true;
            let status = match handle(models).await {
                Ok(()) => BulkStatus::Completed,
                Err(error) if chunk_size.is_none() => return Err(error),
                Err(error) => BulkStatus::from_result(Err(error)),
            };
            running = status != BulkStatus::Unknown;
            results.extend(chunk.iter().map(|&name| BulkResult {
                key: name.clone(),
                status: if keys.contains(name) {
                    status
                } else {
                    BulkStatus::Rejected
                },
            }));
        }
        Ok((results, denied))
    }

    /// Deletes the selected records that still match the table's query in one transaction,
    /// without loading them, and returns the keys it deleted.
    ///
    /// A database refusal of its queries is an [`ActionFailed`] with the `failure` message. An
    /// error from the commit or after it stays as it is, since the rows may already be deleted.
    pub(crate) async fn delete_keys(
        &self,
        names: &[&String],
        failure: &str,
    ) -> laravel::Result<HashSet<String>> {
        let connection = db::connection(self.targets.connection.as_deref().or_abort(404)?)?;
        let keys: Vec<M::Key> = names
            .iter()
            .filter_map(|&name| self.targets.keys.get(name))
            .map(|(key, _)| key.clone())
            .collect();
        connection
            .transaction(async |_| {
                let refusal = |error| ActionFailed::database_refusal(error, Some(failure));
                let query = self
                    .query
                    .query
                    .clone()
                    .unordered()
                    .connection(connection.name());
                let found = query
                    .clone()
                    .filter(M::META.key.expr().is_in(keys))
                    .lock_for_update()
                    .pluck(M::META.key)
                    .await
                    .map_err(refusal)?;
                if !found.is_empty()
                    && query
                        .filter(M::META.key.expr().is_in(found.iter().cloned()))
                        .delete()
                        .await
                        .map_err(refusal)?
                        != found.len() as u64
                {
                    return Err(ActionFailed.into());
                }
                Ok(found.iter().map(ToString::to_string).collect())
            })
            .await
    }

    async fn load(&self, names: &[&String]) -> laravel::Result<BTreeMap<String, M>> {
        let keys = names
            .iter()
            .filter_map(|&name| self.targets.keys.get(name))
            .map(|(key, _)| key.clone())
            .collect();
        let mut records = BTreeMap::new();
        self.query
            .matching_models(
                self.resource,
                &self.access,
                &keys,
                false,
                self.selectable.map(|check| (self.context, check)),
                |model, identifier| {
                    if model.__connection().name() != self.targets.connection.as_deref() {
                        return Err(laravel::abort(409));
                    }
                    let key = M::META.key.get(&model);
                    let name = key.to_string();
                    if self
                        .targets
                        .keys
                        .get(&name)
                        .is_some_and(|(original, expected)| {
                            original == key && *expected == identifier
                        })
                    {
                        records.insert(name, model);
                    }
                    Ok(())
                },
            )
            .await?;
        Ok(records)
    }

    async fn check(&self, key: &M::Key, model: &M) -> laravel::Result<()> {
        if M::META.key.get(model) != key
            || model.__connection().name() != self.targets.connection.as_deref()
        {
            return Err(laravel::abort(404));
        }
        if let Some(resource) = self.resource
            && !resource.can_view(&self.access, model).await?
        {
            return Err(laravel::abort(403));
        }
        match self.selectable {
            // A record that is no longer selectable left the selection. It isn't a denial.
            Some(check) => {
                if !check(
                    self.context.clone(),
                    self.query.selectable_record(model).await?,
                )
                .await?
                {
                    return Err(laravel::abort(404));
                }
            }
            None => drop(self.query.checked(model)?),
        }
        Ok(())
    }
}

impl<A: Authenticatable> Table<A> {
    pub(crate) async fn resolve_selection<M: Model + Serialize>(
        action: &Context,
    ) -> laravel::Result<(&Resource<M, A>, Caller<'_, A>, RecordSelection<M, A>)> {
        let request = action.table.as_ref().or_abort(404)?;
        let context = &request.context;
        let table = request.owner::<A>()?;
        let resource = table.resource::<M>(context)?.or_abort(404)?;
        let access = table.access.or_abort(404)?(context).await?;
        let (query, snapshot, retained) = Self::snapshot(request, Some(resource), &access).await?;
        let selection = RecordSelection::for_table(
            resource,
            &access,
            Arc::clone(request),
            &query.list,
            snapshot.destinations,
            // Keeping the original keys drops only the displayed filters and searches after they are
            // checked, never a resource, list or tenant restriction.
            retained,
            snapshot.targets,
            table.selection.check.clone(),
        );
        Ok((resource, access, selection))
    }
}

#[derive(Default, Deserialize)]
#[serde(rename_all = "camelCase")]
pub(super) struct Changes {
    selection: Option<String>,
    select: Option<Vec<String>>,
    deselect: Option<Vec<String>>,
    select_all: Option<bool>,
}

impl Changes {
    pub(super) fn reject_selection(&self) -> laravel::Result<()> {
        if self.selection.is_some() || self.validate(false)? {
            return Err(invalid_selection("selection"));
        }
        Ok(())
    }

    fn validate(&self, page_only: bool) -> laravel::Result<bool> {
        match (&self.select, &self.deselect, self.select_all) {
            (None, None, None) => Ok(false),
            (Some(keys), None, None) | (None, Some(keys), None) if !keys.is_empty() => Ok(true),
            (None, None, Some(true)) if !page_only => Ok(true),
            _ => Err(invalid_selection("selection")),
        }
    }
}

#[derive(Clone, PartialEq, Serialize, Deserialize)]
struct Position {
    page: Option<u64>,
    cursor: Option<String>,
    size: u64,
}

struct SelectionScope {
    binding: String,
    maximum: Option<usize>,
    page_only: bool,
    clear: bool,
    position: Position,
    values: SelectionValues,
}

impl SelectionScope {
    fn cache_key(&self, token: &str) -> String {
        format!("filament:table-selection:{}:{token}", self.binding)
    }

    fn capture<K, A>(&self, targets: Targets<K>, all: bool, list: &ResolvedList<A>) -> Snapshot<K> {
        let mut destinations = Destinations::default();
        destinations.include(list, &self.values);
        Snapshot {
            values: self.values.clone(),
            destinations,
            position: self.position.clone(),
            targets,
            order: Vec::new(),
            all,
            excluded: BTreeSet::new(),
            token: None,
        }
    }

    async fn restore<K: DeserializeOwned, A>(
        &self,
        token: Option<&str>,
        list: &ResolvedList<A>,
    ) -> laravel::Result<Option<Snapshot<K>>> {
        let Some(token) = token.filter(|value| {
            value.len() == 40 && value.bytes().all(|byte| byte.is_ascii_alphanumeric())
        }) else {
            return Ok(None);
        };
        let mut snapshot = match cache::get::<Snapshot<K>>(&self.cache_key(token)).await {
            Ok(Some(snapshot)) => snapshot,
            Ok(None) => return Ok(None),
            // An entry this version can't read is an expired selection. A store that can't be
            // read still fails the request.
            Err(error) if error.is::<serde_json::Error>() => {
                tracing::warn!(%error, "Could not read a table selection.");
                return Ok(None);
            }
            Err(error) => return Err(error),
        };
        if self.page_only && (snapshot.all || self.position != snapshot.position) {
            return Ok(None);
        }
        // Keeping keys across user edits never restores access to a revoked search or filter.
        if !list.keeps_destinations(&snapshot.destinations) {
            return Ok(None);
        }
        if snapshot.values == self.values {
            snapshot.token = Some(token.to_owned());
        } else {
            if self.clear {
                return Ok(None);
            }
            // The original keys no longer represent all matches of the displayed inputs.
            snapshot.values.clone_from(&self.values);
            snapshot.destinations.include(list, &self.values);
            snapshot.all = false;
            snapshot.excluded.clear();
        }
        Ok(Some(snapshot))
    }

    fn check_limit<K>(&self, snapshot: &Snapshot<K>) -> laravel::Result<()> {
        if let Some(limit) = self.maximum
            && snapshot.targets.keys.len() > limit
        {
            return Err(selection_limit(limit));
        }
        Ok(())
    }

    async fn store<K: Serialize>(&self, snapshot: &Snapshot<K>) -> laravel::Result<Value> {
        let token = if let Some(token) = &snapshot.token {
            token.clone()
        } else {
            let token = str::random(40);
            if !cache::add(&self.cache_key(&token), snapshot, 1.hours()).await? {
                return Err(laravel::abort(503));
            }
            token
        };
        Ok(
            json!({"token":token,"count":snapshot.targets.keys.len(),"all":snapshot.all,"excluded":snapshot.excluded.len()}),
        )
    }
}

#[derive(Serialize, Deserialize)]
struct Snapshot<K> {
    values: SelectionValues,
    // The targets each filter and search compared when keys were captured or added.
    destinations: Destinations,
    position: Position,
    targets: Targets<K>,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    order: Vec<String>,
    all: bool,
    excluded: BTreeSet<String>,
    #[serde(skip)]
    token: Option<String>,
}

impl<K> Snapshot<K> {
    fn change(&mut self, changes: &Changes, mut available: Targets<K>) -> laravel::Result<()> {
        self.token = None;
        if let Some(keys) = &changes.select {
            if available.connection != self.targets.connection {
                return Err(invalid_selection("selection"));
            }
            for key in keys.iter().collect::<BTreeSet<_>>() {
                let target = available
                    .keys
                    .remove(key)
                    .ok_or_else(|| invalid_selection("selection"))?;
                self.targets.keys.entry(key.clone()).or_insert(target);
                self.excluded.remove(key);
            }
        } else if let Some(keys) = &changes.deselect {
            for key in keys {
                if self.targets.keys.remove(key).is_some() && self.all {
                    self.excluded.insert(key.clone());
                }
            }
        }
        Ok(())
    }
}

pub(super) struct Controls {
    rows: Vec<(bool, bool)>,
    summary: Option<Value>,
    maximum: Option<usize>,
    page_only: bool,
    pub(super) options: Option<Vec<Value>>,
}

impl Controls {
    pub(super) fn apply(self, result: &mut Value) {
        if let Some(options) = self.options {
            result["selectedOptions"] = Value::Array(options);
        }
        if let Some(maximum) = self.maximum {
            result["maxSelectableRecords"] = maximum.into();
        }
        if self.page_only {
            result["selectsCurrentPageOnly"] = true.into();
        }
        if let Some(summary) = self.summary {
            result["recordSelection"] = summary;
        }
        for (record, (selectable, selected)) in result["records"]
            .as_array_mut()
            .expect("table records")
            .iter_mut()
            .zip(self.rows)
        {
            record["selectable"] = selectable.into();
            if selected {
                record["selected"] = true.into();
            }
        }
    }
}
