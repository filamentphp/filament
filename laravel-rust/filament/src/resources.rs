//! Panel-local, scoped reads and actions on Laravel models.

#[cfg(feature = "agents")]
mod agent;
#[cfg(feature = "database")]
mod api;
#[cfg(feature = "database")]
mod attribute;
mod attribute_name;
#[cfg(feature = "database")]
mod data_source;
#[cfg(feature = "database")]
mod display;
pub mod filters;
#[cfg(feature = "database")]
pub(crate) mod global_search;
#[cfg(feature = "database")]
mod inspection;
#[cfg(feature = "database")]
pub mod pages;
mod pagination;
#[cfg(feature = "database")]
mod parent;
#[cfg(feature = "database")]
mod parent_resource_registration;
#[cfg(feature = "database")]
mod reads;
mod record_list;
#[cfg(feature = "database")]
mod record_selection;
#[cfg(feature = "database")]
pub mod relation_managers;
pub(crate) mod search;
#[cfg(feature = "database")]
pub(crate) mod source;

use std::fmt;
#[cfg(feature = "database")]
use std::{
    any::{Any, TypeId},
    collections::{BTreeMap, BTreeSet},
    future::IntoFuture,
    marker::PhantomData,
    pin::Pin,
    sync::{Arc, OnceLock, Weak},
};

use laravel::url::RouteParam;
#[cfg(feature = "database")]
use laravel::{
    OrAbort,
    auth::{Ability, Access, Authenticatable},
    crypt::Encrypter,
    db::{self, Builder, Condition, Value as DatabaseValue},
    http::Request,
    model::Model,
    str::Str,
};
#[cfg(feature = "database")]
use laravel_core::crypt::hmac;
use serde::Serialize;
use serde_json::{Map, Value};

#[cfg(feature = "database")]
use crate::actions::{Action, Actions, DeleteAction, Placement, RegisteredAction};
#[cfg(feature = "database")]
use crate::collaboration::audience::Policy;
#[cfg(feature = "agents")]
use crate::collaboration::audience::{Target, record_target};
#[cfg(feature = "database")]
use crate::forms::BoxFuture;
#[cfg(feature = "database")]
use crate::models::{TenantOwnership, TenantScope};
#[cfg(feature = "database")]
use crate::panel::auth::PanelUser;
#[cfg(feature = "database")]
use crate::panel::tenancy::Verified;
#[cfg(feature = "database")]
use crate::panel::{Public, Settings};
#[cfg(feature = "database")]
use crate::persistence::ModelPersistence;
#[cfg(feature = "database")]
use crate::realtime::{ListSubscription, Realtime};
#[cfg(feature = "database")]
use crate::schemas::presence::Participants;
#[cfg(feature = "database")]
use crate::subject::Instance;
#[cfg(feature = "database")]
use crate::tables::{Caller, ResolveAccess, Table};
use crate::tables::{Direction, PaginationMode, RecordGroup};
#[cfg(feature = "database")]
use crate::{Context, Page, Schema};
#[cfg(feature = "database")]
pub use api::Api;
#[cfg(feature = "agents")]
pub(crate) use api::tools::{Operation as ToolOperation, Spec as ToolSpec};
#[cfg(feature = "database")]
pub(crate) use api::{MEDIA_TYPE, Write, is_json_api_attribute, open_api, valid_segment};
#[cfg(feature = "database")]
use attribute::SelectedField;
#[cfg(feature = "database")]
pub use attribute::{Attribute, AttributeGroup, Attributes};
pub use attribute_name::{AttributeName, IntoAttributeNames, IntoRequirements};
#[cfg(feature = "database")]
pub(crate) use data_source::panel_routes as data_routes;
#[cfg(feature = "database")]
pub(crate) use data_source::record_key;
#[cfg(feature = "database")]
pub use data_source::{DataSource, DataSourceOptions};
#[cfg(feature = "database")]
pub use display::IntoRelationships;
#[cfg(feature = "database")]
pub(crate) use display::{Aggregate, DisplayPlan, DisplaySource, RelatedValues, Relationships};
#[cfg(feature = "database")]
pub use pagination::RecordPage;
pub(crate) use pagination::{CursorScope, Pagination};
#[cfg(feature = "database")]
pub(crate) use parent::{
    Ancestor, breadcrumbs as parent_breadcrumbs, current_route_key as current_parent_route_key,
    names_tool_parents, parent_title, resolve as resolve_parents,
    resolve_page as resolve_parent_page, verified_parent, with_origin_parents,
};
#[cfg(all(feature = "database", feature = "agents"))]
pub(crate) use parent::{OriginParents, with_tool_parents};
#[cfg(feature = "database")]
pub use parent_resource_registration::ParentResourceRegistration;
#[cfg(feature = "database")]
pub(crate) use reads::DefaultList;
#[cfg(feature = "database")]
pub(crate) use record_list::is_summary_id;
#[cfg(feature = "database")]
pub(crate) use record_list::{
    GroupValues, GroupWindow, ListQuery, ListSource, ListSummaries, ReadWithSummaries,
    RequestedSummaries, SummaryDisplay,
};
pub(crate) use record_list::{Grouping, GroupingRequest};
pub use record_list::{IntoDefaultGroup, IntoDefaultSort, IntoGroups, RecordList};
#[cfg(feature = "database")]
pub use record_list::{IntoSummaryIds, Paginate, Summarize};
pub(crate) use record_list::{ListLayers, ResolvedList, Sort};
#[cfg(feature = "database")]
pub(crate) use record_selection::{
    Destinations, Selectable, SelectionValues, Targets, selection_limit,
};
#[cfg(feature = "database")]
pub use record_selection::{RecordSelection, SelectRecords};

#[derive(Debug)]
pub(crate) struct InvalidSelection(pub(crate) String);

impl fmt::Display for InvalidSelection {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(formatter, "invalid selection for {}", self.0)
    }
}

impl std::error::Error for InvalidSelection {}

pub(crate) fn invalid_selection(field: impl Into<String>) -> laravel::Error {
    laravel::Error::new(422, InvalidSelection(field.into()))
}

#[cfg(feature = "database")]
pub(crate) async fn request_user<U: Authenticatable>(request: &Request) -> laravel::Result<U> {
    request.user::<U>().await?.or_abort(401)
}

#[cfg(feature = "database")]
pub(crate) fn request_extension<A: Send + Sync + 'static>(
    request: &Request,
) -> laravel::Result<&A> {
    request.extension::<A>().or_abort(403)
}

#[cfg(feature = "database")]
pub(crate) fn request_user_access<A: Authenticatable>(
    context: &Context,
) -> BoxFuture<'_, Caller<'_, A>> {
    Box::pin(async move { Ok(Caller::Owned(request_user(context.request()).await?)) })
}

#[cfg(feature = "database")]
fn request_extension_access<A: Send + Sync + 'static>(
    context: &Context,
) -> BoxFuture<'_, Caller<'_, A>> {
    Box::pin(async move { Ok(Caller::Borrowed(request_extension(context.request())?)) })
}

#[cfg(feature = "database")]
type Scope<M, A> = Box<dyn Fn(&A, Builder<M>) -> Builder<M> + Send + Sync>;
#[cfg(feature = "database")]
type Version<M, A> = Box<dyn Fn(&A, &M) -> laravel::Result<Value> + Send + Sync>;
#[cfg(feature = "database")]
type ConfigureTable<A> = Arc<dyn Fn(Table<A>) -> Table<A> + Send + Sync>;
#[cfg(feature = "database")]
type EmbeddedTable<M, A> = for<'a> fn(&'a Resource<M, A>, &'a Context) -> BoxFuture<'a, Schema>;
/// The registered resource, and whether a panel registered it, filled at registration.
#[cfg(feature = "database")]
pub(crate) type PanelRegistration<M, A> = Arc<OnceLock<(Weak<Resource<M, A>>, bool)>>;
/// The list channel of the resource with this slug, or `None` for a viewer who can't view its
/// records.
#[cfg(feature = "database")]
pub(crate) type ListChannel = for<'a> fn(&'a Context, &'a str) -> BoxFuture<'a, Option<String>>;
#[cfg(feature = "database")]
type AuthorizeResource<A> = Box<dyn Fn(&A) -> BoxFuture<'_, Access> + Send + Sync>;
#[cfg(feature = "database")]
type AuthorizeRecord<M, A> =
    Box<dyn for<'a> Fn(&'a A, &'a M) -> BoxFuture<'a, Access> + Send + Sync>;

/// A fixed value or a callback evaluated for the current caller.
pub struct Rule<A, T>(
    pub(crate) Box<dyn Fn(&A) -> T + Send + Sync>,
    /// The fixed value, or `None` for a callback.
    pub(crate) Option<T>,
);

impl<A, T> fmt::Debug for Rule<A, T> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Rule").finish_non_exhaustive()
    }
}

impl<A> From<bool> for Rule<A, bool> {
    fn from(value: bool) -> Self {
        Self(Box::new(move |_| value), Some(value))
    }
}

impl<A> From<bool> for Rule<A, Option<bool>> {
    fn from(value: bool) -> Self {
        Self(Box::new(move |_| Some(value)), Some(Some(value)))
    }
}

impl<A> From<String> for Rule<A, String> {
    fn from(value: String) -> Self {
        let fixed = value.clone();
        Self(Box::new(move |_| value.clone()), Some(fixed))
    }
}

impl<A> From<&str> for Rule<A, String> {
    fn from(value: &str) -> Self {
        value.to_owned().into()
    }
}

impl<A> From<u64> for Rule<A, u64> {
    fn from(value: u64) -> Self {
        Self(Box::new(move |_| value), Some(value))
    }
}

impl<A> From<u32> for Rule<A, u32> {
    fn from(value: u32) -> Self {
        Self(Box::new(move |_| value), Some(value))
    }
}

impl<A> From<usize> for Rule<A, usize> {
    fn from(value: usize) -> Self {
        Self(Box::new(move |_| value), Some(value))
    }
}

impl<A> From<Direction> for Rule<A, Direction> {
    fn from(direction: Direction) -> Self {
        Self(Box::new(move |_| direction), Some(direction))
    }
}

impl<A> From<PaginationMode> for Rule<A, PaginationMode> {
    fn from(mode: PaginationMode) -> Self {
        Self(Box::new(move |_| mode), Some(mode))
    }
}

#[cfg(feature = "database")]
impl<A> From<Condition> for Rule<A, Condition> {
    fn from(condition: Condition) -> Self {
        let fixed = condition.clone();
        Self(Box::new(move |_| condition.clone()), Some(fixed))
    }
}

impl<A, T, F: Fn(&A) -> T + Send + Sync + 'static> From<F> for Rule<A, T> {
    fn from(rule: F) -> Self {
        Self(Box::new(rule), None)
    }
}

/// A fixed or caller-dependent collection. `Kind` is inferred.
pub trait IntoItems<A, I, Kind> {
    #[doc(hidden)]
    fn collect_using<T: Clone + Send + Sync + 'static>(
        self,
        collect: fn(I) -> laravel::Result<T>,
    ) -> Rule<A, laravel::Result<T>>;
}

impl<A, I: IntoIterator> IntoItems<A, I, ()> for I {
    fn collect_using<T: Clone + Send + Sync + 'static>(
        self,
        collect: fn(I) -> laravel::Result<T>,
    ) -> Rule<A, laravel::Result<T>> {
        let items = collect(self).unwrap_or_else(|error| panic!("{error}"));
        Rule(Box::new(move |_| Ok(items.clone())), None)
    }
}

impl<A, I: IntoIterator + 'static, F: Fn(&A) -> I + Send + Sync + 'static> IntoItems<A, I, (I,)>
    for F
{
    fn collect_using<T: Clone + Send + Sync + 'static>(
        self,
        collect: fn(I) -> laravel::Result<T>,
    ) -> Rule<A, laravel::Result<T>> {
        Rule(Box::new(move |access| collect(self(access))), None)
    }
}

/// The storage and key types associated with a resource's record.
#[doc(hidden)]
#[cfg(feature = "database")]
pub trait ResourceRecord: Clone + Send + Sync + 'static {
    type Id: fmt::Debug + Send + Sync;
    type Provider: Send + Sync;
    type Mapping: Clone + Default + Send + Sync;

    fn hooks(mapping: &mut Self::Mapping) -> &mut crate::actions::WriteHooks<Self>;

    #[must_use]
    fn default_attributes<A>(_: &Self::Provider) -> Option<Attributes<A>> {
        None
    }

    #[must_use]
    fn allows_lookup(_: &Self::Provider) -> bool {
        true
    }

    #[must_use]
    fn allows_create(_: &Self::Provider) -> bool {
        true
    }

    #[must_use]
    fn allows_edit(_: &Self::Provider) -> bool {
        true
    }

    #[must_use]
    fn allows_delete(_: &Self::Provider) -> bool {
        true
    }
}

#[cfg(feature = "database")]
impl<M: Model> ResourceRecord for M {
    type Id = M::Key;
    type Provider = fn() -> Builder<M>;
    type Mapping = ModelPersistence<M>;

    fn hooks(mapping: &mut Self::Mapping) -> &mut crate::actions::WriteHooks<Self> {
        &mut mapping.hooks
    }
}

/// Scoped reads and actions for callers with verified application access `A`.
#[cfg(feature = "database")]
pub struct Resource<M: ResourceRecord, A> {
    pub(crate) identity: Arc<()>,
    pub(crate) slug: String,
    pages: pages::Pages<M, A>,
    query: M::Provider,
    is_scoped_to_tenant: bool,
    tenant_relationship: Option<String>,
    pub(crate) registration: PanelRegistration<M, A>,
    scopes: Vec<Scope<M, A>>,
    form: Schema,
    infolist: Schema,
    create: Option<AuthorizeResource<A>>,
    reorder: Option<AuthorizeResource<A>>,
    placements: BTreeMap<String, Placement<Self>>,
    view_any: Option<AuthorizeResource<A>>,
    view: Option<AuthorizeRecord<M, A>>,
    edit: Option<AuthorizeRecord<M, A>>,
    delete: Option<AuthorizeRecord<M, A>>,
    replicate: Option<AuthorizeRecord<M, A>>,
    participants: BTreeMap<Option<String>, Arc<dyn Participants>>,
    pub(crate) attributes: Option<Attributes<A>>,
    relationships: Option<Rule<A, display::Relationships<M>>>,
    queryable_relationships: Option<Rule<A, display::Relationships<M>>>,
    table: Option<(Arc<Table<A>>, ConfigureTable<A>)>,
    embedded_table: Option<EmbeddedTable<M, A>>,
    list_channel: Option<ListChannel>,
    table_access: Option<ResolveAccess<A>>,
    page_table: Option<fn(&Self) -> Table<A>>,
    pub(crate) list: Option<Arc<RecordList<A>>>,
    lists: BTreeMap<&'static str, Arc<RecordList<A>>>,
    pub(crate) actions: Actions,
    pub(crate) create_write: Option<Arc<M::Mapping>>,
    pub(crate) edit_write: Option<Arc<M::Mapping>>,
    pub(crate) delete_write: Option<Arc<DeleteAction<M, A>>>,
    version: Option<Version<M, A>>,
    api: Option<api::Exposure<M, A>>,
    default_api: OnceLock<Box<Api<A>>>,
    #[cfg(feature = "agents")]
    agent_tools: Option<api::tools::Handlers<M, A>>,
    record_title_attribute: Option<AttributeName>,
    global_search: global_search::Settings<A, M::Id>,
    data_source: Option<data_source::Exposure<M, A>>,
    pub(crate) parent: Option<parent::Parent<M>>,
}

#[cfg(feature = "database")]
impl<M: Model, A> Resource<M, A> {
    /// Starts with a default list and key-only results.
    ///
    /// Pass the model's query function, such as `Project::query`. Pagination uses the
    /// source's connection and conditions, not builder-specific reader/writer overrides.
    #[must_use]
    pub fn new(query: fn() -> Builder<M>) -> Self {
        Self::with_provider(query, M::META.name.plural().kebab(), M::META.name)
    }
}

#[cfg(feature = "database")]
impl<M: ResourceRecord, A> Resource<M, A> {
    fn with_provider(query: M::Provider, slug: String, label: &str) -> Self {
        Self {
            identity: Arc::new(()),
            slug,
            pages: pages::Pages::new(label),
            attributes: M::default_attributes(&query),
            query,
            is_scoped_to_tenant: true,
            tenant_relationship: None,
            registration: Arc::default(),
            scopes: Vec::new(),
            form: Schema::default(),
            infolist: Schema::default(),
            create: None,
            reorder: None,
            placements: BTreeMap::new(),
            view_any: None,
            view: None,
            edit: None,
            delete: None,
            replicate: None,
            participants: BTreeMap::new(),
            relationships: None,
            queryable_relationships: None,
            table: None,
            embedded_table: None,
            list_channel: None,
            table_access: None,
            page_table: None,
            list: Some(Arc::new(RecordList::new())),
            lists: BTreeMap::new(),
            actions: Actions::default(),
            create_write: None,
            edit_write: None,
            delete_write: None,
            version: None,
            api: None,
            default_api: OnceLock::new(),
            #[cfg(feature = "agents")]
            agent_tools: None,
            record_title_attribute: None,
            global_search: global_search::Settings::default(),
            data_source: None,
            parent: None,
        }
    }

    /// Overrides the plural, kebab-case model name used for panel lookup.
    #[must_use]
    pub fn slug(mut self, slug: impl Into<String>) -> Self {
        self.slug = slug.into();
        self
    }

    /// Restores the slug inferred from the model name.
    #[must_use]
    pub fn without_slug(self) -> Self
    where
        M: Model,
    {
        self.slug(M::META.name.plural().kebab())
    }

    /// Whether the panel's tenant restricts this resource. Defaults to `true`.
    #[must_use]
    pub fn scope_to_tenant(mut self, condition: bool) -> Self {
        self.is_scoped_to_tenant = condition;
        self
    }

    /// Overrides the model's ownership relationship for this resource only.
    #[must_use]
    pub fn tenant_ownership_relationship_name(mut self, name: impl Into<String>) -> Self
    where
        M: Model,
    {
        self.tenant_relationship = Some(name.into());
        self
    }

    /// Restores the model's ownership relationship for this resource.
    #[must_use]
    pub fn without_tenant_ownership_relationship_name(mut self) -> Self {
        self.tenant_relationship = None;
        self
    }

    /// Adds a restriction to every lookup and list. Each callback gets a fresh query.
    #[must_use]
    pub fn modify_query_using(
        mut self,
        scope: impl Fn(&A, Builder<M>) -> Builder<M> + Send + Sync + 'static,
    ) -> Self
    where
        M: Model,
    {
        self.scopes.push(Box::new(scope));
        self
    }

    /// Checks a policy method before either a lookup or a list query.
    #[must_use]
    pub fn authorize_resource_using<Marker: 'static>(
        mut self,
        authorize: impl Ability<A, (), Marker> + 'static,
    ) -> Self {
        self.view_any = Some(Box::new(move |access| {
            Box::pin(authorize.check(Some(access), ()))
        }));
        self
    }

    /// Sets the default schema for record forms.
    #[must_use]
    pub fn form(mut self, schema: impl Into<Schema>) -> Self {
        self.form = schema.into();
        self
    }

    /// Returns the resource's default form schema.
    #[must_use]
    pub fn get_form(&self) -> Schema {
        self.form.clone()
    }

    /// Sets the read-only schema used instead of the form when viewing a record.
    #[must_use]
    pub fn infolist(mut self, schema: impl Into<Schema>) -> Self {
        self.infolist = schema.into();
        self
    }

    /// Returns the resource's infolist, empty by default.
    #[must_use]
    pub fn get_infolist(&self) -> Schema {
        self.infolist.clone()
    }

    /// Restores the form as the default when viewing a record.
    #[must_use]
    pub fn without_infolist(self) -> Self {
        self.infolist(Schema::default())
    }

    /// Checks the create policy in addition to resource access.
    #[must_use]
    pub fn authorize_create_using<Marker: 'static>(
        mut self,
        authorize: impl Ability<A, (), Marker> + 'static,
    ) -> Self {
        self.create = Some(Box::new(move |access| {
            Box::pin(authorize.check(Some(access), ()))
        }));
        self
    }

    /// Returns the create decision, allowing creation if no create policy is configured.
    ///
    /// # Errors
    /// Returns the policy error if it could not decide.
    pub async fn create_authorization_response(&self, access: &A) -> laravel::Result<Access> {
        if !M::allows_create(&self.query) {
            return Ok(Access::deny_with_status(403));
        }
        match &self.create {
            Some(authorize) => authorize(access).await,
            None => Ok(Access::allow()),
        }
    }

    /// Whether the create policy allows this caller.
    ///
    /// # Errors
    /// Returns the policy error if it could not decide.
    pub async fn can_create(&self, access: &A) -> laravel::Result<bool> {
        Ok(self.create_authorization_response(access).await?.allowed())
    }

    /// Enforces the create policy.
    ///
    /// # Errors
    /// Returns the original denial or policy error.
    pub async fn authorize_create(&self, access: &A) -> laravel::Result<()> {
        self.create_authorization_response(access)
            .await?
            .authorize()
    }

    /// Checks a policy method before offering or saving a change of order.
    #[must_use]
    pub fn authorize_reorder_using<Marker: 'static>(
        mut self,
        authorize: impl Ability<A, (), Marker> + 'static,
    ) -> Self {
        self.reorder = Some(Box::new(move |access| {
            Box::pin(authorize.check(Some(access), ()))
        }));
        self
    }

    /// Returns the reorder decision, allowing reordering if no policy was configured.
    ///
    /// # Errors
    /// Returns the policy error if it could not decide.
    pub async fn reorder_authorization_response(&self, access: &A) -> laravel::Result<Access> {
        match &self.reorder {
            Some(authorize) => authorize(access).await,
            None => Ok(Access::allow()),
        }
    }

    /// Whether this caller may reorder records.
    ///
    /// # Errors
    /// Returns the policy error if it could not decide.
    pub async fn can_reorder(&self, access: &A) -> laravel::Result<bool> {
        Ok(self.reorder_authorization_response(access).await?.allowed())
    }

    /// Enforces the reorder policy.
    ///
    /// # Errors
    /// Returns the original denial or policy error.
    pub async fn authorize_reorder(&self, access: &A) -> laravel::Result<()> {
        self.reorder_authorization_response(access)
            .await?
            .authorize()
    }

    /// Checks a policy method for each lookup by key. This does not filter lists.
    #[must_use]
    pub fn authorize_record_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, &'a M, Marker> + 'static,
    ) -> Self {
        self.view = Some(Box::new(move |access, model| {
            Box::pin(authorize.check(Some(access), model))
        }));
        self
    }
}

#[cfg(feature = "database")]
impl<M: Model, A> Resource<M, A> {
    /// Checks the unnamed record audience for this model across the panel.
    #[must_use]
    pub fn authorize_participant_using<User, F, Fut, Decision>(self, authorize: F) -> Self
    where
        User: Model + Authenticatable<Id = <User as Model>::Key>,
        F: Fn(Context, User) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Decision>> + Send + 'static,
        Decision: Into<Access>,
    {
        self.participant_check(None, authorize)
    }

    /// Checks a named record audience for this model across the panel.
    #[must_use]
    pub fn authorize_named_participant_using<User, F, Fut, Decision>(
        self,
        name: impl Into<String>,
        authorize: F,
    ) -> Self
    where
        User: Model + Authenticatable<Id = <User as Model>::Key>,
        F: Fn(Context, User) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Decision>> + Send + 'static,
        Decision: Into<Access>,
    {
        self.participant_check(Some(name.into()), authorize)
    }

    /// Removes this resource's check for the unnamed audience.
    #[must_use]
    pub fn without_authorize_participant_using(mut self) -> Self {
        self.participants.remove(&None);
        self
    }

    /// Removes this resource's check for one named audience.
    #[must_use]
    pub fn without_authorize_named_participant_using(mut self, name: impl Into<String>) -> Self {
        self.participants.remove(&Some(name.into()));
        self
    }

    fn participant_check<User, F, Fut, Decision>(
        mut self,
        name: Option<String>,
        authorize: F,
    ) -> Self
    where
        User: Model + Authenticatable<Id = <User as Model>::Key>,
        F: Fn(Context, User) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Decision>> + Send + 'static,
        Decision: Into<Access>,
    {
        let policy: Policy<User> = Arc::new(move |context, participant| {
            let decision = authorize(context, participant);
            Box::pin(async move { decision.await.map(Into::into) })
        });
        self.participants.insert(name, Arc::new(policy));
        self
    }
}

#[cfg(feature = "database")]
impl<M: ResourceRecord, A> Resource<M, A> {
    /// Returns the resource policy's decision, allowing access if no policy was configured.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn view_any_authorization_response(&self, access: &A) -> laravel::Result<Access> {
        match &self.view_any {
            Some(authorize) => authorize(access).await,
            None => Ok(Access::allow()),
        }
    }

    /// Whether the caller may access this resource.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn can_view_any(&self, access: &A) -> laravel::Result<bool> {
        Ok(self
            .view_any_authorization_response(access)
            .await?
            .allowed())
    }

    /// Enforces the resource policy.
    ///
    /// # Errors
    /// Returns the original denial or policy error.
    pub async fn authorize_view_any(&self, access: &A) -> laravel::Result<()> {
        self.view_any_authorization_response(access)
            .await?
            .authorize()
    }

    /// Returns the policy decision for a loaded record, independently of resource access.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn view_authorization_response(
        &self,
        access: &A,
        record: &M,
    ) -> laravel::Result<Access> {
        match &self.view {
            Some(authorize) => authorize(access, record).await,
            None => Ok(Access::allow()),
        }
    }

    /// Whether the record policy allows the caller to view this record.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn can_view(&self, access: &A, record: &M) -> laravel::Result<bool> {
        Ok(self
            .view_authorization_response(access, record)
            .await?
            .allowed())
    }

    /// Enforces the record policy independently of resource access.
    ///
    /// # Errors
    /// Returns the original denial or policy error.
    pub async fn authorize_view(&self, access: &A, record: &M) -> laravel::Result<()> {
        self.view_authorization_response(access, record)
            .await?
            .authorize()
    }

    /// Checks the update policy when opening an edit form and again before saving.
    #[must_use]
    pub fn authorize_edit_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, &'a M, Marker> + 'static,
    ) -> Self {
        self.edit = Some(Box::new(move |access, model| {
            Box::pin(authorize.check(Some(access), model))
        }));
        self
    }

    /// Returns the update decision, allowing edits if no policy was configured.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn edit_authorization_response(
        &self,
        access: &A,
        record: &M,
    ) -> laravel::Result<Access> {
        if !M::allows_edit(&self.query) {
            return Ok(Access::deny_with_status(403));
        }
        match &self.edit {
            Some(authorize) => authorize(access, record).await,
            None => Ok(Access::allow()),
        }
    }

    /// Whether the update policy allows this caller to edit the record.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn can_edit(&self, access: &A, record: &M) -> laravel::Result<bool> {
        Ok(self
            .edit_authorization_response(access, record)
            .await?
            .allowed())
    }

    /// Enforces the update policy independently of resource access.
    ///
    /// # Errors
    /// Returns the original denial or policy error.
    pub async fn authorize_edit(&self, access: &A, record: &M) -> laravel::Result<()> {
        self.edit_authorization_response(access, record)
            .await?
            .authorize()
    }

    /// Checks a policy method before deleting a record.
    #[must_use]
    pub fn authorize_delete_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, &'a M, Marker> + 'static,
    ) -> Self {
        self.delete = Some(Box::new(move |access, model| {
            Box::pin(authorize.check(Some(access), model))
        }));
        self
    }

    /// Returns the delete decision, allowing deletion if no policy was configured.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn delete_authorization_response(
        &self,
        access: &A,
        record: &M,
    ) -> laravel::Result<Access> {
        if !M::allows_delete(&self.query) {
            return Ok(Access::deny_with_status(403));
        }
        match &self.delete {
            Some(authorize) => authorize(access, record).await,
            None => Ok(Access::allow()),
        }
    }

    /// Whether the delete policy allows the caller to delete this record.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn can_delete(&self, access: &A, record: &M) -> laravel::Result<bool> {
        Ok(self
            .delete_authorization_response(access, record)
            .await?
            .allowed())
    }

    /// Enforces the delete policy independently of resource access.
    ///
    /// # Errors
    /// Returns the original denial or policy error.
    pub async fn authorize_delete(&self, access: &A, record: &M) -> laravel::Result<()> {
        self.delete_authorization_response(access, record)
            .await?
            .authorize()
    }

    /// Checks a policy method before copying a record, in addition to its view and create
    /// policies.
    #[must_use]
    pub fn authorize_replicate_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, &'a M, Marker> + 'static,
    ) -> Self {
        self.replicate = Some(Box::new(move |access, model| {
            Box::pin(authorize.check(Some(access), model))
        }));
        self
    }

    /// Returns the replicate decision, allowing copies if no policy was configured.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn replicate_authorization_response(
        &self,
        access: &A,
        record: &M,
    ) -> laravel::Result<Access> {
        match &self.replicate {
            Some(authorize) => authorize(access, record).await,
            None => Ok(Access::allow()),
        }
    }

    /// Whether the replicate policy allows the caller to copy this record.
    ///
    /// # Errors
    /// Returns the policy's error if it failed to decide.
    pub async fn can_replicate(&self, access: &A, record: &M) -> laravel::Result<bool> {
        Ok(self
            .replicate_authorization_response(access, record)
            .await?
            .allowed())
    }

    /// Enforces the replicate policy independently of resource access.
    ///
    /// # Errors
    /// Returns the original denial or policy error.
    pub async fn authorize_replicate(&self, access: &A, record: &M) -> laravel::Result<()> {
        self.replicate_authorization_response(access, record)
            .await?
            .authorize()
    }

    /// Replaces the attributes with `ProjectAttribute::VARIANTS`, a list of attributes or
    /// groups, or a callback evaluated per read. API reads require a declaration.
    #[must_use]
    pub fn attributes(mut self, attributes: impl Into<Attributes<A>>) -> Self {
        self.attributes = Some(attributes.into());
        self
    }

    /// Restores the source's attributes or, on a model, removes API reads and
    /// restores table attribute inference for direct reads.
    #[must_use]
    pub fn without_attributes(mut self) -> Self {
        self.attributes = M::default_attributes(&self.query);
        self
    }
}

#[cfg(feature = "database")]
impl<M: Model, A> Resource<M, A> {
    /// Configures the table that [`get_table()`](Self::get_table) returns, which also supplies
    /// the default attributes and list settings for direct reads, not the API. The callback
    /// receives a table without columns.
    ///
    /// # Panics
    /// Panics when the table supplies its own records or list.
    #[must_use]
    pub fn table(mut self, configure: impl Fn(Table<A>) -> Table<A> + Send + Sync + 'static) -> Self
    where
        M: Serialize,
        A: Send + Sync + 'static,
    {
        let table = configure(Table::default());
        table.validate_definition();
        self.table = Some((Arc::new(table), Arc::new(configure)));
        self.embedded_table = Some(|resource, context| {
            Box::pin(async move {
                let access = resource.table_caller();
                resource
                    .authorize_view_any(&*access(context).await?)
                    .await?;
                resource.list.as_ref().or_abort(404)?;
                let table = resource.page_table.map_or_else(
                    || resource.table_for(None, access),
                    |get_table| get_table(resource),
                );
                if !table.is_embeddable(context).await? {
                    return Err(laravel::abort(404));
                }
                Ok(Schema::new([table]))
            })
        });
        self.list_channel = Some(|context, slug| {
            Box::pin(async move {
                let resource = context.panel.resource::<M, A>(slug)?;
                let access = match resource.table_caller()(context).await {
                    Ok(access) => access,
                    Err(error) if matches!(error.status().as_u16(), 401 | 403) => return Ok(None),
                    Err(error) => return Err(error),
                };
                if !resource.can_view_any(&access).await? {
                    return Ok(None);
                }
                Realtime::list_channel::<M>(context, slug).await.map(Some)
            })
        });
        self
    }

    /// The caller that reads the resource's table: the page's access, or else the panel user
    /// or the request's access.
    fn table_caller(&self) -> ResolveAccess<A>
    where
        A: Send + Sync + 'static,
    {
        self.table_access.unwrap_or(|context| {
            if let Some(user) = context.request().extension::<PanelUser<A>>() {
                Box::pin(async move { Ok(Caller::Borrowed(&user.0)) })
            } else {
                request_extension_access(context)
            }
        })
    }

    /// Removes the table, restoring key-only attributes unless they're declared.
    #[must_use]
    pub fn without_table(mut self) -> Self {
        self.table = None;
        self.embedded_table = None;
        self.list_channel = None;
        self
    }

    /// Returns the resource's table for its default list, reading as the authenticated request
    /// user. The table's query reads through the resource registered with this slug on the
    /// request's panel, so its restrictions and tenancy apply.
    ///
    /// # Panics
    /// Panics if the resource has no default list.
    #[must_use]
    pub fn get_table(&self) -> Table<A>
    where
        M: Serialize,
        A: Authenticatable,
    {
        self.table_for(None, request_user_access::<A>)
            .bind_resource_actions(self)
    }

    /// Returns the resource's table like [`get_table()`](Self::get_table), for a named list.
    /// Its default key is the slug and list name, such as `projects:open`.
    ///
    /// # Panics
    /// Panics if the list isn't defined.
    #[must_use]
    pub fn get_table_for_list(&self, name: &str) -> Table<A>
    where
        M: Serialize,
        A: Authenticatable,
    {
        self.table_for(Some(name), request_user_access::<A>)
            .bind_resource_actions(self)
    }

    /// Returns the resource's table like [`get_table()`](Self::get_table), using verified
    /// access added to the request by middleware.
    ///
    /// # Panics
    /// Panics if the resource has no default list.
    #[must_use]
    pub fn get_table_from_extension(&self) -> Table<A>
    where
        M: Serialize,
        A: Send + Sync + 'static,
    {
        self.table_for(None, request_extension_access::<A>)
    }

    /// Returns the resource's table like [`get_table_for_list()`](Self::get_table_for_list),
    /// using verified access added to the request by middleware.
    ///
    /// # Panics
    /// Panics if the list isn't defined.
    #[must_use]
    pub fn get_table_for_list_from_extension(&self, name: &str) -> Table<A>
    where
        M: Serialize,
        A: Send + Sync + 'static,
    {
        self.table_for(Some(name), request_extension_access::<A>)
    }

    fn table_for(&self, list: Option<&str>, access: ResolveAccess<A>) -> Table<A>
    where
        M: Serialize,
        A: Send + Sync + 'static,
    {
        if let Err(error) = self.list_layers(list) {
            panic!("{error}");
        }
        let mut table = match &self.table {
            Some((_, configure)) => configure(Table::default()),
            None => Table::default(),
        };
        table.validate_definition();
        table.component.key.get_or_insert_with(|| match list {
            Some(name) => format!("{}:{name}", self.slug),
            None => self.slug.clone(),
        });
        table.plural_model_label = Some(self.plural_label());
        table.resource_defaults = Some(Arc::new(std::mem::take(&mut table.defaults)));
        table.named = list.map(|name| Arc::clone(&self.lists[name]));
        table.default_list.clone_from(&self.list);
        table.access = Some(access);
        let slug = self.slug.clone();
        let channel_slug = slug.clone();
        table.component.list_subscription = Some(Arc::new(ListSubscription {
            authorize: (move |context: Context| {
                let slug = slug.clone();
                async move {
                    let resource = context.panel.resource::<M, A>(&slug)?;
                    let caller = access(&context).await?;
                    resource.authorize_view_any(&caller).await
                }
            })
            .into(),
            channel: (move |context: Context| {
                let slug = channel_slug.clone();
                async move { Realtime::list_channel::<M>(&context, &slug).await }
            })
            .into(),
        }));
        table.read_resource::<M>(self.slug.clone(), list.map(str::to_owned))
    }

    fn readable_attributes(&self) -> (Option<&Attributes<A>>, Option<&Table<A>>) {
        let table = self.table.as_ref().map(|(table, _)| table.as_ref());
        (
            self.attributes
                .as_ref()
                .or_else(|| table.map(|table| &table.attributes)),
            table,
        )
    }

    pub(crate) async fn history_attributes(
        &self,
        access: &A,
        model: &M,
    ) -> laravel::Result<crate::history::HistoryAttributes>
    where
        M: Serialize,
    {
        let fields = Attributes::record_fields(self.readable_attributes(), access, None)?;
        let mut values = project(model, &fields)?.attributes;
        SelectedField::hide_denied(&fields, model, &mut values).await?;
        Ok(fields
            .into_iter()
            .filter_map(|field| {
                let name = field.column.field;
                Some((name, (values.remove(name)?, field.case)))
            })
            .collect())
    }

    // A form declares its own columns. Only explicit resource attributes limit them,
    // not the columns selected for the list page.
    pub(crate) async fn form_columns(
        &self,
        access: &A,
        model: &M,
    ) -> laravel::Result<BTreeSet<&'static str>>
    where
        M: Serialize,
    {
        Self::action_form_columns(Some(self), access, model).await
    }

    pub(crate) async fn action_form_columns(
        resource: Option<&Self>,
        access: &A,
        model: &M,
    ) -> laravel::Result<BTreeSet<&'static str>>
    where
        M: Serialize,
    {
        let fields =
            if let Some(attributes) = resource.and_then(|resource| resource.attributes.as_ref()) {
                Attributes::record_fields((Some(attributes), None), access, None)?
            } else {
                M::META
                    .columns
                    .iter()
                    .map(|column| SelectedField::new(column.field.into()))
                    .collect::<laravel::Result<_>>()?
            };
        let published = serde_json::to_value(model.__without_relations())?;
        let denied = SelectedField::denied(&fields, Some(model)).await?;
        let mut columns = BTreeSet::new();
        for field in fields {
            let column = field.column;
            if !denied.contains(column.field)
                && let Some(value) = published.get(column.field)
                && attribute_value((column.value)(model)).is_ok_and(|native| native == *value)
            {
                columns.insert(column.name);
            }
        }
        Ok(columns)
    }

    pub(crate) async fn import_binding(
        &self,
        access: &A,
        context: &Context,
        field: &str,
    ) -> laravel::Result<Option<crate::persistence::model::ColumnBinding>> {
        let mut binding = None;
        let mut cases = Vec::new();
        Attributes::visit_declared::<M>(self.attributes.as_ref(), access, |attribute, name, _| {
            if name.eq_ignore_ascii_case(field) {
                if let Some(case) = &attribute.case {
                    cases.push(case.clone());
                }
                if attribute.binding.is_some() {
                    binding.clone_from(&attribute.binding);
                }
            }
            Ok(())
        })?;
        for case in cases {
            case.update_access(context).await?.authorize()?;
        }
        Ok(binding)
    }

    pub(crate) async fn get_record_title(&self, access: &A, model: &M) -> laravel::Result<String>
    where
        M: Serialize,
        A: 'static,
    {
        if let Some(title) = self.record_title_attribute {
            let column = SelectedField::<M>::new(title)?.column;
            if self
                .form_columns(access, model)
                .await?
                .contains(column.name)
            {
                match attribute_value((column.value)(model))? {
                    Value::String(title) if !title.trim().is_empty() => return Ok(title),
                    Value::Number(title) => return Ok(title.to_string()),
                    _ => (),
                }
            }
        }
        Ok(self.title_case_label())
    }

    pub(crate) async fn review_values(
        &self,
        access: &A,
        model: &M,
        published: &Value,
    ) -> laravel::Result<Map<String, Value>> {
        let fields = Attributes::record_fields(self.readable_attributes(), access, None)?;
        let mut values = published_values(model, &fields, published)?;
        SelectedField::hide_denied(&fields, model, &mut values).await?;
        Ok(values)
    }

    // The declared attribute names, and those the caller may read.
    pub(crate) fn attribute_access(
        &self,
        access: &A,
    ) -> laravel::Result<(BTreeSet<String>, BTreeSet<String>)> {
        Attributes::access::<M>(self.readable_attributes().0, access)
    }

    pub(crate) async fn denied_attributes(
        &self,
        access: &A,
        model: &M,
    ) -> laravel::Result<BTreeSet<&'static str>> {
        let fields = Attributes::record_fields(self.readable_attributes(), access, None)?;
        SelectedField::denied(&fields, Some(model)).await
    }
}

#[cfg(feature = "database")]
impl<M: ResourceRecord, A> Resource<M, A> {
    /// Configures the default list, whose settings named lists inherit.
    #[must_use]
    pub fn list(mut self, list: RecordList<A>) -> Self {
        self.list = Some(Arc::new(list));
        self
    }

    /// Removes the default list and its settings, keeping named lists and lookups.
    #[must_use]
    pub fn without_list(mut self) -> Self {
        self.list = None;
        self
    }

    /// Replaces the named lists without changing the default list.
    ///
    /// # Panics
    ///
    /// Panics for empty or duplicate names.
    #[must_use]
    pub fn lists(mut self, lists: impl IntoIterator<Item = (&'static str, RecordList<A>)>) -> Self {
        self.lists.clear();
        for (name, list) in lists {
            assert!(!name.is_empty(), "a list name cannot be empty");
            assert!(
                self.lists.insert(name, Arc::new(list)).is_none(),
                "duplicate list [{name}]"
            );
        }
        self
    }
}

#[cfg(feature = "database")]
impl<M: Model, A> Resource<M, A> {
    /// Issues scoped read identifiers using a string or integer revision of each record.
    #[must_use]
    pub fn read_identifier_using<V: Serialize>(
        mut self,
        version: impl Fn(&M) -> V + Send + Sync + 'static,
    ) -> Self
    where
        A: Authenticatable,
    {
        self.version = Some(Box::new(move |access, model| {
            let revision = serde_json::to_value(version(model))?;
            if !revision.is_string() && !revision.is_u64() && !revision.is_i64() {
                return Err(laravel::Error::msg(
                    "expected a string or integer record version",
                ));
            }
            Ok(serde_json::to_value((access.auth_id(), revision))?)
        }));
        self
    }

    pub(crate) fn read_identifier(&self, access: &A, model: &M) -> laravel::Result<Option<String>> {
        let Some(payload) = self.read_binding(access, model)? else {
            return Ok(None);
        };
        let encrypter = Encrypter::from_config(&laravel::config().app)?;
        Ok(Some(hmac::sign(encrypter.key(), [payload])))
    }

    fn read_binding(&self, access: &A, model: &M) -> laravel::Result<Option<Vec<u8>>> {
        let Some(version) = &self.version else {
            return Ok(None);
        };
        let mut payload = serde_json::to_value((
            "filament.readIdentifier",
            crate::panel::CurrentPanel::id(),
            Verified::current().map(|tenant| tenant.key),
            &self.slug,
            M::META.name,
            model.__connection().name(),
            M::META.key.get(model).to_string(),
            version(access, model)?,
        ))?;
        // An identifier read under one parent doesn't authorize a write under another.
        if self.parent.is_some()
            && let Value::Array(items) = &mut payload
        {
            items.push(serde_json::to_value(self.parent_route_keys())?);
        }
        Ok(Some(serde_json::to_vec(&payload)?))
    }
}

#[cfg(feature = "database")]
impl<M: ResourceRecord, A> Resource<M, A> {
    /// Stops issuing read identifiers.
    #[must_use]
    pub fn without_read_identifier_using(mut self) -> Self {
        self.version = None;
        self
    }

    /// Replaces the resource's shared actions.
    ///
    /// # Panics
    /// Panics for blank or duplicate names.
    #[must_use]
    pub fn actions<const N: usize>(mut self, actions: [&dyn RegisteredAction<Self>; N]) -> Self {
        self.actions = Actions::new(actions);
        for (name, action) in self.actions.iter() {
            assert!(
                action.parent_relationship.is_none(),
                "configure the parent on the child resource, not the registered action [{name}]"
            );
        }
        self.create_write = None;
        self.edit_write = None;
        self.delete_write = None;
        for action in actions {
            action.register_write(&mut self);
        }
        self.placements = actions
            .into_iter()
            .filter_map(|action| {
                let place = action.placement()?;
                Some((action.definition().name().to_owned(), place))
            })
            .collect();
        self
    }

    /// Copies the action's UI settings for a placement.
    ///
    /// # Errors
    /// Returns an error if the name is not registered.
    pub fn action(&self, name: &str) -> laravel::Result<Action> {
        if let Some(place) = self.placements.get(name) {
            return place(self);
        }
        self.actions.get(name)
    }
}

#[cfg(feature = "database")]
impl<M: ResourceRecord, A> Resource<M, A> {
    /// Looks up a key in the caller's scope. Awaiting returns `None` for missing or denied records.
    pub fn find<'a>(&'a self, access: &'a A, key: M::Id) -> Find<'a, M, A> {
        Find {
            resource: self,
            access,
            key,
            use_write_connection: false,
            only: None,
            api: false,
        }
    }

    /// Starts a length-aware list read, initially on page one.
    pub fn paginate<'a>(&'a self, access: &'a A) -> Paginate<'a, M, A> {
        Paginate::new(ListSource::Resource(self), access)
    }
}

#[cfg(feature = "database")]
impl<M: Model, A> Resource<M, A> {
    /// Summarizes every record a list matches, such as for a widget, after the same access
    /// rules, filters and searches as its table. Pass one summary ID for its raw value, or an
    /// array of IDs for their values keyed by ID.
    pub fn summarize<'a, I: IntoSummaryIds>(
        &'a self,
        access: &'a A,
        ids: I,
    ) -> Summarize<'a, M, A, I> {
        Summarize::new(self.paginate(access), ids)
    }

    pub(crate) async fn with_action_record<R>(
        &self,
        access: &A,
        key: M::Key,
        action: &Action,
        identifier: Option<&str>,
        run: impl AsyncFnOnce(M) -> laravel::Result<R>,
    ) -> laravel::Result<R> {
        let lock = action.requires_record_lock
            || action
                .approval
                .as_ref()
                .is_some_and(|rules| rules.conditional);
        if !lock && !action.requires_read_identifier && identifier.is_none() {
            let query = self.scoped(access, Some(&key))?;
            return run(query.find_or_fail(key).await?).await;
        }
        self.action_transaction(
            access,
            key,
            RecordCheck {
                required: action.requires_read_identifier,
                identifier,
                lock,
            },
            None,
            run,
        )
        .await
    }

    pub(crate) async fn action_transaction<R>(
        &self,
        access: &A,
        key: M::Key,
        read: RecordCheck<'_>,
        selection: Option<Builder<M>>,
        run: impl AsyncFnOnce(M) -> laravel::Result<R>,
    ) -> laravel::Result<R> {
        let bulk = selection.is_some();
        let query = match selection {
            Some(query) => query,
            None => self.scoped(access, Some(&key))?,
        };
        let check = read.required || read.identifier.is_some();
        crate::actions::ActionRecords::<M, A>::transaction(
            query,
            key,
            bulk,
            read.lock || check,
            async |model| {
                if check {
                    self.check_read_identifier(access, &model, read.identifier)?;
                }
                run(model).await
            },
        )
        .await
    }

    pub(crate) fn check_read_identifier(
        &self,
        access: &A,
        model: &M,
        identifier: Option<&str>,
    ) -> laravel::Result<()> {
        let Some((identifier, payload)) = identifier.zip(self.read_binding(access, model)?) else {
            return Err(laravel::Error::new(409, crate::actions::StaleRecord));
        };
        let encrypter = Encrypter::from_config(&laravel::config().app)?;
        if !hmac::verify(encrypter.key(), [payload], identifier) {
            return Err(laravel::Error::new(409, crate::actions::StaleRecord));
        }
        Ok(())
    }

    pub(crate) fn tenant_resource(&self) -> Option<&Weak<Self>> {
        let (resource, scoped) = self.registration.get()?;
        scoped.then_some(resource)
    }

    pub(crate) fn tenant_ownership(&self) -> laravel::Result<Option<TenantOwnership<M>>> {
        if self.tenant_resource().is_some() {
            let verified = Verified::current().or_abort(403)?;
            if !verified
                .panel
                .resources
                .iter()
                .any(|resource| std::ptr::addr_eq(Arc::as_ptr(&resource.definition), self))
            {
                return Err(laravel::abort(403));
            }
            let scope = verified.scope::<M>().or_abort(403)?;
            Ok(Some(scope.ownership(
                &verified,
                self.tenant_relationship.as_deref(),
            )?))
        } else {
            Ok(None)
        }
    }

    pub(crate) fn scoped(&self, access: &A, key: Option<&M::Key>) -> laravel::Result<Builder<M>> {
        self.scoped_query(access, key, PaginationMode::Default)
    }

    fn scoped_query(
        &self,
        access: &A,
        key: Option<&M::Key>,
        mode: PaginationMode,
    ) -> laravel::Result<Builder<M>> {
        let ownership = self.tenant_ownership()?;
        let base = TenantOwnership::scope((self.query)(), ownership);
        let mut query = base.clone();
        if let Some(related) = self.parent_query()? {
            query = query.filter(matches_keys(related, mode, key)?);
        }
        // Intersect keys so even a replacement builder or a join with duplicate matches
        // cannot broaden the scope or duplicate a model in the page count.
        for scope in &self.scopes {
            query = query.filter(matches_keys(scope(access, base.clone()), mode, key)?);
        }
        Ok(query)
    }
}

/// A count benefits from starting at the scoped keys. Only correlate uncounted
/// pages, which can stop before materializing every permitted key.
#[cfg(feature = "database")]
pub(crate) fn matches_keys<M: Model>(
    query: Builder<M>,
    mode: PaginationMode,
    lookup: Option<&M::Key>,
) -> laravel::Result<Condition> {
    let key = M::META.key;
    let mut keys = query.select_column(key.expr());
    // The builder doesn't expose its bounds. Compare compiled queries so a nested
    // limit doesn't keep an unrelated order on a DISTINCT key projection.
    let unbounded = keys.clone().without_limit().without_offset();
    if keys.to_sql()?.text() == unbounded.to_sql()?.text() {
        keys = keys.unordered();
        if mode == PaginationMode::Default {
            if let Some(lookup) = lookup {
                keys = keys.filter(key.expr().eq(lookup.clone()));
            }
            return Ok(key.expr().is_in(keys));
        }
    }

    let alias = if M::META.table.eq_ignore_ascii_case("filament_keys") {
        "filament_scoped_keys"
    } else {
        "filament_keys"
    };
    #[expect(
        clippy::disallowed_methods,
        reason = "only reads the supplied scoped keys"
    )]
    let mut matches = Builder::<()>::new(keys.on.clone(), db::sub(keys, alias));
    let column = db::col(format!("{alias}.{}", key.name()));
    if mode == PaginationMode::Default {
        // Narrow a single lookup after any ordering and limit in the scope.
        if let Some(lookup) = lookup {
            matches = matches.filter(column.clone().eq(lookup.clone()));
        }
        return Ok(key.expr().is_in(matches.select([column])));
    }
    Ok(db::exists(matches.filter(column.eq(key.expr()))))
}

#[cfg(feature = "database")]
pub(crate) struct RecordCheck<'a> {
    pub(crate) required: bool,
    pub(crate) identifier: Option<&'a str>,
    pub(crate) lock: bool,
}

#[cfg(feature = "database")]
impl RecordCheck<'_> {
    pub(crate) const LOCK_ONLY: Self = Self {
        required: false,
        identifier: None,
        lock: true,
    };
}

#[cfg(feature = "database")]
pub(crate) enum ActionRecord<M: Model> {
    Key(M::Key),
    /// Scoped and locked by the caller in the same transaction.
    Locked(M, Option<String>),
}

#[cfg(feature = "database")]
impl<M: ResourceRecord, A> fmt::Debug for Resource<M, A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Resource")
            .field("slug", &self.slug)
            .field("record", &std::any::type_name::<M>())
            .finish_non_exhaustive()
    }
}

#[cfg(feature = "database")]
impl Context {
    /// Looks up a resource on the current panel.
    ///
    /// # Errors
    /// Returns an error if the slug isn't registered or either type differs.
    pub fn resource<M: ResourceRecord, A: 'static>(
        &self,
        slug: &str,
    ) -> laravel::Result<&Resource<M, A>> {
        self.panel.resource(slug)
    }

    // Placements may be built before the resource receives its final slug.
    pub(crate) fn resource_by_identity<M: ResourceRecord, A: 'static>(
        &self,
        identity: &Arc<()>,
    ) -> laravel::Result<Arc<Resource<M, A>>> {
        self.panel
            .resources
            .iter()
            .find_map(|entry| {
                let owner: Arc<dyn Any + Send + Sync> = entry.definition.clone();
                let owner = owner.downcast::<Resource<M, A>>().ok()?;
                Arc::ptr_eq(&owner.identity, identity).then_some(owner)
            })
            .or_abort(404)
    }
}

/// A resource stored alongside other models and access types in a [`Panel`](crate::Panel).
#[cfg(feature = "database")]
#[derive(Clone, Debug)]
pub struct RegisteredResource<Tenant = Public> {
    pub(crate) registration: Registration,
    tenant: PhantomData<Tenant>,
}

#[cfg(feature = "database")]
#[derive(Clone, Debug)]
pub(crate) struct Registration {
    pub(crate) identity: Arc<()>,
    pub(crate) slug: String,
    /// The path of the resource's pages and API routes, including its parents' parameters.
    pub(crate) route_path: String,
    pub(crate) ancestors: Arc<[Ancestor]>,
    pub(crate) model: TypeId,
    pub(crate) observe_creates: Option<fn(&mut laravel::event::Dispatcher)>,
    #[cfg(feature = "agents")]
    pub(crate) record_target: Target,
    pub(crate) participants: BTreeMap<Option<String>, Arc<dyn Participants>>,
    pub(crate) register_list: fn(&Realtime, &Settings, &str),
    pub(crate) list_channel: Option<ListChannel>,
    pub(crate) pages: Vec<Arc<Page>>,
    pub(crate) panels: pages::Panels,
    pub(crate) global_search: Option<global_search::Search>,
    pub(crate) definition: Arc<dyn api::Definition>,
    pub(crate) is_scoped_to_tenant: bool,
    pub(crate) tenant_scope: Option<(TypeId, Instance)>,
}

#[cfg(feature = "database")]
impl<T> RegisteredResource<T> {
    fn new<M: Model, A: 'static>(resource: Arc<Resource<M, A>>, scope: Option<Instance>) -> Self {
        // A shared action can capture this same Arc before the panel registers it.
        assert_eq!(
            resource
                .registration
                .get_or_init(|| (Arc::downgrade(&resource), scope.is_some()))
                .1,
            scope.is_some(),
            "use separate resources for tenant-scoped and non-tenant panels"
        );
        resource.validate_parent();
        let custom_create = resource.action_parent().is_some()
            && resource.actions.iter().any(|(_, action)| {
                matches!(
                    action.handler_kind,
                    Some(crate::actions::HandlerKind::Using(
                        crate::actions::ResourceAbility::Create
                    ))
                )
            });
        Self {
            registration: Registration {
                identity: Arc::clone(&resource.identity),
                slug: resource.slug.clone(),
                route_path: resource.route_path(),
                ancestors: resource.ancestors(),
                model: TypeId::of::<M>(),
                observe_creates: custom_create
                    .then_some(crate::actions::CreateAction::<M>::observe_creates),
                #[cfg(feature = "agents")]
                record_target: record_target::<M>,
                participants: resource.participants.clone(),
                register_list: |realtime, panel, slug| {
                    let resource = panel.resource::<M, A>(slug).expect("registered resource");
                    let column = if resource.tenant_resource().is_some() {
                        let Ok(column) =
                            panel.list_column::<M>(resource.tenant_relationship.as_deref())
                        else {
                            return;
                        };
                        Some(column)
                    } else {
                        None
                    };
                    realtime.register_list::<M>(&panel.id, slug, column);
                },
                list_channel: resource.list_channel,
                pages: resource.register_pages(),
                panels: Arc::clone(&resource.pages.panels),
                global_search: resource.global_search.search,
                is_scoped_to_tenant: resource.is_scoped_to_tenant,
                tenant_scope: scope.map(|scope| (TypeId::of::<M>(), scope)),
                definition: resource,
            },
            tenant: PhantomData,
        }
    }
}

#[cfg(feature = "database")]
impl<M: ResourceRecord, A: 'static, T> From<Resource<M, A>> for RegisteredResource<T>
where
    Self: From<Arc<Resource<M, A>>>,
{
    fn from(resource: Resource<M, A>) -> Self {
        Arc::new(resource).into()
    }
}

#[cfg(feature = "database")]
impl<M: Model, A: 'static> From<Arc<Resource<M, A>>> for RegisteredResource {
    fn from(resource: Arc<Resource<M, A>>) -> Self {
        Self::new(resource, None)
    }
}

#[cfg(feature = "database")]
impl<M: Model, A: 'static, T: Model> From<Arc<Resource<M, A>>> for RegisteredResource<T> {
    fn from(resource: Arc<Resource<M, A>>) -> Self {
        let scope = resource
            .is_scoped_to_tenant
            .then(|| Arc::new(TenantScope::<M>::new::<T>(None)) as Instance);
        Self::new(resource, scope)
    }
}

/// A pending lookup through [`Resource::find`].
#[cfg(feature = "database")]
#[derive(Debug)]
#[must_use = "the query only runs when awaited"]
pub struct Find<'a, M: ResourceRecord, A> {
    resource: &'a Resource<M, A>,
    access: &'a A,
    key: M::Id,
    use_write_connection: bool,
    only: Option<Vec<AttributeName<&'a str>>>,
    api: bool,
}

#[cfg(feature = "database")]
impl<'a, M: ResourceRecord, A> Find<'a, M, A> {
    /// Narrows the readable attributes by field name or model column.
    pub fn only<Kind>(mut self, names: impl IntoAttributeNames<'a, Kind>) -> Self {
        self.only = Some(names.into_attribute_names());
        self
    }

    pub(crate) fn use_write_connection(mut self) -> Self {
        self.use_write_connection = true;
        self
    }

    /// Reads only declared attributes that the caller may view without a record.
    pub(crate) fn for_api(mut self) -> Self {
        self.api = true;
        self
    }
}

#[cfg(feature = "database")]
impl<'a, M: Model + Serialize, A: Sync> IntoFuture for Find<'a, M, A> {
    type Output = laravel::Result<Option<Record<M::Key>>>;
    type IntoFuture = Pin<Box<dyn Future<Output = Self::Output> + Send + 'a>>;

    fn into_future(self) -> Self::IntoFuture {
        Box::pin(async move {
            let Some(model) = self
                .resource
                .find_viewable(self.access, self.key, self.use_write_connection)
                .await?
            else {
                return Ok(None);
            };

            let fields = if self.api {
                self.resource
                    .api_record_fields(self.access, self.only.as_deref())
                    .await?
            } else {
                Attributes::record_fields(
                    self.resource.readable_attributes(),
                    self.access,
                    self.only.as_deref(),
                )?
            };
            let mut record = project(&model, &fields)?;
            SelectedField::hide_denied(&fields, &model, &mut record.attributes).await?;
            record.read_identifier = self.resource.read_identifier(self.access, &model)?;
            Ok(Some(record))
        })
    }
}

/// The native primary key and the selected attributes of a model.
#[derive(Clone, Debug, Serialize)]
pub struct Record<K> {
    /// The model's key, even when no attributes are readable.
    pub key: K,
    /// Only the selected attributes serialized by the model.
    pub attributes: Map<String, Value>,
    /// The scoped record revision, when configured.
    #[serde(skip_serializing_if = "Option::is_none", rename = "readIdentifier")]
    pub read_identifier: Option<String>,
    /// The active grouping's identity and heading on a grouped list.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub group: Option<RecordGroup>,
}

impl<K> Record<K> {
    /// Creates a record from its key and readable attributes.
    #[must_use]
    pub fn new(key: K, attributes: impl IntoIterator<Item = (impl Into<String>, Value)>) -> Self {
        Self {
            key,
            attributes: attributes
                .into_iter()
                .map(|(name, value)| (name.into(), value))
                .collect(),
            read_identifier: None,
            group: None,
        }
    }
}

impl<K: RouteParam> RouteParam for Record<K> {
    fn to_route_param(&self) -> String {
        self.key.to_route_param()
    }
}

#[cfg(feature = "database")]
fn project<M: Model + Serialize>(
    model: &M,
    fields: &[SelectedField<M>],
) -> laravel::Result<Record<M::Key>> {
    let key = M::META.key.get(model).clone();
    let attributes = if fields.is_empty() {
        Map::new()
    } else {
        // Serde may skip a field or rename a different one to its name. Only return the
        // selected model column's own value, and only when the model also publishes it.
        let published = serde_json::to_value(model.__without_relations())?;
        published_values(model, fields, &published)?
    };
    Ok(Record {
        key,
        attributes,
        read_identifier: None,
        group: None,
    })
}

#[cfg(feature = "database")]
fn published_values<M: Model>(
    model: &M,
    fields: &[SelectedField<M>],
    published: &Value,
) -> laravel::Result<Map<String, Value>> {
    let mut attributes = Map::new();
    for field in fields.iter().map(|field| field.column) {
        if let Some(value) = published.get(field.field) {
            let native = attribute_value((field.value)(model))?;
            if native == *value {
                attributes.insert(field.field.to_owned(), native);
            }
        }
    }
    Ok(attributes)
}

#[cfg(feature = "database")]
pub(crate) fn attribute_value(value: DatabaseValue<'_>) -> laravel::Result<Value> {
    Ok(match value {
        DatabaseValue::Boolean(value) => serde_json::to_value(value)?,
        DatabaseValue::SmallInteger(value) => serde_json::to_value(value)?,
        DatabaseValue::Integer(value) => serde_json::to_value(value)?,
        DatabaseValue::BigInteger(value) => serde_json::to_value(value)?,
        DatabaseValue::UnsignedInteger(value) => serde_json::to_value(value)?,
        DatabaseValue::Real(value) => serde_json::to_value(value)?,
        DatabaseValue::Double(value) => serde_json::to_value(value)?,
        DatabaseValue::Text(value) => serde_json::to_value(value)?,
        DatabaseValue::Binary(value) => serde_json::to_value(value)?,
        DatabaseValue::Date(value) => serde_json::to_value(value)?,
        DatabaseValue::Time(value) => serde_json::to_value(value)?,
        DatabaseValue::DateTime(value) => serde_json::to_value(value)?,
        DatabaseValue::Timestamp(value) => serde_json::to_value(value)?,
        DatabaseValue::Decimal(value) => serde_json::to_value(value)?,
        DatabaseValue::Json(value) => serde_json::to_value(value)?,
        DatabaseValue::Uuid(value) => serde_json::to_value(value)?,
        DatabaseValue::Ulid(value) => serde_json::to_value(value)?,
        DatabaseValue::Vector(value) => serde_json::to_value(value)?,
        _ => return Err(laravel::Error::msg("unsupported resource attribute type")),
    })
}
