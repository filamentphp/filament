use std::collections::BTreeMap;
use std::path::Path;
use std::sync::Arc;

use laravel::OrAbort;
#[cfg(feature = "agents")]
use laravel::auth::Authenticatable;
use laravel::axum::body::Body;
use laravel::axum::extract::OriginalUri;
use laravel::axum::http::{Extensions, Request as HttpRequest};
use laravel::http::{Request, Response};
use laravel::routing::CurrentRoute;
use laravel_core::context::{Context as LaravelContext, Internals};
use laravel_http::http::MiddlewareConfig;
use laravel_http::routing::assets::Assets;
use laravel_http::routing::table::{self, Serving};
use laravel_http::routing::{Router, Routing};
use serde::{Deserialize, Serialize};
use tower::ServiceExt;
use tower::layer::util::Identity;
#[cfg(feature = "agents")]
use url::form_urlencoded;

#[cfg(feature = "agents")]
use super::auth::PanelUser;
#[cfg(feature = "agents")]
use super::tenancy::Verified;
use super::{Page, Settings, TenantRoute, tenancy};
use crate::Context;
use crate::inspection::Caller;
use crate::schemas::{Inner, NodeProps, TimelineSource};
use crate::tree::Tree;

#[derive(Clone)]
pub(crate) struct Origin {
    pub(crate) slug: String,
}

#[derive(Clone)]
struct Viewer(Extensions);

#[cfg(feature = "agents")]
#[derive(Clone)]
pub(crate) struct EditViewer(pub(crate) Arc<Context>);

pub(super) fn remember_viewer(request: &mut Request) {
    // Preserve the recipient's guard, session and verified tenant, before adding page bindings.
    let extensions = request.extensions_mut().clone();
    request.extensions_mut().insert(Viewer(extensions));
}

pub(super) fn remember(request: &mut Request, page: &Page) {
    remember_viewer(request);
    request.extensions_mut().insert(Origin {
        slug: page.slug().to_owned(),
    });
}

impl Settings {
    pub(super) fn has_action_pages(&self) -> bool {
        self.pages.iter().any(|page| {
            page.resource.as_ref().is_some_and(|resource| {
                matches!(resource.name.as_str(), "create" | "edit" | "view")
            })
        })
    }

    pub(crate) async fn file_request(
        self: &Arc<Self>,
        url: &str,
        host: &str,
        caller: &Caller,
    ) -> laravel::Result<Request> {
        let make = || {
            HttpRequest::get(url)
                .header("host", host)
                .body(Body::empty())
        };
        let mut response = self
            .origin_router()?
            .oneshot(make()?)
            .await
            .expect("infallible router");
        let route = response
            .extensions_mut()
            .remove::<CurrentRoute>()
            .or_abort(404)?;
        let mut request = Request::from_http(make()?);
        request.extensions_mut().insert(route);
        caller.restore(&mut request);
        if let Some(tenancy) = &self.tenancy
            && !(tenancy.identify)(self, &mut request, false).await?
        {
            return Err(laravel::abort(404));
        }
        Ok(request)
    }

    // Laravel builds CurrentRoute only by matching a request. Match the registered page
    // patterns without dispatching page handlers, middleware or a second Inertia response.
    fn origin_router(&self) -> laravel::Result<laravel::axum::Router> {
        if let Some(router) = self.origin_routes.get() {
            return Ok(router.clone());
        }
        let path = if self.has_tenancy() {
            self.tenant_routes.path(self, "{tenant}")
        } else {
            self.path.clone()
        };
        let domain = self
            .tenant_routes
            .domain()
            .filter(|domain| *domain != "{tenant}")
            .map(str::to_owned);
        let patterns: Vec<_> = self
            .pages
            .iter()
            .map(|page| format!("{}/{}", path.trim_end_matches('/'), page.slug()))
            .collect();
        let mut routes = Routing::default();
        routes.routes(move |route| {
            let pages = |route: &mut Router| {
                for pattern in patterns {
                    route.get(&pattern, |request: Request| async move {
                        let mut response = Response::default();
                        response
                            .extensions_mut()
                            .insert(request.current_route().cloned().or_abort(404)?);
                        Ok::<_, laravel::Error>(response)
                    });
                }
            };
            if let Some(domain) = domain {
                route.domain(&domain).group(pages);
            } else {
                pages(route);
            }
        });
        let (compiled, _) = table::compile(
            routes.collect(),
            None,
            &MiddlewareConfig::default(),
            &Serving {
                boundary: Identity::new(),
                leaf_boundary: Identity::new(),
                unmatched: |request| Box::pin(async { Err(request) }),
            },
            Path::new(""),
            &Arc::new(Assets::new(Vec::new(), false)),
        )
        .map_err(|problems| laravel::Error::msg(problems.join("\n")))?;
        Ok(self.origin_routes.get_or_init(|| compiled).clone())
    }
}

#[derive(Clone, Serialize, Deserialize, PartialEq, Eq, Hash)]
pub(crate) struct PageLocation {
    page: String,
    pub(crate) record: Option<String>,
    /// The parent record keys of a nested resource page, by route parameter. Without them, a
    /// destination stays under the parents the current request verified.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    parents: Option<BTreeMap<String, String>>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    query: Option<String>,
}

impl PageLocation {
    /// A page under the parents the current request verified.
    pub(crate) fn destination(page: &Page, record: &str, query: Option<&str>) -> Self {
        Self {
            page: page.slug().to_owned(),
            record: page.slug().contains("{record}").then(|| record.to_owned()),
            parents: None,
            query: query.map(str::to_owned),
        }
    }

    pub(crate) fn capture(context: &Context) -> Option<Self> {
        let request = context.request();
        let page = request.extension::<Origin>()?.slug.clone();
        let parents: BTreeMap<_, _> = parent_parameters(&page)
            .filter_map(|name| Some((name.to_owned(), request.route(name)?.to_owned())))
            .collect();
        Some(Self {
            record: request.route("record").map(str::to_owned),
            parents: (!parents.is_empty()).then_some(parents),
            page,
            query: None,
        })
    }

    #[cfg(feature = "agents")]
    pub(crate) fn for_agent(context: &Context) -> Option<Self> {
        let mut location = Self::capture(context)?;
        // `continuation()` restores the exact signed query before page callbacks run.
        if let Some(query) = context.request().uri().query() {
            if form_urlencoded::parse(query.as_bytes()).any(|(name, _)| name == "_filament") {
                return None;
            }
            location.query = Some(query.to_owned());
        }
        Some(location)
    }

    pub(crate) async fn bind<'a>(
        &self,
        context: &'a Context,
    ) -> laravel::Result<Option<(&'a Page, Context)>> {
        let Some((page, mut request)) = self.request(context).await? else {
            return Ok(None);
        };
        let panel = &context.panel;
        if let Some(resource) = &page.resource {
            let mut check = HttpRequest::get(request.uri()).body(Body::empty())?;
            check.headers_mut().clone_from(request.headers());
            check.extensions_mut().clone_from(request.extensions_mut());
            let check = Context::page_context(Request::from_http(check), Arc::clone(panel), page);
            // Only the request's own page supplies a parent from its record.
            let resolved =
                crate::resources::resolve_parents(&check, &resource.ancestors, false).await;
            if accessible(resolved.map(Some))?.is_none() {
                return Ok(None);
            }
        }
        if page.bind_record.is_some() {
            // Recheck record access and draft fields as the viewer, never as another participant.
            let mut check = HttpRequest::get(request.uri()).body(Body::empty())?;
            check.headers_mut().clone_from(request.headers());
            check.extensions_mut().clone_from(request.extensions_mut());
            let mut check = Request::from_http(check);
            viewer_headers(&mut check, context.request());
            let (bound, access) = page
                .bind(Context::page_context(check, Arc::clone(panel), page))
                .await?;
            if !access.allowed() {
                return Ok(None);
            }
            #[cfg(feature = "agents")]
            request
                .extensions_mut()
                .insert(EditViewer(Arc::new(bound.clone())));
            let mut source = Context::page_context(request, Arc::clone(panel), page);
            source.subject = bound.subject;
            source.page_record = bound.page_record;
            return Ok(Some((page, source)));
        }
        let context = Context::page_context(request, Arc::clone(panel), page);
        // A denial makes this origin unavailable, but a failed policy must still surface.
        if !page.can_access(&context).await? {
            return Ok(None);
        }
        Ok(Some((page, context)))
    }

    async fn request<'a>(
        &self,
        context: &'a Context,
    ) -> laravel::Result<Option<(&'a Page, Request)>> {
        let Some(page) = context
            .panel
            .pages
            .iter()
            .find(|page| page.slug() == self.page)
        else {
            return Ok(None);
        };
        accessible(
            rebind(
                context,
                page,
                self.record.as_deref(),
                self.parents.as_ref(),
                self.query.as_deref(),
            )
            .await
            .map(|request| Some((page.as_ref(), request))),
        )
    }
}

#[derive(Serialize, Deserialize, PartialEq, Eq, Hash)]
pub(crate) struct Location {
    #[serde(flatten)]
    page: PageLocation,
    component: String,
}

impl Location {
    pub(crate) fn capture(context: &Context, component: &str) -> Option<Self> {
        Some(Self {
            page: PageLocation::capture(context)?,
            component: component.to_owned(),
        })
    }

    pub(crate) async fn bind(&self, context: &Context) -> laravel::Result<Option<Binding>> {
        let Some((page, context)) = self.page.bind(context).await? else {
            return Ok(None);
        };
        accessible(self.bind_component(page, context, false).await)
    }

    #[cfg(feature = "agents")]
    pub(crate) async fn for_agent<User: Authenticatable>(
        context: &Context,
        participant: User,
    ) -> laravel::Result<(&Page, Context, Binding)> {
        let location = Self {
            page: PageLocation::for_agent(context).or_abort(404)?,
            component: context.component_key.as_deref().or_abort(404)?.to_owned(),
        };
        let (page, mut request) = location.page.request(context).await?.or_abort(404)?;
        // Page and resource policies must see the reloaded caller and tenant, not the original cache.
        Caller::new(participant.clone()).restore(&mut request);
        request.extensions_mut().insert(PanelUser(participant));
        let panel = &context.panel;
        if let Some(tenancy) = &panel.tenancy {
            let original = request
                .extensions_mut()
                .remove::<Verified>()
                .or_abort(404)?;
            if !(tenancy.identify)(panel, &mut request, false).await?
                || request.extension::<Verified>().or_abort(404)?.identity != original.identity
            {
                return Err(laravel::abort(404));
            }
        }
        let root = Context::for_page(request, Arc::clone(panel), page).await?;
        let binding = location
            .bind_component(page, root.clone(), true)
            .await?
            .or_abort(404)?;
        Ok((page, root, binding))
    }

    async fn bind_component(
        &self,
        page: &Page,
        context: Context,
        writes: bool,
    ) -> laravel::Result<Option<Binding>> {
        let tree = page.tree(&context).await?;
        let index = Page::target(&tree, &self.component, None).or_abort(404)?;
        if !tree
            .usable(index, &context, context.state(), writes)
            .await?
        {
            return Ok(None);
        }
        let entry = &tree.entries[index];
        let at = tree.at(&context, index);
        let (component, at, section) = if let Some(form) = entry.form() {
            let key = entry.key.as_deref().or_abort(404)?;
            let bound = form.bound(&at, key).await?;
            let state = form.initial_state(&bound, key).await?;
            let children = form.tree(&bound, key, &state).await?;
            let child = children.index_of(&self.component).or_abort(404)?;
            if !children.usable(child, &bound, &state, writes).await? {
                return Ok(None);
            }
            let bound = bound.sharing(&state);
            (
                children.entries[child].component.clone(),
                children.at(&bound, child),
                section(&children, &bound, child).or_else(|| section(&tree, &context, index)),
            )
        } else {
            (entry.component.clone(), at, section(&tree, &context, index))
        };
        let Some(Inner::Node(node)) = component.as_ref().map(|component| &*component.0) else {
            return Ok(None);
        };
        Ok(node.timeline_sources.clone().map(|sources| Binding {
            context: at,
            title: page.title_text(),
            section,
            sources,
        }))
    }
}

fn section(tree: &Tree, context: &Context, index: usize) -> Option<(NodeProps, Context)> {
    let mut parent = tree.entries[index].parent;
    while let Some(index) = parent {
        let entry = &tree.entries[index];
        if let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
            && node.kind == "section"
        {
            return Some((node.props.clone(), tree.at(context, index)));
        }
        parent = entry.parent;
    }
    None
}

pub(crate) struct Binding {
    pub(crate) context: Context,
    pub(crate) title: String,
    section: Option<(NodeProps, Context)>,
    sources: Arc<[Box<dyn TimelineSource>]>,
}

impl Binding {
    pub(crate) async fn heading(&self) -> laravel::Result<Option<String>> {
        let Some((props, context)) = &self.section else {
            return Ok(None);
        };
        let props = props.resolve(context.clone()).await?;
        Ok(props
            .values
            .get("heading")
            .and_then(|value| value.as_str())
            .filter(|heading| !heading.trim().is_empty())
            .map(str::to_owned))
    }

    pub(crate) fn source(&self, key: &str) -> Option<&dyn TimelineSource> {
        self.sources
            .iter()
            .find(|source| source.key() == key)
            .map(AsRef::as_ref)
    }
}

pub(crate) fn accessible<T>(result: laravel::Result<Option<T>>) -> laravel::Result<Option<T>> {
    match result {
        // A source may require query input that isn't part of the stored reference.
        Err(error) if matches!(error.status().as_u16(), 400 | 401 | 403 | 404 | 422) => Ok(None),
        result => result,
    }
}

pub(crate) async fn destination(
    context: &Context,
    page: &Page,
    record: Option<&str>,
    query: Option<&str>,
) -> laravel::Result<Option<Context>> {
    let Some(mut request) = accessible(rebind(context, page, record, None, query).await.map(Some))?
    else {
        return Ok(None);
    };
    viewer_headers(&mut request, context.request());
    Ok(Some(Context::page_context(
        request,
        Arc::clone(&context.panel),
        page,
    )))
}

fn current_parent(page: &Page, parameter: &str) -> Option<String> {
    let ancestors = &page.resource.as_ref()?.ancestors;
    crate::resources::current_parent_route_key(ancestors, parameter)
}

fn viewer_headers(request: &mut Request, viewer: &Request) {
    for (name, value) in viewer.headers() {
        let header = name.as_str();
        if header.starts_with("content-")
            || header.starts_with("x-inertia")
            || header.starts_with("x-filament-")
            || matches!(
                header,
                "accept"
                    | "connection"
                    | "expect"
                    | "host"
                    | "transfer-encoding"
                    | "x-csrf-token"
                    | "x-forwarded-proto"
                    | "x-http-method-override"
                    | "x-requested-with"
                    | "x-xsrf-token"
            )
        {
            continue;
        }
        request.headers_mut().append(name, value.clone());
    }
}

/// The names of a page's parent route parameters, such as `course` in `courses/{course}/lessons`.
fn parent_parameters(slug: &str) -> impl Iterator<Item = &str> {
    slug.split('/').filter_map(|part| {
        part.strip_prefix('{')
            .and_then(|part| part.strip_suffix('}'))
            .filter(|name| *name != "record")
    })
}

/// Rebuilds a request for `page`. Without `parents`, a nested page stays under the parents the
/// current request verified.
async fn rebind(
    context: &Context,
    page: &Page,
    record: Option<&str>,
    parents: Option<&BTreeMap<String, String>>,
    query: Option<&str>,
) -> laravel::Result<Request> {
    let panel = &context.panel;
    let recipient = context.request();
    let prefix = panel.current_path(recipient).trim_end_matches('/');
    let mut keys = BTreeMap::new();
    for name in parent_parameters(page.slug()) {
        let key = match parents {
            Some(parents) => parents.get(name).cloned(),
            None => current_parent(page, name),
        };
        keys.insert(name, key.or_abort(404)?);
    }
    let mut segments = Vec::new();
    for part in page.slug().split('/') {
        let name = part
            .strip_prefix('{')
            .and_then(|part| part.strip_suffix('}'));
        segments.push(match name {
            Some("record") => tenancy::segment(record.or_abort(404)?)?,
            Some(name) => tenancy::segment(&keys[name])?,
            None => part.to_owned(),
        });
    }
    let slug = segments.join("/");
    let mut url = format!("{prefix}/{slug}");
    if let Some(query) = query {
        url.push('?');
        url.push_str(query);
    }
    let origin = recipient.origin();
    let (scheme, host) = origin.split_once("://").or_abort(404)?;
    let make_request = || {
        HttpRequest::get(&url)
            .header("host", host)
            .header("x-forwarded-proto", scheme)
            .body(Body::empty())
    };
    let router = panel.origin_router()?;
    let mut response = LaravelContext::expect("page origin")
        .of_application()
        .scope(router.oneshot(make_request()?))
        .await
        .expect("infallible router");
    let route = response
        .extensions_mut()
        .remove::<CurrentRoute>()
        .or_abort(404)?;
    if route.param("record") != record
        || keys
            .iter()
            .any(|(name, key)| route.param(name) != Some(key.as_str()))
    {
        return Err(laravel::abort(404));
    }
    let mut request = Request::from_http(make_request()?);
    let extensions = request.extensions_mut();
    *extensions = recipient.extension::<Viewer>().or_abort(404)?.0.clone();
    extensions.remove::<OriginalUri>();
    #[cfg(feature = "agents")]
    extensions.remove::<EditViewer>();
    extensions.insert(route);
    if let Some(tenant) = extensions.get_mut::<TenantRoute>() {
        tenant.methods_url = url;
    }
    Ok(request)
}
