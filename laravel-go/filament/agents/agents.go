// Package agents adds Laravel AI SDK agents to panel pages.
package agents

import (
	"context"

	"go.laravel.com/ai"
	"go.laravel.com/schema"

	"github.com/filamentphp/filament-laravel-go"
)

// Agent answers questions on panel pages with a Laravel AI SDK text agent.
type Agent = filament.Agent

// AgentContext lists the values users may choose to share on a page.
type AgentContext = filament.AgentContext

// View describes a view the agent may request for the user.
type View = filament.AgentView

// NewAgent uses the advisor for each turn, replacing the advisor's own tools.
func NewAgent(advisor ai.Definition[string]) *Agent { return filament.NewAgent(advisor) }

// NewAgentContext starts without any choices.
func NewAgentContext() *AgentContext { return filament.NewAgentContext() }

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
