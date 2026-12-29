---
name: testing-laravel-go-apps
description: Writes straightforward, high-signal tests for Laravel for Go applications using HTTP feature tests, subsystem fakes, and direct tests for jobs, listeners, and scheduled logic. Use when adding or updating tests under tests/.
---

# Testing Laravel for Go Applications

Consult `<docs>/testing.md` (found via `.agents/skills/writing-laravel-go-apps/scripts/docs-path.sh`) and the `# Testing` section of any subsystem guide (`queues.md`, `mail.md`, `events.md`, `notifications.md`, `http-client.md`, `filesystem.md`, `ai.md`) for exact assertion methods.

## Core Testing Philosophy

- Test your application, never the framework. Assume routing, built-in validation rules, middleware plumbing, queue workers, and `schedule:run` work—do not write tests that manually invoke `schedule:run` or verify framework internals.
- Lead with straightforward HTTP feature tests. Send real requests through `client.Get`, `client.Post`, `client.Put`, `client.Patch`, `client.Delete`, and `client.PostJSON`, fake side-effect subsystems, and assert the response, database state, and dispatched work.
- Test jobs, listeners, and scheduled logic directly in their own test files. Organize scheduled tasks so the underlying job or function can be called directly in a dedicated test file rather than through the scheduler.
- Test observable behavior with the real test database (never mock the query builder) and framework fakes. Create test records inline with factories and named states (e.g., `client.Create(factories.User.State(factories.Unverified))`), and prefer real tests over throwaway verification scripts.

### Endpoint Coverage Checklist

For each endpoint you add or change, cover the applicable boundaries:

- Unauthenticated request (redirects to login for web routes; `401` for API routes).
- Unauthorized or cross-tenant request (`403`, or `404` when another tenant must not learn a record exists).
- Invalid input (assert the validation error on the expected field).
- Valid happy path (assert both the response/redirect and persisted DB state / dispatched side effects).

## 1. Feature Tests (HTTP)

Put feature tests in `tests/feature/` (`package feature_test`), organized by resource (e.g., `posts_test.go`, `published_posts_test.go`). Build the test client with `tests.New(t)` from `tests/tests.go`.

Each test gets an isolated application and (with `laraveltest.RefreshDatabase` in `tests/tests.go`) an isolated database that rolls back automatically.

```go
package feature_test

import (
	"net/url"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/mail"
	"go.laravel.com/mailtest"
	"go.laravel.com/model"
	"go.laravel.com/queuetest"

	"app/database/factories"
	"app/jobs"
	"app/mails"
	"app/models"
	"app/tests"
)

func TestUsersCanCreateAPost(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	queued := queuetest.New(client)
	emails := mailtest.New(client)

	response := client.ActingAs(&user).
		Post("/posts", url.Values{
			"title": {"Hello World"},
			"body":  {"First post body."},
		})

	client.AssertDatabaseHas("posts", db.Values{
		"user_id": user.ID,
		"title":   "Hello World",
	})

	post, err := model.Query[models.Post]().WhereEq("title", "Hello World").First(client.Context())
	if err != nil {
		t.Fatal(err)
	}

	response.AssertRedirectToRoute("posts.show", &post)

	queued.AssertPushed(func(job queuetest.Job[jobs.ProcessPost]) bool {
		return job.Job.PostID == post.ID
	})

	emails.AssertQueued(func(m mails.PostPublished, email mail.QueuedEmail) bool {
		return email.HasTo(user.Email)
	})
}
```

### Request Helpers

- Web / Inertia forms: `client.Post("/posts", url.Values{...})` (validation failures redirect back with session errors).
- JSON APIs: `client.GetJSON`, `client.PostJSON`, `client.PutJSON`, `client.PatchJSON`, `client.DeleteJSON`.
- Auth: `client.ActingAs(&user)` for session auth (chain `.WithScopes(...)` for token scopes or `.PasswordConfirmed()` for `auth.RequirePassword` routes); `.WithToken("...")` for real bearer tokens; `.TwoFactorCode()` on the response that started 2FA setup, or `auth.GenerateTwoFactorCredentials(client.Context())` with `credentials.CurrentCode(client.Context())` for 2FA login tests.
- For Inertia use `.AssertInertia("Posts/Index").AssertProp("posts", ...)`.
- You may use `client.GetRoute("posts.show", &post)` and similar methods for testing named routes, `client.Find[models.Post](id)` for a known key, and `client.Refresh(&post)` to reload an existing model in place.
- Database assertions: `client.AssertDatabaseHas`, `AssertDatabaseMissing`, `AssertDatabaseCount`, `AssertModelExists`, `AssertModelMissing`, or query the model with `client.Context()`.

## 2. Database, Factories & Seeders

- Always keep `laraveltest.RefreshDatabase` enabled in `tests/tests.go`. Every test runs in a rolled-back transaction on an isolated database copy, so never write manual table-cleanup code or create tables inside tests (define schema changes in migrations).
- Never hardcode auto-increment IDs like `1` in assertions—transaction rollbacks do not reset database sequences, so always reference the created model's actual `ID`.
- Create records inline with `client.Create(factories.User)` and `client.CreateMany(3, factories.Post.For(user))`. When several relationships match, use `For(user, "editor")`. Add a factory in `database/factories/` for each new model.
- Use `client.Seed("posts")` only when a test needs a larger fixture graph, and use `laraveltest.SeedOnce("roles")` beside `RefreshDatabase` in `tests/tests.go` when almost every test needs shared baseline reference data.

## 3. Faking Subsystems

Pass `client` to each fake's `New` before sending requests. An application holds one fake of each kind, so keep the handle returned by the first call.

| Subsystem | Fake |
| --- | --- |
| Queues | `queued := queuetest.New(client)` |
| Mail | `emails := mailtest.New(client)` |
| Notifications | `notifications := notificationtest.New(client)` |
| Events | `dispatched := eventtest.New(client)` |
| HTTP client | `http := httpclienttest.New(client)` |
| Broadcasting | `broadcasts := broadcasttest.New(client)` |
| Processes | `processes := processtest.New(client)` |
| File storage | `tests.New(t, laraveltest.FakeDisk("public"))` |
| Feature flags | `feature.Fake(client.Context(), features.NewAPI, true)` |
| AI SDK | `fake := aitest.New(client)` (or `aitest.FakeImages`, `FakeAudio`, `FakeTranscriptions`, `FakeEmbeddings`, `FakeClassification`) |

Prefer faking notifications as a whole (`notificationtest.New(client)`) rather than faking individual delivery channels like Slack or SMS separately. For custom application services, replace the field on `services.From(client.Context())` before sending requests.

## 4. Testing Jobs, Listeners, and Scheduled Code Directly

Keep job, listener, and scheduled-task tests in their own focused test files under `tests/feature/` (e.g., `process_post_job_test.go`).

### Jobs

Invoke a single job attempt directly with `client.Attempt(...)` and assert its outcome and side effects:

```go
func TestProcessingAPostPublishesIt(t *testing.T) {
	client := tests.New(t)
	post := client.Create(factories.Post)
	emails := mailtest.New(client)

	client.Attempt(jobs.ProcessPost{PostID: post.ID}).AssertSucceeded()

	updated, err := model.Find[models.Post](client.Context(), post.ID)
	if err != nil {
		t.Fatal(err)
	}
	if updated.PublishedAt == nil {
		t.Error("expected post to have published_at set")
	}

	emails.AssertNothingSent()
}
```

Available job outcome assertions: `AssertSucceeded`, `AssertReleased`, `AssertReleasedAfter`, `AssertDeleted`, `AssertFailed`, `AssertFailedWith(target)`. Pass `queuetest.Number(n)` when testing retry-dependent behavior.

### Scheduled Tasks & Domain Actions

Never invoke `schedule:run` in tests. Instead, have your schedule dispatch a job or call a plain function/service, and invoke that job (`client.Attempt(...)`) or function directly with `client.Context()` (never `context.Background()` or `t.Context()`, which don't carry the application scope).

### Time-Dependent Behavior

Use `client.Travel(25 * time.Hour)`, `client.TravelTo(...)`, `client.Freeze()`, or `client.FreezeSecond()` instead of sleeping.

## Running Tests

```sh
go test ./...
go test ./tests/feature -run TestUsersCanCreateAPost
```
