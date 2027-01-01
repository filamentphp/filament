package feature_test

import (
	"net/url"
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
