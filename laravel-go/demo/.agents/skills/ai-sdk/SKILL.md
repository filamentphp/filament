---
name: ai-sdk
description: "Builds AI agents, tools, structured output, streaming chat, persisted conversations, embeddings, vector search, media generation, and classification with Laravel for Go's AI SDK (`go.laravel.com/ai`). Use when adding prompts, agents, tool calling, SSE/Vercel/AG-UI streams, tool approvals, RAG, images, speech, transcription, classification, or AI tests."
---

# AI SDK

Consult `<docs>/ai.md` (locate via `.agents/skills/writing-laravel-go-apps/scripts/docs-path.sh`) for full provider configuration, options, events, and testing assertions.

## Setup & Providers

- `go.laravel.com/ai` is built into `go.laravel.com`. Use `go.laravel.com/ai` instead of adding third-party LLM client modules (`openai-go`, `anthropic-sdk-go`, or raw HTTP calls) when the provider or an `ai.OpenAICompatible` endpoint is supported.
- Configure providers in `.env` with `AI_PROVIDER`, `AI_EMBEDDINGS_PROVIDER`, `AI_CLASSIFICATION_PROVIDER`, `AI_IMAGES_PROVIDER`, `AI_AUDIO_PROVIDER`, and `AI_TRANSCRIPTION_PROVIDER`. Each capability has its own default (`laravel-cloud` for text, embeddings, and classification, `gemini` for images, and `openai` for audio and transcription). Anthropic has no embeddings endpoint, so keep `AI_EMBEDDINGS_PROVIDER` on `laravel-cloud` or set it to `openai`, `gemini`, or `ollama` when using Anthropic for text.
- Pass model tiers (`ai.Cheapest`, `ai.Balanced`, `ai.Smartest`) rather than hardcoded vendor model IDs when using failover or switching providers so each provider maps the tier to its own model.
- Register custom providers or factories in `bootstrap/app.go` with `laravel.Options.AIProviders` / `AIDrivers` (or pass `ai.OpenAICompatible(baseURL, apiKey)` / `ai.Failover(...)`). For per-tenant or user-supplied API keys, pass runtime targets such as `ai.Anthropic(key)`, `ai.OpenAI(key)`, `ai.Gemini(key)`, or `ai.LaravelCloud(key)` to `.Provider(...)`; Laravel builds them per run and never caches tenant credentials globally. Note that the Laravel Cloud Model Gateway does not fetch remote URLs (`ai.FromURL`) or run provider-hosted tools (`ai.WebSearch`, `ai.WebFetch`, `ai.CodeExecution`, `ai.FileSearch`).

## Choosing the Right Primitive

- One-off text or ad-hoc structured output: `ai.Prompt("...")` or `ai.Structured[T]("...")` (or `ai.Prompt("...").Output[T]()`).
- Reusable agents (`agents/`): `ai.Agent("name")` or `ai.AgentOf[T]("name")` to build an immutable `ai.Definition[T]` with `.Instructions(...)`, `.Model(...)`, `.Tools(...)`, `.PrepareStep(...)`, `.StopWhen(...)`, and `.Use(...)`.
- Classification and routing (spam checks, moderation, triage, picking from a list): prefer `ai.Classify(...)`, `ai.Decide(ctx, question, text)`, `ai.ChooseFrom(items, question, input, keyFn)`, or `ai.ClassifyAs[T](...)` over prompting a chat model and parsing prose.
- Media and embeddings: `ai.Image(...)`, `ai.Audio(...)`, `ai.Transcribe(...)` / `ai.TranscribeUpload(...)`, and `ai.Embed(...)` / `ai.Embeddings(...)`. Offload slow media generation and bulk embedding backfills to queued jobs (`jobs/`) or workflows (`workflows/`) rather than blocking HTTP requests.

## Agents, Structured Output & Tools

- Keep reusable agents in `agents/` alongside `handlers/` and `models/`, colocating single-agent tools in the agent's file or placing shared tools in `tools/`.
- Pass `r` from handlers (or any `context.Context` carrying the application scope) into `.Run(r)` and `.Stream(r)`, never `context.Background()`.
- For structured output, use `ai.AgentOf[T]` or `.Output[T]()`. Add `json` tags on decoded structs (`encoding/json/v2` uses exact field matching), `description:"..."` tags for JSON Schema descriptions, and `ai:"min=...,max=...,min_len=...,max_len=...,min_items=...,max_items=...,enum=a|b|c,pattern=..."` tags when types alone are not tight enough. Laravel retries once automatically on malformed JSON or validation failures.
- Define typed tools with `ai.Function[In, Out](name, description, fn)` (which returns `ai.FunctionTool[In]`), runtime-schema tools with `ai.Dynamic(...)`, client-side tools with `ai.Client(...)`, sub-agent tools with `ai.AgentTool(...)`, and hosted tools with `ai.WebSearch(...)`, `ai.WebFetch(...)`, `ai.CodeExecution()`, and `ai.FileSearch(...)`. All satisfy the sealed `ai.Tool` interface and pass directly into `.Tools(...)`.
- Tool handlers receive the active `context.Context`, so `services.From(ctx)`, `db` / `model` queries (including open transactions), `cache`, `models.CurrentUser(ctx)`, and `ai.Progress(ctx, data)` work directly inside tools.
- Tools execute sequentially by default (`ToolConcurrency(1)`); opt into parallel execution for independent read-only tools with `.ToolConcurrency(n)`. Gate sensitive actions with `.NeedsApproval()` or typed `.NeedsApprovalWhen(func(ctx context.Context, in In) (bool, error))` on `FunctionTool[In]` (or `func(ctx context.Context, call ai.ToolCall) (bool, error)` on `DynamicTool`). When a tool returns an error or panics, Laravel catches it, dispatches `ai.ToolFailed`, and returns an error `ai.ToolResult` to the model so it can recover. Return user-safe messages from tool errors rather than leaking internal details.
- Pass `*web.Upload` values with `ai.FromUpload(upload)` (or `ai.EmbedUpload`, `ai.ClassifyUpload`, `ai.TranscribeUpload`, and `img.Upload(upload)`), or attach files with `ai.FromStorage(...)`, `ai.FromStorageDisk(...)`, `ai.FromBytes(...)`, `ai.FromURL(...)`, or `ai.FromPath(...)`.

```go
// agents/support.go
package agents

import (
	"context"
	"errors"

	"go.laravel.com/ai"
	"go.laravel.com/model"

	"app/models"
)

type SupportReply struct {
	Summary         string `json:"summary" ai:"min_len=5,max_len=280"`
	NeedsEscalation bool   `json:"needs_escalation" description:"Whether a human agent should follow up."`
}

type LookupOrderInput struct {
	OrderID int64 `json:"order_id" description:"Numeric order ID to inspect." ai:"min=1"`
}

var LookupOrder = ai.Function("lookup_order", "Look up an order's current status.",
	func(ctx context.Context, in LookupOrderInput) (map[string]any, error) {
		user := models.CurrentUser(ctx)
		if user == nil {
			return nil, errors.New("authentication required")
		}

		order, err := model.Query[models.Order]().
			WhereEq("id", in.OrderID).
			WhereEq("user_id", user.ID).
			First(ctx)
		if err != nil {
			return nil, errors.New("order not found")
		}

		return map[string]any{
			"order_id": order.ID,
			"status":   order.Status,
		}, nil
	},
)

var SupportAgent = ai.AgentOf[SupportReply]("support").
	Model(ai.Balanced).
	MaxSteps(6).
	Instructions("Answer customer order questions concisely using the order lookup tool.").
	Tools(LookupOrder)
```

## Streaming, Conversations & Tool Approvals

- Both `*ai.Response[T]` and `*ai.Stream[T]` produce a `*web.Response` via `.Response()`. Return `res.Response()` for a complete response (`200` text or JSON, or `202` JSON when paused for approval), or `stream.Response()` for Laravel SSE (`stream_start`, `text_delta`, `tool_call`, `tool_result`, `step_finish`, `stream_end`). Use `stream.Vercel()` for Vercel AI SDK (`useChat`), `stream.AGUI()` for AG-UI clients, or `stream.Broadcast(ctx, ch)` to stream from a queued job over WebSockets.
- Persist multi-turn chat history by registering `ai.CreateTables` in `database/migrations/migrations.go` (do not hand-write `agent_conversations` or `agent_conversation_messages`). Scope turns with `.ForUser(ai.OwnerFromContext(r))` and continue them with `.Continue(conversationID, owner)` (or `.Conversation(id, owner)` to start or continue in one call). Laravel persists messages per step, loads the most recent 100 messages by default (override with `.MaxConversationMessages(n)`), and returns `*ai.ConversationNotFoundError` (`404`) on cross-user access. Schedule `ai.PruneConversations(ctx, 30*24*time.Hour)` to clean up old threads.
- When an approval-gated tool triggers, `res.AwaitingApproval()` is `true` and `res.PendingApprovals` lists each pending call. Resume persisted conversations with `agent.Resume(conversationID, decisions, owner)` or stateless runs with `agent.ContinueWith(paused.ApprovalToken, decisions)` using `ai.Approve`, `ai.ApproveWith`, `ai.Deny`, or `ai.AlwaysApprove`. For human approvals that can wait hours or days, pair `ApprovalToken` / `ContinueWith` with a durable `workflow.Run` (`run.WaitFor(...)` with a `workflow.Token[ai.Decisions]`).
- In long tool-calling loops, use `.PrepareStep(...)` with `ai.PruneMessages(...)`, `.StopWhen(...)` (`ai.StepCountIs`, `ai.TokenBudgetExceeds`), and `.CacheInstructions(true)` / `.CacheToolDefinitions(true)` to cap context size and cost without deleting persisted conversation rows.

## Embeddings & Vector Search

- In PostgreSQL migrations, enable `pgvector` with `schema.EnsureVectorExtension(ctx)` before adding `table.Vector("embedding", 1536).Index()` (match the embedding model's dimensions; PostgreSQL HNSW indexes support at most 2,000 dimensions; MariaDB 11.7+ supports vectors without an extension). Declare the column as `ai.Embedding` (or `db.Vector`) on the model.
- Wrap plain text in `db.Embed(text)` on inserts and updates and pass plain strings directly to `WhereVectorSimilarTo("embedding", queryText, 0.4)` or `OrderByVectorDistance("embedding", queryText)` on `db.Query` or `model.Query[T]()`; Laravel embeds and caches string queries automatically. Chain `.ForDocument()` when indexing and `.ForQuery()` when searching, and enable `AI_EMBEDDINGS_CACHE=true` (or `.Cache()`) to avoid re-embedding identical inputs.
- Semantic search (`search.Query[T](...).Semantic()`) uses the AI SDK automatically with `AI_EMBEDDINGS_PROVIDER` and each model's `SearchEmbeddingDimensions()`. No `SearchEmbedder` setup in `bootstrap/app.go` is needed unless overriding the default embedder.
- For agent RAG over a database table, pass `ai.SimilaritySearch[models.Document]("documents", "embedding").Query(...)` directly into `.Tools(...)` (it satisfies `ai.Tool` and strips the vector column automatically) instead of writing a custom SQL search tool.

## Testing AI Features

- Never hit live AI providers in tests. Install `fake := aitest.New(client).PreventStrayPrompts()` (or the matching `aitest.Fake*` handle with `.PreventStray()`) before sending requests, and keep the returned handle for assertions.
- Queue single-step replies or multi-step tool runs with `fake.Respond(...)`, `aitest.ForAgent(fake, agent, ...)`, or `fake.ForProvider(...)` using `aitest.Call(...)`, `aitest.Text(...)`, and `aitest.Structured(...)` so your real Go tool handlers execute inside the step loop. Assert with `fake.AssertPrompted(...)`, `fake.AssertPromptedText(...)`, `fake.AssertPromptedCount(...)`, `fake.AssertToolCalled(...)`, and `fake.AssertAgentToolCalled(...)`.
- Fake non-agent capabilities with `aitest.FakeImages(client)`, `aitest.FakeAudio(client)`, `aitest.FakeTranscriptions(client)`, `aitest.FakeEmbeddings(client)` (plus `aitest.FakeEmbedding(dims)` / `aitest.FakeEmbeddingFor(seed, dims)` for seeding vectors), and `aitest.FakeClassification(client)`.

```go
package feature_test

import (
	"fmt"
	"testing"

	"go.laravel.com/aitest"

	"app/agents"
	"app/database/factories"
	"app/tests"
)

func TestSupportAgentLooksUpTheUsersOrder(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	order := client.Create(factories.Order.For(user))

	fake := aitest.New(client).PreventStrayPrompts()
	aitest.ForAgent(fake, agents.SupportAgent,
		aitest.Call("lookup_order", map[string]any{"order_id": order.ID}),
		aitest.Structured(agents.SupportReply{
			Summary:         fmt.Sprintf("Order #%d is out for delivery.", order.ID),
			NeedsEscalation: false,
		}),
	)

	client.ActingAs(&user).
		PostJSON("/support/ask", map[string]any{
			"question": fmt.Sprintf("Where is order #%d?", order.ID),
		}).
		AssertOK()

	fake.AssertPromptedText(fmt.Sprintf("%d", order.ID))
	fake.AssertToolCalled("lookup_order")
}
```
