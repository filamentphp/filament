package filament_test

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"strings"
	"testing"
	"time"

	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func groupDigest(name string) string {
	sum := sha256.Sum256([]byte(name))

	return hex.EncodeToString(sum[:])
}

func groupLoad(component, group string, components ...string) map[string]any {
	keys := make([]any, len(components))
	for index, key := range components {
		keys[index] = key
	}

	return call(component, "filament:load", map[string]any{"components": keys, "group": group}, nil)
}

// countedProjects declares readable project attributes and counts each read
// of them, which a combined read evaluates once.
func countedProjects(reads *int, names ...string) *filament.Resource[displayProject] {
	return displayProjects().Attributes(func(context.Context) ([]filament.ResourceAttribute, error) {
		*reads++
		attributes := make([]filament.ResourceAttribute, len(names))
		for index, name := range names {
			attributes[index] = filament.NewAttribute(name)
		}

		return attributes, nil
	})
}

// inertiaProps returns the props of a page visit.
func inertiaProps(client *laraveltest.Client) map[string]any {
	return client.WithHeader("X-Inertia", "true").Get(editPage).AssertOK().JSON[map[string]any]()["props"].(map[string]any)
}

// lazyKeys returns the keys of the deferred components in a page visit.
func lazyKeys(node any) []string {
	var keys []string
	switch node := node.(type) {
	case map[string]any:
		if _, deferred := node["lazyLoaded"]; deferred {
			keys = append(keys, node["key"].(string))
		}
		for _, child := range node {
			keys = append(keys, lazyKeys(child)...)
		}
	case []any:
		for _, child := range node {
			keys = append(keys, lazyKeys(child)...)
		}
	}

	return keys
}

func TestEntriesInferTheirKeyFromTheirNameOnlyWhenAFeatureNeedsOne(t *testing.T) {
	metrics := filament.NewLazyLoadedStateGroup("metrics")
	client := newPage(t,
		infolists.NewTextEntry("plain"),
		infolists.NewTextEntry("lazy").LazyLoadedState(true),
		infolists.NewTextEntry("explicit").Key("override").LazyLoadedState(true),
		infolists.NewTextEntry("slotted").BelowLabel("Note"),
		infolists.NewTextEntry("polled").Poll(time.Second),
		infolists.NewTextEntry("eager").LazyLoadedStateGroup(metrics).LazyLoadedStateKey("rank").LazyLoadedState(false),
		infolists.NewTextEntry("regrouped").LazyLoadedState(false).LazyLoadedStateGroup(metrics),
		infolists.NewTextEntry("independent").LazyLoadedStateGroup(metrics).LazyLoadedState(false).LazyLoadedState(true),
		infolists.NewTextEntry("ungrouped").LazyLoadedStateGroup(metrics).WithoutLazyLoadedStateGroup(),
	)
	client.Get(editPage).AssertOK().
		AssertPropMissing("page.schema.0.key").
		AssertProp("page.schema.1.key", "lazy").
		AssertProp("page.schema.1.lazyLoaded.entry", map[string]any{"label": "Lazy", "hiddenLabel": false, "inlineLabel": false}).
		AssertProp("page.schema.2.key", "override").
		AssertProp("page.schema.3.key", "slotted").
		AssertProp("page.schema.4.key", "polled").
		AssertPropMissing("page.schema.5.key").
		AssertPropMissing("page.schema.5.lazyLoaded").
		AssertProp("page.schema.6.lazyLoaded.group", groupDigest("metrics")).
		AssertProp("page.schema.7.key", "independent").
		AssertPropMissing("page.schema.7.lazyLoaded.group").
		AssertPropMissing("page.schema.8.key").
		AssertPropMissing("page.schema.8.lazyLoaded")
}

func TestLazyLoadedStateGroupsReadTheirMembersAttributesOnceAndScopeEachRecord(t *testing.T) {
	reads := 0
	projects := countedProjects(&reads, "name", "budget")
	calls := 0
	metrics := filament.NewLazyLoadedStateGroup("metrics").State(func(_ *filament.Context, records map[string]*filament.Context) (map[string]any, error) {
		calls++
		got := map[string]any{}
		for key, record := range records {
			values, err := record.Subject[map[string]any]()
			if err != nil {
				return nil, err
			}
			got[key] = *values
		}
		want := map[string]any{"ratio": map[string]any{"budget": int64(60)}, "cost": map[string]any{"name": displayName("Oak")}}
		if diff := gocmp.Diff(want, got); diff != "" {
			t.Errorf("unexpected records (-want +got):\n%s", diff)
		}

		return map[string]any{"ratio": 3, "cost": 8}, nil
	})
	unused := func(*filament.Context) (any, error) { panic("read an ungrouped entry") }
	var queries []string
	client := schemaReadCases(t).client(t, &queries, projects, schemas.NewSection("Report").Schema(filament.NewSchema(
		infolists.NewTextEntry("ratio").Requires("budget").LazyLoadedStateGroup(metrics),
		infolists.NewTextEntry("cost").Requires("name").LazyLoadedStateGroup(metrics),
		infolists.NewTextEntry("private").State(unused).LazyLoadedState(true),
	).Subject(projects.GetRecordSubject(1))))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.lazyLoaded.group", groupDigest("metrics"))
	if len(queries) != 0 || reads != 0 {
		t.Fatalf("got %d attribute reads and queries %v before loading, want none", reads, queries)
	}
	client.PostJSON(editPage, groupLoad("ratio", groupDigest("metrics"), "ratio", "cost")).AssertOK().
		AssertJSONPath("result.0.key", "ratio").AssertJSONPath("result.0.props.state", 3).
		AssertJSONPath("result.1.key", "cost").AssertJSONPath("result.1.props.state", 8)
	if calls != 1 || reads != 1 || len(queries) != 1 {
		t.Fatalf("got %d loader calls, %d attribute reads and queries %v, want one combined read", calls, reads, queries)
	}
}

func TestLazyLoadedStateGroupsLoadAcrossRecordsAndRejectHiddenOrReplacedRowsFirst(t *testing.T) {
	items := []map[string]any{{"id": 17, "score": 82}, {"id": 6, "score": 0}}
	visible, reads := true, 0
	scores := filament.NewLazyLoadedStateGroup(func(*filament.Context) (string, error) { return "scores", nil }).
		State(func(_ *filament.Context, records map[string]*filament.Context) (map[string]any, error) {
			reads++
			values := map[string]any{}
			for key, record := range records {
				project, err := record.Subject[map[string]any]()
				if err != nil {
					return nil, err
				}
				values[key] = (*project)["score"]
			}

			return values, nil
		})
	projectID := func(ctx *filament.Context) (string, error) {
		project, err := ctx.Subject[map[string]any]()

		return fmt.Sprint((*project)["id"]), err
	}
	client := newPage(t, infolists.NewRepeatableEntry("projects").
		Visible(func(*filament.Context) (bool, error) { return visible, nil }).
		State(func(*filament.Context) (any, error) { return items, nil }).
		Schema([]filament.Component{
			infolists.NewTextEntry("score").
				State(func(*filament.Context) (any, error) { panic("read an individual score") }).
				LazyLoadedStateGroup(scores).
				LazyLoadedStateKey(projectID).
				FormatStateUsing(func(_ *filament.Context, state any) (string, error) { return fmt.Sprintf("%v%%", state), nil }),
		}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.schema.0.lazyLoaded.group", groupDigest("scores"))
	keys := lazyKeys(inertiaProps(client))
	if len(keys) != 2 || !strings.HasSuffix(keys[0], ".score.result-"+groupDigest("17")) || !strings.HasSuffix(keys[1], ".score.result-"+groupDigest("6")) {
		t.Fatalf("got keys %v, want each score bound to its project", keys)
	}
	request := groupLoad(keys[0], groupDigest("scores"), keys...)
	client.PostJSON(editPage, request).AssertOK().
		AssertJSONPath("result.0.key", keys[0]).
		AssertJSONPath("result.0.props.items.0.text", "82%").
		AssertJSONPath("result.1.props.items.0.text", "0%")
	client.PostJSON(editPage, call(keys[0], "filament:load", nil, nil)).AssertNotFound()
	component, _, _ := strings.Cut(keys[0], ".result-")
	client.PostJSON(editPage, groupLoad(component, groupDigest("scores"), component)).AssertNotFound()
	visible = false
	client.PostJSON(editPage, request).AssertNotFound()
	visible = true
	items[1]["id"] = 9
	client.PostJSON(editPage, request).AssertNotFound()
	if reads != 1 {
		t.Fatalf("got %d loader calls, want 1", reads)
	}
}

func TestLazyLoadedStateGroupRequestsRejectInvalidShapesAndAmbiguousResults(t *testing.T) {
	for _, test := range []struct {
		key, error string
	}{{"score", "more than one lazy-loaded entry"}, {"rank", "did not return the key"}} {
		t.Run(test.key, func(t *testing.T) {
			metrics := filament.NewLazyLoadedStateGroup("metrics").
				State(func(*filament.Context, map[string]*filament.Context) (map[string]any, error) {
					return map[string]any{"score": 0}, nil
				})
			client := newPage(t,
				infolists.NewTextEntry("score").LazyLoadedStateGroup(metrics),
				infolists.NewTextEntry("rank").LazyLoadedStateGroup(metrics).LazyLoadedStateKey(test.key),
			)
			client.PostJSON(editPage, groupLoad("score", groupDigest("metrics"), "score", "rank")).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
				return strings.Contains(err.Error(), test.error)
			})
			client.PostJSON(editPage, groupLoad("score", groupDigest("other"), "score", "rank")).AssertNotFound()
			for _, arguments := range []map[string]any{
				{"components": []any{"score", "score"}, "group": groupDigest("metrics")},
				{"components": []any{"rank", "score"}, "group": groupDigest("metrics")},
				{"components": []any{}, "group": groupDigest("metrics")},
				{"components": "score", "group": groupDigest("metrics")},
				{"components": []any{"score", strings.Repeat("a", 1025)}, "group": groupDigest("metrics")},
				{"components": []any{"score"}},
			} {
				client.PostJSON(editPage, call("score", "filament:load", arguments, nil)).AssertUnprocessable()
			}
		})
	}
}

func TestLazyLoadedStateRechecksAttributeAccessBeforeAnyLoader(t *testing.T) {
	unused := func(*filament.Context, map[string]*filament.Context) (map[string]any, error) { panic("denied read") }
	group := filament.NewLazyLoadedStateGroup("order").State(unused)
	orders := filament.NewResource[accessOrder]().Slug("orders")
	page := filament.NewPage("invoice").Content([]filament.Component{
		schemas.NewSection("Invoice").Schema(filament.NewSchema(
			infolists.NewTextEntry("note").LazyLoadedStateGroup(group),
			infolists.NewTextEntryFromAttribute(accessOrderTotal).LazyLoadedStateGroup(group),
			infolists.NewTextEntryFromAttribute(accessOrderTotal).Key("amount").
				State(func(*filament.Context) (any, error) { panic("denied read") }).LazyLoadedState(true),
		).Subject(orders.GetRecordSubject(2))),
	})
	client := newClient(t, filament.NewPanel("admin").CanAccessPanel[accessCaller](true).Resources(orders).Pages(page))
	if err := db.Table("access_orders").Insert(client.Context(), db.Values{"id": 2, "status": "disputed", "total": 900, "note": "Late"}); err != nil {
		t.Fatal(err)
	}
	client.ActingAs(&accessCaller{ID: 1, Role: "finance"}).WithHeader("X-Inertia", "true").Get("/admin/invoice").AssertOK().
		AssertProp("page.schema.0.schema.1.lazyLoaded.entry.label", "Total")
	guest := client.ActingAs(&accessCaller{ID: 2, Role: "guest"})
	guest.PostJSON("/admin/invoice", call("amount", "filament:load", nil, nil)).AssertNotFound()
	guest.PostJSON("/admin/invoice", groupLoad("note", groupDigest("order"), "note", "total")).AssertNotFound()
}

func TestRefreshingAGroupedEntryLoadsItThroughItsGroupAlone(t *testing.T) {
	var loaded [][]string
	metrics := filament.NewLazyLoadedStateGroup("metrics").State(func(_ *filament.Context, records map[string]*filament.Context) (map[string]any, error) {
		keys := make([]string, 0, len(records))
		for key := range records {
			keys = append(keys, key)
		}
		loaded = append(loaded, keys)

		return map[string]any{"score": 42}, nil
	})
	client := newPage(t,
		infolists.NewTextEntry("score").State(func(*filament.Context) (any, error) { panic("read an individual score") }).
			LazyLoadedStateGroup(metrics).Poll(time.Second),
		infolists.NewTextEntry("rank").LazyLoadedStateGroup(metrics),
	)
	client.PostJSON(editPage, call("score", "filament:refresh", nil, nil)).AssertOK().
		AssertJSONPath("result.key", "score").
		AssertJSONPath("result.props.state", 42).
		AssertJSONPath("result.pollingInterval", 1000).
		AssertJSONMissingPath("result.lazyLoaded")
	if diff := gocmp.Diff([][]string{{"score"}}, loaded); diff != "" {
		t.Fatalf("unexpected group loads (-want +got):\n%s", diff)
	}
}

func TestLazyLoadedStateRowsWithoutAnIDBindEachValueToItsResultKey(t *testing.T) {
	items := []map[string]any{{"project_id": 17, "score": 82}, {"project_id": 6, "score": 0}}
	reads := 0
	scores := filament.NewLazyLoadedStateGroup("scores").State(func(_ *filament.Context, records map[string]*filament.Context) (map[string]any, error) {
		reads++
		values := map[string]any{}
		for key, record := range records {
			project, err := record.Subject[map[string]any]()
			if err != nil {
				return nil, err
			}
			values[key] = (*project)["score"]
		}

		return values, nil
	})
	client := newPage(t, infolists.NewRepeatableEntry("projects").
		State(func(*filament.Context) (any, error) { return items, nil }).
		Schema(func(*filament.Context) ([]filament.Component, error) {
			return []filament.Component{schemas.NewSection("Score").Schema(filament.NewSchema(
				infolists.NewTextEntry("score").LazyLoadedStateGroup(scores).LazyLoadedStateKey(func(ctx *filament.Context) (string, error) {
					project, err := ctx.Subject[map[string]any]()

					return fmt.Sprint((*project)["project_id"]), err
				}),
			))}, nil
		}))
	first := lazyKeys(inertiaProps(client))[0]
	request := groupLoad(first, groupDigest("scores"), first)
	client.PostJSON(editPage, request).AssertOK().AssertJSONPath("result.0.key", first).AssertJSONPath("result.0.props.state", 82)
	items[0], items[1] = items[1], items[0]
	client.PostJSON(editPage, request).AssertNotFound()
	if reads != 1 {
		t.Fatalf("got %d loader calls, want 1", reads)
	}
}

func TestALoadedGroupValueReachesOnlyItsOwnEntry(t *testing.T) {
	other := infolists.NewTextEntry("other").State("fixed")
	metrics := filament.NewLazyLoadedStateGroup("metrics").State(func(*filament.Context, map[string]*filament.Context) (map[string]any, error) {
		return map[string]any{"score": 42}, nil
	})
	client := newPage(t, infolists.NewTextEntry("score").LazyLoadedStateGroup(metrics).
		FormatStateUsing(func(ctx *filament.Context, state any) (string, error) {
			resolved, err := other.ResolveState(ctx)

			return fmt.Sprintf("%v/%v", state, resolved), err
		}))
	client.PostJSON(editPage, groupLoad("score", groupDigest("metrics"), "score")).AssertOK().
		AssertJSONPath("result.0.props.items.0.text", "42/fixed")
}

func TestLazyLoadedStateRowsBelongToTheirCollectionWhenACallbackSwitchesIt(t *testing.T) {
	items := []map[string]any{{"id": 1, "score": 5}}
	collection, reads := "projects", 0
	scores := filament.NewLazyLoadedStateGroup("scores").State(func(*filament.Context, map[string]*filament.Context) (map[string]any, error) {
		reads++

		return map[string]any{"score": 5}, nil
	})
	client := newPage(t, schemas.NewSection("List").Schema(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{infolists.NewRepeatableEntry(collection).
			State(func(*filament.Context) (any, error) { return items, nil }).
			Schema([]filament.Component{infolists.NewTextEntry("score").LazyLoadedStateGroup(scores)})}, nil
	}))
	key := lazyKeys(inertiaProps(client))[0]
	collection = "teams"
	client.PostJSON(editPage, groupLoad(key, groupDigest("scores"), key)).AssertNotFound()
	collection = "projects"
	client.PostJSON(editPage, groupLoad(key, groupDigest("scores"), key)).AssertOK().AssertJSONPath("result.0.props.state", 5)
	if reads != 1 {
		t.Fatalf("got %d loader calls, want 1", reads)
	}
}

func TestLazyLoadedStateCallbacksReadOnlyTheRequiredResourceAttributes(t *testing.T) {
	reads := 0
	projects := countedProjects(&reads, "name", "budget", "tasks_count")
	var queries []string
	client := schemaReadCases(t).client(t, &queries, projects, schemas.NewSection("Report").Schema(filament.NewSchema(
		infolists.NewTextEntry("budget").
			Requires("name").
			Label(func(ctx *filament.Context) (string, error) {
				project, err := ctx.Subject[map[string]any]()
				if err != nil || len(*project) != 1 {
					return "", fmt.Errorf("got %v, want only the name: %w", project, err)
				}

				return fmt.Sprintf("Budget of %v", (*project)["name"]), nil
			}).
			LazyLoadedState(true),
		infolists.NewTextEntry("tasks_count").LazyLoadedState(true),
	).Subject(projects.GetRecordSubject(1))))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.lazyLoaded.entry.label", "Budget of Oak").
		AssertProp("page.schema.0.schema.1.lazyLoaded.entry.label", "Tasks count")
	if reads != 1 || len(queries) != 1 {
		t.Fatalf("got %d attribute reads and queries %v, want one read for the dynamic label only", reads, queries)
	}
}

func TestADeferredEntryKeepsItsSlots(t *testing.T) {
	client := newPage(t, infolists.NewTextEntry("score").BelowLabel("Updated daily").LazyLoadedState(true))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.lazyLoaded.target", "component").
		AssertProp("page.schema.0.schema.0.props.slot", "belowLabel").
		AssertProp("page.schema.0.schema.0.schema.0.props.content", "Updated daily")
}

func TestDirectFormsRejectLazyLoadedStateInCallbackDisplayItems(t *testing.T) {
	client := newPage(t, forms.NewForm("form").SubmitDirectly(true).SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).Schema([]filament.Component{
		infolists.NewRepeatableEntry("items").
			State([]any{map[string]any{"name": "Oak"}}).
			Schema(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{infolists.NewTextEntry("name").LazyLoadedState(true)}, nil
			}),
	}))
	client.Get(editPage).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "lazy-loaded entry state requires an ordinary page or form")
	})
}

type lazyNoteEntry struct {
	filament.EntryBase[*lazyNoteEntry]
}

var (
	_ filament.Component = (*lazyNoteEntry)(nil)
	_ filament.Renderer  = (*lazyNoteEntry)(nil)
)

func newLazyNoteEntry(name string) *lazyNoteEntry {
	entry := &lazyNoteEntry{}
	entry.EntryBase = filament.NewEntryBase(entry, name)

	return entry
}

func (e *lazyNoteEntry) Node() filament.Node { return filament.Node{Type: "note-entry"} }

func (e *lazyNoteEntry) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := e.EntryProps(ctx)

	return filament.Node{Type: "note-entry", Props: props}, err
}

func TestADeferredEntryKeepsItsChildFieldsInTheForm(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		newLazyNoteEntry("note").LazyLoadedState(true).Schema([]filament.Component{forms.NewTextInput("comment").Required(true)}),
		newLazyNoteEntry("eager").LazyLoadedState(true).Schema(filament.NewSchema(forms.NewTextInput("summary")).
			LazyLoaded(func(*filament.Context) (bool, error) { return false, nil })),
		newLazyNoteEntry("later").LazyLoadedState(true).Schema(filament.NewSchema(forms.NewTextInput("details")).LazyLoaded(true)),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.lazyLoaded.target", "component").
		AssertProp("page.schema.0.schema.0.schema.0.key", "form.note.comment").
		AssertProp("page.schema.0.schema.1.schema.0.key", "form.eager.summary").
		AssertPropMissing("page.schema.0.schema.1.lazyLoaded.fields").
		AssertProp("page.schema.0.schema.2.key", "form.later").
		AssertProp("page.schema.0.schema.2.lazyLoaded.entry.label", "Later").
		AssertProp("page.schema.0.schema.2.lazyLoaded.fields", []any{"details"}).
		AssertPropMissing("page.schema.0.schema.2.schema")
	errors, _ := submit(client, map[string]any{"comment": ""}).AssertOK().JSON[map[string]any]()["errors"].(map[string]any)
	if _, invalid := errors["comment"]; !invalid {
		t.Fatalf("got errors %v, want the deferred entry's field validated", errors)
	}
}

func TestDynamicGroupCallbacksShareOneResourceReadWithTheLoader(t *testing.T) {
	reads := 0
	projects := countedProjects(&reads, "name", "budget")
	attributeKey := func(name string) func(*filament.Context) (string, error) {
		return func(ctx *filament.Context) (string, error) {
			project, err := ctx.Subject[map[string]any]()
			if err != nil || len(*project) != 1 {
				return "", fmt.Errorf("got %v, want only %s: %w", project, name, err)
			}

			return fmt.Sprint((*project)[name]), nil
		}
	}
	metrics := filament.NewLazyLoadedStateGroup("metrics").State(func(*filament.Context, map[string]*filament.Context) (map[string]any, error) {
		return map[string]any{"60": 3, "Oak": 8}, nil
	})
	var queries []string
	client := schemaReadCases(t).client(t, &queries, projects, schemas.NewSection("Report").Schema(filament.NewSchema(
		infolists.NewTextEntry("ratio").Requires("budget").LazyLoadedStateGroup(metrics).LazyLoadedStateKey(attributeKey("budget")),
		infolists.NewTextEntry("cost").Requires("name").LazyLoadedStateGroup(metrics).LazyLoadedStateKey(attributeKey("name")),
	).Subject(projects.GetRecordSubject(1))))
	client.Get(editPage).AssertOK()
	queries, reads = nil, 0
	client.PostJSON(editPage, groupLoad("ratio", groupDigest("metrics"), "ratio", "cost")).AssertOK().
		AssertJSONPath("result.0.props.state", 3).AssertJSONPath("result.1.props.state", 8)
	if reads != 1 || len(queries) != 1 {
		t.Fatalf("got %d attribute reads and queries %v, want one combined read", reads, queries)
	}
}
