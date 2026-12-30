package actions

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/urls"
)

var approvalInboxDecisions = []struct {
	name, key string
	color     filament.Color
}{
	{"approve", "approve", filament.ColorSuccess},
	{"requestChanges", "request_changes", filament.ColorGray},
	{"reject", "reject", filament.ColorDanger},
}

// ApprovalsInbox lists the pending requests for the resource's actions that the
// current user may decide or view, as inbox items assigned to reviewers.
func ApprovalsInbox[T any](resource *filament.Resource[T]) func(*filament.Context) ([]*schemas.InboxItem, error) {
	approvals := filament.ApprovalsForRecord(resource)

	return func(ctx *filament.Context) ([]*schemas.InboxItem, error) {
		requests, err := approvals.PendingInboxItems(ctx)
		if err != nil || len(requests) == 0 {
			return nil, err
		}
		inboxURL := urls.To(ctx, ctx.Request().URL.EscapedPath())
		items := make([]*schemas.InboxItem, 0, len(requests))
		for _, request := range requests {
			var buttons []*filament.Action
			for _, decision := range approvalInboxDecisions {
				// A reviewer-applied edit needs the comparison form in the record's timeline to approve it.
				if !request.CanDecide || decision.name == "approve" && request.AppliedByReviewer {
					continue
				}
				schema := make([]filament.Component, 0, len(request.Input)+1)
				for _, entry := range request.Input {
					if entry.Values != nil {
						schema = append(schema, infolists.NewTextEntry(entry.Name).Label(entry.Label).State(entry.Values).Bulleted(true))

						continue
					}
					schema = append(schema, infolists.NewTextEntry(entry.Name).Label(entry.Label).State(entry.Value))
				}
				schema = append(schema, forms.NewTextarea("explanation").
					Label(localization.Get(ctx, "filament-actions::approval.explanation.label")).
					MaxLength(2000))
				label := localization.Get(ctx, "filament-actions::approval.actions."+decision.key+".label")
				decide := request.Decide
				name := decision.name
				buttons = append(buttons, filament.NewAction(name).
					Label(label).
					Color(decision.color).
					Modal(schemas.NewModal().
						Heading(localization.Get(ctx, "filament-actions::approval.actions."+decision.key+".modal.heading")).
						Description(request.Description).
						SubmitActionLabel(label)).
					Schema(schema).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]any) (any, error) {
						return nil, decide(ctx, name, data["explanation"])
					})).
					SuccessRedirectURL(inboxURL))
			}
			if request.URL != "" {
				buttons = append(buttons, filament.NewAction("open").
					Label(localization.Get(ctx, "filament-actions::approval.inbox.open")).
					Color(filament.ColorGray).
					URL(request.URL))
			}
			items = append(items, schemas.NewInboxItem("approval-"+request.ID).
				Title(request.Title).
				AssignedToGroup("reviewers", localization.Get(ctx, "filament-actions::approval.inbox.reviewers"), request.CanDecide).
				Actions(buttons...))
		}

		return items, nil
	}
}
