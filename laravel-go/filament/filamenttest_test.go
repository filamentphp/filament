package filament_test

import (
	"errors"
	"fmt"
	"runtime"
	"strings"
	"sync"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestPageHelpersSendChangesOnceAndMergePartialLiveUpdates(t *testing.T) {
	var submitted map[string]any
	var changes []any
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("name").Default("First").AfterStateUpdated(func(ctx *filament.Context) error {
			changes = append(changes, ctx.Old)

			return nil
		}),
		forms.NewTextInput("country").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"city"}).AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("city", ctx.Request().URL.Query().Get("city"))

			return nil
		}),
		schemas.NewSection("Address").Schema([]filament.Component{
			forms.NewTextInput("city").Label(func(ctx *filament.Context) (string, error) {
				return "City in " + ctx.State.String("country"), nil
			}),
		}),
	}))
	page := filamenttest.Page(t, client, editPage+"?city=Paris").AssertOK().
		FillForm(func(state map[string]any) map[string]any {
			return map[string]any{"name": state["name"].(string) + " II"}
		}).
		AssertSchemaComponentStateSet("name", "First II").
		FillForm(map[string]any{"name": "Third"}).
		FillForm(map[string]any{"country": "Germany"}).
		AssertFormFieldExists("city", func(props map[string]any) bool { return props["label"] == "City in Germany" }).
		FillForm(map[string]any{"country": "France"}).
		AssertSchemaStateSet(map[string]any{"city": "Paris", "name": "Third"}).
		AssertFormFieldExists("city", func(props map[string]any) bool { return props["label"] == "City in France" })
	page.Response.AssertJSONMissingPath("schema").AssertJSONCount("nodes", 1)
	page.FillForm(map[string]any{"name": "Temporary"}).FillForm(map[string]any{"name": "Third"}).SubmitForm().AssertHasNoFormErrors()
	assertJSONEqual(t, changes, []string{"First"})
	assertJSONEqual(t, submitted, map[string]any{"name": "Third", "city": "Paris", "country": "France"})
}

func TestPageHelpersForgetRemovedItemDescendants(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("tasks").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
	}))
	filamenttest.Page(t, client, editPage).AddRepeaterItem("tasks").FillForm(map[string]any{"tasks.0.name": "Draft"}).
		RemoveRepeaterItem("tasks", 0).AssertSchemaStateSet(func(state map[string]any) map[string]any {
		assertJSONEqual(t, state, map[string]any{"tasks": []string{}})

		return nil
	})
}

func TestPageHelpersFollowExpressionsAndKeyedEntriesWithoutARequest(t *testing.T) {
	active := filament.State("mode").IsIn("on", "auto")
	client := newPage(t,
		infolists.NewTextEntry("owner").Key("assigned").State("Jane"),
		forms.NewForm("form").Schema([]filament.Component{
			forms.NewTextInput("mode").Default("off"),
			forms.NewTextInput("title").Disabled(active.Not()).Label(filament.Switch(filament.State("mode"), "Title", filament.Case("on", "Public title"))),
			infolists.NewTextEntry("status").Key("summary").State(filament.When(active, "Ready", "")).Default("Draft"),
			schemas.NewSection("Details").Key("details").Visible(active).Schema([]filament.Component{forms.NewTextInput("notes"), forms.NewTextInput("secret").Hidden(true)}),
			schemas.NewSection("Brief").StatePath("brief").Schema([]filament.Component{forms.NewTextInput("outline").Hidden(true)}),
		}),
	)
	page := filamenttest.Page(t, client, editPage)
	initial := page.Response
	page.AssertSchemaComponentStateSet("assigned", "Jane").
		AssertSchemaComponentExists("summary").
		AssertSchemaComponentStateSet("summary", "Draft").
		AssertSchemaComponentHidden("details").
		AssertFormFieldHidden("notes").
		AssertFormFieldHidden("secret").
		AssertFormFieldHidden("brief.outline").
		AssertFormFieldDoesNotExist("notes.outline").
		AssertFormFieldDisabled("title").
		FillForm(map[string]any{"mode": "on"}).
		AssertFormFieldEnabled("title").
		AssertFormFieldExists("title", func(props map[string]any) bool { return props["label"] == "Public title" }).
		AssertSchemaComponentVisible("details").
		AssertFormFieldVisible("notes").
		AssertSchemaComponentStateSet("summary", "Ready").
		AssertSchemaComponentDoesNotExist("missing").
		AssertFormFieldDoesNotExist("summary")
	if page.Response != initial {
		t.Fatal("a local expression triggered a request")
	}
}

func TestPageHelpersRejectProtectedFieldsAndRespectRepeaterLimits(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("secret").Hidden(true),
		forms.NewTextInput("owner").Disabled(true),
		forms.NewTextInput("reference").ReadOnly(true),
		forms.NewRepeater("tasks").DefaultItems(0).MaxItems(1).Deletable(false).Schema([]filament.Component{forms.NewTextInput("name")}),
	}))
	filamenttest.Page(t, client, editPage).AssertFormFieldReadOnly("reference").AssertFormFieldHidden("secret").AddRepeaterItem("tasks").
		AssertFormFieldExists("tasks.0.name").AssertFormFieldDoesNotExist("tasks.1.name")
	for name, attempt := range map[string]func(*filamenttest.TestPage){
		"secret":    func(page *filamenttest.TestPage) { page.FillForm(map[string]any{"secret": "changed"}) },
		"owner":     func(page *filamenttest.TestPage) { page.FillForm(map[string]any{"owner": "changed"}) },
		"reference": func(page *filamenttest.TestPage) { page.FillForm(map[string]any{"reference": "changed"}) },
		"add":       func(page *filamenttest.TestPage) { page.AddRepeaterItem("tasks") },
		"delete":    func(page *filamenttest.TestPage) { page.RemoveRepeaterItem("tasks", 0) },
	} {
		t.Run(name, func(t *testing.T) {
			failing := &stopping{TB: t}
			var wg sync.WaitGroup
			wg.Go(func() { attempt(filamenttest.Page(failing, client, editPage).AddRepeaterItem("tasks")) })
			wg.Wait()
			if len(failing.failures) != 1 || !strings.Contains(failing.failures[0], name) {
				t.Fatalf("got failures %q, want one rejection for %q", failing.failures, name)
			}
		})
	}
}

// stopping records a failed check and stops its goroutine, as testing.T does.
type stopping struct {
	testing.TB
	failures []string
}

func (s *stopping) Fatalf(format string, values ...any) {
	s.failures = append(s.failures, fmt.Sprintf(format, values...))
	runtime.Goexit()
}

func TestPageHelpersKeepValidationResultsSeparateAndCheckExactMessages(t *testing.T) {
	client := newPage(t,
		forms.NewForm("first").Schema([]filament.Component{forms.NewTextInput("name").Required(true)}),
		forms.NewForm("second").Schema([]filament.Component{forms.NewTextInput("name").Default("Draft")}),
	)
	filamenttest.Page(t, client, editPage).Form("first").SubmitForm().AssertHasFormErrors().
		AssertHasFormErrors(map[string]string{"name": "The name field is required."}).
		Form("second").AssertSchemaComponentStateSet("name", "Draft").SubmitForm().AssertHasNoFormErrors().
		Form("first").AssertHasFormErrors("name")
}

func TestPageHelpersLeaveRequestLimitsToTheServerAndStopAfterAFailure(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{forms.NewTextInput("name"), forms.NewTextInput("code").Live(true)}))
	filamenttest.Page(t, client, editPage).FillForm(map[string]any{"name": strings.Repeat("a", 525000)}).SubmitForm().Response.AssertStatus(413)

	failing := &stopping{TB: t}
	var wg sync.WaitGroup
	wg.Go(func() {
		page := filamenttest.Page(failing, client, editPage).FillForm(map[string]any{"code": strings.Repeat("a", 525000), "name": "Ada"})
		page.Response.AssertStatus(413)
		page.AssertSchemaComponentStateSet("name", "Ada")
	})
	wg.Wait()
	if len(failing.failures) != 1 || !strings.Contains(failing.failures[0], "HTTP 413") {
		t.Fatalf("got failures %q, want one stop after HTTP 413", failing.failures)
	}
}

func TestPageHelpersFailAtAServerErrorWithItsMessage(t *testing.T) {
	for name, direct := range map[string]bool{"method": false, "direct": true} {
		t.Run(name, func(t *testing.T) {
			client := newPage(t, forms.NewForm("profile").SubmitDirectly(direct).Schema([]filament.Component{forms.NewTextInput("name")}).
				SubmitUsing(func(*filament.Context, map[string]any) error { return errors.New("the mail server is offline") }))
			failing := &stopping{TB: t}
			var wg sync.WaitGroup
			wg.Go(func() {
				filamenttest.Page(failing, client, editPage).FillForm(map[string]any{"name": "Ada"}).SubmitForm()
				failing.failures = append(failing.failures, "continued after the failed request")
			})
			wg.Wait()
			want := []string{"the request failed with HTTP 500: the mail server is offline"}
			if diff := gocmp.Diff(want, failing.failures); diff != "" {
				t.Fatalf("failures (-want +got):\n%s", diff)
			}
		})
	}
}

func TestPageHelpersLeaveHookLimitsToTheServer(t *testing.T) {
	var fields []filament.Component
	values := map[string]any{}
	for index := range filament.MaxHookedChanges + 1 {
		name := fmt.Sprintf("name%d", index)
		fields = append(fields, forms.NewTextInput(name).AfterStateUpdated(func(*filament.Context) error { return nil }))
		values[name] = "Edited"
	}
	client := newPage(t, forms.NewForm("form").Schema(fields))
	filamenttest.Page(t, client, editPage).FillForm(values).SubmitForm().Response.AssertUnprocessable().AssertJSONPath("errors.updated.0", "Too many fields changed at once.")
}
