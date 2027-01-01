package feature_test

import (
	"fmt"
	"net/url"
	"slices"
	"strings"
	"testing"

	"app/tests"
)

func TestImagesShowThePrivateOfficePhotoThroughATemporaryURLAndTheMissingBranchPhotoAsTheDefaultImage(t *testing.T) {
	client := tests.AsAdmin(t)
	page := client.Get("/admin/images").AssertOK()
	headquarters, err := url.Parse(page.Prop[string]("page.schema.0.schema.0.props.items.0.src"))
	if err != nil {
		t.Fatal(err)
	}
	if headquarters.Path != "/demo-images/offices/london.svg" || !headquarters.Query().Has("expires") {
		t.Fatalf("got %s, want a temporary URL for the London office", headquarters)
	}
	if branch := page.Prop[string]("page.schema.0.schema.1.props.items.0.src"); !strings.HasPrefix(branch, "data:image/svg+xml,") {
		t.Errorf("got %q, want the default image", branch)
	}

	client.Get(headquarters.RequestURI()).AssertOK().AssertHeader("Content-Type", "image/svg+xml")
	client.Get("/demo-images/offices/london.svg").AssertNotFound()
}

func TestProjectTablesShowLeadsAndContributorsThroughTemporaryURLs(t *testing.T) {
	client := tests.AsAdmin(t)
	page := client.Get("/admin/tables").AssertOK()
	type item struct {
		Src     string `json:"src"`
		Alt     string `json:"alt"`
		Tooltip string `json:"tooltip"`
	}
	cell := func(name string) string {
		for index, column := range page.Prop[[]map[string]any]("page.schema.1.props.columns") {
			if column["name"] == name {
				return fmt.Sprintf("page.schema.1.props.records.0.cells.%d.props", index)
			}
		}
		t.Fatalf("no %s column", name)

		return ""
	}
	lead, contributors := cell("lead"), cell("contributors")

	ada := page.Prop[item](lead + ".items.0")
	if ada.Alt != "Ada Brooks" || ada.Tooltip != "Ada Brooks" || !strings.Contains(ada.Src, "/demo-images/team/ada.svg?expires=") {
		t.Errorf("got the lead %+v, want Ada's avatar through a temporary URL", ada)
	}
	var names []string
	for _, contributor := range page.Prop[[]item](contributors + ".items") {
		names = append(names, contributor.Alt)
	}
	if want := []string{"Lin Chen", "Sam Rivera", "Noor Haddad"}; !slices.Equal(names, want) {
		t.Errorf("got the contributors %v, want %v", names, want)
	}
	page.AssertProp(contributors+".circular", true).
		AssertProp(contributors+".stacked", true).
		AssertProp(contributors+".limitedRemainingCount", 2).
		AssertProp(contributors+".limitedRemainingTextTooltip", "Eli Kovacs, Mia Okafor")

	source, err := url.Parse(ada.Src)
	if err != nil {
		t.Fatal(err)
	}
	client.Get(source.RequestURI()).AssertOK()
}
