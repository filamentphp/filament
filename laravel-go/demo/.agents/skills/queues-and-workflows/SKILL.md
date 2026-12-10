---
name: queues-and-workflows
description: Builds queued jobs, durable workflows, events, listeners, scheduled tasks, and background work in Laravel for Go. Use when adding jobs, workflows, events, listeners, or scheduled tasks.
---

# Queues, Workflows, Events & Scheduling

Consult the installed framework docs (locate via `.agents/skills/writing-laravel-go-apps/scripts/docs-path.sh`) for full details: `queues.md`, `workflows.md`, `events.md`, `scheduling.md`, and `tasks.md`.

## Choosing the Right Primitive

- Use a queued job (`jobs/`) for work that should run off the request goroutine with retries and durability (sending webhooks, processing uploads, generating exports).
- Use a workflow (`workflows/`) for long-running multi-step processes that span hours or days, sleep between steps, or pause waiting for external callbacks/webhooks.
- Use events (`events/`) and listeners (`listeners/`) to decouple side effects from a primary action (e.g., `OrderPlaced` triggering receipt email and audit logging).
- Use `r.Background(...)` or `tasks.md` for lightweight in-process background work that does not need crash durability or retries.

## Critical Footguns & Conventions

- Laravel for Go does not auto-discover files—every job must be listed in `jobs.All`, every workflow in `workflows.All` (and wired into `bootstrap.Options`), every listener in `listeners.All`, and every command in `commands.All`. Forgetting to register a listener silently does nothing.
- Generate jobs with `laravel make:job ProcessPodcast` (which adds the job to `jobs.All`). A job is a struct with exported data fields and a `Handle(ctx context.Context) error` method.
- Tag model fields on a job with `queue:"model"` to store only the model's ID and re-fetch fresh data when the worker runs; otherwise carry plain JSON-serializable values or IDs (never database connections or `*web.Request`).
- New applications already create the queue tables with `queue.CreateTables`. When using database-backed workflows, register `workflow.CreateTables` in `database/migrations/migrations.go` (new applications do not include workflow tables by default).
- In workflows, keep `Handle(run *workflow.Run) error` deterministic across replays: wrap every side effect or non-deterministic read inside `run.Do` / `run.Step` and suspend with `run.Sleep(...)` or waits—never block a worker goroutine with `time.Sleep`.
- Keep scheduled callbacks in `commands/schedule.go` thin: dispatch a job or call an action function so the underlying logic can be tested directly with `client.Attempt` or `client.Context()` without running `schedule:run`.
- Remember that tests route all jobs to the `sync` connection by default unless faked with `queued := queuetest.New(client)`.

```go
// jobs/process_podcast.go
package jobs

import (
	"context"

	"go.laravel.com/model"

	"app/actions"
	"app/models"
)

type ProcessPodcast struct {
	PodcastID int64
}

func (j ProcessPodcast) Handle(ctx context.Context) error {
	podcast, err := model.Find[models.Podcast](ctx, j.PodcastID)
	if err != nil {
		return err
	}

	return actions.ProcessPodcast(ctx, &podcast)
}
```
