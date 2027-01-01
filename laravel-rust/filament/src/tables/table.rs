mod column_manager;
mod grouping;
#[cfg(feature = "database")]
mod picker;
mod record_styles;
#[cfg(feature = "database")]
mod relationship;
mod reordering;
#[cfg(feature = "database")]
mod selection;
#[cfg(feature = "database")]
mod source;
mod summaries;

use std::any::Any;
#[cfg(feature = "database")]
use std::any::TypeId;
use std::collections::{BTreeMap, BTreeSet};
use std::fmt;
use std::mem;
use std::ops::{Deref, Range};
use std::sync::Arc;

use laravel::OrAbort;
#[cfg(feature = "database")]
use laravel::auth::Authenticatable;
#[cfg(feature = "database")]
use laravel::db::{self, Builder};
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

use super::column::{Cell, CellTarget};
use super::column_group::ColumnGroupHeader;
use super::editable_column::{EditableColumn, Row, after_save_error};
use super::header::Header;
use super::layout::{Hidden, Layout, LayoutRow, RowLoop};
use super::record_actions::{ActionRow, RecordActionSchema, RecordActions, render_cell_actions};
use super::search::TableSearch;
use super::{Column, Direction, FiltersLayout, IntoColumns, PaginationMode};
use crate::actions::Action;
#[cfg(feature = "database")]
use crate::actions::{ActionHost, BulkResult};
use crate::forms::{BoxFuture, CallbackFuture, Field, Form};
#[cfg(feature = "database")]
use crate::inspection;
#[cfg(feature = "database")]
use crate::panel::origin;
use crate::props::{Prop, Props, default_label};
use crate::resources::filters::{BaseFilter, FilterDefaults, Filters, SelectFilter};
#[cfg(feature = "database")]
use crate::resources::pages::{Kind, ListTab, ListTabs};
use crate::resources::search::{ListSearch, column_searches};
#[cfg(feature = "database")]
use crate::resources::{
    Attribute, Attributes, DisplayPlan, DisplaySource, GroupWindow, IntoRelationships, ListQuery,
    ListSource, ListSummaries, Paginate, RecordPage, Relationships, Resource, SummaryDisplay,
    record_key,
};
use crate::resources::{
    AttributeName, CursorScope, IntoDefaultSort, IntoItems, InvalidSelection, ListLayers,
    Pagination, Record, RecordList, ResolvedList, Rule, invalid_selection,
};
use crate::schemas::{
    Component, CustomComponent, EmptyState, EmptyStateContent, EmptyStateSource as Content, Method,
    MethodMode, Node, Responsive,
};
use crate::{Color, Context};
use column_manager::ColumnManager;
use grouping::GroupingSettings;
#[cfg(feature = "database")]
pub(crate) use picker::{Picker, PickerSource};
pub use record_styles::CssClasses;
use record_styles::RecordStyles;
#[cfg(feature = "database")]
use relationship::Relationship;
#[cfg(feature = "database")]
pub(crate) use relationship::TablePivot;
pub(crate) use reordering::Reordering;
use reordering::{Movement, ReorderingSettings};
#[cfg(feature = "database")]
pub(crate) use selection::{BulkSelection, InlineRun, RecordAuthorization};
#[cfg(feature = "database")]
use selection::{Changes, Controls, SelectionSettings};

/// The effective filters, searches, ordering and page to load from a standalone source.
#[derive(Clone, Debug)]
pub struct ListOptions {
    /// Only validated, nonempty filters. Query builder date rules also have their resolved
    /// `range` or `month`.
    pub filters: Map<String, Value>,
    /// The trimmed global input, before splitting.
    pub search: Option<String>,
    /// Trimmed inputs by individually searchable column name.
    pub column_searches: BTreeMap<String, String>,
    /// Global words or quoted phrases to match, or one term when splitting is off.
    pub search_words: Vec<String>,
    /// Individual words or phrases to match by column name.
    pub column_search_words: BTreeMap<String, Vec<String>>,
    /// The fields to search globally, excluding custom queries.
    pub search_columns: Vec<&'static str>,
    /// The requested field or named order, or the table's default.
    pub sort: Option<String>,
    /// The direction for the sort and primary-key tie-breaker.
    pub direction: Direction,
    /// The validated grouping ID, or `None` when ungrouped.
    pub grouping: Option<String>,
    /// The direction of the grouping before the list sort.
    pub grouping_direction: Direction,
    /// Whether the user is changing the order of the records.
    pub is_reordering: bool,
    /// Whether the provider should return a paginator instead of all matches.
    pub is_paginated: bool,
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
    pub(crate) fn new<A>(
        search: &ListSearch<A>,
        filters: Map<String, Value>,
        sort: Option<String>,
        direction: Direction,
        pagination_mode: PaginationMode,
        page: u64,
        per_page: u64,
    ) -> Self {
        Self {
            filters,
            sort,
            direction,
            grouping: None,
            grouping_direction: Direction::Asc,
            is_reordering: false,
            is_paginated: true,
            pagination_mode,
            page,
            per_page,
            cursor: None,
            search: search.search.clone(),
            column_searches: search.column_searches.clone(),
            search_words: search.search_words.clone(),
            column_search_words: search.column_search_words.clone(),
            search_columns: search.global.columns.clone(),
        }
    }

    pub(crate) async fn resolve_cursor(
        &mut self,
        context: &Context,
        source: Value,
        cursor: Option<&str>,
    ) -> laravel::Result<CursorScope> {
        let (scope, cursor) =
            CursorScope::resolve(context, self.pagination_mode, self.page, cursor, || {
                json!([
                    source,
                    self.filters,
                    self.search,
                    self.column_searches,
                    self.sort,
                    matches!(self.direction, Direction::Desc),
                    self.per_page
                ])
            })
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
    returned_page: Option<(u64, u64)>,
}

impl Records {
    /// One page with a lookahead instead of a total.
    #[must_use]
    pub fn simple(rows: Vec<Record<String>>, has_more: bool) -> Self {
        Self {
            rows,
            pagination: Some(Pagination::Simple(has_more)),
            returned_page: None,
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
            returned_page: None,
        }
    }
}

impl From<Vec<Record<String>>> for Records {
    fn from(rows: Vec<Record<String>>) -> Self {
        Self {
            rows,
            pagination: None,
            returned_page: None,
        }
    }
}

impl From<Paginator<Record<String>>> for Records {
    fn from(page: Paginator<Record<String>>) -> Self {
        Self {
            pagination: Some(Pagination::Counted(page.total())),
            returned_page: Some((page.current_page(), page.per_page())),
            rows: page.into_items(),
        }
    }
}

impl From<SimplePaginator<Record<String>>> for Records {
    fn from(page: SimplePaginator<Record<String>>) -> Self {
        Self {
            pagination: Some(Pagination::Simple(page.has_more_pages())),
            returned_page: Some((page.current_page(), page.per_page())),
            rows: page.into_items(),
        }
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
type Related<A> = Box<dyn Fn(&A) -> Box<dyn Any> + Send + Sync>;
#[cfg(feature = "database")]
type SelectModels = for<'a> fn(&'a TableRequest, InlineRun<'a>) -> BoxFuture<'a, Vec<BulkResult>>;
#[cfg(feature = "database")]
type ResolveActionHost = Box<dyn Fn(Option<&Context>) -> ActionHost + Send + Sync>;
#[cfg(feature = "database")]
type TabBadges<A> = for<'a> fn(&'a Table<A>, &'a Context) -> BoxFuture<'a, Map<String, Value>>;
#[cfg(feature = "database")]
type PageQuery<A> = for<'a> fn(
    &'a Table<A>,
    &'a Context,
    Option<Value>,
    (TypeId, &'static str),
) -> BoxFuture<'a, Box<dyn Any + Send>>;
#[cfg(feature = "database")]
struct Query<A> {
    load: LoadQuery<A>,
    action_host: ResolveActionHost,
    model: Option<ModelQuery<A>>,
}

#[cfg(feature = "database")]
struct ModelQuery<A> {
    source: Option<Box<dyn Any + Send + Sync>>,
    selected: SelectModels,
    badges: TabBadges<A>,
    page_query: PageQuery<A>,
}

#[cfg(feature = "database")]
type LoadQuery<A> = Box<
    dyn for<'a> Fn(
            &'a Table<A>,
            &'a Context,
            &'a A,
            &'a mut Arguments,
        ) -> BoxFuture<'a, Selection<A>>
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

/// A schema component or a resource's table definition for callers of type `A`.
pub struct Table<A = Context> {
    pub(crate) component: CustomComponent,
    is_embeddable: Prop<bool>,
    column_manager: Option<Prop<bool>>,
    reorderable_columns: Prop<bool>,
    defer_column_manager: Prop<bool>,
    persist_columns_in_session: Prop<bool>,
    persist_filters_in_session: Prop<bool>,
    #[cfg(feature = "database")]
    relationship: Option<Box<Relationship>>,
    #[cfg(feature = "database")]
    allow_duplicates: Prop<bool>,
    read_only: bool,
    owner_key: Option<String>,
    pub(crate) columns: Vec<Column<A>>,
    layout: Vec<Layout<usize>>,
    column_groups: Vec<(ColumnGroupHeader, Range<usize>)>,
    stacked_on_mobile: Prop<bool>,
    pub(super) search: TableSearch<A>,
    grouping: GroupingSettings,
    groups_only: Prop<bool>,
    pub(crate) defaults: RecordList<A>,
    standalone_defaults: Option<Box<RecordList<A>>>,
    filters_layout: Prop<Option<FiltersLayout>>,
    filters_form_columns: Prop<Option<Responsive<usize>>>,
    filters_trigger_action: Option<Box<dyn Fn(Action) -> Action + Send + Sync>>,
    has_deferred_filters: Prop<bool>,
    are_filter_indicators_hidden: Prop<bool>,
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
    query: Option<Query<A>>,
    #[cfg(feature = "database")]
    relationships: Option<Related<A>>,
    #[cfg(feature = "database")]
    model_connection: Option<&'static str>,
    reordering: ReorderingSettings<A>,
    pub(crate) access: Option<ResolveAccess<A>>,
    pub(super) records: Option<Load>,
    url: Option<RecordUrl>,
    record_styles: RecordStyles,
    pub(super) header: Header,
    pub(super) record_actions: RecordActions,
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
            column_manager: None,
            reorderable_columns: false.into(),
            defer_column_manager: true.into(),
            persist_columns_in_session: true.into(),
            persist_filters_in_session: false.into(),
            #[cfg(feature = "database")]
            relationship: None,
            #[cfg(feature = "database")]
            allow_duplicates: false.into(),
            read_only: false,
            owner_key: None,
            columns: Vec::new(),
            layout: Vec::new(),
            column_groups: Vec::new(),
            stacked_on_mobile: false.into(),
            search: TableSearch::default(),
            grouping: GroupingSettings::default(),
            groups_only: false.into(),
            defaults: RecordList::new(),
            standalone_defaults: None,
            filters_layout: Prop::fixed(None),
            filters_form_columns: Prop::fixed(None),
            filters_trigger_action: None,
            has_deferred_filters: true.into(),
            are_filter_indicators_hidden: false.into(),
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
            #[cfg(feature = "database")]
            relationships: None,
            #[cfg(feature = "database")]
            model_connection: None,
            reordering: ReorderingSettings::default(),
            access: None,
            records: None,
            url: None,
            record_styles: RecordStyles::default(),
            header: Header::default(),
            record_actions: RecordActions::default(),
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

    /// Replaces the list defaults for a standalone table, keeping the table's own settings.
    ///
    /// # Panics
    /// Panics on a resource table. Configure the list on the resource instead.
    #[must_use]
    pub fn list(mut self, list: RecordList<A>) -> Self {
        assert!(
            self.resource_defaults.is_none(),
            "a resource supplies its table's list"
        );
        self.standalone_defaults = Some(Box::new(list));
        self
    }

    /// Replaces the columns, column groups and layout components in display order.
    ///
    /// # Panics
    /// Panics for an empty list or repeated column names.
    #[must_use]
    pub fn columns<Kind>(mut self, columns: impl IntoColumns<A, Kind>) -> Self {
        let nodes = columns.into_columns();
        // A columns layout has no headings, so its groups contribute only their columns.
        let explicit = nodes.iter().any(Layout::is_group);
        self.columns.clear();
        self.column_groups.clear();
        self.layout.clear();
        for node in nodes {
            node.register(
                &mut self.columns,
                (!explicit).then_some(&mut self.column_groups),
                &mut self.layout,
            );
        }
        if !self.has_columns_layout()
            && self
                .columns
                .iter()
                .all(|column| column.cell.placement.is_none())
        {
            self.layout.clear();
        }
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
            self.defaults.inferred_columns = Some(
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

    /// Stacks ordinary columns with their labels on small screens.
    #[must_use]
    pub fn stacked_on_mobile(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.stacked_on_mobile = condition.into();
        self
    }

    /// Whether any column group defines an explicit row layout.
    #[must_use]
    pub fn has_columns_layout(&self) -> bool {
        self.layout.iter().any(Layout::is_group)
    }

    /// The position in `column_groups` of the group holding the column at `index`.
    fn column_group(&self, index: usize) -> Option<usize> {
        self.column_groups
            .iter()
            .position(|(_, columns)| columns.contains(&index))
    }

    /// Shows or hides the column manager for ordinary columns.
    #[must_use]
    pub fn column_manager(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.column_manager = Some(condition.into());
        self
    }

    /// Shows the column manager automatically for toggleable or reorderable columns.
    #[must_use]
    pub fn auto_column_manager(mut self) -> Self {
        self.column_manager = None;
        self
    }

    /// Allows users to reorder columns, including columns they can't hide.
    #[must_use]
    pub fn reorderable_columns(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.reorderable_columns = condition.into();
        self
    }

    /// Waits for confirmation before applying visibility and order changes.
    #[must_use]
    pub fn defer_column_manager(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.defer_column_manager = condition.into();
        self
    }

    /// Remembers the user's column choices for this table in the session.
    #[must_use]
    pub fn persist_columns_in_session(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.persist_columns_in_session = condition.into();
        self
    }

    /// Restores validated filter values for this table and owner from the session.
    #[must_use]
    pub fn persist_filters_in_session(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.persist_filters_in_session = condition.into();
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

    /// Chooses where the filter controls appear. A callback returning `None` uses the dropdown.
    #[must_use]
    pub fn filters_layout(mut self, layout: impl Into<Prop<Option<FiltersLayout>>>) -> Self {
        self.filters_layout = layout.into();
        self
    }

    /// Restores the dropdown.
    #[must_use]
    pub fn without_filters_layout(mut self) -> Self {
        self.filters_layout = Prop::fixed(None);
        self
    }

    /// Sets the column count from `Lg` up, or a count at each specified breakpoint.
    /// A callback returning `None` uses the selected layout's column counts.
    ///
    /// # Panics
    /// Panics for a fixed layout with no breakpoints or a zero count.
    #[must_use]
    pub fn filters_form_columns(
        mut self,
        columns: impl Into<Prop<Option<Responsive<usize>>>>,
    ) -> Self {
        self.filters_form_columns = columns.into();
        self
    }

    /// Restores the column counts for the selected layout.
    #[must_use]
    pub fn without_filters_form_columns(mut self) -> Self {
        self.filters_form_columns = Prop::fixed(None);
        self
    }

    /// Customizes the filter trigger and its modal's presentation on each table read.
    #[must_use]
    pub fn filters_trigger_action(
        mut self,
        customize: impl Fn(Action) -> Action + Send + Sync + 'static,
    ) -> Self {
        self.filters_trigger_action = Some(Box::new(customize));
        self
    }

    /// Restores the default filter trigger.
    #[must_use]
    pub fn without_filters_trigger_action(mut self) -> Self {
        self.filters_trigger_action = None;
        self
    }

    /// Waits for the user to apply filter edits, or applies each edit when false.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn defer_filters(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "filter timing does not support form expressions"
        );
        self.has_deferred_filters = condition;
        self
    }

    /// Hides active filter indicators without clearing the filters.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn hidden_filter_indicators(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "filter indicators do not support form expressions"
        );
        self.are_filter_indicators_hidden = condition;
        self
    }

    async fn append_filter_layout(
        &self,
        context: &Context,
        result: &mut Value,
    ) -> laravel::Result<()> {
        let layout = self
            .filters_layout
            .resolve(context)
            .await?
            .unwrap_or_default();
        if layout != FiltersLayout::Dropdown {
            result["filtersLayout"] = json!(layout);
        }
        if let Some(columns) = self.filters_form_columns.resolve(context).await? {
            if !columns.is_valid() {
                return Err(laravel::Error::msg(
                    "filter columns need at least one breakpoint and positive counts",
                ));
            }
            // A single column is an explicit override even on a multi-column layout.
            result["filtersFormColumns"] = if columns.is_default() {
                json!({"lg": 1})
            } else {
                json!(columns)
            };
        }
        Ok(())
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
            self.standalone_defaults.is_none()
                && self.named.is_none()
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
            table: self
                .standalone_defaults
                .as_deref()
                .or(default.and(self.resource_defaults.as_deref())),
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
        A: Send + Sync + 'static,
    {
        self.component.resource_reads = Arc::default();
        self.model_connection = M::META.connection;
        let query = query.into();
        self.query = Some(Query {
            model: Some(ModelQuery {
                source: Some(Box::new(query.clone())),
                selected: Self::inline_selection::<M>,
                badges: Self::tab_badges::<M>,
                page_query: Self::page_query::<M>,
            }),
            action_host: Box::new(move |owner| ActionHost::for_query(query.clone(), owner)),
            load: Box::new(|table, context, access, arguments| {
                Box::pin(async move {
                    let (source, mode) =
                        table.query_source::<M>(context, access, arguments).await?;
                    table
                        .load(context, source, arguments, access, None, mode)
                        .await
                })
            }),
        });
        self
    }

    /// Declares the direct relationships a standalone query table can read.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn relationships<M: Model, Kind>(
        mut self,
        relationships: impl IntoRelationships<M, A, Kind>,
    ) -> Self
    where
        A: 'static,
    {
        let relationships = relationships.into_relationships();
        self.relationships = Some(Box::new(move |access| Box::new((relationships.0)(access))));
        self
    }

    /// Removes the standalone query table's relationships.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_relationships(mut self) -> Self {
        self.relationships = None;
        self
    }

    #[cfg(feature = "database")]
    pub(crate) fn query_relationships<M: Model>(
        &self,
        access: &A,
    ) -> laravel::Result<Relationships<M>> {
        let Some(resolve) = &self.relationships else {
            return Ok(Relationships::default());
        };
        resolve(access)
            .downcast::<Relationships<M>>()
            .map(|links| *links)
            .map_err(|_| laravel::Error::msg("table relationships must belong to the query model"))
    }

    /// Adds tabs to a standalone query and selects the default when the URL omits `tab`.
    ///
    /// # Panics
    /// Panics for blank, duplicate or missing default keys, or a named resource list.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn list_tabs(
        mut self,
        tabs: impl IntoIterator<Item = (impl Into<String>, ListTab)>,
        default: impl Into<String>,
    ) -> Self {
        let tabs = ListTabs::new(tabs, Some(default.into()));
        assert!(
            tabs.items
                .iter()
                .any(|(key, _)| Some(key.as_str()) == tabs.default_key()),
            "the default tab must be one of the table tabs"
        );
        assert!(
            tabs.items.iter().all(|(_, tab)| tab.list.is_none()),
            "named lists require a resource table"
        );
        self.tabs = Some(tabs);
        self
    }

    #[cfg(feature = "database")]
    async fn query_source<M: Model>(
        &self,
        context: &Context,
        access: &A,
        arguments: &mut Arguments,
    ) -> laravel::Result<(Builder<M>, PaginationMode)> {
        let source = self
            .query
            .as_ref()
            .and_then(|query| query.model.as_ref())
            .and_then(|query| query.source.as_deref())
            .and_then(|query| query.downcast_ref::<Prop<Builder<M>>>())
            .or_abort(404)?;
        let mut query = context.scope_query(source.resolve(context).await?)?;
        if let Some(tabs) = &self.tabs {
            let (key, tab) = arguments.active_tab(context, tabs)?;
            if tab.list.is_some() {
                return Err(laravel::abort(404));
            }
            if let Some(condition) = &tab.condition {
                query = query.filter(condition.resolve(context).await?);
            }
            arguments.tab = Some(key.clone().into());
        }
        Ok((
            query,
            self.layers(self.named.as_deref()).pagination_mode(access),
        ))
    }

    #[cfg(feature = "database")]
    pub(crate) fn bind_resource_actions<M: Model + Serialize>(
        mut self,
        resource: &Resource<M, A>,
    ) -> Self
    where
        A: Authenticatable,
    {
        let host = ActionHost::resource(resource, None, None);
        self.query.as_mut().expect("resource query").action_host = Box::new(move |_| host.clone());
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
        self.model_connection = M::META.connection;
        self.query = Some(Query {
            // Only authenticated tables replace this with a typed resource host.
            action_host: Box::new(|_| ActionHost::from_extension::<M>()),
            model: Some(ModelQuery {
                source: None,
                selected: Self::inline_selection::<M>,
                badges: Self::tab_badges::<M>,
                page_query: Self::page_query::<M>,
            }),
            load: Box::new(move |table, context, access, arguments| {
                let (slug, list) = (slug.clone(), list.clone());
                Box::pin(async move {
                    let resource = context.panel.resource::<M, A>(&slug)?;
                    resource.authorize_view_any(access).await?;
                    if arguments.reorder.is_some() {
                        arguments.check_reorder_access(
                            resource.reorder_authorization_response(access).await?,
                        )?;
                    }
                    let (query, source, mode) = table
                        .resource_source(resource, context, access, arguments, list.as_deref())
                        .await?;
                    if let Some((key, _)) = source.tab {
                        arguments.tab = Some(Value::String(key.to_owned()));
                    }
                    table
                        .load(context, query, arguments, access, Some(source), mode)
                        .await
                })
            }),
        });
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
    pub(crate) fn resource_tabs(mut self, slug: &str, tabs: ListTabs) -> Self {
        self.component.resource_reads = tabs
            .items
            .iter()
            .map(|(_, tab)| (slug.to_owned(), tab.list.clone()))
            .collect();
        self.tabs = Some(tabs);
        self
    }

    #[cfg(feature = "database")]
    fn tab_badges<'a, M: Model + Serialize>(
        &'a self,
        context: &'a Context,
    ) -> BoxFuture<'a, Map<String, Value>>
    where
        A: Send + Sync + 'static,
    {
        Box::pin(async move {
            let caller = self.caller(context).await?;
            let resource = self.resource::<M>(context)?;
            if let Some(resource) = resource {
                resource.authorize_view_any(&caller).await?;
            }
            let mut badges = Map::new();
            for item @ (key, tab) in self.tabs.as_ref().or_abort(404)?.items.iter() {
                if !tab.has_badge(context).await? {
                    continue;
                }
                let query = if let Some(resource) = resource {
                    resource
                        .list_query(
                            &caller,
                            resource.list_layers(tab.list.as_deref())?,
                            PaginationMode::Default,
                            context,
                            Some(item),
                        )
                        .await?
                        .0
                } else {
                    let mut arguments = Arguments {
                        tab: Some(key.clone().into()),
                        ..Arguments::default()
                    };
                    self.query_source::<M>(context, &caller, &mut arguments)
                        .await?
                        .0
                };
                let layers = self.layers(self.named.as_deref());
                let (query, links) = self.relationship_query(layers.table_query(&caller, query));
                let keys = query
                    .unordered()
                    .select_column(M::META.key.expr())
                    .distinct();
                let count = match links {
                    Some(links) => links.filter(M::META.key.expr().is_in(keys)).count().await?,
                    None => keys.count().await?,
                };
                badges.insert(key.clone(), Value::String(count.to_string()));
            }
            Ok(badges)
        })
    }

    /// Every record the page's table lists for the browser's last accepted `input`, or for
    /// the state it first renders with, on every page and unordered.
    #[cfg(feature = "database")]
    fn page_query<'a, M: Model + Serialize>(
        &'a self,
        context: &'a Context,
        input: Option<Value>,
        (model, name): (TypeId, &'static str),
    ) -> BoxFuture<'a, Box<dyn Any + Send>>
    where
        A: Send + Sync + 'static,
    {
        Box::pin(async move {
            if model != TypeId::of::<M>() {
                return Err(laravel::Error::msg(format!(
                    "The page table lists [{}] records, not [{name}].",
                    M::META.name
                )));
            }
            let key = context.component_key.as_deref().unwrap_or_default();
            let input = match input {
                Some(Value::Object(input)) => input,
                Some(_) => return Err(invalid_selection_input(&format!("pageTables.{key}"))),
                None => {
                    if self.persist_filters_in_session.resolve(context).await?
                        && let Ok(session) = context.request().session()
                        && let Some(filters) = session
                            .get::<Map<String, Value>>(&self.session_key(context, "filters").await?)
                    {
                        let input =
                            Map::from_iter([("filters".to_owned(), Value::Object(filters))]);
                        match self.filtered_page_query::<M>(context, input).await {
                            // The table forgets filters that no longer validate, so read what it shows instead.
                            Err(error) if error.downcast_ref::<InvalidInput>().is_some() => {}
                            result => return result,
                        }
                    }
                    Map::new()
                }
            };
            self.filtered_page_query::<M>(context, input).await
        })
    }

    #[cfg(feature = "database")]
    async fn filtered_page_query<M: Model + Serialize>(
        &self,
        context: &Context,
        mut input: Map<String, Value>,
    ) -> laravel::Result<Box<dyn Any + Send>>
    where
        A: Send + Sync + 'static,
    {
        let key = context.component_key.as_deref().unwrap_or_default();
        input.retain(|name, _| {
            matches!(
                name.as_str(),
                "tab" | "filters" | "search" | "columnSearches"
            )
        });
        let mut arguments: Arguments = serde_json::from_value(Value::Object(input.clone()))
            .map_err(|_| invalid_selection_input(&format!("pageTables.{key}")))?;
        let context = &context.with_arguments(input);
        let caller = self.caller(context).await?;
        let resource = self.resource::<M>(context)?;
        let (query, ..) = self
            .filtered_query(resource, context, &caller, &mut arguments)
            .await
            .map_err(|error| {
                if let Some(InvalidSelection(field)) = error.downcast_ref::<InvalidSelection>() {
                    return invalid_selection_input(&format!("pageTables.{key}.{field}"));
                }
                // The table reports its own arguments, which this state replaces.
                if let Some(invalid) = error.downcast_ref::<InvalidInput>() {
                    let mut replaced = InvalidInput::new();
                    for (field, messages) in invalid.errors() {
                        let field = field.strip_prefix("arguments").map_or_else(
                            || field.clone(),
                            |rest| format!("pageTables.{key}{rest}"),
                        );
                        for message in messages {
                            replaced.add(field.clone(), message.clone());
                        }
                    }
                    return replaced.into();
                }
                error
            })?;
        Ok(Box::new(query.query))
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

    fn default_empty_state_heading(&self) -> Prop<String> {
        match &self.plural_model_label {
            Some(label) => Prop::translated_with(
                "filament-tables::table.empty.heading",
                vec![("model", label.clone())],
            ),
            None => Prop::from(|_: Context| async {
                Ok(crate::localization::replace(
                    "filament-tables::table.empty.heading",
                    &[(
                        "model",
                        crate::localization::get(
                            "filament-tables::table.default_plural_model_label",
                        ),
                    )],
                ))
            }),
        }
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

    pub(crate) async fn restrict_columns(
        &self,
        context: &Context,
        list: &mut ResolvedList<A>,
    ) -> laravel::Result<()> {
        if self.layout.is_empty() {
            return Ok(());
        }
        // Export and action requests also resolve visibility without rendering the table.
        let mut here = context.clone();
        let display = Display::new(self, false);
        here.columns_layout = Some(display.explicit);
        for (index, reason) in Layout::hidden_columns(&self.layout, &display.cells, &here).await? {
            let name = self.columns[index].cell.name.name;
            // Visibility limits user controls, not authorized inputs or the server's default sort.
            list.sortable.remove(name);
            list.hidden_columns.insert(name);
            if display.explicit && matches!(reason, Hidden::Conditional) {
                list.row_only_columns.insert(name);
            }
        }
        Ok(())
    }

    async fn standalone_list(
        &self,
        context: &Context,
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
        list.reject_relationship_filters()?;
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
        for allowed in layers.sorts() {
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

        // Searches, filters and sorts can target a column by name alone.
        for column in &self.columns {
            if !layers.selects(column.cell.name.name) || !column.cell.can_view_column().await? {
                fields.remove(column.cell.name.name);
                list.deny_column(column);
            }
        }
        self.restrict_columns(context, &mut list).await?;
        list.filters.retain(|filter| {
            filter
                .comparison()
                .is_none_or(|filter| fields.contains(filter.attribute_name()))
        });
        if arguments
            .sort
            .as_ref()
            .is_some_and(|name| !list.sortable.contains(name.as_str()))
        {
            return Err(invalid_selection("sort"));
        }
        list.retain_viewable_filters(access, |target| Ok(fields.contains(target.name)), |_| None)
            .await?;
        list.fields = Some(fields);
        Ok(list)
    }

    async fn caller<'a>(&self, context: &'a Context) -> laravel::Result<Caller<'a, A>>
    where
        A: 'static,
    {
        match self.access {
            Some(resolve) => resolve(context).await,
            None => Ok(Caller::Borrowed(
                (context as &dyn Any).downcast_ref::<A>().ok_or_else(|| {
                    laravel::Error::msg("a table for another caller type comes from a resource")
                })?,
            )),
        }
    }

    fn record_action_schema(self: &Arc<Self>) -> Option<Arc<RecordActionSchema>>
    where
        A: Send + Sync + 'static,
    {
        let (cell_columns, cell_actions): (Vec<_>, Vec<_>) = self
            .columns
            .iter()
            .enumerate()
            .filter_map(|(index, column)| {
                Some((index, column.cell.click.as_ref()?.action.clone()?))
            })
            .unzip();
        if self.record_actions.is_empty() && cell_actions.is_empty() {
            return None;
        }
        let mut schema = self.record_actions.schema.clone();
        let record_actions = schema.components.len();
        Arc::make_mut(&mut schema.components).extend(cell_actions);
        let source = Arc::clone(self);
        Some(Arc::new(RecordActionSchema {
            schema,
            record_actions,
            cell_columns,
            row: Prop::from(move |context: Context| {
                let table = Arc::clone(&source);
                async move {
                    let request = context.record_action.as_ref().expect("row action request");
                    let arguments: Arguments = serde_json::from_value(request.selection.clone())
                        .map_err(|_| invalid_selection_input("arguments"))?;
                    arguments.direction().map_err(selection_error)?;
                    table
                        .resolve_row(context, arguments)
                        .await
                        .map_err(selection_error)
                }
            }),
        }))
    }

    fn has_cell_actions(&self) -> bool {
        self.columns.iter().any(|column| {
            column
                .cell
                .click
                .as_ref()
                .is_some_and(|click| click.action.is_some())
        })
    }

    /// Whether a cell URL needs its row's subject, as a relationship table's row URLs do.
    fn cell_urls_need_subjects(&self) -> bool {
        #[cfg(feature = "database")]
        if self.relationship.is_some() {
            return self.columns.iter().any(|column| {
                column
                    .cell
                    .click
                    .as_ref()
                    .is_some_and(|click| click.url.is_some())
            });
        }
        false
    }

    async fn initial_read(&self, context: Context) -> laravel::Result<Props>
    where
        A: Send + Sync + 'static,
    {
        if self.persist_filters_in_session.resolve(&context).await?
            && let Ok(session) = context.request().session()
        {
            let key = self.session_key(&context, "filters").await?;
            if let Some(filters) = session.get::<Map<String, Value>>(&key) {
                let input = Arguments {
                    filters: Some(filters),
                    ..Arguments::default()
                };
                match self.read(context.clone(), input).await {
                    Err(error)
                        if error
                            .downcast_ref::<InvalidSelection>()
                            .is_some_and(|field| field.0.starts_with("filters"))
                            || error.downcast_ref::<InvalidInput>().is_some_and(|invalid| {
                                invalid
                                    .errors()
                                    .keys()
                                    .all(|field| field.starts_with("arguments.filters"))
                            }) =>
                    {
                        session.forget(&key);
                    }
                    result => return result,
                }
            }
        }
        self.read(context, Arguments::default()).await
    }

    async fn get_records(
        &self,
        context: Context,
        arguments: Arguments,
    ) -> laravel::Result<Map<String, Value>>
    where
        A: Send + Sync + 'static,
    {
        arguments.direction()?;
        let props = self.read(context.clone(), arguments).await?;
        if self.persist_filters_in_session.resolve(&context).await?
            && let Ok(session) = context.request().session()
        {
            let key = self.session_key(&context, "filters").await?;
            session.put(&key, &props.values["appliedFilters"]);
        }
        Ok(props.values)
    }

    async fn read(&self, mut context: Context, mut arguments: Arguments) -> laravel::Result<Props>
    where
        A: Send + Sync + 'static,
    {
        context.columns_layout = Some(self.has_columns_layout());
        let context = &context;
        let caller = self.caller(context).await?;
        arguments.rendering = true;
        arguments.key = None;
        let selection = self.select(context, &caller, &mut arguments).await?;
        arguments.selected(&selection)?;
        let trigger = if arguments.reorder.is_some() {
            self.reordering
                .trigger(context, arguments.reordering)
                .await?
        } else {
            None
        };
        let token = arguments.reorder_token.take();
        let Value::Object(mut props) = Box::pin(
            Display::new(self, arguments.active_reordering().is_some())
                .render(context, &caller, arguments, selection),
        )
        .await?
        else {
            unreachable!("table props are an object")
        };
        if let Some(token) = token {
            props.insert("reordering".to_owned(), true.into());
            props.insert("reorderToken".to_owned(), token.into());
        }
        if let Some(trigger) = trigger {
            props.insert("reorderRecordsTriggerAction".to_owned(), json!(trigger));
        }
        self.header.props(context, Props::from(props)).await
    }

    async fn open_record(
        &self,
        context: &Context,
        mut arguments: Arguments,
    ) -> laravel::Result<Value>
    where
        A: Send + Sync + 'static,
    {
        if arguments.key.as_deref().is_none_or(str::is_empty) {
            return Err(laravel::abort(404));
        }
        arguments.direction()?;
        if arguments.column.is_some() {
            return self.open_cell_url(context, arguments).await;
        }
        arguments.opening_url = true;
        #[cfg(feature = "database")]
        {
            arguments.opening = true;
        }
        let caller = self.caller(context).await?;
        let mut selection = self.select(context, &caller, &mut arguments).await?;
        #[cfg(feature = "database")]
        if let Some(url) = selection.view_url {
            return Ok(Value::String(url));
        }
        let index = arguments.selected(&selection)?.or_abort(404)?;
        if selection.scoped_record_url && !selection.has_record_url(index) {
            return Err(laravel::abort(404));
        }
        Display::new(self, false)
            .open(context, selection.records.rows.swap_remove(index))
            .await
    }

    /// Resolves a cell's URL when it is clicked, after checking that the row and column are
    /// still shown.
    async fn open_cell_url(
        &self,
        context: &Context,
        mut arguments: Arguments,
    ) -> laravel::Result<Value>
    where
        A: Send + Sync + 'static,
    {
        let name = arguments.column.as_ref().and_then(Value::as_str);
        let column = self
            .columns
            .iter()
            .position(|column| {
                Some(column.cell.name.name) == name
                    && column
                        .cell
                        .click
                        .as_ref()
                        .is_some_and(|click| click.url.is_some())
            })
            .or_abort(404)?;
        if arguments.reordering {
            return Err(laravel::abort(404));
        }
        arguments.opening_url = true;
        #[cfg(feature = "database")]
        {
            arguments.opening = true;
        }
        // The read uses the current layout. Only getRecords may apply new preferences.
        arguments.rendering = true;
        arguments.column_manager = None;

        let mut context = context.clone();
        context.columns_layout = Some(self.has_columns_layout());
        let context = &context;
        let caller = self.caller(context).await?;
        let selection = self.select(context, &caller, &mut arguments).await?;
        let index = arguments.selected(&selection)?.or_abort(404)?;
        let display = Display::new(self, false);
        if !selection.manager.visible.contains(&column)
            || display
                .hidden_columns(context, &selection, index)
                .await?
                .contains_key(&column)
            || (self.cell_urls_need_subjects() && !selection.has_subject(index))
        {
            return Err(laravel::abort(404));
        }
        match display
            .cell_targets(context, &selection, index, &[column])
            .await?
            .pop()
        {
            Some((_, CellTarget::Url { url, .. })) => Ok(Value::String(url)),
            _ => Err(laravel::abort(404)),
        }
    }

    /// Renders one row, even from another page, so a dialog link can open its action.
    async fn get_record(
        &self,
        mut context: Context,
        request: Map<String, Value>,
    ) -> laravel::Result<Value>
    where
        A: Send + Sync + 'static,
    {
        request.get("key").and_then(Value::as_str).or_abort(404)?;
        let mut arguments: Arguments = serde_json::from_value(Value::Object(request))
            .map_err(|_| invalid_selection_input("arguments"))?;
        arguments.direction()?;
        #[cfg(feature = "database")]
        {
            arguments.opening = true;
        }
        arguments.reordering = false;
        // Only getRecords may apply new display preferences.
        arguments.rendering = true;
        arguments.column_manager = None;

        context.columns_layout = Some(self.has_columns_layout());
        let context = &context;
        let caller = self.caller(context).await?;
        let selection = self.select(context, &caller, &mut arguments).await?;
        if let Some(index) = arguments.selected(&selection)?
            && let Some(row) = selection.row(index)
        {
            let record = Display::new(self, false)
                .render_record(context, &selection, index, Some(row), None)
                .await?;
            return Ok(json!({"record": record}));
        }
        Ok(json!({"record": null}))
    }

    /// Resolves a row for an action, with the columns whose cell actions the row shows.
    async fn resolve_row(
        &self,
        mut context: Context,
        mut arguments: Arguments,
    ) -> laravel::Result<ActionRow>
    where
        A: Send + Sync + 'static,
    {
        #[cfg(feature = "database")]
        {
            arguments.opening = true;
        }
        let cell_actions = !arguments.reordering && self.has_cell_actions();
        if cell_actions {
            // The read uses the current layout. Only getRecords may apply new preferences.
            arguments.rendering = true;
            arguments.column_manager = None;
            context.columns_layout = Some(self.has_columns_layout());
        }
        let context = &context;
        let caller = self.caller(context).await?;
        let selection = self.select(context, &caller, &mut arguments).await?;
        let index = arguments.selected(&selection)?;
        let visible = selection.manager.visible.iter().copied().filter(|&column| {
            self.columns[column]
                .cell
                .click
                .as_ref()
                .is_some_and(|click| click.action.is_some())
        });
        let cell_columns = match index {
            Some(index) if cell_actions => {
                let display = Display::new(self, false);
                let hidden = display.hidden_columns(context, &selection, index).await?;
                let shown: Vec<_> = visible
                    .filter(|column| !hidden.contains_key(column))
                    .collect();
                display
                    .cell_targets(context, &selection, index, &shown)
                    .await?
                    .into_iter()
                    .filter_map(|(column, target)| {
                        matches!(target, CellTarget::Action).then_some(column)
                    })
                    .collect()
            }
            // A removed row can still report its action's result, so its cells keep their actions.
            None if cell_actions => visible.collect(),
            _ => Vec::new(),
        };
        Ok(ActionRow {
            subject: index
                .and_then(|index| selection.row(index))
                .map(|row| row.subject),
            cell_columns,
        })
    }

    fn has_editable_columns(&self) -> bool {
        self.columns.iter().any(|column| column.cell.is_editable())
    }

    fn register_get_record(self: &Arc<Self>, component: &mut CustomComponent)
    where
        A: Send + Sync + 'static,
    {
        if self.record_actions.is_empty() && !self.has_cell_actions() {
            return;
        }
        let source = Arc::clone(self);
        let method = Method::new(move |context, arguments| {
            let table = Arc::clone(&source);
            async move {
                table
                    .get_record(context, arguments)
                    .await
                    .map_err(selection_error)
            }
        });
        component.methods.insert("getRecord".to_owned(), method);
    }

    fn register_methods(self: &Arc<Self>, component: &mut CustomComponent)
    where
        A: Send + Sync + 'static,
    {
        #[cfg(feature = "database")]
        if self.tabs.is_some()
            && let Some(model) = self.query.as_ref().and_then(|query| query.model.as_ref())
        {
            let badges = model.badges;
            let source = Arc::clone(self);
            component.methods.insert(
                "getTabBadges".to_owned(),
                Method::new(move |context: Context, _: Value| {
                    let table = Arc::clone(&source);
                    async move { badges(&table, &context).await }
                }),
            );
        }
        let filter_options = Arc::clone(self);
        component.methods.insert(
            "searchTableFilterOptions".to_owned(),
            Method::new(move |context: Context, request: FilterOptionsRequest| {
                let table = Arc::clone(&filter_options);
                async move { table.search_filter_options(context, request).await }
            }),
        );
        if self.read_only {
            return;
        }
        if self.reordering.column.is_some() {
            let source = Arc::clone(self);
            let mut reorder = Method::new(move |context, arguments| {
                let table = Arc::clone(&source);
                async move {
                    table
                        .reorder_table(&context, arguments)
                        .await
                        .map_err(selection_error)
                }
            });
            reorder.mode = MethodMode::Isolated;
            component.methods.insert("reorderTable".to_owned(), reorder);
        }
        if self.has_editable_columns() {
            let source = Arc::clone(self);
            let mut edit = Method::new(move |context, arguments| {
                let table = Arc::clone(&source);
                async move {
                    table
                        .update_column(context, arguments)
                        .await
                        .map_err(selection_error)
                }
            });
            edit.mode = MethodMode::Isolated;
            component
                .methods
                .insert("updateTableColumnState".to_owned(), edit);
        }
        if self.columns.iter().any(|column| {
            column
                .cell
                .editable
                .as_ref()
                .is_some_and(|edit| edit.searches_options())
        }) {
            let source = Arc::clone(self);
            let search = Method::new(move |context, arguments| {
                let table = Arc::clone(&source);
                async move {
                    table
                        .search_column_options(context, arguments)
                        .await
                        .map_err(selection_error)
                }
            });
            component
                .methods
                .insert("searchTableColumnOptions".to_owned(), search);
        }
    }

    async fn update_column(
        &self,
        mut context: Context,
        mut request: Map<String, Value>,
    ) -> laravel::Result<Value>
    where
        A: Send + Sync + 'static,
    {
        let input = request.remove("input").or_abort(404)?;
        let (column, mut arguments) = self.editable_request(request)?;
        context.columns_layout = Some(self.has_columns_layout());
        let context = &context;
        let caller = self.caller(context).await?;
        let (cell, edit, row, here) = self
            .editable_row(context, &caller, column, &mut arguments)
            .await?;
        edit.access(cell, &here, &row).await?.authorize()?;
        edit.save(cell, &here, row, input).await?;

        let result = self
            .refresh_record(context, &caller, arguments)
            .await
            .map_err(after_save_error)?;
        #[cfg(feature = "database")]
        if self.uses_link_keys() {
            let mut result = result;
            result["reload"] = true.into();
            return Ok(result);
        }
        Ok(result)
    }

    async fn search_column_options(
        &self,
        mut context: Context,
        mut request: Map<String, Value>,
    ) -> laravel::Result<Value>
    where
        A: Send + Sync + 'static,
    {
        let options = request.remove("arguments");
        let (column, mut arguments) = self.editable_request(request)?;
        context.columns_layout = Some(self.has_columns_layout());
        let context = &context;
        let caller = self.caller(context).await?;
        let (cell, edit, row, here) = self
            .editable_row(context, &caller, column, &mut arguments)
            .await?;
        // The row's checks come first, as on save.
        row.authorize_edit()?;
        let Some(Value::Object(options)) = options else {
            return Err(laravel::abort(404));
        };
        edit.access(cell, &here, &row).await?.authorize()?;
        edit.search_options(cell, &here, &row, options).await
    }

    /// The editable column that `column` names and the read for the row that `key` names.
    fn editable_request(&self, request: Map<String, Value>) -> laravel::Result<(usize, Arguments)> {
        if request.contains_key("selection") {
            return Err(laravel::abort(404));
        }
        let name = request
            .get("column")
            .and_then(Value::as_str)
            .or_abort(404)?;
        let column = self
            .columns
            .iter()
            .position(|column| column.cell.name.name == name)
            .or_abort(404)?;
        self.columns[column].cell.editable.as_ref().or_abort(404)?;
        request.get("key").and_then(Value::as_str).or_abort(404)?;
        let mut arguments: Arguments = serde_json::from_value(Value::Object(request))
            .map_err(|_| invalid_selection_input("arguments"))?;
        arguments.direction()?;
        arguments.edit = Some(ColumnEdit::Save);
        // Both reads use the current layout. Only getRecords may apply new preferences.
        arguments.rendering = true;
        arguments.column_manager = None;
        Ok((column, arguments))
    }

    /// The editable cell of `column` in the row that `arguments` keys, in the context of the row's
    /// subject, when the user may read it.
    async fn editable_row(
        &self,
        context: &Context,
        caller: &A,
        column: usize,
        arguments: &mut Arguments,
    ) -> laravel::Result<(&Cell, &EditableColumn, Row, Context)> {
        let cell = &self.columns[column].cell;
        let edit = cell.editable.as_ref().or_abort(404)?;
        let selection = self.select(context, caller, arguments).await?;
        if !selection.manager.visible.contains(&column) {
            return Err(laravel::abort(404));
        }
        let index = arguments.selected(&selection)?.or_abort(404)?;
        if !self.layout.is_empty() {
            let here = selection.layout_context(context, index, None);
            let hidden =
                Layout::hidden_columns(&self.layout, &Display::new(self, false).cells, &here)
                    .await?;
            if hidden.contains_key(&column) {
                return Err(laravel::abort(404));
            }
        }
        let row = selection.row(index).or_abort(404)?;
        let here = row.subject.context(context, "cell").await?;
        let (here, _) = selection
            .editable_cell(&here, index, cell, edit)
            .await?
            .or_abort(404)?;
        Ok((cell, edit, row, here))
    }

    /// Searches or pages the options of a relationship filter that the caller's list offers.
    async fn search_filter_options(
        &self,
        context: Context,
        request: FilterOptionsRequest,
    ) -> laravel::Result<Value>
    where
        A: Send + Sync + 'static,
    {
        if !matches!(request.method.as_str(), "search" | "optionsPage") {
            return Err(laravel::abort(404));
        }
        let caller = self.caller(&context).await?;
        let mut arguments = Arguments {
            controls_only: true,
            ..Arguments::default()
        };
        let selection = self.select(&context, &caller, &mut arguments).await?;
        let mut select = selection
            .list
            .filters
            .iter()
            .find_map(|filter| match filter {
                BaseFilter::Select(SelectFilter(filter))
                    if filter.name() == request.filter && filter.is_relationship() =>
                {
                    Some(filter.select_field())
                }
                _ => None,
            })
            .or_abort(404)?;
        select.configure();
        let method = select.methods().remove(&request.method).or_abort(404)?;
        Ok(method
            .call(context.for_filters(), request.arguments)
            .await?
            .result)
    }

    async fn refresh_record(
        &self,
        context: &Context,
        access: &A,
        mut arguments: Arguments,
    ) -> laravel::Result<Value> {
        arguments.edit = Some(ColumnEdit::Refresh);
        let selection = self.select(context, access, &mut arguments).await?;
        if let Some(index) = arguments.selected(&selection)?
            && let Some(row) = selection.row(index)
        {
            let display = Display::new(self, arguments.active_reordering().is_some());
            let columns: Vec<_> = selection
                .manager
                .visible
                .iter()
                .map(|&index| display.cells[index].name.name)
                .collect();
            let record = display
                .render_record(context, &selection, index, Some(row), None)
                .await?;
            return Ok(json!({"columns": columns, "record": record}));
        }
        Ok(json!({"record": null}))
    }

    async fn standalone_options(
        &self,
        context: &Context,
        access: &A,
        arguments: &mut Arguments,
    ) -> laravel::Result<(ResolvedList<A>, ListOptions, CursorScope)> {
        arguments.check_position_view(self).await?;
        let mut list = self.standalone_list(context, access, arguments).await?;
        if let Some(reorder) = &mut arguments.reorder {
            if self.reordering.save.is_none() {
                return Err(missing_reorder_action());
            }
            reorder.paginated &= !list.sizes.is_empty();
        }
        let mode = if list.sizes.is_empty() {
            PaginationMode::Default
        } else {
            self.layers(self.named.as_deref()).pagination_mode(access)
        };
        let mode = arguments.reorder_mode(mode)?;
        if mode == PaginationMode::Cursor {
            list.restrict_cursor_sorts(arguments.sort.as_deref(), |_| false)?;
        }
        let defaults = arguments.filter_defaults()?;
        list.resolve_filters(access, arguments.take_filters(), context, true, &defaults)
            .await?;
        list.search = self
            .resolve_search(access, None, &list.denied_columns, &list.hidden_columns)
            .await?;
        list.search.resolve(
            access,
            arguments.search()?,
            &column_searches(arguments.column_searches.as_ref())?,
        )?;
        let (sort, direction) = match &arguments.sort {
            Some(name) => (Some(name.clone()), arguments.direction()?),
            None => (list.sort.map(|sort| sort.name.to_owned()), list.direction),
        };
        let mut options = ListOptions::new(
            &list.search,
            list.described_values(),
            sort,
            direction,
            mode,
            arguments.page,
            list.size,
        );
        if let Some(reorder) = arguments.active_reordering() {
            options.is_reordering = true;
            options.sort = Some(reorder.column.name.to_owned());
            options.direction = reorder.direction;
            if !reorder.paginated {
                list.sizes = Arc::default();
            }
        } else {
            self.provider_grouping(access, &mut list, arguments, &mut options)?;
        }
        options.is_paginated = !list.sizes.is_empty();
        let source = json!([
            "table",
            context.request().uri().path(),
            context.surface_path.as_ref(),
            context.component_key.as_deref()
        ]);
        let scope = options
            .resolve_cursor(context, source, arguments.cursor.as_deref())
            .await?;
        Ok((list, options, scope))
    }

    #[expect(
        clippy::too_many_lines,
        reason = "the read resolves records, summaries and props in order"
    )]
    async fn select(
        &self,
        context: &Context,
        access: &A,
        arguments: &mut Arguments,
    ) -> laravel::Result<Selection<A>> {
        self.reordering.resolve(context, access, arguments).await?;
        #[cfg(feature = "database")]
        if let Some(query) = &self.query {
            return (query.load)(self, context, access, arguments).await;
        }
        let load = self
            .records
            .as_ref()
            .ok_or_else(|| laravel::Error::msg("a standalone table needs records"))?;
        self.check_groups_only_records(context).await?;
        let (list, mut options, scope) =
            self.standalone_options(context, access, arguments).await?;
        let mode = options.pagination_mode;
        let manager = ColumnManager::resolve(context, self, &list, arguments).await?;
        let controls_only = arguments.controls_only;
        #[cfg(feature = "database")]
        let picker = arguments.picker.take();
        let fetch = async |options: ListOptions| {
            if controls_only {
                return Ok(Vec::new().into());
            }
            let expected = (options.page, options.per_page);
            let reordering = options.is_reordering;
            #[cfg(feature = "database")]
            let mut records = match &picker {
                Some(picker) => {
                    picker
                        .provider_page(
                            context,
                            load,
                            options,
                            self.selectable_check(),
                            &list.denied_columns,
                            None,
                        )
                        .await?
                }
                None => load(context.clone(), options).await?,
            };
            #[cfg(not(feature = "database"))]
            let mut records = load(context.clone(), options).await?;
            if reordering && records.returned_page.is_some_and(|page| page != expected) {
                return Err(laravel::abort(409));
            }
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
            records = fetch(options.clone()).await?;
        }
        if let Some(reorder) = arguments.active_reordering() {
            let column = reorder.column.name;
            let slots = records
                .rows
                .iter()
                .map(|record| record.attributes.get(column).cloned().unwrap_or_default())
                .collect();
            let rows = records
                .rows
                .iter()
                .map(|record| (record.key.clone(), record.read_identifier.clone()))
                .collect();
            let window = self.capture(context, arguments, &list, rows, slots).await?;
            if arguments.movement.is_some() {
                arguments.authorize_positions(&records.rows).await?;
            }
            if let Some(window) = window {
                if let Some(pagination) = &records.pagination {
                    if arguments.page > 1 {
                        options.page = arguments.page - 1;
                        let previous = fetch(options.clone()).await?;
                        window.check_neighbor(previous.rows.last(), column)?;
                    }
                    if pagination.has_more(arguments.page, list.size) {
                        options.page = arguments.page.checked_add(1).or_abort(409)?;
                        let next = fetch(options.clone()).await?;
                        window.check_neighbor(next.rows.first(), column)?;
                    }
                }
                self.reordering
                    .save(context, &window, || async { Err(missing_reorder_action()) })
                    .await?;
            }
        }
        #[cfg(feature = "database")]
        {
            arguments.picker = picker;
        }
        for name in &list.denied_columns {
            for record in &mut records.rows {
                record.attributes.remove(*name);
            }
        }
        self.describe_groups(access, &list, &mut records.rows)
            .await?;
        #[cfg(feature = "database")]
        let picking = arguments.picker.is_some();
        #[cfg(not(feature = "database"))]
        let picking = false;
        // Pickers list choices, which have no summaries.
        let summaries = if !arguments.rendering
            || controls_only
            || picking
            || arguments.opening_url
            || arguments.active_reordering().is_some()
        {
            Map::new()
        } else {
            let visible: Vec<_> = manager
                .visible
                .iter()
                .map(|&index| self.columns[index].cell.name.name)
                .collect();
            self.summarize_supplied(
                context,
                access,
                &visible,
                &records.rows,
                records.pagination.as_ref(),
                &options,
            )
            .await?
        };
        // The provider supplied every field, so `requires()` only keeps its fields for the cell.
        let mut inputs = BTreeMap::new();
        for &index in &manager.visible {
            let cell = &self.columns[index].cell;
            if let Some(requirements) = &cell.requirements {
                inputs.insert(cell.name.name, requirements.resolve(context).await?);
            }
        }
        Ok(Selection {
            inputs,
            summaries,
            ..Selection::new(records, list, manager)
        })
    }

    #[cfg(feature = "database")]
    #[expect(
        clippy::too_many_lines,
        reason = "the page reads its records, groups and summaries in order"
    )]
    async fn selected_records<M: Model + Serialize>(
        &self,
        context: &Context,
        mut source: Builder<M>,
        arguments: &mut Arguments,
        access: &A,
        resource: Option<DisplaySource<'_, M, A>>,
        mode: PaginationMode,
    ) -> laravel::Result<SelectedRecords<M, A>>
    where
        A: Sync + 'static,
    {
        let tab = self.tab(arguments, context)?;
        let named = if tab.is_some() {
            resource.as_ref().and_then(|source| source.named)
        } else {
            self.named.as_deref()
        };
        let layers = self.layers(named);
        let mode = arguments.reorder_mode(mode)?;
        let mut plan = DisplayPlan::new(context, resource.as_ref(), access, self, &layers).await?;
        let (mut page, mut cursor) = (arguments.page, arguments.cursor.clone());
        // A dialog link can name a row on any page of the filtered list.
        let mut link_key = None;
        if let Some(key) = arguments.linked_key()
            && self.relationship_links().is_some()
        {
            link_key = key.parse::<u64>().ok();
            (page, cursor) = (1, None);
        } else if let Some(key) = arguments.linked_key().and_then(record_key::<M>) {
            source = source.filter(M::META.key.expr().eq(key));
            (page, cursor) = (1, None);
        }
        let paginate = |page, cursor: Option<&str>| -> laravel::Result<_> {
            let mut query = Paginate::new(
                ListSource::Query {
                    table: self,
                    resource: resource.as_ref().map(|source| source.resource),
                    query: Box::new(source.clone()),
                    named,
                    tab,
                },
                access,
            )
            .with_context(context)
            .with_mode(mode)
            .with_reordering(arguments.active_reordering())
            .page(page);
            if let Some(cursor) = cursor {
                query = query.cursor(cursor);
            }
            if let Some(size) = arguments.per_page {
                query = query.per_page(size);
            }
            arguments.apply(query)
        };

        let read = paginate(page, cursor.as_deref())?;
        let mut prepared = read.prepare_page(Some(&plan)).await?;
        if let Some(key) = link_key {
            // The link join belongs to the final list query, not the child model scope.
            prepared.query = prepared
                .query
                .filter(db::col("filament_links.link_key").eq(key));
        }
        let manager = ColumnManager::resolve(context, self, &prepared.list, arguments).await?;
        if arguments.rendering && !arguments.controls_only {
            plan.project_columns(
                resource.as_ref(),
                access,
                &layers,
                &Display::new(self, false).cells,
                &manager.visible,
                !self.layout.is_empty()
                    || self.record_styles.reads_records()
                    || ((context.table_has_bulk_actions || arguments.picker.is_some())
                        && self.selection.check.is_some()),
            )
            .await?;
        }
        if mode == PaginationMode::Cursor && self.is_groups_only(context).await? {
            return Err(laravel::Error::msg(
                "groups-only tables need numbered or simple pagination",
            ));
        }
        // Pickers list choices, which have no summaries.
        let summaries = if arguments.rendering
            && !arguments.controls_only
            && !arguments.opening_url
            // A linked record is one row, so it has no summaries.
            && arguments.linked_key().is_none()
            && arguments.picker.is_none()
            && arguments.active_reordering().is_none()
        {
            let display = SummaryDisplay {
                plan: &plan,
                columns: &self.columns,
                visible: manager
                    .visible
                    .iter()
                    .map(|&index| self.columns[index].cell.name.name)
                    .collect(),
            };
            read.list_summaries(&prepared, Some(&display), None).await?
        } else {
            None
        };
        let conditions = read.summary_scopes(mode)?;
        if let Some(summaries) = &summaries
            && summaries.can_summarize_groups()
            && self.is_groups_only(context).await?
        {
            let props = self
                .summarize_groups_only(
                    access,
                    summaries,
                    conditions.1,
                    &prepared,
                    &plan,
                    &paginate,
                    arguments,
                )
                .await?;
            let (props, total) = props;
            return Ok(SelectedRecords {
                page: RecordPage::empty(
                    arguments.page,
                    prepared.list.size,
                    Pagination::Counted(total),
                ),
                query: prepared,
                models: Vec::new(),
                manager,
                inputs: plan.inputs,
                summaries: props,
            });
        }
        let (mut page, mut query, mut models) = read
            .read_prepared(
                prepared,
                Some(&plan),
                arguments.controls_only,
                arguments.picker.as_ref(),
            )
            .await?;
        if let Some(last) =
            arguments.last_page(page.items().is_empty(), page.total(), query.list.size)
        {
            let read = paginate(last, None)?;
            let prepared = read.prepare_page(Some(&plan)).await?;
            (page, query, models) = read
                .read_prepared(prepared, Some(&plan), false, arguments.picker.as_ref())
                .await?;
            arguments.page = last;
            arguments.cursor = None;
        }
        let summaries = match &summaries {
            Some(summaries) => {
                self.summarize_page(access, summaries, conditions, &page, arguments.page, &query)
                    .await?
            }
            None => Map::new(),
        };
        Ok(SelectedRecords {
            page,
            query,
            models,
            manager,
            inputs: plan.inputs,
            summaries,
        })
    }

    /// Reads a page of groups in place of the records. Each group takes its title from one of
    /// its records, read as the table reads records.
    #[cfg(feature = "database")]
    #[expect(
        clippy::too_many_arguments,
        reason = "the groups use the prepared list, its display and its pagination"
    )]
    async fn summarize_groups_only<'a, M: Model + Serialize>(
        &self,
        access: &A,
        summaries: &ListSummaries<'_, M, A>,
        has_all: bool,
        prepared: &ListQuery<M, A>,
        plan: &DisplayPlan<'_, M>,
        paginate: &impl Fn(u64, Option<&str>) -> laravel::Result<Paginate<'a, M, A>>,
        arguments: &Arguments,
    ) -> laravel::Result<(Map<String, Value>, u64)>
    where
        A: Sync + 'static,
    {
        let which = summaries.ids();
        let size = prepared.list.size;
        let window = GroupWindow::Ordered {
            direction: prepared.list.grouping.direction,
            skip: arguments.page.saturating_sub(1).saturating_mul(size),
            take: size,
        };
        let (shown, total) = summaries.groups(&which, window).await?;
        if total == 0 {
            return Ok((Map::new(), 0));
        }
        let mut titles = BTreeMap::new();
        if !shown.is_empty() {
            let read = paginate(1, None)?;
            let representatives = read
                .prepare_page(Some(plan))
                .await?
                .group_representatives(&shown)?;
            let (page, _, _) = read
                .read_prepared(representatives, Some(plan), false, None)
                .await?;
            for record in page.records {
                if let Some(group) = record.group {
                    titles.insert(record.key.to_string(), group.title);
                }
            }
        }
        let rows = shown
            .into_iter()
            .map(|group| {
                let title = titles.remove(&key_text(&group.record)).unwrap_or_default();
                (group, title)
            })
            .collect();
        let all = if has_all {
            Some(summaries.all(&which).await?)
        } else {
            None
        };
        let props = self.summarize_groups(access, summaries, rows, all.as_deref(), total > size)?;
        Ok((props, total))
    }

    #[cfg(feature = "database")]
    #[expect(
        clippy::too_many_lines,
        reason = "the load queries, filters, groups and paginates the records in order"
    )]
    async fn load<M: Model + Serialize>(
        &self,
        context: &Context,
        source: Builder<M>,
        arguments: &mut Arguments,
        access: &A,
        resource: Option<DisplaySource<'_, M, A>>,
        mode: PaginationMode,
    ) -> laravel::Result<Selection<A>>
    where
        A: Sync + 'static,
    {
        let tab = self.tab(arguments, context)?;
        let registered = resource.as_ref().map(|source| source.resource);
        let source = match arguments
            .picker
            .as_ref()
            .and_then(|picker| picker.source.as_ref())
        {
            Some(choices) => choices.restrict(source, mode)?,
            None => source,
        };
        if let Some(reorder) = &mut arguments.reorder {
            reorder.resolve_column(context, registered)?;
            if let Some(resource) = registered {
                let (readable, declared) =
                    Attributes::reorder_attribute(resource, access, reorder.column.name)?;
                arguments.check_reorder_access(readable.into())?;
                arguments.position_attributes.extend(declared);
            }
            arguments.check_position_view(self).await?;
        }
        let mut records = self
            .selected_records(context, source, arguments, access, resource, mode)
            .await?;
        if arguments.active_reordering().is_some() {
            self.reorder_models(
                context,
                access,
                arguments,
                registered,
                &records.query,
                &records.models,
            )
            .await?;
        }
        let picking = arguments.picker.is_some();
        let controls = if let Some(picker) = arguments.picker.take() {
            Some(
                self.model_picker_controls(
                    context,
                    arguments,
                    picker,
                    registered,
                    access,
                    &mut records,
                )
                .await?,
            )
        } else if !arguments.controls_only
            && arguments.key.is_none()
            && arguments.movement.is_none()
            && context.table_has_bulk_actions
        {
            Some(
                self.selection_controls(
                    context,
                    access,
                    arguments,
                    tab,
                    &records.page,
                    &records.query,
                )
                .await?,
            )
        } else {
            None
        };
        let SelectedRecords {
            page,
            query,
            models,
            manager,
            inputs,
            summaries,
        } = records;
        let pivot = match self.relationship_pivot() {
            Some(pivot) if !models.is_empty() => pivot.read(&models, &query.link_keys).await?,
            _ => Vec::new(),
        };
        let showing_rows = !arguments.controls_only && arguments.movement.is_none();
        let interactive = !picking && showing_rows && arguments.active_reordering().is_none();
        let view = if interactive
            && self.url.is_none()
            && self.record_actions.target.is_none()
            && (arguments.rendering || arguments.opening_url)
            // A cell's URL replaces the row's view link.
            && !(arguments.opening_url && arguments.column.is_some())
            && let Some(resource) = registered
            && let Some(page) = context.panel.resource_page(&resource.slug, "view")
            && matches!(page.route_kind, Some(Kind::View(_)))
        {
            Some((resource, page))
        } else {
            None
        };
        let editing = showing_rows
            && !arguments.opening_url
            && (arguments.edit.is_some() || manager.has_visible_editable_columns);
        let actions = interactive && !arguments.opening_url && !self.record_actions.is_empty();
        // A custom URL must respect the related record's view policy even without row actions.
        let scoped_record_url = interactive
            && self.relationship.is_some()
            && registered.is_some()
            && matches!(self.url, Some(RecordUrl::Fixed(_) | RecordUrl::Using(_)));
        // Cell actions render in the row's action tree, and cell URLs keep the related record's
        // view policy.
        let cell_subjects = interactive
            && ((!arguments.opening_url && self.has_cell_actions())
                || self.cell_urls_need_subjects());
        let subjects = if editing || actions || view.is_some() || scoped_record_url || cell_subjects
        {
            Some(
                Row::models(
                    context,
                    models,
                    registered,
                    access,
                    arguments
                        .key
                        .as_deref()
                        .filter(|_| query.link_keys.is_empty()),
                    editing && !picking,
                    (matches!(arguments.edit, Some(ColumnEdit::Refresh))
                        && context.table_has_bulk_actions)
                        .then_some((&query, self.selection.check.as_ref())),
                )
                .await?,
            )
        } else {
            None
        };
        let mut pivot = pivot.into_iter();
        let rows = page
            .records
            .into_iter()
            .map(|record| {
                let mut attributes = record.attributes;
                attributes.extend(pivot.next().unwrap_or_default());
                Record {
                    key: record.key.to_string(),
                    read_identifier: record.read_identifier,
                    attributes,
                    group: record.group,
                }
            })
            .collect();
        let records = Records {
            rows,
            pagination: Some(page.pagination),
            returned_page: None,
        };
        let mut selection = Selection {
            inputs,
            models: subjects,
            scoped_record_url,
            controls,
            summaries,
            link_keys: query.link_keys.iter().map(ToString::to_string).collect(),
            ..Selection::new(records, query.list, manager)
        };
        if let Some((resource, page)) = view {
            selection
                .resolve_view_links(context, resource, access, page, arguments)
                .await?;
        }
        Ok(selection)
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

pub(crate) trait ActionTable: Any + Send + Sync + fmt::Debug {
    #[cfg(feature = "database")]
    fn action_host(&self, owner: Option<&Context>) -> Option<ActionHost>;

    #[cfg(feature = "database")]
    fn selection(&self) -> Option<SelectModels>;

    /// The slug of the resource whose records the table reads.
    #[cfg(feature = "database")]
    fn resource_slug(&self) -> Option<&str>;

    fn read_only(&self) -> bool;

    #[cfg(feature = "database")]
    fn uses_link_keys(&self) -> bool;

    fn filter_trigger(&self) -> Action;

    fn filters<'a>(&'a self, request: &'a TableRequest) -> BoxFuture<'a, Map<String, Value>>;

    /// The query of every record the table lists for `input`, as `Box<Builder<M>>` when the
    /// table's model is `model`.
    #[cfg(feature = "database")]
    fn page_query<'a>(
        &'a self,
        context: &'a Context,
        input: Option<Value>,
        model: (TypeId, &'static str),
    ) -> BoxFuture<'a, Box<dyn Any + Send>>;
}

impl<A: Send + Sync + 'static> ActionTable for Table<A> {
    #[cfg(feature = "database")]
    fn action_host(&self, owner: Option<&Context>) -> Option<ActionHost> {
        Some((self.query.as_ref()?.action_host)(owner))
    }

    #[cfg(feature = "database")]
    fn selection(&self) -> Option<SelectModels> {
        Some(self.query.as_ref()?.model.as_ref()?.selected)
    }

    #[cfg(feature = "database")]
    fn resource_slug(&self) -> Option<&str> {
        self.component
            .resource_reads
            .first()
            .map(|(slug, _)| slug.as_str())
    }

    fn read_only(&self) -> bool {
        self.read_only
    }

    #[cfg(feature = "database")]
    fn page_query<'a>(
        &'a self,
        context: &'a Context,
        input: Option<Value>,
        model: (TypeId, &'static str),
    ) -> BoxFuture<'a, Box<dyn Any + Send>> {
        match self.query.as_ref().and_then(|query| query.model.as_ref()) {
            Some(query) => (query.page_query)(self, context, input, model),
            None => Box::pin(async {
                Err::<Box<dyn Any + Send>, _>(laravel::Error::msg(
                    "Page table queries require a model-backed table.",
                ))
            }),
        }
    }

    #[cfg(feature = "database")]
    fn uses_link_keys(&self) -> bool {
        self.relationship_links().is_some()
    }

    fn filter_trigger(&self) -> Action {
        let action = Action::new("openFilters")
            .label(Prop::translated(
                "filament-tables::table.actions.filter.label",
            ))
            .icon_button()
            .icon("tables::actions.filter")
            .color(Color::Gray);
        match &self.filters_trigger_action {
            Some(customize) => customize(action),
            None => action,
        }
    }

    fn filters<'a>(&'a self, request: &'a TableRequest) -> BoxFuture<'a, Map<String, Value>> {
        Box::pin(async move {
            request.validate_owner()?;
            if request.input.contains_key("selection") {
                return Err(laravel::abort(404));
            }
            let mut arguments: Arguments =
                serde_json::from_value(Value::Object(request.input.clone()))
                    .map_err(|_| invalid_selection_input("arguments"))?;
            arguments.direction().map_err(selection_error)?;
            arguments.controls_only = true;
            let context = request.context.with_arguments(request.input.clone());
            let caller = self.caller(&context).await?;
            let selection = self
                .select(&context, &caller, &mut arguments)
                .await
                .map_err(selection_error)?;
            Ok(selection.list.values)
        })
    }
}

#[derive(Debug)]
pub(crate) struct TableRequest {
    pub(crate) table: Arc<dyn ActionTable>,
    pub(crate) context: Context,
    pub(crate) input: Map<String, Value>,
}

impl TableRequest {
    fn validate_owner(&self) -> laravel::Result<()> {
        if self.input.contains_key("key")
            || self
                .input
                .get("component")
                .and_then(Value::as_str)
                .or_abort(404)?
                != self.context.component_key.as_deref().or_abort(404)?
        {
            return Err(laravel::abort(404));
        }
        Ok(())
    }

    #[cfg(feature = "database")]
    fn owner<A: 'static>(&self) -> laravel::Result<&Table<A>> {
        self.validate_owner()?;
        (&*self.table as &dyn Any).downcast_ref().or_abort(404)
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
        let areas = mem::take(&mut component.slots);
        component.key.get_or_insert_with(|| "table".to_owned());
        component.field_restriction = Some("a table header, footer or empty state");
        component.method_schema = Some(|method, result, slot| {
            if method != "getRecords" {
                return None;
            }
            match slot {
                "emptyState" => result["records"]
                    .as_array()
                    .is_some_and(Vec::is_empty)
                    .then_some("emptyState"),
                _ => Some("layoutSlots"),
            }
        });
        let table = Arc::new(table);
        component.table = Some(table.clone());
        table.register_methods(&mut component);
        table.register_get_record(&mut component);
        component.record_actions = table.record_action_schema();
        component = if let Some(content) = table.fixed_empty_state() {
            component.slot("emptyState", [content])
        } else {
            let table = Arc::clone(&table);
            component.slot("emptyState", move |context: Context| {
                let table = Arc::clone(&table);
                async move { Ok([table.resolve_empty_state(&context).await?]) }
            })
        };
        for (name, actions) in [
            ("headerActions", &table.header.actions),
            ("toolbarActions", &table.header.toolbar),
        ] {
            if !actions.is_empty() {
                component = component.slot(name, actions.clone());
            }
        }
        component.slots.extend(areas);
        #[cfg(feature = "agents")]
        {
            // Revalidate reads and suggestions against authorized controls without loading rows.
            let controls = Arc::clone(&table);
            component.table_controls = Some(Arc::new(Prop::from(move |context: Context| {
                let table = Arc::clone(&controls);
                async move {
                    table
                        .read(
                            context,
                            Arguments {
                                controls_only: true,
                                ..Arguments::default()
                            },
                        )
                        .await
                        .map(|props| Value::Object(props.values))
                }
            })));
        }
        let initial = Arc::clone(&table);
        component = component.props(move |context: Context| {
            let table = Arc::clone(&initial);
            async move { table.initial_read(context).await }
        });
        let records = Arc::clone(&table);
        component = component.method(
            "getRecords",
            move |context: Context, arguments: Arguments| {
                let table = Arc::clone(&records);
                async move {
                    table
                        .get_records(context, arguments)
                        .await
                        .map_err(selection_error)
                }
            },
        );
        component = component.method(
            "openRecord",
            move |context: Context, arguments: Arguments| {
                let table = Arc::clone(&table);
                async move {
                    table
                        .open_record(&context, arguments)
                        .await
                        .map_err(selection_error)
                }
            },
        );
        component.into()
    }
}

#[cfg(feature = "database")]
fn key_text(key: &Value) -> String {
    match key {
        Value::String(text) => text.clone(),
        key => key.to_string(),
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

fn missing_reorder_action() -> laravel::Error {
    laravel::Error::msg("custom records require a reorder_records_using() action")
}

fn invalid_selection_input(field: &str) -> laravel::Error {
    InvalidInput::new()
        .with(
            field,
            crate::localization::get("filament-tables::validation.invalid_selection"),
        )
        .into()
}

fn selection_error(error: laravel::Error) -> laravel::Error {
    if let Some(InvalidSelection(field)) = error.downcast_ref::<InvalidSelection>() {
        return invalid_selection_input(&format!("arguments.{field}"));
    }
    error
}

enum ColumnEdit {
    Save,
    Refresh,
}

/// A search or page of a relationship filter's options.
#[derive(Deserialize)]
struct FilterOptionsRequest {
    filter: String,
    method: String,
    #[serde(default)]
    arguments: Map<String, Value>,
}

#[derive(Deserialize)]
#[serde(default, rename_all = "camelCase")]
#[expect(
    clippy::struct_excessive_bools,
    reason = "the browser's reorder flag is independent of the server's read and rendering flags"
)]
struct Arguments {
    #[cfg(feature = "database")]
    #[serde(deserialize_with = "explicit_value")]
    tab: Option<Value>,
    #[serde(deserialize_with = "explicit_value")]
    column_manager: Option<Value>,
    column_state: Option<Value>,
    #[serde(skip)]
    controls_only: bool,
    #[serde(deserialize_with = "applied_filters")]
    filters: Option<Map<String, Value>>,
    reset_filters: Option<Value>,
    search: Option<Value>,
    column_searches: Option<Value>,
    sort: Option<String>,
    direction: String,
    #[serde(deserialize_with = "explicit_value")]
    grouping: Option<Value>,
    #[serde(deserialize_with = "explicit_value")]
    grouping_direction: Option<Value>,
    page: u64,
    cursor: Option<String>,
    per_page: Option<u64>,
    key: Option<String>,
    /// The column whose cell URL `openRecord` opens instead of the row's.
    #[serde(deserialize_with = "explicit_value")]
    column: Option<Value>,
    reordering: bool,
    #[serde(skip)]
    reorder: Option<Reordering>,
    #[serde(skip)]
    position_attributes: Vec<Arc<crate::Attribute>>,
    #[serde(skip)]
    movement: Option<Movement>,
    #[serde(skip)]
    reorder_token: Option<String>,
    #[cfg(feature = "database")]
    #[serde(flatten)]
    changes: Changes,
    #[cfg(feature = "database")]
    #[serde(skip)]
    picker: Option<Picker>,
    #[serde(skip)]
    opening_url: bool,
    /// Whether the request opens the keyed record, as an action or a record URL does.
    #[cfg(feature = "database")]
    #[serde(skip)]
    opening: bool,
    /// A dialog link names a record on any page of the list, not just the requested one.
    #[cfg(feature = "database")]
    #[serde(default)]
    linked: bool,
    #[serde(skip)]
    edit: Option<ColumnEdit>,
    // Opening a URL or resolving a row or bulk action never applies display preferences.
    #[serde(skip)]
    rendering: bool,
}

impl Arguments {
    /// The record a dialog link opens, which may be on any page of the filtered list.
    #[cfg(feature = "database")]
    fn linked_key(&self) -> Option<&str> {
        (self.opening && self.linked && self.active_reordering().is_none())
            .then_some(self.key.as_deref())
            .flatten()
    }

    #[cfg(feature = "database")]
    fn apply<'a, M: crate::resources::ResourceRecord, A>(
        &self,
        mut query: Paginate<'a, M, A>,
    ) -> laravel::Result<Paginate<'a, M, A>> {
        query = query.direction(self.direction()?);
        query.filter_defaults = self.filter_defaults()?;
        if self.active_reordering().is_none() {
            query = query.with_grouping(self.grouping_request()?);
        }
        if let Some(sort) = &self.sort {
            query = query.sort(sort);
        }
        for (name, value) in self.filters.iter().flatten() {
            query = query.filter(name, value.clone());
        }
        if let Some(term) = self.search()? {
            query = query.search(term);
        }
        for (name, term) in column_searches(self.column_searches.as_ref())? {
            query = query.column_search(name, term);
        }
        Ok(query)
    }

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

    fn filter_defaults(&self) -> laravel::Result<FilterDefaults> {
        let names = self
            .reset_filters
            .as_ref()
            .map(BTreeSet::<String>::deserialize)
            .transpose()
            .map_err(|_| invalid_selection("resetFilters"))?
            .unwrap_or_default();
        Ok(if self.filters.is_none() {
            FilterDefaults::All
        } else {
            FilterDefaults::Named(names)
        })
    }

    fn take_filters(&mut self) -> Map<String, Value> {
        // Keep the applied filters for the keyed read after saving.
        if matches!(self.edit, Some(ColumnEdit::Save)) {
            self.filters.clone()
        } else {
            self.filters.take()
        }
        .unwrap_or_default()
    }

    fn search(&self) -> laravel::Result<Option<&str>> {
        self.search
            .as_ref()
            .map(|value| value.as_str().ok_or_else(|| invalid_selection("search")))
            .transpose()
    }

    /// The last remaining page when a list read past its end, as after rows were removed.
    fn last_page(&self, empty: bool, total: Option<u64>, size: u64) -> Option<u64> {
        let last = total.unwrap_or_default().div_ceil(size).max(1);
        (!self.controls_only
            && self.movement.is_none()
            && self.key.is_none()
            && empty
            && (self.page > last || self.cursor.is_some()))
        .then_some(last)
    }

    fn direction(&self) -> laravel::Result<Direction> {
        match self.direction.as_str() {
            "asc" => Ok(Direction::Asc),
            "desc" => Ok(Direction::Desc),
            _ => Err(invalid_selection("direction")),
        }
    }

    fn selected<A>(&self, selection: &Selection<A>) -> laravel::Result<Option<usize>> {
        let mut keys = BTreeSet::new();
        let mut index = None;
        for position in 0..selection.records.rows.len() {
            let key = selection.row_key(position);
            if self.key.as_deref() == Some(key) {
                index = Some(position);
            }
            if key.is_empty() || !keys.insert(key) {
                return Err(laravel::Error::msg(
                    "table records need unique nonempty keys",
                ));
            }
        }
        Ok(index)
    }
}

impl Default for Arguments {
    fn default() -> Self {
        Self {
            #[cfg(feature = "database")]
            tab: None,
            column_manager: None,
            column_state: None,
            controls_only: false,
            filters: None,
            reset_filters: None,
            search: None,
            column_searches: None,
            sort: None,
            direction: "asc".to_owned(),
            grouping: None,
            grouping_direction: None,
            page: 1,
            cursor: None,
            per_page: None,
            key: None,
            column: None,
            reordering: false,
            reorder: None,
            position_attributes: Vec::new(),
            movement: None,
            reorder_token: None,
            #[cfg(feature = "database")]
            changes: Changes::default(),
            #[cfg(feature = "database")]
            picker: None,
            opening_url: false,
            #[cfg(feature = "database")]
            opening: false,
            #[cfg(feature = "database")]
            linked: false,
            edit: None,
            rendering: false,
        }
    }
}

// Explicit `null` resets columns and is invalid for a tab. Neither falls back to defaults.
fn explicit_value<'de, D: serde::Deserializer<'de>>(input: D) -> Result<Option<Value>, D::Error> {
    Value::deserialize(input).map(Some)
}

#[cfg(feature = "database")]
struct SelectedRecords<M: Model, A> {
    page: RecordPage<M::Key>,
    query: ListQuery<M, A>,
    models: Vec<M>,
    manager: ColumnManager,
    inputs: BTreeMap<&'static str, Vec<AttributeName>>,
    summaries: Map<String, Value>,
}

struct Selection<A> {
    records: Records,
    // Duplicate links identify rows and action targets, not the records passed to callbacks.
    #[cfg(feature = "database")]
    link_keys: Vec<String>,
    list: ResolvedList<A>,
    manager: ColumnManager,
    inputs: BTreeMap<&'static str, Vec<AttributeName>>,
    // Only custom providers use the projected record itself as the subject.
    models: Option<Vec<Option<Row>>>,
    scoped_record_url: bool,
    view_links: BTreeSet<usize>,
    #[cfg(feature = "database")]
    view_url: Option<String>,
    #[cfg(feature = "database")]
    controls: Option<Controls>,
    summaries: Map<String, Value>,
}

impl<A> Selection<A> {
    fn new(records: Records, list: ResolvedList<A>, manager: ColumnManager) -> Self {
        Self {
            records,
            #[cfg(feature = "database")]
            link_keys: Vec::new(),
            list,
            manager,
            inputs: BTreeMap::new(),
            models: None,
            scoped_record_url: false,
            view_links: BTreeSet::new(),
            #[cfg(feature = "database")]
            view_url: None,
            #[cfg(feature = "database")]
            controls: None,
            summaries: Map::new(),
        }
    }

    fn row_key(&self, index: usize) -> &str {
        #[cfg(feature = "database")]
        if !self.link_keys.is_empty() {
            return &self.link_keys[index];
        }
        &self.records.rows[index].key
    }

    fn has_record_url(&self, index: usize) -> bool {
        if self.scoped_record_url {
            return self
                .models
                .as_ref()
                .is_some_and(|rows| rows[index].is_some());
        }
        self.view_links.contains(&index)
    }

    #[cfg(feature = "database")]
    async fn resolve_view_links<M: Model + Serialize>(
        &mut self,
        context: &Context,
        resource: &Resource<M, A>,
        access: &A,
        page: &crate::Page,
        arguments: &Arguments,
    ) -> laravel::Result<()>
    where
        A: 'static,
    {
        let rows = &self.records.rows;
        let models = self.models.as_ref().expect("view models");
        let selected = if arguments.opening_url {
            Some(arguments.selected(self)?.or_abort(404)?)
        } else {
            None
        };
        for (index, row) in models.iter().enumerate() {
            let Some(row) = row else { continue };
            let key = if self.link_keys.is_empty() && M::META.route_key == M::META.key.name() {
                // The list query and `Row::models` already scoped and authorized this key.
                let key = &rows[index].key;
                let Some(mut destination) =
                    origin::destination(context, page, Some(key), None).await?
                else {
                    continue;
                };
                if page.binds_record() {
                    // The page's own check receives this row's record without querying it again.
                    let subject = row.subject.context(context, "table/view").await?;
                    let record = subject.subject::<M>()?.or_abort(404)?;
                    destination =
                        destination.for_instance(std::any::TypeId::of::<M>(), Some(record));
                    destination.page_record = destination.subject_instance();
                }
                if !page
                    .resource_authorization_response(&destination)
                    .await?
                    .allowed()
                    || !page
                        .own_authorization_response(&destination)
                        .await?
                        .allowed()
                {
                    continue;
                }
                key.clone()
            } else {
                let subject = row.subject.context(context, "table/view").await?;
                let record = subject.subject::<M>()?.or_abort(404)?;
                let Some(key) = resource
                    .authorized_record_page_key(context, page, access, &record)
                    .await?
                else {
                    continue;
                };
                key
            };
            self.view_links.insert(index);
            if selected == Some(index) {
                self.view_url = Some(
                    resource
                        .url()
                        .context(context)
                        .page("view")
                        .record(key)
                        .build()?,
                );
            }
        }
        if arguments.opening_url && self.view_url.is_none() {
            return Err(laravel::abort(404));
        }
        Ok(())
    }

    fn layout_context(
        &self,
        context: &Context,
        index: usize,
        position: Option<RowLoop>,
    ) -> Context {
        self.row_context(context, index, position, None)
    }

    /// The context of the row's style settings, with the record that `record_url()` receives
    /// unless cells have extra inputs, which belong only to the cell that requested them.
    fn style_context(&self, context: &Context, index: usize, position: Option<RowLoop>) -> Context {
        if !self.inputs.is_empty() {
            return self.layout_context(context, index, position);
        }
        let mut here = context.clone();
        here.layout_row = Some(Arc::new(LayoutRow {
            record: Arc::new(self.records.rows[index].clone()),
            position: position.map(Arc::new),
        }));
        here
    }

    /// The layout context with the cell's own extra inputs, for its click settings.
    fn cell_context(&self, context: &Context, index: usize, cell: &Cell) -> Context {
        let inputs = self.inputs.get(cell.name.name).map(Vec::as_slice);
        self.row_context(context, index, None, inputs)
    }

    fn row_context(
        &self,
        context: &Context,
        index: usize,
        position: Option<RowLoop>,
        inputs: Option<&[AttributeName]>,
    ) -> Context {
        let mut record = self.records.rows[index].clone();
        // Extra inputs belong only to the cell that requested them.
        if let Some(fields) = &self.list.fields {
            record.attributes.retain(|name, _| {
                fields.contains(name.as_str())
                    || inputs.is_some_and(|inputs| inputs.iter().any(|input| input.name == name))
            });
        }
        let mut here = context.clone();
        here.layout_row = Some(Arc::new(LayoutRow {
            record: Arc::new(record),
            position: position.map(Arc::new),
        }));
        here
    }

    /// Whether the row has a subject, when the read loaded them.
    fn has_subject(&self, index: usize) -> bool {
        self.models
            .as_ref()
            .is_none_or(|models| models[index].is_some())
    }

    fn row(&self, index: usize) -> Option<Row> {
        match &self.models {
            Some(models) => models[index].clone(),
            None => Some(Row::custom(self.records.rows[index].clone())),
        }
    }

    async fn render_cell(
        &self,
        context: &Context,
        index: usize,
        cell: &Cell,
    ) -> laravel::Result<Node> {
        cell.render(
            context,
            &self.records.rows[index],
            self.inputs.get(cell.name.name).map(Vec::as_slice),
            self.list.fields.as_ref(),
            cell.enum_options(),
        )
        .await
    }

    async fn editable_cell(
        &self,
        context: &Context,
        index: usize,
        cell: &Cell,
        edit: &EditableColumn,
    ) -> laravel::Result<Option<(Context, Node)>> {
        if !cell.can_read(context, &self.records.rows[index]).await? {
            return Ok(None);
        }
        let mut node = self.render_cell(context, index, cell).await?;
        let here = edit.display_context(context, &mut node).await?;
        Ok(Some((here, node)))
    }
}

struct Display<'a, A> {
    table: &'a Table<A>,
    cells: Vec<&'a Cell>,
    layout: &'a [Layout<usize>],
    explicit: bool,
    stacked_on_mobile: &'a Prop<bool>,
    actions: &'a RecordActions,
    reordering: bool,
    url: &'a RecordUrl,
}

impl<'a, A> Display<'a, A> {
    fn new(table: &'a Table<A>, reordering: bool) -> Self {
        Self {
            table,
            cells: table.columns.iter().map(|column| &column.cell).collect(),
            layout: &table.layout,
            explicit: table.has_columns_layout(),
            stacked_on_mobile: &table.stacked_on_mobile,
            actions: &table.record_actions,
            reordering,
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

    /// The columns that a row's layout hides, such as with a `hidden()` callback.
    async fn hidden_columns(
        &self,
        context: &Context,
        selection: &Selection<A>,
        index: usize,
    ) -> laravel::Result<BTreeMap<usize, Hidden>> {
        if self.layout.is_empty() {
            return Ok(BTreeMap::new());
        }
        let here = selection.layout_context(context, index, None);
        Layout::hidden_columns(self.layout, &self.cells, &here).await
    }

    /// What clicking each of the row's shown `columns` does instead of the row's URL or action.
    /// Editable cells keep their own click.
    async fn cell_targets(
        &self,
        context: &Context,
        selection: &Selection<A>,
        index: usize,
        columns: &[usize],
    ) -> laravel::Result<Vec<(usize, CellTarget)>> {
        let mut targets = Vec::new();
        for &column in columns {
            let cell = self.cells[column];
            if cell.is_editable() {
                continue;
            }
            if let Some(click) = &cell.click
                && let Some(target) = click
                    .target(&selection.cell_context(context, index, cell))
                    .await?
            {
                targets.push((column, target));
            }
        }
        Ok(targets)
    }

    /// Adds the `cellTargets` of a row's shown cells, with their actions rendered in the row's
    /// action tree. Cells have no targets while records are reordered.
    async fn render_cell_targets(
        &self,
        context: &Context,
        selection: &Selection<A>,
        index: usize,
        row: Option<&Row>,
        hidden: &BTreeMap<usize, Hidden>,
        result: &mut Value,
    ) -> laravel::Result<()> {
        if self.reordering {
            return Ok(());
        }
        let shown: Vec<_> = selection
            .manager
            .visible
            .iter()
            .copied()
            .filter(|column| !hidden.contains_key(column))
            .collect();
        let mut targets = Map::new();
        let mut actions = Vec::new();
        for (column, target) in self.cell_targets(context, selection, index, &shown).await? {
            let cell = self.cells[column];
            let name = cell.name.name.to_owned();
            match target {
                CellTarget::Disabled => {
                    targets.insert(name, json!({"clickDisabled": true}));
                }
                // A relationship table links only the rows the user may view, as its row URLs do.
                CellTarget::Url { new_tab, .. }
                    if !self.table.cell_urls_need_subjects() || selection.has_subject(index) =>
                {
                    let mut target = json!({"url": true});
                    if new_tab {
                        target["openUrlInNewTab"] = true.into();
                    }
                    targets.insert(name, target);
                }
                CellTarget::Url { .. } => {}
                CellTarget::Action => {
                    if row.is_some()
                        && let Some(action) =
                            cell.click.as_ref().and_then(|click| click.action.clone())
                    {
                        actions.push((name, action));
                    }
                }
            }
        }
        if let Some(row) = row
            && !actions.is_empty()
        {
            let key = selection.row_key(index);
            let nodes = render_cell_actions(context, key, row.subject.clone(), actions).await?;
            for (name, node) in nodes {
                targets.insert(name, json!({"action": node}));
            }
        }
        if !targets.is_empty() {
            result["cellTargets"] = Value::Object(targets);
        }
        Ok(())
    }

    async fn render_rows(
        &self,
        context: &Context,
        selection: &Selection<A>,
    ) -> laravel::Result<Vec<Value>> {
        if self.cells.is_empty() {
            return Err(laravel::Error::msg("a table needs columns"));
        }
        let needs_row = (!self.reordering
            && (!self.actions.is_empty() || self.table.has_cell_actions()))
            || selection.manager.has_visible_editable_columns;
        if needs_row {
            self.prepare_editable_cells(context, selection).await?;
        }
        let mut rows = Vec::with_capacity(selection.records.rows.len());
        for index in 0..selection.records.rows.len() {
            let row = if needs_row {
                selection.row(index)
            } else {
                None
            };
            let position = RowLoop {
                index,
                count: selection.records.rows.len(),
                parent: None,
            };
            rows.push(
                self.render_record(context, selection, index, row, Some(position))
                    .await?,
            );
        }
        Ok(rows)
    }

    /// Gives each visible editable column that labels its page together the cells it may show,
    /// before the rows render.
    async fn prepare_editable_cells(
        &self,
        context: &Context,
        selection: &Selection<A>,
    ) -> laravel::Result<()> {
        for &column in &selection.manager.visible {
            let cell = self.cells[column];
            let Some(edit) = cell
                .editable
                .as_ref()
                .filter(|edit| edit.page.is_some() && edit.searches_options())
            else {
                continue;
            };
            let mut cells = Vec::new();
            for index in 0..selection.records.rows.len() {
                let Some(row) = selection.row(index) else {
                    continue;
                };
                let here = row.subject.context(context, "cell").await?;
                if let Some((here, _)) = selection.editable_cell(&here, index, cell, edit).await? {
                    cells.push((here, row));
                }
            }
            edit.prepare_cells(cell, &cells).await?;
        }
        Ok(())
    }

    #[expect(
        clippy::too_many_lines,
        reason = "a row renders its cells, layout, click targets and actions in order"
    )]
    async fn render_record(
        &self,
        context: &Context,
        selection: &Selection<A>,
        index: usize,
        row: Option<Row>,
        position: Option<RowLoop>,
    ) -> laravel::Result<Value> {
        let record = &selection.records.rows[index];
        let mut cells = Vec::with_capacity(selection.manager.visible.len());
        let style_context = self
            .table
            .record_styles
            .reads_records()
            .then(|| selection.style_context(context, index, position.clone()));
        let layout_context =
            (!self.layout.is_empty()).then(|| selection.layout_context(context, index, position));
        let layout_context = layout_context.as_ref().unwrap_or(context);
        let hidden = Layout::hidden_columns(self.layout, &self.cells, layout_context).await?;
        let mut bound = None;
        for &column in &selection.manager.visible {
            let cell = self.cells[column];
            if !hidden.contains_key(&column) {
                let Some(edit) = &cell.editable else {
                    cells.push(selection.render_cell(context, index, cell).await?);
                    continue;
                };
                if let Some(row) = &row {
                    let here = match &bound {
                        Some(here) => here,
                        None => bound.insert(row.subject.context(context, "cell").await?),
                    };
                    if let Some((here, mut node)) =
                        selection.editable_cell(here, index, cell, edit).await?
                    {
                        edit.render(cell, &here, row, &mut node).await?;
                        cells.push(node);
                        continue;
                    }
                }
            }
            cells.push(Node {
                kind: cell.kind.clone(),
                hidden: true,
                ..Node::default()
            });
        }
        let key = selection.row_key(index);
        let mut result = json!({"key": key, "cells": cells});
        self.table
            .record_styles
            .render(style_context.as_ref().unwrap_or(context), &mut result)
            .await?;
        if selection.has_record_url(index) {
            result["hasRecordUrl"] = true.into();
        }
        if !self.reordering
            && let Some(group) = &record.group
        {
            result["group"] = json!(group);
        }
        if !self.layout.is_empty() {
            let shown =
                selection
                    .manager
                    .visible
                    .iter()
                    .zip(&cells)
                    .filter_map(|(&column, node)| {
                        (!node.hidden).then_some((column, self.cells[column]))
                    });
            if self.explicit {
                result["layout"] = Value::Array(
                    Layout::render(self.layout, layout_context, &shown.collect()).await?,
                );
            } else {
                for (_, cell) in shown {
                    if let Some(placement) = &cell.placement
                        && placement.has_dynamic_bounds()
                    {
                        let mut bounds = json!({});
                        placement.render_bounds(layout_context, &mut bounds).await?;
                        result["columnVisibility"][cell.name.name] = bounds;
                    }
                }
            }
        }
        self.render_cell_targets(
            context,
            selection,
            index,
            row.as_ref(),
            &hidden,
            &mut result,
        )
        .await?;
        #[cfg(feature = "database")]
        if let Some(selectable) = row.as_ref().and_then(|row| row.selectable) {
            result["selectable"] = selectable.into();
        }
        if !self.reordering
            && !self.actions.is_empty()
            && let Some(row) = row
        {
            self.actions
                .render(
                    context,
                    key,
                    row.subject,
                    // A row that links to the view page keeps that link.
                    matches!(self.url, RecordUrl::Disabled)
                        && !selection.view_links.contains(&index),
                    &mut result,
                )
                .await?;
        }
        Ok(result)
    }

    #[expect(
        clippy::too_many_lines,
        reason = "one response holds the records with their columns, tabs, sorting, pagination and filters"
    )]
    async fn render(
        &self,
        context: &Context,
        access: &A,
        arguments: Arguments,
        selection: Selection<A>,
    ) -> laravel::Result<Value>
    where
        A: Send + Sync + 'static,
    {
        let rows = self.render_rows(context, &selection).await?;
        let Selection {
            records,
            mut list,
            manager,
            summaries,
            scoped_record_url,
            ..
        } = selection;
        let pagination = records
            .pagination
            .unwrap_or(Pagination::Counted(records.rows.len() as u64));

        let hidden = self
            .table
            .are_filter_indicators_hidden
            .resolve(context)
            .await?;
        let mut fields = Vec::new();
        let mut indicators = Vec::new();
        let mut indicator_counts = Map::new();
        for filter in &mut list.filters {
            let value = list.values.get(filter.name());
            let start = indicators.len();
            match filter {
                BaseFilter::Text(filter) | BaseFilter::Select(SelectFilter(filter)) => {
                    fields.push(filter.field(access)?);
                    continue;
                }
                BaseFilter::Ternary(filter) => {
                    fields.push(filter.field());
                    continue;
                }
                BaseFilter::QueryBuilder(filter) => {
                    filter
                        .render(context, access, value, &mut fields, &mut indicators)
                        .await?;
                }
                BaseFilter::Filter(filter) => {
                    filter
                        .render(context, access, value, &mut fields, &mut indicators)
                        .await?;
                }
            }
            let count = indicators.len() - start;
            if value.is_some() && (hidden || count == 0) {
                indicator_counts.insert(filter.name().into(), count.into());
            }
        }
        let filters = context.for_filters().with_state(list.applied.clone());
        let form = Form::new("filters").schema(fields).submit_directly(true);
        let tree = form.tree(&filters, "filters", filters.state()).await?;
        let controls = tree
            .render_all(&tree.roots, &filters, filters.state())
            .await?;
        let mut result = json!({
            "columns": manager.columns, "records": rows, "filters": controls,
            "appliedFilters": list.applied,
            "sort": arguments.sort, "direction": arguments.direction,
            "paginationPageOptions": list.sizes.as_ref(),
            "hasRecordUrl": !self.reordering && !scoped_record_url && !matches!(self.url, RecordUrl::Disabled),
        });
        pagination.append_to(&mut result, arguments.page, list.size);
        for (name, value) in summaries {
            result[name] = value;
        }
        if self.explicit {
            result["hasColumnsLayout"] = true.into();
        } else if self.stacked_on_mobile.resolve(context).await? {
            result["stackedOnMobile"] = true.into();
        }
        if self.table.record_styles.is_striped(context).await? {
            result["striped"] = true.into();
        }
        if !self.reordering {
            self.actions.props(context, &mut result).await?;
        }
        #[cfg(feature = "database")]
        if let Some(controls) = selection.controls {
            controls.apply(&mut result);
        }
        #[cfg(feature = "database")]
        if let (Some(tabs), Some(active)) = (&self.table.tabs, arguments.tab) {
            let mut items = Vec::with_capacity(tabs.items.len());
            for (key, tab) in tabs.items.iter() {
                items.push(tab.props(context, key).await?);
            }
            result["tabs"] = Value::Array(items);
            result["activeTab"] = active;
        }
        if let Some(cursor) = arguments.cursor {
            result["cursor"] = Value::String(cursor);
        }
        self.append_sorts(&mut result, &list, &manager);
        self.table
            .grouping
            .render(context, access, &list.grouping, &mut result)
            .await?;
        self.table
            .search
            .render(context, access, &list.search, &mut result)
            .await?;
        self.table
            .append_filter_layout(context, &mut result)
            .await?;
        if !list.filters.is_empty() && self.table.filters_trigger_action.is_some() {
            result["filtersTriggerAction"] = self
                .table
                .filter_trigger()
                .trigger_presentation(context)
                .await?;
        }
        if !self.table.has_deferred_filters.resolve(context).await? {
            result["deferredFilters"] = Value::Bool(false);
        }
        if hidden {
            result["hiddenFilterIndicators"] = Value::Bool(true);
        }
        if !list.forms.is_empty() {
            result["filterForms"] = Value::Object(list.forms);
        }
        if !list.filter_drafts.is_empty() {
            result["filterDrafts"] = Value::Object(list.filter_drafts);
        }
        if !indicator_counts.is_empty() {
            result["filterIndicatorCounts"] = Value::Object(indicator_counts);
        }
        if !hidden && !indicators.is_empty() {
            result["filterIndicators"] = Value::Array(indicators);
        }
        if arguments.column_manager.is_some() {
            manager.persist(context)?;
        }
        if let Some(props) = manager.props {
            result["columnManager"] = props;
        }
        if !manager.column_groups.is_empty() {
            result["columnGroups"] = Value::Array(manager.column_groups);
        }
        Ok(result)
    }

    fn append_sorts(&self, result: &mut Value, list: &ResolvedList<A>, manager: &ColumnManager) {
        let sorts: Vec<_> = list
            .custom_sorts
            .iter()
            .filter(|(name, _)| {
                list.sortable.contains(name)
                    && !self.cells.iter().any(|cell| cell.name.name == *name)
            })
            .map(|(name, _)| json!({"name": name, "label": default_label(name)}))
            .chain(manager.hidden_sort.clone())
            .collect();
        if !sorts.is_empty() {
            result["sorts"] = Value::Array(sorts);
        }
    }
}
