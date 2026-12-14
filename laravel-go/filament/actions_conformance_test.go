package filament_test

import (
	"net/http"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

func actionsConformancePage() *filament.Page {
	type renameInput struct {
		Title string `json:"title"`
	}

	rename := filament.NewWriteMethod(func(ctx *filament.Context, data renameInput) (bool, error) {
		ctx.Set("title", data.Title)
		if data.Title == "Cancel" {
			return false, filament.ErrCancel
		}

		return false, nil
	})
	editor := filament.NewAction("editTitle").
		Color(filament.When(filament.State("title").Is("Draft"), filament.ColorSuccess, filament.ColorWarning)).
		Modal(filament.NewModal().SlideOver(true).Lazy(false).UnsavedChangesAlert(true).CloseAfterSubmit(false).
			Width("lg").Alignment(filament.AlignmentCenter).SlideOverPosition("start").
			StickyHeader(true).StickyFooter(true).CloseButton(false).CloseByClickingAway(false).
			CloseByEscaping(false).Autofocus(false).Icon("pencil").Eyebrow("Settings").
			Footer([]filament.Component{
				filament.NewAction("apply").Submit(), filament.NewAction("cancel").Close(),
				filament.NewAction("review").RequiresConfirmation(true).ValidateParentForm(true).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
						previous, _ := ctx.ParentData()["title"].(string)
						ctx.Set("title", "Reviewed")

						return previous, nil
					})),
				filament.NewAction("independent").ParentForm(false).
					Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil })),
			})).
		Schema([]filament.Component{
			filament.NewSection("Details").Schema([]filament.Component{
				filament.NewTextInput("title").Required(true).Label(func(ctx *filament.Context) (string, error) {
					if ctx.Get("title") == "Unrenderable" {
						return "", web.Errorf(http.StatusForbidden, "Cannot render title")
					}

					return "Title", nil
				}),
			}).AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("title", strings.TrimLeft(ctx.String("title"), "#"))

				return nil
			}),
			filament.NewAction("rename").Schema([]filament.Component{filament.NewTextInput("title").Required(true)}).
				Action(filament.NewWriteMethod(func(context *filament.Context, data renameInput) (map[string]any, error) {
					previous := context.Get("title")
					context.Set("title", data.Title)
					if data.Title == "Taken" {
						var invalid validation.Errors
						invalid.Add("title", "Unavailable")

						return nil, &web.InputError{Fields: invalid}
					}

					return map[string]any{"previous": previous, "mount": context.MountArguments()}, nil
				})),
		}).FillForm(map[string]any{"title": filament.State("title")}).Action(rename)
	settings := filament.NewForm("settings").Schema([]filament.Component{
		filament.NewTextInput("title"),
		filament.NewTextInput("other").Required(true),
		filament.NewAction("reset").IconButton().Icon("trash").Color(filament.ColorDanger).
			Modal(filament.NewModal().
				SubmitActionUsing(func(action *filament.Action) *filament.Action { return action.Link() }).
				ExtraFooterActions(filament.NewAction("delete").RequiresConfirmation(true).
					CancelParentActions("reset").CancelParentActionsOnClose(true).
					Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil })))).
			RequiresConfirmation(filament.State("title").Is("Draft")).ModalHeading("Reset title?").
			Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
				ctx.Set("title", "Reset")

				return true, nil
			})),
		editor,
		filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("name")}).
			AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("other", "Changed")

				return nil
			}).
			Deletable(func(ctx *filament.Context) (bool, error) { return ctx.ItemIndex() != 0, nil }).
			Duplicable(func(ctx *filament.Context) (bool, error) { return ctx.ItemKey() != "first", nil }).
			AddActionUsing(func(action *filament.Action) *filament.Action { return action.RequiresConfirmation(true) }).
			DeleteActionUsing(func(action *filament.Action) *filament.Action {
				return action.Label("Remove").RequiresConfirmation(true)
			}),
		filament.NewSection("Locked").Disabled(true).Schema([]filament.Component{
			filament.NewAction("visit").URL("/admin").Disabled(filament.State("title").Is("locked")),
		}),
		filament.NewSection("Draft").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.Get("title") == "Done" {
				return nil, nil
			}

			return []filament.Component{filament.NewAction("finish").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				ctx.Set("title", "Done")

				return nil, nil
			}))}, nil
		}).AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("other", "Finished")

			return nil
		}),
		filament.NewActionGroup("tools").Icon("plus").Color(filament.ColorWarning).
			Disabled(filament.State("title").Is("Locked")).Schema([]filament.Component{
			filament.NewActionGroup("reports").ButtonGroup(true).Schema([]filament.Component{
				filament.NewAction("export").Arguments(map[string]any{"format": "csv"}).
					Action(filament.NewWriteMethod(func(context *filament.Context, _ struct{}) (any, error) {
						format, present := context.MountArguments()["format"]
						if !present {
							context.Set("title", "Discarded")

							return nil, filament.ErrHalt
						}
						if format == "review" {
							context.ReplaceAction("preview", map[string]any{"format": "csv"})
						}

						return format, nil
					})),
			}),
		}),
	})
	history := filament.NewSection("History").Key("history").Surface("details", filament.NewModal().Key("v2").
		Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			title, ok := ctx.MountArguments()["title"].(string)
			if !ok {
				title = "Unknown"
			}

			return []filament.Component{
				filament.NewText(title),
				filament.NewAction("peek").Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "Read", nil })),
				filament.NewAction("archive").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) { return "Archived", nil })),
			}, nil
		}))

	return filament.NewPage("actions").Schema([]filament.Component{
		filament.NewAction("viewProjects").Link().Color(func(*filament.Context) (filament.Color, error) { return "navy", nil }).URL("/admin/projects"), settings, history,
		filament.NewAction("settings.preview").Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "Preview", nil })),
	})
}
