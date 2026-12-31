use std::collections::BTreeMap;
use std::sync::{Arc, Mutex, OnceLock};

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::axum::http::Extensions;
use laravel::http::MiddlewareGroup;
#[cfg(feature = "agents")]
use laravel::http::Request;
use laravel::routing::RouteTable;
use laravel_core::context::{Context as LaravelContext, Internals};
use laravel_http::auth::{Registry, services};
use serde_json::{Map, Value, json};

use super::auth::{Accounts, PanelAccess};
use super::{Panel, PanelIds, Settings};
use crate::Page;
use crate::actions::Action;
#[cfg(feature = "agents")]
use crate::agents::Registration;
use crate::forms::BoxFuture;
use crate::inspection::{Caller, Inspect, Inspector, dynamic, fixed, none, unknown};
use crate::schemas::{Component, Inner, Surfaces};

pub(crate) type FindUser = fn(String) -> BoxFuture<'static, Option<Caller>>;

impl<User: Clone + Send + Sync + 'static, Tenant> Panel<User, Tenant> {
    /// Starts inspecting which interfaces expose the panel's reads and actions, and the
    /// restrictions each one applies. Awaiting it never runs an action or reads a record, and
    /// fails unless the application registers the panel.
    pub fn inspect(&self) -> Inspect {
        InspectedPanel::new(
            Arc::new(self.settings.with_plugin_pages()),
            self.accounts.clone(),
        )
        .inspect()
    }
}

/// A registered panel, without its user and tenant types.
#[derive(Clone)]
pub(crate) struct InspectedPanel {
    pub(crate) settings: Arc<Settings>,
    accounts: Option<Arc<dyn AccountFacts>>,
    /// Finds a user of the panel's user type by ID, for a panel with one.
    pub(crate) find_user: Option<FindUser>,
}

impl InspectedPanel {
    pub(crate) async fn requester(&self, id: String) -> laravel::Result<Caller> {
        let caller = self.find_user.or_abort(403)?(id).await?.or_abort(403)?;
        self.accounts.as_ref().or_abort(403)?.authorize(&caller)?;
        Ok(caller)
    }

    #[cfg(feature = "agents")]
    pub(crate) async fn task_request(
        &self,
        id: String,
        url: &str,
        host: &str,
    ) -> laravel::Result<Request> {
        let caller = self.requester(id).await?;
        let mut request = self.settings.file_request(url, host, &caller).await?;
        Arc::clone(self.accounts.as_ref().or_abort(403)?).restore(&caller, &mut request)?;
        Ok(request)
    }

    pub(super) fn new<User: Send + Sync + 'static>(
        settings: Arc<Settings>,
        accounts: Option<Accounts<User>>,
    ) -> Self {
        Self {
            settings,
            find_user: accounts.as_ref().map(|accounts| accounts.find_user),
            accounts: accounts.map(|accounts| Arc::new(accounts) as Arc<dyn AccountFacts>),
        }
    }

    pub(crate) fn inspect(&self) -> Inspect {
        Inspect::new(self.clone())
    }

    pub(crate) async fn facts(&self, inspector: &Inspector) -> laravel::Result<Map<String, Value>> {
        let settings = &self.settings;
        let registered = match laravel::container::resolve::<PanelIds>().await {
            Ok(ids) => ids
                .0
                .lock()
                .expect("panel IDs lock")
                .contains_key(&settings.id),
            Err(_) => false,
        };
        if !registered {
            return Err(laravel::Error::msg(format!(
                "register panel [{}] before inspecting it",
                settings.id
            )));
        }

        let context = inspector.context();
        let mut page_access = Map::new();
        let mut pages = Vec::new();
        let mut placements = Placements::default();
        for page in &settings.pages {
            let (fact, allowed) = match &page.access_authorization {
                None => (none(), None),
                Some(decision) => {
                    if let Some(access) = decision.value() {
                        (fixed(access.allowed()), Some(access.allowed()))
                    } else {
                        // A record page's own check receives its record, which inspection lacks.
                        let context = context.as_ref().filter(|_| !page.binds_record());
                        let allowed = match context {
                            Some(context) => decision
                                .resolve(context)
                                .await
                                .ok()
                                .map(|access| access.allowed()),
                            None => None,
                        };
                        (
                            dynamic("authorize_access() callback", allowed.map(Value::Bool)),
                            allowed,
                        )
                    }
                }
            };
            page_access.insert(page.slug().to_owned(), fact);
            if context.is_some() && allowed == Some(false) {
                continue;
            }
            pages.push(page);
            placements.find(&page.schema.components, page.slug(), None);
        }
        // Embedded schemas place components outside any page.
        for schema in &settings.embeddable_schemas {
            placements.find(
                &schema.components,
                &format!("_schemas/{}", schema.embedding_name()),
                None,
            );
        }
        let routes = Routes::new(settings);
        #[cfg(feature = "agents")]
        let (mut agent_tools, agent_interface) = agent_tool_facts(settings, &pages);
        #[cfg(not(feature = "agents"))]
        let agent_interface = Map::new();

        let mut resources = Map::new();
        for resource in &settings.resources {
            let exposure = ResourceExposure {
                #[cfg(feature = "agents")]
                agent_tools: agent_tools.remove(&resource.slug).unwrap_or_default(),
                placements: &placements,
                routes: &routes,
                record_pages: record_pages(&pages, &resource.slug),
                is_scoped_to_tenant: resource.is_scoped_to_tenant,
            };
            let facts = resource.definition.inspect(inspector, &exposure).await?;
            resources.insert(resource.slug.clone(), Value::Object(facts));
        }

        let mut actions = Map::new();
        for (name, action) in settings.shared_actions.iter() {
            let ui = placements.action_ui(action, None, false);
            let facts = action
                .inspection_facts(inspector, ui, None, None, false)
                .await;
            actions.insert(name.clone(), Value::Object(facts));
        }

        let mut facts = Map::new();
        facts.insert("panel".to_owned(), json!(settings.id));
        let mut interfaces = self.interface_facts(inspector, &routes, page_access);
        interfaces.extend(agent_interface);
        facts.insert("interfaces".to_owned(), Value::Object(interfaces));
        if !resources.is_empty() {
            facts.insert("resources".to_owned(), Value::Object(resources));
        }
        if !actions.is_empty() {
            facts.insert("actions".to_owned(), Value::Object(actions));
        }
        Ok(facts)
    }

    /// The path, authentication and access of the panel's UI and, when it has one, its API.
    fn interface_facts(
        &self,
        inspector: &Inspector,
        routes: &Routes,
        page_access: Map<String, Value>,
    ) -> Map<String, Value> {
        let settings = &self.settings;
        let (access, verification) = match &self.accounts {
            Some(accounts) => accounts.facts(inspector),
            None => (none(), None),
        };
        let mut ui = Map::new();
        ui.insert("path".to_owned(), json!(settings.path));
        ui.insert(
            "authentication".to_owned(),
            if self.accounts.is_some() {
                fixed("user")
            } else {
                none()
            },
        );
        ui.insert("access".to_owned(), access.clone());
        ui.insert("pageAccess".to_owned(), Value::Object(page_access));
        if let Some(verification) = &verification {
            ui.insert("emailVerification".to_owned(), verification.clone());
        }
        ui.insert(
            "middleware".to_owned(),
            // A custom group replaces the inherited `web` group. It has no name of its own.
            middleware_fact(
                settings
                    .middleware_group
                    .iter()
                    .flat_map(MiddlewareGroup::names)
                    .chain(settings.middleware.names()),
            ),
        );
        let mut interfaces = Map::new();
        interfaces.insert("ui".to_owned(), Value::Object(ui));
        if settings.open_api
            || settings
                .resources
                .iter()
                .any(|resource| resource.definition.exposes_api())
        {
            let mut api = Map::new();
            api.insert("path".to_owned(), json!(routes.api_path()));
            api.insert("authentication".to_owned(), fixed("user"));
            api.insert("access".to_owned(), access);
            if let Some(verification) = verification {
                api.insert("emailVerification".to_owned(), verification);
            }
            api.insert(
                "middleware".to_owned(),
                middleware_fact(
                    settings
                        .api_middleware
                        .names()
                        .chain(settings.middleware.names()),
                ),
            );
            api.insert("openApi".to_owned(), json!(settings.open_api));
            interfaces.insert("api".to_owned(), Value::Object(api));
        }
        interfaces
    }
}

/// The registered panels that `filament:inspect` finds by ID.
#[derive(Default)]
pub(crate) struct InspectedPanels(Mutex<BTreeMap<String, InspectedPanel>>);

impl InspectedPanels {
    pub(crate) async fn find(id: &str) -> laravel::Result<Option<InspectedPanel>> {
        let Ok(panels) = laravel::container::resolve::<Self>().await else {
            return Ok(None);
        };
        Ok(panels
            .0
            .lock()
            .expect("inspected panels lock")
            .get(id)
            .cloned())
    }

    pub(super) fn insert(&self, panel: InspectedPanel) {
        self.0
            .lock()
            .expect("inspected panels lock")
            .insert(panel.settings.id.clone(), panel);
    }
}

/// The slugs of a resource's pages that show one record.
fn record_pages(pages: &[&Arc<Page>], slug: &str) -> Vec<String> {
    pages
        .iter()
        .filter(|page| {
            page.resource
                .as_ref()
                .is_some_and(|owner| owner.slug == slug)
                && page.slug().contains("{record}")
        })
        .map(|page| page.slug().to_owned())
        .collect()
}

/// Where agents offer each resource's tools, by slug and operation, and the `agent` interface
/// with each agent's tools by location, such as `panel` or `pages.reports`, without running
/// `resource_tools()` callbacks.
#[cfg(feature = "agents")]
fn agent_tool_facts(
    settings: &Settings,
    pages: &[&Arc<Page>],
) -> (BTreeMap<String, AgentTools>, Map<String, Value>) {
    let mut owners = vec![("panel".to_owned(), settings.agent.as_ref())];
    for resource in &settings.resources {
        owners.push((
            format!("resources.{}", resource.slug),
            resource.definition.agent(),
        ));
    }
    for page in pages {
        if let Registration::Page(agent) = &page.agent {
            owners.push((format!("pages.{}", page.slug()), Some(agent)));
        }
    }
    let mut tools: BTreeMap<String, AgentTools> = BTreeMap::new();
    let mut locations = Map::new();
    for (location, agent) in owners {
        let Some(agent) = agent else {
            continue;
        };
        let Some(resources) = agent.resource_tools.value() else {
            locations.insert(
                location,
                unknown("resource_tools() lists the tools in a callback."),
            );
            continue;
        };
        if resources.is_empty() {
            continue;
        }
        let mut offered = Map::new();
        for (slug, operation) in resources.operations() {
            offered
                .entry(slug)
                .or_insert_with(|| json!([]))
                .as_array_mut()
                .expect("operations")
                .push(json!(operation));
            tools
                .entry(slug.to_owned())
                .or_default()
                .entry(operation)
                .or_default()
                .push(location.clone());
        }
        locations.insert(location, fixed(offered));
    }
    let mut interface = Map::new();
    if !locations.is_empty() {
        interface.insert("agent".to_owned(), json!({"resourceTools": locations}));
    }
    (tools, interface)
}

/// The locations of the agents offering each of a resource's tool operations.
#[cfg(feature = "agents")]
pub(crate) type AgentTools = BTreeMap<&'static str, Vec<String>>;

/// What a resource needs from its panel to say where it's exposed.
pub(crate) struct ResourceExposure<'a> {
    #[cfg(feature = "agents")]
    pub(crate) agent_tools: AgentTools,
    pub(crate) placements: &'a Placements,
    pub(crate) routes: &'a Routes,
    /// The slugs of the resource's pages that show one record.
    pub(crate) record_pages: Vec<String>,
    pub(crate) is_scoped_to_tenant: bool,
}

/// The pages that place registered actions and resource tables, found by walking the fixed
/// parts of each page's schema.
#[derive(Default)]
pub(crate) struct Placements {
    actions: Vec<ActionPlacement>,
    /// Each resource table's slug and list, and the page placing it.
    reads: Vec<(String, Option<String>, String)>,
    /// The pages that build part of their content in a callback.
    unknown: Vec<String>,
}

struct ActionPlacement {
    definition: Placed,
    page: String,
    /// A bulk placement's own settings and the resource of the table that runs it.
    bulk: Option<(Arc<Action>, String)>,
}

/// The registered definition an action places.
enum Placed {
    /// The definition's address.
    Definition(usize),
    /// The `delete` definition of the table's resource, which a bulk delete runs.
    Delete,
}

impl Placements {
    /// `table` is the resource of the header or footer containing these components.
    fn find(&mut self, components: &[Component], page: &str, table: Option<&str>) {
        for component in components {
            match &*component.0 {
                Inner::Node(node) => {
                    if let Some(action) = &node.action
                        && let Some(definition) = action
                            .registration
                            .as_ref()
                            .map(|definition| Placed::Definition(definition.as_ptr().addr()))
                            .or_else(|| {
                                let bulk = action.bulk.as_ref()?;
                                bulk.runs_registered_delete.then_some(Placed::Delete)
                            })
                    {
                        let bulk = action.bulk.clone().zip(table.map(str::to_owned));
                        if bulk.is_some() == action.bulk.is_some() {
                            self.actions.push(ActionPlacement {
                                definition,
                                page: page.to_owned(),
                                bulk,
                            });
                        }
                    }
                    for (slug, list) in node.resource_reads.iter() {
                        self.reads
                            .push((slug.clone(), list.clone(), page.to_owned()));
                    }
                    self.find_in_surfaces(&node.surfaces, page);
                    let inherited = table.filter(|_| {
                        node.table.is_none() && (!node.is_action || node.is_action_group())
                    });
                    for slot in &node.slots {
                        let owner = match &*slot.0 {
                            Inner::Node(slot)
                                if node.table.is_some() && slot.is_table_action_slot() =>
                            {
                                node.resource_reads
                                    .first()
                                    .map(|(resource, _)| resource.as_str())
                            }
                            _ => inherited,
                        };
                        self.find(std::slice::from_ref(slot), page, owner);
                    }
                    match node.schema.value() {
                        Some(schema) => self.find(&schema.components, page, inherited),
                        None => self.add_unknown(page),
                    }
                }
                Inner::Form(form) => {
                    self.find_in_surfaces(&form.surfaces, page);
                    self.find(form.header.as_slice(), page, None);
                    self.find(&form.schema.components, page, None);
                    self.find(form.footer.as_slice(), page, None);
                }
                Inner::Field(field) => {
                    self.find_in_surfaces(&field.base().surfaces, page);
                    self.find(&field.base().wrapper_slots(false), page, None);
                    if let Some(schema) = field.item_schema() {
                        match schema.value() {
                            Some(schema) => self.find(&schema.components, page, None),
                            None => self.add_unknown(page),
                        }
                    }
                }
            }
        }
    }

    fn find_in_surfaces(&mut self, surfaces: &Surfaces, page: &str) {
        for modal in surfaces.modals() {
            match modal.surface.fixed_components() {
                Some(components) => self.find(&components, page, None),
                None => self.add_unknown(page),
            }
        }
    }

    fn add_unknown(&mut self, page: &str) {
        if !self.unknown.iter().any(|unknown| unknown == page) {
            self.unknown.push(page.to_owned());
        }
    }

    /// The `ui` fact of a read or action placed on `pages`, or `None` when no page places it
    /// and every page's content is fixed. A page built in a callback may also place it, so a
    /// list of other pages is incomplete.
    pub(crate) fn ui(&self, pages: &[String]) -> Option<Value> {
        let unknown_pages: Vec<&str> = self
            .unknown
            .iter()
            .filter(|page| !pages.contains(page))
            .map(String::as_str)
            .collect();
        let reason = match unknown_pages.as_slice() {
            [] if pages.is_empty() => return None,
            [] => return Some(json!({"pages": pages})),
            [page] => format!("Page [{page}] builds part of its content in a callback."),
            many => format!(
                "Pages [{}] build part of their content in a callback.",
                many.join(", ")
            ),
        };
        let reason = if pages.is_empty() {
            reason
        } else {
            format!("Placed on [{}]. {reason}", pages.join(", "))
        };
        Some(json!({"pages": unknown(reason)}))
    }

    /// The `ui` fact of a registered action, and the settings of each placement its pages
    /// show. `resource` owns the action, unless the panel does. `bulk_delete_fails` means the
    /// definition is the resource's `delete` but not a `DeleteAction`, so a bulk delete without
    /// its own writes fails.
    pub(crate) fn action_ui(
        &self,
        definition: &Arc<Action>,
        resource: Option<&str>,
        bulk_delete_fails: bool,
    ) -> Option<(Value, Vec<Arc<Action>>)> {
        let address = Arc::as_ptr(definition).addr();
        let placed: Vec<_> = self
            .actions
            .iter()
            .filter(|placement| {
                let places = match placement.definition {
                    Placed::Definition(placed) => placed == address,
                    Placed::Delete => definition.name() == "delete",
                };
                places
                    && placement
                        .bulk
                        .as_ref()
                        .is_none_or(|(_, table)| Some(table.as_str()) == resource)
            })
            .collect();
        let ui = self.ui(&distinct(placed.iter().map(|placement| &placement.page)))?;
        let mut settings: Vec<_> = placed
            .iter()
            .filter_map(|placement| {
                let (action, _) = placement.bulk.as_ref()?;
                if bulk_delete_fails
                    && matches!(placement.definition, Placed::Delete)
                    && action.placement_handler.is_none()
                {
                    let mut action = (**action).clone();
                    action.placement_handler = Some(
                        "The bulk delete fails because the registered action [delete] isn't a DeleteAction."
                            .to_owned(),
                    );
                    return Some(Arc::new(action));
                }
                Some(Arc::clone(action))
            })
            .collect();
        // Every other placement, such as one a callback builds, keeps the registered settings.
        if settings.len() != placed.len() || placed.is_empty() {
            settings.insert(0, Arc::clone(definition));
        }
        Some((ui, settings))
    }

    pub(crate) fn read_pages(&self, slug: &str, list: Option<&str>) -> Vec<String> {
        distinct(
            self.reads
                .iter()
                .filter(|(placed, placed_list, _)| placed == slug && placed_list.as_deref() == list)
                .map(|(_, _, page)| page),
        )
    }
}

/// The application's routes, which the panel's API routes are found among.
pub(crate) struct Routes {
    table: Vec<(Vec<String>, String)>,
    /// The path that the panel's API routes start with, after the application's API prefix.
    mount: String,
    /// The application's API prefix, such as `/api`, once a route shows it.
    prefix: OnceLock<String>,
    panel: String,
    /// The path that the panel's pages start at, such as `/staff`.
    path: String,
}

impl Routes {
    fn new(settings: &Settings) -> Self {
        let table = LaravelContext::current()
            .and_then(|context| {
                context.try_part::<RouteTable>().map(|table| {
                    table
                        .iter()
                        .map(|route| (route.methods.clone(), route.uri.clone()))
                        .collect()
                })
            })
            .unwrap_or_default();
        let mount = match &settings.tenancy {
            Some(_) => settings.tenant_routes.api_mount(&settings.id),
            None => format!("/{}", settings.id),
        };
        Self {
            table,
            mount,
            prefix: OnceLock::new(),
            panel: settings.id.clone(),
            path: settings.path.clone(),
        }
    }

    /// The registered API route at `path` after the panel's API path, such as
    /// `GET /api/staff/projects/{key}` for `/projects/{key}`.
    pub(crate) fn find(&self, method: &str, path: &str) -> Option<String> {
        let path = format!("{}{path}", self.mount);
        // A page with the same path doesn't have the API prefix.
        let (_, uri) = self
            .table
            .iter()
            .filter(|(methods, uri)| {
                methods.iter().any(|allowed| allowed == method) && uri.ends_with(&path)
            })
            .max_by_key(|(_, uri)| uri.len())?;
        self.prefix
            .get_or_init(|| uri[..uri.len() - path.len()].to_owned());
        Some(format!("{method} {uri}"))
    }

    /// The route that serves a resource's table without a page, such as
    /// `GET /staff/_schemas/resources/projects`.
    pub(crate) fn embedded_table(&self, slug: &str) -> Option<String> {
        let path = format!("/_schemas/resources/{slug}");
        let (_, uri) = self.table.iter().find(|(methods, uri)| {
            methods.iter().any(|allowed| allowed == "GET")
                && self.serves(uri)
                && uri.ends_with(&path)
        })?;
        Some(format!("GET {uri}"))
    }

    /// The route that answers a resource's data source, such as `POST /staff/_data/projects`.
    pub(crate) fn data_source(&self, slug: &str) -> Option<String> {
        let path = format!("/_data/{slug}");
        let (_, uri) = self.table.iter().find(|(methods, uri)| {
            methods.iter().any(|allowed| allowed == "POST")
                && self.serves(uri)
                && uri.ends_with(&path)
        })?;
        Some(format!("POST {uri}"))
    }

    /// Whether a route belongs under the panel's path, so `/staff` doesn't claim
    /// `/staff-archive/_data/projects`.
    fn serves(&self, uri: &str) -> bool {
        self.path == "/"
            || uri
                .strip_prefix(self.path.as_str())
                .is_some_and(|rest| rest.starts_with('/'))
    }

    /// The path that the panel's API starts at, such as `/api/staff`.
    fn api_path(&self) -> String {
        if self.prefix.get().is_none() {
            self.find("GET", "/openapi.json");
        }
        let prefix = self.prefix.get().map_or("/api", String::as_str);
        format!("{prefix}/{}", self.panel)
    }
}

/// The access facts of a panel with a session guard.
trait AccountFacts: Send + Sync {
    fn authorize(&self, caller: &Caller) -> laravel::Result<()>;

    #[cfg(feature = "agents")]
    fn restore(self: Arc<Self>, caller: &Caller, request: &mut Request) -> laravel::Result<()>;

    /// The `access` fact and, with email verification, the `emailVerification` fact.
    fn facts(&self, inspector: &Inspector) -> (Value, Option<Value>);
}

impl<User: Send + Sync + 'static> AccountFacts for Accounts<User> {
    #[cfg(feature = "agents")]
    fn restore(self: Arc<Self>, caller: &Caller, request: &mut Request) -> laravel::Result<()> {
        (self.restore_user)(
            &self,
            request,
            caller.user.downcast_ref::<User>().or_abort(403)?,
        )?;
        request.extensions_mut().insert(self);
        Ok(())
    }

    fn authorize(&self, caller: &Caller) -> laravel::Result<()> {
        let user = caller.user.downcast_ref::<User>().or_abort(403)?;
        self.authorize(user)?;
        if self.needs_verification(user) {
            return Err(laravel::abort(403));
        }
        Ok(())
    }

    fn facts(&self, inspector: &Inspector) -> (Value, Option<Value>) {
        let user = inspector.caller::<User>();
        let decide = |condition: &dyn PanelAccess<User>, source: &str| match condition.fixed() {
            Some(allowed) => fixed(allowed),
            None => dynamic(source, user.map(|user| Value::Bool(condition.allows(user)))),
        };
        let access = self
            .access
            .as_deref()
            .map_or_else(none, |access| decide(access, "can_access_panel() callback"));
        let verification = self.verification.as_ref().map(|_| {
            decide(
                &*self.requires_verification,
                "requires_email_verification() callback",
            )
        });
        (access, verification)
    }
}

/// Finds the user with this ID through the session guard's user provider.
pub(super) async fn find_user<User: Authenticatable>(
    id: String,
) -> laravel::Result<Option<Caller>> {
    let services = services(&Extensions::default())?;
    let definition = services.resolve::<Registry>().await?.definition::<User>()?;
    let provider = (definition.provider)(services).await?;
    // A numeric ID is JSON, and any other ID is text.
    let id = match serde_json::from_str(&id) {
        Ok(id) => id,
        Err(_) => serde_json::from_value(Value::String(id))?,
    };
    Ok(provider.find(&id).await?.map(Caller::new))
}

fn middleware_fact<'a>(names: impl Iterator<Item = &'a str>) -> Value {
    let names: Vec<_> = names.collect();
    if names.is_empty() {
        return none();
    }
    unknown(format!(
        "Filament can't tell what [{}] checks.",
        names.join(", ")
    ))
}

fn distinct<'a>(pages: impl Iterator<Item = &'a String>) -> Vec<String> {
    let mut distinct: Vec<String> = Vec::new();
    for page in pages {
        if !distinct.contains(page) {
            distinct.push(page.clone());
        }
    }
    distinct
}
