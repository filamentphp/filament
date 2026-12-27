#[cfg(feature = "database")]
mod selection;

use std::any::Any;
use std::collections::{BTreeMap, BTreeSet};
use std::fmt;
use std::marker::PhantomData;
use std::ops::Deref;
use std::sync::Arc;

#[cfg(feature = "database")]
use laravel::OrAbort;
#[cfg(feature = "database")]
use laravel::db::Builder;
#[cfg(feature = "database")]
use laravel::model::Model;
#[cfg(feature = "database")]
use laravel::pagination::CursorPaginator;
use laravel::pagination::{Paginator, SimplePaginator};
use laravel::validation::InvalidInput;
#[cfg(feature = "database")]
use serde::Serialize;
use serde::{Deserialize, Deserializer};
use serde_json::{Map, Value, json};
#[cfg(feature = "database")]
use url::form_urlencoded;

use super::column::Cell;
use super::{Column, Direction, IntoColumns, PaginationMode};
use crate::forms::{BoxFuture, CallbackFuture, Form};
#[cfg(feature = "database")]
use crate::inspection;
use crate::props::{Prop, default_label};
use crate::resources::filters::{BaseFilter, Filters, SelectFilter};
#[cfg(feature = "database")]
use crate::resources::pages::{ListTab, ListTabs};
#[cfg(feature = "database")]
use crate::resources::{
    Attribute, Attributes, DisplayPlan, DisplaySource, ListQuery, ListSource, Paginate, RecordPage,
    Resource,
};
use crate::resources::{
    AttributeName, CursorScope, IntoDefaultSort, IntoItems, InvalidSelection, ListLayers,
    Pagination, Record, RecordList, ResolvedList, Rule, invalid_selection,
};
use crate::schemas::{Component, CustomComponent, EmptyState};
use crate::{Color, Context};
#[cfg(feature = "database")]
pub(crate) use selection::TableRequest;
#[cfg(feature = "database")]
use selection::{Changes, SelectionSettings};

/// The effective filters, ordering and page to load from a standalone source.
#[derive(Clone, Debug)]
pub struct ListOptions {
    /// Only validated, nonempty filters.
    pub filters: Map<String, Value>,
    /// The requested field or named order, or the table's default.
    pub sort: Option<String>,
    /// The direction for the sort and primary-key tie-breaker.
    pub direction: Direction,
    /// The pagination mode resolved for this read.
    pub pagination_mode: PaginationMode,
    /// The requested page, starting at one.
    pub page: u64,
    /// The provider's original cursor, absent on the first page.
    pub cursor: Option<String>,
    /// The number of records per page, or ten for an unpaginated table.
    pub per_page: u64,
}

impl ListOptions {
    pub(crate) async fn resolve_cursor(
        &mut self,
        context: &Context,
        source: Value,
    ) -> laravel::Result<CursorScope> {
        let (scope, cursor) = CursorScope::resolve(
            context,
            self.pagination_mode,
            self.page,
            self.cursor.as_deref(),
            || {
                json!([
                    source,
                    self.filters,
                    self.sort,
                    matches!(self.direction, Direction::Desc),
                    self.per_page
                ])
            },
        )
        .await?;
        self.cursor = cursor;
        Ok(scope)
    }
}

/// All records or one page returned by [`Table::records`].
#[derive(Debug)]
pub struct Records {
    pub(crate) rows: Vec<Record<String>>,
    pub(crate) pagination: Option<Pagination>,
}

impl Records {
    /// One page with a lookahead instead of a total.
    #[must_use]
    pub fn simple(rows: Vec<Record<String>>, has_more: bool) -> Self {
        Self {
            rows,
            pagination: Some(Pagination::Simple(has_more)),
        }
    }

    /// One page with the provider's positions for the adjacent pages.
    #[must_use]
    pub fn cursor(
        rows: Vec<Record<String>>,
        previous: Option<String>,
        next: Option<String>,
    ) -> Self {
        Self {
            rows,
            pagination: Some(Pagination::Cursor { previous, next }),
        }
    }
}

impl From<Vec<Record<String>>> for Records {
    fn from(rows: Vec<Record<String>>) -> Self {
        Self {
            rows,
            pagination: None,
        }
    }
}

impl From<Paginator<Record<String>>> for Records {
    fn from(page: Paginator<Record<String>>) -> Self {
        Self {
            pagination: Some(Pagination::Counted(page.total())),
            rows: page.into_items(),
        }
    }
}

impl From<SimplePaginator<Record<String>>> for Records {
    fn from(page: SimplePaginator<Record<String>>) -> Self {
        let more = page.has_more_pages();
        Self::simple(page.into_items(), more)
    }
}

#[cfg(feature = "database")]
impl From<CursorPaginator<Record<String>>> for Records {
    fn from(page: CursorPaginator<Record<String>>) -> Self {
        let previous = page.previous_cursor();
        let next = page.next_cursor();
        Self::cursor(page.into_items(), previous, next)
    }
}

type Load = Box<dyn Fn(Context, ListOptions) -> CallbackFuture<Records> + Send + Sync>;
#[cfg(feature = "database")]
type LoadQuery<A> = Box<
    dyn for<'a> Fn(&'a Table<A>, &'a Context, &'a A, Arguments) -> BoxFuture<'a, Value>
        + Send
        + Sync,
>;
pub(crate) type ResolveAccess<A> = for<'a> fn(&'a Context) -> BoxFuture<'a, Caller<'a, A>>;

/// The caller a table reads for: the page's [`Context`] or a resource's access type.
pub(crate) enum Caller<'a, A> {
    Borrowed(&'a A),
    #[cfg_attr(
        not(feature = "database"),
        expect(dead_code, reason = "only resource tables resolve their own caller")
    )]
    Owned(A),
}

impl<A> Deref for Caller<'_, A> {
    type Target = A;

    fn deref(&self) -> &A {
        match self {
            Self::Borrowed(access) => access,
            Self::Owned(access) => access,
        }
    }
}

#[cfg(feature = "database")]
impl<M: Model> From<Builder<M>> for Prop<Builder<M>> {
    fn from(query: Builder<M>) -> Self {
        Self::fixed(query)
    }
}

pub enum RecordUrl {
    Disabled,
    Fixed(String),
    Using(Box<dyn Fn(Context, Record<String>) -> CallbackFuture<String> + Send + Sync>),
}

impl fmt::Debug for RecordUrl {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Disabled => formatter.write_str("Disabled"),
            Self::Fixed(url) => formatter.debug_tuple("Fixed").field(url).finish(),
            Self::Using(_) => formatter.write_str("Using(..)"),
        }
    }
}

impl From<&str> for RecordUrl {
    fn from(url: &str) -> Self {
        Self::Fixed(url.to_owned())
    }
}

impl From<String> for RecordUrl {
    fn from(url: String) -> Self {
        Self::Fixed(url)
    }
}

impl<F, Fut> From<F> for RecordUrl
where
    F: Fn(Context, Record<String>) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<String>> + Send + 'static,
{
    fn from(url: F) -> Self {
        Self::Using(Box::new(move |context, record| {
            Box::pin(url(context, record))
        }))
    }
}

#[derive(Default)]
struct EmptyStateSettings {
    heading: Option<Prop<String>>,
    content: Option<Content>,
}

enum Content {
    Fixed(Component),
    Using(Box<dyn Fn(Context, EmptyState) -> CallbackFuture<Component> + Send + Sync>),
}

/// A component or a callback that customizes the table's default [`EmptyState`]. `Kind` is inferred.
pub struct EmptyStateContent<Kind>(Content, PhantomData<fn() -> Kind>);

impl<Kind> fmt::Debug for EmptyStateContent<Kind> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("EmptyStateContent")
            .finish_non_exhaustive()
    }
}

impl<C: Into<Component>> From<C> for EmptyStateContent<()> {
    fn from(component: C) -> Self {
        Self(Content::Fixed(component.into()), PhantomData)
    }
}

impl<F, Fut, C> From<F> for EmptyStateContent<(Fut, C)>
where
    F: Fn(Context, EmptyState) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<C>> + Send + 'static,
    C: Into<Component>,
{
    fn from(configure: F) -> Self {
        Self(
            Content::Using(Box::new(move |context, default| {
                let future = configure(context, default);
                Box::pin(async move { future.await.map(Into::into) })
            })),
            PhantomData,
        )
    }
}

/// A schema component or a resource's table definition for callers of type `A`.
pub struct Table<A = Context> {
    pub(crate) component: CustomComponent,
    is_embeddable: Prop<bool>,
    pub(crate) columns: Vec<Column<A>>,
    pub(crate) defaults: RecordList<A>,
    #[cfg(feature = "database")]
    pub(crate) attributes: Attributes<A>,
    // A resource's lists and its table's list defaults, beneath this table's own settings.
    pub(crate) resource_defaults: Option<Arc<RecordList<A>>>,
    pub(crate) named: Option<Arc<RecordList<A>>>,
    pub(crate) default_list: Option<Arc<RecordList<A>>>,
    #[cfg(feature = "database")]
    tabs: Option<ListTabs>,
    // Names a resource's records in the default empty state heading.
    pub(crate) plural_model_label: Option<String>,
    #[cfg(feature = "database")]
    query: Option<LoadQuery<A>>,
    pub(crate) access: Option<ResolveAccess<A>>,
    records: Option<Load>,
    url: Option<RecordUrl>,
    empty_state: EmptyStateSettings,
    #[cfg(feature = "database")]
    selection: SelectionSettings,
}

impl Table {
    /// Creates a page table without a record source.
    #[must_use]
    pub fn new() -> Self {
        Self::blank()
    }
}

impl<A> Table<A> {
    pub(crate) fn blank() -> Self {
        Self {
            component: CustomComponent::new("table", ()),
            is_embeddable: true.into(),
            columns: Vec::new(),
            defaults: RecordList::new(),
            #[cfg(feature = "database")]
            attributes: Vec::<Attribute<A>>::new().into(),
            resource_defaults: None,
            named: None,
            default_list: None,
            #[cfg(feature = "database")]
            tabs: None,
            plural_model_label: None,
            #[cfg(feature = "database")]
            query: None,
            access: None,
            records: None,
            url: None,
            empty_state: EmptyStateSettings::default(),
            #[cfg(feature = "database")]
            selection: SelectionSettings::default(),
        }
    }

    /// Controls whether the resource's default table may be read outside a page.
    #[must_use]
    pub fn embeddable(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.is_embeddable = condition.into();
        self
    }

    /// The `when` fact of the embedded table, or `None` when it has no columns or embedding is
    /// off.
    #[cfg(feature = "database")]
    pub(crate) fn inspect_embeddable(&self) -> Option<Value> {
        if self.columns.is_empty() {
            return None;
        }
        match self.is_embeddable.value() {
            Some(true) => Some(inspection::none()),
            Some(false) => None,
            None if self.is_embeddable.is_expression() => {
                Some(inspection::dynamic("embeddable() expression", None))
            }
            None => Some(inspection::dynamic("embeddable() callback", None)),
        }
    }

    #[cfg(feature = "database")]
    pub(crate) async fn is_embeddable(&self, context: &Context) -> laravel::Result<bool> {
        Ok(!self.columns.is_empty() && self.is_embeddable.resolve(context).await?)
    }

    /// Replaces the columns in display order.
    ///
    /// # Panics
    /// Panics for an empty list or repeated column names.
    #[must_use]
    pub fn columns<Kind>(mut self, columns: impl IntoColumns<A, Kind>) -> Self {
        self.columns = columns.into_columns();
        let mut names = BTreeSet::new();
        assert!(
            !self.columns.is_empty()
                && self
                    .columns
                    .iter()
                    .all(|column| names.insert(column.cell.name.name)),
            "a table needs unique columns"
        );
        #[cfg(feature = "database")]
        {
            let bindings = self.columns.iter().filter(|column| column.cell.bound());
            self.defaults = self.defaults.only(
                bindings
                    .clone()
                    .map(|column| column.cell.name)
                    .collect::<Vec<_>>(),
            );
            self.attributes = bindings
                .map(|column| {
                    let mut attribute = Attribute::new(column.cell.name);
                    attribute.sortable.clone_from(&column.sortable);
                    attribute.case.clone_from(&column.cell.attribute_case);
                    attribute
                })
                .collect::<Vec<_>>()
                .into();
        }
        self
    }

    #[cfg(feature = "database")]
    pub(crate) fn has_aggregate(&self, name: &str) -> bool {
        self.columns
            .iter()
            .any(|column| column.cell.name.name == name && column.cell.aggregate.is_some())
    }

    /// Sets the list filters and their controls.
    #[must_use]
    pub fn filters(mut self, filters: impl Into<Filters<A>>) -> Self {
        self.defaults = self.defaults.filters(filters);
        self
    }

    /// Adds a named order implemented by the records provider.
    #[must_use]
    pub fn sort(mut self, name: &'static str) -> Self {
        self.defaults = self.defaults.sort(name);
        self
    }

    /// Adds a named order to the filtered model query.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn sort_query<M: Model>(
        mut self,
        name: &'static str,
        order: impl Fn(&A, Builder<M>, Direction) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.defaults = self.defaults.sort_query(name, order);
        self
    }

    /// Sets the initial order, ascending by default.
    #[must_use]
    pub fn default_sort<Kind>(mut self, name: impl IntoDefaultSort<A, Kind>) -> Self {
        self.defaults = self.defaults.default_sort(name);
        self
    }

    /// Changes the default order's direction.
    #[must_use]
    pub fn default_sort_direction(mut self, direction: impl Into<Rule<A, Direction>>) -> Self {
        self.defaults = self.defaults.default_sort_direction(direction);
        self
    }

    /// Restores ascending primary-key ordering when the caller doesn't request a sort.
    #[must_use]
    pub fn without_default_sort(mut self) -> Self {
        self.defaults = self.defaults.without_default_sort();
        self
    }

    /// Chooses counted, simple or cursor pagination for this caller.
    #[must_use]
    pub fn pagination_mode(mut self, mode: impl Into<Rule<A, PaginationMode>>) -> Self {
        self.defaults = self.defaults.pagination_mode(mode);
        self
    }

    /// Restores the inherited mode or counted pagination.
    #[must_use]
    pub fn without_pagination_mode(mut self) -> Self {
        self.defaults = self.defaults.without_pagination_mode();
        self
    }

    /// Enables pagination with the given choices.
    #[must_use]
    pub fn paginated<I: IntoIterator<Item = u64>, Kind>(
        self,
        sizes: impl IntoItems<A, I, Kind>,
    ) -> Self {
        self.pagination_page_options(sizes)
    }

    /// Replaces the permitted page sizes.
    #[must_use]
    pub fn pagination_page_options<I: IntoIterator<Item = u64>, Kind>(
        mut self,
        sizes: impl IntoItems<A, I, Kind>,
    ) -> Self {
        self.defaults = self.defaults.pagination_page_options(sizes);
        self
    }

    /// Chooses the default size from the permitted page sizes.
    #[must_use]
    pub fn default_pagination_page_option(mut self, size: impl Into<Rule<A, u64>>) -> Self {
        self.defaults = self.defaults.default_pagination_page_option(size);
        self
    }

    /// Uses a fixed URL or resolves one after the clicked record has been reloaded and authorized.
    #[must_use]
    pub fn record_url(mut self, url: impl Into<RecordUrl>) -> Self {
        self.url = Some(url.into());
        self
    }

    /// Disables navigation to records.
    #[must_use]
    pub fn without_record_url(mut self) -> Self {
        self.url = Some(RecordUrl::Disabled);
        self
    }

    /// Replaces the empty state with a component, or customizes it with an async callback
    /// receiving the [`Context`] and default [`EmptyState`] and returning a component.
    #[must_use]
    pub fn empty_state<Kind>(mut self, content: impl Into<EmptyStateContent<Kind>>) -> Self {
        self.empty_state.content = Some(content.into().0);
        self
    }

    /// Restores the default empty state without changing its heading.
    #[must_use]
    pub fn without_empty_state(mut self) -> Self {
        self.empty_state.content = None;
        self
    }

    /// Replaces the default empty state's heading: "No records", or "No" and the
    /// plural model label on a resource's table.
    #[must_use]
    pub fn empty_state_heading(mut self, heading: impl Into<Prop<String>>) -> Self {
        self.empty_state.heading = Some(heading.into());
        self
    }

    #[cfg(feature = "database")]
    pub(crate) fn validate_definition(&self) {
        assert!(
            self.named.is_none()
                && self.default_list.is_none()
                && self.query.is_none()
                && self.records.is_none(),
            "a resource supplies its table's records and list"
        );
    }

    pub(crate) fn layers<'a>(&'a self, named: Option<&'a RecordList<A>>) -> ListLayers<'a, A> {
        let default = self.default_list.as_deref();
        ListLayers {
            narrowed: None,
            page: Some(&self.defaults),
            named,
            default,
            table: default.and(self.resource_defaults.as_deref()),
        }
    }
}

crate::component_builders!(@leaf [A] Table<A>);
crate::component_builders!(@lazy [A] Table<A>);
crate::component_builders!(@updates [A] Table<A>);

impl<A> Table<A> {
    /// Sets the eligible models for a standalone table. The table applies filters,
    /// ordering and pagination to a fresh query on each read. On a resource's table, this
    /// replaces the resource's records.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn query<M: Model + Serialize>(mut self, query: impl Into<Prop<Builder<M>>>) -> Self
    where
        A: Sync + 'static,
    {
        let query = Arc::new(query.into());
        self.component.resource_reads = Arc::default();
        self.query = Some(Box::new(move |table, context, access, arguments| {
            let query = Arc::clone(&query);
            Box::pin(async move {
                let source = query.resolve(context).await?;
                let mode = table.layers(table.named.as_deref()).pagination_mode(access);
                table
                    .load(context, source, arguments, access, None, mode)
                    .await
            })
        }));
        self
    }

    /// Reads the list's records through the resource registered with this slug on the
    /// request's panel.
    #[cfg(feature = "database")]
    pub(crate) fn read_resource<M: Model + Serialize>(
        mut self,
        slug: String,
        list: Option<String>,
    ) -> Self
    where
        A: Send + Sync + 'static,
    {
        self.component.resource_reads = Arc::new([(slug.clone(), list.clone())]);
        self.query = Some(Box::new(move |table, context, access, arguments| {
            let (slug, list) = (slug.clone(), list.clone());
            Box::pin(async move {
                let resource = context.panel.resource::<M, A>(&slug)?;
                resource.authorize_view_any(access).await?;
                let (query, source, mode) = table
                    .resource_source(resource, context, access, &arguments, list.as_deref())
                    .await?;
                let active = source.tab.map(|(key, _)| key);
                let opening = arguments.key.is_some();
                let mut result = table
                    .load(context, query, arguments, access, Some(source), mode)
                    .await?;
                if !opening && let (Some(tabs), Some(active)) = (&table.tabs, active) {
                    let mut items = Vec::with_capacity(tabs.items.len());
                    for (key, tab) in tabs.items.iter() {
                        items.push(tab.props(context, key).await?);
                    }
                    result["tabs"] = Value::Array(items);
                    result["activeTab"] = Value::String(active.to_owned());
                }
                Ok(result)
            })
        }));
        self
    }

    /// The records of the list and tab the arguments resolve to. Reads, selections and each
    /// bulk action write share it, so none of them can leave the named list or the tab.
    #[cfg(feature = "database")]
    async fn resource_source<'a, M: Model>(
        &'a self,
        resource: &'a Resource<M, A>,
        context: &Context,
        access: &A,
        arguments: &Arguments,
        list: Option<&str>,
    ) -> laravel::Result<(Builder<M>, DisplaySource<'a, M, A>, PaginationMode)> {
        let active = self
            .tabs
            .as_ref()
            .map(|tabs| arguments.active_tab(context, tabs))
            .transpose()?;
        let name = match active {
            Some((_, tab)) => tab.list.as_deref(),
            None => list,
        };
        let lists = resource.list_layers(name)?;
        let named = if active.is_some() {
            lists.0
        } else {
            self.named.as_deref()
        };
        let mode = self.layers(named).pagination_mode(access);
        let (query, source) = resource
            .list_query(access, lists, mode, context, active)
            .await?;
        Ok((query, source, mode))
    }

    #[cfg(feature = "database")]
    pub(crate) fn list_tabs<M: Model>(
        mut self,
        slug: String,
        tabs: ListTabs,
        access: ResolveAccess<A>,
    ) -> Self
    where
        A: Send + Sync + 'static,
    {
        let items = Arc::clone(&tabs.items);
        self.component.resource_reads = items
            .iter()
            .map(|(_, tab)| (slug.clone(), tab.list.clone()))
            .collect();
        self.tabs = Some(tabs);
        self.component =
            self.component
                .method("getTabBadges", move |context: Context, _: Value| {
                    let slug = slug.clone();
                    let items = Arc::clone(&items);
                    async move {
                        let caller = access(&context).await?;
                        let resource = context.resource::<M, A>(&slug)?;
                        resource.authorize_view_any(&caller).await?;
                        let mut badges = Map::new();
                        for item @ (key, tab) in items.iter() {
                            if !tab.has_badge(&context).await? {
                                continue;
                            }
                            let (query, _) = resource
                                .list_query(
                                    &caller,
                                    resource.list_layers(tab.list.as_deref())?,
                                    PaginationMode::Default,
                                    &context,
                                    Some(item),
                                )
                                .await?;
                            let count = query
                                .unordered()
                                .select_column(M::META.key.expr())
                                .distinct()
                                .count()
                                .await?;
                            badges.insert(key.clone(), Value::String(count.to_string()));
                        }
                        Ok(badges)
                    }
                });
        self
    }

    /// Removes the query without changing the columns or list settings.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_query(mut self) -> Self {
        self.query = None;
        self.component.resource_reads = Arc::default();
        self
    }

    /// Loads records from a callback instead of a query. Return all rows as a `Vec`,
    /// or a page matching the configured pagination mode.
    #[must_use]
    pub fn records<Fut, R: Into<Records>>(
        mut self,
        load: impl Fn(Context, ListOptions) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        self.records = Some(Box::new(move |context, options| {
            let future = load(context, options);
            Box::pin(async move { Ok(future.await?.into()) })
        }));
        self
    }

    /// Removes the custom record provider without changing the columns or list settings.
    #[must_use]
    pub fn without_records(mut self) -> Self {
        self.records = None;
        self
    }

    async fn resolve_empty_state(&self, context: &Context) -> laravel::Result<Component> {
        let empty_state = self.empty_state.content.as_ref();
        if let Some(Content::Fixed(component)) = empty_state {
            return Ok(component.clone());
        }

        let default = default_empty_state(match &self.empty_state.heading {
            None => EmptyState::new(self.default_empty_state_heading()),
            Some(heading) => {
                let heading = heading.clone();
                let scope = context.scope();
                EmptyState::new(move |context: Context| {
                    let heading = heading.clone();
                    let context = scope(&context);
                    async move { heading.resolve(&context).await }
                })
            }
        });

        if let Some(Content::Using(configure)) = empty_state {
            return configure(context.clone(), default).await;
        }
        Ok(default.into())
    }

    fn default_empty_state_heading(&self) -> String {
        format!(
            "No {}",
            self.plural_model_label.as_deref().unwrap_or("records")
        )
    }

    /// The empty state when it needs no callback, so the slot's schema is fixed.
    fn fixed_empty_state(&self) -> Option<Component> {
        match (&self.empty_state.content, &self.empty_state.heading) {
            (Some(Content::Fixed(component)), _) => Some(component.clone()),
            (None, None) => Some(
                default_empty_state(EmptyState::new(self.default_empty_state_heading())).into(),
            ),
            (None, Some(heading)) => Some(
                default_empty_state(if let Some(heading) = heading.value() {
                    EmptyState::new(heading.clone())
                } else {
                    let heading = heading.clone();
                    // The slot nests its content under its name, and the heading reads the
                    // table's container, as the table's own callbacks do.
                    EmptyState::new(move |context: Context| {
                        let heading = heading.clone();
                        let context = context.in_parent_container();
                        async move { heading.resolve(&context).await }
                    })
                })
                .into(),
            ),
            (Some(Content::Using(_)), _) => None,
        }
    }

    async fn standalone_list(
        &self,
        access: &A,
        arguments: &Arguments,
    ) -> laravel::Result<ResolvedList<A>> {
        let layers = self.layers(self.named.as_deref());
        let mut list = layers.resolve(
            access,
            arguments.page,
            arguments.per_page,
            &[],
            arguments.sort.is_none(),
        )?;
        let custom = list.column_sorts(&self.columns, access);
        list.sortable
            .extend(list.custom_sorts.iter().map(|(name, _)| *name));
        let mut fields = BTreeSet::new();
        for column in &self.columns {
            let name = column.cell.name.name;
            if column.cell.bound() {
                fields.insert(name);
                if !custom.contains(name)
                    && column
                        .sortable
                        .as_ref()
                        .is_some_and(|rule| (rule.0)(access))
                {
                    list.sortable.insert(name);
                }
            }
        }
        if let Some(allowed) = layers.sorts() {
            list.sortable
                .retain(|name| allowed.iter().any(|field| field.name == *name));
        }
        if let Some(sort) = list.sort
            && !fields.contains(sort.name)
        {
            if !custom.contains(sort.name) {
                return Err(laravel::Error::msg("unavailable default table sort"));
            }
            if list.custom_sort(sort.name).is_none() {
                list.sort = None;
                list.direction = Direction::Asc;
            }
        }

        list.filters.retain(|filter| {
            filter
                .comparison()
                .is_none_or(|filter| fields.contains(filter.attribute_name()))
        });
        // Rules and orders can target a column by name alone. Check its case too.
        let has_builder = list
            .filters
            .iter()
            .any(|filter| matches!(filter, BaseFilter::QueryBuilder(_)));
        for column in &self.columns {
            let name = column.cell.name.name;
            let default = list.sort.is_some_and(|sort| sort.name == name);
            if (has_builder || default || list.sortable.contains(name))
                && let Some(case) = column.attribute_case()
                && !case
                    .view_authorization_response(None::<&()>)
                    .await?
                    .allowed()
            {
                fields.remove(name);
                list.sortable.remove(name);
                if default {
                    list.sort = None;
                    list.direction = Direction::Asc;
                }
            }
        }
        if arguments
            .sort
            .as_ref()
            .is_some_and(|name| !list.sortable.contains(name.as_str()))
        {
            return Err(invalid_selection("sort"));
        }
        list.retain_viewable_filters(access, |target| Ok(fields.contains(target.name)))
            .await?;
        Ok(list)
    }

    async fn read(&self, context: &Context, mut arguments: Arguments) -> laravel::Result<Value>
    where
        A: Send + Sync + 'static,
    {
        let caller =
            match self.access {
                Some(resolve) => resolve(context).await?,
                None => Caller::Borrowed((context as &dyn Any).downcast_ref::<A>().ok_or_else(
                    || laravel::Error::msg("a table for another caller type comes from a resource"),
                )?),
            };
        let access: &A = &caller;
        #[cfg(feature = "database")]
        if let Some(query) = &self.query {
            return query(self, context, access, arguments).await;
        }
        let load = self
            .records
            .as_ref()
            .ok_or_else(|| laravel::Error::msg("a standalone table needs records"))?;
        let display = Display::new(self);
        let mut list = self.standalone_list(access, &arguments).await?;
        let mode = if list.sizes.is_empty() {
            PaginationMode::Default
        } else {
            self.layers(self.named.as_deref()).pagination_mode(access)
        };
        if mode == PaginationMode::Cursor {
            list.restrict_cursor_sorts(arguments.sort.as_deref(), |_| false)?;
        }
        let defaults = arguments.filters.is_none();
        list.resolve_filters(
            access,
            arguments.filters.take().unwrap_or_default(),
            context,
            true,
            defaults,
        )
        .await?;
        let filters = list.values.clone();
        let sort = arguments
            .sort
            .clone()
            .or_else(|| list.sort.map(|sort| sort.name.to_owned()));
        let direction = if arguments.sort.is_some() {
            arguments.direction()?
        } else {
            list.direction
        };
        let mut options = ListOptions {
            filters,
            pagination_mode: mode,
            page: arguments.page,
            cursor: arguments.cursor.clone(),
            per_page: list.size,
            sort,
            direction,
        };
        let source = json!([
            "table",
            context.request().uri().path(),
            context.surface_path.as_ref(),
            context.component_key.as_deref()
        ]);
        let scope = options.resolve_cursor(context, source).await?;
        let fetch = async |options| {
            let mut records = load(context.clone(), options).await?;
            if list.sizes.is_empty() != records.pagination.is_none() {
                return Err(laravel::Error::msg(
                    "return a paginator for a paginated table or a vector of records otherwise",
                ));
            }
            if let Some(pagination) = &mut records.pagination {
                pagination.custom(mode, &scope)?;
            }
            Ok(records)
        };
        let mut records = fetch(options.clone()).await?;
        if let Some(page) = arguments.last_page(
            records.rows.is_empty(),
            records.pagination.as_ref().and_then(Pagination::total),
            list.size,
        ) {
            arguments.page = page;
            arguments.cursor = None;
            options.page = page;
            options.cursor = None;
            records = fetch(options).await?;
        }
        let index = arguments.selected(&records.rows)?;
        if let Some(index) = index {
            return display.open(context, records.rows.swap_remove(index)).await;
        }
        display
            .render(context, access, arguments, list, records)
            .await
    }

    #[cfg(feature = "database")]
    async fn selected_records<'a, M: Model + Serialize>(
        &'a self,
        context: &Context,
        source: Builder<M>,
        arguments: &mut Arguments,
        access: &A,
        resource: Option<DisplaySource<'_, M, A>>,
        mode: PaginationMode,
    ) -> laravel::Result<(Display<'a>, RecordPage<M::Key>, ListQuery<M, A>)>
    where
        A: Sync + 'static,
    {
        let mut display = Display::new(self);
        let tab = resource.as_ref().and_then(|source| source.tab);
        let named = if tab.is_some() {
            resource.as_ref().and_then(|source| source.named)
        } else {
            self.named.as_deref()
        };
        let plan = DisplayPlan::new(
            context,
            resource,
            access,
            self.layers(named),
            &display.cells,
            arguments.key.is_some(),
        )
        .await?;
        let defaults = arguments.filters.is_none();
        let paginate = |page, cursor: Option<&str>| -> laravel::Result<_> {
            let mut query = Paginate::new(
                ListSource::Query {
                    table: self,
                    query: Box::new(source.clone()),
                    named,
                    tab,
                },
                access,
            )
            .with_context(context, defaults)
            .with_mode(mode)
            .page(page)
            .direction(arguments.direction()?);
            if let Some(cursor) = cursor {
                query = query.cursor(cursor);
            }
            if let Some(size) = arguments.per_page {
                query = query.per_page(size);
            }
            if let Some(sort) = &arguments.sort {
                query = query.sort(sort);
            }
            for (name, value) in arguments.filters.iter().flatten() {
                query = query.filter(name, value.clone());
            }
            Ok(query)
        };

        let (mut page, mut query) = paginate(arguments.page, arguments.cursor.as_deref())?
            .read_query(Some(&plan))
            .await?;
        if let Some(last) =
            arguments.last_page(page.items().is_empty(), page.total(), query.list.size)
        {
            (page, query) = paginate(last, None)?.read_query(Some(&plan)).await?;
            arguments.page = last;
            arguments.cursor = None;
        }
        display.inputs = plan.inputs;
        Ok((display, page, query))
    }

    #[cfg(feature = "database")]
    async fn load<M: Model + Serialize>(
        &self,
        context: &Context,
        source: Builder<M>,
        mut arguments: Arguments,
        access: &A,
        resource: Option<DisplaySource<'_, M, A>>,
        mode: PaginationMode,
    ) -> laravel::Result<Value>
    where
        A: Sync + 'static,
    {
        let tab = resource.as_ref().and_then(|source| source.tab);
        let (display, page, query) = self
            .selected_records(context, source, &mut arguments, access, resource, mode)
            .await?;
        let index = arguments.selected(page.items())?;
        let controls = if index.is_none() && !self.selection.actions.is_empty() {
            Some(
                self.selection_controls(context, access, &arguments, tab, &page, &query)
                    .await?,
            )
        } else {
            None
        };
        let mut rows: Vec<_> = page
            .records
            .into_iter()
            .map(|record| Record {
                key: record.key.to_string(),
                read_identifier: record.read_identifier,
                attributes: record.attributes,
            })
            .collect();
        if let Some(index) = index {
            return display.open(context, rows.swap_remove(index)).await;
        }
        let records = Records {
            rows,
            pagination: Some(page.pagination),
        };
        let mut result = display
            .render(context, access, arguments, query.list, records)
            .await?;
        if let Some(controls) = controls {
            controls.apply(&mut result);
        }
        Ok(result)
    }
}

impl<A> Default for Table<A> {
    fn default() -> Self {
        Self::blank()
    }
}

impl<A> fmt::Debug for Table<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Table")
            .field("key", &self.component.key)
            .field("columns", &self.columns)
            .finish_non_exhaustive()
    }
}

impl<A: Send + Sync + 'static> From<Table<A>> for Component {
    fn from(table: Table<A>) -> Self {
        #[cfg(feature = "database")]
        let has_query = table.query.is_some();
        #[cfg(not(feature = "database"))]
        let has_query = false;
        assert!(
            (has_query != table.records.is_some()) && !table.columns.is_empty(),
            "a table needs columns and either a query or custom records"
        );
        let mut component = table.component.clone();
        component.key.get_or_insert_with(|| "table".to_owned());
        component.field_restriction = Some("a table empty state");
        component.method_schema = Some(|method, result| {
            (method == "getRecords" && result["records"].as_array().is_some_and(Vec::is_empty))
                .then_some("emptyState")
        });
        let table = Arc::new(table);
        component = if let Some(content) = table.fixed_empty_state() {
            component.slot("emptyState", [content])
        } else {
            let table = Arc::clone(&table);
            component.slot("emptyState", move |context: Context| {
                let table = Arc::clone(&table);
                async move { Ok([table.resolve_empty_state(&context).await?]) }
            })
        };
        #[cfg(feature = "database")]
        if !table.selection.actions.is_empty() {
            assert!(
                !component.resource_reads.is_empty(),
                "bulk actions require a resource table"
            );
            component.table = Some(table.clone());
            component = component.slot("toolbarActions", table.selection.actions.clone());
        }
        let initial = Arc::clone(&table);
        component = component.props(move |context: Context| {
            let table = Arc::clone(&initial);
            async move { table.read(&context, Arguments::default()).await }
        });
        for method in ["getRecords", "openRecord"] {
            let table = Arc::clone(&table);
            component =
                component.method(method, move |context: Context, mut arguments: Arguments| {
                    let table = Arc::clone(&table);
                    async move {
                        if method == "openRecord" {
                            if arguments.key.as_deref().is_none_or(str::is_empty) {
                                return Err(laravel::abort(404));
                            }
                        } else {
                            arguments.key = None;
                        }
                        let result = async {
                            arguments.direction()?;
                            table.read(&context, arguments).await
                        }
                        .await;
                        result.map_err(|error| {
                            if let Some(InvalidSelection(field)) =
                                error.downcast_ref::<InvalidSelection>()
                            {
                                return InvalidInput::new()
                                    .with(
                                        format!("arguments.{field}"),
                                        "The table selection is invalid.",
                                    )
                                    .into();
                            }
                            error
                        })
                    }
                });
        }
        component.into()
    }
}

fn default_empty_state(empty_state: EmptyState) -> EmptyState {
    empty_state
        .icon("tables::empty-state")
        .icon_color(Color::Gray)
        .contained(false)
}

/// The requested filters, without those the browser cleared to `null` or an empty string.
fn applied_filters<'de, D: Deserializer<'de>>(
    deserializer: D,
) -> Result<Option<Map<String, Value>>, D::Error> {
    let mut filters = Option::<Map<String, Value>>::deserialize(deserializer)?;
    if let Some(filters) = &mut filters {
        filters.retain(|_, value| !value.is_null() && value != "");
    }
    Ok(filters)
}

#[derive(Deserialize)]
#[serde(default, rename_all = "camelCase")]
struct Arguments {
    #[cfg(feature = "database")]
    #[serde(deserialize_with = "deserialize_tab")]
    tab: Option<Value>,
    #[serde(deserialize_with = "applied_filters")]
    filters: Option<Map<String, Value>>,
    sort: Option<String>,
    direction: String,
    page: u64,
    cursor: Option<String>,
    per_page: Option<u64>,
    key: Option<String>,
    #[cfg(feature = "database")]
    #[serde(flatten)]
    changes: Changes,
}

impl Arguments {
    #[cfg(feature = "database")]
    fn active_tab<'a>(
        &self,
        context: &Context,
        tabs: &'a ListTabs,
    ) -> laravel::Result<&'a (String, ListTab)> {
        let query;
        let key = if let Some(argument) = &self.tab {
            argument.as_str().or_abort(404)?
        } else {
            let parameters = context.request().uri().query().unwrap_or_default();
            query = form_urlencoded::parse(parameters.as_bytes())
                .find_map(|(name, value)| (name == "tab").then_some(value));
            query
                .as_deref()
                .or_else(|| tabs.default_key())
                .or_abort(404)?
        };
        tabs.items
            .iter()
            .find(|(name, _)| name == key)
            .or_abort(404)
    }

    /// The last remaining page when a list read past its end, as after rows were removed.
    fn last_page(&self, empty: bool, total: Option<u64>, size: u64) -> Option<u64> {
        let last = total.unwrap_or_default().div_ceil(size).max(1);
        (self.key.is_none() && empty && (self.page > last || self.cursor.is_some())).then_some(last)
    }

    fn direction(&self) -> laravel::Result<Direction> {
        match self.direction.as_str() {
            "asc" => Ok(Direction::Asc),
            "desc" => Ok(Direction::Desc),
            _ => Err(invalid_selection("direction")),
        }
    }

    fn selected<K: fmt::Display>(&self, rows: &[Record<K>]) -> laravel::Result<Option<usize>> {
        let mut keys = BTreeSet::new();
        let mut index = None;
        for (position, row) in rows.iter().enumerate() {
            let key = row.key.to_string();
            if self.key.as_ref() == Some(&key) {
                index = Some(position);
            }
            if key.is_empty() || !keys.insert(key) {
                return Err(laravel::Error::msg(
                    "table records need unique nonempty keys",
                ));
            }
        }
        if self.key.is_some() && index.is_none() {
            return Err(laravel::abort(404));
        }
        Ok(index)
    }
}

impl Default for Arguments {
    fn default() -> Self {
        Self {
            #[cfg(feature = "database")]
            tab: None,
            filters: None,
            sort: None,
            direction: "asc".to_owned(),
            page: 1,
            cursor: None,
            per_page: None,
            key: None,
            #[cfg(feature = "database")]
            changes: Changes::default(),
        }
    }
}

// Explicit `null` isn't a tab key and must not fall back to the URL or default.
#[cfg(feature = "database")]
fn deserialize_tab<'de, D: serde::Deserializer<'de>>(input: D) -> Result<Option<Value>, D::Error> {
    Value::deserialize(input).map(Some)
}

struct Display<'a> {
    cells: Vec<&'a Cell>,
    inputs: BTreeMap<&'static str, Vec<AttributeName>>,
    url: &'a RecordUrl,
}

impl<'a> Display<'a> {
    fn new<A>(table: &'a Table<A>) -> Self {
        Self {
            cells: table.columns.iter().map(|column| &column.cell).collect(),
            inputs: BTreeMap::new(),
            url: table.url.as_ref().unwrap_or(&RecordUrl::Disabled),
        }
    }

    async fn open(&self, context: &Context, record: Record<String>) -> laravel::Result<Value> {
        let url = match self.url {
            RecordUrl::Disabled => return Err(laravel::abort(404)),
            RecordUrl::Fixed(url) => url.clone(),
            RecordUrl::Using(url) => url(context.clone(), record).await?,
        };
        if url.is_empty() {
            return Err(laravel::abort(404));
        }
        Ok(Value::String(url))
    }

    async fn render<A>(
        &self,
        context: &Context,
        access: &A,
        arguments: Arguments,
        mut list: ResolvedList<A>,
        records: Records,
    ) -> laravel::Result<Value> {
        if self.cells.is_empty() {
            return Err(laravel::Error::msg("a table needs columns"));
        }
        let mut columns = Vec::new();
        let mut visible = Vec::new();
        for cell in &self.cells {
            let name = cell.name.name;
            if cell.bound()
                && list
                    .fields
                    .as_ref()
                    .is_some_and(|fields| !fields.contains(name))
            {
                continue;
            }
            columns.push(json!({"name": name, "label": cell.label(context).await?, "sortable": list.sortable.contains(name)}));
            visible.push((cell, cell.enum_options()));
        }
        let pagination = records
            .pagination
            .unwrap_or(Pagination::Counted(records.rows.len() as u64));
        let mut rows = Vec::with_capacity(records.rows.len());
        for record in records.rows {
            let mut cells = Vec::with_capacity(visible.len());
            for (cell, options) in &visible {
                cells.push(
                    cell.render(
                        context,
                        &record,
                        self.inputs.get(cell.name.name).map(Vec::as_slice),
                        list.fields.as_ref(),
                        options,
                    )
                    .await?,
                );
            }
            rows.push(json!({"key": record.key, "cells": cells}));
        }
        let mut fields = Vec::new();
        let mut indicators = Vec::new();
        for filter in &mut list.filters {
            match filter {
                BaseFilter::Text(filter) | BaseFilter::Select(SelectFilter(filter)) => {
                    fields.push(filter.field(access)?);
                }
                BaseFilter::QueryBuilder(filter) => {
                    filter
                        .render(
                            context,
                            access,
                            list.values.get(filter.name()),
                            &mut fields,
                            &mut indicators,
                        )
                        .await?;
                }
                BaseFilter::Filter(filter) => {
                    filter
                        .render(
                            context,
                            access,
                            list.values.get(filter.name()),
                            &mut fields,
                            &mut indicators,
                        )
                        .await?;
                }
            }
        }
        let filters = context.for_filters().with_state(list.applied.clone());
        let form = Form::new("filters").schema(fields).submit_directly(true);
        let tree = form.tree(&filters, "filters", filters.state()).await?;
        let controls = tree
            .render_all(&tree.roots, &filters, filters.state())
            .await?;
        let mut result = json!({
            "columns": columns, "records": rows, "filters": controls,
            "appliedFilters": list.applied,
            "sort": arguments.sort, "direction": arguments.direction,
            "paginationPageOptions": list.sizes.as_ref(),
            "hasRecordUrl": !matches!(self.url, RecordUrl::Disabled),
        });
        pagination.append_to(&mut result, arguments.page, list.size);
        if let Some(cursor) = arguments.cursor {
            result["cursor"] = Value::String(cursor);
        }
        self.append_sorts(&mut result, &list);
        if !list.forms.is_empty() {
            result["filterForms"] = Value::Object(list.forms);
        }
        if !list.filter_drafts.is_empty() {
            result["filterDrafts"] = Value::Object(list.filter_drafts);
        }
        if !indicators.is_empty() {
            result["filterIndicators"] = Value::Array(indicators);
        }
        Ok(result)
    }

    fn append_sorts<A>(&self, result: &mut Value, list: &ResolvedList<A>) {
        let sorts: Vec<_> = list
            .custom_sorts
            .iter()
            .filter(|(name, _)| {
                list.sortable.contains(name)
                    && !self.cells.iter().any(|cell| cell.name.name == *name)
            })
            .map(|(name, _)| json!({"name": name, "label": default_label(name)}))
            .collect();
        if !sorts.is_empty() {
            result["sorts"] = Value::Array(sorts);
        }
    }
}
