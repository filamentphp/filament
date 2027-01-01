mod filters;
mod state;

use std::collections::BTreeMap;
use std::marker::PhantomData;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Access;
use laravel::config::filesystems::Filesystems;
use serde::Serialize;
use serde_json::{Map, Value, json};

use crate::actions::Action;
#[cfg(feature = "agents")]
use crate::agents::{Agent, AgentContext, Registration, ResolveSource};
use crate::context::ActionStop;
use crate::error_notifications::{ErrorNotification, ErrorNotifications};
use crate::forms::BoxFuture;
#[cfg(feature = "database")]
use crate::forms::CallbackFuture;
use crate::navigation::{Badge, BadgeSetting, setting};
#[cfg(feature = "database")]
use crate::navigation::{GroupProps, record_sub_navigation};
use crate::notifications::Text;
#[cfg(feature = "database")]
use crate::pages::SubNavigationPosition;
use crate::panel::MethodRequest;
use crate::props::Prop;
#[cfg(feature = "database")]
use crate::resources::Ancestor;
#[cfg(feature = "database")]
use crate::resources::pages::{Kind, Managers, RecordSubNavigationEntry, SubNavigationLink};
#[cfg(feature = "database")]
use crate::schemas::presence;
use crate::schemas::{
    Component, Dispatch, Flex, Inner, InvalidArguments, Layout, MethodMode, Node, Responsive,
    SchemaLayout,
};
use crate::tables::FiltersLayout;
use crate::tree::{self, Mode, Tree};
use crate::{Color, Context, HtmlString, Schema};
use filters::PageFilters;
pub(crate) use state::{Frame, PageState};

pub(crate) type AuthorizePage = for<'a> fn(&'a Context, &'a str, bool) -> BoxFuture<'a, Access>;
#[cfg(feature = "database")]
pub(crate) type BindRecord = fn(Context) -> CallbackFuture<(Context, Access)>;

/// The method a notification button calls to run an action on the page.
const NOTIFICATION_ACTION: &str = "filament:notificationAction";

/// The settings a notification button reports, so the browser can show what the page would.
const NOTIFICATION_FEEDBACK: [&str; 6] = [
    "successNotification",
    "successNotificationTitle",
    "successRedirectUrl",
    "failureNotification",
    "failureNotificationTitle",
    "failureRedirectUrl",
];

#[derive(Clone, Debug)]
pub(crate) struct ResourcePage {
    #[cfg(feature = "database")]
    pub(crate) identity: Arc<()>,
    pub(crate) slug: String,
    /// The resource's slug, after each parent's slug and route parameter.
    #[cfg(feature = "database")]
    pub(crate) route_path: String,
    /// Each parent of a nested resource, from the outermost.
    #[cfg(feature = "database")]
    pub(crate) ancestors: Arc<[Ancestor]>,
    /// Whether the browser title names the parent record, since the page has no title of its own.
    #[cfg(feature = "database")]
    pub(crate) titles_parent: bool,
    pub(crate) name: String,
    pub(crate) breadcrumb: String,
    pub(crate) index_url: Prop<String>,
    pub(crate) creating: bool,
    pub(crate) protects_editors: bool,
    pub(crate) authorize: AuthorizePage,
    #[cfg(feature = "database")]
    pub(crate) sub_navigation: Option<(Prop<Vec<RecordSubNavigationEntry>>, SubNavigationLink)>,
    #[cfg(feature = "database")]
    pub(crate) sub_navigation_position: Option<SubNavigationPosition>,
    #[cfg(feature = "agents")]
    pub(crate) agent_source: ResolveSource,
}

#[derive(Clone, Debug)]
pub(crate) enum PageTitle {
    Fixed(String),
    Translated(&'static str, Vec<(&'static str, String)>),
    #[cfg(feature = "database")]
    Edit {
        fallback: String,
        title: Prop<String>,
    },
}

/// A plain heading or a fixed schema. `Kind` is inferred.
#[derive(Debug)]
pub struct PageHeading<Kind>(
    Option<String>,
    Option<Box<Schema>>,
    PhantomData<fn() -> Kind>,
);

impl<T: Into<String>> From<T> for PageHeading<String> {
    fn from(text: T) -> Self {
        Self(filled(text.into()), None, PhantomData)
    }
}

impl<T: Into<Schema>> From<T> for PageHeading<Schema> {
    fn from(schema: T) -> Self {
        Self(None, Some(Box::new(schema.into())), PhantomData)
    }
}

impl From<HtmlString> for PageHeading<Schema> {
    fn from(html: HtmlString) -> Self {
        Self::from([html])
    }
}

/// A label and optional destination in a page's breadcrumb trail.
#[derive(Clone, Debug, Serialize)]
pub struct Breadcrumb {
    label: Text,
    #[serde(skip_serializing_if = "Option::is_none")]
    url: Option<String>,
}

impl Breadcrumb {
    /// Creates a breadcrumb from plain text or explicitly marked HTML.
    #[must_use]
    pub fn new(label: impl Into<Text>) -> Self {
        Self {
            label: label.into(),
            url: None,
        }
    }

    /// Links the breadcrumb to a page.
    #[must_use]
    pub fn url(mut self, url: impl Into<String>) -> Self {
        self.url = filled(url.into());
        self
    }
}

impl From<Vec<Breadcrumb>> for Prop<Vec<Breadcrumb>> {
    fn from(items: Vec<Breadcrumb>) -> Self {
        Self::fixed(items)
    }
}

impl<const N: usize> From<[Breadcrumb; N]> for Prop<Vec<Breadcrumb>> {
    fn from(items: [Breadcrumb; N]) -> Self {
        Self::fixed(items.into())
    }
}

/// A page of a panel, served at the panel's path followed by its slug, such as `/admin/settings`.
#[derive(Clone, Debug)]
#[cfg_attr(
    feature = "database",
    expect(
        clippy::struct_excessive_bools,
        reason = "each flag is an independent page setting"
    )
)]
pub struct Page {
    slug: String,
    pub(crate) access_authorization: Option<Prop<Access>>,
    pub(crate) resource: Option<ResourcePage>,
    #[cfg(feature = "database")]
    pub(crate) route_kind: Option<Kind>,
    /// Whether a resource manages its records on this list page, which has no resource breadcrumbs.
    #[cfg(feature = "database")]
    pub(crate) manages_records: bool,
    #[cfg(feature = "database")]
    pub(crate) bind_record: Option<BindRecord>,
    #[cfg(feature = "database")]
    pub(crate) managers: Box<Managers>,
    #[cfg(feature = "database")]
    pub(crate) has_content: bool,
    header: Option<Box<Schema>>,
    heading_schema: Option<Box<Schema>>,
    subheading_schema: Option<Box<Schema>>,
    pub(crate) header_actions: Option<Box<Schema>>,
    footer: Option<Box<Schema>>,
    area_keys: Vec<&'static str>,
    pub(crate) breadcrumb: Option<String>,
    breadcrumbs: Option<Prop<Vec<Breadcrumb>>>,
    pub(crate) is_simple: bool,
    unsaved_data_changes_alert: Option<bool>,
    pub(crate) is_login: bool,
    #[cfg(feature = "agents")]
    pub(crate) agent: Registration,
    #[cfg(feature = "agents")]
    pub(crate) agent_context: Option<Arc<AgentContext>>,
    title: Option<PageTitle>,
    heading: Option<String>,
    subheading: Option<String>,
    navigation_label: Option<String>,
    navigation_icon: Option<String>,
    active_navigation_icon: Option<String>,
    navigation_sort: Option<i32>,
    navigation_group: Option<String>,
    pub(crate) navigation_parent_item: Prop<String>,
    pub(crate) navigation_badge: Badge,
    pub(crate) registers_navigation: Prop<bool>,
    #[cfg(feature = "database")]
    sub_navigation_position: Option<SubNavigationPosition>,
    pub(crate) schema: Schema,
    pub(crate) error_notifications: ErrorNotifications,
    filters: Arc<PageFilters>,
}

impl Page {
    /// Creates a page with this slug. Its title is the slug as a headline, such as "Site
    /// Settings" for `site-settings`, until [`Page::title`] sets one.
    #[must_use]
    pub fn new(slug: impl Into<String>) -> Self {
        Self {
            slug: slug.into(),
            access_authorization: None,
            resource: None,
            #[cfg(feature = "database")]
            route_kind: None,
            #[cfg(feature = "database")]
            manages_records: false,
            #[cfg(feature = "database")]
            bind_record: None,
            #[cfg(feature = "database")]
            managers: Box::default(),
            #[cfg(feature = "database")]
            has_content: false,
            header: None,
            heading_schema: None,
            subheading_schema: None,
            header_actions: None,
            footer: None,
            area_keys: Vec::new(),
            breadcrumb: None,
            breadcrumbs: None,
            is_simple: false,
            unsaved_data_changes_alert: None,
            is_login: false,
            #[cfg(feature = "agents")]
            agent: Registration::Inherit,
            #[cfg(feature = "agents")]
            agent_context: None,
            title: None,
            heading: None,
            subheading: None,
            navigation_label: None,
            navigation_icon: None,
            active_navigation_icon: None,
            navigation_sort: None,
            navigation_group: None,
            navigation_parent_item: "".into(),
            navigation_badge: Badge::default(),
            registers_navigation: true.into(),
            #[cfg(feature = "database")]
            sub_navigation_position: None,
            schema: Schema::default(),
            error_notifications: ErrorNotifications::default(),
            filters: Arc::default(),
        }
    }

    /// Creates a page whose schema fills the screen without panel navigation or a page header.
    /// Use [`Page::register_navigation`] to link to it from the panel.
    #[must_use]
    pub fn simple(slug: impl Into<String>) -> Self {
        Self {
            is_simple: true,
            registers_navigation: false.into(),
            ..Self::new(slug)
        }
    }

    /// Restricts visits, component requests and navigation, in addition to resource access.
    #[must_use]
    pub fn authorize_access(mut self, decision: impl Into<Prop<Access>>) -> Self {
        self.access_authorization = Some(decision.into());
        self
    }

    /// Removes the page's own restriction without changing resource access.
    #[must_use]
    pub fn without_authorize_access(mut self) -> Self {
        self.access_authorization = None;
        self
    }

    /// Returns the full decision, including any denial message or HTTP status. A resource record
    /// page resolves its route record first.
    ///
    /// # Errors
    /// Returns a failure to evaluate the resource or page authorization.
    pub async fn access_authorization_response(
        &self,
        context: &Context,
    ) -> laravel::Result<Access> {
        Ok(self.bind(context.clone()).await?.1)
    }

    pub(crate) async fn resource_authorization_response(
        &self,
        context: &Context,
    ) -> laravel::Result<Access> {
        match &self.resource {
            Some(resource) => {
                (resource.authorize)(context, &resource.slug, resource.creating).await
            }
            None => Ok(Access::allow()),
        }
    }

    pub(crate) async fn own_authorization_response(
        &self,
        context: &Context,
    ) -> laravel::Result<Access> {
        #[cfg(feature = "database")]
        if let Some(related) = &self.managers.related {
            let access = (related.authorize)(context).await?;
            if !access.allowed() {
                return Ok(access);
            }
        }
        match &self.access_authorization {
            Some(decision) => decision.resolve(context).await,
            None => Ok(Access::allow()),
        }
    }

    /// Whether the current user can visit this page, independently of navigation visibility.
    ///
    /// # Errors
    /// Returns a failure to evaluate the resource or page authorization.
    pub async fn can_access(&self, context: &Context) -> laravel::Result<bool> {
        Ok(self.access_authorization_response(context).await?.allowed())
    }

    pub(crate) const fn binds_record(&self) -> bool {
        #[cfg(feature = "database")]
        return self.bind_record.is_some();
        #[cfg(not(feature = "database"))]
        false
    }

    // The page's own decision receives the record, so a missing record is a 404 first.
    pub(crate) async fn bind(&self, context: Context) -> laravel::Result<(Context, Access)> {
        let access = self.resource_authorization_response(&context).await?;
        if !access.allowed() {
            return Ok((context, access));
        }
        #[cfg(feature = "database")]
        let context = match self.bind_record {
            Some(bind) => match bind(context).await? {
                (bound, access) if access.allowed() => bound,
                denied => return Ok(denied),
            },
            None => context,
        };
        let access = self.own_authorization_response(&context).await?;
        Ok((context, access))
    }

    /// Overrides the resource or panel agent for this page.
    #[cfg(feature = "agents")]
    #[must_use]
    pub fn agent(mut self, agent: Agent<impl laravel::ai::Agent<Output = String> + Clone>) -> Self {
        self.agent = Registration::Page(agent.register());
        self
    }

    /// Disables new conversations, context sharing and access to conversations that used this page.
    #[cfg(feature = "agents")]
    #[must_use]
    pub fn without_agent(mut self) -> Self {
        self.agent = Registration::Disabled;
        self
    }

    /// Restores the resource or panel default.
    #[cfg(feature = "agents")]
    #[must_use]
    pub fn inherit_agent(mut self) -> Self {
        self.agent = Registration::Inherit;
        self
    }

    /// Offers these sources for explicit selection in private conversations.
    #[cfg(feature = "agents")]
    #[must_use]
    pub fn agent_context(mut self, context: AgentContext) -> Self {
        self.agent_context = Some(Arc::new(context));
        self
    }

    /// Removes this page's context choices.
    #[cfg(feature = "agents")]
    #[must_use]
    pub fn without_agent_context(mut self) -> Self {
        self.agent_context = None;
        self
    }

    /// Sets the page's title, which is also its heading and navigation label unless they're set.
    #[must_use]
    pub fn title(mut self, title: impl Into<String>) -> Self {
        self.title = filled(title.into()).map(PageTitle::Fixed);
        self
    }

    pub(crate) fn translated_title(mut self, key: &'static str) -> Self {
        self.title = Some(PageTitle::Translated(key, Vec::new()));
        self
    }

    /// Sets the heading shown at the top of the page instead of its title.
    #[must_use]
    pub fn heading<Kind>(mut self, heading: impl Into<PageHeading<Kind>>) -> Self {
        let PageHeading(text, schema, _) = heading.into();
        self.heading = text;
        self.heading_schema = schema;
        self
    }

    /// Sets the text or schema shown under the page's heading.
    #[must_use]
    pub fn subheading<Kind>(mut self, subheading: impl Into<PageHeading<Kind>>) -> Self {
        let PageHeading(text, schema, _) = subheading.into();
        self.subheading = text;
        self.subheading_schema = schema;
        self
    }

    /// Sets the current page's label in the default breadcrumb trail.
    #[must_use]
    pub fn breadcrumb(mut self, label: impl Into<String>) -> Self {
        self.breadcrumb = filled(label.into());
        self
    }

    /// Replaces the entire trail with a fixed list or a per-request callback.
    #[must_use]
    pub fn breadcrumbs(mut self, items: impl Into<Prop<Vec<Breadcrumb>>>) -> Self {
        self.breadcrumbs = Some(items.into());
        self
    }

    /// Hides the breadcrumb trail, including automatic resource breadcrumbs.
    #[must_use]
    pub fn without_breadcrumbs(self) -> Self {
        self.breadcrumbs([])
    }

    /// Turns the panel's error notifications on or off for this page.
    #[must_use]
    pub fn error_notifications(mut self, condition: bool) -> Self {
        self.error_notifications.enabled = Some(Prop::fixed(condition));
        self
    }

    /// Sets the notification this page shows when a request fails with a status code that has
    /// none of its own. An empty body shows only the title.
    #[must_use]
    pub fn register_error_notification(
        mut self,
        title: impl Into<String>,
        body: impl Into<String>,
    ) -> Self {
        self.error_notifications.register(
            None,
            Prop::fixed(title.into()),
            Prop::fixed(body.into()),
        );
        self
    }

    /// Sets the notification this page shows when a request fails with this HTTP status code.
    #[must_use]
    pub fn register_error_notification_for(
        mut self,
        status_code: u16,
        title: impl Into<String>,
        body: impl Into<String>,
    ) -> Self {
        self.error_notifications.register(
            Some(status_code),
            Prop::fixed(title.into()),
            Prop::fixed(body.into()),
        );
        self
    }

    /// Shows nothing on this page when a request fails with this HTTP status code.
    #[must_use]
    pub fn hidden_error_notification(mut self, status_code: u16) -> Self {
        self.error_notifications.hide(status_code);
        self
    }

    /// Leaves a request on this page that fails with this HTTP status code to the browser's own
    /// error handling.
    #[must_use]
    pub fn disabled_error_notification(mut self, status_code: u16) -> Self {
        self.error_notifications.disable(status_code);
        self
    }

    /// Replaces the breadcrumbs, visible heading, subheading and header actions with a schema.
    #[must_use]
    pub fn header(mut self, schema: impl Into<Schema>) -> Self {
        self.header = Some(Box::new(schema.into()));
        self
    }

    /// Sets the schema beside the page heading.
    #[must_use]
    pub fn header_actions(mut self, actions: impl Into<Schema>) -> Self {
        self.header_actions = Some(Box::new(actions.into()));
        self
    }

    /// Sets the schema below the page content.
    #[must_use]
    pub fn footer(mut self, schema: impl Into<Schema>) -> Self {
        self.footer = Some(Box::new(schema.into()));
        self
    }

    /// Sets the page's label in the panel's navigation instead of its title.
    #[must_use]
    pub fn navigation_label(mut self, label: impl Into<String>) -> Self {
        self.navigation_label = filled(label.into());
        self
    }

    /// Sets the icon beside the page in the panel's navigation, such as [`Heroicon`] or an icon
    /// name.
    ///
    /// [`Heroicon`]: crate::Heroicon
    #[must_use]
    pub fn navigation_icon(mut self, icon: impl Into<String>) -> Self {
        self.navigation_icon = filled(icon.into());
        self
    }

    /// Sets the icon beside the page in the panel's navigation while it's open, instead of its
    /// [`Page::navigation_icon`].
    #[must_use]
    pub fn active_navigation_icon(mut self, icon: impl Into<String>) -> Self {
        self.active_navigation_icon = filled(icon.into());
        self
    }

    /// Sets the page's position in the panel's navigation, lowest first. Pages without one sort
    /// as `-1`, and pages that sort the same keep their order in [`Panel::pages`].
    ///
    /// [`Panel::pages`]: crate::Panel::pages
    #[must_use]
    pub fn navigation_sort(mut self, sort: i32) -> Self {
        self.navigation_sort = Some(sort);
        self
    }

    /// Restores the resource's navigation position, or the default for a standalone page.
    #[must_use]
    pub fn without_navigation_sort(mut self) -> Self {
        self.navigation_sort = None;
        self
    }

    /// Puts the page in a group with this label in the panel's navigation. Pages without a group
    /// come first, then each group in the order of its first page.
    #[must_use]
    pub fn navigation_group(mut self, group: impl Into<String>) -> Self {
        self.navigation_group = filled(group.into());
        self
    }

    /// Nests the page under the given key, label or page slug in the same group.
    #[must_use]
    pub fn navigation_parent_item(mut self, parent: impl Into<Prop<String>>) -> Self {
        self.navigation_parent_item = setting(parent);
        self
    }

    /// Restores the page as a top-level item.
    #[must_use]
    pub fn without_navigation_parent_item(mut self) -> Self {
        self.navigation_parent_item = "".into();
        self
    }

    /// Shows text beside the page's link. Blank text hides the badge.
    #[must_use]
    pub fn navigation_badge(mut self, badge: impl Into<Prop<String>>) -> Self {
        self.navigation_badge.text = Some(setting(badge));
        self
    }

    /// Removes the page's badge.
    #[must_use]
    pub fn without_navigation_badge(mut self) -> Self {
        self.navigation_badge.text = None;
        self
    }

    /// Sets the color of the page's badge.
    #[must_use]
    pub fn navigation_badge_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.navigation_badge.color = Some(color.into_setting());
        self
    }

    /// Restores the default badge color.
    #[must_use]
    pub fn without_navigation_badge_color(mut self) -> Self {
        self.navigation_badge.color = None;
        self
    }

    /// Sets the tooltip on the page's badge.
    #[must_use]
    pub fn navigation_badge_tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.navigation_badge.tooltip = Some(tooltip.into_setting());
        self
    }

    /// Removes the page's badge tooltip.
    #[must_use]
    pub fn without_navigation_badge_tooltip(mut self) -> Self {
        self.navigation_badge.tooltip = None;
        self
    }

    /// Whether the page appears in the panel's navigation. Only simple pages are left out by
    /// default. A page left out is still served at its URL.
    #[must_use]
    pub fn register_navigation(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.registers_navigation = setting(condition);
        self
    }

    /// Sets where the page shows its sub-navigation, instead of its resource's or the panel's
    /// [`sub_navigation_position`](crate::Panel::sub_navigation_position).
    #[cfg(feature = "database")]
    #[must_use]
    pub fn sub_navigation_position(mut self, position: SubNavigationPosition) -> Self {
        self.sub_navigation_position = Some(position);
        self
    }

    /// Whether the page's forms ask before navigation discards their unsaved edits. Resource
    /// create and edit pages follow
    /// [`Panel::unsaved_changes_alerts`](crate::Panel::unsaved_changes_alerts) by default, and
    /// other pages don't ask.
    #[must_use]
    pub fn unsaved_data_changes_alert(mut self, condition: bool) -> Self {
        self.unsaved_data_changes_alert = Some(condition);
        self
    }

    /// Sets the components that make up the page's content. Components of different types go in a
    /// tuple.
    #[must_use]
    pub fn content(mut self, content: impl Into<Schema>) -> Self {
        self.schema = content.into();
        #[cfg(feature = "database")]
        {
            self.has_content = true;
        }
        self
    }

    /// Sets the fields that filter the page's data. Components read the applied values with
    /// [`Context::page_filters`], and refresh when they change. Components of different types go
    /// in a tuple.
    #[must_use]
    pub fn filters_form(mut self, schema: impl Into<Schema>) -> Self {
        Arc::make_mut(&mut self.filters).form = schema.into();
        self
    }

    /// Waits for the user to apply filter edits, or applies each edit as they make it when
    /// false, the default.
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
        Arc::make_mut(&mut self.filters).deferred = Some(condition);
        self
    }

    /// Whether the session remembers the filters each user applied, for this panel, tenant and
    /// page. Defaults to true.
    #[must_use]
    pub fn persist_filters_in_session(mut self, condition: impl Into<Prop<bool>>) -> Self {
        Arc::make_mut(&mut self.filters).persists_in_session = Some(condition.into());
        self
    }

    /// Opens the filters from a header button in a dropdown or a modal, instead of showing them
    /// above the content.
    ///
    /// # Panics
    /// Panics for a layout other than [`FiltersLayout::AboveContent`],
    /// [`FiltersLayout::Dropdown`] and [`FiltersLayout::Modal`].
    #[must_use]
    pub fn filters_layout(mut self, layout: FiltersLayout) -> Self {
        assert!(
            matches!(
                layout,
                FiltersLayout::AboveContent | FiltersLayout::Dropdown | FiltersLayout::Modal
            ),
            "page filters display above the content, in a dropdown or in a modal"
        );
        Arc::make_mut(&mut self.filters).layout = Some(layout);
        self
    }

    /// Sets the filters form's column count from `Lg` up, or a count at each specified
    /// breakpoint. Above the content, defaults to 2 from `Md`, 3 from `Xl` and 4 from `TwoXl`.
    /// Dropdowns and modals default to one column.
    ///
    /// # Panics
    /// Panics for an array with no breakpoints or a zero count.
    #[must_use]
    pub fn filters_form_columns(mut self, columns: impl Into<Responsive<usize>>) -> Self {
        Arc::make_mut(&mut self.filters).columns = Some(columns.into().checked());
        self
    }

    /// Restores the default filters form columns for its layout.
    #[must_use]
    pub fn without_filters_form_columns(mut self) -> Self {
        Arc::make_mut(&mut self.filters).columns = None;
        self
    }

    /// Customizes the button that opens the filters in a dropdown or a modal, including the
    /// modal's presentation.
    #[must_use]
    pub fn filters_trigger_action(
        mut self,
        customize: impl Fn(Action) -> Action + Send + Sync + 'static,
    ) -> Self {
        Arc::make_mut(&mut self.filters).trigger_action = Some(Arc::new(customize));
        self
    }

    /// Restores the default filters button and modal presentation.
    #[must_use]
    pub fn without_filters_trigger_action(mut self) -> Self {
        Arc::make_mut(&mut self.filters).trigger_action = None;
        self
    }

    pub(crate) fn prepare(mut self) -> Arc<Self> {
        #[cfg(feature = "database")]
        assert!(
            self.route_kind.is_none() || self.resource.is_some(),
            "register resource pages on their resource"
        );
        // Append the keyed areas so the original content keeps its positions and keys.
        let mut append = |key, schema: Option<Box<Schema>>| {
            if let Some(schema) = schema.filter(|schema| !schema.components.is_empty()) {
                Arc::make_mut(&mut self.schema.components).push(Flex::new(*schema).key(key).into());
                self.area_keys.push(key);
            }
        };
        if !self.is_simple {
            if self
                .header
                .as_ref()
                .is_some_and(|schema| !schema.components.is_empty())
            {
                append("header", self.header.take());
            } else {
                append("heading", self.heading_schema.take());
                append("subheading", self.subheading_schema.take());
                append("headerActions", self.header_actions.take());
            }
        }
        append("footer", self.footer.take());
        Arc::new(self)
    }

    #[cfg(feature = "database")]
    pub(crate) fn on_resource(
        mut self,
        mut resource: ResourcePage,
        defaults: &Self,
        title: PageTitle,
    ) -> Self {
        format!(
            "{}/{}",
            resource.route_path,
            self.slug.trim_start_matches('/')
        )
        .trim_end_matches('/')
        .clone_into(&mut self.slug);
        let nested = !resource.ancestors.is_empty();
        resource.titles_parent = nested && self.title.is_none();
        self.title.get_or_insert(title);
        // Other pages appear in their record's sub-navigation with their own settings.
        if resource.name == "index" {
            if nested || defaults.registers_navigation.value() == Some(&false) {
                self.registers_navigation = false.into();
            }
            self.navigation_label
                .get_or_insert_with(|| defaults.navigation_label_text());
            if self.navigation_icon.is_none() {
                self.navigation_icon.clone_from(&defaults.navigation_icon);
                self.active_navigation_icon = self
                    .active_navigation_icon
                    .or_else(|| defaults.active_navigation_icon.clone());
            }
            self.navigation_group = self
                .navigation_group
                .or_else(|| defaults.navigation_group.clone());
            self.navigation_sort = self.navigation_sort.or(defaults.navigation_sort);
        } else if self.navigation_icon.is_none() {
            self.navigation_icon = match &self.route_kind {
                Some(Kind::Edit(_)) => {
                    Some("panels::resources.pages.edit-record.navigation-item".to_owned())
                }
                Some(Kind::View(_)) => {
                    Some("panels::resources.pages.view-record.navigation-item".to_owned())
                }
                _ => self.managers.related.as_ref().map(|related| {
                    related.icon.clone().unwrap_or_else(|| {
                        "panels::resources.pages.manage-related-records.navigation-item".to_owned()
                    })
                }),
            };
        }
        self.error_notifications
            .inherit(&defaults.error_notifications);
        #[cfg(feature = "agents")]
        if matches!(self.agent, Registration::Inherit) {
            self.agent.clone_from(&defaults.agent);
        }
        self.resource = Some(resource);
        self
    }

    pub(crate) fn slug(&self) -> &str {
        &self.slug
    }

    fn page_title(&self) -> PageTitle {
        self.title.clone().unwrap_or_else(|| {
            if self.slug == "dashboard" {
                PageTitle::Translated("filament-panels::pages/dashboard.title", Vec::new())
            } else {
                PageTitle::Fixed(headline(&self.slug))
            }
        })
    }

    pub(crate) fn title_text(&self) -> String {
        match self.page_title() {
            PageTitle::Fixed(title) => title,
            PageTitle::Translated(key, replacements) => {
                crate::localization::replace(key, &replacements)
            }
            #[cfg(feature = "database")]
            PageTitle::Edit { fallback, .. } => crate::localization::replace(
                "filament-panels::resources/pages/edit-record.title",
                &[("label", fallback)],
            ),
        }
    }

    pub(crate) fn title_prop(&self) -> Prop<String> {
        match self.page_title() {
            PageTitle::Fixed(title) => Prop::fixed(title),
            PageTitle::Translated(key, replacements) => Prop::translated_with(key, replacements),
            #[cfg(feature = "database")]
            PageTitle::Edit { title, .. } => title,
        }
    }

    pub(crate) fn navigation_label_text(&self) -> String {
        if let Some(label) = &self.navigation_label {
            return label.clone();
        }
        #[cfg(feature = "database")]
        match &self.route_kind {
            Some(Kind::Edit(_)) => {
                return crate::localization::get(
                    "filament-panels::resources/pages/edit-record.navigation_label",
                );
            }
            Some(Kind::View(_)) => {
                return crate::localization::get(
                    "filament-panels::resources/pages/view-record.navigation_label",
                );
            }
            _ if let Some(related) = &self.managers.related => return related.label.clone(),
            _ => {}
        }
        self.title_text()
    }

    pub(crate) fn navigation_icon_name(&self, active: bool) -> Option<&str> {
        active
            .then_some(self.active_navigation_icon.as_deref())
            .flatten()
            .or(self.navigation_icon.as_deref())
    }

    pub(crate) fn navigation_sort_value(&self) -> i32 {
        self.navigation_sort.unwrap_or(-1)
    }

    pub(crate) fn navigation_group_label(&self) -> Option<&str> {
        self.navigation_group.as_deref()
    }

    pub(crate) async fn tree(&self, context: &Context) -> laravel::Result<Tree> {
        Ok(self.tree_with_layout(context).await?.0)
    }

    async fn tree_with_layout(&self, context: &Context) -> laravel::Result<(Tree, &Layout)> {
        #[cfg(feature = "database")]
        let resolved = self
            .with_relation_managers(context, &self.schema, self.area_keys.len())
            .await?;
        #[cfg(feature = "database")]
        let schema = resolved.as_ref().unwrap_or(&self.schema);
        #[cfg(not(feature = "database"))]
        let schema = &self.schema;
        let tree = tree::root(schema, context).await?;
        let layout = &self.schema.layout;
        #[cfg(feature = "database")]
        let (tree, layout) = if let Some(Kind::View(view)) = &self.route_kind
            && let Some(form) = &view.dynamic_form
        {
            if tree.entries.iter().any(|entry| entry.form().is_some()) {
                return Err(laravel::Error::msg("a view schema cannot contain a form"));
            }
            if tree.fields().next().is_some() {
                let mut wrapper = form.clone();
                let areas = self.schema.components.len() - self.area_keys.len();
                Arc::make_mut(&mut wrapper.components)
                    .extend_from_slice(&self.schema.components[areas..]);
                let wrapper = self
                    .with_relation_managers(context, &wrapper, self.area_keys.len())
                    .await?
                    .unwrap_or(wrapper);
                (tree::root(&wrapper, context).await?, &form.layout)
            } else {
                (tree, layout)
            }
        } else {
            (tree, layout)
        };
        tree.validate_form_targets(Some(context), None)?;
        Ok((tree, layout))
    }

    async fn resolve_breadcrumbs(
        &self,
        context: &Context,
        title: &str,
        record_title: Option<String>,
    ) -> laravel::Result<Vec<Breadcrumb>> {
        if self.is_simple || self.area_keys.contains(&"header") {
            return Ok(Vec::new());
        }
        if let Some(items) = &self.breadcrumbs {
            return items.resolve(context).await;
        }
        let resource = self.resource.as_ref();
        #[cfg(feature = "database")]
        if self.manages_records
            && let Some(resource) = resource
            && !resource.ancestors.is_empty()
        {
            // A nested resource that manages its records on this one page still leads back
            // through its parents.
            let mut breadcrumbs =
                crate::resources::parent_breadcrumbs(context, &resource.ancestors).await?;
            breadcrumbs.push(Breadcrumb::new(
                self.breadcrumb
                    .clone()
                    .unwrap_or_else(|| resource.breadcrumb.clone()),
            ));
            return Ok(breadcrumbs);
        }
        // The resource manages its records on this one page.
        #[cfg(feature = "database")]
        let resource = resource.filter(|_| !self.manages_records);
        let Some(resource) = resource else {
            return Ok(self
                .breadcrumb
                .iter()
                .cloned()
                .map(Breadcrumb::new)
                .collect());
        };
        #[cfg(feature = "database")]
        let mut breadcrumbs =
            crate::resources::parent_breadcrumbs(context, &resource.ancestors).await?;
        #[cfg(not(feature = "database"))]
        let mut breadcrumbs = Vec::new();
        let mut parent = Breadcrumb::new(resource.breadcrumb.clone());
        #[cfg(feature = "database")]
        let nested = !resource.ancestors.is_empty();
        #[cfg(not(feature = "database"))]
        let nested = false;
        if nested {
            // A nested resource links to the list the user can open, which may be a parent page.
            let url = resource.index_url.resolve(context).await?;
            if !url.is_empty() {
                parent = parent.url(url);
            }
        } else if let Some(index) = context.panel.resource_page(&resource.slug, "index")
            && index.can_access(context).await?
        {
            parent = parent.url(resource.index_url.resolve(context).await?);
        }
        let label = self.breadcrumb.clone().unwrap_or_else(|| {
            #[cfg(feature = "database")]
            match &self.route_kind {
                Some(Kind::List(_)) => {
                    return crate::localization::get(
                        "filament-panels::resources/pages/list-records.breadcrumb",
                    );
                }
                Some(Kind::Create) => {
                    return crate::localization::get(
                        "filament-panels::resources/pages/create-record.breadcrumb",
                    );
                }
                Some(Kind::Edit(_)) => {
                    return crate::localization::get(
                        "filament-panels::resources/pages/edit-record.breadcrumb",
                    );
                }
                Some(Kind::View(_)) => {
                    return crate::localization::get(
                        "filament-panels::resources/pages/view-record.breadcrumb",
                    );
                }
                _ => {}
            }
            title.to_owned()
        });
        breadcrumbs.push(parent);
        breadcrumbs.extend(record_title.map(Breadcrumb::new));
        breadcrumbs.push(Breadcrumb::new(label));
        Ok(breadcrumbs)
    }

    /// Lets [`Context::page_filters`] read this page's filters during the request.
    pub(crate) fn share_filters(&self, context: &Context) {
        if !self.filters.form.components.is_empty() {
            let _ = context
                .memo()
                .page_state
                .page
                .set((Arc::clone(&self.filters), self.slug.clone()));
        }
    }

    async fn filters_props(&self, context: &Context) -> laravel::Result<Option<Value>> {
        self.share_filters(context);
        let page_state = &context.memo().page_state;
        let filters = if self.is_simple {
            None
        } else {
            match self.filters.props(context, &self.slug).await? {
                Some((props, values)) => {
                    *tree::lock(&page_state.applied_filters) = Some(values);
                    Some(props)
                }
                None => None,
            }
        };
        page_state.take_unclaimed();
        Ok(filters)
    }

    pub(crate) async fn props(&self, url: String, context: &Context) -> laravel::Result<PageProps> {
        let filters = self.filters_props(context).await?;
        let page_state = &context.memo().page_state;
        let (tree, layout) = self.tree_with_layout(context).await?;
        #[cfg(feature = "database")]
        let record_title = match &self.route_kind {
            Some(Kind::View(view)) => view.title.as_ref(),
            Some(Kind::Record(title)) => title.as_ref(),
            _ => None,
        };
        #[cfg(feature = "database")]
        let record_title = match record_title {
            Some(prop) => Some(prop.resolve(context).await?),
            None => None,
        };
        #[cfg(not(feature = "database"))]
        let record_title: Option<String> = None;
        let title = match (&self.title, &record_title) {
            (Some(PageTitle::Translated(key, replacements)), Some(record)) => {
                let mut replacements = replacements.clone();
                replacements.retain(|(name, _)| *name != "label");
                replacements.push(("label", record.clone()));
                crate::localization::replace(key, &replacements)
            }
            _ => self.title_prop().resolve(context).await?,
        };
        let breadcrumbs = self
            .resolve_breadcrumbs(context, &title, record_title)
            .await?;
        let heading = self.heading.clone().unwrap_or_else(|| title.clone());
        // The browser title names the parent, so tabs under different parents stay distinguishable.
        #[cfg(feature = "database")]
        let title = match &self.resource {
            Some(resource) if resource.titles_parent => {
                match crate::resources::parent_title(context, &resource.ancestors).await? {
                    Some(parent) => format!("{title} - {parent}"),
                    None => title,
                }
            }
            _ => title,
        };
        let mut schema = tree
            .render_all(&tree.roots, context, context.state())
            .await?;
        if !page_state.take_unclaimed().is_empty() {
            return Err(laravel::Error::msg(
                "a component that reads page state, such as page filters, needs a key() and must be read-only, so it can refresh when the state changes",
            ));
        }
        let mut areas = BTreeMap::new();
        let mut layouts = BTreeMap::new();
        for &key in self.area_keys.iter().rev() {
            let node = schema.pop().expect("appended page area");
            let prop = match key {
                "heading" => "headingSchema",
                "subheading" => "subheadingSchema",
                _ => key,
            };
            areas.insert(prop, node.schema);
            if !node.schema_layout.is_default() {
                layouts.insert(format!("{key}Layout"), node.schema_layout);
            }
        }
        let unsaved_data_changes_alert = match self.unsaved_data_changes_alert {
            Some(condition) => condition,
            #[cfg(feature = "database")]
            None if matches!(self.route_kind, Some(Kind::Create | Kind::Edit(_))) => {
                context
                    .panel
                    .unsaved_changes_alerts
                    .resolve(context)
                    .await?
            }
            None => false,
        };
        #[cfg(feature = "database")]
        let (sub_navigation, sub_navigation_position) = self.sub_navigation(context).await?;
        Ok(PageProps {
            simple: self.is_simple,
            unsaved_data_changes_alert,
            heading,
            title,
            subheading: self.subheading.clone(),
            methods_url: url,
            filters,
            schema,
            breadcrumbs,
            areas,
            layouts,
            schema_layout: layout.resolve(context).await?,
            #[cfg(feature = "database")]
            sub_navigation,
            #[cfg(feature = "database")]
            sub_navigation_position,
            error_notifications: None,
        })
    }

    /// The record's sub-navigation and its position other than the start, when it has at least
    /// two links.
    #[cfg(feature = "database")]
    async fn sub_navigation(
        &self,
        context: &Context,
    ) -> laravel::Result<(Vec<GroupProps>, Option<SubNavigationPosition>)> {
        if self.is_simple {
            return Ok((Vec::new(), None));
        }
        let navigation = record_sub_navigation(self, context).await?;
        if navigation.is_empty() {
            return Ok((navigation, None));
        }
        let position = match self.sub_navigation_position.or_else(|| {
            self.resource
                .as_ref()
                .and_then(|resource| resource.sub_navigation_position)
        }) {
            Some(position) => position,
            None => {
                context
                    .panel
                    .sub_navigation_position
                    .resolve(context)
                    .await?
            }
        };
        Ok((
            navigation,
            (position != SubNavigationPosition::Start).then_some(position),
        ))
    }

    /// What's wrong with the setup of the page's components, each after the page's location,
    /// such as `, form "settings", field "owner": ...`, or `: ...` for the page's keys: a
    /// component with methods without a key, and two components with the same absolute key,
    /// which a request or a partial render couldn't tell apart. Components that only a
    /// `schema()` callback returns aren't checked.
    pub(crate) async fn problems(&self, filesystems: &Filesystems) -> laravel::Result<Vec<String>> {
        let protects_editors = self
            .resource
            .as_ref()
            .is_some_and(|page| page.protects_editors);
        let tree = tree::resolve(&self.schema, &[], &[], Mode::Static(protects_editors)).await?;
        for &index in tree.roots.iter().rev().take(self.area_keys.len()) {
            if tree.entries[index].has_lazy_loading_configuration() {
                return Err(laravel::Error::msg(
                    "lazy loading requires a keyed component inside the page area",
                ));
            }
        }
        tree.validate_form_targets(None, None)?;
        Self::tree_problems(&tree, Some(filesystems)).await
    }

    pub(crate) async fn tree_problems(
        tree: &Tree,
        filesystems: Option<&Filesystems>,
    ) -> laravel::Result<Vec<String>> {
        let mut problems = Vec::new();

        for entry in &tree.entries {
            if let Some(form) = entry.form() {
                let key = entry.key.as_deref().unwrap_or_default();

                // Its methods, which send the user's changes and submit it, need a key.
                if key.is_empty() {
                    problems.push(": a form needs a key".to_owned());
                }

                for problem in form.problems(key, tree.protects_editors).await? {
                    problems.push(format!(", form \"{key}\", {problem}"));
                }
            }
        }

        for entry in &tree.entries {
            if let Some(upload) = entry.upload_policy() {
                let Some(filesystems) = filesystems else {
                    // Attachment policies can resolve saved images without an upload route.
                    if !upload.attachments {
                        problems.push(": uploads are only supported in the page schema".to_owned());
                    }
                    continue;
                };
                if entry.key.is_none() {
                    problems.push(format!(
                        ": a \"{}\" component with an upload needs key()",
                        entry.kind()
                    ));
                }
                for problem in upload.problems(filesystems) {
                    problems.push(format!(
                        ", component \"{}\", upload \"{}\": {problem}",
                        entry.key.as_deref().unwrap_or_default(),
                        upload.name
                    ));
                }
            }
            if let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
            {
                if node.has_realtime_configuration()
                    && (filesystems.is_none()
                        || !entry
                            .key
                            .as_deref()
                            .and_then(|key| tree.index_of(key))
                            .is_some_and(|index| tree.realtime_target(index)))
                {
                    problems.push(
                        ": real-time updates require a keyed, read-only page component".to_owned(),
                    );
                }
                if node.polling_interval.is_some()
                    && !entry
                        .key
                        .as_deref()
                        .and_then(|key| tree.index_of(key))
                        .is_some_and(|index| tree.polling_target(index))
                {
                    problems.push(
                        ": polling requires a keyed, read-only component in an ordinary page or form"
                            .to_owned(),
                    );
                }
                for problem in node.validate().err().unwrap_or_default() {
                    problems.push(match &entry.key {
                        Some(key) => format!(", component \"{key}\": {problem}"),
                        None => format!(": a \"{}\" component: {problem}", node.kind),
                    });
                }
            }
            if entry.key.is_none() && !entry.methods().is_empty() {
                problems.push(format!(
                    ": a \"{}\" component has methods, so it needs key(), which addresses them",
                    entry.kind()
                ));
            }
        }

        for key in tree.duplicate_keys() {
            problems.push(format!(
                ": more than one component has the key \"{key}\", so give one of them another key()"
            ));
        }

        Ok(problems)
    }

    // Laravel applies one multipart limit before reading the component key. Reserve its
    // default 16 MiB for callback schemas whose policies aren't known at registration.
    pub(crate) fn upload_limit(&self) -> usize {
        fn maximum(components: &[Component]) -> usize {
            components
                .iter()
                .map(|component| {
                    let nested = match &*component.0 {
                        Inner::Form(form) => return maximum(&form.schema.components),
                        Inner::Node(node) => Some(&node.schema),
                        Inner::Field(field) => field.item_schema(),
                    };
                    let children = nested.map_or(0, |schema| {
                        schema
                            .value()
                            .map_or(16 * 1024 * 1024, |schema| maximum(&schema.components))
                    });
                    let slots = match &*component.0 {
                        Inner::Node(node) => maximum(&node.slots),
                        _ => 0,
                    };
                    component
                        .upload_policy()
                        .map_or(0, |upload| {
                            usize::try_from(upload.max_bytes()).unwrap_or(usize::MAX)
                        })
                        .max(children)
                        .max(slots)
                })
                .max()
                .unwrap_or_default()
        }
        maximum(&self.schema.components)
    }

    /// A direct submission addresses a single form by its absolute key.
    pub(crate) async fn submit_once(
        &self,
        context: &Context,
        key: &str,
        input: &Map<String, Value>,
    ) -> laravel::Result<()> {
        let tree = self.tree(context).await?;
        let index = tree.index_of(key).or_abort(404)?;
        let form = tree.entries[index]
            .form()
            .filter(|form| form.submits_directly)
            .or_abort(404)?;
        if !tree.usable(index, context, context.state(), true).await? {
            return Err(laravel::abort(404));
        }
        if self.is_login && !form.throttles_submission {
            crate::panel::auth::throttle_custom_login(context.request(), input).await?;
        }
        form.submit_once(context, key, input).await.map(drop)
    }

    // An explicit form takes precedence over overlapping dotted keys. Otherwise prefer
    // an exact page component, then the longest matching form prefix.
    pub(crate) fn target(tree: &Tree, component: &str, form: Option<&str>) -> Option<usize> {
        let matches = |key: &str| {
            component
                .strip_prefix(key)
                .is_some_and(|rest| rest.is_empty() || rest.starts_with('.'))
        };
        let index = if let Some(key) = form.filter(|key| !key.is_empty()) {
            tree.index_of(key)
                .filter(|index| matches(key) && tree.entries[*index].form().is_some())
        } else {
            tree.index_of(component).or_else(|| {
                tree.entries
                    .iter()
                    .enumerate()
                    .filter(|(_, entry)| entry.form().is_some())
                    .filter_map(|(index, entry)| Some((index, entry.key.as_deref()?)))
                    .filter(|(_, key)| matches(key))
                    .max_by_key(|(_, key)| key.len())
                    .map(|(index, _)| index)
            })
        }?;
        Some(index)
    }

    pub(crate) async fn upload_context(
        &self,
        context: Context,
        component: &str,
        form: Option<&str>,
        input: &Map<String, Value>,
        writes: bool,
    ) -> laravel::Result<Context> {
        let tree = self.tree(&context).await?;
        let index = Self::target(&tree, component, form).ok_or_else(|| laravel::abort(404))?;
        let entry = &tree.entries[index];
        if let Some(form) = entry.form() {
            if form.submits_directly {
                return Err(laravel::abort(404));
            }
            let (hidden, disabled) = tree
                .hidden_disabled(index, &context, context.state())
                .await?;
            if hidden {
                return Err(laravel::abort(404));
            }
            let key = entry.key.as_deref().expect("form key");
            let (bound, state, tree) = form
                .resolve_request(&context.disabled_around(disabled), key, input)
                .await?;
            return tree.upload_context(component, &bound, &state, writes).await;
        }
        tree.upload_context(component, &context, context.state(), writes)
            .await
    }

    /// Runs a component's method, with protected browser state inside a form.
    pub(crate) async fn call(
        &self,
        context: &Context,
        mut request: MethodRequest,
        dispatch: Dispatch<'_>,
    ) -> laravel::Result<Option<Value>> {
        let from_notification = request.method == NOTIFICATION_ACTION;
        if from_notification {
            if request.form.as_deref().is_some_and(|form| !form.is_empty()) {
                return Ok(None);
            }
            // The button only names the action, so it runs as its own button would, without input.
            request = MethodRequest::action_without_input(request.component);
        }
        self.share_filters(context);
        if request.component == "filament:pageFilters" {
            return self.apply_filters(context, &request, dispatch).await;
        }

        let mut scoped = context.clone();
        scoped.record_action = request.take_record_action()?;
        let context = &scoped;
        let tree = self.tree(context).await?;
        let mut feedback = None;
        if from_notification {
            let Some((key, values)) =
                Self::notification_action(&tree, context, &request.component).await?
            else {
                return Ok(None);
            };
            request.component = key;
            feedback = values;
        }
        let with_feedback = |mut response: Value| {
            if let Some(feedback) = &feedback {
                response["feedback"] = feedback.clone();
            }
            response
        };
        if matches!(
            request.method.as_str(),
            "filament:authorizeRealtime" | "filament:refreshSubject"
        ) {
            let Some(index) = tree.index_of(&request.component) else {
                return Ok(None);
            };
            if request.form.is_some()
                || !tree.usable(index, context, context.state(), false).await?
            {
                return Ok(None);
            }
            let Some(updates) = tree.subscription(index, &tree.at(context, index)).await? else {
                return Ok(None);
            };
            let arguments = request.arguments.unwrap_or_default();
            if arguments.get("scope").and_then(Value::as_str) != Some(&updates.scope) {
                return Ok(None);
            }

            let result = if request.method == "filament:refreshSubject" {
                serde_json::to_value(
                    tree.render_node(index, context, context.state(), Some(updates), true, None)
                        .await?,
                )?
            } else {
                updates.authorize(arguments.get("socketId"))?
            };
            return Ok(Some(json!({ "result": result })));
        }

        if matches!(dispatch, Dispatch::Embedded) {
            if matches!(
                request.method.as_str(),
                "action" | "prepareSurface" | "readSurface" | "surface" | "applySurface"
            ) {
                return Err(laravel::abort(403));
            }
            return Self::dispatch(&tree, context, request, dispatch).await;
        }
        let error = match Self::dispatch(&tree, context, request, dispatch).await {
            Ok(response) => return Ok(response.map(with_feedback)),
            Err(error) => error,
        };

        // Discard draft deltas and stop retries at the surface that ran the operation.
        let mut response = json!({"result":null});
        let depth = if let Some(saved) = context.saved.get() {
            if error.status().is_client_error() {
                tracing::warn!(form = saved.key, status = %error.status(), "The saved form could not reload.");
            }
            response["savedWithoutReload"] = Value::Bool(true);
            saved.depth
        } else if let Some((depth, stop)) = context.terminal_action.get() {
            if let Some(stop) = stop {
                stop.write_to(&mut response);
            } else {
                ActionStop::Unknown(crate::localization::get(
                    "filament-actions::action.errors.unknown",
                ))
                .write_to(&mut response);
            }
            *depth
        } else {
            return Err(error);
        };
        laravel::report(error);
        for _ in 0..depth {
            response = json!({ "result": response });
        }
        Ok(Some(response))
    }

    async fn apply_filters(
        &self,
        context: &Context,
        request: &MethodRequest,
        dispatch: Dispatch<'_>,
    ) -> laravel::Result<Option<Value>> {
        if !matches!(dispatch, Dispatch::Page) || self.is_simple {
            return Err(laravel::abort(404));
        }
        let result = self
            .filters
            .apply(
                context,
                &self.slug,
                &request.method,
                request.arguments.as_ref(),
            )
            .await?;
        Ok(Some(json!({ "result": result })))
    }

    /// The absolute key of the action a notification button names, and the feedback it reports,
    /// or `None` when the page refuses to run it. The action checks access as its own button
    /// would.
    async fn notification_action(
        tree: &Tree,
        context: &Context,
        name: &str,
    ) -> laravel::Result<Option<(String, Option<Value>)>> {
        let Some((index, node)) = tree.find_action(name) else {
            return Ok(None);
        };
        if tree
            .ancestors(index)
            .iter()
            .any(|ancestor| tree.entries[*ancestor].form().is_some())
            || node.surfaces.has_modal()
            || !node.methods.contains_key("action")
            || !tree.usable(index, context, context.state(), false).await?
        {
            return Ok(None);
        }

        let props = tree.render(index, context, context.state()).await?.props;
        let feedback: Map<String, Value> = NOTIFICATION_FEEDBACK
            .iter()
            .filter_map(|name| {
                props
                    .get(*name)
                    .filter(|value| !value.is_null())
                    .map(|value| ((*name).to_owned(), value.clone()))
            })
            .collect();
        let key = tree.entries[index].key.clone().or_abort(404)?;
        Ok(Some((
            key,
            (!feedback.is_empty()).then_some(Value::Object(feedback)),
        )))
    }

    pub(crate) async fn dispatch(
        tree: &Tree,
        context: &Context,
        request: MethodRequest,
        dispatch: Dispatch<'_>,
    ) -> laravel::Result<Option<Value>> {
        match Self::execute(tree, context, request, dispatch).await {
            Err(ref error) if let Some(invalid) = error.downcast_ref::<InvalidArguments>() => {
                Err(invalid.input().into())
            }
            Err(ref error) if let Some(stop) = context.action_stop(error) => {
                let mut response = json!({"result":null});
                stop.write_to(&mut response);
                Ok(Some(response))
            }
            result => result,
        }
    }

    async fn execute(
        tree: &Tree,
        context: &Context,
        request: MethodRequest,
        dispatch: Dispatch<'_>,
    ) -> laravel::Result<Option<Value>> {
        let empty = context.state();
        let component = request.component.as_str();
        #[cfg(feature = "database")]
        if request.method == "filament:presence" {
            dispatch.target(None)?;
            dispatch.check(MethodMode::Read)?;
            let result = presence::handle(tree, context, request).await?;
            return Ok(Some(json!({ "result": result })));
        }
        // A removed page target must not move its batch into a same-prefix form.
        let automatic_read = matches!(
            request.method.as_str(),
            "filament:refresh" | "filament:load"
        );
        let index = if automatic_read && request.form.as_deref() == Some("") {
            None
        } else {
            Self::target(tree, component, request.form.as_deref())
        };
        if index.is_none()
            && (!automatic_read || request.form.as_deref().is_some_and(|key| !key.is_empty()))
        {
            return Ok(None);
        }

        if let Some(index) = index
            && let Some(form) = tree.entries[index].form()
            && let Some(key) = tree.entries[index].key.as_deref()
        {
            if form.submits_directly {
                return Ok(None);
            }
            // A form inside a hidden component can't be used, and one inside a disabled
            // component is disabled.
            let (hidden, disabled) = tree.hidden_disabled(index, context, empty).await?;

            if hidden {
                return Ok(None);
            }

            dispatch.target((component == key && request.method == "submit").then_some(key))?;

            let mut context = context.disabled_around(disabled);
            context.from_dynamic_schema |= tree.entries[index].from_dynamic_schema;
            return form.call(&context, key, request, dispatch).await;
        }

        dispatch.target(None)?;
        if request.method == "filament:load" {
            dispatch.check(MethodMode::Read)?;
            let arguments = request.arguments.unwrap_or_default();
            return Ok(Some(
                json!({ "result": tree.load(component, context, empty, &arguments).await? }),
            ));
        }
        if request.method == "filament:refresh" {
            dispatch.check(MethodMode::Read)?;
            let arguments = request.arguments.unwrap_or_default();
            return Ok(Some(
                json!({ "result": tree.poll(component, context, empty, &arguments).await? }),
            ));
        }
        let Some(index) = index else {
            return Ok(None);
        };
        let Some(method) = tree.entries[index].method(&request.method) else {
            return Ok(None);
        };

        if !tree
            .usable(index, context, empty, method.mode != MethodMode::Read)
            .await?
        {
            return Ok(None);
        }

        dispatch.check(method.mode)?;
        let mut called = tree
            .method_context(context, empty, index, request.table)
            .await?;
        if method.mode.writes() {
            called = called.writing();
        }
        let mut response = method
            .call(called.clone(), request.arguments.unwrap_or_default())
            .await?;
        tree.render_method_schema(
            Some(index),
            &request.method,
            &mut response.result,
            context,
            empty,
        )
        .await?;
        if method.mode != MethodMode::Apply || response.result.get("submitted").is_some() {
            let _ = called.publish_subject();
        }

        Ok(Some(response.into()))
    }
}

/// The `page` prop of a panel page.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct PageProps {
    title: String,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    simple: bool,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    unsaved_data_changes_alert: bool,
    heading: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    subheading: Option<String>,
    methods_url: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    filters: Option<Value>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    breadcrumbs: Vec<Breadcrumb>,
    #[serde(flatten)]
    areas: BTreeMap<&'static str, Vec<Node>>,
    #[serde(flatten)]
    layouts: BTreeMap<String, SchemaLayout>,
    schema: Vec<Node>,
    #[serde(skip_serializing_if = "SchemaLayout::is_default")]
    schema_layout: SchemaLayout,
    #[cfg(feature = "database")]
    #[serde(skip_serializing_if = "Vec::is_empty")]
    sub_navigation: Vec<GroupProps>,
    #[cfg(feature = "database")]
    #[serde(skip_serializing_if = "Option::is_none")]
    sub_navigation_position: Option<SubNavigationPosition>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub(crate) error_notifications: Option<BTreeMap<String, ErrorNotification>>,
}

/// `value`, or `None` when it's empty, which leaves a setting unset.
pub(crate) fn filled(value: String) -> Option<String> {
    (!value.is_empty()).then_some(value)
}

/// `slug` with each `-`-separated word's first ASCII letter uppercased, joined by spaces, such as
/// "Site Settings" for `site-settings`.
fn headline(slug: &str) -> String {
    slug.split('-')
        .map(|word| {
            let mut characters = word.chars();
            characters.next().map_or_else(String::new, |first| {
                let mut word = String::from(first.to_ascii_uppercase());
                word.extend(characters);
                word
            })
        })
        .collect::<Vec<_>>()
        .join(" ")
}
