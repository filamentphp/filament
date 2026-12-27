package workspace

import (
	"fmt"
	"net/http"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/urls"
	"go.laravel.com/web"

	"app/models"
)

func followUpCalls(ctx *filament.Context) ([]*schemas.InboxItem, error) {
	user := models.CurrentUser(ctx)
	tenant := filament.Tenant[models.Organization](ctx)
	inboxURL, err := urls.Route(ctx, "filament.workspace.pages.inbox", "tenant", tenant)
	if err != nil {
		return nil, err
	}

	query, err := ctx.NewQuery[models.Project]()
	if err != nil {
		return nil, err
	}
	query = query.WhereEq("owner", user.AuthIdentifier()).WhereIn("follow_up", []string{"sales", "owner", "unassigned"})
	projects, err := query.OrderBy("id").Get(ctx)
	if err != nil {
		return nil, err
	}

	items := make([]*schemas.InboxItem, 0, len(projects))
	for _, project := range projects {
		projectURL, err := urls.Route(ctx, "filament.workspace.pages.projects", "tenant", tenant, "project", project.ID)
		if err != nil {
			return nil, err
		}

		change := func(name, next string) *actions.Action {
			return actions.NewAction(name).
				AuthorizeUsing(func(*filament.Context) error { return auth.Allow(user.IsAdmin) }).
				Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
					changed, err := query.WhereEq("id", project.ID).WhereEq("follow_up", project.FollowUp).
						Update(ctx, db.Values{"follow_up": next})
					if err != nil {
						return nil, err
					}
					if changed != 1 {
						return nil, web.Errorf(http.StatusConflict, "This follow-up call changed.")
					}

					return nil, nil
				})).SuccessRedirectURL(inboxURL)
		}

		item := schemas.NewInboxItem(fmt.Sprintf("call-%d", project.ID)).Title("Follow up on " + project.Name)
		var assign *actions.Action
		if project.FollowUp == "owner" {
			item.AssignedTo(user.AuthIdentifier(), user.Name, true)
			assign = change("assignToSales", "sales")
		} else {
			if project.FollowUp == "sales" {
				item.AssignedToGroup("sales", "Sales", user.IsAdmin)
			}
			assign = change("assignToMe", "owner")
		}

		items = append(items, item.Actions(
			actions.NewAction("open").Link().URL(projectURL),
			assign.Link().Color(filament.ColorGray),
			change("complete", "completed").Link(),
			change("withdraw", "withdrawn").Link().Color(filament.ColorDanger).RequiresConfirmation(true),
		))
	}

	return items, nil
}
