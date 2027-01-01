use std::collections::BTreeSet;
use std::pin::pin;
use std::sync::Arc;
use std::task::{Context as TaskContext, Poll, Waker};

use laravel::OrAbort;
use laravel::config::filesystems::Filesystems;
use laravel::http::middleware::LimitBody;
use laravel::http::{IntoResponse, Json, Request, Response};
use laravel::routing::Router;
use laravel::validation::{Rule, Rules};
use serde::Serialize;
use serde_json::{Map, Value};
use url::form_urlencoded;

use super::{Host, MAX_METHOD_BODY, Panel, Settings, TenantRoute, dispatch};
#[cfg(feature = "database")]
use crate::resources::{Registration, data_routes, valid_segment};
use crate::schemas::{Node, SchemaInputs, SchemaLayout};
use crate::{Context, Page, Schema, tree};

impl Schema {
    /// Names this schema for registration as a read-only endpoint.
    #[must_use]
    pub fn name(mut self, name: impl Into<String>) -> Self {
        self.name = Some(name.into().into());
        self
    }

    /// Replaces the allowed query parameters and their Laravel validation rules.
    #[must_use]
    pub fn inputs(
        mut self,
        inputs: impl IntoIterator<Item = (impl Into<String>, impl IntoIterator<Item = Rule>)>,
    ) -> Self {
        let mut names = BTreeSet::new();
        let mut rules = Rules::new();
        for (name, field) in inputs {
            let name = name.into();
            rules = rules.field(&name, field);
            names.insert(name);
        }
        self.inputs = Some(Arc::new(SchemaInputs { names, rules }));
        self
    }

    /// Registers this schema on the application's web router, outside a panel.
    ///
    /// # Panics
    /// Panics if the name or any fixed component is invalid.
    pub fn register(self, route: &mut Router) {
        // Laravel registers routes synchronously. Static resolution never runs async callbacks.
        let page = Page::new(self.embedding_name()).content(self.clone());
        let filesystems = Filesystems::default();
        let mut validation = pin!(page.problems(&filesystems));
        let Poll::Ready(result) = validation
            .as_mut()
            .poll(&mut TaskContext::from_waker(Waker::noop()))
        else {
            panic!("static schema validation must not wait for I/O");
        };
        let problems = result.unwrap_or_else(|error| panic!("{error}"));
        assert!(
            problems.is_empty(),
            "schema \"{}\"{}",
            self.embedding_name(),
            problems.join("\n")
        );

        routes(
            route,
            "",
            &Arc::new(Panel::new("").pages([]).embeddable_schemas([self]).settings),
        );
    }

    pub(super) fn embedding_name(&self) -> &str {
        self.name
            .as_deref()
            .expect("an embeddable schema needs a name")
    }

    async fn validate_inputs(&self, request: &Request) -> laravel::Result<()> {
        let mut input = Map::new();
        for (name, value) in
            form_urlencoded::parse(request.uri().query().unwrap_or_default().as_bytes())
        {
            if !self
                .inputs
                .as_ref()
                .is_some_and(|inputs| inputs.names.contains(name.as_ref()))
                || input
                    .insert(name.into_owned(), Value::String(value.into_owned()))
                    .is_some()
            {
                return Err(laravel::abort(422));
            }
        }
        if let Some(inputs) = &self.inputs {
            inputs.rules.validate(&input).await?;
        }
        Ok(())
    }
}

impl<User, Tenant> Panel<User, Tenant> {
    /// Replaces the named schemas served under the panel's `_schemas` path.
    ///
    /// # Panics
    /// Panics for missing, invalid or duplicate names.
    #[must_use]
    pub fn embeddable_schemas(mut self, schemas: impl IntoIterator<Item = Schema>) -> Self {
        self.settings.embeddable_schemas = schemas.into_iter().collect();
        let mut names = BTreeSet::new();
        for schema in &self.settings.embeddable_schemas {
            let name = schema.embedding_name();
            assert!(
                !name.is_empty()
                    && name
                        .bytes()
                        .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'_' | b'-'))
                    && names.insert(name),
                "invalid or duplicate embeddable schema name [{name}]"
            );
        }
        self
    }
}

pub(super) fn routes(route: &mut Router, path: &str, panel: &Arc<Settings>) {
    let prefix = format!("{}/_schemas", path.trim_end_matches('/'));
    for schema in &panel.embeddable_schemas {
        let url = format!("{prefix}/{}", schema.embedding_name());
        Definition::Custom(schema.clone()).register(route, &url, panel);
    }
    #[cfg(feature = "database")]
    for resource in &panel.resources {
        assert!(
            resource.slug.split('/').all(valid_segment),
            "invalid resource slug [{}]",
            resource.slug
        );
        let url = format!("{prefix}/resources/{}", resource.route_path);
        Definition::Resource(resource.clone()).register(route, &url, panel);
    }
    // Tenant panels identify the tenant of a data request without a page continuation.
    #[cfg(feature = "database")]
    if !panel.has_tenancy() {
        data_routes(route, path, panel);
    }
}

#[derive(Clone)]
enum Definition {
    Custom(Schema),
    #[cfg(feature = "database")]
    Resource(Registration),
}

impl Definition {
    fn register(self, route: &mut Router, url: &str, panel: &Arc<Settings>) {
        let panel = Arc::clone(panel);
        let handler = move |request: Request| async move {
            #[cfg(feature = "database")]
            let mut request = request;
            #[cfg(feature = "database")]
            if panel.has_action_pages() {
                super::origin::remember_viewer(&mut request);
            }
            self.respond(&Context::new(request, panel)).await
        };
        route.get(url, handler.clone());
        route
            .post(url, handler)
            .middleware(LimitBody::bytes(MAX_METHOD_BODY));
    }

    async fn respond(self, context: &Context) -> laravel::Result<Response> {
        let request = context.request();
        let schema = match self {
            Self::Custom(schema) => {
                schema.validate_inputs(request).await?;
                schema
            }
            #[cfg(feature = "database")]
            Self::Resource(resource) => {
                if !request.authenticated().await? {
                    return Err(laravel::abort(401));
                }
                if request.uri().query().is_some_and(|query| !query.is_empty()) {
                    return Err(laravel::abort(422));
                }
                crate::resources::resolve_parents(context, &resource.ancestors, false).await?;
                resource.definition.embedded_table(context).await?
            }
        };
        if request.method() == "POST" {
            let page = Page::new("").content(schema);
            return Box::pin(dispatch(&page, context, Host::Embedded))
                .await?
                .or_abort(404);
        }

        let tree = tree::root(&schema, context).await?;
        let props = EmbeddedSchema {
            localization: crate::localization::props(),
            methods_url: request.extension::<TenantRoute>().map_or_else(
                || {
                    request
                        .uri()
                        .path_and_query()
                        .map_or("/", |path| path.as_str())
                },
                |route| &route.methods_url,
            ),
            schema: tree
                .render_all(&tree.roots, context, context.state())
                .await?,
            schema_layout: schema.layout.resolve(context).await?,
        };
        Ok(([("cache-control", "private, no-store")], Json(props)).into_response())
    }
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct EmbeddedSchema<'a> {
    localization: Value,
    methods_url: &'a str,
    schema: Vec<Node>,
    #[serde(skip_serializing_if = "SchemaLayout::is_default")]
    schema_layout: SchemaLayout,
}
