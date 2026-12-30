// Package agents adds Laravel AI SDK agents to panel pages.
package agents

import (
	"context"

	"go.laravel.com/ai"
	"go.laravel.com/schema"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

// Agent answers questions on panel pages with a Laravel AI SDK text agent.
type Agent = filament.Agent

// AgentContext lists the values users may choose to share on a page.
type AgentContext = filament.AgentContext

// ResourceTools offers tools that read, list, create and update the records of a panel's resources.
type ResourceTools = filament.ResourceTools

// View describes a view the agent may request for the user.
type View = filament.AgentView

// NewAgent uses the advisor for each turn, replacing the advisor's own tools.
func NewAgent(advisor ai.Definition[string]) *Agent { return filament.NewAgent(advisor) }

// NewAgentContext starts without any choices.
func NewAgentContext() *AgentContext { return filament.NewAgentContext() }

// TasksInbox links outstanding questions, confirmations and reviews to their tasks.
func TasksInbox() func(*filament.Context) ([]*schemas.InboxItem, error) {
	return func(ctx *filament.Context) ([]*schemas.InboxItem, error) {
		var items []*schemas.InboxItem
		err := ctx.OutstandingAgentTasks(func(id, title, assignee, name string, mine bool) {
			items = append(items, schemas.NewInboxItem("agent-task-"+id).
				Title(title).
				AssignedTo(assignee, name, mine).
				Actions(filament.NewAction("open").Label(localization.Get(ctx, "filament-panels::agent.task.inbox.open")).URL("#filament-agent-task="+id)))
		})

		return items, err
	}
}

// NewResourceTools starts without any tools.
func NewResourceTools() *ResourceTools { return filament.NewResourceTools() }

// NewView offers a live view backed by application data.
func NewView(name string) *View { return filament.NewAgentView(name) }

// NewResult offers a saved analysis supplied by the agent.
func NewResult(name string) *View { return filament.NewAgentResult(name) }

// CreateTables is the migration for the panel, tenant, participants and original page of each conversation.
// Register it after ai.CreateTables.
func CreateTables(ctx context.Context) error {
	return schema.Create(ctx, "filament_agent_conversations", func(table *schema.Blueprint) {
		table.String("id").Length(36).Primary()
		table.String("directory").Length(64)
		table.String("owner").Length(64)
		table.JSON("readers").Nullable()
		table.LongText("context")
		table.Integer("revision")
		table.BigInteger("updated_at")
		table.Index("directory", "owner", "updated_at")
	})
}
