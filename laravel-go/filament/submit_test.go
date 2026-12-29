package filament_test

import (
	"net/http"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/validation/rule"
)

func TestTheSubmitActionReadsLiveFormStateAndKeepsTheFormHandler(t *testing.T) {
	var submitted map[string]any
	configured := 0
	client := newPage(t, recordingForm(&submitted).
		Schema(filament.NewSchema(forms.NewTextInput("name").Default("Asha").Live(true).Required(true))).
		SubmitAction(func(action *actions.Action) *actions.Action { return action.Color(filament.ColorDanger) }).
		SubmitAction(func(action *actions.Action) *actions.Action {
			configured++
			action.Key("changed").Label(func(ctx *filament.Context) (string, error) {
				return "Save " + ctx.String("name"), nil
			}).RequiresConfirmation(true)

			return nil
		}).
		SubmitActionLabel("Save profile"))
	const action = "page.schema.0.schema.1.schema.0."
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.submitActionLabel", nil).
		AssertProp(action+"key", "form.submitAction.submit").AssertProp(action+"props.submit", true).
		AssertProp(action+"props.label", "Save Asha").AssertPropMissing(action+"props.color").
		AssertProp(action+"surfaces.modal.props.heading", "Save Asha")
	state := map[string]any{"name": "Ben"}
	client.PostJSON(methodsURL, update("name", state)).AssertOK().
		AssertJSONPath("schema.1.schema.0.props.label", "Save Ben").
		AssertJSONPath("schema.1.schema.0.surfaces.modal.props.heading", "Save Ben")
	assertErrors(t, submit(client, map[string]any{"name": ""}), "name")
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, submitted, state)
	if configured != 1 {
		t.Fatalf("got %d submit action configurations, want 1", configured)
	}
}

func TestOnlyTheLastSubmitActionIsConfiguredUnlessTheLabelIsEmpty(t *testing.T) {
	unused := func(*actions.Action) *actions.Action { t.Error("unused customizer ran"); return nil }
	client := newPage(t,
		forms.NewForm("reset").SubmitActionLabel("Send").SubmitAction(unused).SubmitAction(false).SubmitAction(true),
		forms.NewForm("hidden").SubmitAction(unused).SubmitActionLabel(""),
		forms.NewForm("removed").SubmitAction(unused).SubmitAction(false).SubmitActionLabel("Send"),
		forms.NewForm("restored").SubmitAction(false).SubmitAction(unused).
			SubmitAction(func(action *actions.Action) *actions.Action { return action.Link() }),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.submitActionLabel", "Send").AssertPropMissing("page.schema.0.schema.0").
		AssertProp("page.schema.1.props.submitActionLabel", nil).AssertPropMissing("page.schema.1.schema.0").
		AssertProp("page.schema.2.props.submitActionLabel", nil).AssertPropMissing("page.schema.2.schema.0").
		AssertProp("page.schema.3.schema.0.schema.0.props.label", "Save").AssertProp("page.schema.3.schema.0.schema.0.props.trigger", "link")
}

func TestFieldsCanHideWhatUsersTypeTransformTheirValueAndStayOutOfTheSubmission(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("password").
			Password().
			SubmitUsing(func(_ *filament.Context, value any) (any, error) {
				text, _ := value.(string)

				return "hashed:" + text, nil
			}).
			// An empty password keeps the current one.
			Submitted(func(ctx *filament.Context) (bool, error) {
				return strings.TrimSpace(ctx.String("password")) != "", nil
			}),
		forms.NewTextInput("confirmation").Password().Required(true).Submitted(false),
		forms.NewRepeater("drafts").DefaultItems(0).Submitted(false).Schema([]filament.Component{forms.NewTextInput("text")}),
	}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.type", "password")

	drafts := map[string]any{"drafts": []string{"a"}, "drafts.a.text": "Draft"}

	assertSubmitted(t, submit(client, holding(drafts, map[string]any{"password": "secret", "confirmation": "secret"})))
	assertJSONEqual(t, submitted, map[string]any{"password": "hashed:secret"})

	assertSubmitted(t, submit(client, holding(drafts, map[string]any{"password": "", "confirmation": "x"})))
	assertJSONEqual(t, submitted, map[string]any{})

	// A field that isn't submitted still validates.
	assertErrors(t, submit(client, map[string]any{"password": "secret", "confirmation": ""}), "confirmation")
}

func TestDisabledFieldsStartWithTheirDefaultAndADisabledRepeaterKeepsItsItems(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"locked": []any{map[string]any{"name": "Ada"}}}, nil
		}).
		Schema([]filament.Component{
			forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
				forms.NewTextInput("name"),
				forms.NewTextInput("role").Default("member").Disabled(true),
			}),
			forms.NewRepeater("locked").DefaultItems(0).Disabled(true).Schema([]filament.Component{forms.NewTextInput("name")}),
		}))

	// A new item's disabled field reaches the browser with its default.
	changes := client.PostJSON(methodsURL, call("form.members", "add", map[string]any{},
		map[string]any{"members": []string{}, "locked": []string{"0"}, "locked.0.name": "Ada"})).
		AssertOK().JSON[map[string]any]()["state"].(map[string]any)
	added := changes["members"].([]any)[0].(string)
	assertJSONEqual(t, changes["members."+added+".role"], "member")

	// On the next request, it keeps its default whatever the browser sends,
	// and items sent for a disabled repeater don't appear.
	assertSubmitted(t, submit(client, map[string]any{
		"members":                    []string{added},
		"members." + added + ".name": "Grace",
		"members." + added + ".role": "admin",
		"locked":                     []string{"0", "x"},
		"locked.0.name":              "Changed",
		"locked.x.name":              "Forged",
	}))
	assertJSONEqual(t, submitted, map[string]any{"members": []any{map[string]any{"name": "Grace"}}})

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"members": []string{}, "locked": []string{"0", "x"}, "locked.0.name": "Changed", "locked.x.name": "Forged"},
		"updated":   []string{"members"},
	}).AssertOK().AssertJSONMissingPath("state")
}

func TestASubmissionLeavesOutWhatIsntSubmittedWhereverItIs(t *testing.T) {
	for _, test := range []struct {
		name   string
		schema []filament.Component
		state  map[string]any
		want   map[string]any
	}{
		{
			// Fields may share a state path, and the value is submitted when any
			// of them submits it.
			name:   "a shared state path that one field submits",
			schema: []filament.Component{forms.NewTextInput("x").Submitted(false), forms.NewTextInput("x").Key("copy")},
			state:  map[string]any{"x": "kept"},
			want:   map[string]any{"x": "kept"},
		},
		{
			name: "dotted names that aren't submitted",
			schema: []filament.Component{
				forms.NewTextInput("title"),
				forms.NewTextInput("config.max").Disabled(true),
				forms.NewTextInput("config.moderated").Submitted(false),
			},
			state: map[string]any{"title": "Title", "config.max": "50", "config.moderated": "yes", "config": "forged"},
			want:  map[string]any{"title": "Title"},
		},
		{
			// A section's state path doesn't save an empty object.
			name: "a section whose fields aren't submitted",
			schema: []filament.Component{
				forms.NewTextInput("title"),
				schemas.NewSection("Config").StatePath("config").Schema([]filament.Component{
					forms.NewTextInput("max").Disabled(true),
					forms.NewTextInput("moderated").Hidden(true),
				}),
			},
			state: map[string]any{"title": "Title", "config.max": "50", "config.moderated": "yes"},
			want:  map[string]any{"title": "Title"},
		},
		{
			// Inside an item, fields read relative to it and a field that
			// isn't submitted or is hidden is left out.
			name: "the fields of a repeater's items",
			schema: []filament.Component{
				forms.NewTextInput("title"),
				forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
					forms.NewTextInput("name").SubmitUsing(func(ctx *filament.Context, value any) (any, error) {
						return ctx.String("name") + " at " + ctx.String("../../title"), nil
					}),
					forms.NewTextInput("secret").Submitted(false),
					forms.NewTextInput("gone").Hidden(true),
				}),
			},
			state: map[string]any{"title": "Acme", "members": []string{"a"}, "members.a.name": "Ada", "members.a.secret": "s", "members.a.gone": "g"},
			want:  map[string]any{"title": "Acme", "members": []any{map[string]any{"name": "Ada at Acme"}}},
		},
	} {
		t.Run(test.name, func(t *testing.T) {
			var submitted map[string]any

			client := newRawInputPage(t, recordingForm(&submitted).Schema(test.schema))
			assertSubmitted(t, submit(client, test.state))
			assertJSONEqual(t, submitted, test.want)
		})
	}
}

func TestAFieldHiddenByAFixedValueOrACallbackKeepsItsInitialValueForWhatReadsIt(t *testing.T) {
	hiddenByCallback := func(*filament.Context) (bool, error) { return true, nil }

	for _, test := range []struct {
		name     string
		approved filament.Component
		want     map[string]any
		seen     string
	}{
		{name: "hidden by a fixed value", approved: forms.NewTextInput("approved").Hidden(true), want: map[string]any{}},
		{name: "hidden by a callback", approved: forms.NewTextInput("approved").Hidden(hiddenByCallback), want: map[string]any{}},
		{
			name:     "inside a section hidden by a fixed value",
			approved: schemas.NewSection("Review").Hidden(true).Schema([]filament.Component{forms.NewTextInput("approved")}),
			want:     map[string]any{},
		},
		{
			name:     "inside a section hidden by a callback",
			approved: schemas.NewSection("Review").Hidden(hiddenByCallback).Schema([]filament.Component{forms.NewTextInput("approved")}),
			want:     map[string]any{},
		},
		{
			// The browser may show a field an expression hides, so the user
			// can change it.
			name:     "hidden by an expression",
			approved: forms.NewTextInput("approved").Hidden(filament.Value(true).IsTrue()),
			want:     map[string]any{"payout": "evil"},
			seen:     "yes",
		},
	} {
		t.Run(test.name, func(t *testing.T) {
			var (
				submitted map[string]any
				seen      string
			)

			client := newRawInputPage(t, recordingForm(&submitted).
				FillUsing(func(*filament.Context) (any, error) {
					return map[string]any{"approved": "", "payout": "safe"}, nil
				}).
				Schema([]filament.Component{
					test.approved,
					forms.NewTextInput("payout").Disabled(filament.State("approved").IsBlank()),
					forms.NewTextInput("note").Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
						seen = ctx.State.String("approved")

						return nil
					}),
				}))

			state := map[string]any{"approved": "yes", "payout": "evil", "note": ""}

			assertSubmitted(t, submit(client, state))
			assertJSONEqual(t, submitted, test.want)

			// A hook reads the same value.
			client.PostJSON(methodsURL, update("note", state)).AssertOK()

			if seen != test.seen {
				t.Fatalf("the hook read %q, want %q", seen, test.seen)
			}
		})
	}
}

func TestTheBrowserGetsNoValueForAFieldHiddenByAFixedValueOrACallback(t *testing.T) {
	var submitted map[string]any

	client := newPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{
				"name":     "Ada",
				"note":     "fixed-secret",
				"cost":     "callback-secret",
				"shown":    "expression-value",
				"locked":   "disabled-value",
				"internal": []any{map[string]any{"text": "item-secret"}},
				"audit":    map[string]any{"by": "section-secret"},
			}, nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("name").AfterStateUpdated(func(ctx *filament.Context) error {
				// A hook can't change a field the user can't, so the browser
				// doesn't get this either.
				ctx.Set("note", "hook-secret")

				return nil
			}),
			forms.NewTextInput("note").Hidden(true),
			forms.NewTextInput("cost").Hidden(func(*filament.Context) (bool, error) { return true, nil }),
			// The browser shows and hides a field an expression hides, and
			// shows a disabled one, so it gets their values.
			forms.NewTextInput("shown").Hidden(filament.State("name").Is("Grace")),
			forms.NewTextInput("locked").Disabled(true),
			forms.NewRepeater("internal").DefaultItems(0).Hidden(true).Schema([]filament.Component{forms.NewTextInput("text")}),
			schemas.NewSection("Audit").StatePath("audit").Hidden(true).Schema([]filament.Component{forms.NewTextInput("by")}),
		}))

	want := map[string]any{"name": "Ada", "shown": "expression-value", "locked": "disabled-value"}

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", want)

	// A change, and a submit, which loads the form again.
	response := client.PostJSON(methodsURL, update("name", map[string]any{"name": "Ada", "shown": "expression-value", "locked": "disabled-value"}))
	response.AssertOK().AssertJSONMissingPath("state")

	response = submit(client, map[string]any{"name": "Ada", "shown": "expression-value", "locked": "disabled-value"})
	assertSubmitted(t, response)
	response.AssertJSONPath("submitted.state", want)

	for _, body := range []string{client.Get(editPage).Body, response.Body} {
		if strings.Contains(body, "secret") {
			t.Fatalf("a hidden field's value reached the browser: %s", body)
		}
	}
}

func TestAnExpressionReadsAFieldHiddenByAFixedValueOrACallbackAsNil(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"secret": "x"}, nil }).
		Schema([]filament.Component{
			forms.NewTextInput("secret").Hidden(true),
			// The browser has no secret, so it shows the code, and so does
			// the server.
			forms.NewTextInput("code").Required(true).Hidden(filament.State("secret").IsFilled()),
			// Callbacks still read the secret.
			forms.NewTextInput("note").Placeholder(func(ctx *filament.Context) (string, error) {
				return ctx.String("secret"), nil
			}),
		}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.2.props.placeholder", "x")

	assertSubmitted(t, submit(client, map[string]any{"code": "typed", "note": ""}))
	assertJSONEqual(t, submitted, map[string]any{"code": "typed", "note": nil})

	assertErrors(t, submit(client, map[string]any{"code": "", "note": ""}), "code")
}

func TestAFieldLockedByAValueThatThenResetsIsUnlocked(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"plan": "pro", "nickname": "old"}, nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("plan").Hidden(true),
			forms.NewTextInput("nickname").Disabled(func(ctx *filament.Context) (bool, error) {
				return ctx.String("plan") != "pro", nil
			}),
		}))

	// The browser holds no plan, which disables the nickname until the plan
	// resets to its initial value, so the user's nickname is kept.
	for _, state := range []map[string]any{{"nickname": "new"}, {"nickname": "new", "plan": "free"}} {
		assertSubmitted(t, submit(client, state))
		assertJSONEqual(t, submitted, map[string]any{"nickname": "new"})
	}
}

func TestHiddenOrDisabledFieldsThatOptInAreSubmitted(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"locked": "server", "kept": "server", "items": []any{map[string]any{"name": "Ada"}}}, nil
		}).
		Schema([]filament.Component{
			// A disabled field submits the server's value, whatever the browser
			// sends.
			forms.NewTextInput("locked").Disabled(true).SubmittedWhenDisabled(true),
			// A field hidden by an expression, which the browser may show,
			// submits the browser's value, validated.
			forms.NewTextInput("secret").Required(true).Hidden(filament.Value(true).IsTrue()).SubmittedWhenHidden(true),
			// One hidden by a fixed value or a callback, which the browser never
			// shows, submits the server's value, whatever the browser sends.
			forms.NewTextInput("kept").Hidden(true).SubmittedWhenHidden(true),
			forms.NewTextInput("empty").Required(true).Hidden(func(*filament.Context) (bool, error) { return true, nil }).SubmittedWhenHidden(true),
			// One that's both needs both.
			forms.NewTextInput("both").Hidden(true).Disabled(true).SubmittedWhenHidden(true),
			// A field with items that opts in covers the fields inside it.
			forms.NewRepeater("items").DefaultItems(0).Disabled(true).SubmittedWhenDisabled(true).Schema([]filament.Component{forms.NewTextInput("name")}),
			forms.NewRepeater("notes").DefaultItems(0).
				Hidden(filament.Value(true).IsTrue()).
				SubmittedWhenHidden(func(ctx *filament.Context) (bool, error) { return ctx.String("secret") != "skip", nil }).
				Schema([]filament.Component{forms.NewTextInput("text")}),
		}))

	state := func(secret string) map[string]any {
		return map[string]any{
			"locked":       "forged",
			"secret":       secret,
			"kept":         "forged",
			"empty":        "forged",
			"both":         "b",
			"items":        []any{"0"},
			"items.0.name": "Forged",
			"notes":        []any{"n"},
			"notes.n.text": "Note",
		}
	}

	assertSubmitted(t, submit(client, state("s")))
	assertJSONEqual(t, submitted, map[string]any{
		"locked": "server",
		"secret": "s",
		"kept":   "server",
		"empty":  nil,
		"items":  []any{map[string]any{"name": "Ada"}},
		"notes":  []any{map[string]any{"text": "Note"}},
	})

	assertSubmitted(t, submit(client, state("skip")))
	assertJSONEqual(t, submitted, map[string]any{"locked": "server", "secret": "skip", "kept": "server", "empty": nil, "items": []any{map[string]any{"name": "Ada"}}})

	assertErrors(t, submit(client, state("")), "secret")
}

func TestDerivedItemValuesUseProtectedSiblingsAndCurrentEditsBeforeValidationAndSubmission(t *testing.T) {
	var submitted map[string]any
	unused := func(*filament.Context) (string, error) {
		t.Error("an inactive derivation ran")

		return "", nil
	}
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		forms.NewTextInput("region").Disabled(true).Default("UK").DeriveUsing(unused),
		forms.NewTextInput("name").SubmittedWhenDisabled(true).DeriveUsing(unused),
		forms.NewTextInput("fixed").Disabled(true).SubmittedWhenDisabled(true).Default("default").DeriveUsing(unused).WithoutDeriveUsing(),
		forms.NewRepeater("lines").DefaultItems(0).Schema(filament.NewSchema(
			forms.NewTextInput("code").Disabled(true).SubmittedWhenDisabled(true).
				DeriveUsing(unused).
				DeriveUsing(func(ctx *filament.Context) (string, error) {
					if ctx.String("/region") != "UK" {
						t.Error("the calculation read the browser's region")
					}
					ctx.Set("/name", "isolated")

					return ctx.String("/region") + "-" + ctx.String("number"), nil
				}).
				Rule(rule.Max(5)).
				SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					return strings.ToLower(value.(string)), nil
				}),
			forms.NewTextInput("label").Disabled(true).SubmittedWhenDisabled(true).Default(func(ctx *filament.Context) (string, error) {
				return "Code: " + ctx.String("code"), nil
			}),
			forms.NewTextInput("number").AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("code", "hook")
				ctx.Set("number", "81")

				return nil
			}),
		)),
	)))

	state := map[string]any{"region": "US", "name": "Sam", "lines": []string{"new"}, "lines.new.code": "bad", "lines.new.number": "512"}
	assertErrors(t, submit(client, state), "lines.new.code")
	if submitted != nil {
		t.Fatal("an invalid derived value was submitted")
	}
	request := update("lines.new.number", state)
	request["method"] = "submit"
	assertSubmitted(t, client.PostJSON(methodsURL, request))
	assertJSONEqual(t, submitted, map[string]any{
		"name": "Sam", "fixed": "default", "lines": []any{map[string]any{"code": "uk-81", "label": "Code: UK-81", "number": "81"}},
	})
}

func TestDerivedValuesRebuildDependentDefaultsAndProtectionWithoutOverridingAttributeDenials(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema(filament.NewSchema(
		forms.NewTextInput("name"),
		forms.NewTextInput("size").Disabled(true).SubmittedWhenDisabled(true).DeriveUsing(func(ctx *filament.Context) (int, error) {
			return len(ctx.String("name")), nil
		}),
		forms.NewTextInput("label").Default(func(ctx *filament.Context) (string, error) {
			return "size:" + ctx.String("size"), nil
		}),
		schemas.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("size") != "3" {
				return nil, nil
			}

			return []filament.Component{forms.NewTextInput("locked").Default("safe").Disabled(true).SubmittedWhenDisabled(true)}, nil
		}),
		forms.NewTextInputFromAttribute(lockedAttribute("owner")).Default("original").SubmittedWhenDisabled(true).
			DeriveUsing(func(*filament.Context) (string, error) {
				t.Error("derived an attribute that denies updates")

				return "changed", nil
			}),
	)))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.size", "0").AssertProp("page.schema.0.props.state.owner", "original")
	state := map[string]any{"name": "Sam", "size": "0", "locked": "forged", "owner": "original"}
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, submitted, map[string]any{"name": "Sam", "size": "3", "label": "size:3", "locked": "safe", "owner": "original"})
	state["owner"] = "forged"
	assertJSONEqual(t, assertErrors(t, submit(client, state), "owner")["owner"], "Locked.")
}

func TestDerivedFieldsNeedTheirOwnNonCollectionStatePath(t *testing.T) {
	derive := func(*filament.Context) (string, error) { panic("unexpected calculation") }
	for _, test := range []struct {
		fields []filament.Component
		want   string
	}{
		{[]filament.Component{forms.NewRepeater("lines").DeriveUsing(derive)}, "inside an item"},
		{[]filament.Component{forms.NewTextInput("code").DeriveUsing(derive), forms.NewTextInput("code").Key("other")}, "own state path"},
		{[]filament.Component{forms.NewTextInput("code").Key("other"), forms.NewTextInput("code").DeriveUsing(derive)}, "own state path"},
	} {
		form := forms.NewForm("form").Schema(test.fields)
		err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("settings").Content([]filament.Component{form})))
		if err == nil || !strings.Contains(err.Error(), test.want) {
			t.Errorf("got %v, want an error containing %q", err, test.want)
		}
	}
}

func TestAnOptedInFieldFollowsItsRepeaterAndValidatesAValueAShownFieldShares(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"code": "abc"}, nil
		}).
		Schema([]filament.Component{
			// A repeater that isn't submitted doesn't submit its items' fields,
			// even ones that opt in, nor validate them.
			forms.NewRepeater("items").DefaultItems(0).Hidden(true).Schema([]filament.Component{forms.NewTextInput("name").Required(true).SubmittedWhenHidden(true)}),
			// The browser holds the value of a path a field that isn't disabled
			// shares, so a disabled field that opts in validates it.
			forms.NewTextInput("code").Key("a").Hidden(filament.Value(true).IsTrue()).MaxLength(3),
			forms.NewTextInput("code").Key("b").Hidden(true).Disabled(true).MaxLength(3).SubmittedWhenHidden(true).SubmittedWhenDisabled(true),
		}))

	assertSubmitted(t, submit(client, map[string]any{"items": []any{"k1"}, "items.k1.name": "", "code": "xyz"}))
	assertJSONEqual(t, submitted, map[string]any{"code": "xyz"})

	assertErrors(t, submit(client, map[string]any{"items": []any{}, "code": "too-long"}), "code")
}

func TestASubmitHandlerWhoseTypeNeedsAValueTheFormDoesntSubmitFailsWithA500(t *testing.T) {
	type profile struct {
		Name     string  `json:"name"`
		Nickname *string `json:"nickname"`
		Bio      string  `json:"bio,omitempty"`
		Team     string  `json:"team"`
	}

	var submitted []profile

	client := newRawInputPage(t, forms.NewForm("form").
		SubmitUsing(func(_ *filament.Context, values profile) error {
			submitted = append(submitted, values)

			return nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("name").Required(true),
			forms.NewTextInput("nickname"),
			forms.NewTextInput("bio").Hidden(filament.State("name").Is("Solo")),
			forms.NewTextInput("team").Hidden(filament.State("name").Is("Solo")),
		}))

	// A pointer takes null, and an omitempty field may be missing.
	assertSubmitted(t, submit(client, map[string]any{"name": "Dan", "nickname": "", "bio": "Hi", "team": "Core"}))

	// A field that isn't submitted is missing, and an empty text input
	// submits null, which neither a string field without omitempty nor any
	// other field without a pointer takes.
	for _, state := range []map[string]any{
		{"name": "Solo", "nickname": "", "bio": "", "team": ""},
		{"name": "Dan", "nickname": "", "bio": "Hi", "team": ""},
		{"name": "Dan", "nickname": "", "bio": "", "team": "Core"},
	} {
		submit(client, state).AssertStatus(http.StatusInternalServerError)
	}

	if len(submitted) != 1 {
		t.Fatalf("the handler ran %d times, want once", len(submitted))
	}

	// A pointer to the type needs the same values.
	client = newRawInputPage(t, forms.NewForm("form").
		SubmitUsing(func(_ *filament.Context, values *profile) error {
			submitted = append(submitted, *values)

			return nil
		}).
		Schema([]filament.Component{forms.NewTextInput("name"), forms.NewTextInput("team")}))

	assertSubmitted(t, submit(client, map[string]any{"name": "Dan", "team": "Core"}))
	submit(client, map[string]any{"name": "Dan", "team": ""}).AssertStatus(http.StatusInternalServerError)

	if len(submitted) != 2 {
		t.Fatalf("the handler ran %d times, want twice", len(submitted))
	}
}
