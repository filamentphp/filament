//! Resources nested under a parent resource through one of its relationships.

use std::fmt;
use std::marker::PhantomData;
use std::sync::{Arc, Mutex};

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::db::{self, Builder, IntoExpr};
use laravel::model::{Model, Relation};
use laravel::routing::RouteModel;
use laravel::str::Str;
use laravel::url::RouteParam;
use laravel_http::routing::parse_params;
use serde::Serialize;
use serde_json::{Map, Value};

use super::source::SourceResource;
use super::{
    ParentResourceRegistration, Record, Resource, ResourceRecord, request_extension_access,
    request_user_access,
};
use crate::Context;
use crate::actions::ParentRelationship as ActionRelationship;
use crate::actions::PivotAttributes;
use crate::actions::pivot_attributes::first_link_values;
use crate::forms::BoxFuture;
use crate::page::{Breadcrumb, ResourcePage};
use crate::panel::auth::PanelUser;
use crate::panel::{origin, panel_local};
use crate::subject::Instance;
use crate::tables::{Caller, ResolveAccess};

/// Route parameters that pages, records, tenants and API routes already use.
const RESERVED_PARAMETERS: [&str; 4] = ["record", "tenant", "key", "file"];
const MAX_PARENTS: usize = 8;

impl<M: Model, A> Resource<M, A> {
    /// The parent's relationship query, intersected with every read, or `None` for a resource
    /// that isn't nested. Without a verified parent on the request, the resource refuses.
    pub(crate) fn parent_query(&self) -> laravel::Result<Option<Builder<M>>> {
        let Some(parent) = &self.parent else {
            return Ok(None);
        };
        // An action run with an explicit parent checks each record's membership of its own parent
        // relationship instead, even on a page whose route names another parent.
        if EXPLICIT
            .try_with(|identity| Arc::ptr_eq(identity, &self.identity))
            .unwrap_or(false)
        {
            return Ok(None);
        }
        let verified = parent.current()?;
        parent
            .relationship
            .as_ref()
            .expect("a nested model resource's relationship")
            .query(&verified.record)
            .or_abort(404)
            .map(Some)
    }
}

impl<M: ResourceRecord, A> Resource<M, A> {
    /// Runs an action call that names its parent explicitly, such as after `for_parent()`. The
    /// action's parent relationship then scopes the resource's reads instead of the route's
    /// parent: it checks that every record it reads or writes belongs to that parent.
    pub(crate) async fn with_explicit_parent<F: Future>(
        &self,
        explicit: bool,
        future: F,
    ) -> F::Output {
        if explicit && self.parent.is_some() {
            EXPLICIT.scope(Arc::clone(&self.identity), future).await
        } else {
            future.await
        }
    }
}

tokio::task_local! {
    /// The nested resource whose current action call names its parent explicitly.
    static EXPLICIT: Arc<()>;
}

impl<M: ResourceRecord, A> Resource<M, A> {
    /// The attributes of each record's link to the parent that the nested API reads.
    pub(crate) fn parent_pivot_attributes(&self) -> Option<&PivotAttributes> {
        let relationship = self.parent.as_ref()?.relationship.as_ref()?;
        Some(relationship.pivot_attributes())
    }

    /// Pairs each record with the values the caller may view on its link to the request's
    /// verified parent, read in one query. Values are empty unless the parent registration
    /// allows pivot attributes.
    pub(crate) async fn with_parent_pivot(
        &self,
        context: &Context,
        records: Vec<Record<M::Id>>,
        write: bool,
    ) -> laravel::Result<Vec<(Record<M::Id>, Map<String, Value>)>> {
        let mut pivot = Vec::new().into_iter();
        if let Some(parent) = &self.parent
            && let Some(relationship) = &parent.relationship
            && !relationship.pivot_attributes().is_empty()
        {
            let verified = parent.current()?;
            pivot = relationship
                .pivot_values(context, &verified.record, &records, write)
                .await?
                .into_iter();
        }
        Ok(records
            .into_iter()
            .map(|record| (record, pivot.next().unwrap_or_default()))
            .collect())
    }
}

impl SourceResource {
    /// Refuses a nested source read or write without a verified parent, so its callbacks never
    /// run unscoped.
    pub(crate) fn require_parent(&self) -> laravel::Result<()> {
        if let Some(parent) = &self.parent {
            parent.current()?;
        }
        Ok(())
    }
}

impl<M: ResourceRecord, A> Resource<M, A> {
    /// Stops nesting this resource under a parent resource.
    #[must_use]
    pub fn without_parent_resource(mut self) -> Self {
        self.parent = None;
        self
    }

    /// Each ancestor's route parameter and resource, from the outermost.
    pub(crate) fn ancestors(&self) -> Arc<[Ancestor]> {
        self.parent
            .as_ref()
            .map_or_else(|| Arc::from([]), |parent| Arc::clone(&parent.ancestors))
    }

    /// The path of the resource's pages and API routes, including each ancestor's parameter,
    /// such as `courses/{course}/lessons`.
    pub(crate) fn route_path(&self) -> String {
        match self
            .parent
            .as_ref()
            .and_then(|parent| parent.ancestors.last())
        {
            Some(ancestor) => format!(
                "{}/{{{}}}/{}",
                ancestor.resource.route_path, ancestor.parameter, self.slug
            ),
            None => self.slug.clone(),
        }
    }

    /// Checks the parent route parameters and relationship when a panel registers the resource.
    pub(crate) fn validate_parent(&self) {
        let Some(parent) = &self.parent else {
            return;
        };
        let mut seen = Vec::new();
        for ancestor in parent.ancestors.iter() {
            let parameter = ancestor.parameter.as_str();
            assert!(
                !RESERVED_PARAMETERS.contains(&parameter)
                    && !seen.contains(&parameter)
                    && parameter.starts_with(|character: char| character.is_ascii_lowercase())
                    && parameter.bytes().all(|byte| {
                        byte.is_ascii_lowercase() || byte.is_ascii_digit() || byte == b'_'
                    }),
                "resource [{}] needs a distinct parent route parameter instead of [{parameter}]; set inverse_relationship() on its parent registration",
                self.slug
            );
            seen.push(parameter);
        }
        assert!(
            seen.len() <= MAX_PARENTS,
            "resource [{}] has too many parent resources",
            self.slug
        );
        if let Some(relationship) = &parent.relationship
            && let Err(problem) = relationship.validate()
        {
            panic!("{problem}");
        }
    }

    /// Whether the request has verified every ancestor, so the resource can read without refusing.
    pub(crate) fn has_current_parent(&self) -> bool {
        self.ancestors()
            .iter()
            .all(|ancestor| current(&ancestor.resource.identity).is_some())
    }

    /// The route keys of the request's verified ancestors, from the outermost.
    pub(crate) fn parent_route_keys(&self) -> Vec<(String, String)> {
        route_keys(&self.ancestors())
    }

    /// Checks access to every ancestor named by the request, from the outermost.
    pub(crate) async fn resolve_parents(
        &self,
        context: &Context,
        api: bool,
    ) -> laravel::Result<()> {
        resolve(context, &self.ancestors(), api).await
    }
}

impl<M: ResourceRecord, A: 'static> Resource<M, A> {
    /// Where the user can list this resource's records. A nested resource uses the parent page
    /// that `page()` names first, then its own list, then the parent's inferred relation page.
    pub(crate) async fn accessible_list_url(
        &self,
        context: &Context,
        absolute: bool,
    ) -> laravel::Result<Option<String>> {
        let mut index = None;
        if let Some(page) = context.panel.resource_page(&self.slug, "index")
            && let Some(destination) = origin::destination(context, page, None, None).await?
            && page.can_access(&destination).await?
        {
            index = Some(self.url().context(context).absolute(absolute).build()?);
        }
        let Some(parent) = &self.parent else {
            return Ok(index);
        };
        let record = parent.current()?;
        let definition = &parent
            .ancestors
            .last()
            .expect("a nested resource's parent")
            .resource
            .definition;
        let relation = match &parent.page {
            Some(page) => page.clone(),
            None if index.is_some() => return Ok(index),
            // A source has no relationship, so its slug names the parent's relation page.
            None => parent.relationship.as_ref().map_or_else(
                || self.slug.kebab(),
                |relationship| relationship.name().kebab(),
            ),
        };
        let url = definition
            .page_url(context, &relation, Some(&record), absolute)
            .await?;
        Ok(url.or(index))
    }

    /// The page a user returns to without the list: a nested resource's parent record page or
    /// the parent's own list. Empty when none is accessible.
    pub(crate) async fn parent_fallback_url(&self, context: &Context) -> laravel::Result<String> {
        let Some(parent) = &self.parent else {
            return Ok(String::new());
        };
        let record = parent.current()?;
        let definition = &parent
            .ancestors
            .last()
            .expect("a nested resource's parent")
            .resource
            .definition;
        for name in ["view", "edit"] {
            if let Some(url) = definition
                .page_url(context, name, Some(&record), true)
                .await?
            {
                return Ok(url);
            }
        }
        definition.index_url(context).await
    }
}

/// The ancestors of a nested resource and, for a model resource, the relationship that holds
/// its records.
pub(crate) struct Parent<M> {
    ancestors: Arc<[Ancestor]>,
    page: Option<String>,
    /// `None` for a source-backed resource, whose callbacks scope the service request themselves.
    relationship: Option<Arc<dyn NestedRelationship<M>>>,
}

impl<M> Parent<M> {
    pub(super) fn new<P: Model, A, R>(
        registration: ParentResourceRegistration<P, A, R>,
        relationship: Option<Arc<dyn NestedRelationship<M>>>,
    ) -> Self {
        let parameter = registration
            .inverse_relationship
            .as_deref()
            .unwrap_or(P::META.name)
            .singular()
            .snake();
        let mut ancestors = registration.parent.ancestors.to_vec();
        ancestors.push(Ancestor {
            parameter,
            resource: registration.parent,
        });
        Self {
            ancestors: ancestors.into(),
            page: registration.page,
            relationship,
        }
    }

    /// The relationship that record actions create through and check membership of.
    pub(super) fn action(&self) -> Option<&ActionRelationship<M>>
    where
        M: Model,
    {
        self.relationship
            .as_ref()
            .map(|relationship| relationship.action())
    }

    /// The request's verified record of the innermost ancestor, refusing without one.
    fn current(&self) -> laravel::Result<VerifiedParent> {
        let ancestor = self.ancestors.last().expect("a nested resource's parent");
        current(&ancestor.resource.identity).or_abort(404)
    }
}

/// A parent resource with its model and access type erased.
#[derive(Clone)]
pub(crate) struct ParentResource {
    pub(crate) identity: Arc<()>,
    pub(crate) slug: String,
    pub(crate) route_path: String,
    ancestors: Arc<[Ancestor]>,
    definition: Arc<dyn ParentDefinition>,
}

impl ParentResource {
    pub(super) fn new<P, A>(resource: &Resource<P, A>) -> Self
    where
        P: Model + Serialize + RouteModel<Key: IntoExpr> + RouteParam,
        A: Authenticatable,
    {
        Self {
            identity: Arc::clone(&resource.identity),
            slug: resource.slug.clone(),
            route_path: resource.route_path(),
            ancestors: resource.ancestors(),
            definition: Arc::new(TypedParent::<P, A> {
                identity: Arc::clone(&resource.identity),
                types: PhantomData,
            }),
        }
    }
}

impl fmt::Debug for ParentResource {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ParentResource")
            .field("slug", &self.slug)
            .finish_non_exhaustive()
    }
}

/// An ancestor of a nested resource and the route parameter that names its record.
#[derive(Clone, Debug)]
pub(crate) struct Ancestor {
    pub(crate) parameter: String,
    pub(crate) resource: ParentResource,
}

#[cfg(feature = "agents")]
impl Ancestor {
    /// The ancestor resource's model label, such as `course`.
    pub(crate) fn model_label(&self, context: &Context) -> laravel::Result<String> {
        self.resource.definition.model_label(context)
    }
}

/// The parent model's relationship to the nested records, with its model types erased.
pub(super) trait NestedRelationship<M>: Send + Sync {
    fn name(&self) -> &'static str;
    fn validate(&self) -> Result<(), String>;
    fn query(&self, parent: &Instance) -> Option<Builder<M>>;
    /// The relationship that record actions create through and check membership of.
    fn action(&self) -> &ActionRelationship<M>
    where
        M: Model;
    /// The attributes of each record's link to the parent that the nested API reads.
    fn pivot_attributes(&self) -> &PivotAttributes;
    /// The values the caller may view on each record's link to `parent`, in the order of
    /// `records`. Empty when none are allowed.
    fn pivot_values<'a>(
        &'a self,
        context: &'a Context,
        parent: &'a Instance,
        records: &'a [Record<<M as ResourceRecord>::Id>],
        write: bool,
    ) -> BoxFuture<'a, Vec<Map<String, Value>>>
    where
        M: ResourceRecord;
}

pub(super) struct TypedRelationship<P, M: Model, R> {
    relation: R,
    action: ActionRelationship<M>,
    pivot_attributes: PivotAttributes,
    model: PhantomData<fn() -> P>,
}

impl<P, M: Model, R> TypedRelationship<P, M, R> {
    pub(super) fn new(
        relation: R,
        action: ActionRelationship<M>,
        pivot_attributes: PivotAttributes,
    ) -> Self {
        Self {
            relation,
            action,
            pivot_attributes,
            model: PhantomData,
        }
    }
}

impl<P, M, R> NestedRelationship<M> for TypedRelationship<P, M, R>
where
    P: Model,
    M: Model,
    R: Relation<P, Related = M>,
{
    fn name(&self) -> &'static str {
        let name = self.relation.__relation().name();
        name.rsplit("::").next().unwrap_or(name)
    }

    fn validate(&self) -> Result<(), String> {
        let relation = self.relation.__relation();
        if relation.holds_one() || relation.parent_setter().is_some() {
            return Err(format!(
                "the [{}] relationship on [{}] must be a has-many or many-to-many relationship to [{}]",
                self.name(),
                P::META.table,
                M::META.name
            ));
        }
        if self.pivot_attributes.is_empty() {
            return Ok(());
        }
        let table = relation
            .join_table()
            .ok_or("pivot attributes require a many-to-many relationship")?;
        self.pivot_attributes
            .check(table)
            .map_err(|error| error.to_string())
    }

    #[expect(
        clippy::disallowed_methods,
        reason = "only selects member keys, which the tenant-scoped resource query intersects"
    )]
    fn query(&self, parent: &Instance) -> Option<Builder<M>> {
        let parent = parent.downcast_ref::<P>()?;
        Some(self.relation.__relation().query(parent))
    }

    fn action(&self) -> &ActionRelationship<M> {
        &self.action
    }

    fn pivot_attributes(&self) -> &PivotAttributes {
        &self.pivot_attributes
    }

    fn pivot_values<'a>(
        &'a self,
        context: &'a Context,
        parent: &'a Instance,
        records: &'a [Record<<M as ResourceRecord>::Id>],
        write: bool,
    ) -> BoxFuture<'a, Vec<Map<String, Value>>> {
        Box::pin(async move {
            let owner = parent
                .downcast_ref::<P>()
                .expect("the verified parent has the relationship's parent model");
            // Access to a pivot value depends only on the parent, so it's the same for every record.
            let owner_context = context.for_action_parent(Arc::clone(parent));
            let mut names = Vec::new();
            for attribute in self.pivot_attributes.iter() {
                if attribute.owner_view_access(&owner_context).await?.allowed() {
                    names.push(attribute.name());
                }
            }
            if names.is_empty() || records.is_empty() {
                return Ok(Vec::new());
            }
            let keys: Vec<_> = records.iter().map(|record| record.key.clone()).collect();
            first_link_values(self.relation.__relation(), owner, &keys, &names, write).await
        })
    }
}

/// Reads a parent resource through its own model and access type.
trait ParentDefinition: Send + Sync {
    /// Checks resource access, looks up the record named by `parameter` and checks record access.
    fn resolve<'a>(
        &'a self,
        context: &'a Context,
        parameter: &'a str,
        api: bool,
    ) -> BoxFuture<'a, VerifiedParent>;

    fn title<'a>(&'a self, context: &'a Context, record: &'a Instance) -> BoxFuture<'a, String>;

    /// The parent resource's breadcrumb label, as the panel registered it.
    fn breadcrumb(&self, context: &Context) -> laravel::Result<String>;

    /// The parent resource's model label, as the panel registered it.
    #[cfg(feature = "agents")]
    fn model_label(&self, context: &Context) -> laravel::Result<String>;

    /// Whether another participant may view the parent resource and `record`.
    #[cfg(feature = "agents")]
    fn allows<'a>(
        &'a self,
        context: &'a Context,
        user: &'a Instance,
        record: &'a Instance,
    ) -> BoxFuture<'a, bool>;

    /// The URL of a page the user can open, for `record` on a record page.
    fn page_url<'a>(
        &'a self,
        context: &'a Context,
        name: &'a str,
        record: Option<&'a VerifiedParent>,
        absolute: bool,
    ) -> BoxFuture<'a, Option<String>>;

    /// The page listing the parent's records that a user returns to, or an empty string.
    fn index_url<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, String>;
}

struct TypedParent<P, A> {
    identity: Arc<()>,
    types: PhantomData<fn() -> (P, A)>,
}

impl<P, A> TypedParent<P, A>
where
    P: Model + Serialize + RouteModel<Key: IntoExpr> + RouteParam,
    A: Authenticatable,
{
    fn access(resource: &Resource<P, A>) -> ResolveAccess<A> {
        resource
            .table_access
            .or_else(|| resource.api.as_ref().map(|api| api.access))
            .unwrap_or(|context| {
                let request = context.request();
                if let Some(user) = request.extension::<PanelUser<A>>() {
                    Box::pin(async move { Ok(Caller::Borrowed(&user.0)) })
                } else if request.extension::<A>().is_some() {
                    request_extension_access(context)
                } else {
                    // A parent without pages still authorizes the request's user.
                    request_user_access(context)
                }
            })
    }
}

impl<P, A> ParentDefinition for TypedParent<P, A>
where
    P: Model + Serialize + RouteModel<Key: IntoExpr> + RouteParam,
    A: Authenticatable,
{
    fn resolve<'a>(
        &'a self,
        context: &'a Context,
        parameter: &'a str,
        api: bool,
    ) -> BoxFuture<'a, VerifiedParent> {
        Box::pin(async move {
            let resource = context.resource_by_identity::<P, A>(&self.identity)?;
            let caller = Self::access(&resource)(context).await?;
            let access = &*caller;
            resource.authorize_view_any(access).await?;
            let value = route_value(context, parameter).or_abort(404)?;
            let parameters = [(parameter.to_owned(), value.clone())];
            let record = if api {
                let key = parse_params::<<P as Model>::Key>(&parameters, |error| error.to_string())
                    .ok()
                    .or_abort(404)?;
                resource.scoped(access, Some(&key))?.find(key).await?
            } else {
                let key =
                    parse_params::<<P as RouteModel>::Key>(&parameters, |error| error.to_string())
                        .ok()
                        .or_abort(404)?;
                let column = db::col(format!("{}.{}", P::META.table, P::META.route_key));
                resource
                    .scoped(access, None)?
                    .filter(column.eq(key))
                    .first()
                    .await?
            }
            .or_abort(404)?;
            resource.authorize_view(access, &record).await?;
            Ok(VerifiedParent {
                identity: Arc::clone(&self.identity),
                value,
                route_key: record.to_route_param(),
                record: Arc::new(record),
            })
        })
    }

    fn title<'a>(&'a self, context: &'a Context, record: &'a Instance) -> BoxFuture<'a, String> {
        Box::pin(async move {
            let resource = context.resource_by_identity::<P, A>(&self.identity)?;
            let access = Self::access(&resource)(context).await?;
            let record = record.downcast_ref::<P>().or_abort(404)?;
            resource.get_record_title(&access, record).await
        })
    }

    fn breadcrumb(&self, context: &Context) -> laravel::Result<String> {
        Ok(context
            .resource_by_identity::<P, A>(&self.identity)?
            .breadcrumb_label())
    }

    #[cfg(feature = "agents")]
    fn model_label(&self, context: &Context) -> laravel::Result<String> {
        Ok(context
            .resource_by_identity::<P, A>(&self.identity)?
            .get_model_label()
            .to_owned())
    }

    #[cfg(feature = "agents")]
    fn allows<'a>(
        &'a self,
        context: &'a Context,
        user: &'a Instance,
        record: &'a Instance,
    ) -> BoxFuture<'a, bool> {
        Box::pin(async move {
            let resource = context.resource_by_identity::<P, A>(&self.identity)?;
            let (Some(user), Some(record)) = (user.downcast_ref::<A>(), record.downcast_ref::<P>())
            else {
                return Ok(false);
            };
            Ok(resource.can_view_any(user).await? && resource.can_view(user, record).await?)
        })
    }

    fn page_url<'a>(
        &'a self,
        context: &'a Context,
        name: &'a str,
        record: Option<&'a VerifiedParent>,
        absolute: bool,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let resource = context.resource_by_identity::<P, A>(&self.identity)?;
            let Some(page) = context.panel.resource_page(&resource.slug, name) else {
                return Ok(None);
            };
            let key = record.map(|record| record.route_key.as_str());
            if page.slug().contains("{record}") != key.is_some() {
                return Ok(None);
            }
            let Some(destination) = origin::destination(context, page, key, None).await? else {
                return Ok(None);
            };
            let allowed = match page.bind(destination).await {
                Ok((_, access)) => access.allowed(),
                Err(error) if error.status().is_client_error() => false,
                Err(error) => return Err(error),
            };
            if !allowed {
                return Ok(None);
            }
            let mut url = resource
                .url()
                .context(context)
                .page(name)
                .absolute(absolute);
            if let Some(key) = key {
                url = url.record(key);
            }
            url.build().map(Some)
        })
    }

    fn index_url<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, String> {
        Box::pin(async move {
            context
                .resource_by_identity::<P, A>(&self.identity)?
                .accessible_index_url(context)
                .await
        })
    }
}

/// A parent record the request named and the user may view.
#[derive(Clone)]
pub(crate) struct VerifiedParent {
    identity: Arc<()>,
    /// The route parameter value that named the record.
    value: String,
    pub(crate) record: Instance,
    pub(crate) route_key: String,
}

/// The parent records verified for the current request, by parent resource.
#[derive(Default)]
struct VerifiedParents(Mutex<Vec<VerifiedParent>>);

tokio::task_local! {
    /// The parents verified for one stored origin, kept apart from the live request's.
    static ORIGIN_PARENTS: Arc<VerifiedParents>;
}

/// The parents verified for the stored origin being rebound, or else for the request.
fn verified_parents() -> Option<Arc<VerifiedParents>> {
    ORIGIN_PARENTS
        .try_with(Arc::clone)
        .ok()
        .or_else(panel_local::<VerifiedParents>)
}

/// Rebinds a stored origin and reads through it with parents of its own, so origins under
/// different parents can be read in one request without mixing their records.
pub(crate) fn with_origin_parents<F: Future>(future: F) -> impl Future<Output = F::Output> {
    ORIGIN_PARENTS.scope(Arc::default(), future)
}

/// The parents a rebound origin verified, for reads through it after the rebinding returns.
#[cfg(feature = "agents")]
#[derive(Clone)]
pub(crate) struct OriginParents(Arc<VerifiedParents>);

#[cfg(feature = "agents")]
impl OriginParents {
    /// The parents of the stored origin being rebound, or `None` on the request's own page.
    pub(crate) fn current() -> Option<Self> {
        ORIGIN_PARENTS
            .try_with(|parents| Self(Arc::clone(parents)))
            .ok()
    }

    /// Runs `future` under the origin's parents, or the request's without an origin.
    pub(crate) async fn scope<F: Future>(parents: Option<&Self>, future: F) -> F::Output {
        match parents {
            Some(parents) => ORIGIN_PARENTS.scope(Arc::clone(&parents.0), future).await,
            None => future.await,
        }
    }
}

tokio::task_local! {
    /// The parent keys an agent tool call names, by route parameter, in place of the request's.
    static TOOL_PARENTS: Arc<[(String, String)]>;
}

/// Runs an agent tool call as the nested API request for the parents its arguments name, with
/// parents verified for this call alone, so calls under different parents never share one.
#[cfg(feature = "agents")]
pub(crate) async fn with_tool_parents<F: Future>(
    keys: Vec<(String, String)>,
    future: F,
) -> F::Output {
    TOOL_PARENTS
        .scope(keys.into(), with_origin_parents(future))
        .await
}

/// Whether an agent tool call names the parents, so the request's page doesn't.
pub(crate) fn names_tool_parents() -> bool {
    TOOL_PARENTS.try_with(|_| ()).is_ok()
}

/// The value that names the ancestor's record: the tool call's key, or the route parameter's.
fn route_value(context: &Context, parameter: &str) -> Option<String> {
    TOOL_PARENTS
        .try_with(|keys| {
            keys.iter()
                .find(|(name, _)| name == parameter)
                .map(|(_, value)| value.clone())
        })
        .unwrap_or_else(|_| context.request().route(parameter).map(str::to_owned))
}

fn current(identity: &Arc<()>) -> Option<VerifiedParent> {
    let parents = verified_parents()?;
    let parents = parents.0.lock().expect("verified parents");
    parents
        .iter()
        .find(|parent| Arc::ptr_eq(&parent.identity, identity))
        .cloned()
}

/// The record the request verified for the parent resource with `identity`.
pub(crate) fn verified_parent(identity: &Arc<()>) -> Option<Instance> {
    current(identity).map(|parent| parent.record)
}

fn remember(parent: VerifiedParent) {
    if let Some(parents) = verified_parents() {
        parents.0.lock().expect("verified parents").push(parent);
    }
}

/// Checks access to each ancestor that the request names, from the outermost, so every
/// ancestor's lookup is scoped to its own parent.
pub(crate) async fn resolve(
    context: &Context,
    ancestors: &[Ancestor],
    api: bool,
) -> laravel::Result<()> {
    for ancestor in ancestors {
        let value = route_value(context, &ancestor.parameter).or_abort(404)?;
        if let Some(verified) = current(&ancestor.resource.identity) {
            // One request never mixes the records of two parents.
            if verified.value != value {
                return Err(laravel::abort(404));
            }
            continue;
        }
        let verified = ancestor
            .resource
            .definition
            .resolve(context, &ancestor.parameter, api)
            .await?;
        remember(verified);
    }
    Ok(())
}

/// Verifies the parents of a resource page before anything else about it. On a parent's own
/// record page, the record is the parent of the nested tables it embeds.
pub(crate) async fn resolve_page(
    context: &Context,
    resource: &ResourcePage,
    has_record: bool,
) -> laravel::Result<()> {
    resolve(context, &resource.ancestors, false).await?;
    if !has_record || current(&resource.identity).is_some() {
        return Ok(());
    }
    let Some(own) = context.panel.resources.iter().find_map(|registration| {
        registration
            .ancestors
            .iter()
            .find(|ancestor| Arc::ptr_eq(&ancestor.resource.identity, &resource.identity))
    }) else {
        return Ok(());
    };
    match own
        .resource
        .definition
        .resolve(context, "record", false)
        .await
    {
        Ok(verified) => remember(verified),
        // The page's own binding decides what the visitor sees.
        Err(error) if error.status().is_client_error() => {}
        Err(error) => return Err(error),
    }
    Ok(())
}

/// The route keys of the request's verified ancestors, from the outermost.
pub(crate) fn route_keys(ancestors: &[Ancestor]) -> Vec<(String, String)> {
    ancestors
        .iter()
        .filter_map(|ancestor| {
            let verified = current(&ancestor.resource.identity)?;
            Some((ancestor.parameter.clone(), verified.route_key))
        })
        .collect()
}

/// The route key of the request's verified record for the ancestor named by `parameter`.
pub(crate) fn current_route_key(ancestors: &[Ancestor], parameter: &str) -> Option<String> {
    let ancestor = ancestors
        .iter()
        .find(|ancestor| ancestor.parameter == parameter)?;
    current(&ancestor.resource.identity).map(|verified| verified.route_key)
}

/// Each ancestor's list and record, linked where the user can open them.
pub(crate) async fn breadcrumbs(
    context: &Context,
    ancestors: &[Ancestor],
) -> laravel::Result<Vec<Breadcrumb>> {
    let mut breadcrumbs = Vec::new();
    for ancestor in ancestors {
        let definition = &ancestor.resource.definition;
        let record = current(&ancestor.resource.identity).or_abort(404)?;
        let mut index = Breadcrumb::new(definition.breadcrumb(context)?);
        if let Some(url) = definition.page_url(context, "index", None, false).await? {
            index = index.url(url);
        }
        let mut title = Breadcrumb::new(definition.title(context, &record.record).await?);
        for name in ["view", "edit"] {
            if let Some(url) = definition
                .page_url(context, name, Some(&record), false)
                .await?
            {
                title = title.url(url);
                break;
            }
        }
        breadcrumbs.extend([index, title]);
    }
    Ok(breadcrumbs)
}

/// Whether another participant may view every ancestor and its record verified for the request.
#[cfg(feature = "agents")]
pub(crate) async fn allows_participant(
    context: &Context,
    ancestors: &[Ancestor],
    user: &Instance,
) -> laravel::Result<bool> {
    for ancestor in ancestors {
        let record = current(&ancestor.resource.identity).or_abort(404)?;
        if !ancestor
            .resource
            .definition
            .allows(context, user, &record.record)
            .await?
        {
            return Ok(false);
        }
    }
    Ok(true)
}

/// The title of the request's verified record of the innermost ancestor.
pub(crate) async fn parent_title(
    context: &Context,
    ancestors: &[Ancestor],
) -> laravel::Result<Option<String>> {
    let Some(ancestor) = ancestors.last() else {
        return Ok(None);
    };
    let record = current(&ancestor.resource.identity).or_abort(404)?;
    ancestor
        .resource
        .definition
        .title(context, &record.record)
        .await
        .map(Some)
}

impl Context {
    /// Returns the request's verified parent record of a nested resource, such as the course of
    /// a lesson page. Filament checks the parent resource's access, finds the record in the
    /// parent's scope and checks record access before any nested read.
    ///
    /// # Errors
    /// Fails with a 404 when the request hasn't verified a parent record of type `P`.
    pub fn parent_record<P: Model>(&self) -> laravel::Result<Arc<P>> {
        let parents = verified_parents().or_abort(404)?;
        let parents = parents.0.lock().map_err(|_| laravel::abort(500))?;
        parents
            .iter()
            .rev()
            .find_map(|parent| Arc::clone(&parent.record).downcast::<P>().ok())
            .or_abort(404)
    }
}
