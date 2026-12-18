use std::collections::BTreeSet;
use std::fmt;
use std::marker::PhantomData;
use std::sync::Arc;

#[cfg(feature = "database")]
use laravel::OrAbort;
#[cfg(feature = "database")]
use laravel::auth::Authenticatable;
#[cfg(feature = "database")]
use laravel::db::Builder;
#[cfg(feature = "database")]
use laravel::model::Model;
use laravel::pagination::Paginator;
use laravel::validation::InvalidInput;
use serde::Deserialize;
#[cfg(feature = "database")]
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::column::Cell;
use super::{Column, Direction, IntoColumns};
#[cfg(feature = "database")]
use crate::forms::BoxFuture;
use crate::forms::CallbackFuture;
use crate::props::Prop;
use crate::resources::filters::Filters;
#[cfg(feature = "database")]
use crate::resources::{
    Attribute, Attributes, ListSource, Paginate, request_extension, request_user,
};
use crate::resources::{
    IntoDefaultSort, IntoItems, InvalidSelection, ListLayers, Record, RecordList, ResolvedList,
    Rule, invalid_selection,
};
use crate::schemas::{Component, CustomComponent, EmptyState};
use crate::{Color, Context, Schema, tree};

/// The effective filters, ordering and page to load from a standalone source.
#[derive(Debug)]
pub struct ListOptions {
    /// Only validated, nonempty filters.
    pub filters: Map<String, Value>,
    /// The requested field or the table's default.
    pub sort: Option<String>,
    /// The direction for the sort and primary-key tie-breaker.
    pub direction: Direction,
    /// The requested page, starting at one.
    pub page: u64,
    /// The number of records per page, or ten for an unpaginated table.
    pub per_page: u64,
}

/// All records or a length-aware page returned by [`Table::records`].
#[derive(Debug)]
pub struct Records {
    rows: Vec<Record<String>>,
    total: Option<u64>,
}

impl From<Vec<Record<String>>> for Records {
    fn from(rows: Vec<Record<String>>) -> Self {
        Self { rows, total: None }
    }
}

impl From<Paginator<Record<String>>> for Records {
    fn from(page: Paginator<Record<String>>) -> Self {
        Self {
            total: Some(page.total()),
            rows: page.into_items(),
        }
    }
}

type Load = Box<dyn Fn(Context, ListOptions) -> CallbackFuture<Records> + Send + Sync>;
#[cfg(feature = "database")]
type LoadResource = for<'a> fn(&'a Table, &'a Context, &'a str, Arguments) -> BoxFuture<'a, Value>;
#[cfg(feature = "database")]
type LoadQuery =
    Box<dyn for<'a> Fn(&'a Table, &'a Context, Arguments) -> BoxFuture<'a, Value> + Send + Sync>;

#[cfg(feature = "database")]
impl<M: Model> From<Builder<M>> for Prop<Builder<M>> {
    fn from(query: Builder<M>) -> Self {
        Self::fixed(query)
    }
}

#[cfg(feature = "database")]
struct Binding {
    slug: String,
    load: LoadResource,
    empty_state: for<'a> fn(&'a Context, &str) -> laravel::Result<Option<&'a EmptyStateSettings>>,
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
    component: CustomComponent,
    columns: Vec<Column<A>>,
    pub(crate) defaults: RecordList<A>,
    #[cfg(feature = "database")]
    pub(crate) attributes: Attributes<A>,
    #[cfg(feature = "database")]
    resource: Option<Binding>,
    #[cfg(feature = "database")]
    query: Option<LoadQuery>,
    list: Option<String>,
    records: Option<Load>,
    url: Option<RecordUrl>,
    empty_state: EmptyStateSettings,
}

impl<A> Table<A> {
    /// Creates a table without a record source.
    #[must_use]
    pub fn new() -> Self {
        Self {
            component: CustomComponent::new("table", ()),
            columns: Vec::new(),
            defaults: RecordList::new(),
            #[cfg(feature = "database")]
            attributes: Vec::<Attribute<A>>::new().into(),
            #[cfg(feature = "database")]
            resource: None,
            #[cfg(feature = "database")]
            query: None,
            list: None,
            records: None,
            url: None,
            empty_state: EmptyStateSettings::default(),
        }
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
                    attribute
                })
                .collect::<Vec<_>>()
                .into();
        }
        self
    }

    /// Sets the list filters and their controls.
    ///
    /// # Panics
    /// Panics on a table returned by a resource's `get_table()`.
    #[must_use]
    pub fn filters(mut self, filters: impl Into<Filters<A>>) -> Self {
        self.ensure_not_from_resource("filters");
        self.defaults = self.defaults.filters(filters);
        self
    }

    /// Sets the initial order, ascending by default.
    ///
    /// # Panics
    /// Panics on a table returned by a resource's `get_table()`.
    #[must_use]
    pub fn default_sort<Kind>(mut self, name: impl IntoDefaultSort<A, Kind>) -> Self {
        self.ensure_not_from_resource("sorting");
        self.defaults = self.defaults.default_sort(name);
        self
    }

    /// Changes the default order's direction.
    ///
    /// # Panics
    /// Panics on a table returned by a resource's `get_table()`.
    #[must_use]
    pub fn default_sort_direction(mut self, direction: impl Into<Rule<A, Direction>>) -> Self {
        self.ensure_not_from_resource("sorting");
        self.defaults = self.defaults.default_sort_direction(direction);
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
    ///
    /// # Panics
    /// Panics on a table returned by a resource's `get_table()`.
    #[must_use]
    pub fn pagination_page_options<I: IntoIterator<Item = u64>, Kind>(
        mut self,
        sizes: impl IntoItems<A, I, Kind>,
    ) -> Self {
        self.ensure_not_from_resource("page sizes");
        self.defaults = self.defaults.pagination_page_options(sizes);
        self
    }

    /// Chooses the default size from the permitted page sizes.
    ///
    /// # Panics
    /// Panics on a table returned by a resource's `get_table()`.
    #[must_use]
    pub fn default_pagination_page_option(mut self, size: impl Into<Rule<A, u64>>) -> Self {
        self.ensure_not_from_resource("page sizes");
        self.defaults = self.defaults.default_pagination_page_option(size);
        self
    }

    /// Uses a fixed URL or resolves one after the clicked record has been reloaded and authorized.
    #[must_use]
    pub fn record_url(mut self, url: impl Into<RecordUrl>) -> Self {
        self.url = Some(url.into());
        self
    }

    /// Disables navigation, including a URL inherited from the resource.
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

    /// Restores the inherited or default empty state without changing its heading.
    #[must_use]
    pub fn without_empty_state(mut self) -> Self {
        self.empty_state.content = None;
        self
    }

    /// Replaces the default empty state's "No records" heading.
    #[must_use]
    pub fn empty_state_heading(mut self, heading: impl Into<Prop<String>>) -> Self {
        self.empty_state.heading = Some(heading.into());
        self
    }

    fn ensure_not_from_resource(&self, setting: &str) {
        #[cfg(feature = "database")]
        assert!(
            self.resource.is_none(),
            "configure {setting} in the resource's `table()`, not on the table `get_table()` returns"
        );
        #[cfg(not(feature = "database"))]
        let _ = (self, setting);
    }

    #[cfg(feature = "database")]
    pub(crate) fn validate_definition(&self) {
        assert!(
            self.resource.is_none()
                && self.query.is_none()
                && self.records.is_none()
                && self.list.is_none(),
            "a resource supplies its table's records and list"
        );
    }
}

crate::component_builders!(@leaf Table);

impl Table {
    /// Sets the eligible models for a standalone table. The table applies filters,
    /// ordering and pagination to a fresh query on each read.
    ///
    /// # Panics
    /// Panics on a table returned by a resource's `get_table()`.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn query<M: Model + Serialize>(mut self, query: impl Into<Prop<Builder<M>>>) -> Self {
        self.ensure_not_from_resource("records");
        let query = Arc::new(query.into());
        self.query = Some(Box::new(move |table, context, arguments| {
            let query = Arc::clone(&query);
            Box::pin(async move {
                let source = ListSource::Query(table, &query, context);
                table.load(context, source, arguments, context).await
            })
        }));
        self
    }

    /// Removes the standalone query without changing the columns or list settings.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_query(mut self) -> Self {
        self.query = None;
        self
    }

    /// Loads records from a callback instead of a resource. Return all rows as a `Vec`,
    /// or a `Paginator` containing only the requested page and the total count.
    ///
    /// # Panics
    /// Panics on a table returned by a resource's `get_table()`.
    #[must_use]
    pub fn records<Fut, R: Into<Records>>(
        mut self,
        load: impl Fn(Context, ListOptions) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        self.ensure_not_from_resource("records");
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

    /// Reads through the resource registered with this slug on the request's panel, as the
    /// authenticated request user.
    #[cfg(feature = "database")]
    pub(crate) fn for_resource<M: Model + Serialize, U: Authenticatable>(slug: &str) -> Self {
        Self::new().bind::<M, U>(slug, |table, context, slug, arguments| {
            Box::pin(async move {
                let user = request_user::<U>(context.request()).await?;
                let resource = context.panel.resource::<M, U>(slug)?;
                table
                    .load(context, ListSource::Resource(resource), arguments, &user)
                    .await
            })
        })
    }

    /// Reads through the resource registered with this slug on the request's panel, with access
    /// verified by middleware on each request.
    #[cfg(feature = "database")]
    pub(crate) fn for_resource_from_extension<M: Model + Serialize, A: Send + Sync + 'static>(
        slug: &str,
    ) -> Self {
        Self::new().bind::<M, A>(slug, |table, context, slug, arguments| {
            Box::pin(async move {
                let access = request_extension::<A>(context.request())?;
                let resource = context.panel.resource::<M, A>(slug)?;
                table
                    .load(context, ListSource::Resource(resource), arguments, access)
                    .await
            })
        })
    }

    #[cfg(feature = "database")]
    fn bind<M: Model, A: 'static>(mut self, slug: &str, load: LoadResource) -> Self {
        self.resource = Some(Binding {
            slug: slug.to_owned(),
            load,
            empty_state: |context, slug| {
                Ok(context
                    .panel
                    .resource::<M, A>(slug)?
                    .table_definition()
                    .map(|table| &table.empty_state))
            },
        });
        self
    }

    /// Selects a named list on the table's resource.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn list(mut self, name: impl Into<String>) -> Self {
        self.list = Some(name.into());
        self
    }

    async fn resolve_empty_state(&self, context: &Context) -> laravel::Result<Component> {
        #[cfg(feature = "database")]
        let defaults = match &self.resource {
            Some(binding) => (binding.empty_state)(context, &binding.slug)?,
            None => None,
        };
        #[cfg(not(feature = "database"))]
        let defaults: Option<&EmptyStateSettings> = None;
        let empty_state = self
            .empty_state
            .content
            .as_ref()
            .or_else(|| defaults?.content.as_ref());
        if let Some(Content::Fixed(component)) = empty_state {
            return Ok(component.clone());
        }

        let heading = self
            .empty_state
            .heading
            .as_ref()
            .or_else(|| defaults?.heading.as_ref());
        let default = match heading {
            None => EmptyState::new("No records"),
            Some(heading) => {
                let heading = heading.clone();
                let scope = context.scope();
                EmptyState::new(move |context: Context| {
                    let heading = heading.clone();
                    let context = scope(&context);
                    async move { heading.resolve(&context).await }
                })
            }
        }
        .icon("tables::empty-state")
        .icon_color(Color::Gray)
        .contained(false);

        if let Some(Content::Using(configure)) = empty_state {
            return configure(context.clone(), default).await;
        }
        Ok(default.into())
    }

    async fn read(&self, context: &Context, arguments: Arguments) -> laravel::Result<Value> {
        #[cfg(feature = "database")]
        if let Some(binding) = &self.resource {
            return (binding.load)(self, context, &binding.slug, arguments).await;
        }
        #[cfg(feature = "database")]
        if let Some(query) = &self.query {
            return query(self, context, arguments).await;
        }
        let load = self
            .records
            .as_ref()
            .ok_or_else(|| laravel::Error::msg("a standalone table needs records"))?;
        let display = Display::new(self, None::<&Self>);
        let mut list = ListLayers::table(&self.defaults).resolve(
            context,
            arguments.page,
            arguments.per_page,
            &[],
            arguments.sort.is_none(),
        )?;
        let mut fields = BTreeSet::new();
        for column in &self.columns {
            if column.cell.bound() {
                fields.insert(column.cell.name.name);
                if column
                    .sortable
                    .as_ref()
                    .is_some_and(|rule| (rule.0)(context))
                {
                    list.sortable.insert(column.cell.name.name);
                }
            }
        }
        if list.sort.is_some_and(|sort| !fields.contains(sort.name)) {
            return Err(laravel::Error::msg("unavailable default table sort"));
        }
        if arguments
            .sort
            .as_ref()
            .is_some_and(|name| !list.sortable.contains(name.as_str()))
        {
            return Err(invalid_selection("sort"));
        }
        list.filters
            .retain(|filter| fields.contains(filter.attribute_name()));
        let mut filters = Map::new();
        for (name, value) in &arguments.filters {
            let filter = list
                .filters
                .iter_mut()
                .find(|filter| filter.name() == name)
                .ok_or_else(|| invalid_selection(format!("filters.{name}")))?;
            filters.insert(name.clone(), filter.value(context, value)?.clone());
        }
        let options = ListOptions {
            filters,
            page: arguments.page,
            per_page: list.size,
            sort: arguments
                .sort
                .clone()
                .or_else(|| list.sort.map(|sort| sort.name.to_owned())),
            direction: if arguments.sort.is_some() {
                arguments.direction()?
            } else {
                list.direction
            },
        };
        let mut records = load(context.clone(), options).await?;
        if list.sizes.is_empty() != records.total.is_none() {
            return Err(laravel::Error::msg(
                "return a paginator for a paginated table or a vector of records otherwise",
            ));
        }
        let index = arguments.selected(&records.rows)?;
        if let Some(index) = index {
            return display.open(context, records.rows.swap_remove(index)).await;
        }
        display
            .render(context, context, arguments, list, records)
            .await
    }

    #[cfg(feature = "database")]
    async fn load<M: Model + Serialize, A: Sync + 'static>(
        &self,
        context: &Context,
        source: ListSource<'_, M, A>,
        arguments: Arguments,
        access: &A,
    ) -> laravel::Result<Value> {
        let resource = match source {
            ListSource::Resource(resource) => Some(resource),
            ListSource::Query(..) => None,
        };
        let definition = resource.and_then(|resource| resource.table_definition());
        let display = Display::new(self, definition);
        for cell in &display.cells {
            cell.name.resolve::<M>()?;
        }
        let mut query = Paginate::new(source, access)
            .page(arguments.page)
            .direction(arguments.direction()?);
        if let Some(name) = &self.list {
            query = query.list(name);
        }
        if let Some(size) = arguments.per_page {
            query = query.per_page(size);
        }
        if let Some(sort) = &arguments.sort {
            query = query.sort(sort);
        }
        for (name, value) in &arguments.filters {
            query = query.filter(name, value.clone());
        }

        let can_sort = |name: &str| {
            let Some(resource) = resource else {
                return true;
            };
            if self.columns.is_empty() {
                definition.is_some_and(|table| {
                    table.columns.iter().any(|column| {
                        column.cell.name.name == name
                            && column.cell.bound()
                            && (resource.infers_attributes()
                                || column.sortable.as_ref().is_none_or(|rule| (rule.0)(access)))
                    })
                })
            } else {
                self.columns.iter().any(|column| {
                    column.cell.name.name == name
                        && column.cell.bound()
                        && column
                            .sortable
                            .as_ref()
                            .is_none_or(|rule| (rule.0)(context))
                })
            }
        };
        let (page, list) = query.read(Some(&can_sort)).await?;
        let index = arguments.selected(page.items())?;
        let total = page.total();
        let mut rows = page.into_items();
        let project = |record: Record<M::Key>| Record {
            key: record.key.to_string(),
            attributes: record.attributes,
        };
        if let Some(index) = index {
            let record = rows.swap_remove(index);
            if let Some(resource) = resource {
                let found = resource
                    .find(access, record.key.clone())
                    .only([])
                    .await?
                    .or_abort(404)?;
                if found.key != record.key {
                    return Err(laravel::abort(404));
                }
            }
            return display.open(context, project(record)).await;
        }
        let records = Records {
            rows: rows.into_iter().map(project).collect(),
            total: Some(total),
        };
        display
            .render(context, access, arguments, list, records)
            .await
    }
}

impl<A> Default for Table<A> {
    fn default() -> Self {
        Self::new()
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

impl From<Table> for Component {
    fn from(table: Table) -> Self {
        #[cfg(feature = "database")]
        let (resource, has_query) = (
            table.resource.as_ref().map(|binding| binding.slug.as_str()),
            table.query.is_some(),
        );
        #[cfg(not(feature = "database"))]
        let (resource, has_query): (Option<&str>, _) = (None, false);
        if resource.is_some() {
            assert!(
                !has_query && table.records.is_none() && !table.defaults.has_list_settings(),
                "configure records and list settings on the resource"
            );
        } else {
            assert!(
                table.list.is_none()
                    && (has_query != table.records.is_some())
                    && !table.columns.is_empty(),
                "a standalone table needs columns and either a query or custom records"
            );
        }
        let mut component = table.component.clone();
        component
            .key
            .get_or_insert_with(|| resource.unwrap_or("table").to_owned());
        component.owns_data_state = true;
        component.field_restriction = Some("a table empty state");
        component.method_schema = Some(|method, result| {
            (method == "getRecords" && result["records"].as_array().is_some_and(Vec::is_empty))
                .then_some("emptyState")
        });
        let table = Arc::new(table);
        component = if let Some(Content::Fixed(content)) = &table.empty_state.content {
            component.slot("emptyState", [content.clone()])
        } else {
            let table = Arc::clone(&table);
            component.slot("emptyState", move |context: Context| {
                let table = Arc::clone(&table);
                async move { Ok([table.resolve_empty_state(&context).await?]) }
            })
        };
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
                        arguments
                            .filters
                            .retain(|_, value| !value.is_null() && value != "");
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

#[derive(Deserialize)]
#[serde(default, rename_all = "camelCase")]
struct Arguments {
    filters: Map<String, Value>,
    sort: Option<String>,
    direction: String,
    page: u64,
    per_page: Option<u64>,
    key: Option<String>,
}

impl Arguments {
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
            filters: Map::new(),
            sort: None,
            direction: "asc".to_owned(),
            page: 1,
            per_page: None,
            key: None,
        }
    }
}

struct Display<'a> {
    cells: Vec<&'a Cell>,
    url: &'a RecordUrl,
}

impl<'a> Display<'a> {
    fn new<A>(page: &'a Table, definition: Option<&'a Table<A>>) -> Self {
        let cells = if page.columns.is_empty() {
            definition
                .into_iter()
                .flat_map(|table| &table.columns)
                .map(|column| &column.cell)
                .collect()
        } else {
            page.columns.iter().map(|column| &column.cell).collect()
        };
        Self {
            cells,
            url: page
                .url
                .as_ref()
                .or_else(|| definition?.url.as_ref())
                .unwrap_or(&RecordUrl::Disabled),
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
            visible.push(cell);
        }
        let total = records.total.unwrap_or(records.rows.len() as u64);
        let mut rows = Vec::with_capacity(records.rows.len());
        for record in records.rows {
            let mut cells = Vec::with_capacity(visible.len());
            for cell in &visible {
                cells.push(cell.render(context, &record).await?);
            }
            rows.push(json!({"key": record.key, "cells": cells}));
        }
        let fields = list
            .filters
            .iter_mut()
            .map(|filter| filter.field(access))
            .collect::<laravel::Result<Vec<_>>>()?;
        let filters = context.with_state(arguments.filters).at(&[]);
        let tree = tree::root(&Schema::from(fields), &filters).await?;
        let controls = tree
            .render_all(&tree.roots, &filters, filters.state())
            .await?;
        Ok(json!({
            "columns": columns, "records": rows, "filters": controls,
            "sort": arguments.sort, "direction": arguments.direction,
            "page": arguments.page, "perPage": list.size, "paginationPageOptions": list.sizes.as_ref(),
            "total": total, "hasRecordUrl": !matches!(self.url, RecordUrl::Disabled),
        }))
    }
}
