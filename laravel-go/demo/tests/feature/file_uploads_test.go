package feature_test

import (
	"net/url"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	"app/tests"
)

func TestSavedGalleryPhotosBelongToTheUploadingSession(t *testing.T) {
	client := tests.AsAdmin(t, laraveltest.FakeDisk("local"))
	file := webtest.FakeImage("file", "coast.png", 32, 18)
	upload := client.WithHeader("X-Filament-Upload", "upload").Upload("/admin/file-uploads", url.Values{"component": {"profile.gallery"}}, file).AssertCreated().JSON[filament.UploadFile]()
	client.Get(upload.PreviewURL).AssertOK().AssertHeader("Content-Type", "image/png")
	client.PostJSON("/admin/file-uploads", map[string]any{
		"component": "profile", "method": "submit",
		"state": map[string]any{"avatar": nil, "gallery": []map[string]string{{"reference": upload.Reference, "name": "coast.png"}}},
	}).AssertOK().AssertJSONMissingPath("errors")

	gallery := client.Get("/admin/file-uploads").AssertOK().
		AssertProp("page.schema.0.schema.0.schema.1.props.acceptedFileTypes", []string{"image/jpeg", "image/png", "image/webp"}).
		AssertProp("page.schema.0.schema.0.schema.0.props.image.editableSvgs", false).
		AssertProp("page.schema.0.schema.0.schema.1.props.image.editableSvgs", true).
		AssertProp("page.schema.0.schema.0.props.state.gallery.0.name", "coast.png").
		Prop[[]map[string]string]("page.schema.0.schema.0.props.state.gallery")
	reference := gallery[0]["reference"]
	if reference == upload.Reference {
		t.Fatal("expected a permanent reference")
	}
	metadata := map[string]string{"component": "profile.gallery", "reference": reference}
	client.WithHeader("X-Filament-Upload", "metadata").PostJSON("/admin/file-uploads", metadata).AssertOK().AssertJSONStructure([]string{"previewUrl"})
	tests.AnotherBrowser(client).WithHeader("X-Filament-Upload", "metadata").PostJSON("/admin/file-uploads", metadata).AssertNotFound()
}

func TestSavedDocumentsKeepTheirNamesAndLinksSeparateFromPhotosAndOtherSessions(t *testing.T) {
	client := tests.AsAdmin(t, laraveltest.FakeDisk("local")).FreezeSecond()
	const endpoint = "/admin/file-uploads"
	fields := url.Values{"component": {"documents.documents"}}
	transfer := client.WithHeader("X-Filament-Upload", "upload")
	transfer.Upload(endpoint, fields, webtest.FakeImage("file", "photo.png", 32, 32)).AssertUnprocessable()
	document := []byte("%PDF-1.7\n%%EOF")
	upload := transfer.Upload(endpoint, fields, webtest.File{Field: "file", Name: "agreement.pdf", Content: document}).AssertCreated().JSON[filament.UploadFile]()
	client.Get(upload.PreviewURL).AssertOK().AssertHeader("Content-Type", "application/pdf")
	client.PostJSON("/admin/file-uploads", map[string]any{
		"component": "documents", "method": "submit",
		"state": map[string]any{"documents": []map[string]string{{"reference": upload.Reference, "name": "agreement.pdf"}}},
	}).AssertOK().AssertJSONMissingPath("errors")

	files := client.Get("/admin/file-uploads").AssertOK().
		AssertProp("page.schema.1.schema.0.props.state.documents.0.name", "agreement.pdf").
		Prop[[]map[string]string]("page.schema.1.schema.0.props.state.documents")
	reference := files[0]["reference"]
	if !strings.HasPrefix(reference, "documents/") {
		t.Fatalf("got %q, want a stored path under documents/", reference)
	}
	client.Disk("local").AssertContents(reference, string(document))
	metadata := map[string]string{"component": "documents.documents", "reference": reference}
	lookup := client.WithHeader("X-Filament-Upload", "metadata")
	saved := lookup.PostJSON(endpoint, metadata).AssertOK().JSON[filament.UploadFile]()
	client.Get(saved.PreviewURL).AssertOK()
	client.Get(saved.DownloadURL).AssertOK()
	lookup.PostJSON(endpoint, map[string]string{"component": "profile.gallery", "reference": reference}).AssertNotFound()
	tests.AnotherBrowser(client).WithHeader("X-Filament-Upload", "metadata").PostJSON(endpoint, metadata).AssertNotFound()

	client.Travel(301 * time.Second)
	client.Get(upload.PreviewURL).AssertNotFound()
	client.Get(saved.PreviewURL).AssertNotFound()
	client.Get(saved.DownloadURL).AssertNotFound()
	refreshed := lookup.PostJSON(endpoint, metadata).AssertOK().JSON[filament.UploadFile]()
	for _, link := range []string{refreshed.PreviewURL, refreshed.DownloadURL} {
		client.Get(link).AssertOK().AssertHeader("Content-Type", "application/pdf").AssertSee("%%EOF")
	}
}

func TestOnlyDocumentsUseDirectMultipartTransfersWhenS3IsEnabled(t *testing.T) {
	client := tests.AsAdmin(t, laraveltest.Env(map[string]string{
		"FILAMENT_DEMO_S3": "true", "AWS_BUCKET": "documents", "AWS_DEFAULT_REGION": "us-east-1",
		"AWS_ENDPOINT": "https://storage.example.com", "AWS_USE_PATH_STYLE_ENDPOINT": "true",
		"AWS_ACCESS_KEY_ID": "test", "AWS_SECRET_ACCESS_KEY": "test", "AWS_URL": "",
	}))
	client.Get("/admin/file-uploads").AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.direct", false).
		AssertProp("page.schema.0.schema.0.schema.1.props.chunkSize", nil).
		AssertProp("page.schema.1.schema.0.schema.0.props.direct", true).
		AssertProp("page.schema.1.schema.0.schema.0.props.chunkSize", 5<<10).
		AssertProp("page.schema.1.schema.0.schema.0.props.maxSize", 8<<10)
	client.WithHeader("X-Filament-Upload", "sign").PostJSON("/admin/file-uploads", map[string]any{"component": "documents.documents", "size": 42}).
		AssertOK().AssertSee("https://storage.example.com/documents/filament-uploads/staging/")
}
