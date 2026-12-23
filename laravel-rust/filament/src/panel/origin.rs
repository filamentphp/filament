use std::path::Path;
use std::sync::Arc;

use laravel::OrAbort;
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
use tower::ServiceExt;
use tower::layer::util::Identity;

use super::{Page, Settings, TenantRoute, tenancy};
use crate::Context;

#[derive(Clone)]
pub(crate) struct Origin {
    pub(crate) slug: String,
    extensions: Extensions,
}

pub(super) fn remember(request: &mut Request, page: &Page) {
    // Preserve the recipient's guard, session and verified tenant, before adding page bindings.
    let extensions = request.extensions_mut().clone();
    request.extensions_mut().insert(Origin {
        slug: page.slug().to_owned(),
        extensions,
    });
}

impl Settings {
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

pub(crate) async fn rebind(
    context: &Context,
    page: &Page,
    record: Option<&str>,
) -> laravel::Result<Context> {
    let panel = &context.panel;
    let recipient = context.request();
    let prefix = panel.current_path(recipient).trim_end_matches('/');
    let mut slug = page.slug().to_owned();
    if slug.contains("{record}") {
        slug = slug.replace("{record}", &tenancy::segment(record.or_abort(404)?)?);
    }
    let url = format!("{prefix}/{slug}");
    let origin = recipient.origin();
    let (scheme, host) = origin.split_once("://").or_abort(404)?;
    let make_request = || {
        HttpRequest::get(&url)
            .header("host", host)
            .header("x-forwarded-proto", scheme)
            .body(Body::empty())
    };
    let router = panel.origin_router()?;
    let mut response = LaravelContext::expect("database notifications")
        .of_application()
        .scope(router.oneshot(make_request()?))
        .await
        .expect("infallible router");
    let route = response
        .extensions_mut()
        .remove::<CurrentRoute>()
        .or_abort(404)?;
    if route.param("record") != record {
        return Err(laravel::abort(404));
    }
    let mut request = Request::from_http(make_request()?);
    let extensions = request.extensions_mut();
    *extensions = recipient
        .extension::<Origin>()
        .or_abort(404)?
        .extensions
        .clone();
    extensions.remove::<OriginalUri>();
    extensions.insert(route);
    if let Some(tenant) = extensions.get_mut::<TenantRoute>() {
        tenant.methods_url = url;
    }
    Context::for_page(request, Arc::clone(panel), page).await
}
