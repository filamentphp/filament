use std::any::Any;
use std::collections::BTreeSet;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::ai::{self, ToolOutput};
use laravel::http::Request;
use laravel::model::Model;
use serde_json::Value;

use crate::Context;
use crate::panel::agent_tools::{Requester, ToolPanel};
use crate::panel::json_api::error_document;
use crate::props::Prop;
use crate::resources::{ToolOperation, ToolSpec, valid_segment};
use crate::subject::Instance;

/// The resources whose records an agent may read, list, create or update, with tools named
/// after each resource's slug, such as `orders_read` and `orders_list`.
///
/// ```no_run
/// use filament::agents::ResourceTools;
///
/// ResourceTools::new()
///     .resource("orders", ["read", "list", "create", "update"])
///     .resource("customers", ["read", "list"]);
/// ```
#[derive(Clone, Debug, Default)]
pub struct ResourceTools {
    resources: Vec<(String, Vec<ToolOperation>)>,
}

impl ResourceTools {
    /// Starts without tools.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }

    /// Offers the `read`, `list`, `create` and `update` tools of the resource with this slug,
    /// replacing an earlier call for the same slug.
    ///
    /// # Panics
    /// Panics for an invalid slug, or an unknown or repeated operation.
    #[must_use]
    pub fn resource(
        mut self,
        slug: impl Into<String>,
        operations: impl IntoIterator<Item = impl AsRef<str>>,
    ) -> Self {
        let slug = slug.into();
        assert!(
            valid_segment(&slug),
            "invalid agent tool resource slug [{slug}]"
        );
        let mut parsed = Vec::new();
        for operation in operations {
            let name = operation.as_ref();
            let operation = ToolOperation::parse(name).unwrap_or_else(|| {
                panic!(
                    "agent resource tools are `read`, `list`, `create` and `update`, not [{name}]"
                )
            });
            assert!(
                !parsed.contains(&operation),
                "repeated agent tool operation [{name}] on [{slug}]"
            );
            parsed.push(operation);
        }
        match self
            .resources
            .iter_mut()
            .find(|(existing, _)| *existing == slug)
        {
            Some((_, operations)) => *operations = parsed,
            None => self.resources.push((slug, parsed)),
        }
        self
    }

    /// Returns the tools that the request's user may use in a panel, for a Laravel AI SDK agent
    /// outside the panel's pages. Pass the panel ID, or the panel ID and tenant for a panel with
    /// tenancy, such as `("app", &team)`.
    ///
    /// Each tool call checks the panel's access, email verification and tenant again and runs
    /// the panel's `middleware()`, but not its `api_middleware()`.
    ///
    /// # Errors
    /// Fails when the user may not access the panel or tenant, when the panel isn't registered
    /// or its tenancy doesn't match the target, or for a resource that can't offer the tools.
    pub async fn tools<A: 'static>(
        &self,
        request: &mut Request,
        panel: impl Into<PanelScope>,
    ) -> laravel::Result<ai::Tools<A>> {
        let PanelScope { panel, tenant } = panel.into();
        // tenantquery:allow find: This looks up a registered panel, not a model record.
        let panel = ToolPanel::find(&panel).await?;
        let id = &panel.settings.id;
        match (panel.settings.has_tenancy(), &tenant) {
            (true, None) => {
                return Err(laravel::Error::msg(format!(
                    "pass the tenant for panel [{id}]"
                )));
            }
            (false, Some(_)) => {
                return Err(laravel::Error::msg(format!(
                    "panel [{id}] doesn't have tenancy"
                )));
            }
            _ => {}
        }
        let requester = Requester::new(request);
        let resources = self.clone();
        let offered = panel
            .run(&requester, tenant.as_deref(), move |context| {
                Box::pin(async move { resources.resolve(&context).await })
            })
            .await?;
        let scope = Arc::new((panel, requester, tenant));
        let mut tools = ai::Tools::new();
        for (slug, spec) in offered {
            let scope = Arc::clone(&scope);
            let tool = Arc::new((slug, spec.clone()));
            tools.push(ai::Tool::dynamic(
                spec.name,
                spec.description,
                spec.parameters,
                move |_, arguments| {
                    let scope = Arc::clone(&scope);
                    let tool = Arc::clone(&tool);
                    async move {
                        let (panel, requester, tenant) = &*scope;
                        let write = tool.1.operation.makes_changes();
                        let call = Arc::clone(&tool);
                        let result = panel
                            .run(requester, tenant.as_deref(), move |context| {
                                Box::pin(async move {
                                    call_tool(&context, &call.0, &call.1, arguments).await
                                })
                            })
                            .await;
                        output(result, write)
                    }
                },
            ));
        }
        Ok(tools)
    }

    /// The tools the current user may use on the context's panel, each with its resource slug.
    pub(crate) async fn resolve(
        &self,
        context: &Context,
    ) -> laravel::Result<Vec<(String, ToolSpec)>> {
        let mut tools: Vec<(String, ToolSpec)> = Vec::new();
        let mut names = BTreeSet::new();
        for (slug, operations) in &self.resources {
            let resource = context
                .panel
                .resources
                .iter()
                .find(|resource| resource.slug == *slug)
                .ok_or_else(|| {
                    laravel::Error::msg(format!(
                        "no resource [{slug}] in panel [{}] for agent tools",
                        context.panel.id
                    ))
                })?;
            // Names must be unique even among tools this caller can't use.
            for (name, spec) in resource.definition.agent_tools(context, operations).await? {
                if !names.insert(name.clone()) {
                    return Err(laravel::Error::msg(format!(
                        "the agent tool name [{name}] is already in use"
                    )));
                }
                if let Some(spec) = spec {
                    tools.push((slug.clone(), spec));
                }
            }
        }
        Ok(tools)
    }

    /// The slugs and operation names, for inspection.
    pub(crate) fn operations(&self) -> impl Iterator<Item = (&str, &'static str)> {
        self.resources.iter().flat_map(|(slug, operations)| {
            operations
                .iter()
                .map(move |operation| (slug.as_str(), operation.as_str()))
        })
    }

    pub(crate) fn is_empty(&self) -> bool {
        self.resources.is_empty()
    }
}

impl From<ResourceTools> for Prop<ResourceTools> {
    fn from(tools: ResourceTools) -> Self {
        Self::fixed(tools)
    }
}

/// A panel ID, or a `(panel_id, &tenant)` pair, whose resource tools an agent uses outside the
/// panel's pages.
#[derive(Clone, Debug)]
pub struct PanelScope {
    panel: String,
    tenant: Option<Instance>,
}

impl From<&str> for PanelScope {
    fn from(panel: &str) -> Self {
        Self {
            panel: panel.to_owned(),
            tenant: None,
        }
    }
}

impl<T: Model> From<(&str, &T)> for PanelScope {
    fn from((panel, tenant): (&str, &T)) -> Self {
        Self {
            panel: panel.to_owned(),
            tenant: Some(Arc::new(tenant.clone()) as Arc<dyn Any + Send + Sync>),
        }
    }
}

/// An SDK tool that runs a resource tool in the context it was offered in, such as the
/// original page of a conversation.
pub(super) fn page_tool<A: 'static>(
    context: &Context,
    slug: String,
    spec: ToolSpec,
) -> ai::Tool<A> {
    // Without the page's subject or state, as an API read sees the request.
    let context = context.for_filters();
    let write = spec.operation.makes_changes();
    let tool = Arc::new((slug, spec.clone()));
    ai::Tool::dynamic(
        spec.name,
        spec.description,
        spec.parameters,
        move |_, arguments| {
            let context = context.clone();
            let tool = Arc::clone(&tool);
            async move {
                output(
                    call_tool(&context, &tool.0, &tool.1, arguments).await,
                    write,
                )
            }
        },
    )
}

async fn call_tool(
    context: &Context,
    slug: &str,
    tool: &ToolSpec,
    arguments: Value,
) -> laravel::Result<Value> {
    let resource = context
        .panel
        .resources
        .iter()
        .find(|resource| resource.slug == slug)
        .or_abort(404)?;
    resource
        .definition
        .call_agent_tool(context, tool, arguments)
        .await
}

/// The tool's JSON:API document, including the error document for a failed call. As the API
/// renders errors, a server error is reported, and the model sees only the generic document,
/// with an `unknown` outcome for a write.
fn output(result: laravel::Result<Value>, write: bool) -> laravel::Result<ToolOutput> {
    let document = match result {
        Ok(document) => document,
        Err(error) => {
            let document = error_document(&error, write);
            if !error.status().is_client_error() {
                laravel::report(error);
            }
            document
        }
    };
    Ok(ToolOutput::text(serde_json::to_string(&document)?))
}
