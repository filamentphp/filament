//! A Laravel AI SDK agent that uses resource tools outside panel pages, from a test route.

use filament::agents::{PanelScope, ResourceTools};
use laravel::ai::{self, Agent as LaravelAgent, Reply, Tools};
use laravel::http::{IntoResponse, Json, Request, Response};
use serde_json::{Map, Value, json};

#[derive(Clone)]
pub struct Assistant(Tools<Assistant>);

#[ai::agent]
impl LaravelAgent for Assistant {
    fn instructions(&self) -> String {
        "Help with the records.".to_owned()
    }

    fn tools(&self) -> Tools<Self> {
        self.0.clone()
    }
}

/// Builds the tools of the request's `resources` for the panel, and has the agent call `tool`
/// with `arguments` when the request names one. Responds with the definitions of the tools and
/// the JSON:API document the call returned.
pub async fn handle(request: Request, panel: impl Into<PanelScope>) -> laravel::Result<Response> {
    handle_with(request, panel, || {}).await
}

/// Like [`handle`], running `before_call` between building the tools and calling one.
pub async fn handle_with(
    mut request: Request,
    panel: impl Into<PanelScope>,
    before_call: impl FnOnce() + Send,
) -> laravel::Result<Response> {
    request.load_input().await?;
    let input: Map<String, Value> = request.parse()?;
    let mut resources = ResourceTools::new();
    for (slug, operations) in input["resources"].as_object().expect("resources") {
        let operations = operations.as_array().expect("operations");
        resources = resources.resource(
            slug,
            operations
                .iter()
                .map(|operation| operation.as_str().expect("operation")),
        );
    }
    let tools = resources.tools::<Assistant>(&mut request, panel).await?;
    let definitions: Vec<Value> = tools
        .as_slice()
        .iter()
        .map(|tool| json!(tool.definition()))
        .collect();
    let mut result = Value::Null;
    if let Some(tool) = input.get("tool").and_then(Value::as_str) {
        before_call();
        let _fake = ai::fake().prevent_stray_prompts().script::<Assistant>([
            Reply::call(tool, input.get("arguments").cloned().unwrap_or(json!({}))),
            Reply::text("Done"),
        ]);
        let response = Assistant(tools).prompt("Use the tool.").await?;
        let output = response
            .messages
            .iter()
            .flat_map(ai::Message::tool_results_iter)
            .next()
            .expect("a tool result")
            .output
            .as_text();
        result = serde_json::from_str(&output).unwrap_or(Value::String(output));
    }
    Ok(Json(json!({"tools":definitions, "result":result})).into_response())
}
