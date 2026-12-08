package filamentlaravel_test

import (
	"net/http"
	"strings"
	"testing"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

func TestFieldsCanHideWhatUsersTypeTransformTheirValueAndStayOutOfTheSubmission(t *testing.T) {
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("password").
			Password().
			SubmittedStateUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
				text, _ := value.(string)

				return "hashed:" + text, nil
			}).
			// An empty password keeps the current one.
			Submitted(func(ctx *filamentlaravel.Context) (bool, error) {
				return strings.TrimSpace(ctx.String("password")) != "", nil
			}),
		filamentlaravel.NewTextInput("confirmation").Password().Required(true).Submitted(false),
		filamentlaravel.NewRepeater("drafts").Submitted(false).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("text")}),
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
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"locked": []any{map[string]any{"name": "Ada"}}}, nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("name"),
				filamentlaravel.NewTextInput("role").Default("member").Disabled(true),
			}),
			filamentlaravel.NewRepeater("locked").Disabled(true).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}),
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
		schema []filamentlaravel.Component
		state  map[string]any
		want   map[string]any
	}{
		{
			// Fields may share a state path, and the value is submitted when any
			// of them submits it.
			name:   "a shared state path that one field submits",
			schema: []filamentlaravel.Component{filamentlaravel.NewTextInput("x").Submitted(false), filamentlaravel.NewTextInput("x").Key("copy")},
			state:  map[string]any{"x": "kept"},
			want:   map[string]any{"x": "kept"},
		},
		{
			name: "dotted names that aren't submitted",
			schema: []filamentlaravel.Component{
				filamentlaravel.NewTextInput("title"),
				filamentlaravel.NewTextInput("config.max").Disabled(true),
				filamentlaravel.NewTextInput("config.moderated").Submitted(false),
			},
			state: map[string]any{"title": "Title", "config.max": "50", "config.moderated": "yes", "config": "forged"},
			want:  map[string]any{"title": "Title"},
		},
		{
			// A section's state path doesn't save an empty object.
			name: "a section whose fields aren't submitted",
			schema: []filamentlaravel.Component{
				filamentlaravel.NewTextInput("title"),
				filamentlaravel.NewSection("Config").StatePath("config").Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("max").Disabled(true),
					filamentlaravel.NewTextInput("moderated").Hidden(true),
				}),
			},
			state: map[string]any{"title": "Title", "config.max": "50", "config.moderated": "yes"},
			want:  map[string]any{"title": "Title"},
		},
		{
			// Inside an item, fields read relative to it and a field that
			// isn't submitted or is hidden is left out.
			name: "the fields of a repeater's items",
			schema: []filamentlaravel.Component{
				filamentlaravel.NewTextInput("title"),
				filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("name").SubmittedStateUsing(func(ctx *filamentlaravel.Context, value any) (any, error) {
						return ctx.String("name") + " at " + ctx.String("../../title"), nil
					}),
					filamentlaravel.NewTextInput("secret").Submitted(false),
					filamentlaravel.NewTextInput("gone").Hidden(true),
				}),
			},
			state: map[string]any{"title": "Acme", "members": []string{"a"}, "members.a.name": "Ada", "members.a.secret": "s", "members.a.gone": "g"},
			want:  map[string]any{"title": "Acme", "members": []any{map[string]any{"name": "Ada at Acme"}}},
		},
	} {
		t.Run(test.name, func(t *testing.T) {
			var submitted filamentlaravel.FormState

			client := newRawInputPage(t, recordingForm(&submitted).Schema(test.schema))
			assertSubmitted(t, submit(client, test.state))
			assertJSONEqual(t, submitted, test.want)
		})
	}
}

func TestAFieldHiddenByAFixedValueOrACallbackKeepsItsInitialValueForWhatReadsIt(t *testing.T) {
	hiddenByCallback := func(*filamentlaravel.Context) (bool, error) { return true, nil }

	for _, test := range []struct {
		name     string
		approved filamentlaravel.Component
		want     map[string]any
		seen     string
	}{
		{name: "hidden by a fixed value", approved: filamentlaravel.NewTextInput("approved").Hidden(true), want: map[string]any{}},
		{name: "hidden by a callback", approved: filamentlaravel.NewTextInput("approved").Hidden(hiddenByCallback), want: map[string]any{}},
		{
			name:     "inside a section hidden by a fixed value",
			approved: filamentlaravel.NewSection("Review").Hidden(true).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("approved")}),
			want:     map[string]any{},
		},
		{
			name:     "inside a section hidden by a callback",
			approved: filamentlaravel.NewSection("Review").Hidden(hiddenByCallback).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("approved")}),
			want:     map[string]any{},
		},
		{
			// The browser may show a field an expression hides, so the user
			// can change it.
			name:     "hidden by an expression",
			approved: filamentlaravel.NewTextInput("approved").Hidden(filamentlaravel.Value(true).IsTrue()),
			want:     map[string]any{"payout": "evil"},
			seen:     "yes",
		},
	} {
		t.Run(test.name, func(t *testing.T) {
			var (
				submitted filamentlaravel.FormState
				seen      string
			)

			client := newRawInputPage(t, recordingForm(&submitted).
				FillUsing(func(*filamentlaravel.Context) (any, error) {
					return map[string]any{"approved": "", "payout": "safe"}, nil
				}).
				Schema([]filamentlaravel.Component{
					test.approved,
					filamentlaravel.NewTextInput("payout").Disabled(filamentlaravel.State("approved").Blank()),
					filamentlaravel.NewTextInput("note").Submitted(false).AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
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
	var submitted filamentlaravel.FormState

	client := newPage(t, recordingForm(&submitted).
		FillUsing(func(*filamentlaravel.Context) (any, error) {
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
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("name").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				// A hook can't change a field the user can't, so the browser
				// doesn't get this either.
				ctx.Set("note", "hook-secret")

				return nil
			}),
			filamentlaravel.NewTextInput("note").Hidden(true),
			filamentlaravel.NewTextInput("cost").Hidden(func(*filamentlaravel.Context) (bool, error) { return true, nil }),
			// The browser shows and hides a field an expression hides, and
			// shows a disabled one, so it gets their values.
			filamentlaravel.NewTextInput("shown").Hidden(filamentlaravel.State("name").Eq("Grace")),
			filamentlaravel.NewTextInput("locked").Disabled(true),
			filamentlaravel.NewRepeater("internal").Hidden(true).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("text")}),
			filamentlaravel.NewSection("Audit").StatePath("audit").Hidden(true).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("by")}),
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
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filamentlaravel.Context) (any, error) { return map[string]any{"secret": "x"}, nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("secret").Hidden(true),
			// The browser has no secret, so it shows the code, and so does
			// the server.
			filamentlaravel.NewTextInput("code").Required(true).Hidden(filamentlaravel.State("secret").Filled()),
			// Callbacks still read the secret.
			filamentlaravel.NewTextInput("note").Placeholder(func(ctx *filamentlaravel.Context) (string, error) {
				return ctx.String("secret"), nil
			}),
		}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.2.props.placeholder", "x")

	assertSubmitted(t, submit(client, map[string]any{"code": "typed", "note": ""}))
	assertJSONEqual(t, submitted, map[string]any{"code": "typed", "note": nil})

	assertErrors(t, submit(client, map[string]any{"code": "", "note": ""}), "code")
}

func TestAFieldLockedByAValueThatThenResetsIsUnlocked(t *testing.T) {
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"plan": "pro", "nickname": "old"}, nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("plan").Hidden(true),
			filamentlaravel.NewTextInput("nickname").Disabled(func(ctx *filamentlaravel.Context) (bool, error) {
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
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"locked": "server", "kept": "server", "items": []any{map[string]any{"name": "Ada"}}}, nil
		}).
		Schema([]filamentlaravel.Component{
			// A disabled field submits the server's value, whatever the browser
			// sends.
			filamentlaravel.NewTextInput("locked").Disabled(true).SubmittedWhenDisabled(true),
			// A field hidden by an expression, which the browser may show,
			// submits the browser's value, validated.
			filamentlaravel.NewTextInput("secret").Required(true).Hidden(filamentlaravel.Value(true).IsTrue()).SubmittedWhenHidden(true),
			// One hidden by a fixed value or a callback, which the browser never
			// shows, submits the server's value, whatever the browser sends.
			filamentlaravel.NewTextInput("kept").Hidden(true).SubmittedWhenHidden(true),
			filamentlaravel.NewTextInput("empty").Required(true).Hidden(func(*filamentlaravel.Context) (bool, error) { return true, nil }).SubmittedWhenHidden(true),
			// One that's both needs both.
			filamentlaravel.NewTextInput("both").Hidden(true).Disabled(true).SubmittedWhenHidden(true),
			// A field with items that opts in covers the fields inside it.
			filamentlaravel.NewRepeater("items").Disabled(true).SubmittedWhenDisabled(true).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}),
			filamentlaravel.NewRepeater("notes").
				Hidden(filamentlaravel.Value(true).IsTrue()).
				SubmittedWhenHidden(func(ctx *filamentlaravel.Context) (bool, error) { return ctx.String("secret") != "skip", nil }).
				Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("text")}),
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

func TestAnOptedInFieldFollowsItsRepeaterAndValidatesAValueAShownFieldShares(t *testing.T) {
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"code": "abc"}, nil
		}).
		Schema([]filamentlaravel.Component{
			// A repeater that isn't submitted doesn't submit its items' fields,
			// even ones that opt in, nor validate them.
			filamentlaravel.NewRepeater("items").Hidden(true).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name").Required(true).SubmittedWhenHidden(true)}),
			// The browser holds the value of a path a field that isn't disabled
			// shares, so a disabled field that opts in validates it.
			filamentlaravel.NewTextInput("code").Key("a").Hidden(filamentlaravel.Value(true).IsTrue()).MaxLength(3),
			filamentlaravel.NewTextInput("code").Key("b").Hidden(true).Disabled(true).MaxLength(3).SubmittedWhenHidden(true).SubmittedWhenDisabled(true),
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

	client := newRawInputPage(t, filamentlaravel.NewForm("form").
		Submit(func(_ *filamentlaravel.Context, values profile) error {
			submitted = append(submitted, values)

			return nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("name").Required(true),
			filamentlaravel.NewTextInput("nickname"),
			filamentlaravel.NewTextInput("bio").Hidden(filamentlaravel.State("name").Eq("Solo")),
			filamentlaravel.NewTextInput("team").Hidden(filamentlaravel.State("name").Eq("Solo")),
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
	client = newRawInputPage(t, filamentlaravel.NewForm("form").
		Submit(func(_ *filamentlaravel.Context, values *profile) error {
			submitted = append(submitted, *values)

			return nil
		}).
		Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name"), filamentlaravel.NewTextInput("team")}))

	assertSubmitted(t, submit(client, map[string]any{"name": "Dan", "team": "Core"}))
	submit(client, map[string]any{"name": "Dan", "team": ""}).AssertStatus(http.StatusInternalServerError)

	if len(submitted) != 2 {
		t.Fatalf("the handler ran %d times, want twice", len(submitted))
	}
}
