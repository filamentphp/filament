// Package app is the app panel, which only logged-in users can open.
package app

import (
	"context"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/lang"
	"go.laravel.com/model"

	"app/models"
)

func Panel(workspaces *filament.Panel, countries *filament.DataSource) *filament.Panel {
	templates := filament.NewResource[models.ProjectTemplate]().
		RecordTitleAttribute("name").
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true).MaxLength(100))).
		Actions(actions.NewCreateAction(), actions.NewViewAction(), actions.NewEditAction(), actions.NewDeleteAction())
	buttons := map[string]*actions.Action{}
	for _, name := range []string{"create", "view", "edit", "delete"} {
		button, err := actions.Lookup(templates, name)
		if err != nil {
			panic(err)
		}
		buttons[name] = button
	}
	templates.
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name").Sortable(true).Searchable(true)).
			DefaultSort("name").
			RecordActions(buttons["view"], buttons["edit"], buttons["delete"])).
		Pages(map[string]*filament.Page{
			"index": filament.NewManageRecords("/").
				Subheading("These templates are shared across all workspaces.").
				HeaderActions(buttons["create"]),
		})
	attach := actions.NewAttachAction().
		Relationship[models.Organization, models.User]("Members", "name").
		AuthorizeOptionUsing(func(_ *filament.Context, member *models.User) error { return auth.Allow(member.IsAdmin) }).
		AllowPivotAttributes(MembershipRole).
		PreloadRecordSelect(true).
		RecordSelect(func(field *forms.Select) {
			field.HiddenLabel(false).Label(func(ctx *filament.Context) (string, error) { return lang.Get(ctx, "Member"), nil })
		}).
		Modal(func(modal *filament.Modal) {
			modal.Heading(func(ctx *filament.Context) (string, error) { return lang.Get(ctx, "Attach member"), nil })
		}).
		AttachAnother(false)
	members := filament.NewRelationManager[models.Organization, models.User]("Members").
		Title(func(ctx *filament.Context) (string, error) { return lang.Get(ctx, "Members"), nil }).
		ReadOnly(false).
		LazyLoaded(false).
		Table(tables.NewTable().
			Columns(
				tables.NewTextColumn("name").Label(func(ctx *filament.Context) (string, error) { return lang.Get(ctx, "Name"), nil }),
				tables.NewTextColumnFromPivotAttribute(MembershipRole),
			).
			RecordActions(actions.NewEditAction().
				AllowPivotAttributes(MembershipRole).
				Schema(filament.NewSchema(forms.NewSelectFromPivotAttribute(MembershipRole)))))
	organizations := filament.NewResource[models.Organization]().
		Infolist(filament.NewSchema(infolists.NewTextEntry("slug").Label("Workspace"))).
		Actions(
			attach.Schema(filament.NewSchema(attach.GetRecordSelect(), forms.NewSelectFromAttribute(MembershipRole))),
			actions.NewViewAction(),
		).
		Relations(members).
		ModelLabel("workspace").
		AuthorizeResourceUsing(func(ctx context.Context) error {
			return auth.Allow(models.CurrentUser(ctx).IsAdmin)
		}).
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[models.Organization]) *model.Builder[models.Organization] {
			return query.WhereBelongsTo(models.CurrentUser(ctx), "user")
		})
	attachButton, err := actions.Lookup(organizations, "attach")
	if err != nil {
		panic(err)
	}
	viewButton, err := actions.Lookup(organizations, "view")
	if err != nil {
		panic(err)
	}
	organizations.
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("slug").Label("Workspace").Sortable(true)).
			RecordActions(attachButton, viewButton).
			DefaultSort("slug").
			RecordURL(func(ctx *filament.Context, record filament.Record) (string, error) {
				projects, err := workspaces.Resource("projects")
				if err != nil {
					return "", err
				}

				return projects.URL().Tenant(models.Organization{Slug: record.Attributes["slug"].(string)}).Build(ctx)
			})).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/").Subheading("Select a workspace to view its projects."),
			"view":  filament.NewViewRecord("/{record}").HeaderActions(attachButton),
		})

	return filament.NewPanel("app").
		BrandName("App").
		BrandLogo("/images/app-logo.svg").
		DarkModeForced(true).
		SidebarFullyCollapsibleOnDesktop(true).
		UserMenuPosition(filament.UserMenuPositionSidebar).
		Middleware(auth.Authenticate{}).
		CanAccessPanel[models.User](true).
		Resources(templates, organizations, filament.NewResourceFromSource(countries).
			Table(tables.NewTable().
				Columns(tables.NewTextColumn("name"), tables.NewTextColumn("region")).
				Poll(10*time.Second)).
			Pages(map[string]*filament.Page{"index": filament.NewListRecords("/")})).
		Pages(filament.NewPage("dashboard"), posts())
}
