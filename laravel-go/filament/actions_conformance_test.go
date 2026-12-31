package filament_test

import (
	"net/http"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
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
	editor := actions.NewAction("editTitle").
		Color(filament.When(filament.State("title").Is("Draft"), filament.ColorSuccess, filament.ColorWarning)).
		Modal(schemas.NewModal().SlideOver(true).Lazy(false).UnsavedChangesAlert(true).CloseAfterSubmit(false).
			Alignment(filament.AlignmentCenter).SlideOverPosition(filament.When(filament.State("title").Is("Draft"), filament.SlideOverPositionStart, filament.SlideOverPositionEnd)).
			StickyHeader(true).StickyFooter(true).CloseButton(false).CloseByClickingAway(false).
			CloseByEscaping(false).Autofocus(false).Icon("pencil").Eyebrow("Settings").
			FooterActions([]filament.Component{
				actions.NewAction("apply").Submit(), actions.NewAction("cancel").Close(),
				actions.NewAction("review").RequiresConfirmation(true).ValidateParentForm(true).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
						previous, _ := ctx.ParentData()["title"].(string)
						ctx.Set("title", "Reviewed")

						return previous, nil
					})),
				actions.NewAction("independent").ParentForm(false).
					Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil })),
			})).
		Schema([]filament.Component{
			schemas.NewSection("Details").Schema(filament.NewSchema(
				forms.NewTextInput("title").Required(true).Label(func(ctx *filament.Context) (string, error) {
					if ctx.Get("title") == "Unrenderable" {
						return "", web.Errorf(http.StatusForbidden, "Cannot render title")
					}

					return "Title", nil
				}),
				infolists.NewTextEntry("title"),
				schemas.NewSection("Organization").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.String("title") != "Business" {
						return nil, nil
					}

					return []filament.Component{forms.NewTextInput("company").Required(true).Default("Acme")}, nil
				}),
			).FromState(true)).AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("title", strings.TrimLeft(ctx.String("title"), "#"))

				return nil
			}),
			actions.NewAction("rename").Schema([]filament.Component{forms.NewTextInput("title").Required(true)}).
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
		}).
		FillForm(map[string]any{"title": filament.State("title")}).
		Modal(func(modal *schemas.Modal) *schemas.Modal {
			return modal.Width(filament.When(filament.State("title").Is("Draft"), filament.WidthFiveExtraLarge, filament.WidthLarge))
		}).
		Action(rename)
	settings := forms.NewForm("settings").Schema([]filament.Component{
		forms.NewTextInput("title"),
		forms.NewTextInput("other").Required(true),
		actions.NewAction("reset").IconButton().Icon("heroicon-trash").Color(filament.ColorDanger).
			Modal(schemas.NewModal().
				SubmitAction(func(action *actions.Action) *actions.Action { return action.Link() }).
				ExtraFooterActions(actions.NewAction("delete").RequiresConfirmation(true).
					CancelParentActions("reset").CancelParentActionsOnClose(true).
					Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil })))).
			RequiresConfirmation(filament.State("title").Is("Draft")).
			Modal(func(modal *schemas.Modal) *schemas.Modal { return modal.Heading("Reset title?") }).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
				ctx.Set("title", "Reset")

				return true, nil
			})),
		editor,
		forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}).
			AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("other", "Changed")

				return nil
			}).
			Deletable(func(ctx *filament.Context) (bool, error) { return ctx.ItemIndex() != 0, nil }).
			Cloneable(func(ctx *filament.Context) (bool, error) { return ctx.ItemKey() != "first", nil }).
			AddAction(func(action *actions.Action) *actions.Action { return action.RequiresConfirmation(true) }).
			DeleteAction(func(action *actions.Action) *actions.Action {
				return action.Label("Remove").RequiresConfirmation(true)
			}),
		schemas.NewSection("Locked").Disabled(true).Schema([]filament.Component{
			actions.NewAction("visit").URL("/admin").Disabled(filament.State("title").Is("locked")),
		}),
		schemas.NewSection("Draft").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.Get("title") == "Done" {
				return nil, nil
			}

			return []filament.Component{actions.NewAction("finish").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				ctx.Set("title", "Done")

				return nil, nil
			}))}, nil
		}).AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("other", "Finished")

			return nil
		}),
		actions.NewActionGroup("tools").Icon("heroicon-plus").Color(filament.ColorWarning).
			Trigger(schemas.NewButton().Badge("3")).
			Dropdown(func(dropdown *schemas.Dropdown) *schemas.Dropdown {
				return dropdown.Placement("bottom-end").Width(filament.WidthExtraSmall).MaxHeight("20rem")
			}).
			Disabled(filament.State("title").Is("Locked")).Actions([]filament.Component{
			actions.NewActionGroup("reports").ButtonGroup(true).WithoutDropdown().Actions([]filament.Component{
				actions.NewAction("export").Arguments(map[string]any{"format": "csv"}).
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
	}).SubmitUsing(func(ctx *filament.Context, data map[string]any) error {
		if ctx.MountArguments()["publish"] == true && data["title"] == "Draft" {
			var invalid validation.Errors
			invalid.Add("title", "Choose a title before publishing.")

			return &web.InputError{Fields: invalid}
		}

		return nil
	})
	history := schemas.NewSection("History").Key("history").Surface("details", schemas.NewModal().Key("v2").
		Schema(func(ctx *filament.Context) (*filament.Schema, error) {
			title, ok := ctx.MountArguments()["title"].(string)
			if !ok {
				title = "Unknown"
			}

			return filament.NewSchema(
				schemas.NewText(title),
				infolists.NewTextEntry("title"),
				actions.NewAction("peek").Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "Read", nil })),
				actions.NewAction("archive").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) { return "Archived", nil })),
			).Subject(filament.NewMapSubject(map[string]any{"title": title})).InlineLabel(true), nil
		}))

	return filament.NewPage("actions").Content([]filament.Component{
		actions.NewAction("viewProjects").Link().Color(func(*filament.Context) (filament.Color, error) { return "navy", nil }).URL("/admin/projects"), settings, history,
		actions.NewAction("settings.preview").Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "Preview", nil })),
		actions.NewAction("filter").Icon("heroicon-funnel").
			Trigger(schemas.NewButton().HiddenLabel(true).Size(filament.SizeLarge).IconSize(filament.IconSizeSmall).
				IconPosition(filament.IconPositionAfter).LabeledFrom("xl").Badge("5").BadgeColor(filament.ColorSuccess)).
			URL("/admin/filters").OpenURLInNewTab(true).FailureRedirectURL("/admin/failed"),
	})
}

func notificationsConformancePage() *filament.Page {
	return filament.NewPage("notifications").Content([]filament.Component{
		actions.NewAction("publish").SuccessNotificationTitle("Old").
			SuccessNotification(filament.NewNotification().ID("post").Title("Published").Body(filament.HTMLString("<strong>Ready</strong>")).Info().Persistent(true)).
			FailureNotification(filament.NewNotification().Title("Old")).FailureNotificationTitle("Failed").
			Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
				if err := filament.NewNotification().ID("first").Title("Saved").Success().Send(ctx.Request()); err != nil {
					return false, err
				}

				return true, filament.NewNotification().ID("second").Title("Check").Warning().Icon("heroicon-bell").IconColor(filament.ColorPrimary).Color(filament.ColorInfo).Send(ctx.Request())
			})),
	})
}

func notificationButtonsConformancePage() *filament.Page {
	run := func(result any) filament.Method {
		return filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) { return result, nil })
	}

	return filament.NewPage("notification-buttons").
		HeaderActions(
			actions.NewAction("unship").
				Action(run("Unshipped")).
				SuccessNotificationTitle("Order unshipped").
				SuccessRedirectURL("/admin/orders/5"),
			actions.NewAction("cancel").
				RequiresConfirmation(true).
				Action(run(nil)),
			actions.NewAction("restricted").
				Hidden(true).
				Action(run(nil)),
		).
		Content([]filament.Component{
			actions.NewAction("archive").
				HiddenTrigger(true).
				Action(run("Archived")),
			forms.NewForm("order").Schema([]filament.Component{
				actions.NewAction("refund").Action(run("Refunded")),
			}),
			actions.NewAction("ship").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				return nil, filament.NewNotification().
					Title("Order shipped").
					Actions(
						actions.NewAction("view").
							Label("View order").
							Button().
							URL("/admin/orders/5").
							OpenURLInNewTab(true).
							MarkAsRead(true),
						actions.NewAction("unship").
							Color(filament.ColorGray).
							Page("/admin/notification-buttons").
							Close(),
						actions.NewAction("track").
							Dispatch("trackOrder").
							DispatchData(map[string]any{"order": 5}).
							Close(),
						actions.NewAction("audit").
							URL("/admin/audit").
							Hidden(true),
					).
					Send(ctx.Request())
			})),
		})
}

func outcomesConformancePage() *filament.Page {
	return filament.NewPage("outcomes").Content([]filament.Component{
		actions.NewAction("checkout").
			Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (int, error) { return 42, nil })).
			After(func(ctx *filament.Context) error {
				ctx.PartialSuccess("Order saved. Receipt not sent.")

				return nil
			}),
		actions.NewAction("deliver").
			Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (int, error) {
				ctx.PartialSuccess("Order saved. Receipt not sent.")

				return 42, nil
			})).
			After(func(ctx *filament.Context) error {
				ctx.Success()

				return nil
			}),
		actions.NewAction("refuse").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			ctx.Failure("Order not saved.")

			return nil, nil
		})),
		actions.NewAction("send").Schema([]filament.Component{forms.NewTextInput("email")}).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
				if data["email"] == "invalid" {
					var invalid validation.Errors
					invalid.Add("email", "Choose a recipient.")

					return nil, &web.InputError{Fields: invalid}
				}
				ctx.Unknown("Order saved. Receipt delivery unknown.")

				return nil, nil
			})),
		forms.NewForm("order").Schema([]filament.Component{
			forms.NewTextInput("email"),
			actions.NewAction("check").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) {
				var invalid validation.Errors
				invalid.Add("email", "Choose a recipient.")
				invalid.Add("delivery", "Check delivery.")
				invalid.Add("order", "Review the order.")

				return nil, &web.InputError{Fields: invalid}
			})),
		}),
	})
}
