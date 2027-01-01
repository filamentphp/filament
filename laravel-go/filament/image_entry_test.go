package filament_test

import (
	"encoding/json"
	"fmt"
	"net/url"
	"strconv"
	"strings"
	"testing"
	"testing/fstest"
	"time"

	gocmp "github.com/google/go-cmp/cmp"
	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/laraveltest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

// imageEntryClient serves content at /admin/edit, with a served "photos" disk
// that isn't named public and an "archive" disk without a mount, which can't
// sign URLs. The clock stops at 10:40.
func imageEntryClient(t *testing.T, content *filament.Schema) *laraveltest.Client {
	t.Helper()

	configuration := laraveltest.Config()
	configuration.Filesystems.Disks["photos"] = config.LocalDisk{Root: "storage/app/photos", Mount: "/photos", Public: true}
	configuration.Filesystems.Disks["archive"] = config.LocalDisk{Root: "storage/app/archive"}
	client := laraveltest.New(t, laravel.Options{
		Config:     configuration,
		Packages:   []laravel.Package{filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(content))},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) { stack.Web.Append(inertia.Middleware{}) },
		Views:      fstest.MapFS{"app.html": {Data: []byte(rootView)}},
	}, laraveltest.FakeDisk("local", "public", "photos", "archive"))
	client.TravelTo(time.Date(2027, 1, 1, 10, 40, 0, 0, time.Local))
	for disk, path := range map[string]string{"local": "contracts/ada.png", "public": "avatars/ada.png", "photos": "offices/london.jpg", "archive": "offices/london.jpg"} {
		if err := client.Disk(disk).Put(client.Context(), path, []byte("image")); err != nil {
			t.Fatal(err)
		}
	}

	return client
}

// assertSignedUntilTheEndOfTheHour fails the test unless src is a temporary
// URL for path that expires at 11:59:59 and serves the file.
func assertSignedUntilTheEndOfTheHour(t *testing.T, client *laraveltest.Client, src, path string) {
	t.Helper()

	link, err := url.Parse(src)
	if err != nil {
		t.Fatal(err)
	}
	if link.Path != path {
		t.Errorf("got the signed path %q, want %q", link.Path, path)
	}
	if got, want := link.Query().Get("expires"), strconv.FormatInt(time.Date(2027, 1, 1, 11, 59, 59, 0, time.Local).Unix(), 10); got != want {
		t.Errorf("got the expiry %s, want %s", got, want)
	}
	client.Get(link.RequestURI()).AssertOK()
}

func TestImageEntriesShowStoredFilesThroughPublicURLsOrPrivateURLsSignedUntilTheEndOfTheHour(t *testing.T) {
	client := imageEntryClient(t, filament.NewSchema(
		infolists.NewImageEntry("avatar").Disk("public"),
		infolists.NewImageEntry("photo").Disk("photos"),
		infolists.NewImageEntry("photo").Disk("photos").Visibility(filament.VisibilityPublic),
		infolists.NewImageEntry("contract"),
	).Subject(filament.NewMapSubject(map[string]any{"avatar": "avatars/ada.png", "photo": "offices/london.jpg", "contract": "contracts/ada.png"})))
	page := client.Get(editPage).AssertOK()

	if src := page.Prop[string]("page.schema.0.props.items.0.src"); !strings.HasSuffix(src, "/storage/avatars/ada.png") || strings.Contains(src, "?") {
		t.Errorf("got the public URL %q", src)
	}
	assertSignedUntilTheEndOfTheHour(t, client, page.Prop[string]("page.schema.1.props.items.0.src"), "/photos/offices/london.jpg")
	if src := page.Prop[string]("page.schema.2.props.items.0.src"); !strings.HasSuffix(src, "/photos/offices/london.jpg") || strings.Contains(src, "?") {
		t.Errorf("got the public URL %q", src)
	}
	assertSignedUntilTheEndOfTheHour(t, client, page.Prop[string]("page.schema.3.props.items.0.src"), "/storage/private/local/contracts/ada.png")
}

func TestImageEntriesPassAbsoluteAndDataImageURLsThroughWithoutReadingTheDisk(t *testing.T) {
	client := imageEntryClient(t, filament.NewSchema(
		infolists.NewImageEntry("photos").Disk(func(*filament.Context) (string, error) { panic("read the disk") }),
	).Subject(filament.NewMapSubject(map[string]any{"photos": []any{"https://example.com/a.jpg", nil, " ", "data:image/png;base64,AA=="}})))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.items", []any{
		map[string]any{"src": "https://example.com/a.jpg", "alt": "", "tooltip": nil, "url": nil},
		map[string]any{"src": "data:image/png;base64,AA==", "alt": "", "tooltip": nil, "url": nil},
	})
}

func TestImageEntriesReplaceMissingAndUnsignableFilesWithTheDefaultImageOrThePlaceholder(t *testing.T) {
	client := imageEntryClient(t, filament.NewSchema(
		infolists.NewImageEntry("photos").Disk("public").DefaultImageURL(func(ctx *filament.Context) (string, error) {
			return fmt.Sprintf("/default?for=%s", ctx.EntryState()), nil
		}),
		infolists.NewImageEntry("missing").Disk("public").CheckFileExistence(false),
		infolists.NewImageEntry("archived").Disk("archive").Placeholder("No photo").EmptyTooltip("Upload one").URL("/upload"),
		infolists.NewImageEntry("empty").Alt("Placeholder").DefaultImageURL("/default.png"),
		infolists.NewImageEntry("escaping").Disk("public").Placeholder("No photo"),
	).Subject(filament.NewMapSubject(map[string]any{
		"photos": []string{"avatars/ada.png", "avatars/ben.png"}, "missing": "avatars/ben.png",
		"archived": "offices/london.jpg", "escaping": "../avatars/ada.png",
	})))
	page := client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.items.1.src", "/default?for=avatars/ben.png").
		AssertProp("page.schema.2.props.items", []any{}).
		AssertProp("page.schema.2.props.placeholder", "No photo").
		AssertProp("page.schema.2.props.emptyTooltip", "Upload one").
		AssertProp("page.schema.2.props.url", "/upload").
		AssertProp("page.schema.3.props.items", []any{map[string]any{"src": "/default.png", "alt": "Placeholder", "tooltip": nil, "url": nil}}).
		AssertProp("page.schema.4.props.items", []any{})

	if src := page.Prop[string]("page.schema.0.props.items.0.src"); !strings.HasSuffix(src, "/storage/avatars/ada.png") {
		t.Errorf("got the stored image %q", src)
	}
	if src := page.Prop[string]("page.schema.1.props.items.0.src"); !strings.HasSuffix(src, "/storage/avatars/ben.png") {
		t.Errorf("got the unchecked image %q", src)
	}
}

func TestImageEntriesLimitTheImagesTheyResolveAndCountTheRestWithATooltipThatSeesEveryImage(t *testing.T) {
	var resolved []string
	colleagues := []string{"https://example.com/ada", "https://example.com/ben", "https://example.com/cy", "https://example.com/di"}
	entry := func(name string) *infolists.ImageEntry {
		return infolists.NewImageEntry(name).
			Circular(true).
			Stacked(true).
			Limit(2).
			LimitedRemainingText(true).
			LimitedRemainingTextTooltip(func(ctx *filament.Context) (string, error) {
				return fmt.Sprintf("%d colleagues", len(ctx.EntryState().([]string))), nil
			}).
			Alt(func(ctx *filament.Context) (string, error) {
				resolved = append(resolved, ctx.EntryState().(string))

				return "Photo of " + ctx.EntryState().(string), nil
			}).
			Tooltip(func(ctx *filament.Context) (string, error) { return strings.ToUpper(ctx.EntryState().(string)), nil }).
			URL(func(ctx *filament.Context) (string, error) { return "/people/" + ctx.EntryState().(string), nil }).
			ExtraImgAttributes(func(ctx *filament.Context) (map[string]string, error) {
				return map[string]string{"data-person": ctx.EntryState().(string)}, nil
			})
	}
	client := imageEntryClient(t, filament.NewSchema(
		entry("colleagues"),
		entry("three").LimitedRemainingText(false),
	).Subject(filament.NewMapSubject(map[string]any{"colleagues": colleagues, "three": colleagues[:3]})))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", nil).
		AssertProp("page.schema.0.props.circular", true).
		AssertProp("page.schema.0.props.stacked", true).
		AssertProp("page.schema.0.props.square", false).
		AssertProp("page.schema.0.props.wrap", true).
		AssertProp("page.schema.0.props.url", nil).
		AssertProp("page.schema.0.props.limitedRemainingCount", 2).
		AssertProp("page.schema.0.props.limitedRemainingTextTooltip", "4 colleagues").
		AssertPropCount("page.schema.0.props.items", 2).
		AssertProp("page.schema.0.props.items.1", map[string]any{
			"src": "https://example.com/ben", "alt": "Photo of https://example.com/ben", "tooltip": "HTTPS://EXAMPLE.COM/BEN",
			"url": "/people/https://example.com/ben", "extraImgAttributes": map[string]any{"data-person": "https://example.com/ben"},
		}).
		AssertPropCount("page.schema.1.props.items", 2).
		AssertPropMissing("page.schema.1.props.limitedRemainingCount")

	if want := []string{colleagues[0], colleagues[1], colleagues[0], colleagues[1]}; gocmp.Diff(want, resolved) != "" {
		t.Errorf("resolved (-want +got):\n%s", gocmp.Diff(want, resolved))
	}
}

func TestImageEntriesOnlySignThePrivateFileTheServerFilledIntoThePreviewedField(t *testing.T) {
	client := imageEntryClient(t, filament.NewSchema(
		forms.NewForm("office").FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"photo": "offices/london.jpg", "notes": "offices/paris.jpg", "secret": "offices/london.jpg"}, nil
		}).Schema(filament.NewSchema(
			forms.NewTextInput("photo").Live(true),
			forms.NewTextInput("notes"),
			forms.NewHidden("badge"),
			infolists.NewImageEntry("photo").Disk("photos").Default("offices/paris.jpg"),
			infolists.NewImageEntry("preview").State(filament.When(filament.State("photo").Is("offices/paris.jpg"), "offices/paris.jpg", "")).Disk("photos"),
			infolists.NewImageEntry("badge").Disk("photos"),
			infolists.NewImageEntry("secret").Disk("photos").Default("offices/paris.jpg"),
			forms.NewTextInput("secret").Hidden(true),
		).FromState(true)),
	))
	if err := client.Disk("photos").Put(client.Context(), "offices/paris.jpg", []byte("image")); err != nil {
		t.Fatal(err)
	}
	src := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.schema.3.props.items.0.src")
	assertSignedUntilTheEndOfTheHour(t, client, src, "/photos/offices/london.jpg")

	update := func(photo string, badge any) [][]imageEntryItem {
		schema := client.PostJSON(methodsURL, map[string]any{
			"component": "office", "method": "afterStateUpdated", "updated": []string{"photo"},
			"state": map[string]any{"photo": photo, "notes": "offices/paris.jpg", "badge": badge}, "old": map[string]any{"photo": "offices/london.jpg"},
		}).AssertOK().JSON[struct {
			Schema []struct {
				Props struct {
					Items []imageEntryItem `json:"items"`
				} `json:"props"`
			} `json:"schema"`
		}]().Schema
		items := make([][]imageEntryItem, len(schema))
		for index, component := range schema {
			items[index] = component.Props.Items
		}

		return items
	}
	// "offices/paris.jpg" was only filled into another field, so the preview
	// can't sign it. An expression's result is the developer's own.
	paris := update("offices/paris.jpg", nil)
	if len(paris[3]) != 0 {
		t.Errorf("signed a path filled into another field: %v", paris[3])
	}
	if len(paris[4]) != 1 {
		t.Fatalf("got %v, want the expression's image", paris[4])
	}
	assertSignedUntilTheEndOfTheHour(t, client, paris[4][0].Src, "/photos/offices/paris.jpg")
	london := update("offices/london.jpg", nil)
	if len(london[3]) != 1 {
		t.Fatalf("got %v, want the filled photo", london[3])
	}
	assertSignedUntilTheEndOfTheHour(t, client, london[3][0].Src, "/photos/offices/london.jpg")

	// A cleared field, or one the browser isn't shown, shows the entry's own default.
	cleared := update("", nil)
	for _, index := range []int{3, 6} {
		if len(cleared[index]) != 1 {
			t.Fatalf("got %v, want the default image", cleared[index])
		}
		assertSignedUntilTheEndOfTheHour(t, client, cleared[index][0].Src, "/photos/offices/paris.jpg")
	}

	// A value of another type from the browser is no image, rather than an error.
	if items := update("offices/london.jpg", 5)[5]; len(items) != 0 {
		t.Errorf("got %v, want no image", items)
	}
}

type imageEntryItem struct {
	Src string `json:"src"`
}

type gallery struct {
	*infolists.ImageEntry
}

var _ filament.Component = (*gallery)(nil)

var _ filament.Renderer = (*gallery)(nil)

func (g *gallery) Node() filament.Node { return filament.Node{Type: "gallery"} }

func (g *gallery) Render(ctx *filament.Context) (filament.Node, error) {
	node, err := g.ImageEntry.Render(ctx)
	node.Type = g.Node().Type

	return node, err
}

func TestCustomEntriesReuseImageSettingsAndSigning(t *testing.T) {
	client := imageEntryClient(t, filament.NewSchema(
		&gallery{ImageEntry: infolists.NewImageEntry("photos").Disk("photos").Stacked(true).Limit(1)},
	).Subject(filament.NewMapSubject(map[string]any{"photos": []string{"offices/london.jpg", "offices/paris.jpg"}})))
	page := client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.type", "gallery").
		AssertProp("page.schema.0.props.stacked", true).
		AssertPropCount("page.schema.0.props.items", 1)
	assertSignedUntilTheEndOfTheHour(t, client, page.Prop[string]("page.schema.0.props.items.0.src"), "/photos/offices/london.jpg")
}

func TestImageEntriesRejectImagesThatAreNotPathOrURLStrings(t *testing.T) {
	for _, state := range []any{5, json.Number("5"), map[string]any{"path": "a.png"}, []any{"a.png", true}} {
		if _, err := infolists.NewImageEntry("photo").NormalizeEntryState(nil, state); err == nil || !strings.Contains(err.Error(), "an image must be a path or URL string") {
			t.Errorf("got %v for %v, want a rejected image", err, state)
		}
	}
}
