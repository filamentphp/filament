---
name: ai-sdk
description: "Builds AI agents, tools, structured output, streaming chat, persisted conversations, embeddings, vector search, media generation, and classification with Laravel Rust's AI SDK (`laravel::ai`). Use when adding prompts, agents, tool calling, SSE/Vercel/AG-UI streams, tool approvals, RAG, images, speech, transcription, classification, or AI tests."
---

# AI SDK

Consult `<docs>/ai.md` (locate via `node .agents/skills/writing-laravel-rust-apps/scripts/docs-path.mjs`) for full provider configuration, options, events, and testing assertions.

## Setup & Providers

- `laravel::ai` is an opt-in Cargo feature. Enable `"ai"` on `laravel-rust` in `Cargo.toml` before importing `laravel::ai`, and use `laravel::ai` instead of adding third-party LLM client crates (`openai`, `anthropic`, or raw HTTP calls) when the provider or an `OpenAiCompatible` endpoint is supported.
- Configure providers in `.env` with `AI_PROVIDER`, `AI_EMBEDDINGS_PROVIDER`, `AI_CLASSIFICATION_PROVIDER`, `AI_IMAGES_PROVIDER`, `AI_AUDIO_PROVIDER`, and `AI_TRANSCRIPTION_PROVIDER`. Each capability has its own default (`laravel-cloud` for text, embeddings, and classification, `gemini` for images, and `openai` for audio and transcription). Anthropic has no embeddings endpoint, so keep `AI_EMBEDDINGS_PROVIDER` on `laravel-cloud` or set it to `openai`, `gemini`, or `ollama` when using Anthropic for text.
- Pass model tiers (`Model::Cheapest`, `Model::Balanced`, `Model::Smartest`) rather than hardcoded vendor model IDs when using failover or switching providers so each provider maps the tier to its own model.
- Register custom `OpenAiCompatible` endpoints or named `ProviderConfig::failover([...])` lists by customizing `laravel::config::ai::Ai::from_env(env)` in `src/app.rs` (`with_config`). For per-tenant or user-supplied API keys, pass runtime provider configs such as `Anthropic::with_api_key(&key)` or `OpenAi::with_api_key(&key)` to `.provider(...)` or `Agent::options()`; Laravel builds them per run and never caches tenant credentials globally.

## Choosing the Right Primitive

- One-off text or ad-hoc structured output: `ai::prompt("...")` or `ai::agent("instructions").output::<T>().prompt("...")`.
- Reusable agents (`src/ai/agents/`): `#[ai::agent(...)]` on a unit struct for static configuration, or on `impl Agent for MyAgent` when the agent carries per-invocation state or defines `instructions()`, `tools()`, `prepare_step()`, `stop_when()`, or `middleware()`.
- Classification and routing (spam checks, moderation, triage, picking from a list): prefer `ai::classify(...)`, `#[derive(ai::Choice)]` / `#[derive(ai::Classify)]`, or prelude shortcuts (`text.decide("...")`, `items.decide("...", input)`) over prompting a chat model and parsing prose.
- Media and embeddings: `ai::image(...)` / `.to_image()`, `ai::audio(...)` / `.to_audio()`, `ai::transcribe(...)` / `.to_transcription()`, and `ai::embed(...)` / `ai::embeddings(...)` / `.to_embedding()`. Offload slow media generation and bulk embedding backfills to queued jobs (`src/jobs/`) or workflows (`src/workflows/`) rather than blocking HTTP requests.

## Agents, Structured Output & Tools

- Keep reusable agents in `src/ai/agents/` and shared tools in `src/ai/tools/`, or colocate a single-agent tool in the agent's file. Declare `pub mod ai;` in `src/lib.rs` (and submodules in `mod.rs`) so Cargo compiles them.
- Bring `laravel::ai::Agent` into scope at call sites: `.prompt(...)`, `.for_user(...)`, `.resume_approvals(...)`, and `MyAgent::fake()` are trait methods on `Agent`.
- For structured output, derive `Serialize`, `Deserialize`, and `laravel::ai::Schema` on the output struct or enum. Write `///` doc comments on fields and variants to emit JSON Schema descriptions, and add `#[validate(min = ..., max = ..., min_length = ..., max_length = ..., min_items = ..., max_items = ..., pattern = ...)]` when types alone are not tight enough. Laravel retries once automatically on malformed JSON or validation failures.
- Mark tool functions with `#[ai::tool]` on an `async fn` and register them with `ai::tools![lookup_order, ai::tools::web_search()]` (or `ai::tools::agent(...)` to delegate to a sub-agent). Leading `&MyAgent` (shared reference only, because tools run concurrently), `Inject<T>`, `Section<T>`, and `ToolContext` parameters are injected automatically and omitted from the model's JSON Schema.
- Mark tools that must not overlap with `#[ai::tool(sequential)]`, and gate sensitive actions with `#[ai::tool(approve)]` or `#[ai::tool(approve = predicate)]`. Return `4xx` errors (`laravel::abort_with(404, "...")`) for recoverable errors the model should see; `5xx` and unexpected errors are reported via `laravel::report` and masked to `"The tool call failed."`.
- Pass `&input.file` (`&UploadedFile`) directly to `.attach(...)` (or use `Attachment::from_storage(...)`, `from_storage_disk(...)`, `from_bytes(...)`, `from_url(...)`, or `from_path(...)`) across prompts, embeddings, classification, images, and transcriptions.

```rust
// src/ai/agents/support_agent.rs
use laravel::ai::{self, Agent, Schema, Tools};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::models::Order;

#[derive(Debug, Clone, Serialize, Deserialize, Schema)]
pub struct SupportReply {
    #[validate(min_length = 5, max_length = 280)]
    pub summary: String,
    /// Whether a human agent should follow up.
    pub needs_escalation: bool,
}

/// Look up an order's current status.
#[ai::tool]
async fn lookup_order(
    agent: &SupportAgent,
    /// Numeric order ID to inspect.
    #[validate(min = 1)]
    order_id: u64,
) -> laravel::Result<Value> {
    let order = Order::query()
        .filter(Order::id.eq(order_id) & Order::user_id.eq(agent.user_id))
        .first_or_fail()
        .await?;

    Ok(json!({ "order_id": order.id, "status": order.status }))
}

pub struct SupportAgent {
    pub user_id: u64,
}

#[ai::agent(model = "claude-sonnet-5-5", max_steps = 6)]
impl Agent for SupportAgent {
    type Output = SupportReply;

    fn instructions(&self) -> String {
        "Answer customer order questions concisely using the order lookup tool.".into()
    }

    fn tools(&self) -> Tools<Self> {
        ai::tools![lookup_order]
    }
}
```

## Streaming, Conversations & Tool Approvals

- Both `ai::Response<T>` and `ai::Stream<T>` implement `IntoResponse`. Return `.prompt(...).await` for a complete response (`200` text or JSON, or `202` JSON when paused for approval), or `.prompt(...).stream()` for SSE (`stream_start`, `text_delta`, `tool_call`, `tool_result`, `step_finish`, `stream_end`). Chain `.vercel()` for Vercel AI SDK (`useChat`), `.ag_ui()` for AG-UI clients, or `.broadcast(Channel::private(...))` to stream from a queued job over WebSockets.
- Persist multi-turn chat history by adding a migration containing `laravel::ai::tables!();` (do not hand-write `agent_conversations` or `agent_conversation_messages`). Scope turns with `.for_user(&user)` and continue them with `.for_user(&user).resume(&conversation_id)`; Laravel enforces ownership automatically and aborts with `404` on cross-user access. Schedule `ai::prune_conversations(30.days())` to clean up old threads.
- When an approval-gated tool triggers, `response.is_awaiting_approval()` is `true` and `response.pending_approvals` lists each pending call. Resume persisted conversations with `.for_user(&user).resume(&conversation_id).approvals(decisions)`, or stateless runs with `.resume_approvals(paused.messages, decisions)`. For human approvals that can wait hours or days, pair `resume_approvals` with a durable `laravel::workflow` (`run.wait_for::<Decisions>(token)`).
- In long tool-calling loops, use `prepare_step` with `ai::prune_messages(...)` and `stop_when` (`Stop::after_steps`, `Stop::on_token_budget`) to cap context size and cost without deleting persisted conversation rows.

## Embeddings & Vector Search

- In PostgreSQL migrations, enable `pgvector` with `tx.schema().ensure_vector_extension().await?` before adding `table.vector("embedding", 1536).index()` (match the embedding model's dimensions; MariaDB 11.7+ supports vectors without an extension). Declare the column as `pub embedding: laravel::db::Vector` on the model.
- Query by similarity with `Document::query().similar_to(Document::embedding, query_text, 0.4)`; Laravel embeds and caches string queries automatically. Chain `.for_document()` when indexing and `.for_query()` when searching, and enable `AI_EMBEDDINGS_CACHE=true` (or `.cache()`) to avoid re-embedding identical inputs.
- For agent RAG over a model table, use `ai::tools::similarity_search(Document::embedding).query(|q| ...)` (which strips the vector column automatically) instead of writing a custom SQL search tool.

## Testing AI Features

- Never hit live AI providers in tests. Bind every fake handle to a named variable (`let fake = ...;`, never `let _ = ...`, which drops the guard immediately) and chain `.prevent_stray_prompts()` (or the matching `.prevent_stray_*()` guard).
- Use `MyAgent::fake()` for a single agent or `ai::fake()` across multiple agents and `ai::prompt`. Use `.reply(...)` or `.reply_with(...)` for single-step replies, and `.script([...])` with `Reply::call(...)` plus `Reply::text(...)` or `Reply::output(...)` to run your real `#[ai::tool]` functions inside the step loop.
- Fake non-agent capabilities with `ai::fake_images()`, `ai::fake_audio()`, `ai::fake_transcriptions()`, `ai::fake_embeddings()`, and `ai::fake_classification()`. Because `#[ai::tool]` leaves the underlying `async fn` intact, you can also call tool functions directly in unit tests.

```rust
use app::ai::agents::{SupportAgent, SupportReply};
use app::models::{Order, User};
use laravel::ai::{Agent, Reply};
use laravel::testing::prelude::*;
use serde_json::json;

#[laravel::test]
async fn support_agent_looks_up_the_users_order(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let order = Order::factory().for_(Order::user, &user).create().await?;

    let fake = SupportAgent::fake()
        .script([
            Reply::call("lookup_order", json!({ "order_id": order.id })),
            Reply::output(SupportReply {
                summary: format!("Order #{} is out for delivery.", order.id),
                needs_escalation: false,
            }),
        ])
        .prevent_stray_prompts();

    app.post("/support/ask")
        .acting_as(&user)
        .json(json!({ "question": format!("Where is order #{}?", order.id) }))
        .await
        .assert_ok();

    fake.assert_prompted(|prompt| prompt.text().contains(&order.id.to_string()));
    fake.assert_tool_called("lookup_order");

    Ok(())
}
```
