package filament_test

import (
	"bytes"
	"context"
	"fmt"
	"io"
	"math"
	"net/http"
	"net/http/httptest"
	"net/url"
	"path"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	gocmp "github.com/google/go-cmp/cmp"
	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/cookie"
	"go.laravel.com/laraveltest"
	"go.laravel.com/middleware"
	"go.laravel.com/storage"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type receiptField struct {
	filament.FieldBase[*receiptField]
	policy *filament.Upload
}

var (
	_ filament.Field           = (*receiptField)(nil)
	_ filament.UploadComponent = (*receiptField)(nil)
)

func receipt(upload *filament.Upload) *receiptField {
	field := &receiptField{policy: upload}
	field.FieldBase = filament.NewFieldBase(field, "receipt", "reference")

	return field
}

func (r *receiptField) UploadPolicy() *filament.Upload { return r.policy }

func (r *receiptField) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return r.policy.TransferSettings(), nil
}

type uploadEditor struct {
	filament.ComponentBase[*uploadEditor]
	policy *filament.Upload
}

func (e *uploadEditor) UploadPolicy() *filament.Upload { return e.policy }

func (e *uploadEditor) Node() filament.Node {
	return filament.Node{Type: "editor", Props: e.policy.TransferSettings()}
}

func uploadPanel(id string, policy *filament.Upload, avatars ...*filament.Upload) *filament.Panel {
	fields := []filament.Component{receipt(policy), forms.NewFileUpload("sibling").Upload(policy)}
	if len(avatars) > 0 {
		fields = append(fields, forms.NewFileUpload("avatar").Upload(avatars[0]))
	}
	form := forms.NewForm("form").Schema(fields)

	return filament.NewPanel(id).Pages(
		filament.NewPage("edit").Content([]filament.Component{form}),
		filament.NewPage("other").Content([]filament.Component{form}),
	)
}

func uploadFile(client *laraveltest.Client, path, component string, files ...webtest.File) *webtest.Response {
	return client.WithHeader("X-Filament-Upload", "upload").Upload(path, url.Values{"component": {component}, "state": {"{}"}}, files...)
}

func metadata(client *laraveltest.Client, path, component string, reference any) *webtest.Response {
	return client.WithHeader("X-Filament-Upload", "metadata").PostJSON(path, map[string]any{"component": component, "reference": reference})
}

func documents() *filament.Upload {
	return filament.NewUpload("documents").
		ScopeUsing(func(*filament.Context) (string, error) { return "member", nil }).
		MaxSize(1).
		AcceptedFileTypes("image/png")
}

func TestOnlyOrdinaryFormsAcceptUploadsOnAnAccountPage(t *testing.T) {
	client := newClient(t, loginPanel("staff").CanAccessPanel(true).LoginPage(func(page *filament.LoginPage) {
		page.Form.Schema(filament.NewSchema(forms.NewTextInput("reference")))
		page.Content(filament.NewSchema(page.Form, forms.NewForm("files").Schema(filament.NewSchema(receipt(documents())))))
	}))
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	uploadFile(client, "/staff/login", "form.reference", image).AssertNotFound()
	uploadFile(client, "/staff/login", "files.reference", image).AssertCreated()
}

// `laraveltest.FakeDisk` replaces S3 with a public local disk. Keep the real
// S3 driver and signer and serve its object requests in memory instead.
func s3UploadClient(t *testing.T, panels ...laravel.Package) *laraveltest.Client {
	t.Helper()

	var objects sync.Map
	server := httptest.NewServer(http.HandlerFunc(func(response http.ResponseWriter, request *http.Request) {
		switch request.Method {
		case http.MethodPut:
			contents, err := io.ReadAll(request.Body)
			if err != nil {
				t.Error(err)
				response.WriteHeader(http.StatusBadRequest)

				return
			}
			objects.Store(request.URL.Path, contents)
		case http.MethodGet:
			contents, ok := objects.Load(request.URL.Path)
			if !ok {
				response.WriteHeader(http.StatusNotFound)

				return
			}
			response.Header().Set("Content-Type", "text/plain")
			response.(http.Flusher).Flush() // Exercise bounded reads without `Content-Length`.
			_, _ = response.Write(contents.([]byte))
		default:
			response.WriteHeader(http.StatusMethodNotAllowed)
		}
	}))
	t.Cleanup(server.Close)
	configuration := laraveltest.Config()
	configuration.Filesystems.Disks["s3"] = config.S3Disk{
		Bucket: "receipts", Region: "us-east-1", Endpoint: server.URL, PathStyle: true,
		Credentials: config.AWSCredentials{AccessKeyID: "test", SecretAccessKey: "test"},
	}

	return laraveltest.New(t, laravel.Options{Config: configuration, Packages: panels}, laraveltest.FakeDisk("local"))
}

type signedUpload struct {
	URL    string `json:"url"`
	Ticket string `json:"ticket"`
}

func (s signedUpload) put(t *testing.T, contents []byte) {
	t.Helper()

	request, err := http.NewRequestWithContext(t.Context(), http.MethodPut, s.URL, bytes.NewReader(contents))
	if err != nil {
		t.Fatal(err)
	}
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	if err := response.Body.Close(); err != nil {
		t.Fatal(err)
	}
	if response.StatusCode != http.StatusOK {
		t.Fatalf("got PUT status %d, want 200", response.StatusCode)
	}
}

func uploadStoreClient(t *testing.T, upload *filament.Upload, stored *string) *laraveltest.Client {
	t.Helper()

	form := forms.NewForm("form").Subject(filament.NewSubject[struct{}]()).
		Schema([]filament.Component{receipt(upload)}).
		SubmitUsing(func(ctx *filament.Context, values map[string]string) error {
			var err error
			*stored, err = ctx.Upload("form.reference").Store(values["reference"])

			return err
		})

	return newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{form})))
}

func assertUploadFiles(t *testing.T, client *laraveltest.Client, disk string, want ...string) {
	t.Helper()

	var got []string
	for name, err := range client.Disk(disk).AllFiles(client.Context(), "") {
		if err != nil {
			t.Fatal(err)
		}
		got = append(got, name)
	}
	slices.Sort(got)
	slices.Sort(want)
	if !slices.Equal(got, want) {
		t.Fatalf("got files %q on %s, want %q", got, disk, want)
	}
}

func TestUploadsRejectInvalidConfigurationAtStartup(t *testing.T) {
	for _, test := range []struct {
		upload  *filament.Upload
		problem string
	}{
		{filament.NewUpload("../assets"), "upload name"},
		{documents().MaxSize(0), "MaxSize"},
		{documents().MaxSize(math.MaxInt64), "MaxSize"},
		{documents().MinSize(-1), "MinSize"},
		{documents().MinSize(0), "MinSize"},
		{documents().MinSize(2), "MinSize"},
		{documents().Direct(true).TemporaryDisk("s3").MaxSize((5 << 20) + 1), "ChunkSize"},
		{multipartDocuments().Direct(false), "ChunkSize"},
		{multipartDocuments().TemporaryDisk("local"), "Direct"},
		{multipartDocuments().ChunkSize((5 << 10) - 1), "ChunkSize"},
		{multipartDocuments().ChunkSize(0), "ChunkSize"},
		{multipartDocuments().ChunkSize((5 << 20) + 1).MaxSize(6 << 20), "ChunkSize"},
		{multipartDocuments().ChunkSize(8 << 10), "ChunkSize"},
		{multipartDocuments().MaxSize(1000*(5<<10) + 1), "ChunkSize"},
		{documents().AcceptedFileTypes("image/*"), "AcceptedFileTypes"},
		{documents().TemporaryDisk("public"), "TemporaryDisk"},
		{documents().Direct(true), "Direct"},
		{documents().RateLimit(0), "RateLimit"},
		{documents().MetadataRateLimit(-1), "MetadataRateLimit"},
		{documents().Disk("unknown"), "Disk"},
		{documents().ExpiresAfter(0), "ExpiresAfter"},
		{documents().Directory("filament-uploads/sub"), "Directory"},
		{documents().Directory("../other"), "Directory"},
	} {
		err := startupError(uploadPanel("admin", test.upload))
		if err == nil || !strings.Contains(err.Error(), test.problem) {
			t.Errorf("got %v, want a problem with %s", err, test.problem)
		}
	}

	form := forms.NewForm("form").Schema([]filament.Component{receipt(documents())})
	panel := filament.NewPanel("admin").Pages(filament.NewPage("uploads/documents").Content([]filament.Component{form}))
	if err := startupError(panel); err != nil {
		t.Errorf("an upload policy must not reserve a page route: %v", err)
	}
}

func TestUploadsRejectTemporaryBucketsWithBlankNamesOrPublicURLs(t *testing.T) {
	for _, disk := range []config.S3Disk{
		{Bucket: " "},
		{Bucket: "public", URL: "https://cdn.example.com"},
	} {
		configuration := laraveltest.Config()
		configuration.Filesystems.Disks["s3"] = disk
		_, err := laravel.New(laravel.Options{
			Config: configuration, Env: config.NewEnv(nil),
			Packages: []laravel.Package{uploadPanel("admin", documents().TemporaryDisk("s3"))},
		})
		if err == nil || !strings.Contains(err.Error(), "TemporaryDisk") {
			t.Errorf("got %v, want a problem with TemporaryDisk", err)
		}
	}
}

func TestUploadsMayOnlyResolveExistingFilesOnDisksThatNeverPromoteReads(t *testing.T) {
	for _, test := range []struct {
		primary, fallback string
		promotion         config.Promotion
		allowed           bool
	}{
		{"local", "public", config.PromoteBestEffort, false},
		{"migrating", "local", config.PromoteNever, false},
		{"local", "migrating", config.PromoteNever, false},
		{"local", "public", config.PromoteNever, true},
	} {
		configuration := laraveltest.Config()
		configuration.Filesystems.Disks["migrating"] = config.ReadThroughDisk{Primary: "local", Fallback: "public", Promotion: config.PromoteRequired}
		configuration.Filesystems.Disks["receipts"] = config.ReadThroughDisk{Primary: test.primary, Fallback: test.fallback, Promotion: test.promotion}
		upload := documents().Disk("receipts").ResolveExistingUsing(func(*filament.Context, string) (string, error) {
			return "", nil
		})
		app, err := laravel.New(laravel.Options{
			Config: configuration, Env: config.NewEnv(nil),
			Packages: []laravel.Package{uploadPanel("admin", upload)},
		})
		if err == nil {
			if err := app.Close(); err != nil {
				t.Fatal(err)
			}
		}
		if (err == nil) != test.allowed || (err != nil && !strings.Contains(err.Error(), "PromoteNever")) {
			t.Errorf("disk %+v: got %v, want allowed=%t", test, err, test.allowed)
		}
	}
}

func TestUploadsCheckDynamicDisksBeforeOpeningFallbackFiles(t *testing.T) {
	configuration := laraveltest.Config()
	configuration.Filesystems.Disks["migrating"] = config.ReadThroughDisk{Primary: "local", Fallback: "public", Promotion: config.PromoteRequired}
	configuration.Filesystems.Disks["receipts"] = config.ReadThroughDisk{Primary: "migrating", Fallback: "public", Promotion: config.PromoteNever}
	disk := "receipts"
	upload := documents().Disk(func(*filament.Context) (string, error) { return disk, nil }).
		ResolveExistingUsing(func(*filament.Context, string) (string, error) { return "receipt.png", nil })
	client := laraveltest.New(t, laravel.Options{
		Config: configuration, Packages: []laravel.Package{uploadPanel("admin", upload)},
	}, laraveltest.FakeDisk("local", "public"))
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	if err := client.Disk("public").Put(client.Context(), "receipt.png", image.Content); err != nil {
		t.Fatal(err)
	}
	body := map[string]string{"reference": "receipt"}
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertServerError()
	client.Disk("local").AssertMissing("receipt.png")
	disk = "public"
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK()
}

func TestUploadsRespectPanelMiddlewareAndTheirOwnRequestLimits(t *testing.T) {
	gate := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		if request.Header.Get("X-Member") == "" {
			return web.Abort(http.StatusForbidden)
		}

		return next(request)
	})
	client := newClient(t, uploadPanel("admin", documents()).Path("/").Middleware(gate))
	const endpoint = "/edit"
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	uploadFile(client, endpoint, "form.reference", image).AssertForbidden()
	metadata(client, endpoint, "form.reference", "1").AssertForbidden()
	member := client.WithHeader("X-Member", "1")
	member.PostJSON("/uploads/documents", nil).AssertNotFound()
	uploadFile(member.WithHeader("Sec-Fetch-Site", "cross-site"), endpoint, "form.reference", image).AssertStatus(403)
	uploadFile(member.WithHeader("X-Inertia", "true"), endpoint, "form.reference", image).AssertBadRequest()
	uploadFile(member, endpoint, "form.reference").AssertUnprocessable()
	uploadFile(member, endpoint, "form.reference", webtest.FakeFile("file", "empty.png", 0)).AssertUnprocessable()
	uploadFile(member, endpoint, "form.reference", image, image).AssertStatus(http.StatusRequestEntityTooLarge)
	uploadFile(member, endpoint, "form.reference", webtest.FakeFile("file", "large.png", 70)).AssertStatus(http.StatusRequestEntityTooLarge)
	metadata(member, endpoint, "form.reference", 4).AssertUnprocessable()
	metadata(member, endpoint, "form.reference", strings.Repeat("x", 65<<10)).AssertStatus(http.StatusRequestEntityTooLarge)
	image.Content = append(image.Content, make([]byte, 1024-len(image.Content))...)
	uploadFile(member, endpoint, "form.reference", image).AssertCreated()
	image.Content = append(image.Content, 0)
	uploadFile(member, endpoint, "form.reference", image).AssertUnprocessable()
}

func TestUploadsRequireAKeyedCapabilityAndCheckVisibilityBeforeDisablingWrites(t *testing.T) {
	policy := documents()
	hidden, disabled := false, false
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("ordinary"),
		forms.NewFileUpload("hidden").Upload(policy).Hidden(true),
		forms.NewFileUpload("disabled").Upload(policy).Disabled(true),
		schemas.NewSection("Files").Hidden(func(*filament.Context) (bool, error) { return hidden, nil }).
			Disabled(func(*filament.Context) (bool, error) { return disabled, nil }).
			Schema([]filament.Component{receipt(policy)}),
	})
	client := newPage(t, schemas.NewSection("Outer").Schema([]filament.Component{form}))
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	for _, component := range []string{"form.missing", "form.ordinary", "form.hidden", "form"} {
		uploadFile(client, methodsURL, component, image).AssertNotFound()
	}
	uploadFile(client, methodsURL, "form.disabled", image).AssertForbidden()
	file := uploadFile(client, methodsURL, "form.reference", image).AssertCreated().JSON[filament.UploadFile]()
	disabled = true
	uploadFile(client, methodsURL, "form.reference", image).AssertForbidden()
	metadata(client, methodsURL, "form.reference", file.Reference).AssertOK()
	hidden = true
	uploadFile(client, methodsURL, "form.reference", image).AssertNotFound()
	metadata(client, methodsURL, "form.reference", file.Reference).AssertNotFound()
}

func TestUploadsHonorPageAncestorsForEditorsAndForms(t *testing.T) {
	policy := documents()
	editor := &uploadEditor{policy: policy}
	editor.ComponentBase = filament.NewComponentBase(editor)
	hidden, disabled := false, false
	client := newPage(t, schemas.NewSection("Outer").
		Hidden(func(*filament.Context) (bool, error) { return hidden, nil }).
		Disabled(func(*filament.Context) (bool, error) { return disabled, nil }).
		Schema([]filament.Component{
			editor.Key("editor"),
			forms.NewForm("form").Schema([]filament.Component{receipt(policy)}),
		}))
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	for _, component := range []string{"editor", "form.reference"} {
		hidden, disabled = false, false
		file := uploadFile(client, methodsURL, component, image).AssertCreated().JSON[filament.UploadFile]()
		disabled = true
		uploadFile(client, methodsURL, component, image).AssertForbidden()
		metadata(client, methodsURL, component, file.Reference).AssertOK()
		hidden = true
		uploadFile(client, methodsURL, component, image).AssertNotFound()
		metadata(client, methodsURL, component, file.Reference).AssertNotFound()
	}
}

func TestUploadsResolveOnlyTheRequestedFormWhenKeysOverlap(t *testing.T) {
	policy := documents()
	client := newPage(t,
		forms.NewForm("files").Schema([]filament.Component{
			schemas.NewSection("Photos").Schema(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{forms.NewFileUpload("photo").Key("archive.photo").Upload(policy)}, nil
			}),
		}),
		forms.NewForm("files.archive").Schema([]filament.Component{
			forms.NewFileUpload("photo").Upload(policy),
			forms.NewFileUpload("other").Upload(policy),
		}),
		forms.NewForm("file"),
	)
	image := webtest.FakeImage("file", "photo.png", 8, 8)
	transfer := client.WithHeader("X-Filament-Upload", "upload")
	lookup := client.WithHeader("X-Filament-Upload", "metadata")
	const key = "files.archive.photo"
	file := transfer.Upload(methodsURL, url.Values{"form": {"files"}, "component": {key}}, image).AssertCreated().JSON[filament.UploadFile]()
	body := map[string]string{"form": "files", "component": key, "reference": file.Reference}
	lookup.PostJSON(methodsURL, body).AssertOK()
	for _, form := range []string{"files.archive", "", "unknown", "file"} {
		body["form"] = form
		lookup.PostJSON(methodsURL, body).AssertNotFound()
	}
	for _, form := range []string{"files", "unknown", "file"} {
		transfer.Upload(methodsURL, url.Values{"form": {form}, "component": {"files.archive.other"}}, image).AssertNotFound()
	}
	other := uploadFile(client, methodsURL, key, image).AssertCreated().JSON[filament.UploadFile]()
	body["form"], body["reference"] = "files.archive", other.Reference
	lookup.PostJSON(methodsURL, body).AssertOK()
}

func TestResourcePagesDecodeMultipartStateAndBindUploadsToTheRecord(t *testing.T) {
	policy := documents().AcceptUsing(func(ctx *filament.Context, _ []byte, _ string) (bool, error) {
		return ctx.String("name") == "Project", nil
	})
	form := forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("name"),
		forms.NewFileUpload("photo").Upload(policy),
	))
	projects := filament.NewResource[project]().Pages(map[string]*filament.Page{
		"history": filament.NewResourcePage("/{record}/history").Content(filament.NewSchema(form)),
	})
	client := newClient(t, filament.NewPanel("admin").Resources(projects))
	const path = "/admin/projects/11/history"
	image := webtest.FakeImage("file", "photo.png", 8, 8)
	file := client.WithHeader("X-Filament-Upload", "upload").Upload(path, url.Values{
		"component": {"form.photo"}, "state": {`{"name":" Project "}`},
	}, image).AssertCreated().JSON[filament.UploadFile]()
	lookup := client.WithHeader("X-Filament-Upload", "metadata")
	input := map[string]any{"component": "form.photo", "reference": file.Reference, "state": map[string]any{"name": "Project"}}
	lookup.PostJSON(path, input).AssertOK()
	lookup.PostJSON("/admin/projects/12/history", input).AssertNotFound()
}

func TestUploadsUseProtectedStateAndTheResolvedItemWithoutRunningChanges(t *testing.T) {
	checks := 0
	policy := documents().ScopeUsing(func(ctx *filament.Context) (string, error) {
		checks++
		if ctx.String("/owner") != "trusted" || ctx.String("name") != ctx.ItemKey() || ctx.SubjectType() == nil || ctx.String("/extra") != "" {
			t.Error("expected the item context with the protected owner and only declared fields")
		}
		if ctx.ItemKey() == "second" && ctx.ItemIndex() != 1 {
			t.Errorf("got index %d, want 1", ctx.ItemIndex())
		}
		ctx.Set("name", "changed")

		return "member", nil
	}).AcceptUsing(func(ctx *filament.Context, _ []byte, _ string) (bool, error) {
		return ctx.String("name") == ctx.ItemKey(), nil
	})
	form := forms.NewForm("form").Subject(filament.NewSubject[struct{}]()).
		FillUsing(func(*filament.Context) (any, error) { return map[string]string{"owner": "trusted"}, nil }).
		Schema([]filament.Component{
			forms.NewTextInput("owner").Disabled(true),
			forms.NewRepeater("rows").DefaultItems(0).Schema(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{
					forms.NewTextInput("name").AfterStateUpdated(func(*filament.Context) error {
						t.Error("unexpected change hook")
						return nil
					}),
					forms.NewFileUpload("photo").Key("picker").Upload(policy).StoreFiles(false),
				}, nil
			}),
		}).SubmitUsing(func(ctx *filament.Context, data map[string][]map[string]*string) error {
		reference := *data["rows"][1]["photo"]
		if _, err := ctx.Upload("rows.second.picker").Temporary(reference); web.StatusOf(err) != http.StatusNotFound {
			t.Error("a relative component key resolved during submission")
		}
		if _, err := ctx.Upload("form.rows.first.picker").Store(reference); web.StatusOf(err) != http.StatusNotFound {
			t.Error("a sibling item could store another item's file")
		}
		if _, err := ctx.Upload("form.rows.first.picker").Temporary(reference); web.StatusOf(err) != http.StatusNotFound {
			t.Error("a sibling item could process another item's file")
		}
		_, err := ctx.Upload("form.rows.second.picker").Store(reference)

		return err
	})
	client := newPage(t, form)
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	const component = "form.rows.second.picker"
	const raw = `{"owner":"forged","extra":"extra","rows":["first","second"],"rows.first.name":"first","rows.second.name":"second"}`
	uploadFile(client, methodsURL, component, image).AssertNotFound()
	file := client.WithHeader("X-Filament-Upload", "upload").Upload(methodsURL, url.Values{"component": {component}, "state": {raw}}, image).AssertCreated().JSON[filament.UploadFile]()
	state := map[string]any{"owner": "forged", "rows": []string{"first", "second"}, "rows.first.name": "first", "rows.second.name": "second"}
	request := call(component, "submit", nil, state)
	request["updated"] = []string{"rows.second.name"}
	request["reference"] = file.Reference
	lookup := client.WithHeader("X-Filament-Upload", "metadata")
	lookup.PostJSON(methodsURL, request).AssertOK()
	request["component"] = "form.rows.first.picker"
	lookup.PostJSON(methodsURL, request).AssertNotFound()
	if checks != 3 {
		t.Fatalf("got %d checks, want 3 before submission", checks)
	}
	state["rows.first.photo"] = file.Reference
	assertErrors(t, submit(client, state), "rows.first.photo")
	delete(state, "rows.first.photo")
	state["rows.second.photo"] = file.Reference
	assertSubmitted(t, submit(client, state))
}

func TestUploadsApplyTheSameInputTransformsAsMethodsBeforeCheckingVisibility(t *testing.T) {
	for _, test := range []struct {
		name   string
		except []string
		hidden bool
	}{
		{name: "trimmed", hidden: true},
		{name: "excepted", except: []string{"state.title"}},
	} {
		t.Run(test.name, func(t *testing.T) {
			form := forms.NewForm("form").Schema([]filament.Component{
				forms.NewTextInput("title"),
				schemas.NewSection("Files").Hidden(func(ctx *filament.Context) (bool, error) {
					return ctx.String("title") == "hide", nil
				}).Schema([]filament.Component{newGreeter("greeter"), receipt(documents())}),
			})
			client := laraveltest.New(t, laravel.Options{
				Packages: []laravel.Package{fileUploadPanel(form)},
				Middleware: func(stack *laravel.Middleware, _ *config.Config) {
					stack.Replace(middleware.TrimStrings{Except: test.except})
				},
			}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}), laraveltest.FakeDisk("local"))
			image := webtest.FakeImage("file", "receipt.png", 8, 8)
			file := uploadFile(client, methodsURL, "form.reference", image).AssertCreated().JSON[filament.UploadFile]()
			state := map[string]any{"title": " hide "}
			method := client.PostJSON(methodsURL, call("form.greeter", "greet", map[string]any{"greeting": "Hello"}, state))
			lookup := client.WithHeader("X-Filament-Upload", "metadata").PostJSON(methodsURL, map[string]any{
				"component": "form.reference", "state": state, "reference": file.Reference,
			})
			whole := client.WithHeader("X-Filament-Upload", "upload").Upload(methodsURL, url.Values{
				"component": {"form.reference"}, "state": {`{"title":" hide "}`},
			}, image)
			if test.hidden {
				method.AssertNotFound()
				lookup.AssertNotFound()
				whole.AssertNotFound()
			} else {
				method.AssertOK()
				lookup.AssertOK()
				whole.AssertCreated()
			}
		})
	}
}

func TestUploadsRejectMalformedStateAndKeepMethodAndUploadBodyLimits(t *testing.T) {
	client := newClient(t, uploadPanel("admin", documents()))
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	const key = "form.reference"
	whole := client.WithHeader("X-Filament-Upload", "upload")
	lookup := client.WithHeader("X-Filament-Upload", "metadata")
	whole.Upload(methodsURL, nil, image).AssertUnprocessable()
	lookup.PostJSON(methodsURL, map[string]string{"reference": "unknown"}).AssertUnprocessable()
	client.Upload(methodsURL, url.Values{"component": {key}}, image).AssertStatus(http.StatusUnsupportedMediaType)
	for _, raw := range []string{"null", `"text"`, "[]", "{", "123"} {
		whole.Upload(methodsURL, url.Values{"component": {key}, "state": {raw}}, image).AssertUnprocessable()
	}
	for _, value := range []any{nil, []string{}, "{}", 123} {
		lookup.PostJSON(methodsURL, map[string]any{"component": key, "state": value, "reference": "unknown"}).AssertUnprocessable()
	}
	large := strings.Repeat("x", 512<<10)
	whole.Upload(methodsURL, url.Values{"component": {key}, "state": {`{"text":"` + large + `"}`}}, image).AssertStatus(http.StatusRequestEntityTooLarge)
	lookup.PostJSON(methodsURL, map[string]any{"component": key, "state": map[string]string{"text": large}}).AssertStatus(http.StatusRequestEntityTooLarge)
	submit(client, map[string]any{"text": large}).AssertStatus(http.StatusRequestEntityTooLarge)
	assertUploadFiles(t, client, "local")
}

func TestUploadsExposeTransferSettingsWithoutSharingMutableConfiguration(t *testing.T) {
	upload := documents().TemporaryDisk("s3").Direct(true).MinSize(5).MaxSize(8 << 10).ChunkSize(6 << 10).ChunkSize(5 << 10)
	settings := upload.TransferSettings()
	settings.AcceptedFileTypes[0] = "application/pdf"
	*settings.MinSize = 7
	*settings.ChunkSize = 32
	want := filament.UploadTransferSettings{
		Direct: true, AcceptedFileTypes: []string{"image/png"}, MinSize: new(int64(5)), MaxSize: 8 << 10, ChunkSize: new(int64(5 << 10)),
	}
	if diff := gocmp.Diff(want, upload.TransferSettings()); diff != "" {
		t.Fatalf("transfer settings (-want +got):\n%s", diff)
	}
}

func TestUploadsKeepAttachmentsImageOnlyInEitherSetterOrder(t *testing.T) {
	allow := func(*filament.Context) (bool, error) { return true, nil }
	original := documents().AcceptedFileTypes("text/plain", "image/png")
	before := original.ForAttachments(allow)
	after := documents().ForAttachments(allow).AcceptedFileTypes("text/plain", "image/png")
	client := newPage(t,
		forms.NewForm("original").Schema([]filament.Component{receipt(original)}),
		forms.NewForm("before").Schema([]filament.Component{receipt(before)}),
		forms.NewForm("after").Schema([]filament.Component{receipt(after)}),
	)
	text := webtest.File{Field: "file", Name: "photo.png", Content: []byte("Not an image")}
	uploadFile(client, methodsURL, "original.reference", text).AssertCreated()
	assertJSONEqual(t, original.TransferSettings().AcceptedFileTypes, []string{"text/plain", "image/png"})
	for _, test := range []struct {
		key    string
		policy *filament.Upload
	}{{"before.reference", before}, {"after.reference", after}} {
		uploadFile(client, methodsURL, test.key, webtest.FakeImage("file", "photo.png", 8, 8)).AssertCreated()
		uploadFile(client, methodsURL, test.key, text).AssertUnprocessable()
		assertJSONEqual(t, test.policy.TransferSettings().AcceptedFileTypes, []string{"image/png"})
	}
}

func TestUploadsRequireOptInForNativePartsAndRejectUnknownOperations(t *testing.T) {
	client := s3UploadClient(t, uploadPanel("admin", documents().TemporaryDisk("s3").Direct(true)),
		uploadPanel("staff", multipartDocuments().RateLimit(2)))
	for _, operation := range []string{"start", "sign-part", "complete", "abort"} {
		client.WithHeader("X-Filament-Upload", operation).PostJSON(methodsURL, map[string]string{"component": "form.reference"}).AssertNotFound()
	}
	const endpoint = "/staff/edit"
	file := webtest.File{Field: "file", Name: "file.pdf", Content: []byte("%PDF-1.7\n")}
	client.WithHeader("X-Filament-Upload", "part").Upload(endpoint, nil, file).AssertNotFound()
	client.WithHeader("X-Filament-Upload", "assemble").PostJSON(endpoint, nil).AssertNotFound()
	client.WithHeader("X-Filament-Upload", "start").Upload(endpoint, nil, file).AssertStatus(http.StatusUnsupportedMediaType)
	client.WithHeader("X-Filament-Upload", "start").PostJSON(endpoint, map[string]any{"component": "form.reference", "size": 5 << 20}).AssertUnprocessable()
	client.WithHeader("X-Filament-Upload", "sign-part").PostJSON(endpoint, map[string]any{"component": "form.reference", "ticket": "unknown"}).AssertNotFound()
	client.WithHeader("X-Filament-Upload", "sign").PostJSON(endpoint, map[string]any{"component": "form.reference", "size": 42}).AssertTooManyRequests()
	client.WithHeader("X-Filament-Upload", "complete").PostJSON(endpoint, map[string]any{"component": "form.reference", "ticket": "unknown"}).AssertNotFound()
	client.WithHeader("X-Filament-Upload", "abort").PostJSON(endpoint, map[string]any{"component": "form.reference", "ticket": "unknown"}).AssertNotFound()
	uploadFile(client, endpoint, "form.reference", file).AssertTooManyRequests()
}

func TestUploadsOnS3RemainMultipartUnlessDirectIsEnabled(t *testing.T) {
	client := s3UploadClient(t,
		uploadPanel("admin", documents().TemporaryDisk("s3")),
		uploadPanel("staff", documents().Direct(true).Direct(false)),
	)
	for _, endpoint := range []string{methodsURL, "/staff/edit"} {
		client.WithHeader("X-Filament-Upload", "sign").PostJSON(endpoint, map[string]any{"component": "form.reference", "size": 8}).AssertNotFound()
		client.WithHeader("X-Filament-Upload", "finish").PostJSON(endpoint, map[string]any{"component": "form.reference", "ticket": "unknown"}).AssertNotFound()
		image := webtest.FakeImage("file", "receipt.png", 8, 8)
		file := uploadFile(client, endpoint, "form.reference", image).AssertCreated().AssertHeader("X-RateLimit-Limit", "60").JSON[filament.UploadFile]()
		metadata(client, endpoint, "form.reference", file.Reference).AssertOK().AssertHeader("X-RateLimit-Limit", "60")
	}
}

func TestUploadsPublishOnlyTheApprovedBytesFromASignedPut(t *testing.T) {
	var staged, approved, stored string
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	upload := documents().TemporaryDisk("s3").Direct(true).
		AcceptUsing(func(ctx *filament.Context, contents []byte, mimeType string) (bool, error) {
			if mimeType != "image/png" || !bytes.Equal(contents, image.Content) {
				t.Error("the check did not receive the staged image")
			}
			clear(contents)
			if approved == "" {
				return true, storage.Use("s3").Put(ctx, staged, []byte("replacement"))
			}

			return true, nil
		}).
		PreviewURLUsing(func(_ *filament.Context, file filament.UploadFile) (string, error) {
			approved = file.Path

			return "/preview", nil
		})
	form := forms.NewForm("form").Schema([]filament.Component{receipt(upload)}).
		SubmitUsing(func(ctx *filament.Context, values map[string]string) error {
			var err error
			stored, err = ctx.Upload("form.reference").Store(values["reference"])

			return err
		})
	client := s3UploadClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{form})))
	response := client.WithHeader("X-Filament-Upload", "sign").PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": len(image.Content)}).AssertOK()
	signed := response.JSON[signedUpload]()
	response.AssertExactJSON(map[string]any{"ticket": signed.Ticket, "url": signed.URL, "headers": map[string]string{}})
	link, err := url.Parse(signed.URL)
	if err != nil {
		t.Fatal(err)
	}
	if path.Dir(link.Path) != "/receipts/filament-uploads/staging" || path.Ext(link.Path) != "" || link.Query().Get("X-Amz-Expires") != "300" || link.Query().Get("X-Amz-Signature") == "" {
		t.Fatal("expected a five-minute signed URL for a staging object")
	}
	staged = strings.TrimPrefix(link.Path, "/receipts/")
	signed.put(t, image.Content)
	response = client.WithHeader("X-Filament-Upload", "finish").PostJSON(methodsURL, map[string]any{"component": "form.reference", "ticket": signed.Ticket}).AssertCreated()
	file := response.JSON[filament.UploadFile]()
	if !strings.HasPrefix(file.Reference, "tmp:") || path.Dir(approved) != "filament-uploads" || path.Ext(approved) != ".png" {
		t.Fatal("expected a temporary reference outside staging")
	}
	want := map[string]any{"reference": file.Reference, "size": len(image.Content), "mimeType": "image/png", "previewUrl": "/preview"}
	response.AssertExactJSON(want)
	client.Disk("s3").AssertContents(staged, "replacement").AssertContents(approved, string(image.Content))
	signed.put(t, []byte("replayed PUT"))
	body := map[string]any{"reference": file.Reference}
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK().AssertExactJSON(want)
	assertSubmitted(t, submit(client, body))
	client.Disk("local").AssertContents(stored, string(image.Content))
}

func TestUploadsStillAllowWholeFilesWhenMultipartIsEnabled(t *testing.T) {
	upload := multipartDocuments().MinSize(1)
	client := s3UploadClient(t, uploadPanel("admin", upload))
	sign := client.WithHeader("X-Filament-Upload", "sign")
	sign.PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": 1023}).AssertUnprocessable()
	file := webtest.File{Field: "file", Name: "file.pdf", Content: append([]byte("%PDF-1.7\n"), make([]byte, 1024-9)...)}
	uploadFile(client, methodsURL, "form.reference", file).AssertCreated()
	signed := sign.PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": len(file.Content)}).AssertOK().JSON[signedUpload]()
	signed.put(t, file.Content)
	body := map[string]any{"component": "form.reference", "ticket": signed.Ticket}
	client.WithHeader("X-Filament-Upload", "complete").PostJSON(methodsURL, body).AssertNotFound()
	client.WithHeader("X-Filament-Upload", "finish").PostJSON(methodsURL, body).AssertCreated()
}

func TestUploadsCheckDirectSizesAndContentsBeforeIssuingAReference(t *testing.T) {
	checks := 0
	upload := documents().TemporaryDisk("s3").Direct(true).AcceptUsing(func(*filament.Context, []byte, string) (bool, error) {
		checks++

		return false, nil
	})
	client := s3UploadClient(t, uploadPanel("admin", upload))
	sign := client.WithHeader("X-Filament-Upload", "sign")
	finish := client.WithHeader("X-Filament-Upload", "finish")
	for _, operation := range []string{"", "multipart", "metadata"} {
		client.WithHeader("X-Filament-Upload", operation).PostJSON(methodsURL, map[string]string{"component": "form.reference", "reference": "unknown"}).AssertNotFound()
	}
	for _, size := range []any{nil, 0, -1, 1.5, "1", true} {
		sign.PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": size}).AssertUnprocessable()
	}
	for _, ticket := range []any{nil, "", " ", 4, false} {
		finish.PostJSON(methodsURL, map[string]any{"component": "form.reference", "ticket": ticket}).AssertUnprocessable()
	}
	sign.PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": 1025}).AssertStatus(http.StatusRequestEntityTooLarge)
	finish.PostJSON(methodsURL, map[string]any{"component": "form.reference", "ticket": "invalid"}).AssertNotFound()
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	signed := sign.PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": len(image.Content)}).AssertOK().JSON[signedUpload]()
	body := map[string]any{"component": "form.reference", "ticket": signed.Ticket}
	finish.PostJSON(methodsURL, body).AssertNotFound()
	signed.put(t, make([]byte, 1025))
	finish.PostJSON(methodsURL, body).AssertStatus(http.StatusRequestEntityTooLarge)
	signed.put(t, append(slices.Clone(image.Content), 0))
	finish.PostJSON(methodsURL, body).AssertUnprocessable()
	signed.put(t, bytes.Repeat([]byte("x"), len(image.Content)))
	finish.PostJSON(methodsURL, body).AssertUnprocessable()
	signed.put(t, image.Content)
	finish.PostJSON(methodsURL, body).AssertUnprocessable()
	if checks != 1 {
		t.Fatalf("got %d custom checks, want one for the matching PNG", checks)
	}
}

func TestUploadsReauthorizeAndBindTheDirectTicketToItsScopePanelNameSizeAndExpiry(t *testing.T) {
	const endpoint = methodsURL + "?team=42"
	owner := "member"
	var existing string
	authorize := func(ctx *filament.Context) (string, error) {
		if ctx.Request().URL.Query().Get("team") != "42" {
			return "", nil
		}

		return owner, nil
	}
	upload := documents().ScopeUsing(authorize).Direct(true).TemporaryDisk("s3").Disk("s3").
		ResolveExistingUsing(func(*filament.Context, string) (string, error) { return existing, nil })
	avatars := filament.NewUpload("avatars").TemporaryDisk("s3").Direct(true).ScopeUsing(authorize).MaxSize(1).AcceptedFileTypes("image/png")
	client := s3UploadClient(t, uploadPanel("admin", upload, avatars), uploadPanel("staff", upload)).FreezeSecond()
	sign := client.WithHeader("X-Filament-Upload", "sign")
	finish := client.WithHeader("X-Filament-Upload", "finish")
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	request := map[string]any{"component": "form.reference", "size": len(image.Content)}
	sign.PostJSON(methodsURL, request).AssertForbidden()
	signed := sign.PostJSON(endpoint, request).AssertOK().JSON[signedUpload]()
	signed.put(t, image.Content)
	body := map[string]any{"component": "form.reference", "ticket": signed.Ticket}
	finish.PostJSON(methodsURL, body).AssertForbidden()
	finish.PostJSON("/staff/edit?team=42", body).AssertNotFound()
	finish.PostJSON("/admin/other?team=42", body).AssertNotFound()
	for _, component := range []string{"form.sibling", "form.avatar"} {
		finish.PostJSON(endpoint, map[string]string{"component": component, "ticket": signed.Ticket}).AssertNotFound()
	}
	owner = "another"
	finish.PostJSON(endpoint, body).AssertNotFound()
	owner = "member"
	link, err := url.Parse(signed.URL)
	if err != nil {
		t.Fatal(err)
	}
	existing = strings.TrimPrefix(link.Path, "/receipts/")
	for _, reference := range []string{signed.Ticket, existing, "receipt-42", "tmp:" + path.Base(existing)} {
		metadata(client, endpoint, "form.reference", reference).AssertNotFound()
	}
	finish.PostJSON(endpoint, map[string]any{"component": "form.reference", "ticket": signed.Ticket + "x"}).AssertNotFound()
	finish.Travel(5*time.Minute-time.Second).PostJSON(endpoint, body).AssertCreated()
	finish.Travel(time.Second).PostJSON(endpoint, body).AssertNotFound()
}

func TestUploadsThrottleTheDispatchedOperationPerClientPanelAndName(t *testing.T) {
	upload := documents().TemporaryDisk("s3").Direct(true).RateLimit(3).RateLimit(1).MetadataRateLimit(1).MetadataRateLimit(2)
	avatars := filament.NewUpload("avatars").ScopeUsing(func(*filament.Context) (string, error) { return "member", nil }).
		MaxSize(1).AcceptedFileTypes("image/png").RateLimit(1)
	client := s3UploadClient(t, uploadPanel("admin", upload, avatars), uploadPanel("staff", upload))
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	sign := client.WithHeader("X-Filament-Upload", "sign")
	request := map[string]any{"component": "form.reference", "size": len(image.Content)}
	signed := sign.PostJSON(methodsURL, request).AssertOK().AssertHeader("X-RateLimit-Limit", "1").JSON[signedUpload]()
	sign.PostJSON(methodsURL+"?team=42", request).AssertTooManyRequests().AssertHeaderPresent("Retry-After")
	signed.put(t, image.Content)
	file := client.WithHeader("X-Filament-Upload", "finish").PostJSON(methodsURL, map[string]any{"component": "form.reference", "ticket": signed.Ticket}).AssertCreated().JSON[filament.UploadFile]()
	uploadFile(client, methodsURL, "form.reference", image).AssertTooManyRequests()
	uploadFile(client, "/admin/other", "form.sibling", image).AssertTooManyRequests()
	body := map[string]string{"reference": file.Reference}
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK().AssertHeader("X-RateLimit-Limit", "2")
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK()
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertTooManyRequests()
	uploadFile(client, "/staff/edit", "form.reference", image).AssertCreated()
	uploadFile(client, "/staff/edit", "form.reference", image).AssertTooManyRequests()
	sign.Upload("/staff/edit", nil, image).AssertStatus(http.StatusUnsupportedMediaType)
	uploadFile(client, methodsURL, "form.avatar", image).AssertCreated()
	uploadFile(client.WithIP("192.0.2.7"), methodsURL, "form.reference", image).AssertCreated()
}

func TestUploadsRequireSameOriginOrAValidCSRFToken(t *testing.T) {
	client := newClient(t, uploadPanel("admin", documents()))
	page := client.Get("/admin/edit").AssertOK()

	// `Response.Cookie()` decrypts the value, but the browser sends it encrypted.
	var token string
	for _, header := range page.Header.Values("Set-Cookie") {
		if sent, err := http.ParseSetCookie(header); err == nil && sent.Name == "XSRF-TOKEN" {
			token = cookie.Unescape(sent.Value)
		}
	}
	if token == "" {
		t.Fatal("the panel did not issue an XSRF-TOKEN cookie")
	}

	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	withoutOrigin := client.WithHeader("Sec-Fetch-Site", "")
	deniedClients := []*laraveltest.Client{
		withoutOrigin,
		withoutOrigin.WithHeader("X-XSRF-TOKEN", "invalid"),
		client.WithHeader("Sec-Fetch-Site", "cross-site"),
	}
	for _, denied := range deniedClients {
		uploadFile(denied, methodsURL, "form.reference", image).AssertStatus(403)
	}
	assertUploadFiles(t, client, "local")

	withToken := withoutOrigin.WithHeader("X-XSRF-TOKEN", token)
	file := uploadFile(withToken, methodsURL, "form.reference", image).AssertCreated().JSON[filament.UploadFile]()
	uploadFile(client, methodsURL, "form.reference", image).AssertCreated()
	body := map[string]string{"reference": file.Reference}
	metadata(withToken, methodsURL, "form.reference", body["reference"]).AssertOK()
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK()
	for _, denied := range deniedClients {
		metadata(denied, methodsURL, "form.reference", body["reference"]).AssertStatus(403)
	}
}

func TestUploadsPreserveClientCancellationDuringAuthorization(t *testing.T) {
	var cancel context.CancelFunc
	upload := documents().ScopeUsing(func(ctx *filament.Context) (string, error) {
		// Laravel cancels the request's context asynchronously.
		cancel()
		<-ctx.Done()

		return "", fmt.Errorf("authorizing upload: %w", ctx.Err())
	})
	client := newClient(t, uploadPanel("admin", upload)).WithContext(func(ctx context.Context) context.Context {
		ctx, cancel = context.WithCancel(ctx)

		return ctx
	})
	uploadFile(client, methodsURL, "form.reference", webtest.FakeImage("file", "receipt.png", 8, 8)).AssertStatus(499).AssertNothingReported()
}

func TestUploadsCanRetryAfterATemporaryWriteFails(t *testing.T) {
	client := newClient(t, uploadPanel("admin", documents()))
	disk := client.Disk("local")
	if err := disk.Put(client.Context(), "filament-uploads", []byte("not a directory")); err != nil {
		t.Fatal(err)
	}
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	uploadFile(client, methodsURL, "form.reference", image).AssertServerError().AssertDontSee("filament-uploads").AssertDontSee("tmp:")
	if err := disk.Delete(client.Context(), "filament-uploads"); err != nil {
		t.Fatal(err)
	}
	file := uploadFile(client, methodsURL, "form.reference", image).AssertCreated().JSON[filament.UploadFile]()
	metadata(client, methodsURL, "form.reference", file.Reference).AssertOK()
}

func TestUploadsRecheckWhetherTheReceiptFieldIsEditableOnSubmit(t *testing.T) {
	editable := false
	upload := documents().ScopeUsing(func(ctx *filament.Context) (string, error) {
		if ctx.SubjectType() == nil || ctx.Get("editable") != nil {
			t.Error("expected the bound subject and only declared state")
		}
		query := ctx.Request().URL.Query()
		if !editable || query.Get("expense") != "42" || query.Get("line") != "3" {
			return "", nil
		}

		return "member:expense:42:line:3:receipt", nil
	})
	var stored string
	client := uploadStoreClient(t, upload, &stored)
	const selectors = "?expense=42&line=3"
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	uploadFile(client, methodsURL+selectors, "form.reference", image).AssertForbidden()
	assertUploadFiles(t, client, "local")
	editable = true
	file := uploadFile(client, methodsURL+selectors, "form.reference", image).AssertCreated().JSON[filament.UploadFile]()
	body := map[string]any{"reference": file.Reference, "editable": true}
	metadata(client, methodsURL+selectors, "form.reference", body["reference"]).AssertOK()
	editable = false
	client.PostJSON(methodsURL+selectors, call("form", "submit", nil, body)).AssertForbidden()
	metadata(client, methodsURL+selectors, "form.reference", body["reference"]).AssertForbidden()
	uploadFile(client, methodsURL+selectors, "form.reference", image).AssertForbidden()
	client.Disk("local").AssertMissing("uploads")
	editable = true
	assertSubmitted(t, client.PostJSON(methodsURL+selectors, call("form", "submit", nil, body)))
	client.Disk("local").AssertContents(stored, string(image.Content))
}

func TestUploadsBindReferencesToTheOwnerNameAndExpiry(t *testing.T) {
	owner := "member"
	authorize := func(ctx *filament.Context) (string, error) {
		if ctx.Request().URL.Query().Get("team") != "42" {
			return "", nil
		}

		return owner, nil
	}
	client := newClient(t, uploadPanel("admin",
		documents().ScopeUsing(authorize).ExpiresAfter(time.Minute),
		filament.NewUpload("avatars").ScopeUsing(authorize).MaxSize(1).AcceptedFileTypes("image/png"),
	)).FreezeSecond()
	const endpoint = methodsURL + "?team=42"
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	image.Name = "../../private.php"
	response := uploadFile(client, endpoint, "form.reference", image).AssertCreated()
	reference := response.JSON[filament.UploadFile]().Reference
	if !strings.HasPrefix(reference, "tmp:") || strings.Contains(reference, "member") {
		t.Fatalf("got %q, want an opaque temporary reference", reference)
	}
	want := map[string]any{"reference": reference, "size": len(image.Content), "mimeType": "image/png"}
	response.AssertExactJSON(want)
	body := map[string]string{"component": "form.reference", "reference": reference, "owner": "member"}
	lookup := client.WithHeader("X-Filament-Upload", "metadata")
	lookup.PostJSON(endpoint, body).AssertOK().AssertExactJSON(want)
	lookup.PostJSON(methodsURL, body).AssertForbidden()
	lookup.PostJSON("/admin/other?team=42", body).AssertNotFound()
	metadata(client, endpoint, "form.avatar", reference).AssertNotFound()
	metadata(client, endpoint, "form.sibling", reference).AssertNotFound()
	owner = "another"
	lookup.PostJSON(endpoint, body).AssertNotFound()
	owner = "member"
	metadata(client, endpoint, "form.reference", reference+"x").AssertNotFound()
	metadata(client.Travel(time.Minute), endpoint, "form.reference", body["reference"]).AssertNotFound()
}

func TestUploadsUseTheCurrentPanelForURLsResolutionAndFormHandoff(t *testing.T) {
	accepted := true
	upload := documents().AcceptUsing(func(*filament.Context, []byte, string) (bool, error) { return accepted, nil })
	page := filament.NewPage("edit").Content([]filament.Component{
		forms.NewForm("form").Schema([]filament.Component{receipt(upload)}).
			SubmitUsing(func(ctx *filament.Context, values map[string]string) error {
				_, err := ctx.Upload("form.reference").Temporary(values["reference"])

				return err
			}),
	})
	client := newClient(t,
		filament.NewPanel("admin").Pages(page),
		filament.NewPanel("staff").Path("/desk").Pages(page),
	)
	client.Get("/desk/edit?team=42&record=a%2Fb").AssertOK().
		AssertProp("page.methodsUrl", "/desk/edit?team=42&record=a%2Fb")
	file := uploadFile(client, methodsURL, "form.reference", webtest.FakeImage("file", "receipt.png", 8, 8)).AssertCreated().JSON[filament.UploadFile]()
	body := map[string]any{"reference": file.Reference}
	metadata(client, "/desk/edit", "form.reference", body["reference"]).AssertNotFound()
	client.PostJSON("/desk/edit", map[string]any{"component": "form", "method": "submit", "state": body}).AssertNotFound()
	assertSubmitted(t, submit(client, body))
	accepted = false
	submit(client, body).AssertNotFound()
}

func TestUploadsOmitBlankPreviewOpenThumbnailAndDownloadURLsIndependently(t *testing.T) {
	preview, open, thumbnail, download := "", "/open", "/thumbnail", ""
	upload := documents().
		PreviewURLUsing(func(*filament.Context, filament.UploadFile) (string, error) { return preview, nil }).
		GetOpenableFileURLUsing(func(*filament.Context, filament.UploadFile) (string, error) { return open, nil }).
		ThumbnailURLUsing(func(*filament.Context, filament.UploadFile) (string, error) { return thumbnail, nil }).
		GetDownloadableFileURLUsing(func(*filament.Context, filament.UploadFile) (string, error) { return download, nil })
	client := newClient(t, uploadPanel("admin", upload))
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	response := uploadFile(client, methodsURL, "form.reference", image).AssertCreated()
	reference := response.JSON[filament.UploadFile]().Reference
	body := map[string]string{"reference": reference}
	want := map[string]any{"reference": reference, "size": len(image.Content), "mimeType": "image/png", "thumbnailUrl": thumbnail, "openUrl": open}
	response.AssertExactJSON(want)
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK().AssertExactJSON(want)

	thumbnail = ""
	delete(want, "thumbnailUrl")
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK().AssertExactJSON(want)
	preview, thumbnail, download = "/preview", "\t\uFEFF ", " "
	want["previewUrl"] = preview
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK().AssertExactJSON(want)
	preview, open, download = " ", "\u00a0", "/download"
	delete(want, "previewUrl")
	delete(want, "openUrl")
	want["downloadUrl"] = download
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK().AssertExactJSON(want)
}

func TestUploadsOnlyResolveAndLinkAuthorizedExistingFiles(t *testing.T) {
	const name = "personal/receipt.txt"
	const identifier = "s6_Y7Dp6A-9g"
	allowed := true
	links := 0
	upload := documents().Disk("public").
		ResolveExistingUsing(func(ctx *filament.Context, reference string) (string, error) {
			if reference == "unavailable" {
				return "", web.Errorf(http.StatusNotFound, "Could not open %s", name)
			}
			if allowed && reference == identifier && ctx.UploadScope() == "member" {
				return name, nil
			}

			return "", nil
		}).
		PreviewURLUsing(func(_ *filament.Context, file filament.UploadFile) (string, error) {
			links++
			if file.Path != name || !file.ExpiresAt.IsZero() {
				t.Errorf("got %q, want an existing %q", file.Path, name)
			}

			return "/preview", nil
		}).
		GetOpenableFileURLUsing(func(_ *filament.Context, file filament.UploadFile) (string, error) {
			links++

			return "/open/" + file.Reference, nil
		}).
		ThumbnailURLUsing(func(_ *filament.Context, file filament.UploadFile) (string, error) {
			links++

			return "/thumbnail/" + file.Reference, nil
		}).
		GetDownloadableFileURLUsing(func(*filament.Context, filament.UploadFile) (string, error) {
			links++

			return "/download", nil
		})
	var stored string
	form := forms.NewForm("form").Schema([]filament.Component{receipt(upload)}).
		SubmitUsing(func(ctx *filament.Context, values map[string]string) error {
			if _, err := ctx.Upload("form.reference").Temporary(values["reference"]); web.StatusOf(err) != http.StatusNotFound {
				t.Errorf("got %v, want the temporary handoff to reject an existing file", err)
			}
			var err error
			stored, err = ctx.Upload("form.reference").Store(values["reference"])

			return err
		})
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{form})))
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	if err := client.Disk("public").Put(client.Context(), name, image.Content); err != nil {
		t.Fatal(err)
	}
	body := map[string]any{"reference": identifier}
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK().AssertExactJSON(map[string]any{
		"reference": identifier, "size": len(image.Content), "mimeType": "image/png",
		"previewUrl": "/preview", "openUrl": "/open/" + identifier, "thumbnailUrl": "/thumbnail/" + identifier, "downloadUrl": "/download",
	})
	assertSubmitted(t, submit(client, body))
	if stored != name {
		t.Fatalf("got %q, want %q", stored, name)
	}
	metadata(client, methodsURL, "form.reference", "unavailable").AssertNotFound().AssertDontSee(name)
	metadata(client, methodsURL, "form.reference", name).AssertNotFound()
	if err := client.Disk("public").Delete(client.Context(), name); err != nil {
		t.Fatal(err)
	}
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertNotFound()
	submit(client, body).AssertNotFound()
	if err := client.Disk("public").Put(client.Context(), name, image.Content); err != nil {
		t.Fatal(err)
	}
	allowed = false
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertNotFound()
	submit(client, body).AssertNotFound()
	if links != 4 || stored != "" {
		t.Fatalf("got %d links and %q after denial, want only the four authorized links and no path", links, stored)
	}
}

func TestUploadsRejectNonCanonicalAndReservedExistingPaths(t *testing.T) {
	var temporary, existing, stored string
	lookups, links := 0, 0
	link := func(_ *filament.Context, file filament.UploadFile) (string, error) {
		if !file.ExpiresAt.IsZero() {
			temporary = file.Path
		}
		links++

		return "/receipt", nil
	}
	upload := documents().PreviewURLUsing(link).GetDownloadableFileURLUsing(link).
		Disk(func(*filament.Context) (string, error) {
			lookups++

			return "public", nil
		}).
		ResolveExistingUsing(func(*filament.Context, string) (string, error) { return existing, nil })
	client := uploadStoreClient(t, upload, &stored)
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	image.Name = "private-invoice.php"
	uploadFile(client, methodsURL, "form.reference", image).AssertCreated()
	if path.Dir(temporary) != "filament-uploads" || strings.Contains(temporary, "private-invoice") || path.Ext(temporary) != ".png" {
		t.Fatalf("got %q, want a generated temporary key with the detected .png extension", temporary)
	}
	client.Disk("local").AssertContents(temporary, string(image.Content))

	reserved := "Filament-Uploads/" + path.Base(temporary)
	for _, name := range []string{"x", "a/b", reserved} {
		if err := client.Disk("public").Put(client.Context(), name, image.Content); err != nil {
			t.Fatal(err)
		}
	}

	body := map[string]any{"reference": "receipt-42"}
	links = 0
	for _, name := range []string{"../x", "/x", "a//b", `a\b`, reserved} {
		existing = name
		metadata(client, methodsURL, "form.reference", body["reference"]).AssertNotFound()
		submit(client, body).AssertNotFound()
		if lookups != 0 || links != 0 || stored != "" {
			t.Fatalf("for %q got %d disk lookups, %d links and %q, want no disk, links or stored path", name, lookups, links, stored)
		}
		assertUploadFiles(t, client, "public", "x", "a/b", reserved)
	}
	assertUploadFiles(t, client, "local", temporary)

	for _, name := range []string{"x", "a/b"} {
		existing = name
		lookups = 0
		metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK().
			AssertJSONPath("previewUrl", "/receipt").AssertJSONPath("downloadUrl", "/receipt")
		assertSubmitted(t, submit(client, body))
		if lookups != 2 || stored != name {
			t.Fatalf("got %d disk lookups and %q, want two lookups and %q", lookups, stored, name)
		}
	}
	assertUploadFiles(t, client, "public", "x", "a/b", reserved)
}

func TestUploadsCanBeProcessedAndCopiedAgainAfterAFailedSubmit(t *testing.T) {
	owner := "member"
	upload := documents().Disk("public").Directory("receipts").
		ScopeUsing(func(ctx *filament.Context) (string, error) {
			if ctx.Request().Header.Get("X-Filament-Upload") == "" && ctx.String("reference") == "" {
				t.Error("the scope callback missed the submitted reference")
			}

			return owner, nil
		})
	var temporary, stored string
	form := forms.NewForm("form").Schema([]filament.Component{receipt(upload)}).
		SubmitUsing(func(ctx *filament.Context, values map[string]string) error {
			file, err := ctx.Upload("form.reference").Temporary(values["reference"])
			if err != nil {
				return err
			}
			temporary = file.Path
			stored, err = ctx.Upload("form.reference").Store(values["reference"])

			return err
		})
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{form})))
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	file := uploadFile(client, methodsURL, "form.reference", image).AssertCreated().JSON[filament.UploadFile]()
	body := map[string]any{"reference": file.Reference}
	owner = "another"
	submit(client, body).AssertNotFound()
	owner = "member"
	disk := client.Disk("public")
	if err := disk.Put(client.Context(), "receipts", []byte("not a directory")); err != nil {
		t.Fatal(err)
	}
	submit(client, body).AssertServerError().AssertDontSee("receipts/")
	client.Disk("local").AssertContents(temporary, string(image.Content))
	if err := disk.Delete(client.Context(), "receipts"); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, submit(client, body))
	if path.Dir(stored) != "receipts" || path.Ext(stored) != ".png" {
		t.Fatalf("got %q, want a generated PNG name", stored)
	}
	first := stored
	assertSubmitted(t, submit(client, body))
	if first == stored {
		t.Fatal("a later copy overwrote the first one")
	}
	disk.AssertContents(first, string(image.Content)).AssertContents(stored, string(image.Content))
	client.Disk("local").AssertExists(temporary)
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK()
	if err := client.Disk("local").Delete(client.Context(), temporary); err != nil {
		t.Fatal(err)
	}
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertNotFound()
	submit(client, body).AssertNotFound()
}

func TestUploadsResolveAndValidatePermanentSettingsOnlyWhenNeeded(t *testing.T) {
	disk, directory := "unknown", "receipts"
	calls := 0
	setting := func(value *string) func(*filament.Context) (string, error) {
		return func(ctx *filament.Context) (string, error) {
			calls++
			if ctx.Request() == nil || ctx.Get("private") != nil || ctx.SubjectType() == nil {
				t.Error("the setting did not receive an isolated upload context")
			}
			ctx.Set("private", true)

			return *value, nil
		}
	}
	var stored, existing string
	upload := documents().Disk("local").Disk(setting(&disk)).
		Directory("uploads").Directory(setting(&directory)).
		ResolveExistingUsing(func(*filament.Context, string) (string, error) { return existing, nil })
	client := uploadStoreClient(t, upload, &stored)
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	file := uploadFile(client, methodsURL, "form.reference", image).AssertCreated().JSON[filament.UploadFile]()
	body := map[string]any{"reference": file.Reference}
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK()
	if calls != 0 {
		t.Fatal("permanent settings ran before storing a file")
	}
	submit(client, body).AssertServerError()
	disk, directory = "public", "filament-uploads/other"
	submit(client, body).AssertServerError()
	directory = "owner/receipts"
	assertSubmitted(t, submit(client, body))
	if path.Dir(stored) != "owner/receipts" {
		t.Fatalf("got %q, want the current directory", stored)
	}
	client.Disk("public").AssertContents(stored, string(image.Content))

	existing = stored
	directory = "../other"
	body["reference"] = "receipt-42"
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK()
	disk = "local"
	submit(client, body).AssertNotFound()
	disk = "public"
	assertSubmitted(t, submit(client, body))
	if stored != existing {
		t.Fatalf("got %q, want the existing path %q", stored, existing)
	}
}

func TestUploadsApplyCustomChecksBeforeWritingAndOnEveryRead(t *testing.T) {
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	accepted := false
	upload := documents().ScopeUsing(func(ctx *filament.Context) (string, error) {
		ctx.Set("private", true)

		return "member", nil
	}).AcceptUsing(func(ctx *filament.Context, contents []byte, mimeType string) (bool, error) {
		if ctx.Request() == nil || ctx.Get("private") != nil || ctx.SubjectType() == nil {
			t.Error("the check did not receive an isolated upload context")
		}
		if mimeType != "image/png" || !bytes.Equal(contents, image.Content) {
			t.Error("the check did not receive the original PNG bytes and detected MIME type")
		}
		clear(contents)

		return accepted, nil
	}).ResolveExistingUsing(func(*filament.Context, string) (string, error) { return "receipt.txt", nil })
	var stored string
	client := uploadStoreClient(t, upload, &stored)
	uploadFile(client, methodsURL, "form.reference", webtest.File{Field: "file", Name: "fake.png", Content: []byte("text")}).AssertUnprocessable()
	uploadFile(client, methodsURL, "form.reference", image).AssertUnprocessable()
	client.Disk("local").AssertMissing("filament-uploads")
	accepted = true
	file := uploadFile(client, methodsURL, "form.reference", image).AssertCreated().JSON[filament.UploadFile]()
	if err := client.Disk("local").Put(client.Context(), "receipt.txt", image.Content); err != nil {
		t.Fatal(err)
	}
	for _, reference := range []string{file.Reference, "existing"} {
		body := map[string]any{"reference": reference}
		metadata(client, methodsURL, "form.reference", body["reference"]).AssertOK()
		accepted = false
		submit(client, body).AssertNotFound()
		metadata(client, methodsURL, "form.reference", body["reference"]).AssertNotFound()
		accepted = true
	}
	client.Disk("local").AssertMissing("uploads")
	assertSubmitted(t, submit(client, map[string]any{"reference": file.Reference}))
	client.Disk("local").AssertContents(stored, string(image.Content))
}

func TestUploadsStreamOnlyTheBytesCheckedBeforeResolvingTheDestination(t *testing.T) {
	var temporary filament.UploadFile
	upload := documents().PreviewURLUsing(func(_ *filament.Context, file filament.UploadFile) (string, error) {
		temporary = file

		return "", nil
	}).Directory(func(ctx *filament.Context) (string, error) {
		return "receipts", temporary.Disk.Put(ctx, temporary.Path, []byte("replacement"))
	})
	var stored string
	client := uploadStoreClient(t, upload, &stored)
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	file := uploadFile(client, methodsURL, "form.reference", image).AssertCreated().JSON[filament.UploadFile]()
	assertSubmitted(t, submit(client, map[string]any{"reference": file.Reference}))
	client.Disk("local").AssertContents(stored, string(image.Content)).AssertContents(temporary.Path, "replacement")
}

func TestUploadsWriteOnlyTheBytesCheckedAtSubmission(t *testing.T) {
	var temporary filament.UploadFile
	upload := documents().PreviewURLUsing(func(_ *filament.Context, file filament.UploadFile) (string, error) {
		temporary = file

		return "", nil
	}).AcceptUsing(func(ctx *filament.Context, contents []byte, mimeType string) (bool, error) {
		if temporary.Path != "" {
			return true, temporary.Disk.Put(ctx, temporary.Path, []byte("replacement"))
		}

		return true, nil
	})
	var stored string
	client := uploadStoreClient(t, upload, &stored)
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	file := uploadFile(client, methodsURL, "form.reference", image).AssertCreated().JSON[filament.UploadFile]()
	body := map[string]any{"reference": file.Reference}
	assertSubmitted(t, submit(client, body))
	client.Disk("local").AssertContents(stored, string(image.Content)).AssertContents(temporary.Path, "replacement")
	metadata(client, methodsURL, "form.reference", body["reference"]).AssertNotFound()
	submit(client, body).AssertNotFound()
}

func TestUploadsNamePermanentFilesFromDetectedTypesOnly(t *testing.T) {
	replaced := func(*filament.Context) (string, error) {
		t.Error("a replaced callback ran")

		return "", nil
	}
	upload := documents().Disk(replaced).Disk("local").Directory(replaced).Directory("receipts").
		AcceptedFileTypes("image/png", "image/jpeg", "image/gif", "image/webp", "application/pdf", "text/plain", "application/json",
			"image/bmp", "image/avif", "image/x-icon", "text/html", "application/octet-stream")
	var stored string
	client := uploadStoreClient(t, upload, &stored)
	for _, test := range []struct {
		contents, mimeType, extension string
	}{
		{"\x89PNG\r\n\x1a\n", "image/png", ".png"},
		{"\xff\xd8\xff\xe0", "image/jpeg", ".jpg"},
		{"GIF89a", "image/gif", ".gif"},
		{"RIFF\x00\x00\x00\x00WEBPVP8 ", "image/webp", ".webp"},
		{"%PDF-1.7\n", "application/pdf", ".pdf"},
		{"receipt", "text/plain", ".txt"},
		{`{"receipt":42}`, "application/json", ".json"},
		{"BM" + strings.Repeat("\x00", 12) + "\x28\x00\x00\x00", "image/bmp", ".bmp"},
		{"\x00\x00\x00\x18ftypavif\x00\x00\x00\x00avifmif1", "image/avif", ".avif"},
		{"\x00\x00\x01\x00\x01\x00\x10\x10", "image/x-icon", ".ico"},
		{"<html><title>Receipt</title></html>", "text/html", ""},
		{"\x00\xff\x00\xff", "application/octet-stream", ""},
	} {
		image := webtest.File{Field: "file", Name: "original.php", Content: []byte(test.contents)}
		file := uploadFile(client, methodsURL, "form.reference", image).AssertCreated().JSON[filament.UploadFile]()
		assertSubmitted(t, submit(client, map[string]any{"reference": file.Reference}))
		if file.MIMEType != test.mimeType || path.Ext(stored) != test.extension || strings.Contains(stored, "original") {
			t.Errorf("got %q stored as %q, want %q with extension %q", file.MIMEType, stored, test.mimeType, test.extension)
		}
	}
}

func TestUploadsAcceptOnlySimpleUniqueStemsForNewCheckedCopies(t *testing.T) {
	photo := webtest.FakeImage("file", "invoice.png", 8, 8)
	photo.Name = "invoice.php"
	var reference, stored, stem string
	var failure error
	calls := 0
	policy := documents().Disk("public").Directory("receipts").
		ResolveExistingUsing(func(ctx *filament.Context, reference string) (string, error) {
			if reference == "saved" && ctx.UploadScope() == "member" {
				return "receipts/A.png", nil
			}

			return "", nil
		}).
		GetUploadedFileNameForStorageUsing(func(ctx *filament.Context, file filament.UploadFile) (string, error) {
			calls++
			if ctx.SubjectType() == nil || file.Reference != reference || file.Size != int64(len(photo.Content)) || file.MIMEType != "image/png" || file.ExpiresAt.IsZero() {
				t.Error("expected the upload context and checked temporary file")
			}

			return stem, failure
		})
	client := uploadStoreClient(t, policy, &stored)
	reference = uploadFile(client, methodsURL, "form.reference", photo).AssertCreated().JSON[filament.UploadFile]().Reference
	metadata(client, methodsURL, "form.reference", reference).AssertOK()
	submit(client, map[string]any{"reference": "missing"}).AssertNotFound()
	if calls != 0 {
		t.Fatal("the name callback ran before a checked copy")
	}
	state := map[string]any{"reference": reference}
	for _, stem = range []string{"", "a.b", "../path", "a/b", `a\b`, "a b", "é", strings.Repeat("a", 129)} {
		submit(client, state).AssertServerError()
	}
	stem, failure = "A", web.Errorf(http.StatusForbidden, "Denied")
	submit(client, state).AssertForbidden()
	assertUploadFiles(t, client, "public")
	failure = nil
	for _, stem = range []string{"file_1-" + strings.Repeat("a", 121), "A"} {
		assertSubmitted(t, submit(client, state))
		if want := "receipts/" + stem + ".png"; stored != want {
			t.Fatalf("got %q, want %q", stored, want)
		}
		client.Disk("public").AssertContents(stored, string(photo.Content))
	}
	before := calls
	assertSubmitted(t, submit(client, map[string]any{"reference": "saved"}))
	if calls != before || stored != "receipts/A.png" {
		t.Fatal("the existing file was renamed")
	}
	if err := client.Disk("public").Put(client.Context(), stored, []byte("reserved")); err != nil {
		t.Fatal(err)
	}
	submit(client, state).AssertServerError()
	client.Disk("public").AssertContents("receipts/A.png", "reserved")
}
