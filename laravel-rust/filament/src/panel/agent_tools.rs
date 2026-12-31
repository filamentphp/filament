//! Runs resource tools outside the panel's pages, behind the panel's shared middleware, access
//! check and tenant, but not its HTTP-only API middleware.

use std::any::Any;
use std::collections::BTreeMap;
use std::path::Path;
use std::sync::{Arc, Mutex};

use laravel::OrAbort;
use laravel::axum::body::Body;
use laravel::axum::extract::OriginalUri;
use laravel::axum::http::{Extensions, HeaderMap, Request as HttpRequest};
use laravel::http::{MiddlewareGroup, Request, Response};
use laravel_core::context::{Context as LaravelContext, Internals};
use laravel_core::errors::report::PendingError;
use laravel_http::http::MiddlewareConfig;
use laravel_http::routing::assets::Assets;
use laravel_http::routing::table::{self, Serving};
use laravel_http::routing::{Router, Routing};
use tower::ServiceExt;
use tower::layer::util::Identity;

use super::auth::{self, Accounts};
use super::tenancy::Verified;
use super::{CurrentPanel, Settings, TenantRoute};
use crate::Context;
use crate::forms::CallbackFuture;

/// The path, after the panel's API mount, that only this panel's tool calls can reach.
const PATH: &str = "agent-tools";

type Job = Box<dyn FnOnce(Context) -> CallbackFuture<()> + Send>;

#[derive(Clone)]
struct PendingJob(Arc<Mutex<Option<Job>>>);

/// The registered panels whose resource tools agents can use outside the panel's pages.
#[derive(Default)]
pub(crate) struct ToolPanels(Mutex<BTreeMap<String, ToolPanel>>);

impl ToolPanels {
    pub(super) fn insert<User>(
        &self,
        settings: Arc<Settings>,
        accounts: Option<Arc<Accounts<User>>>,
    ) -> laravel::Result<()> {
        // The API's middleware without `api_middleware()`, which only HTTP callers pass.
        let mut middleware = MiddlewareGroup::new()
            .with(CurrentPanel(Arc::clone(&settings)))
            .with(auth::require_api_user)
            .with(settings.middleware.clone());
        if let Some(accounts) = accounts {
            (accounts.protect_api)(&mut middleware, Arc::clone(&settings), accounts);
        }
        let panel = Arc::clone(&settings);
        let mut routing = Routing::default();
        routing.routes(move |route| {
            route.middleware(middleware).group(|route| {
                let mount = |route: &mut Router, prefix: &str| {
                    route.get(&format!("{prefix}/{PATH}"), run);
                };
                if panel.has_tenancy() {
                    panel.tenant_routes.api_routes(route, &panel, mount);
                } else {
                    mount(route, &format!("/{}", panel.id));
                }
            });
        });
        // This private router uses `#[doc(hidden)]` items of laravel-rust-http 0.7
        // (`routing::table::compile`, `Serving` and `Assets`), which the exact `=0.7.0` pin keeps.
        let (router, _) = table::compile(
            routing.collect(),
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
        self.0
            .lock()
            .expect("agent tool panels lock")
            .insert(settings.id.clone(), ToolPanel { settings, router });
        Ok(())
    }
}

/// A panel that runs resource tools for agents outside its pages.
#[derive(Clone)]
pub(crate) struct ToolPanel {
    pub(crate) settings: Arc<Settings>,
    router: laravel::axum::Router,
}

impl ToolPanel {
    pub(crate) async fn find(id: &str) -> laravel::Result<Self> {
        let missing = || {
            laravel::Error::msg(format!(
                "register panel [{id}] before using its agent tools"
            ))
        };
        let panels = laravel::container::resolve::<ToolPanels>()
            .await
            .map_err(|_| missing())?;
        let panel = panels
            .0
            .lock()
            .expect("agent tool panels lock")
            .get(id)
            .cloned();
        panel.ok_or_else(missing)
    }

    /// Runs `work` for the requester as the panel's API would serve them, checking the panel's
    /// access, email verification and the tenant again.
    pub(crate) async fn run<T: Send + 'static>(
        &self,
        requester: &Requester,
        tenant: Option<&(dyn Any + Send + Sync)>,
        work: impl FnOnce(Context) -> CallbackFuture<T> + Send + 'static,
    ) -> laravel::Result<T> {
        let (origin, mount) = match tenant {
            Some(tenant) => self.settings.tenant_api_mount(tenant, &requester.origin)?,
            None => (requester.origin.clone(), format!("/{}", self.settings.id)),
        };
        let (scheme, host) = origin.split_once("://").or_abort(404)?;
        let mut request = HttpRequest::get(format!("{mount}/{PATH}"))
            .header("host", host)
            .header("x-forwarded-proto", scheme)
            .body(Body::empty())?;
        for (name, value) in &requester.headers {
            let header = name.as_str();
            if !header.starts_with("content-")
                && !matches!(header, "host" | "transfer-encoding" | "x-forwarded-proto")
            {
                request.headers_mut().append(name, value.clone());
            }
        }
        // Keep the requester's guard and session, but not another panel's verified state.
        let extensions = request.extensions_mut();
        extensions.clone_from(&requester.extensions);
        extensions.remove::<OriginalUri>();
        extensions.remove::<Verified>();
        extensions.remove::<TenantRoute>();
        let result = Arc::new(Mutex::new(None));
        let slot = Arc::clone(&result);
        let job: Job = Box::new(move |context| {
            Box::pin(async move {
                let value = work(context).await;
                *slot.lock().expect("agent tool result lock") = Some(value);
                Ok(())
            })
        });
        extensions.insert(PendingJob(Arc::new(Mutex::new(Some(job)))));

        // A fresh context keeps the request's database transaction, but sets the panel and
        // tenant for this call alone.
        let current = LaravelContext::expect("agent resource tools");
        let mut response = current
            // tenantquery:allow fresh: This creates a request context, not a model query.
            .fresh()
            .with_locale(current.locale())
            .scope(self.router.clone().oneshot(request))
            .await
            .expect("infallible router");
        if let Some(result) = result.lock().expect("agent tool result lock").take() {
            return result;
        }
        // Middleware that failed left its error unrendered, so report the real cause.
        if let Some(PendingError(error)) = response.extensions_mut().remove::<PendingError>() {
            return Err(error);
        }
        let status = response.status();
        Err(laravel::abort(
            if status.is_client_error() || status.is_server_error() {
                status.as_u16()
            } else {
                403
            },
        ))
    }
}

/// What each tool call keeps from the request that built the tools.
#[derive(Clone)]
pub(crate) struct Requester {
    headers: HeaderMap,
    extensions: Extensions,
    origin: String,
}

impl Requester {
    pub(crate) fn new(request: &mut Request) -> Self {
        Self {
            headers: request.headers().clone(),
            origin: request.origin(),
            extensions: request.extensions_mut().clone(),
        }
    }
}

async fn run(mut request: Request) -> laravel::Result<Response> {
    let job = request
        .extensions_mut()
        .remove::<PendingJob>()
        .and_then(|job| job.0.lock().expect("agent tool job lock").take())
        .or_abort(404)?;
    let panel = CurrentPanel::settings().or_abort(403)?;
    job(Context::new(request, panel)).await?;
    Ok(Response::default())
}
