package filament_test

import (
	"strings"
	"testing"

	"go.laravel.com/auth"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestTimelineInheritsDisabledExpressionsWithoutBlockingReads(t *testing.T) {
	timeline := schemas.NewTimeline().Sources([]filament.TimelineSource{conformanceTimelineSource("updates")}).
		Disabled(filament.State("status").Is("closed"))
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("status").Default("locked"),
		schemas.NewSection("Events").Disabled(filament.State("status").Is("locked")).Schema([]filament.Component{timeline}),
	}))

	const node = "page.schema.0.schema.1.schema.0"
	client.Get(editPage).AssertOK().AssertProp(node+".props.disabled", true).
		AssertProp(node+".expressions.disabled.any.0.eq.1.value", "locked").
		AssertProp(node+".expressions.disabled.any.1.eq.1.value", "closed")

	state := map[string]any{"status": "locked"}
	client.PostJSON(methodsURL, call("form.timeline", "getTimeline", nil, state)).AssertOK().
		AssertJSONPath("result.sources.0.key", "updates").AssertJSONMissingPath("result.disabled")
	client.PostJSON(methodsURL, call("form.timeline", "updates:post", nil, state)).AssertForbidden()
}

func TestTimelineRejectsAmbiguousSourceKeysAtStartup(t *testing.T) {
	for _, key := range []string{"", "  ", "other:updates", "updates"} {
		timeline := schemas.NewTimeline().Sources([]filament.TimelineSource{
			conformanceTimelineSource("updates"), conformanceTimelineSource(key),
		})
		page := filament.NewPage("edit").Content([]filament.Component{timeline})
		err := startupError(filament.NewPanel("admin").Pages(page))
		if err == nil || !strings.Contains(err.Error(), "unique, nonempty keys without colons") {
			t.Fatalf("got error %v, want a source key error for %q", err, key)
		}
	}
}

func TestTimelineRejectsChildSchemas(t *testing.T) {
	defer func() {
		if recovered := recover(); recovered != "filament: timeline cannot contain a schema" {
			t.Fatalf("got panic %v, want leaf schema rejection", recovered)
		}
	}()
	timeline := schemas.NewTimeline().Schema([]filament.Component{schemas.NewText("Child")})
	if err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{timeline}))); err != nil {
		t.Fatalf("got startup error %v, want leaf schema rejection", err)
	}
}

type alertsSource struct{}

var _ filament.TimelineSource = alertsSource{}

func (alertsSource) Key() string { return "alerts" }

func (alertsSource) Type() string { return "alert" }

func (alertsSource) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"post": filament.NewMethod(func(*filament.Context, struct{}) (string, error) {
			return "", auth.Deny("Not allowed.")
		}),
	}
}

func (alertsSource) Page(*filament.Context, *string, *string) (*filament.TimelinePage, error) {
	return &filament.TimelinePage{}, nil
}

func TestTimelineRoutesOnlyTheCurrentSourcesAtItsOverriddenKey(t *testing.T) {
	client := newPage(t, schemas.NewTimeline().Key("events").
		Sources([]filament.TimelineSource{conformanceTimelineSource("previous")}).
		Sources([]filament.TimelineSource{alertsSource{}, conformanceTimelineSource("updates")}))

	client.PostJSON(methodsURL, call("events", "getTimeline", nil, nil)).AssertOK().
		AssertJSONPath("result.sources.0", map[string]any{
			"key": "alerts", "type": "alert", "props": map[string]any{}, "entries": []any{}, "nextCursor": nil,
		}).AssertJSONPath("result.sources.1.type", "text")
	client.PostJSON(methodsURL, call("events", "alerts:post", nil, nil)).AssertForbidden()
	client.PostJSON(methodsURL, call("events", "updates:post", nil, nil)).AssertOK().AssertJSONPath("result", "updates")
	client.PostJSON(methodsURL, call("events", "previous:post", nil, nil)).AssertNotFound()
	client.PostJSON(methodsURL, call("timeline", "getTimeline", nil, nil)).AssertNotFound()
	client.PostJSON(methodsURL, call("events", "getTimeline", map[string]any{"focus": map[string]any{"id": "1"}}, nil)).AssertStatus(422)
}
