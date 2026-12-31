// Package agents adds Laravel AI SDK agents to panel pages.
package agents

import (
	"context"
	"fmt"

	"go.laravel.com/ai"
	"go.laravel.com/schema"
	"go.laravel.com/urls"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/internal/inbox"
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

// TasksInbox lists outstanding questions, confirmations and reviews, which their
// assignee may answer and their requester may confirm, decline or resume from the inbox.
func TasksInbox() func(*filament.Context) ([]*schemas.InboxItem, error) {
	return func(ctx *filament.Context) ([]*schemas.InboxItem, error) {
		var items []*schemas.InboxItem
		err := ctx.OutstandingAgentTasks(func(task inbox.Task) {
			inboxURL := urls.To(ctx, ctx.Request().URL.EscapedPath())
			var buttons []*filament.Action
			if task.CanAnswer {
				buttons = append(buttons, filament.NewAction("answer").
					Label(localization.Get(ctx, "filament-panels::agent.task.inbox.answer")).
					Modal(schemas.NewModal().
						Heading(task.Title).
						SubmitActionLabel(localization.Get(ctx, "filament-panels::agent.task.send_answer"))).
					Schema([]filament.Component{forms.NewTextarea("answer").
						Label(localization.Get(ctx, "filament-panels::agent.task.answer")).
						Required(true).
						MaxLength(8000)}).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]any) (any, error) {
						answer, _ := data["answer"].(string)

						return nil, task.Respond(ctx, "answer", answer)
					})).
					SuccessRedirectURL(inboxURL))
			}
			for _, method := range task.Methods {
				label := localization.Get(ctx, "filament-panels::agent.task."+method)
				modal := schemas.NewModal().Heading(task.Heading).SubmitActionLabel(label)
				if task.Description != "" {
					modal.Description(task.Description)
				}
				color := filament.ColorPrimary
				if method == "decline" {
					color = filament.ColorGray
				}
				button := filament.NewAction(method).Label(label).Color(color).Modal(modal).RequiresConfirmation(true)
				if len(task.Input) > 0 {
					entries := make([]filament.Component, 0, len(task.Input))
					for _, entry := range task.Input {
						entries = append(entries, infolists.NewTextEntry(entry.Name).Label(entry.Label).State(entry.Value))
					}
					button.Schema(entries)
				}
				buttons = append(buttons, button.
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ map[string]any) (any, error) {
						return nil, task.Respond(ctx, method, "")
					})).
					SuccessRedirectURL(inboxURL))
			}
			buttons = append(buttons, filament.NewAction("open").
				Label(localization.Get(ctx, "filament-panels::agent.task.inbox.open")).
				Color(filament.ColorGray).
				URL("#filament-agent-task="+task.ID))
			// The revision identifies the question or confirmation the user saw, so an item that changed since is refused.
			items = append(items, schemas.NewInboxItem(fmt.Sprintf("agent-task-%s-%d", task.ID, task.Revision)).
				Title(task.Title).
				AssignedTo(task.Assignee, task.AssigneeName, task.Mine).
				Actions(buttons...))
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
