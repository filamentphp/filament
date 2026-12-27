package filament_test

import (
	"errors"
	"fmt"
	"strings"
	"testing"
	"time"

	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestPollingRejectsInvalidFixedDurationsAtStartup(t *testing.T) {
	for _, interval := range []time.Duration{0, -time.Second, time.Microsecond, time.Millisecond + time.Nanosecond, 2147483648 * time.Millisecond} {
		err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{
			schemas.NewText("Revenue").Key("total").Poll(interval),
		})))
		if err == nil || !strings.Contains(err.Error(), "whole milliseconds between 1 and 2147483647") {
			t.Errorf("interval %v: got %v, want an invalid interval error", interval, err)
		}
	}
}

func TestPollingRequiresAKeyedReadOnlySubtreeBeforeEvaluatingCallbacks(t *testing.T) {
	interval := func(*filament.Context) (time.Duration, error) { panic("evaluated before validation") }
	editor := &uploadEditor{policy: documents()}
	editor.ComponentBase = filament.NewComponentBase(editor)
	editor.Key("upload")

	for _, component := range []filament.Component{
		schemas.NewText("Missing key").Poll(interval),
		schemas.NewText("Blank key").Key(" ").Poll(interval),
		&pollingWriteText{schemas.NewText("Writer").Key("writer").Poll(interval)},
		schemas.NewSection("Form").Key("summary").Poll(interval).Schema([]filament.Component{forms.NewForm("draft")}),
		schemas.NewSection("Fields").Key("summary").Poll(interval).Schema([]filament.Component{forms.NewTextInput("name")}),
		schemas.NewSection("Actions").Key("summary").Poll(interval).Slot("footer", []filament.Component{actions.NewAction("publish")}),
		infolists.NewRepeatableEntry("projects").Poll(interval).Schema([]filament.Component{editor}),
		schemas.NewText("Modal owner").Key("summary").Poll(interval).Surface("details", schemas.NewModal()),
		forms.NewForm("draft").SubmitDirectly(true).Schema([]filament.Component{schemas.NewText("Summary").Key("summary").Poll(interval)}),
	} {
		err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{component})))
		if err == nil || !strings.Contains(err.Error(), "polling requires a keyed, read-only component") {
			t.Errorf("component %T: got %v, want an invalid polling target error", component, err)
		}
	}
}

func TestPollingOptionalDurationStopsWithoutRemovingCurrentContent(t *testing.T) {
	interval := new(250 * time.Millisecond)
	visible := true
	total := schemas.NewText("Revenue").Key("total").Poll(func(*filament.Context) (*time.Duration, error) {
		return interval, nil
	}).Visible(func(*filament.Context) (bool, error) { return visible, nil })
	client := newPage(t, total)
	read := call("total", "filament:refresh", nil, nil)
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.pollingInterval", 250)
	client.PostJSON(editPage, read).AssertOK().AssertJSONPath("result.pollingInterval", 250)
	interval = nil
	client.PostJSON(editPage, read).AssertOK().AssertJSONPath("result.props.content", "Revenue").AssertJSONMissingPath("result.pollingInterval")
	visible = false
	client.PostJSON(editPage, read).AssertNotFound()
}

func TestPollingSettersReplaceTheWholeIntervalAndRemoval(t *testing.T) {
	callback := func(*filament.Context) (time.Duration, error) { return 123 * time.Millisecond, nil }
	optional := func(*filament.Context) (*time.Duration, error) { return nil, nil }
	client := newPage(t,
		schemas.NewText("Fixed").Key("fixed").Poll(callback).Poll(2147483647*time.Millisecond),
		schemas.NewText("Callback").Key("callback").Poll(time.Second).Poll(callback),
		schemas.NewText("Removed").Key("removed").Poll(optional).WithoutPolling(),
		schemas.NewText("Restored").Key("restored").Poll(callback).WithoutPolling().Poll(time.Millisecond),
		schemas.NewText("Off").Poll(callback).WithoutPolling(),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.pollingInterval", 2147483647).
		AssertProp("page.schema.1.pollingInterval", 123).
		AssertProp("page.schema.3.pollingInterval", 1)
	client.PostJSON(editPage, call("removed", "filament:refresh", nil, nil)).AssertNotFound()
}

func TestPollingRechecksDynamicSubtreesBeforeEvaluatingTheInterval(t *testing.T) {
	writable, evaluations := false, 0
	section := schemas.NewSection("Summary").Key("summary").Poll(func(*filament.Context) (time.Duration, error) {
		evaluations++

		return time.Second, nil
	}).Schema(func(*filament.Context) ([]filament.Component, error) {
		if writable {
			return []filament.Component{forms.NewTextInput("name")}, nil
		}

		return []filament.Component{schemas.NewText("Revenue")}, nil
	})
	client := newPage(t, section)
	client.Get(editPage).AssertOK()
	writable, evaluations = true, 0
	client.PostJSON(editPage, call("summary", "filament:refresh", nil, nil)).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "polling requires a keyed, read-only component")
	})
	if evaluations != 0 {
		t.Fatalf("got %d interval evaluations, want none for an invalid subtree", evaluations)
	}
}

func TestPollingValidatesCallbackDurationsAndPropagatesFailures(t *testing.T) {
	interval := time.Second
	var failure error
	client := newPage(t, schemas.NewText("Revenue").Key("total").Poll(func(*filament.Context) (time.Duration, error) {
		return interval, failure
	}))
	interval = 0
	client.PostJSON(editPage, call("total", "filament:refresh", nil, nil)).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "whole milliseconds between 1 and 2147483647")
	})
	failure = errors.New("temporarily unavailable")
	client.PostJSON(editPage, call("total", "filament:refresh", nil, nil)).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return errors.Is(err, failure)
	})
}

func TestPollingRejectsIndividualDisplayItemsAtStartupAndAtRuntime(t *testing.T) {
	child := schemas.NewText("Revenue").Key("total").Hidden(true).Poll(func(*filament.Context) (*time.Duration, error) {
		panic("evaluated before validation")
	})
	entry := infolists.NewRepeatableEntry("projects").Key("projects").State([]struct{}{{}}).Poll(time.Second).
		Schema([]filament.Component{child})
	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{entry})))
	if err == nil || !strings.Contains(err.Error(), "poll the display collection instead of an individual display item") {
		t.Fatalf("got %v, want an error about polling individual display items", err)
	}

	entry.Schema(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{child}, nil
	})
	client := newPage(t, entry)
	for _, response := range []*webtest.Response{
		client.Get(editPage),
		client.PostJSON(editPage, call("projects", "filament:refresh", nil, nil)),
	} {
		response.AssertInternalServerError().AssertErrorWhere(func(err error) bool {
			return strings.Contains(err.Error(), "poll the display collection instead of an individual display item")
		})
	}
}

func TestPollingRefreshesTheEnclosingDisplayCollectionWithRemovedItemPolling(t *testing.T) {
	child := schemas.NewText("Revenue").Key("total").Poll(time.Second).WithoutPolling()
	entry := infolists.NewRepeatableEntry("projects").Key("projects").State([]struct{}{{}}).Poll(time.Second).
		Schema([]filament.Component{child})
	client := newPage(t, entry)
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.pollingInterval", 1000)
	client.PostJSON(editPage, call("projects", "filament:refresh", nil, nil)).AssertOK().
		AssertJSONPath("result.pollingInterval", 1000).AssertJSONPath("result.schema.0.schema.0.props.content", "Revenue").
		AssertJSONMissingPath("result.schema.0.schema.0.pollingInterval")
}

func TestPollingAndRealtimeRejectUploadOwnersInDynamicDisplayItems(t *testing.T) {
	for _, refresh := range []string{"polling", "realtime", "removed"} {
		for _, depth := range []int{0, 1, 2} {
			t.Run(fmt.Sprintf("%s/depth-%d", refresh, depth), func(t *testing.T) {
				writable := false
				projection := newDirectory("").Key("summary").Schema(func(*filament.Context) ([]filament.Component, error) {
					if !writable {
						return []filament.Component{schemas.NewText("Revenue")}, nil
					}
					editor := &uploadEditor{policy: documents()}
					editor.ComponentBase = filament.NewComponentBase(editor)

					return []filament.Component{editor.Key("upload")}, nil
				})
				if depth == 2 {
					inner := projection
					projection = newDirectory("").Schema(func(*filament.Context) ([]filament.Component, error) {
						return []filament.Component{inner}, nil
					})
				}
				var component filament.Component = projection
				settings := &projection.ComponentBase
				if depth > 0 {
					section := schemas.NewSection("Summary").Key("summary").Schema([]filament.Component{projection})
					component = section
					switch refresh {
					case "polling":
						section.Poll(time.Second)
					case "realtime":
						section.Realtime(func(*filament.Context) (bool, error) { return false, nil })
					case "removed":
						section.Poll(time.Second).WithoutPolling().Realtime(true).Realtime(false)
					}
				} else {
					switch refresh {
					case "polling":
						settings.Poll(time.Second)
					case "realtime":
						settings.Realtime(func(*filament.Context) (bool, error) { return false, nil })
					case "removed":
						settings.Poll(time.Second).WithoutPolling().Realtime(true).Realtime(false)
					}
				}
				client := newPage(t, component)
				client.Get(editPage).AssertOK()
				writable = true
				if refresh == "removed" {
					client.Get(editPage).AssertOK()

					return
				}
				client.Get(editPage).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
					return strings.Contains(err.Error(), "read-only display items")
				})
				if refresh == "polling" {
					client.PostJSON(editPage, call("summary", "filament:refresh", nil, nil)).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
						return strings.Contains(err.Error(), "read-only display items")
					})
				}
			})
		}
	}
}

func TestPollingKeepsIntervalsForExpressionHiddenTargetsAndAncestors(t *testing.T) {
	interval := func(*filament.Context) (time.Duration, error) { return time.Second, nil }
	serverHiddenInterval := func(*filament.Context) (time.Duration, error) {
		panic("evaluated for server-hidden content")
	}
	client := newPage(t,
		forms.NewForm("filters").Schema([]filament.Component{
			forms.NewCheckbox("show").Default(false),
			schemas.NewText("Own expression").Key("own").Hidden(filament.State("show").Is(false)).Poll(interval),
			schemas.NewSection("Hidden ancestor").Hidden(filament.State("show").Is(false)).Schema([]filament.Component{
				schemas.NewText("Inherited expression").Key("inherited").Poll(interval),
			}),
			schemas.NewText("Server hidden").Key("server").Hidden(true).Poll(serverHiddenInterval),
			schemas.NewSection("Server ancestor").Hidden(func(*filament.Context) (bool, error) { return true, nil }).Schema([]filament.Component{
				schemas.NewText("Inherited server visibility").Key("serverChild").Poll(serverHiddenInterval),
			}),
		}),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.pollingInterval", 1000).
		AssertProp("page.schema.0.schema.2.schema.0.pollingInterval", 1000).
		AssertProp("page.schema.0.schema.3.hidden", true).
		AssertProp("page.schema.0.schema.4.hidden", true)
}

func TestPollingRejectsDynamicTargetsInDirectSubmitFormsBeforeVisibilityAndCallbacks(t *testing.T) {
	for _, hidden := range []bool{false, true} {
		t.Run(fmt.Sprintf("hidden-%t", hidden), func(t *testing.T) {
			client := newPage(t, forms.NewForm("draft").SubmitDirectly(true).Schema([]filament.Component{
				schemas.NewSection("Summary").Schema(func(*filament.Context) ([]filament.Component, error) {
					return []filament.Component{schemas.NewText("Revenue").Key("total").Hidden(hidden).
						Poll(func(*filament.Context) (time.Duration, error) { panic("evaluated before validation") })}, nil
				}),
			}))
			client.Get(editPage).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
				return strings.Contains(err.Error(), "polling")
			})
			client.WithHeader("X-Filament-Form", "draft").PostJSON(editPage, map[string]any{}).
				AssertInternalServerError().AssertErrorWhere(func(err error) bool {
				return strings.Contains(err.Error(), "polling")
			})
		})
	}
}

type pollingWriteText struct{ *schemas.Text }

func (*pollingWriteText) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"write": filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) { return "written", nil }),
	}
}
