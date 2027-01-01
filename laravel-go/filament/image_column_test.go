package filament_test

import (
	"fmt"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
)

type memberAttribute string

func (a memberAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).Label("Profile photo")
}

// imageColumnMembers lists Ada, whose files exist on imageEntryClient's
// disks, and Ben, whose files are missing.
func imageColumnMembers(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
	return []filament.Record{
		{Key: "ada", Attributes: map[string]any{"name": "Ada", "avatar": "avatars/ada.png", "photo": "offices/london.jpg", "archived": "offices/london.jpg"}},
		{Key: "ben", Attributes: map[string]any{"name": "Ben", "avatar": "avatars/ben.png", "photo": "offices/paris.jpg", "archived": "offices/paris.jpg"}},
	}, nil
}

func TestImageColumnsShowStoredFilesThroughPublicURLsOrPrivateURLsSignedUntilTheEndOfTheHour(t *testing.T) {
	client := imageEntryClient(t, filament.NewSchema(tables.NewTable().Key("members").Columns(
		tables.NewImageColumn("avatar").Disk("public").DefaultImageURL("/images/default-avatar.svg"),
		tables.NewImageColumn("photo").Disk("photos").Placeholder("No photo").EmptyTooltip("Upload a photo"),
		tables.NewImageColumn("archived").Disk("archive").Placeholder("No photo"),
	).Records(imageColumnMembers)))
	page := client.Get(editPage).AssertOK().
		// Ben's files are missing, so the columns show the default image or the placeholder.
		AssertProp("page.schema.0.props.records.1.cells.0.props", map[string]any{"items": []any{map[string]any{"src": "/images/default-avatar.svg", "alt": ""}}}).
		AssertProp("page.schema.0.props.records.1.cells.1.props", map[string]any{"items": []any{}, "placeholder": "No photo", "emptyTooltip": "Upload a photo"}).
		// A private file on a disk that can't sign is never shown through a permanent URL.
		AssertProp("page.schema.0.props.records.0.cells.2.props", map[string]any{"items": []any{}, "placeholder": "No photo"})

	if src := page.Prop[string]("page.schema.0.props.records.0.cells.0.props.items.0.src"); !strings.HasSuffix(src, "/storage/avatars/ada.png") || strings.Contains(src, "?") {
		t.Errorf("got the public URL %q", src)
	}
	assertSignedUntilTheEndOfTheHour(t, client, page.Prop[string]("page.schema.0.props.records.0.cells.1.props.items.0.src"), "/photos/offices/london.jpg")

	// The browser's requests for records also sign, since the column reads every image from a record.
	type image struct {
		Src string `json:"src"`
	}
	type read struct {
		Result struct {
			Records []struct {
				Cells []struct {
					Props struct {
						Items []image `json:"items"`
					} `json:"props"`
				} `json:"cells"`
			} `json:"records"`
		} `json:"result"`
	}
	records := client.PostJSON(methodsURL, call("members", "getRecords", nil, nil)).AssertOK().JSON[read]()
	assertSignedUntilTheEndOfTheHour(t, client, records.Result.Records[0].Cells[1].Props.Items[0].Src, "/photos/offices/london.jpg")
}

func TestImageColumnCallbacksReadTheRecordAndEachImagePath(t *testing.T) {
	name := func(ctx *filament.Context) string { return ctx.ColumnRecord().Attributes["name"].(string) }
	client := imageEntryClient(t, filament.NewSchema(tables.NewTable().Columns(
		tables.NewImageColumn("avatar").
			Disk("public").
			CheckFileExistence(false).
			Circular(func(ctx *filament.Context) (bool, error) { return name(ctx) == "Ada", nil }).
			Alt(func(ctx *filament.Context) (string, error) {
				return fmt.Sprintf("%s (%s)", name(ctx), ctx.ColumnState()), nil
			}).
			Tooltip(func(ctx *filament.Context) (string, error) { return name(ctx), nil }),
	).Records(imageColumnMembers)))
	page := client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.records.0.cells.0.props.circular", true).
		AssertProp("page.schema.0.props.records.0.cells.0.props.items.0.alt", "Ada (avatars/ada.png)").
		AssertProp("page.schema.0.props.records.0.cells.0.props.items.0.tooltip", "Ada").
		AssertProp("page.schema.0.props.records.1.cells.0.props.items.0.alt", "Ben (avatars/ben.png)").
		AssertProp("page.schema.0.props.records.1.cells.0.props.items.0.tooltip", "Ben")

	if cell := page.Prop[map[string]any]("page.schema.0.props.records.1.cells.0.props"); len(cell) != 1 {
		t.Errorf("got %v, want only the items of a cell whose settings are the browser's defaults", cell)
	}
}

func TestImageColumnsLimitTheImagesTheyResolveAndCountTheRest(t *testing.T) {
	var resolved []string
	client := imageEntryClient(t, filament.NewSchema(tables.NewTable().Columns(
		tables.NewImageColumn("team").
			Stacked(true).
			Limit(2).
			LimitedRemainingText(true).
			LimitedRemainingTextTooltip(func(ctx *filament.Context) (string, error) {
				return fmt.Sprintf("%d people", len(ctx.ColumnState().([]string))), nil
			}).
			Alt(func(ctx *filament.Context) (string, error) {
				resolved = append(resolved, ctx.ColumnState().(string))

				return "", nil
			}),
	).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		// A model's JSON list column reaches the column as a db.JSON.
		return []filament.Record{{Key: "p-1", Attributes: map[string]any{"team": db.NewJSON([]string{"https://example.com/ada", "https://example.com/ben", "https://example.com/cy"})}}}, nil
	})))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.records.0.cells.0.props", map[string]any{
		"items": []any{
			map[string]any{"src": "https://example.com/ada", "alt": ""},
			map[string]any{"src": "https://example.com/ben", "alt": ""},
		},
		"stacked": true, "limitedRemainingCount": 1, "limitedRemainingTextTooltip": "3 people",
	})

	if want := []string{"https://example.com/ada", "https://example.com/ben"}; fmt.Sprint(resolved) != fmt.Sprint(want) {
		t.Errorf("resolved %v, want only the shown images %v", resolved, want)
	}
}

func TestImageColumnsCanBeBuiltFromAnAttribute(t *testing.T) {
	column := tables.NewImageColumnFromAttribute(memberAttribute("avatar")).Disk("public").Circular(true)
	if column.AttributeCase() != memberAttribute("avatar") {
		t.Errorf("got the attribute case %v", column.AttributeCase())
	}
	page := imageEntryClient(t, filament.NewSchema(tables.NewTable().Columns(column).Records(imageColumnMembers))).Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.columns.0.label", "Profile photo").
		AssertProp("page.schema.0.props.records.0.cells.0.type", "image-column").
		AssertProp("page.schema.0.props.records.0.cells.0.props.circular", true)

	if src := page.Prop[string]("page.schema.0.props.records.0.cells.0.props.items.0.src"); !strings.HasSuffix(src, "/storage/avatars/ada.png") {
		t.Errorf("got the image %q", src)
	}
}
