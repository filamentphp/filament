package filament_test

import (
	"bytes"
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"maps"
	"mime"
	"mime/multipart"
	"net/http"
	"net/http/httptest"
	"net/textproto"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/santhosh-tekuri/jsonschema/v6"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/collaboration"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/history"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/realtime"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func historyConformancePanel() *filament.Panel {
	posts := filament.NewResource[persistedArticle]().Slug("posts").Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("title").Readable(func(ctx context.Context) (bool, error) {
			return ctx.(*filament.Context).Request().Header.Get("X-Hide-Title") == "", nil
		}),
		filament.NewAttribute("owner"),
	})

	return filament.NewPanel("admin").Resources(posts).Pages(filament.NewPage("history").Content([]filament.Component{
		schemas.NewTimeline().Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
			post, err := model.Find[persistedArticle](ctx, 7)
			return &post, err
		})).Sources([]filament.TimelineSource{
			history.Record(posts).Realtime(true).AuthorizeUsing(func(ctx *filament.Context, _ *persistedArticle) error {
				return auth.Allow(ctx.Request().Header.Get("X-Hide-History") == "")
			}),
		}),
	}))
}

func seedHistory(ctx context.Context) error {
	post := &persistedArticle{ID: 7, Title: "Original", Owner: "not for the browser"}
	if err := model.Create(event.Muted(ctx), post); err != nil {
		return err
	}
	err := history.NewChange("import").PerformedBy(history.Process("catalog")).Group("batch-7").Reason("New brief").Run(ctx, func(ctx context.Context) error {
		return model.Update(ctx, post, db.Values{"title": "Revised", "owner": "private"})
	})
	if err != nil {
		return err
	}
	rollback := errors.New("rollback")
	err = db.Transaction(ctx, func(ctx context.Context) error {
		if err := model.Update(ctx, post, db.Values{"title": "Rolled back"}); err != nil {
			return err
		}

		return rollback
	})
	if errors.Is(err, rollback) {
		return nil
	}

	return err
}

type conformanceTimelineSource string

var _ filament.TimelineSource = conformanceTimelineSource("")

func (s conformanceTimelineSource) Key() string { return string(s) }

func (conformanceTimelineSource) Type() string { return "text" }

func (s conformanceTimelineSource) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"post": filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) {
			return s.Key(), nil
		}),
	}
}

func (s conformanceTimelineSource) Page(_ *filament.Context, cursor, focus *string) (*filament.TimelinePage, error) {
	if s == "private" {
		return nil, nil
	}

	id, next := "2", new("older")
	if cursor != nil && *cursor == "older" || focus != nil && *focus == "1" {
		id, next = "1", nil
	}

	return &filament.TimelinePage{
		Entries: []filament.TimelineEntry{{
			ID: id, OccurredAt: "2026-01-0" + id + "T00:00:00.000000Z", Data: map[string]any{"text": s.Key()},
		}},
		NextCursor: next,
		Props:      map[string]any{"label": s.Key()},
	}, nil
}

func requestLocale(request *web.Request, next web.Next) *web.Response {
	return next(request.WithContext(lang.WithLocale(request, request.Header.Get("X-Locale"))))
}

// conformanceFixture returns the fixture panel, which
// laravel-rust/filament/tests/conformance.rs builds the same way. Its form fills with
// the values of its last submission.
func conformanceFixture() *filament.Panel {
	var (
		lock      sync.Mutex
		submitted any = map[string]any{}
	)

	form := forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			lock.Lock()
			defer lock.Unlock()

			return submitted, nil
		}).
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			lock.Lock()
			defer lock.Unlock()

			submitted = values

			return nil
		}).
		Schema([]filament.Component{
			schemas.NewSection("Profile").Description("Who you are").
				Schema(func(*filament.Context) ([]filament.Component, error) {
					return nil, errors.New("the replaced schema callback ran")
				}).Schema([]filament.Component{
				forms.NewTextInput("name").Required(true).MaxLength(10).Placeholder("Your name"),
				forms.NewTextInput("email").Email(),
			}),
			forms.NewSelect("country").Required(true).Options([]forms.SelectOption{
				forms.NewSelectOption("fr", "France"),
				forms.NewSelectOption("us", "United States"),
				{Value: "de", Label: "Germany", Disabled: true},
			}),
			forms.NewSelect("tags").Multiple(true).Options([]forms.SelectOption{forms.NewSelectOption("a", "A"), forms.NewSelectOption("b", "B")}),
			forms.NewSelect("owner").
				Searchable(true).
				Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
					if search == nil {
						return nil, nil
					}
					country := cmp.Or(ctx.State.String("country"), "-")

					return []forms.SelectOption{forms.NewSelectOption("1", *search+" in "+country)}, nil
				}).
				GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
					options := make([]forms.SelectOption, 0, len(values))
					for _, value := range values {
						options = append(options, forms.NewSelectOption(value, "User "+value))
					}

					return options, nil
				}),
			forms.NewSelect("reviewers").Multiple(true).
				Searchable(true).
				Options(func(*filament.Context, *string) ([]forms.SelectOption, error) {
					return []forms.SelectOption{}, nil
				}).
				GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
					options := make([]forms.SelectOption, 0, len(values))
					for _, value := range values {
						options = append(options, forms.NewSelectOption(value, "User "+value))
					}

					return options, nil
				}),
			forms.NewSelect("secret").Hidden(true).
				Searchable(true).
				Options(func(*filament.Context, *string) ([]forms.SelectOption, error) {
					return []forms.SelectOption{forms.NewSelectOption("1", "One")}, nil
				}).
				GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
					options := make([]forms.SelectOption, 0, len(values))
					for _, value := range values {
						options = append(options, forms.NewSelectOption(value, value))
					}

					return options, nil
				}),
			forms.NewTextInput("city").Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.State.Set("summary", "Lives in "+ctx.State.String("city"))

				return nil
			}),
			forms.NewTextInput("summary"),
			forms.NewRepeater("members").DefaultItems(0).Cloneable(true).Schema([]filament.Component{forms.NewTextInput("name").Required(true)}),
			schemas.NewSection("Locked").Key("locked").Disabled(true).Schema([]filament.Component{
				forms.NewRepeater("archived").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
			}),
		})

	// Edge cases of fields, kept out of form so its cases don't depend on them.
	edges := forms.NewForm("edges").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			forms.NewRepeater("bare").DefaultItems(0).AddActionLabel(""),
			forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
			forms.NewTextInput("trigger").AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.State.Set("members", []any{"a", "b"})
				ctx.State.Set("members.a.name", "Ada")

				return nil
			}),
			forms.NewTextInput("watch").AfterStateUpdated(func(ctx *filament.Context) error {
				kind := "not text"
				if _, ok := ctx.Old.(string); ok {
					kind = "text"
				}

				ctx.State.Set("seen", kind)

				return nil
			}),
			forms.NewTextInput("seen"),
		})

	// Settings that expressions work out from the form's state, in the browser
	// and on the server.
	expressions := forms.NewForm("expressions").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			forms.NewSelect("contact_by").Options([]forms.SelectOption{forms.NewSelectOption("email", "Email"), forms.NewSelectOption("phone", "Phone")}),
			forms.NewTextInput("contact").
				Label(filament.When(filament.State("contact_by").Is("phone"), "Phone number", "Email address")).
				Type(filament.Switch(filament.State("contact_by"), forms.InputTypeEmail, filament.Case("phone", forms.InputTypeTel))).
				Required(filament.State("contact_by").IsFilled()),
			forms.NewTextInput("company"),
			schemas.NewSection("Company").Key("company_details").
				Visible(filament.State("company").IsFilled()).
				Schema([]filament.Component{forms.NewTextInput("vat").Required(true)}),
			forms.NewTextInput("age"),
			forms.NewTextInput("guardian").Hidden(filament.State("age").IsGreaterThan(17)).Required(true),
			forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
				forms.NewTextInput("qty"),
				forms.NewTextInput("note").Visible(filament.State("qty").IsGreaterThan(0)).Required(true),
			}),
			forms.NewTextInput("lock"),
			schemas.NewSection("Locks").Key("locks").
				Disabled(filament.State("lock").Is("yes")).
				Schema([]filament.Component{forms.NewTextInput("locked_name").Required(true)}),
			forms.NewTextInput("probe"),
			schemas.NewText(filament.When(filament.State("probe").IsIn("a", "b"), "in", "out")),
			schemas.NewText(filament.When(filament.State("probe").Is(1), "one", "not one")),
			schemas.NewText(filament.When(filament.Any(
				filament.State("probe").IsLessThan(-1.5),
				filament.All(filament.State("probe").IsFilled(), filament.State("probe").Is(filament.State("company"))),
			), "yes", "no")),
			schemas.NewText(filament.When(filament.State("rows").IsIn("k1"), "has k1", "no k1")),
			schemas.NewText(filament.When(filament.State("probe").IsFilled(), "filled", "blank")),
		})

	// Live fields that render only some components, and one that renders the
	// whole form.
	partial := forms.NewForm("partial").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			forms.NewTextInput("country").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"city"}),
			forms.NewTextInput("region").Live(true).PartiallyRenderAfterStateUpdated(true),
			forms.NewTextInput("city"),
			forms.NewTextInput("name").Live(true),
		})

	// A section whose fields follow the type.
	dynamic := recordingConformanceForm("dynamic",
		forms.NewSelect("type").Options([]forms.SelectOption{forms.NewSelectOption("person", "Person"), forms.NewSelectOption("company", "Company")}).Live(true),
		schemas.NewSection("Details").Key("details").
			Schema([]filament.Component{forms.NewTextInput("duplicate"), forms.NewTextInput("duplicate")}).
			Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("type") == "company" {
					return []filament.Component{
						forms.NewTextInput("company_name").Required(true),
						forms.NewTextInput("vat").Default("GB"),
					}, nil
				}

				return []filament.Component{forms.NewTextInput("first_name").Required(true)}, nil
			}),
	)

	// A section with a state path, whose field's hook reads relative and
	// absolute paths, and whose own hook reads what the field's set.
	nested := recordingConformanceForm("nested",
		forms.NewTextInput("country"),
		schemas.NewSection("Address").Key("address").StatePath("address").
			AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("/summary", "After "+ctx.String("/address.postcode"))

				return nil
			}).
			Schema([]filament.Component{
				forms.NewTextInput("country"),
				forms.NewTextInput("city").Required(true).AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("postcode", strings.Join([]string{ctx.String("city"), ctx.String("country"), ctx.String("../country"), ctx.String("/country")}, " "))

					return nil
				}),
				forms.NewTextInput("postcode"),
			}),
		forms.NewTextInput("summary"),
	)

	// Fields that choose whether, and what, they submit.
	submission := recordingConformanceForm("submission",
		forms.NewTextInput("password").Required(true).Submitted(false),
		forms.NewTextInput("token").Hidden(filament.Value(true).IsTrue()).SubmittedWhenHidden(true),
		forms.NewTextInput("pin").Hidden(true).SubmittedWhenHidden(true),
		forms.NewTextInput("plan").Disabled(true).SubmittedWhenDisabled(true),
		forms.NewTextInput("email").SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			if text, ok := value.(string); ok {
				return strings.ToLower(text), nil
			}

			return value, nil
		}),
	).FillUsing(func(*filament.Context) (any, error) { return map[string]any{"plan": "free", "pin": "1234"}, nil })

	// Repeaters that hold at most 2 items, and 4 together.
	limits := forms.NewForm("limits").MaxItemsForProcessing(4).
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			forms.NewRepeater("members").DefaultItems(0).Cloneable(true).MaxItemsForProcessing(2).Schema([]filament.Component{forms.NewTextInput("name")}),
			forms.NewRepeater("notes").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("text")}),
		})

	custom := forms.NewForm("custom").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			forms.NewTextInput("name"),
			newConformanceTool("tool"),
			newConformanceTool("locked_tool").Disabled(true),
			newConformanceTool("hidden_tool").Hidden(true),
		})

	// A form whose submit handler rejects every name.
	rejecting := forms.NewForm("rejecting").
		SubmitUsing(func(*filament.Context, map[string]any) error {
			var invalid validation.Errors
			invalid.Add("name", "The name is taken.")

			return &web.InputError{Fields: invalid}
		}).
		Schema([]filament.Component{forms.NewTextInput("name")})

	fillLifecycleValue := func(_ *filament.Context, value any) (any, error) {
		text, _ := value.(string)

		return "filled:" + strings.ToLower(strings.TrimSpace(text)), nil
	}
	submitLifecycleValue := func(_ *filament.Context, value any) (any, error) {
		return "sent:" + value.(string), nil
	}
	lifecycle := forms.NewForm("lifecycle").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"name": "  Harbor  "}, nil
		}).
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			var invalid validation.Errors
			invalid.Add("name", values["name"].(string))
			invalid.Add("fallback", values["fallback"].(string))
			invalid.Add("editable", values["editable"].(string))
			invalid.Add("trace", values["trace"].(string))

			return &web.InputError{Fields: invalid}
		}).
		Schema([]filament.Component{
			forms.NewTextInput("name").Default("unused").Disabled(true).SubmittedWhenDisabled(true).
				FillUsing(fillLifecycleValue).SubmitUsing(submitLifecycleValue),
			forms.NewTextInput("fallback").Default("  Default  ").Disabled(true).SubmittedWhenDisabled(true).
				FillUsing(fillLifecycleValue).SubmitUsing(submitLifecycleValue),
			forms.NewTextInput("editable").Default("  Editable  ").
				FillUsing(fillLifecycleValue).SubmitUsing(submitLifecycleValue).
				AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("trace", fmt.Sprintf("old=%s,value=%s", ctx.Old, ctx.String("editable")))

					return nil
				}),
			forms.NewTextInput("trace").Default("  Trace  ").
				FillUsing(fillLifecycleValue).SubmitUsing(submitLifecycleValue),
		})

	// A form filled with numbers for selects, and a list for a repeater.
	converted := forms.NewForm("converted").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"count": 3, "ids": []any{1, 2}, "members": []any{map[string]any{"name": "Ada"}, map[string]any{"name": "Grace"}}}, nil
		}).
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			forms.NewSelect("count").Options([]forms.SelectOption{forms.NewSelectOption("3", "Three")}),
			forms.NewSelect("ids").Multiple(true).Options([]forms.SelectOption{forms.NewSelectOption("1", "One"), forms.NewSelectOption("2", "Two")}),
			forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
		})

	// A form whose submit handler's type needs a hidden field.
	strict := forms.NewForm("strict").
		SubmitUsing(func(*filament.Context, struct {
			Name   *string `json:"name"`
			Secret string  `json:"secret"`
		},
		) error {
			return nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("name"),
			forms.NewTextInput("secret").Hidden(true),
		})

	// A field without a hook, and disabled fields whose hooks note that they
	// ran.
	touch := func(name string) func(*filament.Context) error {
		return func(ctx *filament.Context) error {
			ctx.Set("/touched", name)

			return nil
		}
	}
	quiet := recordingConformanceForm("quiet",
		forms.NewTextInput("plain"),
		forms.NewTextInput("locked").Disabled(true).SubmittedWhenDisabled(true).AfterStateUpdated(touch("locked")),
		schemas.NewSection("Locked").Disabled(true).Schema([]filament.Component{
			forms.NewTextInput("inner").SubmittedWhenDisabled(true).AfterStateUpdated(touch("inner")),
		}),
		forms.NewTextInput("touched"),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"locked": "kept", "inner": "kept"}, nil
	})

	lockResolution := recordingConformanceForm("lock_resolution",
		forms.NewTextInput("status").Default("draft").Disabled(func(ctx *filament.Context) (bool, error) { return ctx.String("status") == "approved", nil }).
			AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("status", "approved")
				return nil
			}),
		forms.NewTextInput("secret").Default("visible").Hidden(func(ctx *filament.Context) (bool, error) { return ctx.String("secret") == "hidden", nil }),
		forms.NewTextInput("first").Default("off").Disabled(func(ctx *filament.Context) (bool, error) { return ctx.String("second") == "on", nil }),
		forms.NewTextInput("second").Default("off").Disabled(func(ctx *filament.Context) (bool, error) { return ctx.String("first") == "on", nil }),
		forms.NewTextInput("plan").Hidden(true),
		forms.NewTextInput("nickname").Disabled(func(ctx *filament.Context) (bool, error) { return ctx.String("plan") != "pro", nil }),
		newConformanceNode("tool", "approver", map[string]filament.Method{
			"approve": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				ctx.Set("status", "approved")
				return nil, nil
			}),
		}),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"plan": "pro", "nickname": "old"}, nil
	})

	// A repeater whose limit a callback works out from the state, which the
	// browser sends.
	plans := forms.NewForm("plans").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			forms.NewTextInput("plan"),
			forms.NewRepeater("seats").DefaultItems(0).
				MaxItemsForProcessing(func(ctx *filament.Context) (int, error) {
					if ctx.State.String("plan") == "pro" {
						return 10, nil
					}

					return 2, nil
				}).
				Schema([]filament.Component{forms.NewTextInput("email")}),
		})

	// Texts that compare an amount with numbers.
	amounts := forms.NewForm("amounts").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			forms.NewTextInput("amount"),
			schemas.NewText("").Key("over").Content(filament.When(filament.State("amount").IsGreaterThan(10000), "over", "not over")),
			schemas.NewText("").Key("under").Content(filament.When(filament.State("amount").IsLessThan(-10000), "under", "not under")),
		})

	// Fields hidden in each way, a disabled one, and a field whose hook sets
	// them all.
	concealed := recordingConformanceForm("concealed",
		forms.NewTextInput("name").AfterStateUpdated(func(ctx *filament.Context) error {
			for _, name := range []string{"fixed", "closure", "inner", "shown", "locked"} {
				ctx.Set(name, "hooked")
			}

			return nil
		}),
		forms.NewTextInput("fixed").Hidden(true),
		forms.NewTextInput("closure").Hidden(func(*filament.Context) (bool, error) { return true, nil }),
		schemas.NewSection("Hidden").Hidden(true).Schema([]filament.Component{forms.NewTextInput("inner")}),
		forms.NewTextInput("shown").Hidden(filament.Value(true).IsTrue()),
		forms.NewTextInput("locked").Disabled(true),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"fixed": "f", "closure": "c", "inner": "i", "shown": "s", "locked": "l"}, nil
	})

	// A form that holds at most 3 items, in a repeater that holds more by
	// itself.
	crowded := forms.NewForm("crowded").MaxItemsForProcessing(3).
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{forms.NewRepeater("members").DefaultItems(0).Cloneable(true).Schema([]filament.Component{forms.NewTextInput("name")})})

	// A repeater whose items' field has a hook, and a text that counts the
	// times it ran.
	var runs atomic.Int64

	busy := forms.NewForm("busy").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			forms.NewRepeater("entries").DefaultItems(0).MaxItemsForProcessing(200).Schema([]filament.Component{
				forms.NewTextInput("text").AfterStateUpdated(func(*filament.Context) error {
					runs.Add(1)

					return nil
				}),
			}),
			schemas.NewText("").Key("runs").Content(func(*filament.Context) (string, error) {
				return fmt.Sprintf("%d hooks ran", runs.Load()), nil
			}),
		})

	// A field hidden by a fixed value, which an expression that hides a
	// required field reads.
	secrets := recordingConformanceForm("secrets",
		forms.NewTextInput("secret").Hidden(true),
		forms.NewTextInput("code").Required(true).Hidden(filament.State("secret").IsFilled()),
	).FillUsing(func(*filament.Context) (any, error) { return map[string]any{"secret": "x"}, nil })

	// A repeater of teams, each with a repeater of members, whose hook reads
	// its team's name relative to the member. Their helper texts show their
	// values, which a case can't name by a new item's random key.
	teams := recordingConformanceForm("teams",
		forms.NewRepeater("teams").DefaultItems(0).Cloneable(true).Schema([]filament.Component{
			forms.NewTextInput("name").Required(true).HelperText(func(ctx *filament.Context) (string, error) {
				return "Team " + ctx.String("name"), nil
			}),
			forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
				forms.NewTextInput("who").Required(true).
					HelperText(func(ctx *filament.Context) (string, error) { return "Member " + ctx.String("who"), nil }).
					AfterStateUpdated(func(ctx *filament.Context) error {
						ctx.Set("copy", ctx.String("who")+"@"+ctx.String("../../name"))

						return nil
					}),
				forms.NewTextInput("copy"),
			}),
		}),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"teams": []any{
			map[string]any{"name": "A", "members": []any{map[string]any{"who": "ada", "copy": ""}, map[string]any{"who": "bob", "copy": ""}}},
			map[string]any{"name": "B", "members": []any{}},
		}}, nil
	})

	// Sections with state paths around fields and repeaters, and inside a
	// repeater's items. Its text keyed received shows the values its submit
	// handler last decoded, as JSON.
	var (
		addressLock     sync.Mutex
		addressReceived string
	)

	addresses := forms.NewForm("addresses").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{
				"address": map[string]any{"city": "York", "lines": []any{map[string]any{"line": "1 Main St"}}},
				"members": []any{map[string]any{"name": "Ada", "meta": map[string]any{"role": "admin"}}},
			}, nil
		}).
		SubmitUsing(func(_ *filament.Context, values conformanceAddresses) error {
			raw, err := json.Marshal(values)
			if err != nil {
				return err
			}

			addressLock.Lock()
			defer addressLock.Unlock()

			addressReceived = string(raw)

			return nil
		}).
		Schema([]filament.Component{
			schemas.NewSection("Address").StatePath("address").Schema([]filament.Component{
				forms.NewTextInput("city"),
				forms.NewRepeater("lines").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("line")}),
			}),
			forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
				forms.NewTextInput("name"),
				schemas.NewSection("Meta").StatePath("meta").Schema([]filament.Component{forms.NewTextInput("role").Required(true)}),
			}),
			schemas.NewText("").Key("received").Content(func(*filament.Context) (string, error) {
				addressLock.Lock()
				defer addressLock.Unlock()

				return cmp.Or(addressReceived, "Nothing received"), nil
			}),
		})

	policy := documents().
		PreviewURLUsing(func(*filament.Context, filament.UploadFile) (string, error) { return "", nil }).
		GetDownloadableFileURLUsing(func(*filament.Context, filament.UploadFile) (string, error) { return " \u00a0\ufeff", nil })
	receipts := filament.NewUpload("receipts").MaxSize(1).AcceptedFileTypes("image/png").
		RateLimit(1).MetadataRateLimit(2).
		ScopeUsing(func(*filament.Context) (string, error) { return "member", nil })
	restricted := filament.NewUpload("restricted").MaxSize(1).AcceptedFileTypes("image/png").
		ScopeUsing(func(*filament.Context) (string, error) { return "", nil })

	countries := filament.NewResourceFromSource(filament.NewDataSource().Name("countries").
		List(filament.NewRecordList().Searchable("name").Sorts("name").Paginated(1, 2)).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			rows := []filament.Record{
				{Key: "hidden", Attributes: map[string]any{"name": "Australia", "region": "Oceania"}},
				{Key: "007", Attributes: map[string]any{"name": "Canada", "region": "Americas"}},
				{Key: 0, Attributes: map[string]any{"name": "Japan", "region": "Asia"}},
			}
			if options.Direction == "desc" {
				slices.Reverse(rows)
			}

			return slices.DeleteFunc(rows, func(row filament.Record) bool {
				return options.ListOptions.Search != nil && !strings.Contains(row.Attributes["name"].(string), *options.ListOptions.Search)
			}), nil
		})).Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Sortable(true), filament.NewAttribute("region")}).
		AuthorizeRecordUsing(func(_ context.Context, row *filament.Record) error { return auth.Allow(row.Key != "hidden") }).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"), tables.NewTextColumn("region")).Poll(10 * time.Second))

	posts := filament.NewResource[persistedArticle]().Slug("posts").AuthorizeResourceUsing(func(ctx context.Context) error {
		here, ok := ctx.(*filament.Context)

		return auth.Allow(!ok || here.Request().Header.Get("X-Hide-Posts") == "")
	})

	return filament.NewPanel("admin").Middleware(web.MiddlewareFunc(requestLocale)).Resources(countries, posts).RealtimeNavigationBadges("posts").Pages(
		filament.NewPage("source-table").Content(filament.NewSchema(countries.GetTable())),
		filament.NewPage("discussions").Content([]filament.Component{
			schemas.NewTimeline().Sources([]filament.TimelineSource{
				collaboration.ForPage[panelUser]().AuthorizeUsing(func(*filament.Context, *panelUser) error { return nil }),
			}),
			schemas.NewCollaborationCenter(),
		}),
		filament.NewPage("timeline").Content([]filament.Component{
			schemas.NewTimeline().Sources([]filament.TimelineSource{
				conformanceTimelineSource("updates"), conformanceTimelineSource("private"), conformanceTimelineSource("notes"),
			}),
		}),
		filament.NewPage("conformance").Title("Conformance").Content([]filament.Component{
			schemas.NewText("Fill in the form."), form, edges, expressions,
			partial, dynamic, nested, submission, limits, custom, rejecting, converted, strict, quiet,
			guardedConformanceForm("guarded_fixed", func(approved *forms.TextInput) filament.Component { return approved.Hidden(true) }),
			guardedConformanceForm("guarded_closure", func(approved *forms.TextInput) filament.Component {
				return approved.Hidden(func(*filament.Context) (bool, error) { return true, nil })
			}),
			guardedConformanceForm("guarded_section", func(approved *forms.TextInput) filament.Component {
				return schemas.NewSection("Approval").Hidden(true).Schema([]filament.Component{approved})
			}),
			guardedConformanceForm("guarded_expression", func(approved *forms.TextInput) filament.Component {
				return approved.Hidden(filament.Value(true).IsTrue())
			}),
			plans, amounts, concealed, crowded, busy, secrets, teams, addresses, lifecycle,
		}),
		conformanceCombinations(),
		subjectConformancePage(),
		selectDefaultsConformancePage(),
		filament.NewPage("checkout").RegisterNavigation(false).
			Breadcrumbs([]filament.Breadcrumb{{Label: "Orders", URL: "/admin/orders"}, {Label: "Checkout"}}).
			Heading(filament.Start([]filament.Component{schemas.NewText("Order"), schemas.NewText("Draft").Badge(true)})).
			Subheading(filament.NewSchema(schemas.NewText("Shipping details"), schemas.NewText("Tomorrow").Key("delivery").LazyLoaded(true))).
			HeaderActions(filament.End([]filament.Component{actions.NewAction("save").SubmitForm("address")})).
			Content([]filament.Component{
				forms.NewForm("payment").Schema(filament.NewSchema(forms.NewTextInput("name"))),
				recordingConformanceFormWithFill("address", map[string]any{"name": "", "copy": ""},
					forms.NewTextInput("name").Required(true).AfterStateUpdated(func(ctx *filament.Context) error {
						ctx.Set("copy", ctx.String("name"))

						return nil
					}),
					forms.NewTextInput("copy")),
			}).
			Footer(filament.Center([]filament.Component{
				actions.NewAction("help").Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "Help", nil })),
			}).RootHeadingLevel(3)),
		filament.NewPage("hidden-fields").Content([]filament.Component{recordingConformanceForm("form",
			forms.NewHidden("source").Default("  web  ").Required(true).Rules([]validation.Rule{rule.Min(3)}).
				FillUsing(func(_ *filament.Context, value any) (any, error) {
					return strings.ToUpper(strings.TrimSpace(value.(string))), nil
				}).
				SubmitUsing(func(_ *filament.Context, value any) (any, error) { return strings.ToLower(value.(string)), nil }).
				Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("seen", ctx.Old.(string)+":"+ctx.String("source"))

				return nil
			}),
			forms.NewHidden("seen").Default(""),
			forms.NewTextInput("private").Hidden(true).Default("server-only"),
			schemas.NewSection("Metadata").StatePath("meta").Schema([]filament.Component{forms.NewHidden("code").Default("draft").Required(true)}),
			forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
				forms.NewHidden("code").Default("fallback").Required(true).
					FillUsing(func(_ *filament.Context, value any) (any, error) {
						return strings.ToUpper(strings.TrimSpace(value.(string))), nil
					}).
					SubmitUsing(func(_ *filament.Context, value any) (any, error) { return strings.ToLower(value.(string)), nil }),
			}),
		).FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"rows": []any{map[string]any{"code": "  row  "}}}, nil
		})}),
		filament.NewPage("file-upload").Content([]filament.Component{acceptingConformanceForm("files",
			forms.NewFileUpload("cover").Upload(policy).Required(true),
			forms.NewFileUpload("photos").Upload(policy).Multiple(true).WithFileNames(true).
				Reorderable(true).PanelLayout("grid").MaxFiles(2).MaxParallelUploads(1).
				ImageEditor(true).ImageAspectRatio("1:1"),
		)}),
		filament.NewPage("upload-access").Content([]filament.Component{
			acceptingConformanceForm("files",
				forms.NewFileUpload("documents").Upload(policy),
				forms.NewFileUpload("receipts").Upload(receipts),
				forms.NewFileUpload("restricted").Upload(restricted),
				forms.NewFileUpload("hidden").Upload(policy).Hidden(true),
				forms.NewFileUpload("disabled").Upload(policy).Disabled(true),
				forms.NewTextInput("ordinary"),
				forms.NewFileUpload("sibling").Upload(policy),
				forms.NewFileUpload("photo").Key("archive.photo").Upload(policy),
				forms.NewRepeater("rows").DefaultItems(0).Key("archive.rows"),
			),
			acceptingConformanceForm("files.archive", forms.NewFileUpload("documents").Upload(policy)),
		}),
		persistenceConformancePage(),
		manualEditConformancePage(),
		filament.NewPage("radio").Content([]filament.Component{forms.NewForm("settings").Schema([]filament.Component{
			forms.NewRadio("status").Options([][2]string{{"draft", "Draft"}, {"published", "Published"}, {"archived", "Archived"}}).
				Descriptions(map[string]string{"draft": "Not visible"}).
				DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "archived", nil }).
				Cards(true).Required(true),
			forms.NewRadio("notify").Boolean().Inline(true),
		})}),
		conformanceTypedRadios(),
		conformanceCheckboxList(),
		conformanceMemberRoles(),
		conformanceMemberRoleFilters(),
		conformanceToggleButtons(),
		conformanceColorPicker(),
		conformanceSelects(),
		conformanceSelectActions(),
		conformanceSelectLabels(),
		conformanceSelectGroups(),
		conformanceCheckboxes(),
		conformanceToggles(),
		conformanceSelectSiblings(),
		conformanceSelectCounts(),
		conformanceTypedChoices(),
		conformanceRepeaterCounts(),
		conformanceSections(),
		conformanceSectionCollapse(),
		conformanceUnorderedList(),
		conformanceTextPresentation(),
		conformanceImages(),
		conformanceCallouts(),
		conformanceEmptyStates(),
		chartsConformancePage(),
		pageFiltersConformancePage(),
		statsConformancePage(),
		conformanceIcons(),
		optionPredicatesConformancePage(),
		fillCallbacksConformancePage(),
		fillCallbackErrorsConformancePage(),
		schemaLayoutConformancePage(),
		gridConformancePage(),
		fieldsetsConformancePage(),
		tabsConformancePage(),
		flexLayoutConformancePage(),
		dynamicItemsConformancePage(),
		sectionSlotsConformancePage(),
		fieldSlotsConformancePage(),
		sectionLabelsConformancePage(),
		actionsConformancePage(),
		notificationButtonsConformancePage(),
		notificationsConformancePage(),
		outcomesConformancePage(),
		entriesConformancePage(),
		textEntriesConformancePage(),
		dateEntriesConformancePage(),
		iconEntriesConformancePage(),
		colorEntriesConformancePage(),
		imageEntriesConformancePage(),
		repeatableEntriesConformancePage(),
		keyValueEntriesConformancePage(),
		keyValueConformancePage(),
		tagsInputConformancePage(),
		builderConformancePage(),
		filament.NewPage("date-time-picker").Content(filament.NewSchema(recordingConformanceForm("pickers",
			forms.NewDatePicker("day").MinDate("2026-03-01T00:30:00+09:00").MaxDate("2026-03-31").Default("2026-03-01"),
			forms.NewTimePicker("alarm").Seconds(false).MinDate("09:05").MinutesStep(15).Default("09:20"),
			forms.NewDateTimePicker("start").Native(false).Seconds(false).MinutesStep(15).
				Date(func(ctx *filament.Context) (bool, error) { return ctx.String("day") != "2026-03-30", nil }).
				MinDate("2026-03-05T09:00").MaxDate("2026-11-01T05:30:00Z").
				Timezone("America/New_York").DisplayFormat("2006-01-02 15:04").Default("2026-03-05 18:30"),
			forms.NewDateRangePicker("period").Format("02/01/2006").DisplayFormat("02.01.2006").
				MinDate("2026-03-01").MaxDate("2026-03-31").DisabledDates([]string{"2026-03-12"}).
				MinDays(2).MaxDays(5).
				Presets([]forms.DateRangePreset{
					forms.DateRangePresetToday,
					forms.NewDateRangePreset("Sale", "2026-03-02", "2026-03-05"),
					forms.DateRangePresetMonthToDate,
				}).Default(map[string]string{"start": "01/03/2026", "end": "02/03/2026"}),
		), recordingConformanceForm("bounds",
			forms.NewDateTimePicker("window").Timezone("America/New_York").
				MinDate("2026-11-01T05:15:00Z").MaxDate("2026-11-01T06:05:00Z").MinutesStep(10),
			forms.NewDateTimePicker("gap").Timezone("America/New_York").MaxDate("2026-03-08T02:30"),
		))),
		approvalConformancePage(),
		ticketDeskConformancePage(),
		tableHeaderConformancePage(),
		recordActionsConformancePage(),
		cellTargetsConformancePage(),
		tableLayoutConformancePage(),
		recordStylesConformancePage(),
		tablesConformancePage(),
		textColumnsConformancePage(),
		columnLayoutConformancePage(),
		iconColumnsConformancePage(),
		colorColumnsConformancePage(),
		imageColumnsConformancePage(),
		tableFiltersConformancePage(),
		tableSelectFiltersConformancePage(),
		tableTernaryConformancePage(),
		tableDatesConformancePage(),
		tableBooleansConformancePage(),
		tableNumbersConformancePage(),
		enumPresentationConformancePage(),
		liveTasksConformancePage(),
		formSettingsConformancePage(),
		filament.NewPage("derived").Content([]filament.Component{
			recordingConformanceFormWithFill("form", map[string]any{"title": "First", "slug": "stored"},
				forms.NewTextInput("title").Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("slug", "hook")

					return nil
				}),
				forms.NewTextInput("slug").Disabled(true).SubmittedWhenDisabled(true).Required(true).
					DeriveUsing(func(ctx *filament.Context) (string, error) {
						return strings.ToLower(ctx.String("title")), nil
					}),
			),
		}),
		filament.NewPage("protected-defaults").Content([]filament.Component{
			recordingConformanceForm("form",
				forms.NewRepeater("items").DefaultItems(0).Schema([]filament.Component{
					forms.NewTextInput("kind").Disabled(true).Default("K").SubmittedWhenDisabled(true),
					forms.NewTextInput("code").Disabled(true).Default(func(ctx *filament.Context) (string, error) {
						return "from-" + ctx.String("kind"), nil
					}).SubmittedWhenDisabled(true),
				}),
				forms.NewTextInput("plan").Disabled(true).Default("free").SubmittedWhenDisabled(true),
				forms.NewTextInput("limit").Disabled(true).Default(func(ctx *filament.Context) (string, error) {
					return "limit-" + ctx.String("plan"), nil
				}).SubmittedWhenDisabled(true),
			), forms.NewForm("hooks").Schema([]filament.Component{
				forms.NewTextInput("category").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("category", "hooked")
					return nil
				}),
				forms.NewRepeater("items").DefaultItems(0).Schema([]filament.Component{
					forms.NewTextInput("code").Disabled(true).Default(func(ctx *filament.Context) (string, error) {
						return "from-" + ctx.String("/category"), nil
					}),
				}),
			}), recordingConformanceForm("editable",
				forms.NewTextInput("plan").Disabled(true).Default("free"),
				forms.NewTextInput("tier").Hidden(true).Default("gold"),
				forms.NewTextInput("summary").Default(func(ctx *filament.Context) (string, error) {
					return "summary-" + ctx.String("plan"), nil
				}),
				forms.NewTextInput("badge").Default(func(ctx *filament.Context) (string, error) {
					return "badge-" + ctx.String("tier"), nil
				}),
			), settledDefaultsConformanceForm("settled-sibling", true, false), settledDefaultsConformanceForm("settled-alone", false, false),
			settledDefaultsConformanceForm("settled-helper", false, true),
			recordingConformanceForm("settled-label",
				forms.NewTextInput("plan").Hidden(true).SubmittedWhenHidden(true),
				forms.NewRepeater("items").DefaultItems(0).Schema([]filament.Component{
					forms.NewTextInput("label").Default(func(ctx *filament.Context) (string, error) {
						return "label-" + ctx.String("../../plan"), nil
					}),
					forms.NewTextInput("code").Disabled(true).SubmittedWhenDisabled(true).Default(func(ctx *filament.Context) (string, error) {
						return "code-" + ctx.String("label"), nil
					}),
				}),
				forms.NewTextInput("trigger").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("seen", ctx.String("items.n1.code"))

					return nil
				}),
				forms.NewTextInput("seen"),
			).FillUsing(func(*filament.Context) (any, error) { return map[string]any{"plan": "real"}, nil }),
			recordingConformanceForm("new-defaults",
				forms.NewTextInput("source").Disabled(func(ctx *filament.Context) (bool, error) {
					return ctx.String("phase") == "review", nil
				}).SubmittedWhenDisabled(true),
				forms.NewTextInput("secondary_source").Disabled(func(ctx *filament.Context) (bool, error) {
					return ctx.String("choice") == "b", nil
				}).SubmittedWhenDisabled(true),
				forms.NewTextInput("phase").Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
					switch ctx.String("phase") {
					case "clear":
						ctx.Set("choice", nil)
					case "assign":
						ctx.Set("choice", "a")
						ctx.Set("pick", 7)
					}

					ctx.Set("phase", "review")

					return nil
				}),
				schemas.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.String("phase") != "review" {
						return nil, nil
					}

					return []filament.Component{
						forms.NewTextInput("secondary_choice").Default(func(ctx *filament.Context) (string, error) {
							return ctx.String("secondary_source"), nil
						}),
						schemas.NewSection("Choice").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
							if ctx.Get("secondary_choice") == nil {
								return nil, nil
							}

							return []filament.Component{forms.NewTextInput("choice").Default(func(ctx *filament.Context) (string, error) {
								return ctx.String("source"), nil
							})}, nil
						}),
						forms.NewSelect("pick").Multiple(func(ctx *filament.Context) (bool, error) {
							return ctx.String("secondary_choice") == "c", nil
						}).Options([]forms.SelectOption{{Value: "7", Label: "Seven"}}),
					}, nil
				}),
			).FillUsing(func(*filament.Context) (any, error) {
				return map[string]any{"source": "b", "secondary_source": "d", "phase": "draft"}, nil
			}),
			recordingConformanceForm("converted-defaults",
				forms.NewTextInput("mode"),
				forms.NewTextInput("source").Disabled(func(ctx *filament.Context) (bool, error) {
					return ctx.Get("mode") == "7", nil
				}).SubmittedWhenDisabled(true),
				forms.NewTextInput("phase").Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
					if ctx.Get("phase") == "assign" || ctx.Get("phase") == "invalid" {
						ctx.Set("pick", 7)
						ctx.Set("cleared", nil)
						ctx.Set("switching", []any{7, 8})
						ctx.Set("rows", []any{map[string]any{"name": "written", "clear": nil}})
					}
					if ctx.Get("phase") == "invalid" {
						ctx.Set("confirmation", nil)
					}
					ctx.Set("mode", 7)
					ctx.Set("phase", "review")

					return nil
				}),
				schemas.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.Get("phase") != "review" {
						return nil, nil
					}

					return []filament.Component{
						forms.NewTextInput("choice").Default(func(ctx *filament.Context) (string, error) { return ctx.String("source"), nil }),
						forms.NewSelect("switching").Multiple(func(ctx *filament.Context) (bool, error) { return ctx.Get("choice") == "b", nil }).Options([]forms.SelectOption{{Value: "7", Label: "Seven"}, {Value: "8", Label: "Eight"}}),
						schemas.NewSection("Converted").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
							if ctx.Get("mode") != "7" {
								return nil, nil
							}

							return []filament.Component{
								forms.NewTextInput("after_conversion").Required(true).Default(func(ctx *filament.Context) (string, error) { return ctx.String("source"), nil }),
								forms.NewSelect("pick").Options([]forms.SelectOption{{Value: "7", Label: "Seven"}}).Default("7"),
								newConformanceEmptyList("cleared"),
								forms.NewTextInput("confirmation").Required(true).Default("confirmed"),
								forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
									forms.NewTextInput("name").Default("fallback").FillUsing(func(_ *filament.Context, value any) (any, error) { return "filled:" + value.(string), nil }),
									forms.NewTextInput("clear").Default("fallback"),
									forms.NewTextInput("derived").Default(func(ctx *filament.Context) (string, error) { return ctx.String("../../source"), nil }),
								}),
							}, nil
						}),
					}, nil
				}),
			).FillUsing(func(*filament.Context) (any, error) {
				return map[string]any{"mode": "draft", "source": "b", "phase": "draft"}, nil
			}),
			recordingConformanceForm("protected-numbers",
				forms.NewTextInput("mode").Submitted(false),
				forms.NewTextInput("phase").Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("mode", "review")

					return nil
				}),
				forms.NewTextInput("source").
					Type(func(ctx *filament.Context) (forms.InputType, error) {
						if ctx.Get("mode") == "review" && ctx.Get("trigger") == json.Number("7") {
							return forms.InputTypeInteger, nil
						}

						return forms.InputTypeText, nil
					}).
					Disabled(func(ctx *filament.Context) (bool, error) { return ctx.Get("mode") == "review", nil }).
					SubmittedWhenDisabled(true).
					FillUsing(func(_ *filament.Context, value any) (any, error) {
						number, err := strconv.Atoi(fmt.Sprint(value))

						return number + 1, err
					}),
				forms.NewSelect("choices").Options([]forms.SelectOption{{Value: "7", Label: "Seven"}, {Value: "8", Label: "Eight"}}).
					Multiple(func(ctx *filament.Context) (bool, error) {
						return ctx.Get("mode") != "review" || ctx.Get("trigger") == json.Number("7"), nil
					}).
					Disabled(func(ctx *filament.Context) (bool, error) { return ctx.Get("mode") == "review", nil }).
					SubmittedWhenDisabled(true),
				forms.NewTextInput("trigger").
					Type(func(ctx *filament.Context) (forms.InputType, error) {
						if ctx.Get("mode") == "review" {
							return forms.InputTypeInteger, nil
						}

						return forms.InputTypeText, nil
					}).
					Disabled(func(ctx *filament.Context) (bool, error) { return ctx.Get("mode") == "review", nil }).
					Submitted(false),
				forms.NewTextInput("reverse").
					Type(func(ctx *filament.Context) (forms.InputType, error) {
						if ctx.Get("mode") == "review" {
							return forms.InputTypeText, nil
						}

						return forms.InputTypeInteger, nil
					}).
					Hidden(func(ctx *filament.Context) (bool, error) { return ctx.Get("mode") == "review", nil }).
					SubmittedWhenHidden(true),
				forms.NewRepeater("rows").DefaultItems(0).
					Disabled(func(ctx *filament.Context) (bool, error) { return ctx.Get("mode") == "review", nil }).
					SubmittedWhenDisabled(true).
					Schema([]filament.Component{
						forms.NewTextInput("quantity").Type(func(ctx *filament.Context) (forms.InputType, error) {
							if ctx.Get("../../mode") == "review" {
								return forms.InputTypeInteger, nil
							}

							return forms.InputTypeText, nil
						}),
					}),
				schemas.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.Get("mode") != "review" {
						return nil, nil
					}

					return []filament.Component{
						forms.NewTextInput("derived").Default(func(ctx *filament.Context) (string, error) {
							if fmt.Sprint(ctx.Get("source")) == "7" && ctx.Get("source") != "7" && ctx.Get("reverse") == "23" && fmt.Sprint(ctx.Get("rows.0.quantity")) == "11" && ctx.Get("rows.0.quantity") != "11" {
								return "converted", nil
							}

							return "stale", nil
						}),
						forms.NewTextInput("protected_derived").Disabled(true).SubmittedWhenDisabled(true).
							Default(func(ctx *filament.Context) (string, error) {
								if fmt.Sprint(ctx.Get("source")) == "7" && ctx.Get("source") != "7" {
									return "converted", nil
								}

								return "stale", nil
							}),
						forms.NewTextInput("confirmation").Required(true),
					}, nil
				}),
			).FillUsing(func(*filament.Context) (any, error) {
				return map[string]any{"mode": "draft", "source": "6", "choices": []any{7, 8}, "trigger": "7", "reverse": 23, "rows": []any{map[string]any{"quantity": "11"}}}, nil
			}),
		}),
		filament.NewPage("expression-basics").Content([]filament.Component{recordingConformanceForm("form",
			forms.NewTextInput("mode"),
			forms.NewTextInput("secret").Default("server-only").Hidden(true),
			forms.NewTextInput("token").Required(true).Hidden(filament.State("secret").IsFilled()),
			schemas.NewSection("Details").Key("details").StatePath("details").
				Visible(filament.State("mode").Is("on")).
				Schema([]filament.Component{forms.NewTextInput("email").Email().Required(true)}),
		)}),
		filament.NewPage("lock-resolution").Content([]filament.Component{lockResolution}),
		filament.NewPage("expression-reads").Content([]filament.Component{forms.NewForm("form").Schema([]filament.Component{
			schemas.NewSection("Vault").StatePath("vault").Hidden(true).Schema([]filament.Component{forms.NewTextInput("pin").Default("4321")}),
			forms.NewTextInput("email").Email().Required(true).Hidden(filament.State("vault").Is(map[string]any{"pin": "4321"})),
			schemas.NewText(filament.When(filament.State("vault").Is(map[string]any{"pin": "4321"}), "exposed", "withheld")).Key("audit"),
			schemas.NewSection("Address").StatePath("address").Schema([]filament.Component{forms.NewTextInput("city").Default("Paris")}),
			schemas.NewText(filament.When(filament.State("address").IsFilled(), "container", "not a field")).Key("container"),
			schemas.NewText(filament.When(filament.State("address.city").Is("Paris"), "Paris", "other")).Key("city-report"),
		})}),
		textInputsConformancePage(),
		fieldBasesConformancePage(),
		fieldWrapperConformancePage(),
		entryWrapperConformancePage(),
		filament.NewPage("rich-editor").Content([]filament.Component{
			recordingConformanceFormWithFill("post", map[string]any{},
				forms.NewRichEditor("body").RichContent(forms.NewRichContent().JSON(true)).JSON(false).Required(true).MaxLength(12).Placeholder("Write a post…").
					AfterStateUpdated(func(ctx *filament.Context) error {
						ctx.Set("summary", ctx.Old)

						return nil
					}),
				forms.NewRichEditor("summary").Default("<p>Draft</p>").RichContent(forms.NewRichContent().JSON(true).LinkProtocols([]string{"https"})).MinLength(2),
			),
		}),
		richEditorFormattingPage(),
		richEditorAttachmentsPage(),
		richEditorBlocksPage(),
		richEditorMentionsPage(),
		repeaterOperationsConformancePage(),
		repeaterSimpleConformancePage(),
		filament.NewPage("item-defaults").Content([]filament.Component{
			forms.NewForm("form").MaxItemsForProcessing(4).
				FillUsing(func(*filament.Context) (any, error) {
					return map[string]any{"empty": []any{}, "cleared": nil}, nil
				}).Schema([]filament.Component{
				forms.NewRepeater("empty"),
				forms.NewRepeater("cleared"),
				forms.NewRepeater("teams").Default(func(*filament.Context) (any, error) {
					return []map[string]any{{"name": "A"}, {"name": "B", "members": []any{}}}, nil
				}).Schema([]filament.Component{
					forms.NewTextInput("name"),
					forms.NewRepeater("members").DefaultItems(func(*filament.Context) (int, error) { return 2, nil }).
						Table([]schemas.TableColumn{schemas.NewTableColumn("Role")}).Compact(true).
						Schema([]filament.Component{
							forms.NewTextInput("role").Default("member").FillUsing(func(_ *filament.Context, value any) (string, error) {
								return value.(string) + "!", nil
							}),
						}),
				}),
			}),
		}),
		filament.NewPage("repeater-simple-invalid").Content([]filament.Component{
			forms.NewForm("form").Schema([]filament.Component{
				schemas.NewSection("Dynamic").Schema(func(*filament.Context) ([]filament.Component, error) {
					return []filament.Component{
						forms.NewRepeater("items").DefaultItems(0).Simple(forms.NewTextInput("value")).RecordIdentity(true),
					}, nil
				}),
			}),
		}),
		filament.NewPage("record-items").Content([]filament.Component{recordingConformanceForm("form",
			forms.NewRepeater("notes").DefaultItems(0).RecordIdentity(true).
				Cloneable(filament.State("body").IsNot("locked")).
				AfterStateUpdated(func(ctx *filament.Context) error {
					if ctx.Request().Header.Get("X-Record-Items-Replace") == "true" {
						ctx.Set("notes", []any{map[string]any{"_record": 13, "body": "First", "parts": []any{map[string]any{"_record": 22, "body": "Nested"}}}})
					}

					return nil
				}).
				Disabled(func(ctx *filament.Context) (bool, error) {
					return ctx.Request().Header.Get("X-Record-Items-Locked") == "true", nil
				}).
				SubmittedWhenDisabled(true).Schema([]filament.Component{
				forms.NewTextInput("body").Required(true).Disabled(protectedItems).SubmittedWhenDisabled(true),
				forms.NewRepeater("parts").DefaultItems(0).RecordIdentity(true).
					Disabled(func(ctx *filament.Context) (bool, error) {
						return ctx.Request().Header.Get("X-Record-Parts-Protected") == "true", nil
					}).
					SubmittedWhenDisabled(true).Schema([]filament.Component{forms.NewTextInput("body").Disabled(protectedItems).SubmittedWhenDisabled(true)}),
				infolists.NewTextEntry("status").State(filament.When(filament.State("_record").IsFilled(), "Existing", "New")),
			}),
		).FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"notes": []any{
				map[string]any{"_record": 7, "body": "First", "parts": []any{map[string]any{"_record": 21, "body": "Nested"}}},
				map[string]any{"_record": 13, "body": "Second", "parts": []any{}},
			}}, nil
		})}),
		conformanceRegressionsPage(),
		filament.NewPage("inbox").Content([]filament.Component{
			schemas.NewInbox().Sources(
				func(*filament.Context) ([]*schemas.InboxItem, error) {
					return []*schemas.InboxItem{
						schemas.NewInboxItem("call-42").Title("Call Acme").AssignedToGroup("7", "Sales", true).Actions(
							actions.NewAction("complete").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (int, error) { return 42, nil })),
						),
					}, nil
				},
				func(*filament.Context) ([]*schemas.InboxItem, error) {
					return []*schemas.InboxItem{
						schemas.NewInboxItem("visit-3").Title("Visit North").AssignedTo("7", "Sam", false),
						schemas.NewInboxItem("visit-4").Title("Visit South"),
					}, nil
				},
			),
		}),
		filament.NewPage("validation").Content([]filament.Component{conformanceValidation()}),
		filament.NewPage("validation-shortcuts").Content([]filament.Component{conformanceValidationShortcuts()}),
		filament.NewPage("section-save").RegisterNavigation(false).Content([]filament.Component{recordingConformanceForm("order",
			schemas.NewSection("Delivery").Key("delivery").Schema([]filament.Component{
				forms.NewTextInput("city").Required(true).Same("destination").SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					return strings.ToUpper(value.(string)), nil
				}),
				forms.NewTextInput("check").Required(true).Submitted(false),
				forms.NewTextInput("locked").Disabled(true),
			}).Footer([]filament.Component{actions.NewAction("save").SaveFormComponentOnly("delivery")}),
			forms.NewTextInput("destination"),
			forms.NewTextInput("note").Required(true),
			actions.NewAction("saveNote").Before(func(ctx *filament.Context) error { return ctx.ValidateSchema("order.destination") }).SaveFormComponentOnly("note"),
			actions.NewAction("denied").SaveFormComponentOnly("note").AuthorizeUsing(func(*filament.Context) error { return auth.Allow(false) }),
		)}),
		wizardConformancePage(),
		filament.NewPage("lazy-entries").Content([]filament.Component{
			infolists.NewTextEntry("health").LazyLoadedStateGroup(conformanceMetrics).LazyLoadedStateKey("score").Badge(true),
			infolists.NewTextEntry("flag").LazyLoadedStateGroup(conformanceMetrics),
			infolists.NewTextEntry("rank").LazyLoadedStateGroup(conformanceMetrics).Placeholder("Unranked"),
			infolists.NewTextEntry("summary").State("Ready").LazyLoadedState(true).LazyLoadedState(false),
			forms.NewForm("editor").Schema([]filament.Component{
				forms.NewTextInput("period").Default("month"),
				infolists.NewTextEntry("report").
					State(func(ctx *filament.Context) (any, error) { return ctx.String("period"), nil }).
					LazyLoadedState(func(ctx *filament.Context) (bool, error) { return ctx.String("period") != "none", nil }),
			}),
		}),
		filament.NewPage("lazy-loading").Content([]filament.Component{
			schemas.NewText("Revenue").Key("total").LazyLoaded(true).Poll(10 * time.Second),
			schemas.NewText("Static").Key("static").LazyLoaded(true).LazyLoaded(false),
			recordingConformanceForm("editor",
				forms.NewTextInput("period").Default("month").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("period", "hook-ran")

					return nil
				}),
				schemas.NewSection("Details").Key("details").Schema(filament.NewSchema(
					forms.NewTextInput("name").Default("Draft").Required(true),
					schemas.NewText(func(ctx *filament.Context) (string, error) { return ctx.String("period"), nil }),
					schemas.NewText("Nested").Key("nested").LazyLoaded(true),
				).LazyLoaded(true)),
			),
		}),
		filament.NewPage("polling").Content([]filament.Component{
			schemas.NewText("Revenue").Key("total").Poll(10 * time.Second),
			schemas.NewText("Static").Key("static").Poll(time.Minute).WithoutPolling(),
			recordingConformanceForm("filters",
				forms.NewTextInput("period").Default("month").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("period", "hook-ran")

					return nil
				}),
				schemas.NewText(func(ctx *filament.Context) (string, error) { return ctx.String("period"), nil }).Key("amount").
					Poll(func(ctx *filament.Context) (*time.Duration, error) {
						interval := 5 * time.Second
						switch ctx.String("period") {
						case "stopped":
							return nil, nil
						case "year":
							interval = 30 * time.Second
						}

						return &interval, nil
					}).
					Hidden(func(ctx *filament.Context) (bool, error) { return ctx.String("period") == "denied", nil }),
				schemas.NewSection("").Hidden(filament.State("period").Is("month")).Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					return []filament.Component{
						schemas.NewText("Conditional").Key("conditional").Poll(time.Second),
					}, nil
				}),
			),
			newConformanceNode("polling-card", "custom", nil).Poll(250 * time.Millisecond).
				Schema([]filament.Component{schemas.NewText("Service ready")}),
			actions.NewAction("open").Modal(schemas.NewModal().Schema([]filament.Component{
				schemas.NewText("Modal total").Key("modalTotal").Poll(time.Second),
				forms.NewForm("filters").Schema([]filament.Component{
					forms.NewTextInput("period"),
					schemas.NewText(func(ctx *filament.Context) (string, error) { return ctx.String("period"), nil }).Key("amount").Poll(time.Second),
				}),
			})),
		}),
		filament.NewPage("record-updates").Content([]filament.Component{
			schemas.NewSection("Summary").Key("summary").
				Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
					return &persistedArticle{ID: 7}, nil
				})).
				Realtime(func(ctx *filament.Context) (bool, error) {
					article, err := ctx.Subject[persistedArticle]()

					return article != nil && article.ID == 7, err
				}).Schema([]filament.Component{schemas.NewText("Published")}),
			&staticRecordText{schemas.NewText("Static").Key("static").Realtime(true).Realtime(false)},
		}),
		filament.NewPage("shipment").Content([]filament.Component{
			schemas.NewText(func(ctx *filament.Context) (string, error) {
				shipment, err := ctx.Subject[map[string]any]()
				if err != nil {
					return "", err
				}

				return (*shipment)["status"].(string), nil
			}).Key("status").
				Subject(filament.NewMapSubject(map[string]any{"id": 7, "status": "In transit"})).
				SubjectKey(func(ctx *filament.Context) (string, error) {
					shipment, err := ctx.Subject[map[string]any]()
					if err != nil {
						return "", err
					}

					return fmt.Sprintf("shipments.%v", (*shipment)["id"]), nil
				}).Realtime(true),
		}),
		filament.NewPage("live-list").Content([]filament.Component{schemas.NewText("Open posts").Key("open").RealtimeList("posts")}),
		filament.NewPage("numbers").Title("Numbers").Content([]filament.Component{conformanceNumbers()}),
		filament.NewPage("text-colors").Content([]filament.Component{conformanceTextColors()}),
		filament.NewPage("custom-colors").Content([]filament.Component{conformanceCustomColors()}),
	)
}

type staticRecordText struct{ *schemas.Text }

func (*staticRecordText) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"refreshSubject": filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "custom", nil }),
	}
}

func conformanceCustomColors() *forms.Form {
	const (
		navy  filament.Color = "navy"
		brand filament.Color = "brand"
	)

	return forms.NewForm("styling").Schema([]filament.Component{
		forms.NewTextInput("mode"),
		schemas.NewText("Fixed").Color(navy).Size(filament.TextSizeLarge).Weight(filament.FontWeightBold).Badge(true),
		schemas.NewText("Callback").Color(func(ctx *filament.Context) (filament.Color, error) {
			if ctx.String("mode") == "brand" {
				return brand, nil
			}

			return filament.ColorIndigo, nil
		}),
		schemas.NewText("Expression").Color(filament.When(filament.State("mode").Is("brand"), brand, navy)),
		schemas.NewText("Reset").Color(func(*filament.Context) (filament.Color, error) { panic("replaced color callback ran") }).Color(filament.ColorGray).Badge(true).Badge(false),
	})
}

func conformanceTextColors() *forms.Form {
	return forms.NewForm("styling").Schema([]filament.Component{
		forms.NewTextInput("status"),
		schemas.NewSection("Publication").Key("article").StatePath("article").Schema([]filament.Component{
			forms.NewTextInput("status"),
			schemas.NewText("Default"),
			schemas.NewText("Published").Color(filament.ColorSuccess).Size(filament.TextSizeLarge).Weight(filament.FontWeightBold).Badge(true),
			schemas.NewText("").
				Content(filament.When(filament.State("status").Is("published"), "Published", "Draft")).
				Color(filament.When(filament.State("status").Is("published"), filament.ColorSuccess, filament.ColorWarning)).
				Size(filament.When(filament.State("status").Is("published"), filament.TextSizeExtraLarge, filament.TextSizeExtraSmall)).
				Weight(filament.When(filament.State("status").Is("published"), filament.FontWeightSemiBold, filament.FontWeightMedium)).
				Badge(filament.State("status").Is("published")).
				Hidden(filament.State("status").Is("hidden")),
			schemas.NewText("Server color").Color(func(ctx *filament.Context) (filament.Color, error) {
				if ctx.String("status") == "published" {
					return filament.ColorSuccess, nil
				}

				return filament.ColorDanger, nil
			}),
			schemas.NewText("Secret").Color(filament.ColorDanger).Hidden(true),
			schemas.NewText("Server typography").
				Size(func(ctx *filament.Context) (filament.TextSize, error) {
					if ctx.String("status") == "published" {
						return filament.TextSizeMedium, nil
					}

					return filament.TextSizeLarge, nil
				}).
				Weight(func(ctx *filament.Context) (filament.FontWeight, error) {
					if ctx.String("status") == "published" {
						return filament.FontWeightBold, nil
					}

					return filament.FontWeightNormal, nil
				}).
				Badge(func(ctx *filament.Context) (bool, error) {
					return ctx.String("status") == "published", nil
				}),
			schemas.NewText("Reset").
				Color(func(*filament.Context) (filament.Color, error) {
					return "", errors.New("replaced color evaluated")
				}).Color(filament.ColorGray).
				Size(func(*filament.Context) (filament.TextSize, error) {
					return "", errors.New("replaced size evaluated")
				}).Size(filament.TextSizeSmall).
				Weight(func(*filament.Context) (filament.FontWeight, error) {
					return "", errors.New("replaced weight evaluated")
				}).Weight(filament.FontWeightNormal).
				Badge(func(*filament.Context) (bool, error) {
					return false, errors.New("replaced badge evaluated")
				}).Badge(false),
		}),
	})
}

func conformanceRegressionsPage() *filament.Page {
	options := []forms.SelectOption{
		forms.NewSelectOption("0", "Zero"), forms.NewSelectOption("00", "Double zero"),
		forms.NewSelectOption("01", "Leading one"), forms.NewSelectOption("1", "One"),
	}
	search := func(_ *filament.Context, search *string) ([]forms.SelectOption, error) {
		if search == nil {
			return nil, nil
		}

		return options, nil
	}
	resolve := func(*filament.Context, []string) ([]forms.SelectOption, error) { return options, nil }
	owners := func(key string, order []string) *forms.Form {
		schema := []filament.Component{
			forms.NewTextInput("mode").Default("a").Live(true),
			forms.NewTextInput("shared_extra").Default("prefix"),
		}
		for _, owner := range order {
			schema = append(schema, schemas.NewSection(owner).Key(owner).StatePath("shared").
				Visible(func(ctx *filament.Context) (bool, error) { return ctx.String("/mode") == owner, nil }).
				Schema([]filament.Component{
					forms.NewTextInput("value"),
					forms.NewRepeater("groups").DefaultItems(0).Schema([]filament.Component{
						forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("value")}),
					}),
				}))
		}

		return recordingConformanceForm(key, schema...).FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"mode": "a", "shared_extra": "prefix", "shared": map[string]any{
				"value": "server", "groups": []any{map[string]any{"members": []any{map[string]any{"value": "nested-server"}}}},
			}}, nil
		})
	}
	submissionOwners := func(key string, order []string) *forms.Form {
		schema := []filament.Component{forms.NewTextInput("groups_extra").Default("prefix")}
		for _, owner := range order {
			name := "excluded_value"
			if owner == "kept" {
				name = "value"
			}
			schema = append(schema, forms.NewRepeater("groups").DefaultItems(0).Key(owner).Submitted(owner == "kept").Schema([]filament.Component{
				forms.NewTextInput(name).Rules([]validation.Rule{rule.Min(3)}),
				forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput(name).Rules([]validation.Rule{rule.Min(3)})}),
			}))
		}

		return recordingConformanceForm(key, schema...)
	}

	var saved atomic.Bool

	return filament.NewPage("regressions").Content([]filament.Component{
		forms.NewForm("partial").Schema([]filament.Component{
			forms.NewTextInput("mode").Default("on").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"vault.secret", "vault.rows", "control"}).
				AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("secret", "changed-secret")
					ctx.Set("rows.0.secret", "changed-row")
					ctx.Set("control", "checked")

					return nil
				}),
			schemas.NewSection("Vault").Key("vault").Hidden(func(ctx *filament.Context) (bool, error) {
				return ctx.String("mode") != "on", nil
			}).Schema([]filament.Component{
				forms.NewTextInput("secret").Default("server-secret"),
				forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("secret")}),
			}),
			forms.NewTextInput("control").Default("control"),
		}).FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"rows": []any{map[string]any{"secret": "server-row"}}}, nil
		}),
		owners("owners", []string{"a", "b"}),
		owners("reversed", []string{"b", "a"}),
		recordingConformanceForm("identities",
			forms.NewSelect("single").Options(options).Live(true),
			forms.NewSelect("multiple").Multiple(true).Options(options),
			forms.NewSelect("remote").Searchable(true).Options(search).GetOptionLabelsUsing(resolve),
			forms.NewSelect("remotes").Multiple(true).Searchable(true).Options(search).GetOptionLabelsUsing(resolve),
		).FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"single": "0", "multiple": []string{"0", "00", "01", "1"}, "remote": "00", "remotes": []string{"0", "00", "01", "1"}}, nil
		}),
		submissionOwners("excluded", []string{"omitted", "kept"}),
		submissionOwners("excluded_reversed", []string{"kept", "omitted"}),
		forms.NewForm("account"),
		forms.NewForm("account.profile").Schema([]filament.Component{
			forms.NewTextInput("name").Default("Ada"),
		}),
		forms.NewForm("writer").Schema([]filament.Component{
			forms.NewTextInput("trigger").AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("mode", ctx.Get("trigger"))

				return nil
			}),
			forms.NewTextInput("mode"),
			forms.NewTextInput("marker"),
			schemas.NewSection("Tools").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				mode := ctx.String("mode")
				methods := map[string]filament.Method{}

				switch mode {
				case "missing":
				case "read":
					methods["run"] = filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return "read", nil })
				default:
					methods["run"] = filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						ctx.Set("marker", mode)

						return mode, nil
					})
				}

				return []filament.Component{newConformanceNode("tool", "tool", methods).Disabled(mode == "disabled")}, nil
			}),
		}),
		forms.NewForm("reject_rows").Schema([]filament.Component{
			forms.NewRepeater("teams").DefaultItems(0).Schema([]filament.Component{
				forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("email")}),
			}),
		}).SubmitUsing(func(*filament.Context, map[string]any) error {
			var invalid validation.Errors
			invalid.Add("teams.0.members.1.email", "Already taken.")
			invalid.Add("teams.4.members.0.email", "Unknown team.")

			return &web.InputError{Fields: invalid}
		}),
		forms.NewForm("reload_failure").FillUsing(func(*filament.Context) (any, error) {
			if saved.Load() {
				return nil, errors.New("failed to reload")
			}

			return map[string]any{}, nil
		}).SubmitUsing(func(*filament.Context, struct{}) error {
			saved.Store(true)

			return nil
		}),
	})
}

func protectedItems(ctx *filament.Context) (bool, error) {
	return ctx.Request().Header.Get("X-Record-Items-Protected") == "true", nil
}

// guardedConformanceForm returns a form whose approved field, which place
// hides, decides whether the payout is disabled, and so whether it submits
// the server's value.
func guardedConformanceForm(key string, place func(approved *forms.TextInput) filament.Component) *forms.Form {
	return recordingConformanceForm(key,
		place(forms.NewTextInput("approved").SubmittedWhenHidden(true)),
		forms.NewTextInput("payout").Disabled(filament.State("approved").IsBlank()).SubmittedWhenDisabled(true),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"approved": "", "payout": "safe"}, nil
	})
}

// conformanceAddresses is what the addresses form submits, as nested objects
// and lists, which a flat map of state paths doesn't decode into.
type conformanceAddresses struct {
	Address struct {
		City  *string `json:"city"`
		Lines []struct {
			Line *string `json:"line"`
		} `json:"lines"`
	} `json:"address"`
	Members []struct {
		Name *string `json:"name"`
		Meta struct {
			Role *string `json:"role"`
		} `json:"meta"`
	} `json:"members"`
}

// conformanceValidationShortcuts returns the form keyed shortcuts, on its own
// page, /admin/validation-shortcuts, whose fields use rule shortcuts with
// paths relative to their container, from a parent and from the form.
func conformanceValidationShortcuts() *forms.Form {
	return recordingConformanceForm("shortcuts",
		forms.NewTextInput("type"),
		forms.NewTextInput("email"),
		schemas.NewSection("Billing").StatePath("billing").Schema([]filament.Component{
			forms.NewTextInput("company").RequiredIf("../type", "business"),
			forms.NewTextInput("contact_email").Different("/email"),
			forms.NewTextInput("confirmation").Same("/email"),
		}),
		forms.NewTextInput("username").AlphaDash().StartsWith("user_").ValidationMessages(map[string]string{"starts_with": "Start with user_."}),
		forms.NewTextInput("status").In([]string{"draft", "published"}),
		forms.NewTextInput("code").Regex(`^[A-Z]{3}$`),
		forms.NewTextInput("slug").NotIn([]string{"admin"}),
		forms.NewTextInput("min_price").Numeric(),
		forms.NewTextInput("max_price").Numeric().GT("min_price"),
		forms.NewSelect("kinds").Multiple(true).
			Options([]forms.SelectOption{forms.NewSelectOption("", "None"), forms.NewSelectOption("a", "A")}).
			In([]string{"a"}),
		forms.NewRepeater("teams").Schema([]filament.Component{
			forms.NewSelect("codes").Multiple(true).
				Options([]forms.SelectOption{forms.NewSelectOption("1", "One"), forms.NewSelectOption("01", "Zero one")}).
				Distinct(),
		}),
	)
}

// conformanceValidation returns the form keyed validation, on its own page,
// /admin/validation, whose fields have application rules, attributes and
// messages alongside their built-in checks. It's on its own page since cases
// match the main page's whole schema.
func conformanceValidation() *forms.Form {
	return recordingConformanceForm("validation",
		forms.NewTextInput("username").
			Required(true).
			MaxLength(20).
			Rules([]validation.Rule{rule.Message(rule.AlphaDash, "Use letters, numbers, dashes or underscores.")}).
			ValidationAttribute("login name"),
		forms.NewTextInput("nickname").
			Required(true).
			ValidationAttribute("handle").
			ValidationMessages(map[string]string{"required": "We need your :attribute."}),
		forms.NewTextInput("plan"),
		forms.NewTextInput("seats").Rules(func(ctx *filament.Context) ([]validation.Rule, error) {
			if ctx.Get("plan") == "team" {
				return []validation.Rule{rule.Required}, nil
			}

			return nil, nil
		}),
		forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("email"),
			forms.NewTextInput("confirm_email").Rules([]validation.Rule{
				rule.Func(func(_ context.Context, field validation.Field) error {
					if field.Value != field.Other("email").Value {
						return field.Fail("The emails must match.")
					}

					return nil
				}),
			}),
		}),
		forms.NewTextInput("code").
			Label("Code").
			Rules([]validation.Rule{rule.Func(func(_ context.Context, field validation.Field) error {
				if field.Value == "admin" {
					return field.Fail(":attribute can't be admin.")
				}

				return nil
			})}),
		forms.NewTextInput("token").
			Submitted(false).
			Validated(false).
			Rules([]validation.Rule{rule.Min(10)}),
		forms.NewTextInput("pin").
			Submitted(false).
			Rules([]validation.Rule{rule.Min(4)}),
		forms.NewTextInput("lead").Rules([]validation.Rule{
			rule.Func(func(_ context.Context, field validation.Field) error {
				if field.Value != field.Other("members.k1.email").Value {
					return field.Fail("The lead must match the first member.")
				}

				return nil
			}),
		}),
		forms.NewTextInput("slug").
			Rules([]validation.Rule{
				rule.Message(rule.AlphaDash, "Use <em>letters</em>, numbers, dashes or underscores."),
				rule.Message(rule.Min(5), "Use at least 5 characters."),
			}).
			ShowAllValidationMessages(true).
			AllowHtmlValidationMessages(true),
	)
}

// textInputsConformancePage is the page for the text-input cases, whose
// models' datalist follows the manufacturer beside them.
func textInputsConformancePage() *filament.Page {
	models := func() *forms.TextInput {
		return forms.NewTextInput("model").Datalist(func(ctx *filament.Context) ([]string, error) {
			switch ctx.String("manufacturer") {
			case "Ford":
				return []string{"Fiesta", "Focus"}, nil
			case "Toyota":
				return []string{"Corolla", "Yaris"}, nil
			default:
				return nil, nil
			}
		})
	}

	return filament.NewPage("text-inputs").Content([]filament.Component{
		forms.NewForm("clipboard").Schema([]filament.Component{
			forms.NewTextInput("mode").Live(true),
			forms.NewTextInput("defaults"),
			forms.NewTextInput("fixed").Copyable(true).CopyMessage("Reference copied"),
			forms.NewTextInput("callback").
				Copyable(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "enabled", nil }).
				CopyMessage(func(ctx *filament.Context) (string, error) {
					if ctx.String("mode") == "enabled" {
						return "Ready", nil
					}

					return "Waiting", nil
				}),
			forms.NewTextInput("expression").
				Copyable(filament.State("mode").Is("enabled")).
				CopyMessage(filament.When(filament.State("mode").Is("enabled"), "Ready", "Waiting")),
			forms.NewTextInput("reset").
				Copyable(func(*filament.Context) (bool, error) { panic("replaced clipboard callback ran") }).
				CopyMessage(func(*filament.Context) (string, error) { panic("replaced message callback ran") }).
				Copyable(true).CopyMessage(""),
			forms.NewTextInput("disabled").Copyable(true).CopyMessage("Kept").Copyable(false).Disabled(true),
		}),
		forms.NewForm("affixes").Schema([]filament.Component{
			forms.NewTextInput("mode").Live(true),
			forms.NewTextInput("fixed").Prefix("https://").Suffix(".com").InlineSuffix(true).PrefixIcon(filament.HeroiconGlobeAlt).PrefixIconColor(filament.ColorSuccess),
			forms.NewTextInput("callback").InlineSuffix(true).SuffixIcon(func(ctx *filament.Context) (string, error) {
				if ctx.String("mode") == "on" {
					return filament.HeroiconCheckCircle, nil
				}

				return "", nil
			}),
			forms.NewTextInput("expression").
				Prefix(filament.When(filament.State("mode").Is("on"), "€", "")).
				InlinePrefix(filament.State("mode").Is("on")),
		}),
		recordingConformanceForm("settings",
			forms.NewTextInput("mode").Live(true),
			forms.NewTextInput("code").Length(4).InputMode("numeric").Autocomplete("one-time-code").Autocapitalize("off").ReadOnly(true),
			forms.NewTextInput("name").MinLength(2).MaxLength(5).Trim(true),
			forms.NewTextInput("phone").Tel().TelRegex(`^[0-9]+$`),
			forms.NewTextInput("contact").Type(filament.When(filament.State("mode").Is("on"), forms.InputTypeEmail, forms.InputTypeText)),
			forms.NewTextInput("amount").Type(func(ctx *filament.Context) (forms.InputType, error) {
				if ctx.String("mode") == "on" {
					return forms.InputTypeNumeric, nil
				}

				return forms.InputTypeText, nil
			}),
			forms.NewTextInput("plain").Email().Type(forms.InputTypeText),
			forms.NewTextInput("pin").Numeric().MaxLength(3),
		),
		recordingConformanceForm("cleanup",
			forms.NewTextInput("symbol").Length(1).ValidationMessages(map[string]string{"size": "Use one character."}),
			forms.NewTextInput("amount").Numeric().StripCharacters([]string{"$", ","}).Trim(true).Length(4),
			forms.NewTextInput("phone").Tel().StripCharacters("-").
				TelRegex(func(ctx *filament.Context) (string, error) {
					if ctx.String("symbol") == "🙂" {
						return `^[0-9]{4}$`, nil
					}

					return `^[0-9]{3}$`, nil
				}).ValidationMessages(map[string]string{"regex": "Check the phone number."}),
			forms.NewTextInput("password").Password(),
			forms.NewTextInput("note").StripCharacters("USD").Trim(true),
			forms.NewRepeater("groups").DefaultItems(0).Schema([]filament.Component{
				forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
					newConformanceBag("code").StripCharacters(func(ctx *filament.Context) ([]string, error) {
						if ctx.String("separator") == "#" {
							return []string{"#"}, nil
						}

						return []string{"-"}, nil
					}).Trim(true).Distinct().ValidationMessages(map[string]string{"distinct": "Use a different code."}),
					forms.NewTextInput("separator"),
					forms.NewSelect("roles").Multiple(true).Options([][2]string{{"a", "A"}, {"b", "B"}, {"c", "C"}}).Distinct(),
				}),
			}),
		),
		recordingConformanceForm("masks",
			forms.NewTextInput("country").Live(true),
			forms.NewTextInput("phone").Tel().Mask("(999) 999-9999").StripCharacters([]string{"(", ")", " ", "-"}).Length(10),
			forms.NewTextInput("amount").Numeric().Mask(forms.NewMoneyMask()).StripCharacters(",").MinValue(0),
			forms.NewTextInput("minutes").Integer().Mask("99").Suffix("min").MinValue(0).MaxValue(59),
			forms.NewTextInput("card").Mask(forms.NewMask("cardNumber").Arguments(map[string]any{"issuer": "any"})),
			forms.NewTextInput("postcode").Mask(filament.When(filament.State("country").Is("GB"), "aa9 9aa", "99999")),
			forms.NewTextInput("total").Mask(func(ctx *filament.Context) (*forms.Mask, error) {
				if ctx.String("country") == "GB" {
					return forms.NewMoneyMask().MoneyDecimalSeparator(",").MoneyPrecision(0), nil
				}

				return nil, nil
			}),
		),
		recordingConformanceForm("suggestions",
			forms.NewTextInput("manufacturer").Datalist([]string{"BMW", "Ford", "Toyota"}).Live(true),
			models(),
			forms.NewTextInput("notes"),
		),
		acceptingConformanceForm("vehicles",
			forms.NewRepeater("cars").DefaultItems(0).Schema([]filament.Component{
				forms.NewTextInput("manufacturer").Live(true),
				models(),
			}),
		),
		recordingConformanceForm("textarea",
			forms.NewTextarea("description").Rows(3).Cols(60).Autosize(true).DisableGrammarly(true).Autocomplete("off").
				ExtraInputAttributes(map[string]string{"spellcheck": "false"}).Autofocus(true).Live(true).
				StripCharacters("#").Trim(true).MinLength(2).MaxLength(4),
			forms.NewTextarea("reference").ReadOnly(true).Length(2).ValidationMessages(map[string]string{"size": "Use two characters."}).
				Placeholder(func(ctx *filament.Context) (string, error) { return ctx.String("description"), nil }).
				Autosize(filament.State("description").Is("short")),
			forms.NewRepeater("notes").DefaultItems(0).Schema([]filament.Component{
				forms.NewTextarea("body").Trim(true).MaxLength(3),
			}),
		),
	})
}

// repeaterOperationsConformancePage is the page for repeaters whose
// operations are restricted, decided for each item, or insert between items.
func repeaterOperationsConformancePage() *filament.Page {
	rows := func(names ...string) func(*filament.Context) (any, error) {
		return func(*filament.Context) (any, error) {
			items := make([]any, 0, len(names))
			for _, name := range names {
				items = append(items, map[string]any{"name": name})
			}

			return map[string]any{"rows": items}, nil
		}
	}
	name := func() []filament.Component {
		return []filament.Component{forms.NewTextInput("name")}
	}

	return filament.NewPage("repeater-operations").Content([]filament.Component{
		acceptingConformanceForm("defaults", forms.NewRepeater("rows").DefaultItems(0).Schema(name())).
			FillUsing(rows("Ada")),
		recordingConformanceForm("fixed",
			forms.NewRepeater("rows").DefaultItems(0).
				Addable(false).
				Deletable(false).
				Cloneable(false).
				Reorderable(false).
				AddActionAlignment(filament.AlignmentEnd).
				Schema(name()),
		).FillUsing(rows("Ada", "Grace")),
		acceptingConformanceForm("per_item",
			forms.NewTextInput("mode"),
			forms.NewRepeater("rows").DefaultItems(0).
				Addable(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") != "closed", nil }).
				Deletable(func(ctx *filament.Context) (bool, error) { return ctx.String("status") != "locked", nil }).
				Cloneable(filament.State("status").IsNot("locked")).
				Schema([]filament.Component{forms.NewTextInput("status")}),
		).FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"rows": []any{map[string]any{"status": "open"}, map[string]any{"status": "locked"}}}, nil
		}),
		acceptingConformanceForm("between",
			forms.NewRepeater("rows").DefaultItems(0).
				AddBetween(true).
				AddBetweenActionLabel("Add a row here").
				MaxItemsForProcessing(4).
				AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("touched", "yes")

					return nil
				}).
				Schema([]filament.Component{forms.NewTextInput("name").Default("New")}),
			forms.NewTextInput("touched"),
		).FillUsing(rows("A", "B", "C")),
	})
}

// settledDefaultsConformanceForm protects b only once a holds its server value,
// so x's default must come from the settled pass.
func settledDefaultsConformanceForm(key string, hiddenSibling, viaHelper bool) *forms.Form {
	source := "../../b"
	if viaHelper {
		source = "../../helper"
	}

	x := forms.NewTextInput("x").SubmittedWhenDisabled(true).Default(func(ctx *filament.Context) (string, error) {
		return "x-from-" + ctx.String(source), nil
	})

	var items []filament.Component

	if hiddenSibling {
		items = append(items, forms.NewTextInput("y").Hidden(true), x.Disabled(func(ctx *filament.Context) (bool, error) {
			return ctx.String("../../a") == "real", nil
		}))
	} else {
		items = append(items, x.Disabled(true))
	}

	components := []filament.Component{
		forms.NewTextInput("a").Hidden(true).SubmittedWhenHidden(true),
		forms.NewTextInput("b").Disabled(func(ctx *filament.Context) (bool, error) {
			return ctx.String("a") == "real", nil
		}).SubmittedWhenDisabled(true),
	}

	if viaHelper {
		components = append(components, forms.NewTextInput("helper").Default(func(ctx *filament.Context) (string, error) {
			return ctx.String("b"), nil
		}))
	}

	return recordingConformanceForm(key, append(components,
		forms.NewRepeater("items").DefaultItems(0).Schema(items),
		forms.NewTextInput("trigger").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("seen", ctx.String("items.n1.x"))

			return nil
		}),
		forms.NewTextInput("seen"),
	)...).FillUsing(func(*filament.Context) (any, error) { return map[string]any{"a": "real", "b": "server"}, nil })
}

// repeaterSimpleConformancePage is the page for simple repeaters, each item
// holding one field: a text input, simple repeaters inside one, a custom
// field, and one whose items a hook sets.
func repeaterSimpleConformancePage() *filament.Page {
	fill := func(values map[string]any) func(*filament.Context) (any, error) {
		return func(*filament.Context) (any, error) { return values, nil }
	}

	return filament.NewPage("repeater-simple").Content([]filament.Component{
		recordingConformanceForm("emails",
			forms.NewRepeater("emails").DefaultItems(0).Cloneable(true).
				Simple(forms.NewTextInput("email").Email().Required(true)).
				MaxItemsForProcessing(3),
		).FillUsing(fill(map[string]any{"emails": []any{"dan@example.com", "ryan@example.com"}})),
		recordingConformanceForm("matrix",
			forms.NewRepeater("rows").DefaultItems(0).
				Simple(forms.NewRepeater("cells").DefaultItems(0).Simple(forms.NewTextInput("cell"))),
		).FillUsing(fill(map[string]any{"rows": []any{[]any{"a", "b"}, []any{"c"}}})),
		recordingConformanceForm("ratings",
			forms.NewRepeater("ratings").DefaultItems(0).Simple(newConformanceStars("stars")),
		).FillUsing(fill(map[string]any{"ratings": []any{4, 5}})),
		recordingConformanceForm("hooked",
			forms.NewTextInput("seed").Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("tags", []any{map[string]any{"tag": ctx.Get("seed")}})

				return nil
			}),
			forms.NewRepeater("tags").DefaultItems(0).Simple(forms.NewTextInput("tag")),
		),
		recordingConformanceForm("paths",
			forms.NewRepeater("emails").DefaultItems(0).Simple(forms.NewTextInput("contact.email")),
			forms.NewRepeater("rows").DefaultItems(0).Simple(forms.NewRepeater("meta.cells").DefaultItems(0).Simple(forms.NewTextInput("value.cell"))),
			forms.NewRepeater("contacts").DefaultItems(0).Simple(forms.NewTextInput("obsolete")).
				Schema(func(*filament.Context) ([]filament.Component, error) {
					return []filament.Component{forms.NewTextInput("email")}, nil
				}),
			forms.NewRepeater("tags").DefaultItems(0).Schema(func(*filament.Context) ([]filament.Component, error) {
				return nil, errors.New("the replaced schema callback ran")
			}).Simple(forms.NewTextInput("tag")),
		).FillUsing(fill(map[string]any{
			"emails":   []any{"first@example.com", "second@example.com"},
			"rows":     []any{[]any{"north", "east"}, []any{"south"}},
			"contacts": []any{map[string]any{"email": "alpha@example.com"}, map[string]any{"email": "beta@example.com"}},
			"tags":     []any{"red", "blue"},
		})),
	})
}

func builderConformancePage() *filament.Page {
	return filament.NewPage("builder").Content(filament.NewSchema(
		recordingConformanceFormWithFill("article", map[string]any{
			"body": []map[string]any{{"type": "heading", "data": map[string]any{"title": "Welcome"}}},
		}, forms.NewBuilder("body").Blocks([]*forms.BuilderBlock{
			forms.NewBuilderBlockGroup("Content",
				forms.NewBuilderBlock("heading").Icon("heroicon-o-h1").MaxItems(1).Preview("heading").
					Schema([]filament.Component{forms.NewTextInput("title").Required(true)}),
				forms.NewBuilderBlock("paragraph").Schema([]filament.Component{forms.NewTextInput("text").Required(true)}),
			),
			forms.NewBuilderBlock("draft").Hidden(true),
			forms.NewBuilderBlock("private").Authorize(false),
		}).Collapsible(true).Cloneable(true).Searchable(true).BlockIcons(true).BlockPickerColumns(filament.Columns{"md": 2}).
			MoveDownAction(func(action *filament.Action) *filament.Action { return action.Label("Later") }).
			MinItems(1).MaxItems(3).MaxItemsForProcessing(4)),
		forms.NewForm("preview").Schema(filament.NewSchema(
			forms.NewBuilder("body").BlockPreviews(true).BlockPreviewsAreInteractive(true).Blocks([]*forms.BuilderBlock{
				forms.NewBuilderBlock("heading").Preview("heading").Schema([]filament.Component{forms.NewTextInput("title").Required(true)}),
			}),
		)),
	))
}

func tagsInputConformancePage() *filament.Page {
	return filament.NewPage("tags-input").Content(filament.NewSchema(
		recordingConformanceFormWithFill("tags", map[string]any{
			"mode":     nil,
			"keywords": "red, #blue,, green",
			"labels":   []any{"bug"},
			"dynamic":  nil,
			"locked":   []any{"kept"},
			"off":      []any{"set"},
		},
			forms.NewTextInput("mode").Live(true),
			forms.NewTagsInput("keywords").Separator(",").StripCharacters("#").Trim(true).
				NestedRecursiveRules([]validation.Rule{rule.Min(3), rule.Max(8)}).
				NestedRecursiveRulesWhen([]validation.Rule{rule.Alpha}, func(ctx *filament.Context) (bool, error) {
					return ctx.String("mode") == "strict", nil
				}),
			forms.NewTagsInput("labels").Required(true).StripCharacters("#").Suggestions([]string{"bug", "feature", "docs"}).SplitKeys([]string{",", "Tab"}).
				TagPrefix("#").TagSuffix("!").Color(filament.ColorSuccess).Reorderable(true).Placeholder("Add a label"),
			forms.NewTagsInput("dynamic").
				Suggestions(func(ctx *filament.Context) ([]string, error) {
					if ctx.String("mode") == "on" {
						return []string{"first", "second"}, nil
					}

					return []string{}, nil
				}).
				Color(filament.When(filament.State("mode").Is("on"), filament.ColorDanger, filament.ColorGray)).
				Reorderable(filament.State("mode").Is("on")).
				TagPrefix(func(ctx *filament.Context) (string, error) {
					if ctx.String("mode") == "on" {
						return "@", nil
					}

					return "", nil
				}),
			forms.NewTagsInput("locked").ReadOnly(true),
			forms.NewTagsInput("off").Disabled(true).SubmittedWhenDisabled(true),
		),
	))
}

func keyValueConformancePage() *filament.Page {
	return filament.NewPage("key-value").Content(filament.NewSchema(
		recordingConformanceForm("defaults", forms.NewKeyValue("meta")),
		recordingConformanceForm("rules",
			forms.NewKeyValue("meta").Rules([]validation.Rule{rule.Required}),
			forms.NewTextInput("note").RequiredWith("meta"),
		),
		recordingConformanceForm("disabled-rules",
			forms.NewKeyValue("meta").Disabled(true),
			forms.NewTextInput("note").RequiredWith("meta"),
		),
		recordingConformanceFormWithFill("filled", map[string]any{
			// Go maps have no order, so rows keep the order the other implementations' maps have.
			"map": []map[string]any{
				{"key": "count", "value": 5},
				{"key": "active", "value": true},
				{"key": "stock", "value": 0},
				{"key": "sold", "value": false},
				{"key": "note", "value": nil},
			},
			"rows": []map[string]any{{"key": "b", "value": "B"}, {"key": "a", "value": "A"}},
		}, forms.NewKeyValue("map"), forms.NewKeyValue("rows").Required(true)),
		recordingConformanceFormWithFill("custom", map[string]any{"mode": "price", "meta": map[string]any{"cost": 5}},
			forms.NewTextInput("mode"),
			forms.NewKeyValue("meta").
				KeyLabel("Property").
				ValueLabel(filament.When(filament.State("mode").Is("price"), "Price", " ")).
				KeyPlaceholder("Name").
				ValuePlaceholder(func(ctx *filament.Context) (string, error) { return "Mode " + ctx.String("mode"), nil }).
				AddActionLabel("Add property").
				DeleteActionLabel("Remove property").
				ReorderActionLabel("Move property").
				Reorderable(true).
				EditableKeys(false).
				EditableValues(filament.State("mode").IsNot("locked")),
		),
		recordingConformanceFormWithFill("fixed", map[string]any{"meta": map[string]any{"b": "B", "a": "A"}},
			forms.NewKeyValue("meta").Addable(false).Deletable(false),
		),
		recordingConformanceForm("products",
			forms.NewRepeater("products").DefaultItems(0).Schema([]filament.Component{forms.NewKeyValue("meta").Reorderable(true)}),
		),
		forms.NewForm("rejected").Schema([]filament.Component{
			forms.NewRepeater("products").DefaultItems(0).Schema([]filament.Component{
				// Go maps have no order to reverse, as the other implementations do.
				forms.NewKeyValue("meta").SubmitUsing(func(_ *filament.Context, value any) (any, error) { return value, nil }),
			}),
		}).SubmitUsing(func(*filament.Context, map[string]any) error {
			var invalid validation.Errors
			invalid.Add("products.0.meta.b", "Reserved.")
			invalid.Add("products.0.meta.og.title", "Too long.")
			invalid.Add("products.0.meta.1", "Unknown key.")

			return &web.InputError{Fields: invalid}
		}),
		recordingConformanceForm("list", forms.NewKeyValue("meta").SubmitAsList(true)),
		forms.NewForm("rejected-list").Schema([]filament.Component{
			forms.NewKeyValue("meta").SubmitAsList(true),
		}).SubmitUsing(func(*filament.Context, map[string]any) error {
			var invalid validation.Errors
			invalid.Add("meta.1.key", "Reserved.")
			invalid.Add("meta.2.key", "Unknown row.")

			return &web.InputError{Fields: invalid}
		}),
		recordingConformanceFormWithFill("nested", map[string]any{"products": []map[string]any{
			{"mode": "locked", "details": map[string]any{"meta": map[string]any{"a": "A"}}},
		}},
			forms.NewRepeater("products").Schema([]filament.Component{
				forms.NewTextInput("mode"),
				forms.NewKeyValue("details.meta").
					ValuePlaceholder(func(ctx *filament.Context) (string, error) { return "Mode " + ctx.String("mode"), nil }).
					EditableValues(filament.State("mode").IsNot("locked")),
			}),
		),
		recordingConformanceForm("hooks",
			schemas.NewSection("Keys").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				meta := ctx.Get("meta").(map[string]any)

				return []filament.Component{schemas.NewText(strings.Join(slices.Sorted(maps.Keys(meta)), ", "))}, nil
			}),
			forms.NewTextInput("source").AfterStateUpdated(func(ctx *filament.Context) error {
				switch ctx.String("source") {
				case "append":
					meta := ctx.Get("meta").(map[string]any)
					meta["count"] = len(meta)
					ctx.Set("meta", meta)
				case "same":
					ctx.Set("meta", ctx.Get("meta"))
				case "texts":
					ctx.Set("meta", []string{"A", "B"})
				case "row":
					ctx.Set("meta", map[string]any{"first": ctx.Get("meta.x.key")})
				case "map":
					ctx.Set("meta", map[string]any{"og.title": "Title", "7": 5, "01": nil})
				case "rows":
					ctx.Set("meta", []map[string]any{{"key": "b", "value": "B"}, {"key": "a", "value": "A"}})
				case "list":
					ctx.Set("meta", []any{true, "B"})
				default:
					ctx.Set("meta", map[string]any{})
				}

				return nil
			}),
			forms.NewKeyValue("meta"),
			forms.NewKeyValue("list").SubmitAsList(true).AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("meta", ctx.Get("list"))

				return nil
			}),
			forms.NewRepeater("products").DefaultItems(0).Schema([]filament.Component{
				forms.NewTextInput("source").AfterStateUpdated(func(ctx *filament.Context) error {
					meta := ctx.Get("meta").(map[string]any)
					meta["z"] = "Z"
					ctx.Set("meta", meta)

					return nil
				}),
				forms.NewKeyValue("meta"),
			}),
		),
	))
}

// recordingConformanceForm returns a form whose submit handler keeps the
// values it receives, and whose last component, a text keyed received, lists
// them: each by its path, sorted, with its JSON value.
func recordingConformanceForm(key string, components ...filament.Component) *forms.Form {
	return recordingConformanceFormWithFill(key, nil, components...)
}

func recordingConformanceFormWithFill(key string, initial map[string]any, components ...filament.Component) *forms.Form {
	var (
		lock     sync.Mutex
		received map[string]any
	)

	listed := schemas.NewText("").Key("received").Content(func(*filament.Context) (string, error) {
		lock.Lock()
		defer lock.Unlock()

		if received == nil {
			return "Nothing received", nil
		}

		var lines []string

		for name, value := range received {
			lines = flattenReceived(name, value, lines)
		}

		slices.Sort(lines)

		return strings.Join(lines, ", "), nil
	})

	form := forms.NewForm(key)
	if initial != nil {
		form.FillUsing(func(*filament.Context) (any, error) {
			lock.Lock()
			defer lock.Unlock()

			if received == nil {
				return initial, nil
			}

			return received, nil
		})
	}

	return form.
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			lock.Lock()
			defer lock.Unlock()

			received = values

			return nil
		}).
		Schema(append(components, listed))
}

// flattenReceived appends each value in value to lines as `path: value`.
func flattenReceived(path string, value any, lines []string) []string {
	switch value := value.(type) {
	case map[string]any:
		if len(value) > 0 {
			for key, value := range value {
				lines = flattenReceived(path+"."+key, value, lines)
			}

			return lines
		}
	case []any:
		if len(value) > 0 {
			for index, value := range value {
				lines = flattenReceived(fmt.Sprintf("%s.%d", path, index), value, lines)
			}

			return lines
		}
	}

	var encoded strings.Builder
	encoder := json.NewEncoder(&encoded)
	encoder.SetEscapeHTML(false)
	_ = encoder.Encode(value)

	return append(lines, path+": "+strings.TrimSuffix(encoded.String(), "\n"))
}

// conformanceTool is a custom component with a reading method, peek, which
// returns the name, and a writing one, fill, each of which sets the name.
type conformanceTool struct {
	filament.ComponentBase[*conformanceTool]
}

func newConformanceTool(key string) *conformanceTool {
	tool := &conformanceTool{}
	tool.ComponentBase = filament.NewComponentBase(tool)

	return tool.Key(key)
}

func (*conformanceTool) Node() filament.Node {
	return filament.Node{Type: "tool", Props: map[string]any{}}
}

func (*conformanceTool) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"peek": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			name := ctx.Get("name")
			ctx.Set("name", "Changed")

			return name, nil
		}),
		"fill": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			ctx.Set("name", "Filled")

			return nil, nil
		}),
	}
}

// conformanceSelectCounts returns multiple selects whose chosen values count
// within fixed, callback and expression limits, a single select that ignores
// them, and a select that searches the server past its own cap.
func conformanceSelectCounts() *filament.Page {
	options := []forms.SelectOption{
		forms.NewSelectOption("a", "A"),
		forms.NewSelectOption("b", "B"),
		forms.NewSelectOption("c", "C"),
		forms.NewSelectOption("d", "D"),
		{Value: "x", Label: "X", Disabled: true},
	}
	strict := func() filament.Expression[bool] { return filament.State("mode").Is("strict") }

	return filament.NewPage("select-counts").Content([]filament.Component{acceptingConformanceForm("counts",
		forms.NewTextInput("mode"),
		forms.NewSelect("tags").Multiple(true).Options(options).MinItems(1).MaxItems(3),
		forms.NewSelect("worded").
			Multiple(true).
			Searchable(true).
			Options(options).
			MinItems(2).
			MaxItems(2).
			MaxItemsMessage("Only :count fit.").
			ValidationMessages(map[string]string{"min": "Pick at least :min.", "max": "Pick at most :max."}),
		forms.NewSelect("following").
			Multiple(true).
			Options(options).
			MinItems(func(ctx *filament.Context) (int, error) {
				if ctx.String("mode") == "strict" {
					return 1, nil
				}

				return 0, nil
			}).
			MaxItems(filament.When(strict(), 1, 3)).
			MaxItemsMessage(filament.When(strict(), "Strict mode allows one.", "")),
		forms.NewSelect("single").Options(options).MinItems(2),
		forms.NewSelect("remote").
			Multiple(true).
			MaxItems(200).
			ValidationMessages(map[string]string{"max": "Remote allows :max."}).
			Searchable(true).
			Options(func(*filament.Context, *string) ([]forms.SelectOption, error) { return nil, nil }).
			GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
				resolved := make([]forms.SelectOption, 0, len(values))
				for _, value := range values {
					resolved = append(resolved, forms.NewSelectOption(value, value))
				}

				return resolved, nil
			}),
	)})
}

// conformanceRepeaterCounts returns repeaters with fixed, callback and expression item counts,
// beside required, disabled, hidden, nested and processing-limited ones.
func conformanceRepeaterCounts() *filament.Page {
	repeater := func(name string) *forms.Repeater {
		return forms.NewRepeater(name).DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")})
	}

	return filament.NewPage("repeater-counts").Content([]filament.Component{acceptingConformanceForm("counts",
		forms.NewTextInput("mode"),
		repeater("members").Cloneable(true).MinItems(1).MaxItems(3),
		repeater("worded").
			MinItems(2).
			MaxItems(2).
			ValidationMessages(map[string]string{"min": "Add at least :min.", "max": "Keep at most :max."}),
		repeater("following").
			MinItems(func(ctx *filament.Context) (int, error) {
				if ctx.String("mode") == "strict" {
					return 1, nil
				}

				return 0, nil
			}).
			MaxItems(filament.When(filament.State("mode").Is("strict"), 1, 3)),
		repeater("needed").Required(true).MinItems(2),
		repeater("locked").Disabled(true).MinItems(2),
		repeater("concealed").Hidden(true).MinItems(2),
		forms.NewRepeater("teams").DefaultItems(0).Schema([]filament.Component{repeater("members").MinItems(1)}),
		repeater("capped").MaxItems(1).MaxItemsForProcessing(2),
	)})
}

func conformanceSelectLabels() *filament.Page {
	owner := forms.NewSelectOption("7", filament.HTMLString("<strong>Ada &amp; Eve</strong><br>Owner"))

	return filament.NewPage("select-labels").Content([]filament.Component{acceptingConformanceForm("form",
		forms.NewSelect("local").Default("7").Options([]forms.SelectOption{owner, forms.NewSelectOption("8", "<b>Literal</b>")}).
			DisableOptionWhen(func(_ *filament.Context, _, label string) (bool, error) { return label == "Ada & Eve Owner", nil }),
		forms.NewSelect("remote").Multiple(true).Default([]string{"7", "9"}).
			Searchable(true).
			Options(func(_ *filament.Context, search *string) ([]forms.SelectOption, error) {
				if search == nil {
					return nil, nil
				}

				return []forms.SelectOption{owner}, nil
			}).
			GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
				if slices.Contains(values, owner.Value) {
					return []forms.SelectOption{owner}, nil
				}

				return nil, nil
			}),
	)})
}

func conformanceSelectActions() *filament.Page {
	people := []forms.SelectOption{
		forms.NewSelectOption("0", "Ada"), forms.NewSelectOption("1", "Grace"),
		forms.NewSelectOption("2", "Alan"), forms.NewSelectOption("3", "Lin"),
	}
	fields := []filament.Component{forms.NewTextInput("name").Required(true)}
	type person struct {
		Name string `json:"name"`
	}

	return filament.NewPage("select-actions").Content([]filament.Component{forms.NewForm("form").Schema([]filament.Component{
		forms.NewSelect("owner").
			Disabled(filament.State("title").Is("locked")).
			Searchable(true).
			Options(func(_ *filament.Context, search *string) ([]forms.SelectOption, error) {
				if search == nil {
					return nil, nil
				}

				return people, nil
			}).
			GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
				return slices.DeleteFunc(slices.Clone(people), func(person forms.SelectOption) bool {
					return !slices.Contains(values, person.Value)
				}), nil
			}).
			DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "2", nil }).
			ManageOptionForm(fields).
			EditOptionAction(func(_ *filament.Context, action *actions.Action, value string) (*actions.Action, error) {
				return action.AuthorizeUsing(func(*filament.Context) error { return auth.Allow(value != "3") }), nil
			}).
			FillEditOptionActionFormUsing(func(_ *filament.Context, value string) (person, error) {
				index, err := strconv.Atoi(value)

				return person{Name: people[index].Label}, err
			}).
			CreateOptionUsing(func(_ *filament.Context, data person) (int, error) {
				key := len(people)
				people = append(people, forms.NewSelectOption(strconv.Itoa(key), data.Name))

				return key, nil
			}).
			UpdateOptionUsing(func(_ *filament.Context, value string, data person) error {
				index, err := strconv.Atoi(value)
				people[index].Label = data.Name

				return err
			}),
		forms.NewSelect("members").Multiple(true).Options(people).MaxItems(2).
			ManageOptionForm(fields).CreateOptionUsing(func(*filament.Context, person) (string, error) { return "1", nil }),
		forms.NewTextInput("title"),
	}), forms.NewForm("locked").Disabled(true).Schema([]filament.Component{
		forms.NewSelect("owner").Default("0").Options(people).EditOptionForm(fields),
	})})
}

// conformanceSelects returns selects with fixed, callback, and expression messages.
func conformanceSelects() *filament.Page {
	portuguese := func() filament.Expression[bool] { return filament.State("mode").Is("pt") }

	return filament.NewPage("selects").Content([]filament.Component{acceptingConformanceForm("messages",
		forms.NewTextInput("mode"),
		forms.NewSelect("plain").Options([]forms.SelectOption{forms.NewSelectOption("a", "A")}),
		forms.NewSelect("worded").
			SelectablePlaceholder(false).
			Native(false).
			LoadingPlaceholder("Loading statuses…").
			NoOptionsMessage("No statuses yet.").
			NoSearchResultsMessage("No matching statuses.").
			SearchPrompt("Type a status.").
			SearchingMessage("Looking for statuses…"),
		forms.NewSelect("computed").
			SelectablePlaceholder(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") != "pt", nil }).
			NoOptionsMessage(func(ctx *filament.Context) (string, error) {
				if ctx.String("mode") == "pt" {
					return "Sem opções.", nil
				}

				return "No options.", nil
			}),
		forms.NewSelect("following").
			SelectablePlaceholder(portuguese()).
			NoSearchResultsMessage(filament.When(portuguese(), "Nenhuma opção.", "")),
	), acceptingConformanceForm("tuning",
		forms.NewSelect("initial").
			OptionsLimit(filament.When(filament.State("limited").Is("b"), 5, 2)).
			SearchDebounce(func(ctx *filament.Context) (time.Duration, error) {
				ctx.Set("limited", "debounce")

				return 500 * time.Millisecond, nil
			}).
			Searchable(true).
			Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
				if search != nil {
					return []forms.SelectOption{forms.NewSelectOption("3", "Match "+*search)}, nil
				}
				ctx.Set("limited", "options")

				return []forms.SelectOption{forms.NewSelectOption("1", "Ada"), forms.NewSelectOption("2", "Grace")}, nil
			}).
			SelectablePlaceholder(func(ctx *filament.Context) (bool, error) {
				return ctx.String("limited") == "b", nil
			}).
			GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
				options := make([]forms.SelectOption, 0, len(values))
				for _, value := range values {
					options = append(options, forms.NewSelectOption(value, "User "+value))
				}

				return options, nil
			}),
		forms.NewSelect("limited").
			Searchable(true).
			OptionsLimit(1).
			SearchValues(filament.State("initial").Is("7")).
			Options([]forms.SelectOption{forms.NewSelectOption("a", "Alpha"), forms.NewSelectOption("b", "Beta")}),
		forms.NewSelect("projects").Multiple(true).OptionsLimit(2).
			Searchable(true).
			Options(func(_ *filament.Context, search *string, page, perPage int) (forms.SelectOptionPage, error) {
				label := "Browse"
				if search != nil {
					label = *search
				}
				projects := []forms.SelectOption{forms.NewSelectOption("1", label), forms.NewSelectOption("2", label), forms.NewSelectOption("3", label+" South")}
				start := min((page-1)*perPage, len(projects))
				end := min(start+perPage, len(projects))

				return forms.SelectOptionPage{
					Options: []forms.SelectOption{forms.NewSelectOptionGroup("Projects", projects[start:end]...)},
					HasMore: end < len(projects),
				}, nil
			}).
			DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "3", nil }).
			GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
				projects := map[string]string{"1": "Oak", "2": "Oak", "3": "Oak South", "4": "Elm"}
				var options []forms.SelectOption
				for _, value := range values {
					if label, ok := projects[value]; ok {
						options = append(options, forms.NewSelectOption(value, label))
					}
				}

				return options, nil
			}),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"initial": "7", "limited": "b"}, nil
	})})
}

// conformanceCheckboxes returns checkboxes that fill from loose values,
// validate as accepted or declined, and fix a repeater's items.
func conformanceCheckboxes() *filament.Page {
	strict := filament.State("strict").IsTrue()

	return filament.NewPage("checkboxes").Content([]filament.Component{recordingConformanceFormWithFill("checkboxes",
		map[string]any{"terms": "true", "newsletter": 1, "minor": "0", "confirmed": nil, "stacked": "1", "strict": "false"},
		forms.NewCheckbox("terms").In([]string{"1"}).Same("locked").Accepted(true).ShowAllValidationMessages(true).
			ValidationMessages(map[string]string{"accepted": "Accept the :attribute to continue."}),
		forms.NewCheckbox("newsletter").Accepted(true).Accepted(false),
		forms.NewCheckbox("minor").Declined(true).
			Declined(func(ctx *filament.Context) (bool, error) { return ctx.Get("strict") == true, nil }).
			ShowAllValidationMessages(true),
		forms.NewCheckbox("confirmed").Required(true).ShowAllValidationMessages(true),
		forms.NewCheckbox("stacked").Inline(strict).Inline(false),
		forms.NewCheckbox("strict"),
		forms.NewCheckbox("consent").Accepted(true).Same("strict").Accepted(strict).Inline(strict),
		forms.NewCheckbox("locked").Default(filament.Value(true).IsTrue()).Disabled(true).
			InlineLabel(func(*filament.Context) (bool, error) { return true, nil }).
			Inline(func(*filament.Context) (bool, error) {
				return false, errors.New("an inline label overrides the checkbox layout")
			}),
		forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
			forms.NewCheckbox("lead").FixIndistinctState(false).Declined(filament.State("active").Is(false)).FixIndistinctState(true).
				AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("/strict", ctx.Get("/members.a.lead") == false)

					return nil
				}),
			forms.NewCheckbox("active").FixIndistinctState(true).FixIndistinctState(false),
		}),
	)})
}

// conformanceToggles returns toggles with default and custom settings that
// validate as accepted or declined and fix a repeater's items.
func conformanceToggles() *filament.Page {
	return filament.NewPage("toggles").Content([]filament.Component{recordingConformanceFormWithFill("toggles",
		map[string]any{"admin": "1", "beta": 0},
		forms.NewToggle("admin"),
		forms.NewToggle("alerts").OnIcon("heroicon-m-bell").OffIcon("heroicon-m-bell-slash").
			OnColor(filament.ColorSuccess).OffColor(filament.ColorDanger).Inline(false),
		forms.NewToggle("beta").
			OnIcon(func(*filament.Context) (string, error) { return "heroicon-m-beaker", nil }).
			OnColor(filament.When(filament.State("admin").IsTrue(), filament.ColorWarning, filament.ColorPrimary)).
			OffColor(filament.ColorGray),
		forms.NewToggle("terms").Accepted(true),
		forms.NewToggle("minor").Declined(true),
		forms.NewToggle("owner").InlineLabel(true),
		forms.NewToggle("consent").Accepted(filament.State("admin").IsTrue()),
		forms.NewToggle("confirmed").Required(true),
		forms.NewToggle("locked").Default(true).Disabled(true),
		forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
			forms.NewToggle("lead").FixIndistinctState(true),
		}),
	)})
}

// conformanceSelectSiblings returns selects in a repeater that fix
// indistinct state or disable options chosen in sibling items.
func conformanceSelectSiblings() *filament.Page {
	options := [][2]string{{"1", "One"}, {"2", "Two"}, {"3", "Three"}}

	return filament.NewPage("select-siblings").Content([]filament.Component{forms.NewForm("siblings").Schema([]filament.Component{
		forms.NewRepeater("members").Schema([]filament.Component{
			forms.NewSelect("role").Options(options).FixIndistinctState(true),
			forms.NewSelect("topics").Multiple(true).Options(options).FixIndistinctState(true),
		}),
		forms.NewRepeater("teams").Schema([]filament.Component{
			forms.NewSelect("lead").Multiple(true).Options(options).DisableOptionsWhenSelectedInSiblingRepeaterItems(),
			forms.NewSelect("team").Options(options).FixIndistinctState(func(*filament.Context) (bool, error) { return false, nil }),
		}),
	})})
}

// conformanceSelectGroups returns selects with option groups in fixed
// options and server search results.
func conformanceSelectGroups() *filament.Page {
	return filament.NewPage("select-groups").Content([]filament.Component{acceptingConformanceForm("groups",
		forms.NewSelect("nested").
			Options([]forms.SelectOption{
				forms.NewSelectOption("top", "Top"),
				forms.NewSelectOptionGroup("In process", forms.NewSelectOption("draft", "Draft"), forms.NewSelectOption("review", "Review")),
			}).
			DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "review", nil }),
		forms.NewSelect("grouped").Multiple(true).Options([]forms.SelectOption{
			forms.NewSelectOptionGroup("Reviewed", forms.NewSelectOption("published", "Published"), forms.SelectOption{Value: "rejected", Label: "Rejected", Disabled: true}),
		}),
		forms.NewSelect("remote").
			Searchable(true).
			Options(func(_ *filament.Context, search *string) ([]forms.SelectOption, error) {
				if search == nil {
					return nil, nil
				}

				return []forms.SelectOption{forms.NewSelectOptionGroup("People", forms.NewSelectOption("1", "Ada "+*search))}, nil
			}).
			GetOptionLabelsUsing(func(*filament.Context, []string) ([]forms.SelectOption, error) {
				return []forms.SelectOption{forms.NewSelectOptionGroup("People", forms.NewSelectOption("1", "Ada"))}, nil
			}),
	)})
}

func conformanceTypedRadios() *filament.Page {
	high := forms.NewSelectOption(1, "High")
	high.Disabled = true
	archived := forms.NewSelectOption(2, "Archived")
	archived.Disabled = true

	return filament.NewPage("typed-radios").Content([]filament.Component{recordingConformanceFormWithFill("choices",
		map[string]any{"status": orderStatusShipped, "priority": 0, "public": false, "notify": false, "stage": 2},
		forms.NewRadio("status").Options(forms.SelectOptions(orderStatuses...)),
		forms.NewRadio("priority").Options(func(*filament.Context) ([]forms.SelectOption, error) {
			return []forms.SelectOption{forms.NewSelectOption(0, "Normal"), high}, nil
		}),
		forms.NewRadio("public").Options([]forms.SelectOption{forms.NewSelectOption(false, "Private"), forms.NewSelectOption(true, "Public")}),
		forms.NewRadio("notify").Boolean(),
		forms.NewRadio("stage").Options([]forms.SelectOption{archived}).Disabled(true).SubmittedWhenDisabled(true),
	)})
}

func conformanceCheckboxList() *filament.Page {
	return filament.NewPage("checkbox-list").Content([]filament.Component{recordingConformanceFormWithFill("choices",
		map[string]any{"technologies": []any{"tailwind"}, "statuses": []any{orderStatusShipped}, "priorities": []any{2}, "plain": nil},
		forms.NewCheckboxList("technologies").
			Options([][2]string{{"tailwind", "Tailwind CSS"}, {"alpine", "Alpine.js"}, {"laravel", "Laravel"}, {"livewire", "Livewire"}}).
			Descriptions(map[string]string{"tailwind": "A utility-first CSS framework."}).
			DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "livewire", nil }).
			Columns(filament.Columns{"md": 2}).
			GridDirection(filament.GridDirectionRow).
			Searchable(true).
			SearchPrompt("Search technologies").
			BulkToggleable(true).
			MinItems(1).
			MaxItems(2),
		forms.NewCheckboxList("statuses").Options(forms.SelectOptions(orderStatuses...)).BulkToggleable(true).
			SelectAllAction(func(action *filament.Action) *filament.Action { return action.Label("Select every status") }),
		forms.NewCheckboxList("priorities").Options([]forms.SelectOption{forms.NewSelectOption(1, "Low"), forms.NewSelectOption(2, "High")}),
		forms.NewCheckboxList("plain").Options([][2]string{{"a", "A"}, {"b", "B"}}).Required(true),
	)})
}

func conformanceColorPicker() *filament.Page {
	return filament.NewPage("color-picker").Content([]filament.Component{recordingConformanceFormWithFill("colors",
		map[string]any{"brand": "#3b82f6", "accent": nil, "overlay": "rgba(0, 0, 0, 0.5)", "border": "rgb(229, 231, 235)", "palette": []any{"#ffffff"}},
		forms.NewColorPicker("brand").
			PresetColors([][2]string{{"#ef4444", "Red"}, {"#3b82f6", "Blue"}, {"#111827", ""}}).
			EyeDropper(true).
			Copyable(true).
			CopyMessage("Copied!").
			Regex(`^#([a-fA-F0-9]{6}|[a-fA-F0-9]{3})$`).
			Required(true),
		forms.NewColorPicker("accent").HSL().Placeholder("hsl(210, 80%, 50%)"),
		forms.NewColorPicker("overlay").
			RGBA().
			Regex(`^rgba\((\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3}),\s*(\d*(?:\.\d+)?)\)$`),
		forms.NewColorPicker("border").RGB().ReadOnly(true),
		forms.NewRepeater("palette").Simple(forms.NewColorPicker("color").HexColor()),
	)})
}

func conformanceToggleButtons() *filament.Page {
	return filament.NewPage("toggle-buttons").Content([]filament.Component{recordingConformanceFormWithFill("choices",
		map[string]any{"shipping": shipped, "liked": false, "priority": 0, "technologies": []any{"laravel"}},
		forms.NewToggleButtons("shipping").
			Options(forms.SelectOptions(awaitingPickup, shipped)).
			Colors(map[string]filament.Color{"pending": filament.ColorWarning}).
			Tooltips(map[string]string{"sent": "Already with the carrier."}).
			DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "sent", nil }).
			Required(true),
		forms.NewToggleButtons("liked").Boolean().Grouped(true),
		forms.NewToggleButtons("priority").
			Options([]forms.SelectOption{forms.NewSelectOption(0, "Normal"), forms.NewSelectOption(1, "High")}).
			Icons(map[string]string{"0": filament.HeroiconOutlinedMinus, "1": filament.HeroiconOutlinedArrowUp}).
			HiddenButtonLabels(true).
			Inline(true).
			Size(filament.SizeSmall),
		forms.NewToggleButtons("technologies").
			Multiple(true).
			Options([][2]string{{"tailwind", "Tailwind CSS"}, {"alpine", "Alpine.js"}, {"laravel", "Laravel"}}).
			Columns(filament.Columns{"md": 2}).
			GridDirection(filament.GridDirectionRow).
			FullWidth(true).
			Required(true),
	)})
}

// conformanceTypedChoices returns selects whose options hold an enum, a
// number and a boolean, filled with typed values.
func conformanceTypedChoices() *filament.Page {
	archived := forms.NewSelectOption(1, "Archived")
	archived.Disabled = true

	return filament.NewPage("typed-choices").Content([]filament.Component{recordingConformanceFormWithFill("choices",
		map[string]any{"status": orderStatusShipped, "priority": 2, "public": false, "statuses": []any{orderStatusPending}, "stage": 1, "owner": 7},
		forms.NewSelect("status").Options(forms.SelectOptions(orderStatuses...)),
		forms.NewSelect("priority").Options([]forms.SelectOption{forms.NewSelectOption(1, "Low"), forms.NewSelectOption(2, "High")}),
		forms.NewSelect("public").Boolean().BooleanTrueLabel("Public").BooleanFalseLabel("Private"),
		forms.NewSelect("statuses").Multiple(true).Options(forms.SelectOptions(orderStatuses...)),
		forms.NewSelect("stage").Options([]forms.SelectOption{archived, forms.NewSelectOption(2, "Active")}).Disabled(true).SubmittedWhenDisabled(true),
		forms.NewSelect("owner").
			Searchable(true).
			Options(func(*filament.Context, *string) ([]forms.SelectOption, error) { return nil, nil }).
			GetOptionLabelsUsing(func(*filament.Context, []string) ([]forms.SelectOption, error) {
				return []forms.SelectOption{forms.NewSelectOption(7, "Ada")}, nil
			}),
	)})
}

type orderStatus string

const (
	orderStatusPending orderStatus = "pending"
	orderStatusShipped orderStatus = "shipped"
)

var orderStatuses = []orderStatus{orderStatusPending, orderStatusShipped}

func (s orderStatus) Label() string {
	return map[orderStatus]string{orderStatusPending: "Pending", orderStatusShipped: "Shipped"}[s]
}

func optionPredicatesConformancePage() *filament.Page {
	options := []forms.SelectOption{forms.NewSelectOption("a", "Alpha"), forms.NewSelectOption("b", "Beta"), {Value: "x", Label: "Explicit", Disabled: true}}
	disable := func(ctx *filament.Context, value, label string) (bool, error) {
		if value == "x" || value == "extra" || ctx.String("mode") == "predicate-error" {
			return false, errors.New("predicate failed")
		}
		disabled := ctx.String("mode") == "block" && value == "b" && label == "Beta"
		ctx.Set("mode", "mutated")

		return disabled, nil
	}
	source := func(ctx *filament.Context) ([]forms.SelectOption, error) {
		ctx.Set("mode", "mutated")
		return options, nil
	}
	remote := func(name string) *forms.Select {
		return forms.NewSelect(name).
			Searchable(true).
			Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
				if search == nil {
					return nil, nil
				}

				return source(ctx)
			}).
			GetOptionLabelsUsing(func(ctx *filament.Context, _ []string) ([]forms.SelectOption, error) {
				mode := ctx.String("mode")
				ctx.Set("mode", "mutated")
				switch mode {
				case "error":
					return nil, errors.New("resolver failed")
				case "conflict":
					return []forms.SelectOption{options[0], {Value: "a", Label: "Alpha", Disabled: true}}, nil
				case "conflict-label":
					return []forms.SelectOption{options[0], forms.NewSelectOption("a", "Changed")}, nil
				case "explicit":
					return []forms.SelectOption{{Value: "b", Label: "Beta", Disabled: true}}, nil
				case "identities":
					return []forms.SelectOption{{Value: "0", Label: "Zero"}, {Value: "00", Label: "Leading zero"}, {Value: "1", Label: "One"}, {Value: "01", Label: "Leading one"}}, nil
				case "aliases":
					return []forms.SelectOption{{Value: "0", Label: "Zero"}, {Value: "1", Label: "One"}}, nil
				default:
					return []forms.SelectOption{options[2], options[1], options[0], options[0], forms.NewSelectOption("extra", "Unrequested")}, nil
				}
			}).DisableOptionWhen(disable)
	}

	return filament.NewPage("option-predicates").Content([]filament.Component{recordingConformanceForm("choices",
		forms.NewTextInput("mode").Live(true),
		forms.NewSelect("fixed").Options(options).
			DisableOptionWhen(func(*filament.Context, string, string) (bool, error) {
				return false, errors.New("replaced predicate ran")
			}).DisableOptionWhen(disable),
		forms.NewSelect("callback").Multiple(true).Options(source).DisableOptionWhen(disable),
		forms.NewSelect("expression").Options(filament.When(filament.State("mode").Is("empty"), []forms.SelectOption{}, options)).DisableOptionWhen(disable),
		remote("remote"), remote("remotes").Multiple(true),
		forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("mode").Live(true),
			forms.NewSelect("local").Options(options).DisableOptionWhen(disable), remote("remote"),
		}),
	)})
}

func conformanceSections() *filament.Page {
	return filament.NewPage("sections").Content([]filament.Component{
		schemas.NewSection("Default"),
		schemas.NewSection("").Description("Description only"),
		schemas.NewSection("Billing").HeadingLevel(schemas.HeadingLevelH3).Aside(true),
		schemas.NewSection("Reset").
			HeadingLevel(func(*filament.Context) (schemas.HeadingLevel, error) {
				panic("replaced heading level ran")
			}).
			HeadingLevel(schemas.HeadingLevelH2).
			Aside(func(*filament.Context) (bool, error) { panic("replaced aside ran") }).Aside(false),
		schemas.NewSection("Styled").Label("Account").Icon(filament.HeroiconCreditCard).IconColor(filament.ColorPrimary).IconSize(filament.IconSizeMedium).
			Aside(true).ContentBefore(true).Compact(true).Secondary(true).Divided(true).Contained(false),
		schemas.NewSection("Unstyled").
			Label(func(*filament.Context) (string, error) { panic("replaced label ran") }).Label("").
			Icon(func(*filament.Context) (string, error) { panic("replaced icon ran") }).Icon("").
			IconColor(func(*filament.Context) (filament.Color, error) { panic("replaced icon color ran") }).IconColor(filament.Color("")).
			IconSize(func(*filament.Context) (filament.IconSize, error) { panic("replaced icon size ran") }).IconSize(filament.IconSize("")).
			ContentBefore(func(*filament.Context) (bool, error) { panic("replaced content before ran") }).ContentBefore(false).
			Compact(func(*filament.Context) (bool, error) { panic("replaced compact ran") }).Compact(false).
			Secondary(func(*filament.Context) (bool, error) { panic("replaced secondary ran") }).Secondary(false).
			Divided(func(*filament.Context) (bool, error) { panic("replaced divided ran") }).Divided(false).
			Contained(func(*filament.Context) (bool, error) { panic("replaced contained ran") }).Contained(true),
		schemas.NewSection("Blank").
			Icon(func(*filament.Context) (string, error) { return "", nil }),
		schemas.NewSection("Server").
			Icon(func(*filament.Context) (string, error) { return filament.HeroiconCreditCard, nil }).
			IconColor(func(*filament.Context) (filament.Color, error) { return filament.ColorIndigo, nil }).
			IconSize(func(*filament.Context) (filament.IconSize, error) { return filament.IconSizeSmall, nil }).
			Compact(func(*filament.Context) (bool, error) { return true, nil }).
			Contained(func(*filament.Context) (bool, error) { return false, nil }),
		schemas.NewSection("Positions").Key("positions").Label("Owner").
			AfterHeader("After header").Footer(func(*filament.Context) (string, error) { return "Footer", nil }).
			BeforeLabel("Before label").AfterLabel("After label").
			AboveContent("Above content").BelowContent("Below content"),
		forms.NewForm("presentation").Schema([]filament.Component{
			forms.NewTextInput("layout").Default("card").Live(true),
			schemas.NewSection("Billing").Key("expression").
				Heading(filament.When(filament.State("layout").Is("headerless"), "", "Billing")).
				HeadingLevel(filament.When(filament.State("layout").Is("aside"), schemas.HeadingLevelH4, schemas.HeadingLevelH3)).
				Aside(filament.State("layout").Is("aside")).
				Schema([]filament.Component{forms.NewTextInput("name").Default("Ada")}),
			schemas.NewSection("Notes").Key("callback").
				HeadingLevel(func(ctx *filament.Context) (schemas.HeadingLevel, error) {
					if ctx.String("layout") == "aside" {
						return schemas.HeadingLevelH5, nil
					}

					return schemas.HeadingLevelH2, nil
				}).
				Aside(func(ctx *filament.Context) (bool, error) { return ctx.String("layout") == "aside", nil }),
		}),
	})
}

func conformanceCallouts() *filament.Page {
	return filament.NewPage("callouts").Content([]filament.Component{
		schemas.NewCallout("Read this first"),
		schemas.NewCallout("").Description("Save your work.").Warning().WithoutColor(),
		schemas.NewCallout("Removed").HeadingLevel(schemas.HeadingLevelH3).Danger().Status("").
			Footer("Old").WithoutFooter().Controls("Old").WithoutControls(),
		schemas.NewCallout("Storage almost full").Key("storage").Controls("2 GB left").
			Actions([]filament.ActionGroupItem{
				actions.NewActionGroup("plans").Actions([]filament.Component{actions.NewAction("upgrade").URL("/plans")}),
			}),
		schemas.NewCallout("Need help?").Key("support").
			HeadingLevel(func(*filament.Context) (schemas.HeadingLevel, error) { return schemas.HeadingLevelH2, nil }).
			Footer("Contact support").
			Actions([]filament.ActionGroupItem{actions.NewAction("ignored")}),
		schemas.NewCallout("Trial ending").Key("trial").Info().
			Actions([]filament.ActionGroupItem{
				actions.NewAction("upgrade").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) { return "Upgraded", nil })),
			}).
			FooterActions(func(*filament.Context) ([]filament.ActionGroupItem, error) {
				return []filament.ActionGroupItem{actions.NewAction("compare").Button().URL("/plans")}, nil
			}).
			FooterActionsAlignment(filament.When(filament.All(), filament.AlignmentRight, filament.AlignmentCenter)).
			ControlActions([]filament.ActionGroupItem{
				actions.NewAction("dismiss").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) { return "Dismissed", nil })),
			}).
			ControlActions([]filament.ActionGroupItem{
				actions.NewAction("delete").AuthorizeUsing(func(*filament.Context) error { return auth.Allow(false) }).
					Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) { return "Deleted", nil })),
			}),
		schemas.NewCallout("Old").Key("backup").Danger().Success().
			Heading(filament.HTMLString("Backup <strong>complete</strong>")).
			Description(func(*filament.Context) (filament.HTMLString, error) { return "Saved <em>today</em>.", nil }).
			Icon(filament.HeroiconClock).IconColor(filament.ColorIndigo).IconSize(filament.IconSizeSmall).Color(filament.ColorPrimary).
			Actions([]filament.ActionGroupItem{actions.NewAction("old")}).
			Footer(func(*filament.Context) (*filament.Schema, error) {
				return filament.Between([]filament.Component{newConformanceNode("help", "", nil), actions.NewAction("view").URL("/backups")}), nil
			}).
			Controls([]filament.Component{newConformanceNode("details", "", nil)}),
		forms.NewForm("profile").Schema([]filament.Component{
			forms.NewTextInput("name").Default("Ada"),
			schemas.NewCallout(func(ctx *filament.Context) (string, error) { return "Name: " + ctx.String("name"), nil }).
				Status(filament.When(filament.State("name").IsFilled(), "success", "danger")).
				ExtraAttributes(map[string]string{"role": "status"}),
		}),
	})
}

func conformanceEmptyStates() *filament.Page {
	return filament.NewPage("empty-states").Content([]filament.Component{
		schemas.NewEmptyState("No results").Footer("Old").WithoutFooter(),
		schemas.NewEmptyState("Members").Key("members").
			Heading(filament.HTMLString("No <strong>members</strong> yet")).HeadingLevel(schemas.HeadingLevelH3).
			Description(func(*filament.Context) (filament.HTMLString, error) { return "Invite a <em>teammate</em>.", nil }).
			Icon(filament.HeroiconOutlinedUsers).IconColor(filament.ColorIndigo).IconSize(filament.IconSizeMedium).
			Compact(true).Contained(false).
			Footer(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{
					newConformanceNode("help", "", nil),
					actions.NewAction("invite").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) { return "Invited", nil })),
					actions.NewAction("import").AuthorizeUsing(func(*filament.Context) error { return auth.Allow(false) }).
						Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) { return "Imported", nil })),
				}, nil
			}),
		forms.NewForm("search").Schema([]filament.Component{
			forms.NewTextInput("query").Default("Ada"),
			schemas.NewEmptyState(filament.When(filament.State("query").IsFilled(), "No matches", "No users")).
				Description(func(ctx *filament.Context) (string, error) { return "Search: " + ctx.String("query"), nil }).
				Compact(filament.State("query").IsFilled()),
		}),
	})
}

func conformanceIcons() *filament.Page {
	filled := filament.State("name").IsFilled()

	return filament.NewPage("icons").Content([]filament.Component{
		schemas.NewIcon(filament.HeroiconClock),
		schemas.NewIcon("old").Icon("modal.close-button").Color(filament.Color("brand")).Size(filament.IconSizeTwoExtraLarge).
			ExtraAttributes(map[string]string{"aria-label": "Dismissed"}),
		recordingConformanceForm("profile",
			forms.NewTextInput("name").Default("Ada"),
			schemas.NewIcon(filament.When(filled, filament.HeroiconCheckCircle, filament.HeroiconClock)).Key("status").
				Color(filament.When(filled, filament.ColorSuccess, filament.ColorWarning)).
				Size(filament.When(filled, filament.IconSizeLarge, filament.IconSizeExtraSmall)).
				Tooltip(filament.When(filled, "Complete", "Missing name")),
			schemas.NewIcon(func(ctx *filament.Context) (string, error) {
				if ctx.String("name") == "Ada" {
					return "brand-mark", nil
				}

				return "", nil
			}).Tooltip(func(ctx *filament.Context) (string, error) { return "Member: " + ctx.String("name"), nil }),
		),
	})
}

func conformanceTextPresentation() *filament.Page {
	return filament.NewPage("text-presentation").Content([]filament.Component{
		schemas.NewText("28o.-AK%D").FontFamily(filament.FontFamilyMono).Tooltip("Your secret recovery code").
			Copyable(true).CopyMessage("Code copied"),
		schemas.NewText("Warning").Color(filament.ColorWarning).Badge(true).
			Icon(filament.HeroiconExclamationTriangle).IconPosition(filament.IconPositionAfter).IconSize(filament.IconSizeMedium),
		schemas.NewText("Plain").
			Tooltip(func(*filament.Context) (string, error) { return "Draft", nil }).
			Copyable(func(*filament.Context) (bool, error) { return false, nil }),
		schemas.NewUnorderedList([]filament.Component{
			schemas.NewText("Tables"),
			schemas.NewText("Schemas").FontFamily(filament.FontFamilyMono),
		}),
		schemas.NewText(filament.HTMLString("<strong>A<em>da</em></strong>&nbsp;&amp; Lin<br>Owner<ul></ul>&#x2713;")),
		schemas.NewText("Old").Content(func(*filament.Context) (filament.HTMLString, error) {
			return `<p>Read <a href="/help">help</a></p><p>2 &lt; 3</p><script>ignored</script>`, nil
		}).Copyable(true),
		schemas.NewText(filament.HTMLString("<b>Old</b>")).Content("<b>Plain</b> &amp; text"),
	})
}

func conformanceUnorderedList() *filament.Page {
	return filament.NewPage("unordered-list").Content([]filament.Component{
		schemas.NewUnorderedList([]filament.Component{}),
		schemas.NewUnorderedList(func(*filament.Context) ([]string, error) {
			return []string{"Terms"}, nil
		}).Size(filament.TextSizeMedium).Columns(2),
		recordingConformanceForm("plan",
			schemas.NewUnorderedList([]filament.Component{forms.NewTextInput("tier").Default("basic").Required(true).Live(true)}).Size(func(ctx *filament.Context) (filament.TextSize, error) {
				if ctx.String("tier") == "plus" {
					return filament.TextSizeLarge, nil
				}

				return filament.TextSizeExtraSmall, nil
			}),
			schemas.NewUnorderedList(func(ctx *filament.Context) ([]filament.Component, error) {
				reports := schemas.NewText("Reports <CSV>").Key("reports").Size(filament.TextSizeLarge).Hidden(filament.State("tier").Is("trial"))
				access := newConformanceNode("wrap", "access", nil).Schema([]filament.Component{
					schemas.NewText(func(ctx *filament.Context) (string, error) {
						return "Access: " + ctx.String("tier"), nil
					}).Key("label"),
				})

				switch ctx.String("tier") {
				case "none":
					return nil, nil
				case "plus":
					return []filament.Component{access, reports}, nil
				default:
					return []filament.Component{reports, access}, nil
				}
			}).Key("benefits").
				Size(filament.When(filament.State("tier").Is("plus"), filament.TextSizeExtraLarge, filament.TextSizeSmall)),
		),
	})
}

func conformanceSectionCollapse() *filament.Page {
	return filament.NewPage("section-collapse").Content([]filament.Component{recordingConformanceForm("collapse",
		forms.NewTextInput("mode").Default("closed").Live(true),
		schemas.NewSection("Fixed").Key("fixed").Collapsible(true).Collapsed(true).PersistCollapsed(true).
			AfterHeader([]filament.Component{forms.NewTextInput("note").Default("Header").Required(true)}).
			Schema([]filament.Component{forms.NewTextInput("name").Default("Ada").FillUsing(func(_ *filament.Context, value any) (any, error) { return "Filled " + value.(string), nil }).Required(true)}).
			Footer([]filament.Component{forms.NewTextInput("note").Default("Footer").Required(true)}),
		schemas.NewSection("Initial only").Collapsed(true).Collapsible(false),
		schemas.NewSection("Toggle only").Collapsible(true).Collapsed(false),
		schemas.NewSection("Reset").
			Collapsible(func(*filament.Context) (bool, error) { panic("replaced collapsible ran") }).Collapsible(false).
			Collapsed(func(*filament.Context) (bool, error) { panic("replaced collapsed ran") }).Collapsed(false).
			PersistCollapsed(func(*filament.Context) (bool, error) { panic("replaced persistence ran") }).PersistCollapsed(false),
		schemas.NewSection("Implied").Collapsed(true),
		schemas.NewSection("Expression").Key("expression").
			Collapsible(filament.State("mode").Is("closed")).
			Collapsed(filament.State("mode").Is("closed")).
			PersistCollapsed(filament.State("mode").Is("closed")),
		schemas.NewSection("Callback").Key("callback").
			Collapsible(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "closed", nil }).
			Collapsed(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "closed", nil }).
			PersistCollapsed(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "closed", nil }),
	)})
}

// conformanceCombinations returns the page whose forms cover combinations of
// settings, one form for each case file in an area that names it, kept apart
// from the conformance page so its cases don't shift that page's indexes.
func conformanceCombinations() *filament.Page {
	return filament.NewPage("combinations").Title("Combinations").Content([]filament.Component{
		conformanceValues(), conformanceChecks(), conformanceShapes(), conformanceBranches(),
		conformancePaths(), conformanceContainers(), conformanceDefaults(), conformanceNestedSubmission(),
		conformanceLiveness(), conformanceEverything(), conformanceChoices(), conformanceCustoms(),
		conformanceBubbling(),
	})
}

// conformanceNumbers returns numeric and integer inputs with bounds and
// steps, filled with text and a number.
func conformanceNumbers() *forms.Form {
	return recordingConformanceForm("numbers",
		forms.NewTextInput("quantity").Integer().MinValue(1).MaxValue(100),
		forms.NewTextInput("price").Numeric().MinValue(0).Step(0.01),
		forms.NewTextInput("weight").Numeric(),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"quantity": "3", "price": "19.90", "weight": 2}, nil
	})
}

// acceptingConformanceForm returns a form that accepts every submission.
func acceptingConformanceForm(key string, components ...filament.Component) *forms.Form {
	return forms.NewForm(key).
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema(components)
}

// conformanceLog returns a hook that appends name to the form's log.
func conformanceLog(name string) func(*filament.Context) error {
	return func(ctx *filament.Context) error {
		ctx.Set("/log", ctx.String("/log")+name+" ")

		return nil
	}
}

func conformanceHidden(*filament.Context) (bool, error) { return true, nil }

// conformanceBag is a field that holds any JSON value, unchanged.
type conformanceBag struct {
	filament.FieldBase[*conformanceBag]
}

var _ filament.Field = (*conformanceBag)(nil)

func newConformanceBag(name string) *conformanceBag {
	bag := &conformanceBag{}
	bag.FieldBase = filament.NewFieldBase(bag, "bag", name)

	return bag
}

func (*conformanceBag) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

type conformanceEmptyList struct {
	filament.FieldBase[*conformanceEmptyList]
}

var _ filament.Field = (*conformanceEmptyList)(nil)

func newConformanceEmptyList(name string) *conformanceEmptyList {
	field := &conformanceEmptyList{}
	field.FieldBase = filament.NewFieldBase(field, "emptyList", name)

	return field
}

func (*conformanceEmptyList) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (c *conformanceEmptyList) DefaultState(*filament.Context) (any, error) {
	return []any{"fallback"}, nil
}

func (c *conformanceEmptyList) BrowserState(_ *filament.Context, value any) (any, error) {
	if value == nil {
		return []any{}, nil
	}

	return value, nil
}

// conformanceStars is a field that holds a whole number of stars, from 1 to
// 5.
type conformanceStars struct {
	filament.FieldBase[*conformanceStars]
}

var _ filament.Field = (*conformanceStars)(nil)

func newConformanceStars(name string) *conformanceStars {
	stars := &conformanceStars{}
	stars.FieldBase = filament.NewFieldBase(stars, "stars", name)

	return stars
}

// conformanceWhole returns value as a whole number, however JSON holds it,
// such as 4.0.
func conformanceWhole(value any) (int64, bool) {
	var number float64

	switch value := value.(type) {
	case int:
		return int64(value), value >= 0
	case int64:
		return value, value >= 0
	case float64:
		number = value
	case json.Number:
		if whole, err := value.Int64(); err == nil {
			return whole, whole >= 0
		}

		parsed, err := value.Float64()
		if err != nil {
			return 0, false
		}

		number = parsed
	default:
		return 0, false
	}

	return int64(number), number >= 0 && number == float64(int64(number))
}

func (*conformanceStars) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{"most": 5}, nil
}

func (*conformanceStars) BrowserState(_ *filament.Context, value any) (any, error) {
	if number, ok := conformanceWhole(value); ok {
		return number, nil
	}

	return value, nil
}

func (*conformanceStars) SubmittedState(_ *filament.Context, value any) (any, error) {
	if number, ok := conformanceWhole(value); ok {
		return number, nil
	}

	return nil, nil
}

func (*conformanceStars) ValidateState(_ *filament.Context, value any, field filament.ResolvedField) (string, error) {
	if value == nil {
		return field.RequiredError(nil), nil
	}

	if number, ok := conformanceWhole(value); !ok || number < 1 || number > 5 {
		return fmt.Sprintf("The %s field must be between 1 and 5 stars.", field.ValidationLabel()), nil
	}

	return "", nil
}

func dynamicItemsConformancePage() *filament.Page {
	return filament.NewPage("dynamic-items").Content([]filament.Component{recordingConformanceForm("items",
		forms.NewTextInput("prefix").Default("root"),
		forms.NewRepeater("rows").DefaultItems(0).Cloneable(true).AddBetween(true).Gap(true).Dense(true).Schema(func(ctx *filament.Context) (*filament.Schema, error) {
			kind := ctx.String("kind")
			if kind == "duplicate-key" {
				return filament.NewSchema(forms.NewTextInput("same"), forms.NewTextInput("same")), nil
			}
			if kind == "overlap" {
				return filament.NewSchema(forms.NewTextInput("value"), forms.NewTextInput("value.child")), nil
			}
			parts := newConformanceChecklist("parts")
			parts.schema = filament.NewProp[*filament.Schema](func(ctx *filament.Context) (*filament.Schema, error) {
				return filament.NewSchema(
					forms.NewTextInput("value").Default(ctx.String("../../kind")),
					schemas.NewText(fmt.Sprintf("%s:%d", ctx.ItemKey(), ctx.ItemIndex())).Key("position"),
				), nil
			})
			branch := forms.NewTextInput("name").Default("Ada").Required(true).HelperText(func(ctx *filament.Context) (string, error) { return ctx.String("name"), nil })
			columns := 1
			if kind == "company" {
				branch = forms.NewTextInput("company").Default("Acme").Required(true).HelperText(func(ctx *filament.Context) (string, error) { return ctx.String("company"), nil })
				columns = 2
			}

			return filament.NewSchema(
				forms.NewTextInput("kind").Default("person").Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
					if ctx.String("kind") == "hook" {
						ctx.Set("kind", "company")
					}

					return nil
				}),
				schemas.NewText(fmt.Sprintf("%s:%d:%s", ctx.ItemKey(), ctx.ItemIndex(), ctx.String("../../prefix"))).Key("position"),
				branch,
				parts,
			).Columns(columns).Gap(false), nil
		}),
	)})
}

// conformanceChecklist is a field that holds items, each with the
// components of its schema.
type conformanceChecklist struct {
	filament.FieldBase[*conformanceChecklist]

	schema filament.Prop[*filament.Schema]
}

var _ filament.Field = (*conformanceChecklist)(nil)

func newConformanceChecklist(name string, schema ...filament.Component) *conformanceChecklist {
	checklist := &conformanceChecklist{schema: filament.NewProp[*filament.Schema](filament.NewSchema(schema...))}
	checklist.FieldBase = filament.NewFieldBase(checklist, "checklist", name)

	return checklist
}

func (*conformanceChecklist) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (c *conformanceChecklist) ItemSchema() *filament.Prop[*filament.Schema] {
	return &c.schema
}

func (*conformanceChecklist) ItemProps(ctx *filament.Context) (map[string]any, error) {
	return map[string]any{"done": ctx.String("entry") == "done"}, nil
}

// conformanceNode is a custom component of the frontend type kind, without
// props, with methods.
type conformanceNode struct {
	filament.ComponentBase[*conformanceNode]

	kind    string
	methods map[string]filament.Method
}

func newConformanceNode(kind, key string, methods map[string]filament.Method) *conformanceNode {
	node := &conformanceNode{kind: kind, methods: methods}
	node.ComponentBase = filament.NewComponentBase(node)

	return node.Key(key)
}

func (n *conformanceNode) Node() filament.Node {
	return filament.Node{Type: n.kind, Props: map[string]any{}}
}

func (n *conformanceNode) Methods() map[string]filament.Method { return n.methods }

type conformanceRoutes struct{}

func (conformanceRoutes) Register(app *laravel.Registrar) error {
	app.Web(func(route *routing.Router, _ *config.Config) {
		conformanceDirectory().Register(route)
	})

	return nil
}

func conformanceDirectory() *filament.Schema {
	return filament.NewSchema(
		forms.NewForm("filters").SubmitAction(false).Schema([]filament.Component{
			forms.NewTextInput("country"),
			forms.NewSelect("owner").Searchable(true).Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
				if search == nil {
					return nil, nil
				}

				return []forms.SelectOption{forms.NewSelectOption("1", *search+" in "+ctx.String("country"))}, nil
			}).GetOptionLabelsUsing(func(*filament.Context, []string) ([]forms.SelectOption, error) { return nil, nil }),
		}),
		newConformanceNode("directory", "summary", map[string]filament.Method{
			"team": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
				return ctx.Request().URL.Query().Get("team"), nil
			}),
			"save": filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) { panic("unexpected write") }),
		}),
	).Name("directory").Inputs(map[string][]validation.Rule{"team": {rule.Required, rule.In("north", "south")}})
}

// conformanceValues returns a form of values of every type filled into
// fields of each type.
func conformanceValues() *forms.Form {
	options := func(pairs ...string) []forms.SelectOption {
		var options []forms.SelectOption
		for index := 0; index < len(pairs); index += 2 {
			options = append(options, forms.NewSelectOption(pairs[index], pairs[index+1]))
		}

		return options
	}

	return recordingConformanceForm("values",
		forms.NewSelect("empty_select").Options(options("a", "A")),
		forms.NewSelect("null_select").Options(options("a", "A")),
		forms.NewTextInput("empty_text"),
		forms.NewTextInput("null_text"),
		forms.NewTextInput("zero"),
		forms.NewTextInput("negative"),
		forms.NewTextInput("fraction"),
		forms.NewTextInput("whole"),
		forms.NewTextInput("digits"),
		forms.NewSelect("yes").Options(options("true", "Yes", "false", "No")),
		forms.NewTextInput("flag"),
		forms.NewSelect("repeated").Multiple(true).Options(options("1", "One", "2", "Two")),
		forms.NewSelect("nothing").Multiple(true).Options(options("1", "One")),
		forms.NewSelect("one").Multiple(true).Options(options("x", "X")),
		forms.NewSelect("many").Options(options("a", "A", "b", "B")),
		newConformanceBag("bag"),
		forms.NewRepeater("odd").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("label")}),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{
			"empty_select": "",
			"null_select":  nil,
			"empty_text":   "",
			"null_text":    nil,
			"zero":         0,
			"negative":     -1,
			"fraction":     1.5,
			"whole":        1000.0,
			"digits":       "12345678901234567890",
			"yes":          true,
			"flag":         true,
			"repeated":     []any{1, 1},
			"nothing":      []any{},
			"one":          "x",
			"many":         []any{"a", "b"},
			"bag":          map[string]any{"nested": map[string]any{"list": []any{1, "two"}}},
			"odd": map[string]any{
				"":    map[string]any{"label": "blank"},
				"10":  map[string]any{"label": "ten"},
				"2":   map[string]any{"label": "two"},
				"a.b": map[string]any{"label": "dotted"},
			},
		}, nil
	})
}

// conformanceChecks returns a form of fields whose own validation the
// browser's values meet or fail.
func conformanceChecks() *forms.Form {
	return acceptingConformanceForm("checks",
		forms.NewTextInput("text"),
		forms.NewSelect("pick").Options([]forms.SelectOption{forms.NewSelectOption("1", "One")}),
		forms.NewSelect("picks").Multiple(true).Options([]forms.SelectOption{forms.NewSelectOption("1", "One")}),
		forms.NewTextInput("short").MaxLength(3),
		forms.NewTextInput("needed").Required(true),
	)
}

// conformanceShapes returns a form with a hook that sets values of every
// shape, and hooks inside a repeater's items that set values relative to the
// item, or replace the repeater around them.
func conformanceShapes() *forms.Form {
	only := []forms.SelectOption{forms.NewSelectOption("a", "A")}

	return recordingConformanceForm("shapes",
		forms.NewTextInput("trigger").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("count", 5)
			ctx.Set("tags", []any{"a"})
			ctx.Set("cleared", nil)
			ctx.Set("listed", []any{map[string]any{"name": "x"}})
			ctx.Set("keyed", map[string]any{"k": map[string]any{"name": "y"}})
			ctx.Set("secret", "set")
			ctx.Set("locked", "set")

			return nil
		}),
		forms.NewTextInput("count"),
		forms.NewSelect("tags").Multiple(true).Options(only),
		forms.NewSelect("cleared").Multiple(true).Options(only),
		forms.NewRepeater("listed").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
		forms.NewRepeater("keyed").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
		forms.NewTextInput("secret").Hidden(conformanceHidden),
		forms.NewTextInput("locked").Disabled(true),
		forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("qty").AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("meta.note", ctx.String("qty")+" ordered")

				return nil
			}),
			schemas.NewSection("Meta").StatePath("meta").Schema([]filament.Component{forms.NewTextInput("note")}),
		}),
		forms.NewRepeater("list").DefaultItems(0).AfterStateUpdated(conformanceLog("list")).Schema([]filament.Component{
			schemas.NewSection("Row").AfterStateUpdated(conformanceLog("row")).Schema([]filament.Component{
				forms.NewTextInput("clear").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("../../list", []any{})

					return nil
				}),
				forms.NewTextInput("replace").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("../../list", []any{map[string]any{"clear": "new", "replace": "new"}})

					return nil
				}),
			}),
		}),
		forms.NewTextInput("log"),
	)
}

// conformanceBranches returns a form with Schema on a section with a
// state path inside a repeater's items, and on a keyed section inside a
// section with a state path.
func conformanceBranches() *forms.Form {
	return acceptingConformanceForm("branches",
		forms.NewRepeater("items").DefaultItems(0).Schema([]filament.Component{
			forms.NewSelect("kind").Options([]forms.SelectOption{forms.NewSelectOption("person", "Person"), forms.NewSelectOption("company", "Company")}).Live(true),
			forms.NewTextInput("summary"),
			schemas.NewSection("Details").Key("details").StatePath("details").
				AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("summary", "Details changed")

					return nil
				}).
				Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.String("kind") == "company" {
						return []filament.Component{forms.NewTextInput("company").Default("Acme")}, nil
					}

					return []filament.Component{forms.NewTextInput("person").Default("Ada").HelperText(func(ctx *filament.Context) (string, error) {
						return "Named " + ctx.String("person"), nil
					})}, nil
				}),
		}),
		schemas.NewSection("Profile").StatePath("profile").Schema([]filament.Component{
			forms.NewTextInput("mode").Live(true),
			schemas.NewSection("Extra").Key("extra").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("mode") == "long" {
					return []filament.Component{forms.NewTextInput("bio").Default("A long bio")}, nil
				}

				return []filament.Component{forms.NewTextInput("tagline").Default("Short")}, nil
			}),
		}),
	)
}

// conformancePaths returns a form of live fields that render keys relative
// to keyed sections and repeater items, a field whose key isn't its name,
// and components that a callback gives one key.
func conformancePaths() *forms.Form {
	return acceptingConformanceForm("paths",
		forms.NewTextInput("title").Live(true),
		forms.NewTextInput("dup"),
		forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("note"),
			schemas.NewSection("Box").Key("box").Schema([]filament.Component{
				forms.NewTextInput("a").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"../note", "/title"}),
			}),
			schemas.NewSection("Meta").StatePath("meta").Schema([]filament.Component{
				forms.NewTextInput("b").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"note"}),
			}),
		}),
		forms.NewSelect("owner").Key("finder").Live(true).PartiallyRenderAfterStateUpdated(true).
			Searchable(true).
			Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
				if search == nil {
					return nil, nil
				}

				return []forms.SelectOption{forms.NewSelectOption("1", *search+" for "+ctx.String("title"))}, nil
			}).
			GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
				options := make([]forms.SelectOption, 0, len(values))
				for _, value := range values {
					options = append(options, forms.NewSelectOption(value, "Owner "+value))
				}

				return options, nil
			}),
		schemas.NewSection("Twins").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("dup") == "yes" {
				return []filament.Component{forms.NewTextInput("twin"), forms.NewTextInput("twin")}, nil
			}

			return []filament.Component{forms.NewTextInput("twin")}, nil
		}),
	)
}

// conformanceContainers returns a form of repeaters inside keyed sections
// with state paths, inside items with sections and repeaters of their own,
// and inside disabled and hidden sections, and a custom component inside an
// item.
func conformanceContainers() *forms.Form {
	return acceptingConformanceForm("containers",
		schemas.NewSection("Team").Key("team").StatePath("team").Schema([]filament.Component{
			forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
		}),
		forms.NewRepeater("groups").DefaultItems(0).Cloneable(true).Schema([]filament.Component{
			forms.NewTextInput("title"),
			schemas.NewSection("Info").StatePath("info").Schema([]filament.Component{forms.NewTextInput("note")}),
			forms.NewRepeater("subs").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("x")}),
			newConformanceNode("filler", "filler", map[string]filament.Method{
				"fill": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
					ctx.Set("title", "Filled")
					ctx.Set("info.note", "Noted")

					return nil, nil
				}),
			}),
		}),
		schemas.NewSection("Frozen").Key("frozen").Disabled(true).Schema([]filament.Component{
			forms.NewRepeater("frozen_list").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("x")}),
		}),
		schemas.NewSection("Gone").Key("gone").Hidden(true).Schema([]filament.Component{
			forms.NewRepeater("gone_list").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("x")}),
		}),
	)
}

// conformanceDefaults returns a form of defaults that read the fields beside
// them in a repeater's item, in a disabled field and in a field that a
// callback hides, and a select's default with a fill of null or none.
func conformanceDefaults() *forms.Form {
	only := []forms.SelectOption{forms.NewSelectOption("a", "A")}

	return acceptingConformanceForm("defaults",
		forms.NewSelect("picked").Options(only).Default("a"),
		forms.NewSelect("unpicked").Options(only).Default("a"),
		forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("base").Default("b"),
			forms.NewTextInput("derived").Default(func(ctx *filament.Context) (string, error) {
				return ctx.String("base") + "!", nil
			}),
			schemas.NewSection("Meta").StatePath("meta").Schema([]filament.Component{
				forms.NewTextInput("inner").Default(func(ctx *filament.Context) (string, error) {
					return ctx.String("../base") + "?", nil
				}),
			}),
			forms.NewTextInput("locked").Disabled(true).Default("L"),
			forms.NewTextInput("secret").Hidden(conformanceHidden).Default("S"),
		}),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"picked": nil, "rows": []any{map[string]any{"base": "x"}}}, nil
	})
}

// conformanceNestedSubmission returns a form of fields inside a repeater's items
// that leave or change what they submit.
func conformanceNestedSubmission() *forms.Form {
	return recordingConformanceForm("nested_submission",
		forms.NewTextInput("show").MaxLength(3),
		forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("code"),
			forms.NewTextInput("name").SubmitUsing(func(ctx *filament.Context, value any) (any, error) {
				text, _ := value.(string)

				return text + "/" + ctx.String("code"), nil
			}),
			schemas.NewSection("Meta").StatePath("meta").Schema([]filament.Component{
				forms.NewTextInput("note").Submitted(false),
				forms.NewTextInput("kept"),
			}),
			forms.NewRepeater("drafts").DefaultItems(0).Submitted(false).Schema([]filament.Component{forms.NewTextInput("d")}),
			forms.NewTextInput("locked").Disabled(true).
				SubmittedWhenDisabled(func(ctx *filament.Context) (bool, error) { return ctx.String("code") == "keep", nil }).
				SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					text, _ := value.(string)

					return strings.ToUpper(text), nil
				}),
		}),
		forms.NewRepeater("extras").DefaultItems(0).Hidden(filament.State("show").IsBlank()).SubmittedWhenHidden(true).
			Schema([]filament.Component{forms.NewTextInput("e")}),
		forms.NewRepeater("teams").DefaultItems(0).Hidden(true).SubmittedWhenHidden(true).
			Schema(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{
					forms.NewTextInput("name"),
					forms.NewTextInput("role").Default("Member").Submitted(false),
					forms.NewRepeater("members").DefaultItems(0).Schema(func(*filament.Context) ([]filament.Component, error) {
						return []filament.Component{forms.NewTextInput("name")}, nil
					}),
				}, nil
			}),
		infolists.NewTextEntry("preview").State(func(ctx *filament.Context) (any, error) { return ctx.Get("note"), nil }),
		forms.NewTextInput("note").Default("Draft").
			Visible(func(ctx *filament.Context) (bool, error) { return ctx.Get("teams.0.role") == "Member", nil }),
		forms.NewRepeater("tags").DefaultItems(0).
			SubmitUsing(func(_ *filament.Context, value any) (any, error) {
				if items, ok := value.([]any); ok {
					return fmt.Sprintf("%d items", len(items)), nil
				}

				return "not a list: " + encode(value), nil
			}).
			Schema([]filament.Component{forms.NewTextInput("t")}),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{
			"rows": []any{
				map[string]any{"code": "keep", "locked": "first"},
				map[string]any{"code": "drop", "locked": "second"},
			},
			"teams": []any{map[string]any{"name": "Engineering", "members": []any{map[string]any{"name": "Ada"}}}},
		}, nil
	})
}

// conformanceLiveness returns a form of live fields that are disabled or
// hidden in each way, and the forms of Live.
func conformanceLiveness() *forms.Form {
	note := func(name string) func(*filament.Context) error {
		return func(ctx *filament.Context) error {
			ctx.Set("log", name)

			return nil
		}
	}

	return acceptingConformanceForm("liveness",
		forms.NewTextInput("lock"),
		forms.NewTextInput("hide"),
		forms.NewTextInput("log"),
		forms.NewTextInput("fixed_off").Live(true).Disabled(true),
		forms.NewTextInput("expr_off").Live(true).Disabled(filament.State("lock").IsFilled()),
		forms.NewTextInput("called").LiveOnBlur(func(*filament.Context) (bool, error) {
			return true, nil
		}),
		forms.NewTextInput("both").LiveOnBlur(true).LiveDebounce(500*time.Millisecond),
		forms.NewTextInput("zero").LiveDebounce(time.Duration(0)),
		forms.NewTextInput("shown").Live(true).Hidden(filament.State("hide").IsFilled()).AfterStateUpdated(note("shown")),
		forms.NewTextInput("concealed").Live(true).Hidden(conformanceHidden).AfterStateUpdated(note("concealed")),
		schemas.NewSection("Locks").Key("locks").Disabled(filament.State("lock").IsFilled()).Schema([]filament.Component{
			forms.NewTextInput("inside").Live(true),
		}),
		forms.NewTextInput("reset").LiveOnBlur(true).LiveDebounce(500*time.Millisecond).Live(true),
		forms.NewTextInput("blur_then_debounce").LiveOnBlur(true).Live(true).LiveDebounce(750*time.Millisecond),
		forms.NewTextInput("debounce_then_blur").LiveDebounce(750*time.Millisecond).Live(true).LiveOnBlur(true),
		forms.NewTextInput("disabled").LiveOnBlur(true).Live(false),
		forms.NewTextInput("reenabled").Live(false).LiveOnBlur(true),
		forms.NewTextInput("callback_replaced").Live(func(*filament.Context) (bool, error) {
			return false, errors.New("replaced live callback")
		}).Live(true).LiveDebounce(250*time.Millisecond),
		forms.NewTextInput("dynamic").Live(func(ctx *filament.Context) (bool, error) {
			return ctx.String("lock") != "yes", nil
		}).LiveOnBlur(true).LiveDebounce(func(*filament.Context) (time.Duration, error) {
			return 350 * time.Millisecond, nil
		}),
		forms.NewTextInput("minimum").LiveDebounce(time.Millisecond),
	)
}

// conformanceEverything returns a form of every setting that takes an
// expression, following mode.
func conformanceEverything() *forms.Form {
	on := func() filament.Expression[bool] { return filament.State("mode").Is("on") }

	return recordingConformanceForm("everything",
		forms.NewTextInput("mode"),
		forms.NewTextInput("text").
			HelperText(filament.When(on(), "Help on", "Help off")).
			Placeholder(filament.When(on(), "Place on", "")).
			Prefix(filament.When(on(), "pre", "")).
			Suffix(filament.When(on(), "suf", "")).
			MaxLength(filament.When(on(), 2, 0)).
			Datalist(filament.When(on(), []string{"On"}, []string{"Off"})).
			Revealable(filament.When(on(), true, false)),
		forms.NewSelect("pick").Options(filament.When(on(),
			[]forms.SelectOption{forms.NewSelectOption("on", "On")},
			[]forms.SelectOption{forms.NewSelectOption("off", "Off")},
		)),
		forms.NewSelect("flex").Options([]forms.SelectOption{forms.NewSelectOption("a", "A")}).
			Multiple(filament.When(on(), true, false)).
			Searchable(filament.When(on(), true, false)),
		forms.NewRepeater("rows").DefaultItems(0).AddActionLabel(filament.When(on(), "Add row", "")).Schema([]filament.Component{
			schemas.NewText(filament.When(filament.State("../../mode").Is("on"), "Row on", "Row off")),
		}),
		schemas.NewSection("Head").Key("head").
			Heading(filament.When(on(), "On", "Off")).
			Description(filament.When(on(), "Described", "")),
		forms.NewTextInput("quiet").Submitted(on()),
		forms.NewTextInput("ghost").Hidden(on()).SubmittedWhenHidden(on()),
		forms.NewTextInput("own").Live(true).PartiallyRenderAfterStateUpdated(on()),
		forms.NewTextInput("seen").Visible(on()).Required(true),
	)
}

// conformanceChoices returns a form of selects whose options follow a live
// field in a repeater's item, change with the state, or repeat a value, and
// selects that search the server.
func conformanceChoices() *forms.Form {
	var labels atomic.Int64

	return acceptingConformanceForm("choices",
		forms.NewTextInput("tier"),
		forms.NewSelect("plan").Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
			return []forms.SelectOption{
				forms.NewSelectOption("free", "Free"),
				{Value: "pro", Label: "Pro", Disabled: ctx.String("tier") == "basic"},
			}, nil
		}),
		forms.NewSelect("dup").Options([]forms.SelectOption{
			{Value: "a", Label: "First", Disabled: true},
			forms.NewSelectOption("a", "Second"),
			forms.NewSelectOption("a", "Third"),
		}),
		forms.NewRepeater("orders").DefaultItems(0).Schema([]filament.Component{
			forms.NewSelect("country").Options([]forms.SelectOption{forms.NewSelectOption("fr", "France"), forms.NewSelectOption("gb", "United Kingdom")}).Live(true),
			forms.NewSelect("city").Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
				switch ctx.String("country") {
				case "fr":
					return []forms.SelectOption{forms.NewSelectOption("paris", "Paris")}, nil
				case "gb":
					return []forms.SelectOption{forms.NewSelectOption("london", "London")}, nil
				}

				return []forms.SelectOption{}, nil
			}),
			forms.NewSelect("owner").
				Searchable(true).
				Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
					if search == nil {
						return nil, nil
					}

					return []forms.SelectOption{forms.NewSelectOption("1", *search+" in "+cmp.Or(ctx.String("country"), "-"))}, nil
				}).
				GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
					options := make([]forms.SelectOption, 0, len(values))
					for _, value := range values {
						options = append(options, forms.NewSelectOption(value, "Owner "+value))
					}

					return options, nil
				}),
		}),
		forms.NewSelect("people").Multiple(true).
			Searchable(true).
			Options(func(*filament.Context, *string) ([]forms.SelectOption, error) {
				return []forms.SelectOption{}, nil
			}).
			GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
				call := labels.Add(1)
				options := make([]forms.SelectOption, 0, len(values))
				for _, value := range values {
					options = append(options, forms.NewSelectOption(value, fmt.Sprintf("Person %s, call %d", value, call)))
				}

				return options, nil
			}),
		schemas.NewText("").Key("labels").Content(func(*filament.Context) (string, error) {
			return fmt.Sprintf("%d labels", labels.Load()), nil
		}),
	)
}

// conformanceCustoms returns a form of custom fields, a custom field with
// items, and custom components with a key, a state path, components from
// Schema, and hidden by a callback.
func conformanceCustoms() *forms.Form {
	return recordingConformanceForm("customs",
		newConformanceStars("score").Required(true).Label("Score").LiveOnBlur(true).
			AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("summary", encode(ctx.Old)+" to "+encode(ctx.Get("score")))

				return nil
			}),
		forms.NewTextInput("summary"),
		newConformanceChecklist("checks", forms.NewTextInput("entry")).MaxItemsForProcessing(2),
		forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{newConformanceBag("bag")}),
		newConformanceNode("card", "card", nil).StatePath("card").
			Schema(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{forms.NewTextInput("title").Default("Untitled")}, nil
			}),
		newConformanceNode("cloak", "cloak", map[string]filament.Method{
			"ping": filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "pong", nil }),
		}).Hidden(conformanceHidden),
	)
}

// conformanceBubbling returns a form of hooks around fields, inside a
// repeater's items and around a repeater in a custom component, each of
// which appends its name to log.
func conformanceBubbling() *forms.Form {
	return acceptingConformanceForm("bubbling",
		forms.NewTextInput("log"),
		schemas.NewSection("Outer").AfterStateUpdated(conformanceLog("old-section")).ClearAfterStateUpdatedHooks().AfterStateUpdated(conformanceLog("outer")).Schema([]filament.Component{
			schemas.NewSection("Inner").AfterStateUpdated(conformanceLog("inner")).Schema([]filament.Component{
				forms.NewTextInput("a").AfterStateUpdated(conformanceLog("first")).AfterStateUpdated(conformanceLog("second")).
					ClearAfterStateUpdatedHooks().AfterStateUpdated(conformanceLog("a")),
				forms.NewTextInput("b").AfterStateUpdated(conformanceLog("b")),
			}),
			forms.NewRepeater("rows").DefaultItems(0).PartiallyRenderComponentsAfterStateUpdated([]string{"/log"}).AfterStateUpdated(conformanceLog("rows")).Schema([]filament.Component{
				schemas.NewSection("Row").AfterStateUpdated(conformanceLog("row")).Schema([]filament.Component{
					forms.NewTextInput("x").Required(true).AfterStateUpdated(conformanceLog("x")),
				}),
			}),
		}),
		newConformanceNode("wrap", "wrap", nil).AfterStateUpdated(conformanceLog("wrap")).Schema([]filament.Component{
			forms.NewRepeater("list").DefaultItems(0).AfterStateUpdated(conformanceLog("list")).Schema([]filament.Component{forms.NewTextInput("y")}),
		}),
	).AfterStateUpdated(conformanceLog("old-form")).ClearAfterStateUpdatedHooks().AfterStateUpdated(conformanceLog("form"))
}

// formSettingsConformancePage returns forms with a replaced key and extra
// attributes, hidden, invisible and disabled.
func formSettingsConformancePage() *filament.Page {
	form := func(key string) *forms.Form { return acceptingConformanceForm(key, forms.NewTextInput("name")) }

	return filament.NewPage("form-settings").Content([]filament.Component{
		form("draft").Key("shown").ExtraAttributes(map[string]string{"class": "compact", "data-step": "one"}),
		form("concealed").Hidden(true),
		form("absent").Visible(false),
		form("locked").Disabled(true),
	})
}

func conformanceImages() *filament.Page {
	return filament.NewPage("schema-images").Content([]filament.Component{
		schemas.NewImage("/images/banner.png", "Team at the launch").Key("banner"),
		schemas.NewImage("/images/texture.png", "").Key("decoration").
			ImageSize(48).Circular(true).AlignCenter(),
		forms.NewForm("images").Schema([]filament.Component{
			forms.NewTextInput("title").Default("North").Live(true),
			schemas.NewImage(func(ctx *filament.Context) (string, error) {
				return "/images/" + ctx.String("title") + ".png", nil
			}, func(ctx *filament.Context) (string, error) {
				return ctx.String("title") + " office", nil
			}).Key("dynamic").ImageWidth(240).ImageHeight("auto").AlignEnd().
				Tooltip(func(ctx *filament.Context) (string, error) {
					return ctx.String("title") + " details", nil
				}).ExtraAttributes(map[string]string{"data-image": "office"}),
		}),
	})
}

var conformanceMetrics = filament.NewLazyLoadedStateGroup("metrics").
	State(func(*filament.Context, map[string]*filament.Context) (map[string]any, error) {
		return map[string]any{"rank": nil, "flag": false, "score": 0}, nil
	})

// TestEveryConformanceCasePasses runs the shared cases in conformance/cases,
// which Laravel PHP and Laravel Rust run too.
func TestEveryConformanceCasePasses(t *testing.T) {
	root := filepath.Join("..", "..", "conformance")
	contract := compileContract(t, filepath.Join(root, "contract.schema.json"))

	var cases []string

	err := filepath.WalkDir(filepath.Join(root, "cases"), func(path string, entry fs.DirEntry, err error) error {
		if err == nil && !entry.IsDir() && strings.HasSuffix(path, ".json") {
			cases = append(cases, path)
		}

		return err
	})
	if err != nil || len(cases) == 0 {
		t.Fatalf("no conformance cases: %v", err)
	}

	for _, path := range cases {
		name, _ := filepath.Rel(root, path)

		t.Run(filepath.ToSlash(name), func(t *testing.T) {
			var testCase struct {
				Steps []struct {
					Request  map[string]any `json:"request"`
					Response map[string]any `json:"response"`
				} `json:"steps"`
			}

			raw, err := os.ReadFile(path)
			if err != nil {
				t.Fatal(err)
			}

			if err := json.Unmarshal(raw, &testCase); err != nil {
				t.Fatalf("the case isn't JSON: %v", err)
			}

			staff := loginPanel("staff").CanAccessPanel(true).BrandName("Staff")
			secure := filament.NewPanel("secure").Middleware(auth.Session[panelUser]{}).
				CanAccessPanel[panelUser](true).
				MultiFactorAuthentication(filament.NewAppAuthentication[panelUser]().Recoverable(true)).
				RequiresMultiFactorAuthentication(true)
			projects := loginPanel("projects").CanAccessPanel(true).Profile().BrandName("Projects").RevealablePasswords(false).LoginPage(func(page *filament.LoginPage) {
				page.Form.Schema(filament.NewSchema(
					page.Email.Label("Work email").HelperText("Use your company address."),
					page.Password,
				))
				page.Content(filament.NewSchema(
					page.Header.Heading("Welcome back"),
					page.Section.Schema(filament.NewSchema(
						schemas.NewText("Sign in to view your projects."),
						page.Form.SubmitActionLabel("Continue").
							SubmitAction(func(action *actions.Action) *actions.Action {
								return action.Icon(filament.HeroiconArrowRight).Color(filament.ColorSuccess)
							}).
							SubmitUsing(func(_ *filament.Context, values map[string]any) error {
								if values["email"] != "asha@example.com" {
									return &web.InputError{Fields: validation.Errors{{Field: "email", Messages: []string{"Use your company address."}}}}
								}

								return nil
							}),
					)),
				).Columns(2))
			})
			panel := conformanceFixture()
			sidebar := filament.NewPanel("sidebar").BrandName("Shop").ErrorNotifications(false).
				SidebarCollapsibleOnDesktop(func(ctx *filament.Context) (bool, error) {
					return ctx.Request().URL.Query().Get("layout") == "icons", nil
				}).
				SidebarFullyCollapsibleOnDesktop(func(ctx *filament.Context) (bool, error) {
					return ctx.Request().URL.Query().Get("layout") == "full", nil
				}).
				CollapsibleNavigationGroups(false).
				NavigationGroups(
					filament.NewNavigationGroup("Sales").Collapsible(true).WithoutCollapsible(),
					filament.NewNavigationGroup("Settings").Collapsed(true),
				).
				Pages(
					filament.NewPage("orders").NavigationGroup("Sales"),
					filament.NewPage("billing").NavigationGroup("Settings"),
					filament.NewSimplePage("welcome"),
				)
			top := filament.NewPanel("top").BrandName("Support").ErrorNotifications(false).TopNavigation(true)
			drafts := filament.NewPanel("drafts").BrandName("Drafts").ErrorNotifications(false).
				UnsavedChangesAlerts(func(ctx *filament.Context) (bool, error) {
					return ctx.Request().URL.Query().Has("alerts"), nil
				}).
				Pages(
					filament.NewPage("notes").UnsavedDataChangesAlert(true),
					filament.NewPage("reports").Content(filament.NewSchema(
						actions.NewAction("share").Modal(schemas.NewModal()),
						actions.NewAction("archive").Modal(schemas.NewModal().UnsavedChangesAlert(false)),
					)),
				)
			updates := realtime.New().ScopeUsing(func(*filament.Context) (string, error) { return "reader", nil })
			changes := history.New()
			plugins := filament.NewPanel("plugins").Plugin(newConformancePlugin().Currency("GBP")).Pages(filament.NewPage("overview"))
			isHistory := strings.HasPrefix(filepath.ToSlash(name), "cases/history/")
			updates.Observe[persistedArticle]()
			if isHistory {
				panel = historyConformancePanel()
				changes.Observe(history.NewTracking[persistedArticle]().Fields("title").WithoutValues("owner"))
			}
			client := newApp(t, true, panel, navigationConformancePanel(), sidebar, top, drafts, shopConformancePanel(), staff, secure, projects, plugins, updates, changes, conformanceRoutes{}).WithoutRedirects()
			if isHistory {
				if err := seedHistory(client.Context()); err != nil {
					t.Fatal(err)
				}
			}
			var uploaded, realtimeScope, navigationScope, editBaseline, detailsBaseline, comparison string
			if strings.HasPrefix(filepath.ToSlash(name), "cases/checkbox-list/relationship-") || filepath.ToSlash(name) == "cases/tables/relationship-select-filters.json" {
				if err := seedMemberRoles(client.Context()); err != nil {
					t.Fatal(err)
				}
			}
			if filepath.ToSlash(name) == "cases/tables/relationship-select-filters.json" {
				if err := seedMemberRoleFilters(client.Context()); err != nil {
					t.Fatal(err)
				}
			}
			if strings.HasPrefix(filepath.ToSlash(name), "cases/persistence/") {
				if err := model.Create(client.Context(), &persistedArticle{ID: 7, Title: "Original", Owner: "not for the browser"}); err != nil {
					t.Fatal(err)
				}
			}

			for index, step := range testCase.Steps {
				expected := step.Response
				if own, ok := expected["go"].(map[string]any); ok {
					expected = own
				}

				replaceUpload := func(body map[string]any, key string) {
					if body[key] != "$upload" {
						return
					}
					if uploaded == "" {
						t.Fatal("no previous upload")
					}
					body[key] = uploaded
				}
				requestBody, _ := step.Request["json"].(map[string]any)
				switch requestBody["editBaseline"] {
				case "$editBaseline":
					if editBaseline == "" {
						t.Fatal("no previous edit form")
					}
					requestBody["editBaseline"] = editBaseline
				case "$detailsBaseline":
					if detailsBaseline == "" {
						t.Fatal("no previous details form")
					}
					requestBody["editBaseline"] = detailsBaseline
				}
				resolutions, _ := requestBody["resolutions"].(map[string]any)
				for _, resolution := range resolutions {
					choice, _ := resolution.(map[string]any)
					if choice["token"] == "$comparison" {
						if comparison == "" {
							t.Fatal("no previous comparison")
						}
						choice["token"] = comparison
					}
				}
				responseBody, _ := expected["json"].(map[string]any)
				state, _ := requestBody["state"].(map[string]any)
				replaceUpload(requestBody, "reference")
				replaceUpload(responseBody, "reference")
				replaceUpload(state, "cover")
				arguments, _ := requestBody["arguments"].(map[string]any)
				if arguments["scope"] == "$realtimeScope" {
					if realtimeScope == "" {
						t.Fatal("no previous real-time subscription")
					}
					arguments["scope"] = realtimeScope
				}
				if arguments["scope"] == "$navigationScope" {
					if navigationScope == "" {
						t.Fatal("no previous navigation subscription")
					}
					arguments["scope"] = navigationScope
				}
				response := client.Do(conformanceRequest(t, step.Request))

				if problems := checkConformance(step.Request, expected, response, contract); len(problems) > 0 {
					t.Fatalf("step %d:\n  %s", index+1, strings.Join(problems, "\n  "))
				}
				if path := step.Request["path"]; (path == "/admin/persistence" || path == "/admin/manual-edit") && response.Status == http.StatusOK {
					if step.Request["method"] == http.MethodGet && path == "/admin/manual-edit" {
						editBaseline = response.Prop[string]("page.schema.0.props.editBaseline")
					} else if step.Request["method"] == http.MethodGet {
						editBaseline = response.Prop[string]("page.schema.1.props.editBaseline")
						detailsBaseline = response.Prop[string]("page.schema.2.props.editBaseline")
					} else if extended, ok := response.JSON[map[string]any]()["editBaseline"].(string); ok && requestBody["component"] == "details" {
						detailsBaseline = extended
					}
					if conflict := response.JSON[methodConflict]().Conflict; len(conflict.Fields) > 0 {
						comparison = conflict.Fields[0]["token"].(string)
					}
				}
				if step.Request["method"] == http.MethodGet && (step.Request["path"] == "/admin/record-updates" || step.Request["path"] == "/admin/shipment" || step.Request["path"] == "/admin/live-tasks" || step.Request["path"] == "/admin/live-list") {
					realtimeScope = response.Prop[string]("page.schema.0.realtime.scope")
				}
				if step.Request["method"] == http.MethodGet {
					var page struct {
						Props struct {
							Panel struct {
								RealtimeNavigationBadges []struct {
									Scope string `json:"scope"`
								} `json:"realtimeNavigationBadges"`
							} `json:"panel"`
						} `json:"props"`
					}
					if json.Unmarshal([]byte(response.Body), &page) == nil && len(page.Props.Panel.RealtimeNavigationBadges) > 0 {
						navigationScope = page.Props.Panel.RealtimeNavigationBadges[0].Scope
					}
				}
				headers, _ := step.Request["headers"].(map[string]any)
				if headers["X-Filament-Upload"] != nil && response.Status == http.StatusCreated {
					uploaded = response.JSON[filament.UploadFile]().Reference
					if !strings.HasPrefix(uploaded, "tmp:") {
						t.Fatal("expected a temporary reference")
					}
				}
			}
		})
	}
}

func conformanceRequest(t *testing.T, step map[string]any) *http.Request {
	t.Helper()

	var body []byte

	contentType := ""

	if value, ok := step["json"]; ok {
		body, _ = json.Marshal(value)
		contentType = "application/json"
	} else if value, ok := step["file"]; ok {
		var file struct {
			Name  string `json:"name"`
			Type  string `json:"type"`
			Bytes []byte `json:"bytes"`
		}
		raw, err := json.Marshal(value)
		if err != nil {
			t.Fatal(err)
		}
		if err := json.Unmarshal(raw, &file); err != nil {
			t.Fatal(err)
		}

		var buffer bytes.Buffer
		writer := multipart.NewWriter(&buffer)
		fields, _ := step["fields"].(map[string]any)
		for name, value := range fields {
			if err := writer.WriteField(name, value.(string)); err != nil {
				t.Fatal(err)
			}
		}
		part, err := writer.CreatePart(textproto.MIMEHeader{
			"Content-Disposition": {mime.FormatMediaType("form-data", map[string]string{"name": "file", "filename": file.Name})},
			"Content-Type":        {file.Type},
		})
		if err != nil {
			t.Fatal(err)
		}
		if _, err := part.Write(file.Bytes); err != nil {
			t.Fatal(err)
		}
		if err := writer.Close(); err != nil {
			t.Fatal(err)
		}
		contentType = writer.FormDataContentType()
		body = buffer.Bytes()
	} else if text, ok := step["body"].(string); ok {
		body = []byte(text)
	}

	method, _ := step["method"].(string)
	path, _ := step["path"].(string)
	request := httptest.NewRequest(method, path, bytes.NewReader(body))
	request.Header.Set("Accept", "application/json")

	if contentType != "" {
		request.Header.Set("Content-Type", contentType)
	}

	headers, _ := step["headers"].(map[string]any)
	for name, value := range headers {
		request.Header.Set(name, value.(string))
	}

	return request
}

// checkConformance returns what's wrong with response, which should match
// expected and the contract.
func checkConformance(request, expected map[string]any, response *webtest.Response, contract map[string]*jsonschema.Schema) []string {
	if status, _ := expected["status"].(float64); int(status) != response.Status {
		return []string{fmt.Sprintf("got status %d, want %v: %s", response.Status, expected["status"], response.Body)}
	}

	var problems []string
	wantHeaders, _ := expected["headers"].(map[string]any)
	for name, want := range wantHeaders {
		got, present := response.Header[http.CanonicalHeaderKey(name)]
		if !present || (want != "$any" && (len(got) != 1 || got[0] != want)) {
			problems = append(problems, fmt.Sprintf("header %s is %q, want %v", name, got, want))
		}
	}

	headers, _ := request["headers"].(map[string]any)
	upload := headers["X-Filament-Upload"] != nil && (response.Status == http.StatusCreated || response.Status == http.StatusOK)
	want, ok := expected["json"]
	if !ok && response.Status != http.StatusOK && !upload {
		return problems
	}

	var body any

	decoder := json.NewDecoder(strings.NewReader(response.Body))
	decoder.UseNumber()

	if err := decoder.Decode(&body); err != nil {
		return append(problems, "the body isn't JSON: "+response.Body)
	}

	if ok {
		problems = matchConformance(want, body, "$", problems)
	}

	if upload {
		name := "UploadFile"
		switch headers["X-Filament-Upload"] {
		case "sign":
			name = "UploadTicket"
		case "start":
			name = "MultipartUploadTicket"
		case "sign-part":
			name = "UploadDestination"
		}

		return conforms(contract, name, body, "$", problems)
	}

	if response.Status == http.StatusOK {
		if method, _ := request["method"].(string); method == http.MethodPost {
			problems = conforms(contract, "MethodResponse", body, "$", problems)
		}

		if headers, _ := request["headers"].(map[string]any); headers["X-Inertia"] != nil {
			page, _ := body.(map[string]any)
			props, _ := page["props"].(map[string]any)
			problems = conforms(contract, "Panel", props["panel"], "$.props.panel", problems)
			problems = conforms(contract, "Page", props["page"], "$.props.page", problems)
		}
	}

	return problems
}

// matchConformance compares actual with want, where "$any" matches any value
// and an object with "$etc": true allows keys it doesn't name.
func matchConformance(want, actual any, at string, problems []string) []string {
	if want == "$any" {
		return problems
	}

	switch want := want.(type) {
	case map[string]any:
		actual, ok := actual.(map[string]any)
		if !ok {
			break
		}

		for _, key := range slices.Sorted(maps.Keys(want)) {
			if key == "$etc" {
				continue
			}

			if value, ok := actual[key]; ok {
				problems = matchConformance(want[key], value, at+"."+key, problems)
			} else {
				problems = append(problems, at+"."+key+" is missing")
			}
		}

		if want["$etc"] != true {
			for _, key := range slices.Sorted(maps.Keys(actual)) {
				if _, ok := want[key]; !ok {
					problems = append(problems, fmt.Sprintf("%s.%s is unexpected: %s", at, key, encode(actual[key])))
				}
			}
		}

		return problems
	case []any:
		actual, ok := actual.([]any)
		if !ok || len(actual) != len(want) {
			break
		}

		for index := range want {
			problems = matchConformance(want[index], actual[index], fmt.Sprintf("%s[%d]", at, index), problems)
		}

		return problems
	case float64:
		if number, ok := actual.(json.Number); ok {
			if value, err := number.Float64(); err == nil && value == want {
				return problems
			}
		}
	default:
		if want == actual {
			return problems
		}
	}

	return append(problems, fmt.Sprintf("%s: got %s, want %s", at, encode(actual), encode(want)))
}

func encode(value any) string {
	text, _ := json.Marshal(value)

	return string(text)
}

// compileContract compiles the contract's types that responses are checked
// against, by name.
func compileContract(t *testing.T, path string) map[string]*jsonschema.Schema {
	t.Helper()

	raw, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}

	document, err := jsonschema.UnmarshalJSON(bytes.NewReader(raw))
	if err != nil {
		t.Fatal(err)
	}

	// Each built-in branch already requires its own `type`. Test that
	// constraint first so the validator doesn't recursively check every
	// descendant against every mismatched branch, even for a valid page.
	definitions := document.(map[string]any)["definitions"].(map[string]any)
	builtIn := definitions["BuiltInSchemaComponent"].(map[string]any)
	branches := builtIn["anyOf"].([]any)
	for index, branch := range branches {
		properties := branch.(map[string]any)["properties"].(map[string]any)
		branches[index] = map[string]any{
			"if":   map[string]any{"properties": map[string]any{"type": properties["type"]}},
			"then": branch,
			"else": false,
		}
	}

	compiler := jsonschema.NewCompiler()
	if err := compiler.AddResource("contract.schema.json", document); err != nil {
		t.Fatal(err)
	}

	types := map[string]*jsonschema.Schema{}

	for _, name := range []string{"MethodResponse", "Panel", "Page", "UploadFile", "UploadTicket", "MultipartUploadTicket", "UploadDestination", "AgentProps", "AgentTask"} {
		if types[name], err = compiler.Compile("contract.schema.json#/definitions/" + name); err != nil {
			t.Fatal(err)
		}
	}

	return types
}

// conforms checks value against the contract's type name.
func conforms(contract map[string]*jsonschema.Schema, name string, value any, at string, problems []string) []string {
	if err := contract[name].Validate(value); err != nil {
		problems = append(problems, fmt.Sprintf("%s doesn't fit %s: %v", at, name, err))
	}

	return problems
}

// conformancePlugin adds a page that shows the panel's currency, as a billing
// module's plugin would.
type conformancePlugin struct {
	currency string
}

var _ filament.Plugin = (*conformancePlugin)(nil)

func newConformancePlugin() *conformancePlugin {
	return &conformancePlugin{currency: "USD"}
}

func (p *conformancePlugin) Currency(currency string) *conformancePlugin {
	p.currency = currency

	return p
}

func (p *conformancePlugin) Register(panel *filament.Panel) {
	panel.Pages(filament.NewPage("revenue").Content(filament.NewSchema(
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			plugin, ok := filament.CurrentPlugin[*conformancePlugin](ctx)
			if !ok {
				return "", errors.New("the panel has no conformance plugin")
			}

			return "Revenue in " + plugin.currency, nil
		}),
	)), filament.NewPage("private").AuthorizeAccess(auth.Allow(false)).Content(filament.NewSchema(
		forms.NewForm("details").Schema(filament.NewSchema(forms.NewTextInput("name"))),
	)))
}

func shopConformancePanel() *filament.Panel {
	return filament.NewPanel("shop").ErrorNotifications(false).Pages(
		filament.NewPage("archive").RegisterNavigation(false),
		filament.NewPage("orders").NavigationGroup("Sales").NavigationParentItem("manage").
			NavigationBadge(func(*filament.Context) (int, error) { return 0, nil }).
			NavigationBadgeColor(filament.ColorWarning).NavigationBadgeTooltip("Outstanding orders"),
		filament.NewPage("returns").NavigationGroup("Sales").NavigationSort(4),
		filament.NewPage("orphan").NavigationGroup("Other").NavigationParentItem("manage"),
	).NavigationItems(
		filament.NewNavigationItem("Help").URL("https://example.org/help").OpenURLInNewTab(true).
			Icon(filament.HeroiconOutlinedQuestionMarkCircle).ExtraAttributes(map[string]string{"data-track": "help"}),
		filament.NewNavigationItem("Manage").Key("manage").Group("Sales").ChildItems(
			filament.NewNavigationItem("Export").URL("/export").Sort(2),
		),
		filament.NewNavigationItem("Support").URL("/support").Group("Sales").Sort(5).Badge("New").BadgeColor(filament.ColorSuccess),
		filament.NewNavigationItem("Hidden").URL("/hidden").Group("Empty").Hidden(true),
	)
}

func navigationConformancePanel() *filament.Panel {
	return filament.NewPanel("navigation").BrandName("Acme").NavigationGroups(
		filament.NewNavigationGroup("Settings").Icon(filament.HeroiconOutlinedCog6Tooth),
		filament.NewNavigationGroup("Content"),
	).Pages(
		filament.NewPage("site-settings").NavigationGroup("Settings").NavigationIcon("heroicon-o-cog-6-tooth").ActiveNavigationIcon("heroicon-s-cog-6-tooth"),
		filament.NewPage("billing").NavigationGroup("Settings").NavigationSort(-2),
		filament.NewPage("reports").NavigationLabel("All reports").NavigationIcon(filament.HeroiconChartBar).NavigationSort(2),
		filament.NewPage("audit").RegisterNavigation(false),
		filament.NewPage("join").RegisterNavigation(false).Content(filament.NewSchema(
			forms.NewForm("invitation").SubmitDirectly(true).Schema(filament.NewSchema(forms.NewTextInput("code").Required(true).MinLength(5))).
				SubmitUsing(func(_ *filament.Context, values map[string]any) error {
					if values["code"] == "expired" {
						return &web.InputError{Fields: validation.Errors{{Field: "code", Messages: []string{"Invitation expired."}}}}
					}

					return nil
				}),
			forms.NewForm("contact").
				Header(func(*filament.Context) (*filament.Schema, error) {
					return filament.Center([]filament.Component{forms.NewTextInput("note").Default("Header").Required(true)}), nil
				}).
				Footer(filament.End([]filament.Component{
					forms.NewTextInput("note").Default("Footer"),
					actions.NewAction("cancel").URL("/navigation"),
				})).
				SuccessNotificationTitle(func(ctx *filament.Context) (string, error) {
					return "Sent " + ctx.String("header.note"), nil
				}).
				FailureNotificationTitle("Could not send.").
				SubmitAction(func(action *actions.Action) *actions.Action {
					return action.Disabled(filament.State("code").IsBlank())
				}).
				SubmitActionLabel("Send").
				Schema(filament.NewSchema(forms.NewTextInput("code").Required(true))),
			forms.NewForm("other").SubmitDirectly(true).SubmitAction(false).Schema(filament.NewSchema(forms.NewTextInput("code").Required(true))).
				Header(filament.End([]filament.Component{actions.NewAction("send").SubmitForm("other")})).
				Footer("Removed").WithoutFooter(),
		)),
		filament.NewSimplePage("welcome").Content(filament.NewSchema(
			schemas.NewCenter().MaxWidth(filament.WidthLarge).Schema(filament.NewSchema(
				forms.NewForm("project").Schema(filament.NewSchema(
					forms.NewTextInput("name").Required(true),
					forms.NewRepeater("tasks").DefaultItems(0).Schema(filament.NewSchema(
						schemas.NewCenter().MaxWidth(filament.When(filament.State("title").IsFilled(), filament.WidthMedium, filament.WidthSmall)).
							Schema(filament.NewSchema(forms.NewTextInput("title"))),
					)),
				)),
			)),
		)),
		filament.NewPage("overview").Title("Overview").Heading("Welcome back").Subheading("Here is what changed.").NavigationSort(1),
		filament.NewPage("help").Subheading("").NavigationIcon(""),
		filament.NewPage("archive").NavigationGroup("Archive").NavigationSort(-5),
		filament.NewPage("posts").NavigationGroup("Content"),
	)
}

func entryWrapperConformancePage() *filament.Page {
	return filament.NewPage("entry-wrapper").Content(filament.NewSchema(
		infolists.NewTextEntry("name").
			Hint("Public").
			HintIcon(filament.HeroiconOutlinedInformationCircle).
			HintIconTooltip("Shown to customers").
			HintColor(filament.ColorSuccess).
			HintAction(actions.NewAction("copy").Action(filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return "Copied", nil }))).
			AfterLabel([]filament.Component{actions.NewAction("details")}).
			SuffixAction(actions.NewAction("inspect").Icon(filament.HeroiconMagnifyingGlass)).
			PrefixActions(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{actions.NewAction("first").Button()}, nil
			}).
			SuffixAction(actions.NewAction("open").Button()).
			PrefixAction(actions.NewAction("second").Trigger(schemas.NewButton().Size(filament.SizeLarge))).
			HelperText(func(ctx *filament.Context) (string, error) {
				return fmt.Sprintf("Length: %d", len(fmt.Sprint(ctx.EntryState()))), nil
			}).
			Action(actions.NewAction("edit").Action(filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return "Edited", nil }))).
			ExtraAttributes(map[string]string{"data-value": "name"}).
			ExtraEntryWrapperAttributes(map[string]string{"data-entry": "name", "class": "one"}).
			MergeExtraEntryWrapperAttributes(map[string]string{"class": "two"}),
		infolists.NewTextEntry("nickname").Placeholder("None").Tooltip("Hidden").EmptyTooltip("No nickname yet"),
		infolists.NewRepeatableEntry("teams").Hint("Teams").HelperText("Every team").Schema([]filament.Component{infolists.NewTextEntry("name")}),
	).Subject(filament.NewMapSubject(map[string]any{"name": "Ada", "teams": []any{map[string]any{"name": "Design"}}})))
}

type fieldSlotPreview struct{ *schemas.Text }

func (*fieldSlotPreview) Methods() map[string]filament.Method {
	return map[string]filament.Method{"peek": filament.NewMethod(func(ctx *filament.Context, _ struct{}) ([]any, error) {
		return []any{ctx.ParentRepeaterItemKey(), ctx.ParentRepeaterItemIndex(), ctx.Get("alias")}, nil
	})}
}

func fieldSlotsConformancePage() *filament.Page {
	logChange := func(name string) func(*filament.Context) error {
		return func(ctx *filament.Context) error {
			old, _ := ctx.Old.(string)
			ctx.Set("log", ctx.String("log")+name+":"+old+":"+ctx.String(name)+";")

			return nil
		}
	}

	return filament.NewPage("field-slots").Content([]filament.Component{recordingConformanceForm("slots",
		forms.NewRepeater("members").Schema([]filament.Component{
			forms.NewTextInput("name").
				FillUsing(func(_ *filament.Context, value any) (string, error) {
					name, _ := value.(string)
					return strings.ToUpper(name), nil
				}).
				AfterStateUpdated(logChange("name")).
				BelowContent(func(ctx *filament.Context) ([]filament.Component, error) {
					return []filament.Component{
						&fieldSlotPreview{schemas.NewText("Name: " + ctx.String("name")).Key("preview")},
						forms.NewTextInput("alias").Default(func(ctx *filament.Context) (string, error) { return ctx.String("name") + "!", nil }).Required(true).Live(true).
							HelperText(func(ctx *filament.Context) (string, error) {
								return ctx.String("name") + "/" + ctx.String("alias"), nil
							}).
							AfterStateUpdated(logChange("alias")),
						actions.NewAction("copy").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) ([]any, error) {
							ctx.Set("alias", ctx.Get("name"))

							return []any{ctx.ItemKey(), ctx.ItemIndex(), ctx.Get("alias")}, nil
						})),
					}, nil
				}),
			forms.NewTextInput("log").Submitted(false),
		}),
		forms.NewTextInput("secret").Hidden(true).
			BelowContent(func(*filament.Context) (string, error) { return "", errors.New("hidden slot evaluated") }).
			AfterLabel([]filament.Component{actions.NewAction("show").Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "Hidden", nil }))}),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": map[string]any{"first": map[string]any{"name": "Ada"}}}, nil
	})})
}

func fieldWrapperConformancePage() *filament.Page {
	return filament.NewPage("field-wrapper").Content([]filament.Component{
		forms.NewForm("wrapper").Schema(filament.NewSchema(
			forms.NewTextInput("name").
				ID(func(ctx *filament.Context) (string, error) { return "name-" + ctx.String("status"), nil }).
				ExtraInputAttributes(map[string]string{"id": "replaced", "aria-describedby": "note"}).
				Hint("Max 20").
				HintIcon(filament.HeroiconOutlinedInformationCircle).
				HintIconTooltip("Shown publicly").
				HintColor(filament.ColorDanger).
				HintAction(actions.NewAction("fill").Button()).
				HintActions(func(*filament.Context) ([]filament.ActionGroupItem, error) {
					return []filament.ActionGroupItem{actions.NewAction("clear")}, nil
				}).
				HiddenLabel(true).
				Autofocus(true).
				Required(true).
				MarkAsRequired(false).
				ExtraAttributes(map[string]string{"data-replaced": "yes"}).
				ExtraAttributes(map[string]string{"class": "one"}).
				MergeExtraAttributes(map[string]string{"class": "two", "data-on": ""}).
				ExtraFieldWrapperAttributes(map[string]string{"data-wrapper": "name"}).
				AboveLabel("Above").
				BelowContent(filament.Between([]filament.Component{schemas.NewText("Below"), schemas.NewText("More"), actions.NewAction("suggest")})).
				AfterLabel("Removed").
				WithoutAfterLabel().
				BelowErrorMessage(func(ctx *filament.Context) (string, error) {
					return "Status: " + ctx.String("status"), nil
				}),
			forms.NewTextInput("status").Default("draft").InlineLabel(false).
				PrefixAction(actions.NewAction("inspect").Icon(filament.HeroiconOutlinedInformationCircle)).
				PrefixActions(func(ctx *filament.Context) ([]filament.ActionGroupItem, error) {
					return []filament.ActionGroupItem{actions.NewAction("check").Label("Check " + ctx.String("status")).Icon(filament.HeroiconCheckCircle)}, nil
				}).InlinePrefix(true).
				SuffixAction(actions.NewAction("reset").Icon(filament.HeroiconArrowPath).Action(filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return "Reset", nil }))),
			forms.NewSelect("category").ID("choice").
				SuffixActions([]filament.ActionGroupItem{actions.NewAction("add").Icon(filament.HeroiconPlus)}).
				SuffixAction(actions.NewActionGroup("options").Actions([]filament.Component{actions.NewAction("manage")})),
		).InlineLabel(true)),
		schemas.NewSection("Details").ID("details").ExtraAttributes(map[string]string{"data-section": "details"}).
			AboveContent([]filament.Component{actions.NewAction("expand"), actions.NewActionGroup("tools").Button().Actions([]filament.Component{actions.NewAction("export")})}).
			Footer([]filament.Component{actions.NewAction("save")}).Schema([]filament.Component{
			schemas.NewText("Note").ID("note").ExtraAttributes(map[string]string{"data-text": "note"}),
			schemas.NewUnorderedList([]string{"Terms"}).ID("removed").WithoutID().ExtraAttributes(map[string]string{"data-list": "terms"}),
		}),
	})
}

func fieldBasesConformancePage() *filament.Page {
	return filament.NewPage("field-bases").Content([]filament.Component{recordingConformanceForm("bases",
		forms.NewTextInput("title").
			Live(true).
			ExtraInputAttributes(map[string]string{"data-kind": "title", "class": "one"}).
			MergeExtraInputAttributes(map[string]string{"class": "two", "spellcheck": "false"}).
			AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("first", "first:"+ctx.String("title"))

				return nil
			}).
			AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("second", "second:"+ctx.String("title"))

				return nil
			}),
		forms.NewTextInput("first"),
		forms.NewTextInput("second"),
		forms.NewTextInput("code").
			ExtraInputAttributes(map[string]string{"data-replaced": "yes"}).
			ExtraInputAttributes(map[string]string{"inputmode": "numeric"}).
			Rules([]validation.Rule{rule.Min(3)}).
			Rules([]validation.Rule{rule.Max(5)}),
	)})
}
