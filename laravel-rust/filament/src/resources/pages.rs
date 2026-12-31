//! Pages registered under a resource slug.

mod list_tab;
mod manage_related_records;
mod record_sub_navigation;
mod view_record;

use std::any::Any;
use std::collections::{BTreeMap, BTreeSet};
use std::sync::{Arc, Mutex, Weak};

use laravel::OrAbort;
use laravel::auth::{Access, Authenticatable};
use laravel::db::{self, IntoExpr};
use laravel::model::Model;
use laravel::routing::RouteModel;
use laravel::str::Str;
use laravel::url::RouteParam;
use serde::Serialize;
use url::form_urlencoded;

use super::relation_managers::Relations;
use super::{
    Record, Resource, ResourceRecord, parent, request_extension_access, request_user_access,
    valid_segment,
};
pub use crate::Page;
use crate::actions::{ActionHost, CreateAction, EditAction};
#[cfg(feature = "agents")]
use crate::agents::{Agent, Registration, ResolveSource};
use crate::forms::{BoxFuture, Form};
use crate::page::{AuthorizePage, BindRecord, PageTitle, ResourcePage};
use crate::pages::SubNavigationPosition;
use crate::panel::tenancy::{Verified, segment};
use crate::panel::{Settings, origin};
use crate::props::Prop;
use crate::tables::{ResolveAccess, Table};
use crate::{Context, Schema};
pub use list_tab::ListTab;
pub(crate) use manage_related_records::Managers;
pub use manage_related_records::{ContentTabPosition, ManageRelatedRecords};
pub(crate) use record_sub_navigation::Entry as SubNavigationEntry;
pub use record_sub_navigation::RecordSubNavigationEntry;
pub use view_record::ViewRecord;
pub(crate) use view_record::{ViewFill, ViewPage, disabled_view_form, has_fields};

#[derive(Clone, Debug)]
pub(crate) enum Kind {
    List(ListTabs),
    Create,
    Edit(Option<Box<Schema>>),
    View(Arc<ViewPage>),
    // The record title shown in the breadcrumbs, if the resource has one.
    Record(Option<Prop<String>>),
    Custom,
}

#[derive(Clone, Debug, Default)]
pub(crate) struct ListTabs {
    pub(crate) items: Arc<[(String, ListTab)]>,
    default: Option<String>,
}

impl ListTabs {
    pub(crate) fn new(
        tabs: impl IntoIterator<Item = (impl Into<String>, ListTab)>,
        default: Option<String>,
    ) -> Self {
        let mut keys = BTreeSet::new();
        let items = tabs
            .into_iter()
            .map(|(key, tab)| {
                let key = key.into();
                assert!(
                    !key.trim().is_empty() && keys.insert(key.clone()),
                    "invalid or duplicate tab key [{key}]"
                );
                (key, tab)
            })
            .collect();
        Self { items, default }
    }

    pub(crate) fn default_key(&self) -> Option<&str> {
        self.default
            .as_deref()
            .or_else(|| self.items.first().map(|(key, _)| key.as_str()))
    }
}

/// A resource page displaying the default resource table.
#[derive(Debug)]
pub struct ListRecords;

impl ListRecords {
    /// Sets the path relative to the resource slug.
    #[must_use]
    pub fn route(path: impl Into<String>) -> Page {
        let mut page = Page::new(path);
        page.route_kind = Some(Kind::List(ListTabs::default()));
        page
    }
}

/// A [`ListRecords`] page for a resource that manages its records in dialogs, without default
/// breadcrumbs.
#[derive(Debug)]
pub struct ManageRecords;

impl ManageRecords {
    /// Sets the path relative to the resource slug.
    #[must_use]
    pub fn route(path: impl Into<String>) -> Page {
        let mut page = ListRecords::route(path);
        page.manages_records = true;
        page
    }
}

/// A resource page displaying the create action's form.
#[derive(Debug)]
pub struct CreateRecord;

impl CreateRecord {
    /// Sets the path relative to the resource slug.
    #[must_use]
    pub fn route(path: impl Into<String>) -> Page {
        let mut page = Page::new(path);
        page.route_kind = Some(Kind::Create);
        page
    }
}

/// A resource page displaying the edit action's form.
#[derive(Debug)]
pub struct EditRecord;

impl EditRecord {
    /// Sets the path relative to the resource slug, including a `{record}` segment.
    #[must_use]
    pub fn route(path: impl Into<String>) -> Page {
        let mut page = Page::new(path);
        page.route_kind = Some(Kind::Edit(None));
        page
    }
}

/// A resource page about the record in its `{record}` path segment.
#[derive(Debug)]
pub struct RecordPage;

impl RecordPage {
    /// Sets the path relative to the resource slug, including a `{record}` segment.
    #[must_use]
    pub fn route(path: impl Into<String>) -> Page {
        let mut page = Page::new(path);
        page.route_kind = Some(Kind::Record(None));
        page
    }
}

#[derive(Clone, Debug)]
pub(crate) enum EditDestination {
    Stay,
    Redirect(String),
    Unavailable,
}

impl Context {
    pub(crate) fn matches_page_record<M: Model>(&self, model: &M) -> laravel::Result<bool> {
        Ok(self.subject::<M>()?.is_some_and(|target| {
            target.__connection().name() == model.__connection().name()
                && M::META.key.get(&target) == M::META.key.get(model)
        }))
    }

    pub(crate) fn page_record_key<M: Model>(&self) -> laravel::Result<M::Key> {
        match &self.page_record {
            Some(record) => Ok(M::META
                .key
                .get(record.downcast_ref::<M>().or_abort(404)?)
                .clone()),
            None => self.request().route_as("record"),
        }
    }
}

impl Page {
    /// Creates a custom resource page, optionally with a `{record}` path segment. Use
    /// [`RecordPage`] to resolve the record.
    #[must_use]
    pub fn route(path: impl Into<String>) -> Self {
        let mut page = Self::new(path);
        page.route_kind = Some(Kind::Custom);
        page
    }

    /// Replaces the edit action's fields on an [`EditRecord`] page, so saving writes only these.
    ///
    /// # Panics
    /// Panics on another kind of page.
    #[must_use]
    pub fn form(mut self, form: impl Into<Schema>) -> Self {
        *self.edit_form() = Some(Box::new(form.into()));
        self
    }

    /// Restores the edit action's form.
    ///
    /// # Panics
    /// Panics on another kind of page.
    #[must_use]
    pub fn without_form(mut self) -> Self {
        *self.edit_form() = None;
        self
    }

    fn edit_form(&mut self) -> &mut Option<Box<Schema>> {
        let Some(Kind::Edit(form)) = &mut self.route_kind else {
            panic!("a page form requires an edit page");
        };
        form
    }

    /// Replaces the tabs above the resource table on a [`ListRecords`] page.
    ///
    /// # Panics
    /// Panics on another kind of page or for blank or duplicate keys.
    #[must_use]
    pub fn tabs(mut self, tabs: impl IntoIterator<Item = (impl Into<String>, ListTab)>) -> Self {
        self.list_tabs().items = ListTabs::new(tabs, None).items;
        self
    }

    /// Selects a tab instead of the first one when the URL omits `tab`.
    ///
    /// # Panics
    /// Panics on another kind of page or at registration if the key isn't a tab.
    #[must_use]
    pub fn default_active_tab(mut self, key: impl Into<String>) -> Self {
        self.list_tabs().default = Some(key.into());
        self
    }

    /// Restores the first tab as the default.
    ///
    /// # Panics
    /// Panics on another kind of page.
    #[must_use]
    pub fn without_default_active_tab(mut self) -> Self {
        self.list_tabs().default = None;
        self
    }

    fn list_tabs(&mut self) -> &mut ListTabs {
        let Some(Kind::List(settings)) = &mut self.route_kind else {
            panic!("tabs require a list page");
        };
        settings
    }

    /// Builds the resource table with this list page's tabs for custom content.
    ///
    /// # Panics
    /// Panics on another kind of page, for an unknown default tab or for an unavailable list.
    #[must_use]
    pub fn get_table<M: Model + Serialize, A: Authenticatable>(
        &self,
        resource: &Resource<M, A>,
    ) -> Table<A> {
        self.list_table(resource, request_user_access::<A>)
            .bind_resource_actions(resource)
    }

    /// Like [`get_table()`](Self::get_table), for pages registered with `pages_from_extension()`.
    ///
    /// # Panics
    /// Panics under the same conditions as [`get_table()`](Self::get_table).
    #[must_use]
    pub fn get_table_from_extension<M: Model + Serialize, A: Send + Sync + 'static>(
        &self,
        resource: &Resource<M, A>,
    ) -> Table<A> {
        self.list_table(resource, request_extension_access::<A>)
    }

    fn list_table<M: Model + Serialize, A: Send + Sync + 'static>(
        &self,
        resource: &Resource<M, A>,
        access: ResolveAccess<A>,
    ) -> Table<A> {
        let Some(Kind::List(tabs)) = &self.route_kind else {
            panic!("a list table requires a list page");
        };
        let Some(default) = tabs.default_key() else {
            return resource.table_for(None, access).default_to_record_dialogs();
        };
        let (_, tab) = tabs
            .items
            .iter()
            .find(|(key, _)| key == default)
            .expect("the default tab must be one of the list page tabs");
        for (_, tab) in tabs.items.iter() {
            resource
                .list_layers(tab.list.as_deref())
                .expect("invalid list for tab");
        }
        resource
            .table_for(tab.list.as_deref(), access)
            .resource_tabs(&resource.slug, tabs.clone())
            .default_to_record_dialogs()
    }
}

// The panel owns its resources. Keep only a weak reference back to each live panel.
pub(crate) type Panels = Arc<Mutex<BTreeMap<String, (Weak<Settings>, String)>>>;
type ListTable<M, A> = fn(&Resource<M, A>, &Page) -> Schema;
type CreateForm<M, A> = fn(&Resource<M, A>) -> Schema;
type EditPage<M, A> = fn(&Resource<M, A>, Page) -> (Page, PageTitle);
type ConfigureView<M, A> = fn(&Resource<M, A>, &mut Page);
type RecordTitle<M, A> = fn(&Resource<M, A>) -> Option<Prop<String>>;
type BindActions<M, A> = fn(&Resource<M, A>, &mut Page, &str);
/// The relative URL of a record page for the current page's record, with a context bound to that
/// page and record, when the caller can open it.
pub(crate) type SubNavigationLink =
    for<'a> fn(&'a Context, &'a Page, &'a str) -> BoxFuture<'a, Option<(String, Context)>>;

pub(super) struct Pages<M: ResourceRecord, A> {
    pub(super) panels: Panels,
    pub(super) relations: Option<Relations>,
    pub(super) uses_extension: bool,
    routes: Vec<(String, Page)>,
    authorize: Option<AuthorizePage>,
    #[cfg(feature = "agents")]
    agent_source: Option<ResolveSource>,
    table: Option<ListTable<M, A>>,
    bind_actions: Option<BindActions<M, A>>,
    create_form: Option<CreateForm<M, A>>,
    edit_page: Option<EditPage<M, A>>,
    view_page: Option<ConfigureView<M, A>>,
    record_title: Option<RecordTitle<M, A>>,
    bind_record: Option<BindRecord>,
    route_key: Option<fn(&M) -> String>,
    label: String,
    plural: Option<String>,
    title_case: bool,
    defaults: Page,
    protects_editors: bool,
    sub_navigation: Option<Prop<Vec<RecordSubNavigationEntry>>>,
    sub_navigation_link: Option<SubNavigationLink>,
    sub_navigation_position: Option<SubNavigationPosition>,
}

impl<M: ResourceRecord, A> Pages<M, A> {
    pub(super) fn new(label: &str) -> Self {
        Self {
            panels: Panels::default(),
            relations: None,
            uses_extension: false,
            routes: Vec::new(),
            authorize: None,
            #[cfg(feature = "agents")]
            agent_source: None,
            table: None,
            bind_actions: None,
            create_form: None,
            edit_page: None,
            view_page: None,
            record_title: None,
            bind_record: None,
            route_key: None,
            label: label.kebab().replace('-', " "),
            plural: None,
            title_case: true,
            defaults: Page::new(""),
            protects_editors: false,
            sub_navigation: None,
            sub_navigation_link: None,
            sub_navigation_position: None,
        }
    }
}

impl<M: Model, A: 'static> Resource<M, A> {
    /// Replaces the resource pages, reading as the authenticated user.
    ///
    /// # Panics
    /// Panics for blank or duplicate names or invalid paths.
    #[must_use]
    pub fn pages(mut self, pages: impl IntoIterator<Item = (impl Into<String>, Page)>) -> Self
    where
        M: Serialize + RouteModel<Key: IntoExpr> + RouteParam,
        A: Authenticatable,
    {
        self.table_access = Some(request_user_access::<A>);
        self.page_table = Some(Self::get_table);
        self.pages.bind_actions = Some(|resource, page, name| {
            // A second editor or viewer still handles its own action in a modal.
            let current_action = match page.route_kind {
                Some(Kind::Edit(_)) => "edit",
                Some(Kind::View(_)) => "view",
                _ => name,
            };
            page.schema.action_host =
                Some(ActionHost::resource(resource, Some(current_action), None));
            if let Some(header) = page.header_actions.as_deref_mut() {
                header.action_host = Some(ActionHost::resource(
                    resource,
                    Some(current_action),
                    page.route_kind.as_ref(),
                ));
            }
        });
        self.pages.create_form =
            Some(|resource| Schema::new([resource.get_create_form_content_component()]));
        self.pages.edit_page = Some(Self::edit_page);
        self.with_pages(
            pages,
            false,
            |context, slug, creating| {
                Box::pin(async move {
                    let Some(user) = context.request().user::<A>().await? else {
                        return Ok(Access::deny_with_status(401));
                    };
                    context
                        .panel
                        .resource::<M, A>(slug)?
                        .page_access(context, &user, creating)
                        .await
                })
            },
            |resource, page| Schema::new([page.get_table(resource)]),
        )
    }

    /// Builds the create form for a custom create page layout.
    ///
    /// # Panics
    /// Panics if the registered `create` action isn't a create action.
    #[must_use]
    pub fn get_create_form_content_component(&self) -> Form
    where
        M: Serialize + RouteModel<Key: IntoExpr> + RouteParam,
        A: Authenticatable,
    {
        let identity = Arc::clone(&self.identity);
        let redirect = Prop::from(move |context: Context| {
            let resource = context.resource_by_identity::<M, A>(&identity);
            async move {
                let resource = resource?;
                if let Some(record) = resource.accessible_edit_record(&context, "edit").await? {
                    return resource
                        .url()
                        .context(&context)
                        .page("edit")
                        .record(record.as_ref())
                        .build();
                }
                resource.accessible_index_url(&context).await
            }
        });
        let action = if self.actions.definition("create").is_some() {
            self.action("create")
        } else {
            CreateAction::new().inline().place(Some(self))
        };
        action
            .expect("register CreateAction::new() on the resource to use a create page")
            .into_create_page_form::<M, A>(Arc::clone(&self.identity), self.cancel_url(), redirect)
    }

    /// Builds the edit form for a custom edit page layout.
    ///
    /// # Panics
    /// Panics if the registered `edit` action isn't an edit action.
    #[must_use]
    pub fn get_edit_form_content_component(&self) -> Form
    where
        M: Serialize + RouteModel<Key: IntoExpr> + RouteParam,
        A: Authenticatable,
    {
        let identity = Arc::clone(&self.identity);
        let redirect = Prop::from(move |context: Context| {
            let resource = context.resource_by_identity::<M, A>(&identity);
            async move {
                let resource = resource?;
                let page = context.resource_page_name().or_abort(404)?;
                if let Some(record) = resource.accessible_edit_record(&context, page).await? {
                    if context.request().route("record") != Some(&record.to_route_param()) {
                        let url = resource
                            .url()
                            .context(&context)
                            .page(page)
                            .record(record.as_ref())
                            .build()?;
                        return Ok(EditDestination::Redirect(url));
                    }
                    let writing = context.writing();
                    writing.replace_subject((*record).clone())?;
                    let _ = writing.publish_subject();
                    return Ok(EditDestination::Stay);
                }
                let index = resource.accessible_index_url(&context).await?;
                Ok(if index.is_empty() {
                    EditDestination::Unavailable
                } else {
                    EditDestination::Redirect(index)
                })
            }
        });
        let action = if self.actions.definition("edit").is_some() {
            self.action("edit")
        } else {
            EditAction::new().inline().place(Some(self))
        };
        action
            .expect("register EditAction::new() on the resource to use an edit page")
            .into_edit_page_form(self.cancel_url(), redirect)
    }

    fn cancel_url(&self) -> Prop<String>
    where
        A: Authenticatable,
    {
        let identity = Arc::clone(&self.identity);
        Prop::from(move |context: Context| {
            let resource = context.resource_by_identity::<M, A>(&identity);
            async move { resource?.accessible_index_url(&context).await }
        })
    }

    /// The list a user returns to, if they can open it. A nested resource falls back to its
    /// parent's pages.
    pub(super) async fn accessible_index_url(&self, context: &Context) -> laravel::Result<String> {
        match self.accessible_list_url(context, true).await? {
            Some(url) => Ok(url),
            None => self.parent_fallback_url(context).await,
        }
    }

    async fn accessible_edit_record(
        &self,
        context: &Context,
        name: &str,
    ) -> laravel::Result<Option<Arc<M>>>
    where
        M: RouteModel<Key: IntoExpr> + RouteParam,
        A: Authenticatable,
    {
        let Some(page) = context
            .panel
            .resource_page(&self.slug, name)
            .filter(|page| matches!(page.route_kind, Some(Kind::Edit(_))))
        else {
            return Ok(None);
        };
        let Some(record) = context.subject::<M>()? else {
            return Ok(None);
        };
        let key = M::META.key.get(&record);
        let route_key = if M::META.route_key == M::META.key.name() {
            record.to_route_param()
        } else {
            // An after hook may have changed the route key through a separate instance.
            let user = context.request().user::<A>().await?.or_abort(401)?;
            let Some(fresh) = self
                .scoped(&user, Some(key))?
                .use_write_connection()
                .find(key.clone())
                .await?
            else {
                return Ok(None);
            };
            fresh.to_route_param()
        };
        // Only the current record keeps the verified query restored by `continuation()`.
        let source = context.request();
        let query = if source
            .extension::<origin::Origin>()
            .is_some_and(|origin| origin.slug == page.slug())
            && source.route("record") == Some(&route_key)
        {
            source.uri().query()
        } else {
            None
        };
        let Some(destination) = origin::destination(context, page, Some(&route_key), query).await?
        else {
            return Ok(None);
        };
        if !page
            .resource_authorization_response(&destination)
            .await?
            .allowed()
        {
            return Ok(None);
        }
        let (bound, access) = self.bind_edit_record(&destination, true).await?;
        if access.allowed()
            && page.own_authorization_response(&bound).await?.allowed()
            && let Some(fresh) = bound.subject::<M>()?
            && fresh.__connection().name() == record.__connection().name()
            && M::META.key.get(&fresh) == key
        {
            return Ok(Some(fresh));
        }
        Ok(None)
    }

    fn edit_page(&self, mut page: Page) -> (Page, PageTitle)
    where
        M: Serialize + RouteModel<Key: IntoExpr> + RouteParam,
        A: Authenticatable,
    {
        assert!(
            self.actions
                .definition("edit")
                .is_none_or(|action| action.is_edit()),
            "register EditAction::new() on the resource to use an edit page"
        );
        let page_form = match &page.route_kind {
            Some(Kind::Edit(Some(schema))) => Some((**schema).clone()),
            _ => None,
        };
        assert!(
            !(page.has_content && page_form.is_some()),
            "an edit page can't combine content() with form()"
        );
        if !page.has_content {
            let mut form = self.get_edit_form_content_component();
            if let Some(schema) = page_form {
                // The page's fields replace the action's, so saving writes only those.
                form = form.schema(schema);
            }
            page = page.content([form]);
        }
        page.bind_record = Some(|context| {
            Box::pin(async move {
                let resource = context.resource::<M, A>(context.resource_slug().or_abort(404)?)?;
                resource.bind_edit_record(&context, false).await
            })
        });
        let title = Prop::from(|context: Context| async move {
            let resource = context.resource::<M, A>(context.resource_slug().or_abort(404)?)?;
            let user = context.request().user::<A>().await?.or_abort(401)?;
            let record = context.subject::<M>()?.or_abort(404)?;
            Ok(crate::localization::replace(
                "filament-panels::resources/pages/edit-record.title",
                &[("label", resource.get_record_title(&user, &record).await?)],
            ))
        });
        (
            page,
            PageTitle::Edit {
                fallback: self.title_case_label(),
                title,
            },
        )
    }

    async fn bind_edit_record(
        &self,
        context: &Context,
        use_write_connection: bool,
    ) -> laravel::Result<(Context, Access)>
    where
        M: RouteModel<Key: IntoExpr>,
        A: Authenticatable,
    {
        let user = context.request().user::<A>().await?.or_abort(401)?;
        let Some(record) = self
            .resolve_page_record(context, &user, use_write_connection)
            .await?
        else {
            return Ok((context.clone(), Access::deny_as_not_found()));
        };
        let access = self.edit_authorization_response(&user, &record).await?;
        let mut bound = context.for_record(Some(record));
        bound.page_record = bound.subject_instance();
        if access.allowed()
            && let Some(action) = self.actions.definition("edit")
            && !action.is_authorized(&bound).await?
        {
            return Ok((bound, Access::deny_with_status(403)));
        }
        Ok((bound, access))
    }

    async fn resolve_page_record(
        &self,
        context: &Context,
        access: &A,
        use_write_connection: bool,
    ) -> laravel::Result<Option<M>>
    where
        M: RouteModel<Key: IntoExpr>,
    {
        let Ok(key) = context
            .request()
            .route_as::<<M as RouteModel>::Key>("record")
        else {
            return Ok(None);
        };
        let column = db::col(format!("{}.{}", M::META.table, M::META.route_key));
        let mut query = self.scoped(access, None)?.filter(column.eq(key));
        if use_write_connection {
            query = query.use_write_connection();
        }
        let Some(record) = query.first().await? else {
            return Ok(None);
        };
        Ok(self.can_view(access, &record).await?.then_some(record))
    }

    // Record pages show the record title in their breadcrumbs when the resource has one.
    fn record_title_prop(&self) -> Option<Prop<String>>
    where
        M: Serialize,
        A: Send + Sync,
    {
        self.record_title_attribute.as_ref()?;
        let caller = self.table_access.expect("resource page caller");
        Some(Prop::from(move |context: Context| async move {
            let access = caller(&context).await?;
            let record = context.subject::<M>()?.or_abort(404)?;
            context
                .resource::<M, A>(context.resource_slug().or_abort(404)?)?
                .get_record_title(&access, &record)
                .await
        }))
    }

    /// Whether the named page binds this record and permits the current caller.
    ///
    /// # Errors
    /// Returns a policy or record resolution failure.
    pub async fn can_access_record_page(
        &self,
        context: &Context,
        name: &str,
        record: &M,
    ) -> laravel::Result<bool>
    where
        M: Serialize,
        A: Send + Sync,
    {
        let Some(page) = context.panel.resource_page(&self.slug, name) else {
            return Ok(false);
        };
        let Some(caller) = self.table_access else {
            return Ok(false);
        };
        let access = caller(context).await?;
        Ok(self
            .authorized_record_page_key(context, page, &access, record)
            .await?
            .is_some())
    }

    pub(crate) async fn authorized_record_page_key(
        &self,
        context: &Context,
        page: &Page,
        access: &A,
        model: &M,
    ) -> laravel::Result<Option<String>>
    where
        M: Serialize,
    {
        Ok(self
            .authorized_record_page(context, page, access, model)
            .await?
            .map(|(key, _)| key))
    }

    /// The record's route key and a context bound to the page and record, when the caller can
    /// open it.
    async fn authorized_record_page(
        &self,
        context: &Context,
        page: &Page,
        access: &A,
        model: &M,
    ) -> laravel::Result<Option<(String, Context)>>
    where
        M: Serialize,
    {
        if M::META.route_key != M::META.key.name()
            && !self
                .form_columns(access, model)
                .await?
                .contains(M::META.route_key)
        {
            return Ok(None);
        }
        let key = self.pages.route_key.expect("registered page")(model);
        let Some(destination) = origin::destination(context, page, Some(&key), None).await? else {
            return Ok(None);
        };
        // A non-unique route key may resolve to a different record in this tenant.
        let (bound, decision) = page.bind(destination).await?;
        if !decision.allowed()
            || (page.bind_record.is_some() && !bound.matches_page_record(model)?)
        {
            return Ok(None);
        }
        Ok(Some((key, bound)))
    }

    /// Like [`pages()`](Self::pages), using verified access added by middleware.
    ///
    /// # Panics
    /// Panics for blank or duplicate names, invalid paths, create pages or edit pages.
    #[must_use]
    pub fn pages_from_extension(
        mut self,
        pages: impl IntoIterator<Item = (impl Into<String>, Page)>,
    ) -> Self
    where
        M: Serialize + RouteModel<Key: IntoExpr> + RouteParam,
        A: Send + Sync,
    {
        self.table_access = Some(request_extension_access::<A>);
        self.page_table = Some(Self::get_table_from_extension);
        self.pages.bind_actions = Some(|_, page, _| {
            page.schema.action_host = Some(ActionHost::from_extension::<M>());
        });
        self.pages.create_form = None;
        self.pages.edit_page = None;
        self.with_pages(
            pages,
            true,
            |context, slug, creating| {
                Box::pin(async move {
                    let Some(access) = context.request().extension::<A>() else {
                        return Ok(Access::deny_with_status(403));
                    };
                    context
                        .panel
                        .resource::<M, A>(slug)?
                        .page_access(context, access, creating)
                        .await
                })
            },
            |resource, page| Schema::new([page.get_table_from_extension(resource)]),
        )
    }

    async fn page_access(
        &self,
        context: &Context,
        user: &A,
        creating: bool,
    ) -> laravel::Result<Access> {
        let access = self.view_any_authorization_response(user).await?;
        if creating && access.allowed() {
            if let Some(action) = self.actions.definition("create")
                && !action.is_authorized(context).await?
            {
                return Ok(Access::deny_with_status(403));
            }
            return self.create_authorization_response(user).await;
        }
        Ok(access)
    }

    fn with_pages(
        mut self,
        pages: impl IntoIterator<Item = (impl Into<String>, Page)>,
        uses_extension: bool,
        authorize: AuthorizePage,
        table: ListTable<M, A>,
    ) -> Self
    where
        M: Serialize + RouteModel<Key: IntoExpr> + RouteParam,
        A: Send + Sync,
    {
        self.pages.uses_extension = uses_extension;
        self.pages.view_page = Some(Self::configure_view_page);
        self.pages.record_title = Some(Self::record_title_prop);
        self.pages.bind_record = Some(|context| {
            Box::pin(async move {
                let resource = context.resource::<M, A>(context.resource_slug().or_abort(404)?)?;
                let access = resource.table_access.expect("resource page caller")(&context).await?;
                let Some(record) = resource
                    .resolve_page_record(&context, &access, false)
                    .await?
                else {
                    return Ok((context, Access::deny_as_not_found()));
                };
                let mut bound = context.for_record(Some(record));
                bound.page_record = bound.subject_instance();
                Ok((bound, Access::allow()))
            })
        });
        self.pages.route_key = Some(RouteParam::to_route_param);
        self.pages.sub_navigation_link = Some(|context, page, name| {
            Box::pin(async move {
                let resource = context.resource::<M, A>(context.resource_slug().or_abort(404)?)?;
                let access = resource.table_access.expect("resource page caller")(context).await?;
                let record = context.subject::<M>()?.or_abort(404)?;
                let Some((key, bound)) = resource
                    .authorized_record_page(context, page, &access, &record)
                    .await?
                else {
                    return Ok(None);
                };
                let url = resource
                    .url()
                    .context(context)
                    .page(name)
                    .record(key)
                    .absolute(false)
                    .build()?;
                Ok(Some((url, bound)))
            })
        });
        #[cfg(feature = "agents")]
        {
            self.agent_tools = Some(super::api::tools::Handlers::new());
        }
        self.page_routes(
            pages,
            authorize,
            table,
            #[cfg(feature = "agents")]
            ResolveSource {
                uses_extension,
                bind: Self::bind_agent,
                populate: Self::populate_agent_source,
            },
        )
    }
}

impl Resource<Record<String>, Context> {
    /// Registers list pages on this source resource.
    ///
    /// # Panics
    /// Panics for invalid routes, unknown lists or model-only page types.
    #[must_use]
    pub fn pages(mut self, pages: impl IntoIterator<Item = (impl Into<String>, Page)>) -> Self {
        self.pages.bind_actions = Some(|resource, page, _| {
            page.schema.action_host = Some(ActionHost::source(resource, false));
            if let Some(header) = page.header_actions.as_deref_mut() {
                header.action_host = Some(ActionHost::source(
                    resource,
                    matches!(page.route_kind, Some(Kind::List(_))),
                ));
            }
        });
        self.page_routes(
            pages,
            |context, slug, _| {
                Box::pin(async move {
                    context
                        .resource::<Record<String>, Context>(slug)?
                        .view_any_authorization_response(context)
                        .await
                })
            },
            |resource, page| {
                let Some(Kind::List(tabs)) = &page.route_kind else {
                    unreachable!()
                };
                Schema::new([resource.source_table(None, Some(tabs))])
            },
            #[cfg(feature = "agents")]
            ResolveSource {
                uses_extension: true,
                bind: |context, _| {
                    Box::pin(async move { Ok((context.clone(), serde_json::Value::Null)) })
                },
                populate: |_, _, source| {
                    Box::pin(async move {
                        source.participants.clear();
                        Ok(())
                    })
                },
            },
        )
    }
}

impl<M: Model, A: 'static> Resource<M, A> {
    pub(crate) async fn can_access_action_page(
        &self,
        context: &Context,
        name: &str,
    ) -> laravel::Result<bool>
    where
        M: Serialize,
        A: Authenticatable,
    {
        let page = context
            .panel
            .resource_page(&self.slug, name)
            .or_abort(404)?;
        if name == "create" {
            let Some(destination) = origin::destination(context, page, None, None).await? else {
                return Ok(false);
            };
            return page.can_access(&destination).await;
        }
        let user = context.request().user::<A>().await?.or_abort(401)?;
        let record = context.subject::<M>()?.or_abort(404)?;
        Ok(self
            .authorized_record_page_key(context, page, &user, &record)
            .await?
            .is_some())
    }

    pub(crate) fn action_url(&self, page: &'static str) -> Option<Prop<String>> {
        let (_, destination) = self.pages.routes.iter().find(|(name, _)| name == page)?;
        if page == "create" {
            return (!destination.slug().contains("{record}")).then(|| self.page_url(page, true));
        }
        if !destination.slug().contains("{record}") {
            return None;
        }
        let param = self.pages.route_key?;
        let identity = Arc::clone(&self.identity);
        Some(Prop::from(move |context: Context| {
            let resource = context.resource_by_identity::<M, A>(&identity);
            async move {
                let record = context.subject::<M>()?.or_abort(404)?;
                resource?
                    .url()
                    .context(&context)
                    .page(page)
                    .record(param(&record))
                    .build()
            }
        }))
    }
}

impl<M: ResourceRecord, A: 'static> Resource<M, A> {
    fn page_url(&self, page: &'static str, absolute: bool) -> Prop<String> {
        let identity = Arc::clone(&self.identity);
        Prop::from(move |context: Context| {
            let resource = context.resource_by_identity::<M, A>(&identity);
            async move {
                let resource = resource?;
                if !resource.has_page(page) {
                    return Ok(String::new());
                }
                resource
                    .url()
                    .context(&context)
                    .page(page)
                    .absolute(absolute)
                    .build()
            }
        })
    }

    /// The relative URL where a nested resource's breadcrumb lists its records, or an empty
    /// string.
    fn list_url(&self) -> Prop<String> {
        let identity = Arc::clone(&self.identity);
        Prop::from(move |context: Context| {
            let resource = context.resource_by_identity::<M, A>(&identity);
            async move {
                Ok(resource?
                    .accessible_list_url(&context, false)
                    .await?
                    .unwrap_or_default())
            }
        })
    }

    fn page_routes(
        mut self,
        pages: impl IntoIterator<Item = (impl Into<String>, Page)>,
        authorize: AuthorizePage,
        table: ListTable<M, A>,
        #[cfg(feature = "agents")] agent_source: ResolveSource,
    ) -> Self {
        #[cfg(feature = "agents")]
        {
            self.pages.agent_source = Some(agent_source);
        }
        self.pages.authorize = Some(authorize);
        self.pages.table = Some(table);
        self.pages.routes.clear();
        for (name, page) in pages {
            let name = name.into();
            assert!(
                !matches!(page.route_kind, Some(Kind::View(_))) || self.pages.view_page.is_some(),
                "a view page requires a model-backed resource"
            );
            assert!(
                !matches!(page.route_kind, Some(Kind::Record(_)))
                    || self.pages.bind_record.is_some(),
                "a record page requires a model-backed resource"
            );
            assert!(
                !matches!(page.route_kind, Some(Kind::Create)) || self.pages.create_form.is_some(),
                "register create pages with pages() and an authenticated user"
            );
            assert!(
                !matches!(page.route_kind, Some(Kind::Edit(_))) || self.pages.edit_page.is_some(),
                "register edit pages with pages() and an authenticated user"
            );
            assert!(
                valid_segment(&name) && !self.has_page(&name),
                "invalid or duplicate resource page name [{name}]"
            );
            let path = page.slug().trim_matches('/');
            assert!(
                !matches!(
                    page.route_kind,
                    Some(Kind::Edit(_) | Kind::View(_) | Kind::Record(_))
                ) || path.contains("{record}"),
                "a record page path must include {{record}}"
            );
            assert!(
                page.route_kind.is_some()
                    && (path.is_empty()
                        || path
                            .split('/')
                            .all(|part| valid_segment(part) || part == "{record}"))
                    && path.matches("{record}").count() <= usize::from(name != "index"),
                "invalid resource page path [{path}]"
            );
            self.pages.routes.push((name, page));
        }
        self
    }

    /// Whether this resource offers a named page.
    #[must_use]
    pub fn has_page(&self, name: &str) -> bool {
        self.pages.routes.iter().any(|(key, _)| key == name)
    }

    pub(crate) fn get_model_label(&self) -> &str {
        &self.pages.label
    }

    pub(crate) fn title_case_label(&self) -> String {
        if self.pages.title_case {
            self.pages
                .label
                .split(' ')
                .map(Str::upper_first)
                .collect::<Vec<_>>()
                .join(" ")
        } else {
            self.pages.label.clone()
        }
    }

    /// Overrides the singular label inferred from the model name.
    #[must_use]
    pub fn model_label(mut self, label: impl Into<String>) -> Self {
        self.pages.label = label.into();
        self
    }

    /// Overrides the plural of the model label.
    #[must_use]
    pub fn plural_model_label(mut self, label: impl Into<String>) -> Self {
        self.pages.plural = Some(label.into()).filter(|label| !label.trim().is_empty());
        self
    }

    /// Sets the resource's breadcrumb instead of its plural model label.
    #[must_use]
    pub fn breadcrumb(mut self, label: impl Into<String>) -> Self {
        self.pages.defaults = self.pages.defaults.breadcrumb(label);
        self
    }

    /// Whether to capitalize each word in titles and navigation labels.
    #[must_use]
    pub fn title_case_model_label(mut self, condition: bool) -> Self {
        self.pages.title_case = condition;
        self
    }

    /// Sets the default agent for this resource's pages.
    #[cfg(feature = "agents")]
    #[must_use]
    pub fn agent(mut self, agent: Agent<impl laravel::ai::Agent<Output = String> + Clone>) -> Self {
        self.pages.defaults.agent = Registration::Resource(agent.register());
        self
    }

    #[cfg(feature = "agents")]
    pub(super) fn default_agent(&self) -> Option<&crate::agents::RegisteredAgent> {
        match &self.pages.defaults.agent {
            Registration::Resource(agent) => Some(agent),
            _ => None,
        }
    }

    /// Disables the panel agent unless a page overrides the setting.
    #[cfg(feature = "agents")]
    #[must_use]
    pub fn without_agent(mut self) -> Self {
        self.pages.defaults = self.pages.defaults.without_agent();
        self
    }

    /// Restores the panel's default agent.
    #[cfg(feature = "agents")]
    #[must_use]
    pub fn inherit_agent(mut self) -> Self {
        self.pages.defaults = self.pages.defaults.inherit_agent();
        self
    }

    /// Turns error notifications on or off unless a page overrides the setting.
    #[must_use]
    pub fn error_notifications(mut self, condition: bool) -> Self {
        self.pages.defaults = self.pages.defaults.error_notifications(condition);
        self
    }

    /// Sets the fallback notification for failed requests on this resource's pages.
    #[must_use]
    pub fn register_error_notification(
        mut self,
        title: impl Into<String>,
        body: impl Into<String>,
    ) -> Self {
        self.pages.defaults = self.pages.defaults.register_error_notification(title, body);
        self
    }

    /// Sets the notification for this HTTP status unless a page overrides it.
    #[must_use]
    pub fn register_error_notification_for(
        mut self,
        status_code: u16,
        title: impl Into<String>,
        body: impl Into<String>,
    ) -> Self {
        self.pages.defaults =
            self.pages
                .defaults
                .register_error_notification_for(status_code, title, body);
        self
    }

    /// Shows nothing for this status on the resource's pages.
    #[must_use]
    pub fn hidden_error_notification(mut self, status_code: u16) -> Self {
        self.pages.defaults = self.pages.defaults.hidden_error_notification(status_code);
        self
    }

    /// Leaves this status to the browser's own error handling.
    #[must_use]
    pub fn disabled_error_notification(mut self, status_code: u16) -> Self {
        self.pages.defaults = self.pages.defaults.disabled_error_notification(status_code);
        self
    }

    /// Checks eligible forms on this resource's pages for concurrent edits by default.
    #[must_use]
    pub fn protect_against_conflicts(mut self, condition: bool) -> Self {
        self.pages.protects_editors = condition;
        self
    }

    /// Sets the index page's navigation label independently of its title.
    #[must_use]
    pub fn navigation_label(mut self, label: impl Into<String>) -> Self {
        self.pages.defaults = self.pages.defaults.navigation_label(label);
        self
    }

    /// Sets the icon beside the resource in navigation.
    #[must_use]
    pub fn navigation_icon(mut self, icon: impl Into<String>) -> Self {
        self.pages.defaults = self.pages.defaults.navigation_icon(icon);
        self
    }

    /// Sets the navigation icon while any resource page is open.
    #[must_use]
    pub fn active_navigation_icon(mut self, icon: impl Into<String>) -> Self {
        self.pages.defaults = self.pages.defaults.active_navigation_icon(icon);
        self
    }

    /// Groups the index page with other navigation items.
    #[must_use]
    pub fn navigation_group(mut self, group: impl Into<String>) -> Self {
        self.pages.defaults = self.pages.defaults.navigation_group(group);
        self
    }

    /// Sets the resource's navigation position, lowest first.
    #[must_use]
    pub fn navigation_sort(mut self, sort: i32) -> Self {
        self.pages.defaults = self.pages.defaults.navigation_sort(sort);
        self
    }

    /// Whether to link to the resource's index page in navigation.
    #[must_use]
    pub fn register_navigation(mut self, condition: bool) -> Self {
        self.pages.defaults = self.pages.defaults.register_navigation(condition);
        self
    }

    /// Links each record page to these pages for the same record, by name, using each page's
    /// navigation settings. A [`NavigationItem`](crate::navigation::NavigationItem) adds a custom
    /// link. A callback receives the record as the context's subject.
    ///
    /// Each named page must be a record page of this resource, and registering the panel panics
    /// when a fixed list names another page. Entries the caller can't open for the record are left
    /// out, and the sub-navigation is hidden when fewer than two remain.
    #[must_use]
    pub fn record_sub_navigation(
        mut self,
        navigation: impl Into<Prop<Vec<RecordSubNavigationEntry>>>,
    ) -> Self {
        self.pages.sub_navigation = Some(navigation.into());
        self
    }

    /// Sets where this resource's pages show their sub-navigation, instead of the panel's
    /// [`sub_navigation_position`](crate::Panel::sub_navigation_position).
    #[must_use]
    pub fn sub_navigation_position(mut self, position: SubNavigationPosition) -> Self {
        self.pages.sub_navigation_position = Some(position);
        self
    }

    pub(crate) fn plural_label(&self) -> String {
        self.pages
            .plural
            .clone()
            .unwrap_or_else(|| self.pages.label.plural())
    }

    pub(crate) fn default_navigation_icon(&self) -> Option<String> {
        self.pages
            .defaults
            .navigation_icon_name(false)
            .map(str::to_owned)
    }

    pub(crate) fn title_case_plural_label(&self) -> String {
        let mut label = self.plural_label();
        if self.pages.title_case {
            label = label
                .split(' ')
                .map(Str::upper_first)
                .collect::<Vec<_>>()
                .join(" ");
        }
        label
    }

    pub(super) fn breadcrumb_label(&self) -> String {
        self.pages
            .defaults
            .breadcrumb
            .clone()
            .unwrap_or_else(|| self.title_case_plural_label())
    }

    #[expect(
        clippy::too_many_lines,
        reason = "each page kind configures its route in one match"
    )]
    pub(super) fn register_pages(&self) -> Vec<Arc<Page>> {
        if self.pages.routes.is_empty() {
            return Vec::new();
        }
        assert!(
            valid_segment(&self.slug),
            "invalid resource page slug [{}]",
            self.slug
        );
        // Name a misspelled sub-navigation page at boot instead of failing its record pages.
        for entry in self
            .pages
            .sub_navigation
            .as_ref()
            .and_then(Prop::value)
            .into_iter()
            .flatten()
        {
            if let SubNavigationEntry::Page(name) = &entry.0 {
                assert!(
                    self.pages.routes.iter().any(|(route, page)| route == name
                        && matches!(
                            page.route_kind,
                            Some(Kind::Edit(_) | Kind::View(_) | Kind::Record(_))
                        )),
                    "record sub-navigation page [{name}] on resource [{}] must be a record page",
                    self.slug
                );
            }
        }
        let label = self.title_case_plural_label();
        let defaults = self.pages.defaults.clone().title(&label);
        let index_url = if self.parent.is_some() {
            self.list_url()
        } else {
            self.page_url("index", false)
        };
        self.pages
            .routes
            .iter()
            .map(|(name, page)| {
                let kind = page.route_kind.as_ref().expect("resource page");
                let mut page = page.clone();
                let title = match kind {
                    Kind::List(_) => {
                        if !page.has_content {
                            let schema = self.pages.table.expect("list table")(self, &page);
                            page = page.content(schema);
                        }
                        PageTitle::Fixed(label.clone())
                    }
                    Kind::Create => {
                        if !page.has_content {
                            let form = self.pages.create_form.expect("create form");
                            page = page.content(form(self));
                        }
                        PageTitle::Translated(
                            "filament-panels::resources/pages/create-record.title",
                            vec![("label", self.title_case_label())],
                        )
                    }
                    Kind::Edit(_) => {
                        let (editor, title) = self.pages.edit_page.expect("edit page")(self, page);
                        page = editor;
                        title
                    }
                    Kind::View(_) => {
                        self.pages.view_page.expect("view page")(self, &mut page);
                        PageTitle::Translated(
                            "filament-panels::resources/pages/view-record.title",
                            vec![("label", self.title_case_label())],
                        )
                    }
                    Kind::Record(_) => {
                        page.bind_record = self.pages.bind_record;
                        let title = self.pages.record_title.expect("record title");
                        page.route_kind = Some(Kind::Record(title(self)));
                        if let Some(related) = &page.managers.related {
                            page.breadcrumb.get_or_insert_with(|| related.label.clone());
                            PageTitle::Translated(
                                "filament-panels::resources/pages/manage-related-records.title",
                                vec![
                                    ("label", self.title_case_label()),
                                    ("relationship", related.label.clone()),
                                ],
                            )
                        } else {
                            PageTitle::Fixed(name.headline())
                        }
                    }
                    Kind::Custom => PageTitle::Fixed(name.headline()),
                };
                if let Some(bind) = self.pages.bind_actions {
                    bind(self, &mut page, name);
                }
                if matches!(kind, Kind::View(_) | Kind::Edit(_))
                    && page.managers.relations.is_none()
                {
                    page.managers.relations.clone_from(&self.pages.relations);
                }
                let resource = ResourcePage {
                    identity: Arc::clone(&self.identity),
                    slug: self.slug.clone(),
                    route_path: self.route_path(),
                    ancestors: self.ancestors(),
                    titles_parent: false,
                    name: name.clone(),
                    breadcrumb: defaults.breadcrumb.as_ref().unwrap_or(&label).clone(),
                    index_url: index_url.clone(),
                    creating: matches!(kind, Kind::Create),
                    protects_editors: self.pages.protects_editors,
                    authorize: self.pages.authorize.expect("page access"),
                    sub_navigation: self
                        .pages
                        .sub_navigation
                        .clone()
                        .zip(self.pages.sub_navigation_link),
                    sub_navigation_position: self.pages.sub_navigation_position,
                    #[cfg(feature = "agents")]
                    agent_source: self.pages.agent_source.expect("page agent source"),
                };
                page.on_resource(resource, &defaults, title).prepare()
            })
            .collect()
    }

    /// Starts an absolute URL to this instance's index page.
    pub fn url(&self) -> ResourceUrl<'_> {
        ResourceUrl {
            panels: &self.pages.panels,
            slug: &self.slug,
            page: "index",
            panel: None,
            context: None,
            tenant: None,
            record: None,
            parents: Vec::new(),
            query: Vec::new(),
            absolute: true,
        }
    }
}

/// A URL to a page on a registered resource.
#[derive(Debug)]
#[must_use]
pub struct ResourceUrl<'a> {
    panels: &'a Panels,
    slug: &'a str,
    page: &'a str,
    panel: Option<&'a str>,
    context: Option<&'a Context>,
    tenant: Option<&'a (dyn Any + Send + Sync)>,
    record: Option<String>,
    parents: Vec<(String, String)>,
    query: Vec<(String, String)>,
    absolute: bool,
}

impl<'a> ResourceUrl<'a> {
    /// Selects a named page instead of `index`.
    pub fn page(mut self, name: &'a str) -> Self {
        self.page = name;
        self
    }

    /// Selects a destination panel by ID.
    pub fn panel(mut self, id: &'a str) -> Self {
        self.panel = Some(id);
        self
    }

    /// Uses the current panel, tenant and request origin as defaults.
    pub fn context(mut self, context: &'a Context) -> Self {
        self.context = Some(context);
        self
    }

    /// Selects the destination tenant.
    pub fn tenant<T: Model>(mut self, tenant: &'a T) -> Self {
        self.tenant = Some(tenant);
        self
    }

    /// Supplies a model, resource record or key for the `{record}` path segment.
    pub fn record(mut self, record: impl RouteParam) -> Self {
        self.record = Some(record.to_route_param());
        self
    }

    /// Supplies a model, resource record or key for a parent's path segment of a nested
    /// resource, such as `parent("course", &course)`. Defaults to the parent the current request
    /// verified.
    pub fn parent(mut self, parameter: impl Into<String>, record: impl RouteParam) -> Self {
        self.parents
            .push((parameter.into(), record.to_route_param()));
        self
    }

    /// Appends a query parameter.
    pub fn query(mut self, key: impl Into<String>, value: impl RouteParam) -> Self {
        self.query.push((key.into(), value.to_route_param()));
        self
    }

    /// Whether to include the origin. Tenant domains always include it.
    pub fn absolute(mut self, condition: bool) -> Self {
        self.absolute = condition;
        self
    }

    /// Builds the URL without granting access to the destination.
    ///
    /// # Errors
    /// Returns an error for an unknown or ambiguous destination or missing parameter.
    pub fn build(mut self) -> laravel::Result<String> {
        let (panel, origin) = {
            let mut panels = self
                .panels
                .lock()
                .map_err(|_| laravel::Error::msg("resource panel lock failed"))?;
            panels.retain(|_, (panel, _)| panel.strong_count() > 0);
            let current = self
                .context
                .map(|context| context.panel.id.as_str())
                .filter(|id| panels.contains_key(*id));
            let target = self.panel.or(current).or_else(|| {
                panels
                    .keys()
                    .next()
                    .filter(|_| panels.len() == 1)
                    .map(String::as_str)
            });
            target
                .and_then(|id| panels.get(id))
                .and_then(|(panel, origin)| Some((panel.upgrade()?, origin.clone())))
                .ok_or_else(|| laravel::Error::msg("specify a registered panel for the resource"))?
        };
        let page = panel.resource_page(self.slug, self.page).ok_or_else(|| {
            laravel::Error::msg(format!(
                "resource [{}] has no page [{}]",
                self.slug, self.page
            ))
        })?;
        let mut segments = Vec::new();
        for part in page.slug().split('/') {
            let Some(parameter) = part
                .strip_prefix('{')
                .and_then(|part| part.strip_suffix('}'))
                .filter(|parameter| *parameter != "record")
            else {
                segments.push(part.to_owned());
                continue;
            };
            let key = self
                .parents
                .iter()
                .rev()
                .find(|(name, _)| name == parameter)
                .map(|(_, key)| key.clone())
                .or_else(|| {
                    let ancestors = &page.resource.as_ref()?.ancestors;
                    parent::current_route_key(ancestors, parameter)
                })
                .ok_or_else(|| {
                    laravel::Error::msg(format!(
                        "supply the [{parameter}] parent for page [{}] of resource [{}]",
                        self.page, self.slug
                    ))
                })?;
            segments.push(segment(&key).map_err(|_| {
                laravel::Error::msg(format!(
                    "supply a key for the [{parameter}] parent of resource [{}]",
                    self.slug
                ))
            })?);
        }
        let mut slug = segments.join("/");
        if slug.contains("{record}") {
            let key = self
                .record
                .as_deref()
                .ok_or_else(|| laravel::Error::msg("supply a record key"))?;
            slug = slug.replace("{record}", &segment(key)?);
        } else if let Some(record) = self.record {
            self.query.push(("record".to_owned(), record));
        }
        let tenant = self.tenant.or_else(|| {
            self.context?
                .request()
                .extension::<Verified>()
                .map(|verified| verified.model.as_ref())
        });
        let origin = self
            .context
            .map_or(origin, |context| context.request().origin());
        let prefix = panel.resource_prefix(tenant, &origin, self.absolute)?;
        let mut url = format!("{}/{slug}", prefix.trim_end_matches('/'));
        if !self.query.is_empty() {
            url.push('?');
            url.push_str(
                &form_urlencoded::Serializer::new(String::new())
                    .extend_pairs(self.query)
                    .finish(),
            );
        }
        Ok(url)
    }
}
