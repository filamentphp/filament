package filament_test

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"strings"
	"testing"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/validation"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestPollingBatchesRejectMalformedAndUnboundedKeysBeforeRendering(t *testing.T) {
	reads := 0
	client := newRawInputPage(t, schemas.NewText(func(*filament.Context) (string, error) {
		reads++

		return "Revenue", nil
	}).Key("total").Poll(time.Second))
	tooMany := []any{"total"}
	for index := range 50 {
		tooMany = append(tooMany, fmt.Sprintf("item%d", index))
	}

	for _, test := range []struct {
		name       string
		components any
	}{
		{"null", nil},
		{"boolean", true},
		{"string", "total"},
		{"object", map[string]any{"0": "total"}},
		{"empty list", []any{}},
		{"null key", []any{"total", nil}},
		{"number key", []any{"total", 1}},
		{"empty key", []any{"total", ""}},
		{"blank key", []any{"total", " \t\n"}},
		{"1025 byte key", []any{"total", strings.Repeat("x", 1025)}},
		{"multibyte key beyond byte limit", []any{"total", strings.Repeat("é", 513)}},
		{"51 keys", tooMany},
	} {
		t.Run(test.name, func(t *testing.T) {
			client.PostJSON(editPage, call("total", "filament:refresh", map[string]any{"components": test.components}, nil)).
				AssertUnprocessable()
			if reads != 0 {
				t.Fatalf("got %d reads, want none for an invalid batch", reads)
			}
		})
	}
}

func TestPollingBatchesAcceptOneToFiftyTargetsAndExactly1024ByteKeys(t *testing.T) {
	key := strings.Repeat("é", 512)
	client := newRawInputPage(t, schemas.NewText("Revenue").Key(key).Poll(time.Second))
	for _, count := range []int{1, 50} {
		components := []any{key}
		for index := 1; index < count; index++ {
			components = append(components, fmt.Sprintf("missing%d", index))
		}
		response := client.PostJSON(editPage, call(key, "filament:refresh", map[string]any{"components": components}, nil)).
			AssertOK().AssertJSONPath("result.0.status", 200).AssertJSONPath("result.0.component", key)
		results := response.JSON[struct {
			Result []any `json:"result"`
		}]().Result
		if len(results) != count {
			t.Fatalf("got %d results, want %d", len(results), count)
		}
		if count == 50 {
			response.AssertJSONPath("result.49.status", 404).AssertJSONPath("result.49.result", nil)
		}
	}
}

func TestPollingBatchesHandleAMissingAnchorWithoutLeavingTheSelectedTree(t *testing.T) {
	client := newPage(t, schemas.NewText("Revenue").Key("total").Poll(time.Second))
	client.PostJSON(editPage, call("missing", "filament:refresh", map[string]any{
		"components": []any{"missing", "total"},
	}, nil)).AssertOK().AssertJSONPath("result.0.status", 404).AssertJSONPath("result.0.result", nil).
		AssertJSONPath("result.1.status", 200)
}

func TestPollingBatchesDoNotEscapeDirectSubmitFormsOrAnExplicitFormSelector(t *testing.T) {
	client := newPage(t,
		forms.NewForm("direct").SubmitDirectly(true).Schema([]filament.Component{forms.NewTextInput("title")}),
		schemas.NewText("Revenue").Key("total").Poll(time.Second),
	)
	for _, component := range []string{"direct", "direct.missing"} {
		client.PostJSON(editPage, call(component, "filament:refresh", map[string]any{
			"components": []any{component, "total"},
		}, nil)).AssertNotFound()
	}
	request := call("missing", "filament:refresh", map[string]any{"components": []any{"missing", "total"}}, nil)
	request["form"] = "missing"
	client.PostJSON(editPage, request).AssertNotFound()
}

func TestPollingBatchesUseNativeErrorResponsesWithoutLeakingDetails(t *testing.T) {
	failure := errors.New("private service credentials")
	client := newPage(t,
		schemas.NewText("Revenue").Key("total").Poll(time.Second),
		schemas.NewText(func(*filament.Context) (string, error) {
			return "", fmt.Errorf("private context: %w", auth.DenyWithStatus(http.StatusUnavailableForLegalReasons))
		}).Key("denied").Poll(time.Second),
		schemas.NewText(func(*filament.Context) (string, error) {
			return "", &web.InputError{Fields: validation.Errors{{Field: "secret", Messages: []string{"private validation detail"}}}}
		}).Key("invalid").Poll(time.Second),
		schemas.NewText(func(*filament.Context) (string, error) {
			return "", web.Errorf(http.StatusServiceUnavailable, "private outage: %w", failure)
		}).Key("unavailable").Poll(time.Second),
		schemas.NewText(func(*filament.Context) (string, error) { panic(failure) }).Key("panic").Poll(time.Second),
		schemas.NewText(func(*filament.Context) (string, error) {
			return "", fmt.Errorf("private redirect: %w", pollingRedirect{})
		}).Key("redirect").Poll(time.Second),
		schemas.NewText("Orders").Key("orders").Poll(time.Second),
	)
	response := client.PostJSON(editPage, call("total", "filament:refresh", map[string]any{
		"components": []any{"total", "denied", "invalid", "unavailable", "panic", "redirect", "orders"},
	}, nil)).AssertOK().AssertJSONPath("result.0.status", 200).AssertJSONPath("result.6.status", 200)
	for index, status := range []int{451, 422, 503, 500, 307} {
		response.AssertJSONPath(fmt.Sprintf("result.%d.status", index+1), status).
			AssertJSONPath(fmt.Sprintf("result.%d.result", index+1), nil)
	}
	results := response.JSON[struct {
		Result []map[string]any `json:"result"`
	}]().Result
	for _, result := range results {
		assertKeys(t, result, "component", "status", "result")
	}
	if len(response.Reported) != 3 {
		t.Fatalf("got %d reported failures, want the outage, panic and native responder failure", len(response.Reported))
	}
}

type pollingRedirect struct{}

func (pollingRedirect) Error() string { return "private redirect detail" }

func (pollingRedirect) Respond(*web.Request) *web.Response {
	return web.Redirect("/private-destination").Then(func(_ *web.Request, response *web.Response) error {
		response.Status = http.StatusTemporaryRedirect

		return nil
	})
}

func TestPollingBatchesStopStartingTargetsAfterRequestCancellation(t *testing.T) {
	var cancel context.CancelFunc
	laterReads := 0
	client := newPage(t,
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			// Laravel cancels the request's context asynchronously.
			cancel()
			<-ctx.Done()

			return "", ctx.Err()
		}).Key("first").Poll(time.Second),
		schemas.NewText(func(*filament.Context) (string, error) {
			laterReads++

			return "Orders", nil
		}).Key("later").Poll(time.Second),
	).WithContext(func(ctx context.Context) context.Context {
		ctx, cancel = context.WithCancel(ctx)

		return ctx
	})
	client.PostJSON(editPage, call("first", "filament:refresh", map[string]any{
		"components": []any{"first", "later"},
	}, nil)).AssertStatus(499).AssertNothingReported()
	if laterReads != 0 {
		t.Fatalf("started %d later reads after request cancellation", laterReads)
	}
}

func TestPollingBatchesResolveTheDraftOnceAndIsolateReadCallbacks(t *testing.T) {
	resolutions, intervals, hooks, saves, methods := 0, 0, 0, 0, 0
	first := &pollingReadText{methods: &methods}
	first.Text = schemas.NewText(func(ctx *filament.Context) (string, error) {
		ctx.Set("title", "discarded")

		return ctx.String("title"), nil
	}).Key("first").Poll(func(ctx *filament.Context) (time.Duration, error) {
		intervals++
		ctx.Set("title", "discarded interval")

		return time.Second, nil
	})
	client := newPage(t, forms.NewForm("form").
		SubmitUsing(func(*filament.Context, map[string]any) error { saves++; return nil }).
		Schema([]filament.Component{
			forms.NewTextInput("title").AfterStateUpdated(func(*filament.Context) error { hooks++; return nil }),
			newConformanceNode("writer", "writer", map[string]filament.Method{
				"write": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
					methods++
					ctx.Set("title", "written")

					return "written", nil
				}),
			}),
			schemas.NewSection("Summary").Schema(func(*filament.Context) ([]filament.Component, error) {
				resolutions++

				return []filament.Component{
					first,
					schemas.NewText(func(ctx *filament.Context) (string, error) { return ctx.String("title"), nil }).Key("second").Poll(time.Second),
				}, nil
			}),
		}))
	client.PostJSON(editPage, call("form.first", "filament:refresh", nil, map[string]any{"title": "Draft"})).AssertOK()
	singleResolutions := resolutions
	resolutions, intervals = 0, 0

	request := call("form.first", "filament:refresh", map[string]any{
		"components": []any{"form.first", "form.second", "form.writer"}, "method": "write", "state": map[string]any{"title": "forged"},
	}, map[string]any{"title": "Draft"})
	request["updated"], request["old"] = []string{"title"}, map[string]any{"title": "Old"}
	client.PostJSON(editPage, request).AssertOK().
		AssertJSONPath("result.0.result.props.content", "discarded").
		AssertJSONPath("result.1.result.props.content", "Draft").
		AssertJSONPath("result.2.status", 404).AssertJSONPath("result.2.result", nil).
		AssertJSONMissingPath("state").AssertJSONMissingPath("schema").AssertJSONMissingPath("submitted")
	if singleResolutions == 0 || resolutions != singleResolutions || intervals != 1 || hooks != 0 || saves != 0 || methods != 0 {
		t.Fatalf("got resolutions=%d intervals=%d hooks=%d saves=%d methods=%d, want %d,1,0,0,0 as for a single refresh", resolutions, intervals, hooks, saves, methods, singleResolutions)
	}
}

type pollingReadText struct {
	*schemas.Text
	methods *int
}

func (p *pollingReadText) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"read": filament.NewMethod(func(*filament.Context, struct{}) (string, error) {
			*p.methods++

			return "called", nil
		}),
		"filament:refresh": filament.NewMethod(func(*filament.Context, struct{}) (string, error) {
			*p.methods++

			return "called", nil
		}),
	}
}
