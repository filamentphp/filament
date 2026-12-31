// Package admin is the admin panel.
package admin

import (
	"context"
	"time"

	"github.com/acme/billing"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"app/filament/admin/pages"
	"app/models"
)

func Panel(documents *filament.Upload, projectsPage *filament.Page, projectResource *filament.Resource[models.Project]) *filament.Panel {
	productResource := products()

	return filament.NewPanel("admin").
		BrandName("Admin").
		GlobalSearchKeyBindings("command+k", "ctrl+k").
		SidebarCollapsibleOnDesktop(true).
		DatabaseNotifications(true).
		Login[models.User]().
		CanAccessPanel(func(user *models.User) bool { return user.IsAdmin }).
		MultiFactorAuthentication(filament.NewAppAuthentication[models.User]().Recoverable(true)).
		Profile().
		EmailChangeVerification(true).
		UserMenuItems(
			actions.NewAction("documentation").Icon(filament.HeroiconBookOpen).URL("https://filamentphp.com/docs").OpenURLInNewTab(true),
		).
		LoginPage(func(page *filament.LoginPage) {
			page.Email.HelperText("Demo: admin@example.com / password")
		}).
		ViteTheme("resources/css/filament/admin/theme.css").
		NavigationGroups(
			filament.NewNavigationGroup("Components").Icon(filament.HeroiconOutlinedRectangleStack).Collapsed(true),
			filament.NewNavigationGroup("Forms").Icon(filament.HeroiconOutlinedPencilSquare).Collapsed(true),
			filament.NewNavigationGroup("Settings").Icon(filament.HeroiconOutlinedCog6Tooth),
		).
		Middleware(web.MiddlewareFunc(withProjectSelection)).
		Resources(projectResource, productResource).
		Plugin(billing.New().Currency("GBP")).
		Pages(
			pages.Dashboard().
				NavigationIcon(filament.HeroiconOutlinedHome).
				ActiveNavigationIcon(filament.HeroiconHome).
				Subheading("Your workspace at a glance."),
			pages.Teams().NavigationIcon(filament.HeroiconOutlinedUsers),
			projectsPage.NavigationIcon(filament.HeroiconOutlinedFolder),
			pages.Discussions().NavigationIcon(filament.HeroiconOutlinedChatBubbleLeftRight),
			pages.CollaborationCenter().NavigationIcon(filament.HeroiconOutlinedInbox),
			pages.Products(productResource).NavigationIcon(filament.HeroiconOutlinedShoppingBag),
			pages.Inbox(productResource).NavigationIcon(filament.HeroiconOutlinedInboxStack),
			pages.Sections().NavigationGroup("Components"),
			pages.Callouts().NavigationGroup("Components"),
			pages.EmptyStates().NavigationGroup("Components"),
			pages.Icons().NavigationGroup("Components"),
			pages.Tables(projectResource).NavigationGroup("Components"),
			pages.Contact().NavigationGroup("Forms"),
			pages.Publishing().NavigationGroup("Forms"),
			pages.FileUploads(documents).NavigationGroup("Forms"),
			pages.Site().NavigationGroup("Settings"),
			pages.Billing().NavigationGroup("Settings"),
			pages.Settings().NavigationGroup("Settings").NavigationLabel("Preferences"),
		)
}

type projectSelectionKey struct{}

type projectSelection struct{ owner, id any }

func withProjectSelection(request *web.Request, next web.Next) *web.Response {
	session := request.Session()
	selection := projectSelection{owner: session.Get("project-owner"), id: session.Get("project-id")}

	return next(request.WithContext(context.WithValue(request.Context(), projectSelectionKey{}, selection)))
}

func ProjectResource() *filament.Resource[models.Project] {
	return filament.NewResource[models.Project]().
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[models.Project]) *model.Builder[models.Project] {
			selection, _ := ctx.Value(projectSelectionKey{}).(projectSelection)
			return query.WhereEq("owner", selection.owner)
		}).
		Actions(actions.NewAction("rename").
			Schema([]filament.Component{forms.NewTextInput("name").Required(true).MaxLength(100)}).
			Handler(renameProject)).
		Table(tables.NewTable().
			Columns(
				tables.NewTextColumn("name").Sortable(true),
				tables.NewTextColumn("updated_at").Label("Last updated").
					FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
						return state.(time.Time).Format("Jan 2, 2006"), nil
					}),
			).
			DefaultSort("name").
			EmptyState(func(ctx *filament.Context, emptyState *schemas.EmptyState) (filament.Component, error) {
				return emptyState.
					Heading("No saved project yet").
					Icon(filament.HeroiconOutlinedFolderOpen).
					Description("Save a project to see it here.").
					Footer([]filament.Component{
						actions.NewAction("createProject").Icon(filament.HeroiconPlus).URL("/admin/projects"),
					}), nil
			})).
		Lists(map[string]*filament.RecordList{
			"saved": filament.NewRecordList().ModifyQueryUsing(func(ctx context.Context, query *model.Builder[models.Project]) *model.Builder[models.Project] {
				selection, _ := ctx.Value(projectSelectionKey{}).(projectSelection)
				return query.WhereEq("id", selection.id)
			}),
		})
}

type projectRename struct {
	Name string `json:"name"`
}

func renameProject(ctx context.Context, project *models.Project, input projectRename) (*models.Project, error) {
	selection, _ := ctx.Value(projectSelectionKey{}).(projectSelection)
	if err := auth.Allow(project.OrganizationID == nil && project.Owner == selection.owner); err != nil {
		return nil, err
	}
	failed, err := validation.Validate(ctx, &input, rule.Field(&input.Name, rule.Required, rule.Max(100)))
	if err != nil {
		return nil, err
	}
	if len(failed) > 0 {
		return nil, &web.InputError{Fields: failed}
	}

	return project, model.Update(ctx, project, db.Values{"name": input.Name})
}
