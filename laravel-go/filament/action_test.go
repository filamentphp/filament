package filament_test

import (
	"context"
	"net/http"
	"strconv"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/model"
	"go.laravel.com/rate"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

func TestActionsRejectConflictingConfigurationBeforeCallingDynamicSchemas(t *testing.T) {
	dynamic := func(*filament.Context) ([]filament.Component, error) {
		t.Error("startup evaluated a dynamic schema")
		return nil, nil
	}
	handler := filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil })
	for _, test := range []struct {
		component filament.Component
		want      string
	}{
		{filament.NewAction(""), "needs a key"},
		{filament.NewActionGroup(""), "needs a key"},
		{filament.NewActionGroup("tools").Schema([]filament.Component{filament.NewText("Other")}), "only actions"},
		{filament.NewAction("edit").CreateAnother([]string{}), "requires a submit"},
		{filament.NewAction("check").ValidateParentForm(true).Action(handler), "requires a surrounding form"},
		{filament.NewForm("parent").Schema([]filament.Component{filament.NewAction("check").ValidateParentForm(true).Action(filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil }))}), "requires a writing action"},
		{filament.NewForm("parent").Schema([]filament.Component{filament.NewAction("check").Submit().ValidateParentForm(true)}), "requires a writing action"},
		{filament.NewAction("edit").ComponentBase.Schema(dynamic), "child components"},
		{filament.NewAction("edit").Slot("footer", dynamic), "slots"},
		{filament.NewAction("edit").Schema([]filament.Component{}).URL("/admin"), "writing action"},
		{filament.NewAction("edit").Submit().Schema([]filament.Component{}), "writing action"},
		{filament.NewAction("edit").Schema([]filament.Component{}).Close(), "writing action"},
		{filament.NewAction("edit").Schema([]filament.Component{}).Action(filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil })), "writing action"},
		{filament.NewAction("edit").Action(handler).FillForm(map[string]any{"title": "Old"}), "FillForm requires"},
		{filament.NewAction("edit").Schema([]filament.Component{}).FillForm(func(*filament.Context) (any, error) { panic("unused fill ran") }), "FillForm requires"},
		{filament.NewAction("edit").Modal(filament.NewModal().Schema(dynamic)).Action(handler).Schema([]filament.Component{}), "not both"},
		{filament.NewAction("edit").Schema([]filament.Component{}).Action(handler).Modal(filament.NewModal().Fill(map[string]map[string]any{"form": {}})), "not both"},
		{filament.NewAction("edit").Schema([]filament.Component{}).Modal(filament.NewModal().ApplyUsing("form", func(*filament.Context, struct{}, any) (any, error) { return nil, nil })), "not both"},
		{filament.NewAction("edit").Modal(filament.NewModal().Schema([]filament.Component{filament.NewAction("view"), filament.NewAction("view")})), `more than one component has the key "view"`},
		{filament.NewForm("parent").Schema([]filament.Component{filament.NewAction("edit").Modal(filament.NewModal().Schema([]filament.Component{filament.NewAction("footer")}))}), `more than one component has the key "footer"`},
		{filament.NewAction("edit").Modal(filament.NewModal().Schema(dynamic).Footer([]filament.Component{filament.NewAction("done"), filament.NewAction("done")})), `more than one component has the key "footer.done"`},
		{filament.NewAction("edit").Modal(filament.NewModal().Schema(dynamic).ExtraFooterActions(filament.NewAction("cancel"))), `more than one component has the key "footer.cancel"`},
		{filament.NewAction("edit").ExtraModalFooterActions(filament.NewAction("review").ParentForm("missing")), "ParentForm must address a local form"},
		{filament.NewAction("edit").Schema([]filament.Component{filament.NewSection("Other").Key("other")}).ExtraModalFooterActions(filament.NewActionGroup("tools").ParentForm("other")), "ParentForm must address a local form"},
		{filament.NewAction("edit").Schema([]filament.Component{filament.NewTextInput("modalFooter")}).Action(handler).ExtraModalFooterActions(filament.NewAction("review")), `more than one component has the key "form.modalFooter"`},
		{filament.NewAction("edit").Schema([]filament.Component{}).Action(handler).ExtraModalFooterActions(filament.NewAction("review").ParentForm(false).ValidateParentForm(true).Action(handler)), "requires a surrounding form"},
		{filament.NewAction("edit").Submit().Modal(filament.NewModal().SubmitActionUsing(func(*filament.Action) *filament.Action { return nil }).ExtraFooterActions(filament.NewAction("submit").Submit())), "reserves the submit key"},
		{filament.NewAction("save").RequiresConfirmation(true).Submit("editor").CancelParentActions(true), "only an independent action"},
		{filament.NewSection("Details").Surface("details", filament.NewModal()), "needs a key"},
	} {
		err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Schema([]filament.Component{test.component})))
		if err == nil || !strings.Contains(err.Error(), test.want) {
			t.Errorf("got %v, want error containing %q", err, test.want)
		}
	}
}

func TestActionGroupsNestKeysAndPreserveOptionalSettings(t *testing.T) {
	modal := filament.NewModal().Width("lg").StickyHeader(false).StickyFooter(true).CloseButton(true).
		Alignment(filament.AlignmentCenter).SlideOverPosition("start").CloseByClickingAway(false).
		CloseByEscaping(false).Autofocus(false).Icon("plus").Eyebrow("Team access").
		ExtraFooterActions(filament.NewAction("another").Submit().CreateAnother([]string{}).Arguments(map[string]any{"another": true}))
	client := newPage(t, filament.NewActionGroup("tools").Color(filament.ColorIndigo).Icon("plus").Schema([]filament.Component{
		filament.NewActionGroup("more").ButtonGroup(true).Schema([]filament.Component{
			filament.NewAction("help").Size("sm").Outlined(true).IconPosition("after").LabeledFrom("md").
				Badge(func(*filament.Context) (string, error) { return "New", nil }).Tooltip("View help").KeyBindings("alt+h").
				ExtraAttributes(map[string]string{"data-topic": "teams"}).OpenURLInNewTab(true).PostToURL(false).
				URL("/").Modal(modal).SlideOver(true).OpenFromURL(true),
			filament.NewAction("view").Modal(modal),
		}),
	}))
	const root = "page.schema.0."
	const action = root + "schema.0.schema.0."
	const dialog = action + "surfaces.modal."
	client.Get(editPage).AssertOK().AssertProp(root+"type", "action-group").AssertProp(root+"props.label", "Tools").
		AssertProp(root+"props.color", "indigo").AssertPropMissing(root+"props.buttonGroup").AssertProp(root+"schema.0.props.buttonGroup", true).
		AssertProp(action+"key", "tools.more.help").AssertProp(action+"props.size", "sm").AssertProp(action+"props.badge", "New").
		AssertProp(action+"props.openFromUrl", true).AssertProp(action+"props.postToUrl", false).AssertProp(action+"props.extraAttributes.data-topic", "teams").
		AssertProp(dialog+"props.width", "lg").AssertProp(dialog+"props.slideOver", true).AssertProp(dialog+"props.closeByEscaping", false).
		AssertProp(dialog+"content.schema.0.schema.1.props.createAnother", []string{}).AssertProp(dialog+"content.schema.0.schema.1.props.arguments.another", true).
		AssertPropMissing(root + "schema.0.schema.1.surfaces.modal.props.slideOver").AssertPropMissing(root + "schema.0.schema.1.props.badge")
}

func TestActionColorsResolveOnTheOpeningActionAndCanBeCleared(t *testing.T) {
	client := newPage(t,
		filament.NewAction("rename").Color(filament.ColorIndigo).
			Schema([]filament.Component{filament.NewTextInput("title")}).
			Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil })),
		filament.NewAction("view").Link().Color(func(*filament.Context) (filament.Color, error) { return "navy", nil }),
		filament.NewAction("publish").Color(filament.When(filament.State("status").Is("draft"), filament.ColorSuccess, filament.ColorWarning)),
		filament.NewAction("cancel").Color(func(*filament.Context) (filament.Color, error) { panic("replaced color ran") }).WithoutColor().Close(),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.color", "indigo").
		AssertProp("page.schema.1.props.color", "navy").
		AssertProp("page.schema.2.props.color", "warning").
		AssertProp("page.schema.2.expressions.color.if.1.value", "success").
		AssertPropMissing("page.schema.3.props.color")
}

func TestActionsRejectInvalidColorNames(t *testing.T) {
	ctx := &filament.Context{Context: context.Background(), State: filament.NewFormState(nil)}
	_, err := filament.NewAction("view").Color(filament.Color("bad name")).Render(ctx)
	if err == nil || !strings.Contains(err.Error(), "unsupported action color") {
		t.Errorf("got %v, want unsupported action color", err)
	}
}

func TestDirectAndValidatedActionsAuthorizeThrottleAndRollBackInterruptedTransactions(t *testing.T) {
	for _, validated := range []bool{false, true} {
		t.Run(strconv.FormatBool(validated), func(t *testing.T) {
			allowed := false
			var events []string
			action := filament.NewAction("publish").Arguments(map[string]any{"title": "default"}).
				AuthorizeUsing(func(*filament.Context) error { return auth.Allow(allowed) }).
				RateLimit(rate.PerDay(3)).DatabaseTransaction(true).
				Before(func(ctx *filament.Context) error {
					events = append(events, "before")
					return model.Create(ctx, &persistedArticle{Title: "Before", Owner: "editor"})
				}).
				Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (string, error) {
					events = append(events, "handler")
					ctx.ReplaceAction("review", map[string]any{"title": data["title"]})
					if ctx.MountArguments()["stop"] == "halt" {
						return "", filament.ErrHalt
					}

					return data["title"], nil
				})).
				After(func(ctx *filament.Context) error {
					events = append(events, "after")
					if ctx.MountArguments()["stop"] == "cancel" {
						return filament.ErrCancel
					}

					return nil
				})
			prefix := ""
			if validated {
				action.Modal(filament.NewModal().Lazy(false)).Schema([]filament.Component{filament.NewTextInput("title").Required(true)})
				prefix = "result."
			}
			client := newPage(t, action)
			request := func(stop string) map[string]any {
				arguments := map[string]any{"title": "browser", "stop": stop}
				if !validated {
					return call("publish", "action", arguments, map[string]any{})
				}

				return call("publish", "applySurface", map[string]any{"surface": "modal", "key": "modal", "mount": arguments,
					"request": call("form", "submit", map[string]any{}, map[string]any{"title": "editor"})}, map[string]any{})
			}
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.hidden", true).AssertPropMissing("page.schema.0.surfaces")
			if validated {
				client.PostJSON(methodsURL, call("publish", "prepareSurface", map[string]any{"surface": "modal"}, map[string]any{})).AssertNotFound()
			}
			client.PostJSON(methodsURL, request("halt")).AssertNotFound()
			allowed = true
			if validated {
				client.Get(editPage).AssertOK().AssertProp("page.schema.0.surfaces.modal.content.schema.0.key", "form")
			}
			for _, outcome := range []string{"halt", "cancel"} {
				client.PostJSON(methodsURL, request(outcome)).AssertOK().AssertJSONPath(prefix+"outcome", outcome).
					AssertJSONMissingPath(prefix + "submitted").AssertJSONMissingPath(prefix + "completion").AssertJSONMissingPath(prefix + "replacement")
				client.AssertDatabaseCount("persisted_articles", 0)
			}
			want := "browser"
			if validated {
				want = "editor"
			}
			response := client.PostJSON(methodsURL, request("continue")).AssertOK().AssertJSONPath(prefix+"result", want).
				AssertJSONPath(prefix+"replacement.action", "review").AssertJSONPath(prefix+"replacement.arguments.title", want)
			if validated {
				response.AssertJSONMissingPath("replacement").AssertJSONPath("result.completion.close", true)
			}
			client.PostJSON(methodsURL, request("continue")).AssertStatus(http.StatusTooManyRequests)
			client.AssertDatabaseCount("persisted_articles", 1)
			assertJSONEqual(t, events, []string{"before", "handler", "before", "handler", "after", "before", "handler", "after"})
		})
	}
}

func TestAConfirmedActionOnlyReplacesItsOwnInvocationInsideASurface(t *testing.T) {
	confirm := filament.NewAction("confirm").RequiresConfirmation(true).
		Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
			if ctx.MountArguments()["review"] == true {
				ctx.ReplaceAction("review", map[string]any{})
			}

			return false, nil
		}))
	client := newPage(t, filament.NewAction("open").Schema([]filament.Component{
		confirm, filament.NewAction("review").Trigger(false).ModalHeading("Review"),
	}))
	arguments := map[string]any{"review": true}
	request := call("open", "readSurface", map[string]any{
		"surface": "modal", "key": "modal", "request": call("confirm", "action", arguments, map[string]any{}),
	}, nil)
	client.PostJSON(methodsURL, request).AssertOK().AssertExactJSON(map[string]any{
		"result": map[string]any{"result": false, "replacement": map[string]any{"action": "review"}},
	})
	arguments["review"] = false
	client.PostJSON(methodsURL, request).AssertOK().AssertExactJSON(map[string]any{"result": map[string]any{"result": false}})
}

func TestAnActionValidatesTheParentDraftWithoutSavingOrSharingWrites(t *testing.T) {
	var submitted map[string]any
	executions := 0
	handler := filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
		executions++
		if ctx.String("title") != "Draft" {
			t.Error("the parent draft was transformed")
		}

		return ctx.ParentData()["title"], nil
	})
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		filament.NewTextInput("title").Required(true).SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			title, _ := value.(string)
			return strings.ToUpper(title), nil
		}).AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("title", strings.TrimPrefix(ctx.String("title"), "Prefix"))

			return nil
		}),
		filament.NewAction("check").ValidateParentForm(true).Action(handler),
		filament.NewAction("edit").ValidateParentForm(true).Schema([]filament.Component{
			filament.NewTextInput("name").Label(func(ctx *filament.Context) (string, error) {
				ctx.AncestorDraft(1).Set("title", "changed")
				return ctx.AncestorDraft(1).String("title"), nil
			}),
		}).Action(handler).RateLimit(rate.PerDay(1)),
	}))
	state := map[string]any{"title": "Draft"}
	arguments := map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, map[string]any{})}
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.1.props.validateParentForm").
		AssertProp("page.schema.0.schema.2.props.validateParentForm", true)
	client.PostJSON(methodsURL, call("form.check", "validateParentForm", nil, state)).AssertNotFound()
	client.PostJSON(methodsURL, call("form.edit", "action", nil, state)).AssertNotFound()
	validationRequest := call("form.edit", "validateParentForm", nil, map[string]any{"title": "Prefix"})
	validationRequest["updated"] = []string{"title"}
	client.PostJSON(methodsURL, validationRequest).AssertOK().AssertJSONStructure(map[string]any{"errors": []any{"title"}}).
		AssertJSONPath("outcome", "halt").AssertJSONPath("result", nil)
	validationRequest["state"] = map[string]any{"title": "PrefixDraft"}
	client.PostJSON(methodsURL, validationRequest).AssertOK().AssertJSONPath("errors", map[string]any{}).
		AssertJSONPath("state.title", "Draft").AssertJSONPath("result", nil).AssertJSONMissingPath("outcome").AssertJSONMissingPath("submitted")
	if executions != 0 {
		t.Errorf("got %d executions before opening, want 0", executions)
	}
	client.PostJSON(methodsURL, call("form.edit", "prepareSurface", arguments, state)).AssertOK().AssertJSONPath("result.schema.0.schema.0.props.label", "Draft")
	client.PostJSON(methodsURL, call("form.edit", "applySurface", arguments, map[string]any{})).AssertOK().AssertJSONStructure(map[string]any{"errors": []any{"title"}}).
		AssertJSONPath("result.outcome", "halt").AssertJSONPath("result.result", nil).AssertJSONMissingPath("outcome")
	client.PostJSON(methodsURL, call("form.check", "action", map[string]any{}, map[string]any{})).AssertOK().AssertJSONStructure(map[string]any{"errors": []any{"title"}}).
		AssertJSONPath("outcome", "halt").AssertJSONPath("result", nil)
	client.PostJSON(methodsURL, call("form.edit", "applySurface", arguments, state)).AssertOK().AssertJSONPath("result.result", "DRAFT").AssertJSONPath("errors", map[string]any{})
	client.PostJSON(methodsURL, call("form.check", "action", map[string]any{}, state)).AssertOK().AssertJSONPath("result", "DRAFT").AssertJSONPath("errors", map[string]any{})
	if submitted != nil {
		t.Error("the parent submitted")
	}
}

func TestParentValidationRunsPendingAncestorHooksOnceAndResolvesTheActionAgain(t *testing.T) {
	var events []string
	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{
		filament.NewSection("Address").Schema([]filament.Component{
			filament.NewTextInput("country").AfterStateUpdated(func(*filament.Context) error {
				events = append(events, "field")

				return nil
			}),
			filament.NewTextInput("city").Required(true),
			filament.NewSection("Actions").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				city := ctx.String("city")
				if city == "Unavailable" {
					return nil, nil
				}

				return []filament.Component{filament.NewAction("review").RequiresConfirmation(true).ValidateParentForm(true).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						events = append(events, "review "+city)
						ctx.Set("city", "Reviewed")

						return ctx.ParentData()["city"], nil
					}))}, nil
			}).AfterStateUpdated(func(*filament.Context) error {
				events = append(events, "actions")

				return nil
			}),
		}).AfterStateUpdated(func(ctx *filament.Context) error {
			events = append(events, "address")
			ctx.Set("city", strings.TrimPrefix(ctx.String("city"), "Old"))

			return nil
		}),
	}))
	state := map[string]any{"country": "France", "city": "Old"}
	request := call("form.review", "action", nil, state)
	request["updated"] = []string{"country"}
	for _, method := range []string{"validateParentForm", "action"} {
		events = nil
		request["method"] = method
		state["city"] = "Old"
		client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("outcome", "halt").AssertJSONStructure(map[string]any{"errors": []any{"city"}})
		assertJSONEqual(t, events, []string{"field", "address"})
		state["city"] = "OldUnavailable"
		client.PostJSON(methodsURL, request).AssertNotFound()
	}
	events = nil
	state["city"] = "OldParis"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result", "Paris").AssertJSONPath("state.city", "Reviewed")
	assertJSONEqual(t, events, []string{"field", "address", "review Paris", "actions"})
}

func TestAnActionCannotChangeItsParentValidationRequirementDuringPendingHooks(t *testing.T) {
	toggle := func(ctx *filament.Context) error {
		ctx.Set("validate", strconv.FormatBool(ctx.String("validate") != "true"))

		return nil
	}
	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{
		filament.NewTextInput("validate"),
		filament.NewTextInput("field").AfterStateUpdated(toggle),
		filament.NewSection("Details").Schema([]filament.Component{filament.NewTextInput("nested")}).AfterStateUpdated(toggle),
		filament.NewActionGroup("tools").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			return []filament.Component{filament.NewAction("review").ValidateParentForm(ctx.String("validate") == "true").
				Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) {
					t.Error("replacement action executed")

					return true, nil
				}))}, nil
		}),
	}))
	for _, test := range []struct{ path, validate string }{{"field", "true"}, {"field", "false"}, {"nested", "true"}} {
		request := call("form.tools.review", "action", nil, map[string]any{"validate": test.validate, test.path: "changed"})
		request["updated"] = []string{test.path}
		client.PostJSON(methodsURL, request).AssertNotFound()
	}
}

func TestAnActionFormReplacesItsBindingsAndDecodesOnlyTransformedInput(t *testing.T) {
	type input struct {
		Name string `json:"name"`
	}
	handler := filament.NewWriteMethod(func(ctx *filament.Context, data input) (string, error) {
		title, _ := ctx.MountArguments()["name"].(string)
		ctx.Set("name", data.Name+"/"+title)

		return ctx.String("name"), nil
	})
	modal := filament.NewModal().Lazy(false)
	editor := filament.NewAction("edit").Action(handler).Schema([]filament.Component{filament.NewTextInput("old")}).
		FillForm(map[string]any{"old": "old"}).FillForm(map[string]any(nil)).
		Schema([]filament.Component{filament.NewTextInput("name").Required(true).SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			name, _ := value.(string)
			return strings.ToUpper(name), nil
		})}).RequiresConfirmation(true).RequiresConfirmation(false).Modal(modal)
	link := filament.NewAction("view").Modal(modal).Action(handler).Close().Submit().URL("/admin").IconButton().Link()
	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{filament.NewTextInput("name"), editor, link}))
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.1.surfaces.modal.content.fill").
		AssertProp("page.schema.0.schema.2.surfaces.modal.action", true).AssertProp("page.schema.0.schema.2.props.presentation", "link").AssertPropMissing("page.schema.0.schema.2.props.submit")
	arguments := map[string]any{"surface": "modal", "key": "modal", "mount": map[string]any{"name": "mount"}, "request": call("form", "submit", map[string]any{"name": "argument"}, map[string]any{"name": "draft"})}
	client.PostJSON(methodsURL, call("form.edit", "applySurface", arguments, map[string]any{"name": "owner"})).AssertOK().AssertJSONPath("result.result", "DRAFT/mount").AssertJSONPath("result.submitted.state.name", "draft").AssertJSONPath("state.name", "DRAFT/mount")
}

func TestAnActionFillsItsFormFromTheOpeningOwnerThroughFieldConversions(t *testing.T) {
	calls := 0
	editor := filament.NewAction("edit").FillForm(map[string]any{"old": "unused"}).
		FillForm(func(ctx *filament.Context) (map[string]any, error) {
			calls++
			suffix, _ := ctx.MountArguments()["suffix"].(string)

			return map[string]any{"name": ctx.String("title") + suffix}, nil
		}).
		Schema([]filament.Component{filament.NewTextInput("name").FillUsing(func(_ *filament.Context, value any) (any, error) {
			name, _ := value.(string)
			return strings.ToUpper(name), nil
		})}).
		Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil }))
	client := newPage(t, filament.NewForm("settings").Schema([]filament.Component{filament.NewTextInput("title"), editor}))
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.1.surfaces.modal.content").AssertProp("page.schema.0.schema.1.props.action", nil)
	if calls != 0 {
		t.Errorf("got %d fill calls before opening, want 0", calls)
	}
	arguments := map[string]any{"surface": "modal", "mount": map[string]any{"suffix": "!"}}
	client.PostJSON(methodsURL, call("settings.edit", "prepareSurface", arguments, map[string]any{"title": "draft"})).AssertOK().
		AssertJSONMissingPath("result.fill").AssertJSONPath("result.schema.0.props.state.name", "DRAFT!")
	if calls != 1 {
		t.Errorf("got %d fill calls after opening, want 1", calls)
	}
}

func TestFormOwnedSurfacesSeparateMatchingFormKeysAndRollBackRejectedHandoffs(t *testing.T) {
	type input struct {
		Name string `json:"name"`
	}
	type profile struct{ Name string }
	editor := filament.NewForm("form").FillUsing(func(ctx *filament.Context) (any, error) {
		if ctx.SubjectType() != nil || ctx.Request() == nil {
			t.Error("editor inherited a subject or lost the request")
		}

		return ctx.MountArguments(), nil
	}).Schema([]filament.Component{filament.NewTextInput("name").Required(true)}).
		SubmitResultUsing(func(ctx *filament.Context, data input) (string, error) {
			ctx.Set("name", "mutated")
			return strings.ToUpper(data.Name), nil
		})
	modal := filament.NewModal().Heading(func(ctx *filament.Context) (string, error) {
		record, err := ctx.Subject[profile]()
		if err != nil || record == nil {
			return "", err
		}

		return record.Name + "/" + ctx.String("name"), nil
	}).Schema([]filament.Component{editor}).ApplyUsing("form", func(ctx *filament.Context, data input, result any) (any, error) {
		ctx.Set("name", result)
		if err := ctx.ReplaceSubject(&profile{Name: data.Name}); err != nil {
			return nil, err
		}
		if data.Name == "reject" {
			var invalid validation.Errors
			invalid.Add("name", "Rejected")

			return nil, &web.InputError{Fields: invalid}
		}

		return result, nil
	})
	client := newPage(t, filament.NewForm("form").Subject(filament.NewSubject[profile]().ResolveUsing(func(*filament.Context) (*profile, error) { return &profile{Name: "owner"}, nil })).
		Surface("editor", modal).Schema([]filament.Component{filament.NewTextInput("name").Default("initial")}))
	state := map[string]any{"name": "draft"}
	arguments := map[string]any{"surface": "editor", "key": "editor", "mount": map[string]any{"name": "mounted"}}
	client.PostJSON(methodsURL, call("form", "prepareSurface", arguments, state)).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "mounted")
	arguments["request"] = call("form", "submit", map[string]any{}, map[string]any{"name": "reject"})
	client.PostJSON(methodsURL, call("form", "applySurface", arguments, state)).AssertOK().AssertJSONPath("result.errors.name", "Rejected").AssertJSONMissingPath("state").AssertJSONPath("surfaces.editor.props.heading", "owner/draft")
	arguments["request"] = call("form", "submit", map[string]any{}, map[string]any{"name": "saved"})
	client.PostJSON(methodsURL, call("form", "applySurface", arguments, state)).AssertOK().AssertJSONPath("state.name", "SAVED").AssertJSONPath("result.submitted.state.name", "saved").AssertJSONPath("surfaces.editor.props.heading", "saved/SAVED")
}

func TestARejectedHandoffKeepsTheEditorDraftAndRollsBackTheOwnerAtEitherItemLimit(t *testing.T) {
	for _, test := range []struct {
		name   string
		limit  int
		shared bool
	}{{"form", 1, false}, {"shared repeater", 2, true}} {
		t.Run(test.name, func(t *testing.T) {
			fields := []filament.Component{filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("name")})}
			if test.shared {
				fields = append(fields, filament.NewRepeater("members").Key("roles").ItemLimit(1).Schema([]filament.Component{filament.NewTextInput("role")}))
			}
			invite := filament.NewAction("invite").Schema([]filament.Component{
				filament.NewTextInput("name").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("slug", strings.ToLower(ctx.String("name")))

					return nil
				}),
				filament.NewTextInput("slug"), filament.NewTextInput("guest"),
			}).Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]any) (bool, error) {
				members := map[string]any{"first": map[string]any{"name": data["slug"]}}
				if data["guest"] != nil {
					members["second"] = map[string]any{"name": data["guest"]}
				}
				ctx.Set("members", members)
				ctx.ReplaceAction("review", nil)

				return true, nil
			}))
			client := newPage(t, filament.NewForm("settings").ItemLimit(test.limit).Schema(append(fields, invite)))
			state := map[string]any{"name": "Grace", "slug": "", "guest": "Ada"}
			child := call("form", "submit", map[string]any{}, state)
			child["updated"] = []string{"name"}
			request := call("settings.invite", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": child}, map[string]any{"members": []string{}})
			client.PostJSON(methodsURL, request).AssertOK().AssertJSONMissingPath("state.members").AssertJSONMissingPath("result.submitted").
				AssertJSONMissingPath("result.completion").AssertJSONMissingPath("result.replacement").
				AssertJSONPath("result.formErrors.0", "The change exceeds the form item limit.").AssertJSONPath("result.state.slug", "grace")
			state["slug"], state["guest"] = "grace", ""
			child["updated"] = []string{"guest"}
			client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.completion.close", true).AssertJSONPath("state.members", []string{"first"}).
				AssertJSONPath("result.replacement", map[string]any{"action": "review"})
		})
	}
}

func TestOnlyCompletedActionFormWritesReportASaveWhenEncodingFails(t *testing.T) {
	writes := 0
	rename := filament.NewAction("rename").Schema([]filament.Component{filament.NewTextInput("title")}).
		Action(filament.NewWriteMethod(func(_ *filament.Context, data map[string]string) (any, error) {
			if data["title"] == "Taken" {
				var invalid validation.Errors
				invalid.Add("title", "Unavailable")

				return nil, &web.InputError{Fields: invalid}
			}
			writes++

			return make(chan int), nil
		}))
	client := newPage(t, filament.NewForm("owner").Schema([]filament.Component{rename}))
	state := map[string]any{"title": "Taken"}
	request := call("owner.rename", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, state)}, nil)
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.errors.title", "Unavailable").AssertJSONMissingPath("result.savedWithoutReload")
	state["title"] = "New"
	response := client.PostJSON(methodsURL, request).AssertOK().AssertExactJSON(map[string]any{"result": map[string]any{"result": nil, "savedWithoutReload": true}})
	if writes != 1 || len(response.Reported) != 1 {
		t.Fatalf("got %d writes and %d reports, want one each", writes, len(response.Reported))
	}
}

func TestNestedSavesSurviveHandoffAndEncodingFailuresWithoutReturningDrafts(t *testing.T) {
	for _, stage := range []string{"handoff", "encode"} {
		t.Run(stage, func(t *testing.T) {
			saves := 0
			editor := filament.NewForm("editor").SubmitUsing(func(*filament.Context, struct{}) error {
				saves++

				return nil
			})
			modal := filament.NewModal().Schema([]filament.Component{editor}).ApplyUsing("editor", func(ctx *filament.Context, _ struct{}, _ any) (any, error) {
				ctx.Set("name", "Private")
				if stage == "handoff" {
					return nil, web.Errorf(http.StatusForbidden, "Denied")
				}

				return make(chan int), nil
			})
			owner := filament.NewForm("owner").Schema([]filament.Component{filament.NewTextInput("name")}).Surface("edit", modal)
			client := newPage(t, filament.NewAction("open").Modal(filament.NewModal().Schema([]filament.Component{owner})))
			apply := call("owner", "applySurface", map[string]any{"surface": "edit", "key": "edit", "request": call("editor", "submit", map[string]any{}, map[string]any{})}, map[string]any{})
			response := client.PostJSON(methodsURL, call("open", "surface", map[string]any{"surface": "modal", "key": "modal", "request": apply}, nil)).AssertOK().
				AssertExactJSON(map[string]any{"result": map[string]any{"result": map[string]any{"result": nil, "savedWithoutReload": true}}})
			if saves != 1 || len(response.Reported) != 1 {
				t.Fatalf("got %d saves and %d reports, want one each", saves, len(response.Reported))
			}
		})
	}
}

func TestReadingAndDisabledOwnersCannotTunnelNestedWrites(t *testing.T) {
	modal := filament.NewModal().Schema([]filament.Component{filament.NewForm("child").Schema([]filament.Component{filament.NewAction("write").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { t.Error("unexpected write"); return false, nil }))})})
	client := newPage(t, filament.NewForm("parent").Schema([]filament.Component{
		filament.NewTextInput("field").Surface("details", modal), filament.NewAction("locked").Disabled(true).Surface("details", modal),
	}))
	arguments := map[string]any{"surface": "details", "key": "details", "request": call("child.write", "action", map[string]any{}, map[string]any{})}
	client.PostJSON(methodsURL, call("parent.field", "readSurface", arguments, nil)).AssertForbidden()
	client.PostJSON(methodsURL, call("parent.locked", "surface", arguments, nil)).AssertForbidden()
	client.PostJSON(methodsURL, call("parent.field", "applySurface", arguments, nil)).AssertForbidden()
	arguments["request"] = call("child", "submit", map[string]any{}, map[string]any{})
	client.PostJSON(methodsURL, call("parent.field", "readSurface", arguments, nil)).AssertForbidden()
	arguments["request"] = map[string]any{"component": "child", "method": "submit", "arguments": map[string]any{}, "state": nil}
	client.PostJSON(methodsURL, call("parent.field", "surface", arguments, nil)).AssertStatus(http.StatusUnprocessableEntity)
}

func TestAnActionBelongsToTheFormWithTheLongestMatchingPrefix(t *testing.T) {
	client := newPage(t, filament.NewForm("settings"), filament.NewForm("settings.profile").Schema([]filament.Component{
		filament.NewTextInput("name"),
		filament.NewAction("preview").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
			return ctx.String("name"), nil
		})),
	}))
	client.PostJSON(methodsURL, call("settings.profile.preview", "action", nil, map[string]any{"name": "Ada"})).AssertOK().AssertJSONPath("result", "Ada")
}

func TestModalAndActionTargetKeysCannotBeEmpty(t *testing.T) {
	for name, configure := range map[string]func(){
		"modal":       func() { filament.NewModal().Key("") },
		"action form": func() { filament.NewAction("review").ParentForm("") },
		"group form":  func() { filament.NewActionGroup("tools").ParentForm("") },
		"success":     func() { filament.NewAction("delete").CancelParentActions("") },
		"dismissal":   func() { filament.NewAction("delete").CancelParentActionsOnClose("") },
		"replacement": func() { new(filament.Context).ReplaceAction("", nil) },
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Error("an empty key was accepted")
				}
			}()
			configure()
		})
	}
}

func TestOnlyDialogActionsCanOmitTheirTriggerWithoutHidingTheDialog(t *testing.T) {
	client := newPage(t,
		filament.NewAction("review").Trigger(false).Schema([]filament.Component{filament.NewText("Preview")}),
		filament.NewAction("confirm").RequiresConfirmation(true).Trigger(false).Trigger(true),
		filament.NewAction("visit").Trigger(false).URL("/admin"),
		filament.NewAction("hidden").ModalHeading("Hidden").Hidden(true),
	)
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.trigger", false).
		AssertProp("page.schema.0.surfaces.modal.key", "modal").AssertPropMissing("page.schema.1.props.trigger").
		AssertPropMissing("page.schema.2.props.trigger").AssertProp("page.schema.3.hidden", true)
	client.PostJSON(methodsURL, call("review", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().
		AssertJSONPath("result.schema.0.props.content", "Preview")
	client.PostJSON(methodsURL, call("hidden", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertNotFound()
}

func TestConfirmationIsIndependentOfModalSettingsAndCannotBypassRequiredInput(t *testing.T) {
	modal := filament.NewModal().Heading("Custom").Schema(filament.NewSchema(nil).Columns(2)).Lazy(false)
	unused := func(*filament.Context) (bool, error) { panic("unused confirmation ran") }
	client := newPage(t, filament.NewSection("Tools").Key("tools").Schema([]filament.Component{
		filament.NewAction("open").URL("/admin").Modal(modal).ModalHeading("Open?").RequiresConfirmation(false).
			CancelParentActions(true).CancelParentActions(false).CancelParentActionsOnClose("editor").CancelParentActionsOnClose(false),
		filament.NewAction("leave").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil })).RequiresConfirmation(true).ModalHeading("Old").Modal(modal).
			CancelParentActions(true).CancelParentActionsOnClose("editor"),
		filament.NewAction("edit").Schema(filament.NewSchema([]filament.Component{filament.NewTextInput("title")}).Columns(3)).Modal(modal).RequiresConfirmation(unused).
			Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil })),
		filament.NewAction("help").RequiresConfirmation(unused).Modal(filament.NewModal().Lazy(false)).Schema([]filament.Component{filament.NewText("Details")}),
		filament.NewAction("next").URL("/next").RequiresConfirmation(unused).Modal(filament.NewModal().Schema([]filament.Component{filament.NewText("Details")})),
		filament.NewAction("direct").URL("/home").RequiresConfirmation(false),
	}))
	const root = "page.schema.0.schema."
	client.Get(editPage).AssertOK().AssertProp(root+"0.props.url", "/admin").
		AssertProp(root+"0.props.requiresConfirmation", false).AssertProp(root+"0.surfaces.modal.props.heading", "Open?").
		AssertPropMissing(root+"0.props.cancelParentActions").AssertPropMissing(root+"0.props.cancelParentActionsOnClose").
		AssertProp(root+"1.surfaces.modal.props.heading", "Custom").AssertProp(root+"1.props.actionName", "leave").AssertProp(root+"1.props.requiresConfirmation", true).
		AssertProp(root+"1.props.cancelParentActions", true).AssertProp(root+"1.props.cancelParentActionsOnClose", "editor").
		AssertProp(root+"2.props.actionName", "edit").AssertProp(root+"2.surfaces.modal.applyForm", "form").AssertPropMissing(root+"2.props.requiresConfirmation").
		AssertPropMissing(root+"2.surfaces.modal.content.schemaLayout").AssertProp(root+"2.surfaces.modal.content.schema.0.schemaLayout.columns.lg", 3).
		AssertProp(root+"3.surfaces.modal.content.schema.0.type", "text").AssertProp(root+"3.surfaces.modal.applyForm", nil).AssertPropMissing(root + "3.props.requiresConfirmation").
		AssertPropMissing(root + "4.props.requiresConfirmation").AssertPropMissing(root + "5.props.surface").AssertPropMissing(root + "5.props.actionName")
}

func TestConditionalConfirmationAndFlatModalSettingsUseTheOpeningScope(t *testing.T) {
	client := newPage(t, filament.NewForm("settings").Schema([]filament.Component{
		filament.NewTextInput("title").Default("Draft"),
		filament.NewAction("leave").URL("/home").RequiresConfirmation(filament.State("title").Is("Draft")).
			ModalDescription(func(ctx *filament.Context) (string, error) { return ctx.String("title"), nil }).
			SlideOver(true).ModalSubmitActionLabel("Leave").ModalCancelActionLabel("Stay").
			ModalCancelActionUsing(func(*filament.Action) *filament.Action { return nil }).
			ExtraModalFooterActions(filament.NewAction("preview").URL("/preview")).
			ModalSubmitActionUsing(func(action *filament.Action) *filament.Action { return action.Link() }),
		filament.NewAction("save").Submit().RequiresConfirmation(func(ctx *filament.Context) (bool, error) { return ctx.String("title") != "Draft", nil }),
	}))
	const action = "page.schema.0.schema.1."
	const modal = action + "surfaces.modal."
	client.Get(editPage).AssertOK().AssertProp(action+"props.requiresConfirmation", true).AssertProp(action+"expressions.requiresConfirmation.eq.0.state", "title").
		AssertProp(modal+"props.description", "Draft").AssertProp(modal+"props.slideOver", true).
		AssertProp(modal+"props.submitActionLabel", "Leave").AssertProp(modal+"props.cancelActionLabel", "Stay").
		AssertProp(modal+"content.schema.0.schema.0.key", "footer.preview").AssertProp(modal+"content.schema.0.schema.1.props.presentation", "link").
		AssertProp("page.schema.0.schema.2.props.requiresConfirmation", false)
}

func TestOnlyUsedDefaultFooterActionsAreCustomizedAndKeepTheirKeys(t *testing.T) {
	unused := func(*filament.Action) *filament.Action { t.Error("unused customizer ran"); return nil }
	remove := func(*filament.Action) *filament.Action { return nil }
	client := newPage(t,
		filament.NewAction("save").Submit().Modal(filament.NewModal().
			CancelActionUsing(unused).CancelActionUsing(remove).SubmitActionLabel("Save").
			SubmitActionUsing(func(action *filament.Action) *filament.Action { return action.Key("changed").Label("Publish") })),
		filament.NewAction("help").Modal(filament.NewModal().SubmitActionUsing(unused)),
		filament.NewAction("leave").URL("/admin").Modal(filament.NewModal().
			Footer([]filament.Component{filament.NewAction("done").Close()}).
			CancelActionUsing(unused).SubmitActionUsing(unused).ExtraFooterActions(filament.NewAction("done"))),
		filament.NewAction("review").Submit().Modal(filament.NewModal().SubmitActionUsing(remove)),
	)
	const footer = ".surfaces.modal.content.schema.0.schema."
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0"+footer+"0.key", "footer.submit").AssertProp("page.schema.0"+footer+"0.props.submit", true).
		AssertProp("page.schema.0"+footer+"0.props.label", "Publish").AssertPropMissing("page.schema.0"+footer+"0.props.modalLabel").
		AssertProp("page.schema.1"+footer+"0.props.label", "Close").AssertPropMissing("page.schema.1"+footer+"1").
		AssertProp("page.schema.2"+footer+"0.key", "footer.done").AssertPropMissing("page.schema.2"+footer+"1").
		AssertProp("page.schema.3"+footer+"0.props.modalLabel", "cancel").AssertPropMissing("page.schema.3" + footer + "1")
}

func TestModalFooterActionsUseTheChosenLocalFormWithoutChangingSharedSchemas(t *testing.T) {
	editor := filament.NewForm("editor").Schema([]filament.Component{filament.NewTextInput("title").Required(true)})
	other := filament.NewForm("other").Schema([]filament.Component{filament.NewTextInput("title").Default("Other").Required(true)})
	group := filament.NewActionGroup("tools").ParentForm(false).ParentForm("details.other").
		Disabled(filament.State("title").Is("Locked")).Hidden(filament.State("title").Is("Hidden")).
		Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			return []filament.Component{
				filament.NewAction("review").Label(ctx.String("title")).RequiresConfirmation(true).ValidateParentForm(true).
					Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						ctx.ReplaceAction("preview", nil)
						ctx.Set("title", "Reviewed")

						return ctx.ParentData()["title"], nil
					})),
				filament.NewAction("preview").Trigger(false).ModalHeading("Preview"),
			}, nil
		})
	reset := filament.NewAction("reset").ParentForm("missing").ParentForm(true).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
			return ctx.String("title"), nil
		}))
	modal := filament.NewModal().Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		if ctx.MountArguments()["omit"] == true {
			return []filament.Component{editor}, nil
		}

		return []filament.Component{editor, filament.NewSection("Details").Key("details").Schema([]filament.Component{other})}, nil
	}).ApplyUsing("editor", func(*filament.Context, struct{}, any) (any, error) { return nil, nil })
	client := newPage(t,
		filament.NewAction("edit").Modal(modal).ExtraModalFooterActions(reset, group, filament.NewAction("another").Submit()),
		filament.NewAction("plain").Modal(filament.NewModal().Schema([]filament.Component{editor}).Footer([]filament.Component{reset})),
	)
	arguments := map[string]any{"surface": "modal", "key": "modal"}
	client.PostJSON(methodsURL, call("edit", "prepareSurface", arguments, nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.1.schema.0.key", "editor.modalFooter.reset").
		AssertJSONPath("result.schema.1.schema.0.schema.1.schema.0.schema.0.props.label", "Other").
		AssertJSONPath("result.schema.2.schema.1.props.form", "editor").
		AssertJSONPath("result.schema.2.schema.2.props.action", "details.other.modalFooter.tools").
		AssertJSONPath("result.schema.2.schema.3.props.submit", true)
	client.PostJSON(methodsURL, call("plain", "prepareSurface", arguments, nil)).AssertOK().
		AssertJSONMissingPath("result.schema.0.schema.1").AssertJSONPath("result.schema.1.schema.0.type", "button")
	state := map[string]any{"title": "Draft"}
	arguments["request"] = call("editor.modalFooter.reset", "action", map[string]any{}, state)
	client.PostJSON(methodsURL, call("edit", "surface", arguments, nil)).AssertOK().AssertJSONPath("result.result", "Draft")
	client.PostJSON(methodsURL, call("plain", "surface", arguments, nil)).AssertNotFound()
	arguments["request"] = call("footer.reset", "action", map[string]any{}, state)
	client.PostJSON(methodsURL, call("plain", "surface", arguments, nil)).AssertOK().AssertJSONPath("result.result", "")
	client.PostJSON(methodsURL, call("edit", "surface", arguments, nil)).AssertNotFound()
	const review = "details.other.modalFooter.tools.review"
	arguments["request"] = call(review, "action", map[string]any{}, state)
	client.PostJSON(methodsURL, call("edit", "surface", arguments, nil)).AssertOK().AssertJSONPath("result.result", "Draft").
		AssertJSONPath("result.state.title", "Reviewed").AssertJSONPath("result.replacement.action", "preview")
	arguments["request"] = call(review, "validateParentForm", map[string]any{}, state)
	client.PostJSON(methodsURL, call("edit", "readSurface", arguments, nil)).AssertForbidden()
	state["title"] = "Locked"
	client.PostJSON(methodsURL, call("edit", "surface", arguments, nil)).AssertForbidden()
	state["title"] = "Hidden"
	client.PostJSON(methodsURL, call("edit", "surface", arguments, nil)).AssertNotFound()
	arguments["mount"] = map[string]any{"omit": true}
	client.PostJSON(methodsURL, call("edit", "prepareSurface", arguments, nil)).AssertStatus(http.StatusInternalServerError)
}

func TestAnIndependentFooterGroupCannotValidateAFormFromItsDynamicChildren(t *testing.T) {
	group := filament.NewActionGroup("tools").ParentForm(false).Schema(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{filament.NewAction("review").ValidateParentForm(true).
			Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil }))}, nil
	})
	client := newPage(t, filament.NewAction("edit").Schema([]filament.Component{filament.NewTextInput("title")}).
		Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil })).ExtraModalFooterActions(group))
	response := client.PostJSON(methodsURL, call("edit", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertStatus(http.StatusInternalServerError)
	if len(response.Reported) != 1 || !strings.Contains(response.Reported[0].Error(), "requires a surrounding form") {
		t.Errorf("got %v, want a missing parent form error", response.Reported)
	}
}

func TestServerDisabledAncestorsLockAnAction(t *testing.T) {
	action := filament.NewAction("more").Disabled(filament.State("title").Is("Locked")).Modal(filament.NewModal())
	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{
		filament.NewTextInput("title"),
		filament.NewSection("Actions").Disabled(true).Schema([]filament.Component{action}),
	}))
	const button = "page.schema.0.schema.1.schema.0"
	client.Get(editPage).AssertOK().AssertProp(button+".props.disabled", true).
		AssertPropMissing(button+".expressions.disabled").AssertProp(button+".surfaces.modal.key", "modal")
	client.PostJSON(methodsURL, call("form.more", "prepareSurface", map[string]any{"surface": "modal", "key": "modal"}, nil)).AssertOK()
}

func TestOnlyRetainedRepeaterMethodsAdvertiseTheirOperation(t *testing.T) {
	confirm := func(action *filament.Action) *filament.Action { return action.RequiresConfirmation(true) }
	rows := filament.NewRepeater("members").AddBetween(true).AddActionUsing(confirm).AddBetweenActionUsing(confirm).
		MoveUpActionUsing(confirm).MoveDownActionUsing(confirm).DuplicateActionUsing(confirm).DeleteActionUsing(confirm).
		Schema([]filament.Component{filament.NewTextInput("name")})
	custom := filament.NewRepeater("custom").AddActionUsing(func(action *filament.Action) *filament.Action {
		return action.Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil }))
	})
	editor := filament.NewRepeater("editor").AddActionUsing(func(action *filament.Action) *filament.Action {
		return action.Schema([]filament.Component{filament.NewTextInput("name")})
	})
	client := newPage(t, filament.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []any{map[string]any{"name": "Grace"}}}, nil
	}).Schema([]filament.Component{rows, custom, editor}))
	const root = "page.schema.0.schema."
	page := client.Get(editPage).AssertOK().AssertProp(root+"0.schema.0.schema.0.props.action.repeaterOperation", "add").
		AssertPropMissing(root+"1.schema.0.schema.0.props.action.repeaterOperation").AssertProp(root+"2.schema.0.schema.0.props.action", nil)
	for index, operation := range []string{"moveUp", "moveDown", "duplicate", "delete", "addBetween"} {
		page.AssertProp(root+"0.schema.1.schema."+strconv.Itoa(index)+".schema.0.props.action.repeaterOperation", operation)
	}
}

func TestCustomizedRepeaterButtonsRunInTheirOwnScopeAndIgnoreOtherTargets(t *testing.T) {
	configure := func(action *filament.Action) *filament.Action { return action.RequiresConfirmation(true) }
	rows := filament.NewRepeater("members").AddBetween(true).AddActionUsing(configure).AddBetweenActionUsing(configure).
		MoveUpActionUsing(configure).MoveDownActionUsing(configure).DuplicateActionUsing(configure).
		DeleteActionUsing(func(*filament.Action) *filament.Action { t.Error("replaced callback ran"); return nil }).
		DeleteActionUsing(func(ctx *filament.Context, action *filament.Action) (filament.Component, error) {
			return action.Label(ctx.ItemKey()).Disabled(ctx.ItemIndex() == 0), nil
		}).Schema([]filament.Component{filament.NewTextInput("name")})
	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{rows}))
	state := map[string]any{"members": []string{"a", "b"}, "members.a.name": "Ada", "members.b.name": "Grace"}
	for _, test := range []struct {
		operation string
		order     string
	}{
		{"@add", "ab*"}, {"a.@addBetween", "a*b"}, {"b.@moveUp", "ba"}, {"a.@moveDown", "ba"}, {"a.@duplicate", "a*b"}, {"b.@delete", "a"},
	} {
		response := client.PostJSON(methodsURL, call("form.members."+test.operation+"Button.button", "action", map[string]any{"item": "a"}, state)).AssertOK().AssertJSONPath("result", true).JSON[map[string]any]()
		changes, _ := response["state"].(map[string]any)
		keys, _ := changes["members"].([]any)
		if len(keys) != len(test.order) {
			t.Fatalf("%s got %v, want %q", test.operation, keys, test.order)
		}
		for index, key := range test.order {
			if key != '*' && keys[index] != string(key) {
				t.Errorf("%s got %v, want %q", test.operation, keys, test.order)
			}
		}
	}
	client.PostJSON(methodsURL, call("form.members.a.@deleteButton.button", "action", nil, state)).AssertForbidden()
	client.PostJSON(methodsURL, call("form.members.b.@moveDownButton.button", "action", nil, state)).AssertForbidden()
}

func TestDirectAndCustomizedRepeaterMethodsCheckTheTargetItem(t *testing.T) {
	allowed := func(ctx *filament.Context) (bool, error) {
		return ctx.ItemKey() == "addButton" && ctx.ItemIndex() == 1 && ctx.String("name") == "Ada", nil
	}
	configure := func(action *filament.Action) *filament.Action { return action.RequiresConfirmation(true) }
	rows := filament.NewRepeater("members").Deletable(allowed).Duplicable(allowed).
		AddActionUsing(configure).DeleteActionUsing(configure).DuplicateActionUsing(configure).
		Schema([]filament.Component{filament.NewTextInput("name")})
	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{rows}))
	state := map[string]any{"members": []string{"other", "addButton"}, "members.addButton.name": "Ada"}
	for _, test := range []struct {
		operation string
		count     int
	}{{"delete", 1}, {"duplicate", 3}} {
		for _, request := range []map[string]any{
			call("form.members", test.operation, map[string]any{"item": "addButton"}, state),
			call("form.members.addButton.@"+test.operation+"Button.button", "action", nil, state),
		} {
			response := client.PostJSON(methodsURL, request).AssertOK().JSON[map[string]any]()
			changes, _ := response["state"].(map[string]any)
			keys, _ := changes["members"].([]any)
			if len(keys) != test.count {
				t.Errorf("%s got %v, want %d items", test.operation, keys, test.count)
			}
		}
	}
}
