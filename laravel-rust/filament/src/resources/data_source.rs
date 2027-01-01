mod request;

use std::collections::{BTreeMap, BTreeSet};
use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::http::middleware::LimitBody;
use laravel::http::{IntoResponse, Json, Request, Response, StatusCode};
use laravel::model::Model;
use laravel::routing::Router;
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::reads::{Reads, read_builders};
use super::record_list::{DataListRequest, DataSelection};
use super::search::ListSearch;
use super::{
    Attribute, AttributeName, Attributes, DisplayPlan, Grouping, ListLayers, Paginate, Pagination,
    Record, RecordList, Resource, ResourceRecord, SelectedField, project, request_user,
    valid_segment,
};
use crate::forms::{BoxFuture, CallbackFuture};
use crate::panel::{MAX_METHOD_BODY, Settings};
use crate::tables::{Direction, ListOptions, PaginationMode, Records};
use crate::{Context, Panel};
pub(crate) use request::DataRequest;

type Load = Box<dyn Fn(Context, DataSourceOptions) -> CallbackFuture<Records> + Send + Sync>;
type Create =
    Box<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<Record<String>> + Send + Sync>;
type Update = Box<
    dyn Fn(Context, Record<String>, Map<String, Value>) -> CallbackFuture<Record<String>>
        + Send
        + Sync,
>;
type Delete = Box<dyn Fn(Context, Record<String>) -> CallbackFuture<()> + Send + Sync>;
type ReadData<M, A> = for<'a> fn(&'a Resource<M, A>, &'a Context) -> BoxFuture<'a, Value>;
/// Each offered attribute case's name, whether it's sortable and its definition.
type Cases = Vec<(&'static str, bool, Arc<crate::Attribute>)>;

/// The records that views built in the browser may read from a resource or a standalone
/// callback, through one `POST` request each. A standalone source reads as the request's
/// [`Context`].
pub struct DataSource<A = Context> {
    pub(super) name: Option<String>,
    pub(super) reads: Reads<A>,
    pub(super) attributes: Option<Attributes<A>>,
    pub(super) record_title_attribute: Option<AttributeName>,
    pub(super) list: Option<RecordList<A>>,
    pub(super) records: Option<Load>,
    pub(crate) create: Option<Create>,
    pub(crate) update: Option<Update>,
    pub(crate) delete: Option<Delete>,
}

read_builders!(DataSource);

/// What a standalone source's [`records()`](DataSource::records) loads for one read.
#[derive(Debug)]
pub struct DataSourceOptions {
    /// The resource's named list, absent for the default list and record lookups.
    pub list_name: Option<String>,
    /// The validated filters, searches, sort and page. Options and lookups use [`PaginationMode::Simple`].
    pub list: ListOptions,
    /// The text an options request matches against the record title.
    pub search: Option<String>,
    /// The only records a lookup or option labels need.
    pub keys: Option<Vec<String>>,
}

impl DataSource {
    /// Starts a standalone source with record lookups and its default list.
    #[must_use]
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            name: Some(name.into()),
            ..Self::default()
        }
    }

    /// Offers the variants of an [`Attributes`](crate::Attributes) enum. Without it, the
    /// source returns record keys only.
    #[must_use]
    pub fn attributes<E: crate::Attributes + Clone>(mut self, variants: &[E]) -> Self {
        self.attributes = Some(variants.into());
        self
    }

    /// Labels options by this attribute, falling back to the record key.
    #[must_use]
    pub fn record_title_attribute(mut self, name: impl Into<AttributeName>) -> Self {
        self.record_title_attribute = Some(name.into());
        self
    }

    /// Replaces the filters, sorts and page sizes that requests may choose from.
    #[must_use]
    pub fn list(mut self, list: RecordList<Context>) -> Self {
        self.list = Some(list);
        self
    }

    /// Loads all matching rows as a `Vec` for counted pagination, or one page
    /// matching the configured pagination mode. For options and lookups, return
    /// a numbered page or all matches.
    #[must_use]
    pub fn records<Fut, R: Into<Records>>(
        mut self,
        load: impl Fn(Context, DataSourceOptions) -> Fut + Send + Sync + 'static,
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

    /// Creates a record from validated attributes, returning the saved record.
    #[must_use]
    pub fn create_using<Fut>(
        mut self,
        create: impl Fn(Context, Map<String, Value>) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<Record<String>>> + Send + 'static,
    {
        self.create = Some(Box::new(move |context, data| {
            Box::pin(create(context, data))
        }));
        self
    }

    /// Disables creation without changing the other operations.
    #[must_use]
    pub fn without_create_using(mut self) -> Self {
        self.create = None;
        self
    }

    /// Updates a freshly retrieved record and returns it with its original key.
    #[must_use]
    pub fn update_using<Fut>(
        mut self,
        update: impl Fn(Context, Record<String>, Map<String, Value>) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<Record<String>>> + Send + 'static,
    {
        self.update = Some(Box::new(move |context, record, data| {
            Box::pin(update(context, record, data))
        }));
        self
    }

    /// Disables updates without changing the other operations.
    #[must_use]
    pub fn without_update_using(mut self) -> Self {
        self.update = None;
        self
    }

    /// Deletes a freshly retrieved record.
    #[must_use]
    pub fn delete_using<Fut>(
        mut self,
        delete: impl Fn(Context, Record<String>) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.delete = Some(Box::new(move |context, record| {
            Box::pin(delete(context, record))
        }));
        self
    }

    /// Disables deletion without changing the other operations.
    #[must_use]
    pub fn without_delete_using(mut self) -> Self {
        self.delete = None;
        self
    }

    /// Whether this source can look up individual records.
    #[must_use]
    pub fn has_record(&self) -> bool {
        self.records.is_some() && self.reads.record
    }

    /// Whether this source can list records.
    #[must_use]
    pub fn has_default_list(&self) -> bool {
        self.records.is_some() && self.reads.has_default_list()
    }

    pub(crate) async fn find(
        &self,
        context: &Context,
        key: &str,
    ) -> laravel::Result<Option<Record<String>>> {
        if !self.has_record() {
            return Err(laravel::Error::msg(
                "this source does not support record lookups",
            ));
        }
        if context.panel.has_tenancy() {
            let tenant = context
                .request()
                .extension::<crate::panel::tenancy::Verified>()
                .or_abort(403)?;
            if !Arc::ptr_eq(&tenant.panel, &context.panel) {
                return Err(laravel::abort(403));
            }
        }
        let (rows, _) = self
            .load(context, options(1, 1, Some(vec![key.to_owned()])), None)
            .await?;
        Ok(rows.into_iter().next())
    }

    /// Registers `POST /_data/{name}` on the application's web router, outside a panel.
    ///
    /// # Panics
    /// Panics if the name is invalid, the source has no records, is disabled or names lists
    /// other than its own `list()`.
    pub fn register(self, route: &mut Router) {
        let name = self.name.clone().unwrap_or_default();
        assert!(
            valid_segment(&name),
            "a standalone data source needs a name containing only letters, numbers, underscores and hyphens"
        );
        assert!(
            self.records.is_some(),
            "data source [{name}] needs `records()`"
        );
        assert!(
            self.reads.enabled
                && self.reads.lists.is_empty()
                && self.reads.list_modifiers.is_empty(),
            "data source [{name}] reads only its own `list()`, so leave it enabled and don't name other lists"
        );
        let source = Arc::new(self);
        let panel = Arc::new(Panel::new("").pages([]).settings);
        route
            .post(&format!("/_data/{name}"), move |request: Request| {
                let source = Arc::clone(&source);
                let context = Context::new(request, Arc::clone(&panel));
                async move {
                    respond(
                        async {
                            let request = DataRequest::from_request(context.request())?;
                            source.read(&context, request).await
                        }
                        .await,
                    )
                }
            })
            .middleware(LimitBody::bytes(MAX_METHOD_BODY));
    }

    #[expect(
        clippy::too_many_lines,
        reason = "lookups, labels, options and lists share the offered attributes and title"
    )]
    async fn read(&self, context: &Context, request: DataRequest) -> laravel::Result<Value> {
        if request.list.is_some() {
            return Err(laravel::abort(404));
        }
        let mut offered = Vec::new();
        for case in self.attributes.iter().flat_map(Attributes::cases) {
            let sortable = case.sortable.resolve(context).await?;
            offered.push((case.column_name().name, sortable, Arc::clone(case)));
        }
        let only = self.reads.only.as_deref();

        if let Some(key) = &request.key {
            if !self.reads.record {
                return Err(laravel::abort(404));
            }
            let only = self.reads.record_fields();
            let allowed: Vec<_> = offered
                .iter()
                .map(|(name, ..)| *name)
                .filter(|name| allows(only.as_deref(), name))
                .collect();
            let attributes = request.select_attributes(&allowed)?;
            let (rows, _) = self
                .fetch(context, &offered, options(1, 1, Some(vec![key.clone()])))
                .await?;
            let mut record = rows
                .into_iter()
                .find(|record| record.key == *key)
                .or_abort(404)?;
            record
                .attributes
                .retain(|name, _| attributes.contains(&name.as_str()));
            return Ok(json!({ "record": data_record(&record) }));
        }

        if !self.reads.has_default_list() {
            return Err(laravel::abort(404));
        }
        let route = self.reads.list_settings(context, None);
        super::record_list::check_no_summaries(self.list.iter().chain(route.as_deref()))?;
        let layers = ListLayers {
            narrowed: route,
            page: None,
            named: None,
            default: self.list.as_ref(),
            table: None,
        };
        // A list can't use a value the caller may not view without a record. Its own `only()`
        // narrows the rest, including the title that labels options.
        let declared = offered.iter().map(|(name, ..)| *name).collect();
        let mut viewable = Vec::with_capacity(offered.len());
        for case in offered {
            if layers.selects(case.0)
                && case
                    .2
                    .view_authorization_response(None::<&Record<String>>)
                    .await?
                    .allowed()
            {
                viewable.push(case);
            }
        }
        let offered = viewable;
        let title = self
            .record_title_attribute
            .map(|title| title.name)
            .filter(|title| offered.iter().any(|(name, ..)| name == title) && allows(only, title));
        if let Some(keys) = request.option_labels {
            let list = layers.resolve(context, 1, None, &[5, 10, 25, 50], false)?;
            let per_page = list.sizes.iter().copied().max().unwrap_or(10);
            if keys.len() as u64 > per_page {
                return Err(super::invalid_selection("optionLabels"));
            }
            let (rows, _) = self
                .fetch(context, &offered, options(1, per_page, Some(keys)))
                .await?;
            let labels: Map<_, _> = rows
                .iter()
                .map(|record| (record.key.clone(), label(record, title).into()))
                .collect();
            return Ok(json!({ "optionLabels": labels }));
        }
        if request.has_options && request.option_search.is_some() && title.is_none() {
            return Ok(json!({ "options": [], "hasMore": false }));
        }

        // An options request has no filters, sort or page size of its own.
        let sortable: Vec<_> = offered
            .iter()
            .map(|(name, sortable, _)| (*name, *sortable))
            .collect();
        let mode = if request.has_options {
            PaginationMode::Simple
        } else {
            layers.pagination_mode(context)
        };
        let selection = layers
            .select(
                context,
                context,
                &sortable,
                only,
                DataListRequest {
                    declared: &declared,
                    filters: &request.filters,
                    sort: request.sort.as_deref(),
                    direction: request.direction,
                    mode,
                    page: request.page,
                    per_page: request.per_page,
                },
            )
            .await?;
        let attributes = request.select_attributes(&selection.attributes)?;
        let per_page = selection.per_page;
        let mut grouping = Grouping::default();
        if !request.has_options {
            let id = request.grouping.id.as_deref();
            grouping = layers.grouping(context, mode, id)?;
            grouping
                .groups
                .retain(|group| selection.attributes.contains(&group.field().name));
            grouping.select(id, request.grouping.direction)?;
            if let Some(group) = grouping.active() {
                grouping.case = offered
                    .iter()
                    .find(|(name, ..)| *name == group.field().name)
                    .map(|(_, _, case)| Arc::clone(case));
            }
        }
        let mut search = ListSearch::new(None);
        if request.search.is_some() || !request.column_searches.is_empty() {
            let fields = offered
                .iter()
                .filter(|(name, ..)| selection.attributes.contains(name))
                .map(|(name, _, case)| (*name, Some(case.as_ref())));
            search = layers
                .search(context, context, fields, &BTreeMap::new())
                .await?;
            search.resolve(context, request.search.as_deref(), &request.column_searches)?;
        }
        let mut list = ListOptions::new(
            &search,
            selection.filters,
            selection.sort,
            selection.direction,
            mode,
            request.page,
            per_page,
        );
        list.grouping = grouping.id.map(str::to_owned);
        list.grouping_direction = grouping.direction;
        let scope = list
            .resolve_cursor(
                context,
                json!(["source", self.name]),
                request.cursor.as_deref(),
            )
            .await?;
        let (rows, mut pagination) = self
            .fetch(
                context,
                &offered,
                DataSourceOptions {
                    list_name: None,
                    list,
                    search: request.option_search,
                    keys: None,
                },
            )
            .await?;

        if request.has_options {
            let options: Vec<_> = rows
                .iter()
                .map(|record| json!({ "value": record.key, "label": label(record, title) }))
                .collect();
            return Ok(json!({
                "options": options,
                "hasMore": pagination.has_more(request.page, per_page),
            }));
        }
        pagination.custom(mode, &scope)?;
        let records: Vec<_> = rows
            .into_iter()
            .map(|mut record| {
                record
                    .attributes
                    .retain(|name, _| selection.attributes.contains(&name.as_str()));
                record.group = grouping.describe(context, &record)?;
                record
                    .attributes
                    .retain(|name, _| attributes.contains(&name.as_str()));
                Ok(data_record(&record))
            })
            .collect::<laravel::Result<_>>()?;
        let mut response = json!({});
        response["records"] = Value::Array(records);
        if grouping.id.is_some() {
            grouping.append_to(&mut response);
        }
        pagination.append_to(&mut response, request.page, per_page);
        Ok(response)
    }

    /// Loads the records, each keeping only the offered values the caller may view for it.
    async fn fetch(
        &self,
        context: &Context,
        offered: &Cases,
        options: DataSourceOptions,
    ) -> laravel::Result<(Vec<Record<String>>, Pagination)> {
        let (mut rows, pagination) = self.load(context, options, None).await?;
        for record in &mut rows {
            // Each view decision receives the whole row as its record.
            let mut shared = None;
            let mut viewable = BTreeSet::new();
            for (name, _, case) in offered {
                if record.attributes.contains_key(*name)
                    && case.view_access_for(&*record, &mut shared).await?.allowed()
                {
                    viewable.insert(*name);
                }
            }
            record
                .attributes
                .retain(|name, _| viewable.contains(name.as_str()));
        }
        Ok((rows, pagination))
    }

    pub(super) async fn load(
        &self,
        context: &Context,
        options: DataSourceOptions,
        resource: Option<&Resource<Record<String>, Context>>,
    ) -> laravel::Result<(Vec<Record<String>>, Pagination)> {
        let (page, per_page) = (options.list.page, options.list.per_page);
        let mode = options.list.pagination_mode;
        let keys = options.keys.clone();
        let load = self
            .records
            .as_ref()
            .ok_or_else(|| laravel::Error::msg("a standalone data source needs records"))?;
        let Records {
            mut rows,
            pagination,
            ..
        } = load(context.clone(), options).await?;
        if mode != PaginationMode::Cursor && matches!(pagination, Some(Pagination::Cursor { .. })) {
            return Err(laravel::Error::msg(
                "return a cursor paginator only for cursor lists",
            ));
        }
        let mut seen = BTreeSet::new();
        if rows
            .iter()
            .any(|record| record.key.is_empty() || !seen.insert(record.key.clone()))
        {
            return Err(laravel::Error::msg(
                "data source records need unique nonempty keys",
            ));
        }
        if let Some(keys) = &keys {
            rows.retain(|record| keys.contains(&record.key));
        }
        if let Some(resource) = resource {
            let mut allowed = Vec::with_capacity(rows.len());
            for record in rows {
                if resource.can_view(context, &record).await? {
                    allowed.push(record);
                } else if pagination.is_some() {
                    return Err(laravel::Error::msg(
                        "restrict data source records before paginating",
                    ));
                }
            }
            rows = allowed;
        }
        if let Some(pagination) = pagination {
            Ok((rows, pagination))
        } else {
            // Without a paginator, the callback returned every matching record.
            let total = rows.len() as u64;
            let skip = usize::try_from((page - 1).saturating_mul(per_page)).unwrap_or(usize::MAX);
            let take = usize::try_from(per_page).unwrap_or(usize::MAX);
            Ok((
                rows.into_iter().skip(skip).take(take).collect(),
                Pagination::Counted(total),
            ))
        }
    }
}

impl<A> Default for DataSource<A> {
    /// Unnamed settings that enable record lookups and the default list.
    fn default() -> Self {
        Self {
            name: None,
            reads: Reads::new(),
            attributes: None,
            record_title_attribute: None,
            list: None,
            records: None,
            create: None,
            update: None,
            delete: None,
        }
    }
}

impl<A> fmt::Debug for DataSource<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("DataSource")
            .field("name", &self.name)
            .field("enabled", &self.reads.enabled)
            .field("lists", &self.reads.lists)
            .finish_non_exhaustive()
    }
}

/// How [`Resource::data_source`] changes the resource's data source.
pub trait DataSourceConfiguration<A> {
    #[doc(hidden)]
    fn configure(self, current: DataSource<A>) -> DataSource<A>;
}

impl<A> DataSourceConfiguration<A> for DataSource<A> {
    fn configure(self, _: DataSource<A>) -> DataSource<A> {
        self
    }
}

impl<A> DataSourceConfiguration<A> for bool {
    fn configure(self, current: DataSource<A>) -> DataSource<A> {
        current.enabled(self)
    }
}

impl<A, F: FnOnce(DataSource<A>) -> DataSource<A>> DataSourceConfiguration<A> for F {
    fn configure(self, current: DataSource<A>) -> DataSource<A> {
        self(current.enabled(true))
    }
}

// Capture the typed read before registration erases the model and caller.
pub(super) struct Exposure<M: ResourceRecord, A> {
    pub(super) settings: DataSource<A>,
    pub(super) read: ReadData<M, A>,
}

struct DataFields<A> {
    declared: BTreeSet<&'static str>,
    cases: Vec<Attribute<A>>,
    paths: Vec<&'static str>,
    related_cases: BTreeMap<&'static str, Arc<crate::Attribute>>,
}

impl<M: ResourceRecord, A> Resource<M, A> {
    /// The data source settings, while the data source is enabled.
    pub(super) fn enabled_data_source(&self) -> Option<&DataSource<A>> {
        self.data_source
            .as_ref()
            .map(|source| &source.settings)
            .filter(|source| source.reads.enabled)
    }

    /// Labels data source options by this field or model column, falling back to the record
    /// key. Option searches match it.
    #[must_use]
    pub fn record_title_attribute(mut self, name: impl Into<AttributeName>) -> Self {
        self.record_title_attribute = Some(name.into());
        self
    }
}

impl<M: Model, A> Resource<M, A> {
    /// Data reads offer only declared cases. Manual declarations also restrict related paths.
    fn readable_data(&self, access: &A, paths: &[&'static str]) -> laravel::Result<DataFields<A>> {
        let mut fields = DataFields {
            declared: BTreeSet::new(),
            cases: Vec::new(),
            paths: paths.to_vec(),
            related_cases: BTreeMap::new(),
        };
        let Some(attributes) = &self.attributes else {
            return Ok(fields);
        };
        let mut related = Vec::new();
        fields.declared = Attributes::readable::<M>(Some(attributes), access, None, |attribute| {
            let name = attribute.field.name;
            if name.contains('.') {
                related.push(name);
                if let Some(case) = &attribute.case {
                    fields.related_cases.insert(name, Arc::clone(case));
                }
            } else if attribute.case.is_some()
                && !self
                    .table
                    .as_ref()
                    .is_some_and(|(table, _)| table.has_aggregate(name))
            {
                let mut field = Attribute::new(attribute.field);
                field.case.clone_from(&attribute.case);
                field.sortable.clone_from(&attribute.sortable);
                field.searchable.clone_from(&attribute.searchable);
                fields.cases.push(field);
            }
            Ok(())
        })?;
        if !attributes.from_enum {
            fields.paths.retain(|path| related.contains(path));
        }
        Ok(fields)
    }
}

impl<M: ResourceRecord, A> Resource<M, A> {
    pub(super) fn validate_data_source(&self) {
        let Some(source) = self
            .data_source
            .as_ref()
            .filter(|source| source.settings.reads.enabled)
        else {
            return;
        };
        if let Some(title) = &self.record_title_attribute {
            title
                .resolve::<M>()
                .unwrap_or_else(|error| panic!("{error}"));
        }
        let mut seen = BTreeSet::new();
        for &name in &source.settings.reads.lists {
            assert!(seen.insert(name), "duplicate data source list [{name}]");
            assert!(
                self.lists.contains_key(name),
                "unknown data source list [{name}] on resource [{}]",
                self.slug
            );
        }
    }

    pub(super) fn data_routes(
        self: Arc<Self>,
        route: &mut Router,
        prefix: &str,
        panel: &Arc<Settings>,
    ) where
        A: 'static,
    {
        let Some(source) = self
            .data_source
            .as_ref()
            .filter(|source| source.settings.reads.enabled)
        else {
            return;
        };
        let read = source.read;
        let url = format!("{prefix}/_data/{}", self.route_path());
        let panel = Arc::clone(panel);
        route
            .post(&url, move |request: Request| {
                let resource = Arc::clone(&self);
                let context = Context::new(request, Arc::clone(&panel));
                async move {
                    resource.resolve_parents(&context, false).await?;
                    respond(read(&resource, &context).await)
                }
            })
            .middleware(LimitBody::bytes(MAX_METHOD_BODY));
    }
}

impl<M: Model + Serialize, A: Send + Sync + 'static> Resource<M, A> {
    /// Enables, disables or configures reads from views built in the browser, as the
    /// authenticated request user. A closure adjusts the current settings; a
    /// [`DataSource`] replaces them.
    ///
    /// # Panics
    /// Panics if the settings name the source or set its attribute cases or record title,
    /// which belong on the resource.
    #[must_use]
    pub fn data_source(mut self, source: impl DataSourceConfiguration<A>) -> Self
    where
        A: Authenticatable,
    {
        let current = self.data_source.map_or_else(
            || DataSource::default().enabled(false),
            |exposure| exposure.settings,
        );
        let settings = source.configure(current);
        assert!(
            settings.name.is_none()
                && settings.attributes.is_none()
                && settings.record_title_attribute.is_none()
                && settings.list.is_none()
                && settings.records.is_none()
                && settings.create.is_none()
                && settings.update.is_none()
                && settings.delete.is_none(),
            "set the attribute cases, record title and lists on the resource, which names and reads its own data source"
        );
        self.data_source = Some(Exposure {
            settings,
            read: |resource, context| {
                Box::pin(async move {
                    // A guest learns nothing about the body it sent.
                    let user = request_user::<A>(context.request()).await?;
                    let request = DataRequest::from_request(context.request())?;
                    resource.read_data(context, &user, request).await
                })
            },
        });
        self
    }

    #[expect(
        clippy::too_many_lines,
        reason = "lookups, labels, options and lists share the offered attributes and title"
    )]
    async fn read_data(
        &self,
        context: &Context,
        access: &A,
        request: DataRequest,
    ) -> laravel::Result<Value> {
        let source = &self.data_source.as_ref().expect("data source").settings;
        let only = if request.key.is_some() {
            source.reads.record_fields()
        } else {
            source.reads.only.clone()
        };
        // Every named path needs an allowed relationship, even one the caller can't read.
        let paths: Vec<_> = only
            .iter()
            .flatten()
            .map(|field| field.name)
            .filter(|name| name.contains('.'))
            .collect();
        let DataFields {
            declared,
            cases,
            paths: readable_paths,
            related_cases,
        } = self.readable_data(access, &paths)?;
        let offered: Vec<_> = cases
            .iter()
            .map(|attribute| attribute.field.name)
            .chain(readable_paths.iter().copied())
            .collect();
        let title = match &self.record_title_attribute {
            Some(title) => {
                let title = title.resolve::<M>()?;
                offered
                    .iter()
                    .copied()
                    .find(|name| *name == title && allows(only.as_deref(), name))
            }
            None => None,
        };

        if let Some(key) = &request.key {
            if !source.reads.record {
                return Err(laravel::abort(404));
            }
            let allowed: Vec<_> = offered
                .iter()
                .copied()
                .filter(|name| allows(only.as_deref(), name))
                .collect();
            let attributes = request.select_attributes(&allowed)?;
            let plan = DisplayPlan::data(
                context,
                self,
                access,
                BTreeSet::new(),
                &paths,
                related_cases,
                |path| attributes.contains(&path),
            )?;
            let key = record_key::<M>(key).or_abort(404)?;
            let model = self
                .find_viewable(access, key, false)
                .await?
                .or_abort(404)?;
            let fields = cases
                .iter()
                .filter(|attribute| attributes.contains(&attribute.field.name))
                .map(|attribute| {
                    Ok(SelectedField::new(attribute.field)?.with_case(attribute.case.clone()))
                })
                .collect::<laravel::Result<Vec<_>>>()?;
            let mut record = project(&model, &fields)?;
            SelectedField::hide_denied(&fields, &model, &mut record.attributes).await?;
            plan.project_related(
                std::slice::from_ref(&model),
                std::slice::from_mut(&mut record),
                true,
                None,
            )
            .await?;
            return Ok(json!({ "record": ordered(&record, &attributes) }));
        }

        let published = match &request.list {
            None => source.reads.has_default_list() && self.list.is_some(),
            Some(name) => source.reads.lists.contains(&name.as_str()),
        };
        if !published {
            return Err(laravel::abort(404));
        }
        // Each case decides whether the caller may list, sort or filter by its value, and
        // view it for each record.
        let visible = cases
            .iter()
            .map(|attribute| attribute.field.name)
            .collect::<BTreeSet<_>>();
        let readable = Attributes::from(cases);
        let paginate = |keys, title| {
            let query = self
                .paginate(access)
                .with_context(context)
                .narrowed_by(&source.reads)
                .for_data(DataSelection {
                    declared: &declared,
                    attributes: &readable,
                    keys,
                    title,
                    options: request.has_options || request.option_labels.is_some(),
                });
            match &request.list {
                Some(name) => query.list(name.clone()),
                None => query,
            }
        };
        if let Some(labels) = &request.option_labels {
            self.authorize_view_any(access).await?;
            let query = paginate(None, None);
            let title = listed_title(&query, title).await?;
            let list = query
                .layers()?
                .resolve(access, 1, None, &[5, 10, 25, 50], false)?;
            let per_page = list.sizes.iter().copied().max().unwrap_or(10);
            if labels.len() as u64 > per_page {
                return Err(super::invalid_selection("optionLabels"));
            }
            let keys = labels
                .iter()
                .filter_map(|key| record_key::<M>(key))
                .collect();
            let plan = DisplayPlan::data(
                context,
                self,
                access,
                visible,
                &paths,
                related_cases,
                |_| false,
            )?;
            let (page, _, _) = paginate(Some(keys), None)
                .per_page(per_page)
                .read(Some(&plan))
                .await?;
            let labels: Map<_, _> = page
                .items()
                .iter()
                .map(|record| {
                    let key = record.key.to_string();
                    let label = title_label(&record.attributes, title, &key);
                    (key, label.into())
                })
                .collect();
            return Ok(json!({ "optionLabels": labels }));
        }

        if request.has_options {
            self.authorize_view_any(access).await?;
            let title = listed_title(&paginate(None, None), title).await?;
            if request.option_search.is_some() && title.is_none() {
                return Ok(json!({ "options": [], "hasMore": false }));
            }
            let plan = DisplayPlan::data(
                context,
                self,
                access,
                visible,
                &paths,
                related_cases,
                |_| false,
            )?;
            let (page, _, _) = paginate(
                None,
                title.map(|title| (title, request.option_search.clone())),
            )
            .page(request.page)
            .read(Some(&plan))
            .await?;
            let options: Vec<_> = page
                .items()
                .iter()
                .map(|record| {
                    let key = record.key.to_string();
                    let label = title_label(&record.attributes, title, &key);
                    json!({ "value": key, "label": label })
                })
                .collect();
            return Ok(json!({
                "options": options,
                "hasMore": page.has_more_pages(),
            }));
        }

        let mut query = paginate(None, None).page(request.page);
        if let Some(cursor) = &request.cursor {
            query = query.cursor(cursor);
        }
        if let Some(size) = request.per_page {
            query = query.per_page(size);
        }
        if let Some(sort) = &request.sort {
            query = query.sort(sort.clone()).direction(request.direction);
        }
        if let Some(id) = &request.grouping.id {
            query = query.grouping(id);
        }
        if let Some(direction) = request.grouping.direction {
            query = query.grouping_direction(direction);
        }
        for (name, value) in &request.filters {
            query = query.filter(name.clone(), value.clone());
        }
        if let Some(term) = &request.search {
            query = query.search(term);
        }
        for (name, term) in &request.column_searches {
            query = query.column_search(name, term);
        }
        let layers = query.layers()?;
        let mut related = Vec::new();
        for path in readable_paths {
            if !layers.selects(path) {
                continue;
            }
            if let Some(case) = related_cases.get(path)
                && !case
                    .view_authorization_response(None::<&M>)
                    .await?
                    .allowed()
            {
                continue;
            }
            related.push(path);
        }
        drop(layers);
        let plan = DisplayPlan::data(
            context,
            self,
            access,
            visible,
            &paths,
            related_cases,
            |path| {
                related.contains(&path)
                    && request
                        .attributes
                        .as_ref()
                        .is_none_or(|names| names.iter().any(|name| name == path))
            },
        )?;
        let (page, prepared, _) = query.read(Some(&plan)).await?;
        let fields = prepared.list.fields.unwrap_or_default();
        let selected: Vec<_> = offered
            .iter()
            .copied()
            .filter(|name| fields.contains(name) || related.contains(name))
            .collect();
        let attributes = request.select_attributes(&selected)?;
        let records: Vec<_> = page
            .items()
            .iter()
            .map(|record| ordered(record, &attributes))
            .collect();
        let mut response = json!({});
        response["records"] = Value::Array(records);
        if prepared.list.grouping.id.is_some() {
            prepared.list.grouping.append_to(&mut response);
        }
        page.pagination
            .append_to(&mut response, page.page, page.size);
        Ok(response)
    }
}

/// The title, if the list selects it and the caller may view it without a record. A list
/// that leaves it out labels its options by key.
async fn listed_title<M: Model + Serialize, A: Sync>(
    query: &Paginate<'_, M, A>,
    title: Option<&'static str>,
) -> laravel::Result<Option<&'static str>> {
    let (_, fields) = query.selection(&query.layers()?, None)?;
    let denied = SelectedField::denied(&fields, None).await?;
    Ok(title.filter(|title| {
        !denied.contains(title) && fields.iter().any(|field| field.column.field == *title)
    }))
}

/// Registers the data sources of the panel's resources under `path`.
pub(crate) fn panel_routes(route: &mut Router, path: &str, panel: &Arc<Settings>) {
    for resource in &panel.resources {
        Arc::clone(&resource.definition).data_routes(route, path.trim_end_matches('/'), panel);
    }
}

fn respond(result: laravel::Result<Value>) -> laravel::Result<Response> {
    match result {
        Ok(data) => Ok(([("cache-control", "private, no-store")], Json(data)).into_response()),
        Err(error) => match request::rejected(&error) {
            Some(parameter) => Ok((
                StatusCode::UNPROCESSABLE_ENTITY,
                Json(json!({ "message": crate::localization::get("filament-panels::resources/validation.invalid_data_request"), "parameter": parameter })),
            )
                .into_response()),
            None => Err(error),
        },
    }
}

fn allows(only: Option<&[AttributeName]>, name: &str) -> bool {
    only.is_none_or(|only| only.iter().any(|field| field.name == name))
}

pub(super) fn options(page: u64, per_page: u64, keys: Option<Vec<String>>) -> DataSourceOptions {
    DataSourceOptions {
        list_name: None,
        list: ListOptions::new(
            &ListSearch::<Context>::new(None),
            Map::new(),
            None,
            Direction::Asc,
            PaginationMode::Simple,
            page,
            per_page,
        ),
        search: None,
        keys,
    }
}

/// The model key the text names, if it formats back to the same text.
pub(crate) fn record_key<M: Model>(key: &str) -> Option<M::Key> {
    serde_json::from_value(Value::String(key.to_owned()))
        .or_else(|_| serde_json::from_str(key))
        .ok()
        .filter(|parsed: &M::Key| parsed.to_string() == key)
}

pub(super) fn data_record(record: &Record<String>) -> Value {
    let mut result = json!({ "key": record.key, "attributes": record.attributes });
    if let Some(group) = &record.group {
        result["group"] = json!(group);
    }
    result
}

/// The record with its viewable attributes in the requested order.
fn ordered<K: fmt::Display>(record: &Record<K>, names: &[&str]) -> Value {
    let attributes: Map<_, _> = names
        .iter()
        .filter_map(|&name| {
            let value = record.attributes.get(name).cloned()?;
            Some((name.to_owned(), value))
        })
        .collect();
    let mut result = json!({ "key": record.key.to_string(), "attributes": attributes });
    if let Some(group) = &record.group {
        result["group"] = json!(group);
    }
    result
}

pub(super) fn label(record: &Record<String>, title: Option<&str>) -> String {
    title_label(&record.attributes, title, &record.key)
}

/// The record title, or the key when the title is missing, blank or not text or a number.
pub(super) fn title_label(
    attributes: &Map<String, Value>,
    title: Option<&str>,
    key: &str,
) -> String {
    match title.and_then(|title| attributes.get(title)) {
        Some(Value::String(text)) if !text.is_empty() => text.clone(),
        Some(Value::Number(number)) => number.to_string(),
        _ => key.to_owned(),
    }
}
