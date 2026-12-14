package filament_test

import (
	"bytes"
	"errors"
	"fmt"
	"image"
	"image/jpeg"
	"math"
	"net/http"
	"net/url"
	"strings"
	"testing"

	"go.laravel.com/web"
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func fileUploadPanel(form *forms.Form) *filament.Panel {
	return filament.NewPanel("admin").Pages(filament.NewPage("edit").Schema([]filament.Component{form}))
}

func TestFileUploadsUseThePageURLAndReplaceSettingsIndependently(t *testing.T) {
	upload := documents().AcceptedMIMETypes("image/png", "image/jpeg")
	options := &forms.FileUploadImage{
		Editor: true, Circle: true, AspectRatio: 1, IgnoreExifOrientation: true,
		MinWidth: 32, MaxWidth: 128, MinHeight: 32, MaxHeight: 128,
		ResizeWidth: 64, ResizeHeight: 64, ResizeMode: "cover", Upscale: true,
		ViewportWidth: 300, ViewportHeight: 200, FillColor: "#fff",
	}
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("avatar").Upload(filament.NewUpload("old")).Upload(upload).Layout("avatar").Image(options).Image(nil),
		forms.NewFileUpload("photos").Upload(upload).Multiple(true).
			Image(&forms.FileUploadImage{ResizeMode: "invalid"}).Image(options).
			MinFiles(1).AppendFiles(false).Reorderable(true).Pasteable(false).
			Previewable(false).Removable(false).Openable(true).Downloadable(true).
			Placeholder("Choose photos").UploadingMessage(func(ctx *filament.Context) (string, error) {
			return "Sending to " + ctx.Request().URL.Query().Get("record"), nil
		}).UploadFailedMessage(filament.When(filament.State("avatar").IsBlank(), "Try again", "Choose another photo")),
	})
	options.ResizeMode = "changed"
	client := newClient(t, fileUploadPanel(form).Path("/desk"))
	client.Get("/desk/edit?record=a%2Fb").AssertOK().
		AssertProp("page.methodsUrl", "/desk/edit?record=a%2Fb").
		AssertProp("page.schema.0.props.state", map[string]any{"avatar": nil, "photos": []any{}}).
		AssertProp("page.schema.0.schema.0.props.layout", "avatar").
		AssertProp("page.schema.0.schema.0.props.image", nil).
		AssertProp("page.schema.0.schema.1.props", map[string]any{
			"name": "photos", "label": "Photos", "helperText": nil, "live": nil, "disabled": false, "required": false,
			"acceptedMimeTypes": []string{"image/png", "image/jpeg"},
			"minBytes":          1, "chunkBytes": nil, "fetchFileInformation": true, "mimeTypeMap": map[string]string{},
			"maxBytes": 1024, "direct": false, "multiple": true, "minFiles": 1, "maxFiles": 30, "maxParallelUploads": 2,
			"withFileNames": false, "appendFiles": false, "reorderable": true, "pasteable": false, "removable": false,
			"previewable": false, "openable": true, "downloadable": true, "layout": "list", "placeholder": "Choose photos",
			"uploadingMessage": "Sending to a/b", "uploadFailedMessage": "Try again",
			"image": map[string]any{
				"orientFromExif": false,
				"validateOnly":   false, "editor": true, "importSvg": false, "cropOnly": false, "circle": true,
				"aspectRatio": 1, "aspectRatioOptions": []float64{}, "resizeWidth": 64, "resizeHeight": 64,
				"resizeMode": "cover", "upscale": true, "viewportWidth": 300, "viewportHeight": 200, "fillColor": "#fff",
			},
		})
}

func TestFileUploadsReplaceAvatarImageSettingsAndExtensionHintsIndependently(t *testing.T) {
	upload := documents()
	hints := map[string]string{"png8": "image/png"}
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("avatar").Upload(upload).Multiple(true).MaxFiles(3).
			Image(&forms.FileUploadImage{Editor: true, ImportSVG: true, Upscale: true}).Avatar().
			MIMETypeMap(map[string]string{"jpg": "image/jpeg"}).MIMETypeMap(hints),
		forms.NewFileUpload("portrait").Upload(upload).Avatar().
			Image(&forms.FileUploadImage{Editor: true, Circle: true, AspectRatio: 1}).
			MIMETypeMap(hints).MIMETypeMap(nil),
	})
	hints["png8"] = "application/pdf"
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.layout", "avatar").
		AssertProp("page.schema.0.schema.0.props.multiple", false).
		AssertProp("page.schema.0.schema.0.props.maxFiles", 1).
		AssertProp("page.schema.0.schema.0.props.mimeTypeMap", map[string]string{"png8": "image/png"}).
		AssertProp("page.schema.0.schema.0.props.image", map[string]any{
			"orientFromExif": true,
			"validateOnly":   false, "editor": false, "importSvg": false, "cropOnly": false, "circle": false,
			"aspectRatio": 1, "aspectRatioOptions": []float64{},
			"resizeWidth": 500, "resizeHeight": 500, "resizeMode": "cover", "upscale": false,
			"viewportWidth": 600, "viewportHeight": 400, "fillColor": nil,
		}).
		AssertProp("page.schema.0.schema.1.props.layout", "avatar").
		AssertProp("page.schema.0.schema.1.props.image.circle", true).
		AssertProp("page.schema.0.schema.1.props.image.resizeWidth", nil).
		AssertProp("page.schema.0.schema.1.props.mimeTypeMap", map[string]string{})
	uploadFile(client, methodsURL, "form.avatar", webtest.File{Field: "file", Name: "photo.png8", Content: []byte("text")}).AssertUnprocessable()
}

func TestFileUploadsRejectInvalidSettingsBeforeHandlingRequests(t *testing.T) {
	field := func() *forms.FileUpload { return forms.NewFileUpload("cover").Upload(documents()) }
	for _, test := range []struct {
		field   *forms.FileUpload
		problem string
	}{
		{field().Upload(nil), "Upload"},
		{field().MinFiles(-1), "MinFiles"},
		{field().MaxFiles(2).Multiple(true).MinFiles(3), "MinFiles"},
		{field().Multiple(true).MaxFiles(0), "MaxFiles"},
		{field().MaxFiles(2).Multiple(false), "MaxFiles"},
		{field().MaxParallelUploads(0), "MaxParallelUploads"},
		{field().Layout("unknown"), "Layout"},
		{field().Layout("avatar").Multiple(true), "avatar"},
		{field().Avatar().Multiple(true).MaxFiles(2), "avatar"},
		{field().MIMETypeMap(map[string]string{".png": "image/png"}), "MIMETypeMap"},
		{field().MIMETypeMap(map[string]string{"PNG": "image/png"}), "MIMETypeMap"},
		{field().MIMETypeMap(map[string]string{"": "image/png"}), "MIMETypeMap"},
		{field().MIMETypeMap(map[string]string{"jpg": "image/jpeg"}), "MIMETypeMap"},
		{field().Image(&forms.FileUploadImage{ValidateOnly: true, Editor: true}), "ValidateOnly"},
		{field().Image(&forms.FileUploadImage{ValidateOnly: true, CropOnly: true, AspectRatio: 1}), "ValidateOnly"},
		{field().Image(&forms.FileUploadImage{ValidateOnly: true, Circle: true, AspectRatio: 1}), "ValidateOnly"},
		{field().Image(&forms.FileUploadImage{ValidateOnly: true, ImportSVG: true}), "ValidateOnly"},
		{field().Image(&forms.FileUploadImage{ValidateOnly: true, ResizeWidth: 1}), "ValidateOnly"},
		{field().Image(&forms.FileUploadImage{ValidateOnly: true, ResizeHeight: 1}), "ValidateOnly"},
		{field().Image(&forms.FileUploadImage{ValidateOnly: true, FillColor: "#fff"}), "ValidateOnly"},
		{field().Image(&forms.FileUploadImage{ValidateOnly: true, AspectRatioOptions: []float64{1}}), "AspectRatioOptions"},
		{field().Image(&forms.FileUploadImage{MinWidth: -1}), "MinWidth"},
		{field().Image(&forms.FileUploadImage{MaxWidth: -1}), "MaxWidth"},
		{field().Image(&forms.FileUploadImage{MinHeight: -1}), "MinHeight"},
		{field().Image(&forms.FileUploadImage{MaxHeight: -1}), "MaxHeight"},
		{field().Image(&forms.FileUploadImage{MinWidth: 2, MaxWidth: 1}), "MinWidth"},
		{field().Image(&forms.FileUploadImage{MinHeight: 2, MaxHeight: 1}), "MinHeight"},
		{field().Image(&forms.FileUploadImage{ImportSVG: true}), "ImportSVG"},
		{field().Image(&forms.FileUploadImage{CropOnly: true}), "CropOnly"},
		{field().Image(&forms.FileUploadImage{CropOnly: true, AspectRatio: 1, Editor: true}), "CropOnly"},
		{field().Image(&forms.FileUploadImage{Circle: true}), "Circle"},
		{field().Image(&forms.FileUploadImage{AspectRatio: math.Inf(1)}), "AspectRatio"},
		{field().Image(&forms.FileUploadImage{AspectRatioOptions: []float64{1}}), "AspectRatioOptions"},
		{field().Image(&forms.FileUploadImage{Editor: true, Circle: true, AspectRatio: 1, AspectRatioOptions: []float64{2}}), "AspectRatioOptions"},
		{field().Image(&forms.FileUploadImage{Editor: true, AspectRatioOptions: []float64{1, 0}}), "AspectRatioOptions"},
		{field().Image(&forms.FileUploadImage{Editor: true, AspectRatioOptions: []float64{math.Inf(1)}}), "AspectRatioOptions"},
		{field().Image(&forms.FileUploadImage{Editor: true, AspectRatioOptions: []float64{math.NaN()}}), "AspectRatioOptions"},
		{field().Image(&forms.FileUploadImage{ViewportWidth: -1}), "dimensions"},
		{field().Image(&forms.FileUploadImage{ResizeMode: "stretch"}), "ResizeMode"},
	} {
		form := forms.NewForm("form").Schema([]filament.Component{test.field})
		if err := startupError(fileUploadPanel(form)); err == nil || !strings.Contains(err.Error(), test.problem) {
			t.Errorf("got %v, want a problem with %s", err, test.problem)
		}
	}

	for _, types := range [][]string{{"image/jpeg"}, {"image/png", "image/svg+xml"}} {
		form := forms.NewForm("form").Schema([]filament.Component{
			field().Upload(documents().AcceptedMIMETypes(types...)).Image(&forms.FileUploadImage{Editor: true, ImportSVG: true}),
		})
		if err := startupError(fileUploadPanel(form)); err == nil || !strings.Contains(err.Error(), "AcceptedMIMETypes") {
			t.Errorf("got %v, want a problem with AcceptedMIMETypes %v for ImportSVG", err, types)
		}
	}

	upload := documents().AcceptedMIMETypes("image/png", "image/gif")
	cover := field().Upload(upload).Image(&forms.FileUploadImage{})
	form := forms.NewForm("form").Schema([]filament.Component{cover})
	if err := startupError(fileUploadPanel(form)); err == nil || !strings.Contains(err.Error(), "AcceptedMIMETypes") {
		t.Errorf("got %v, want a problem with AcceptedMIMETypes", err)
	}

	dynamic := schemas.NewSection("Cover").Schema(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{cover}, nil
	})
	client := newClient(t, fileUploadPanel(forms.NewForm("form").Schema([]filament.Component{dynamic})))
	client.Get(editPage).AssertServerError()
	submit(client, map[string]any{"cover": nil}).AssertServerError()
}

func TestFileUploadsResolveTheCurrentTypeSizeCountAndImageLimitsTogether(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("kind").Live(true),
		schemas.NewSection("Attachments").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			upload := documents().AcceptedMIMETypes("image/png", "text/plain")
			field := forms.NewFileUpload("files").Upload(upload).Multiple(true).MaxFiles(3)
			if ctx.String("kind") == "portrait" {
				upload.AcceptedMIMETypes("image/png").MinBytes(32).MaxBytes(256)
				field.MinFiles(1).MaxFiles(1).Image(&forms.FileUploadImage{ValidateOnly: true, MinHeight: 16})
			}

			return []filament.Component{field}, nil
		}),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.schema.0.props.acceptedMimeTypes", []string{"image/png", "text/plain"}).
		AssertProp("page.schema.0.schema.1.schema.0.props.maxBytes", 1024).
		AssertProp("page.schema.0.schema.1.schema.0.props.maxFiles", 3).
		AssertProp("page.schema.0.schema.1.schema.0.props.image", nil)
	client.PostJSON(methodsURL, map[string]any{
		"form": "form", "component": "form", "method": "afterStateUpdated", "updated": []string{"kind"}, "state": map[string]string{"kind": "portrait"},
	}).AssertOK().
		AssertJSONPath("schema.1.schema.0.props.acceptedMimeTypes", []string{"image/png"}).
		AssertJSONPath("schema.1.schema.0.props.minBytes", 32).AssertJSONPath("schema.1.schema.0.props.maxBytes", 256).
		AssertJSONPath("schema.1.schema.0.props.minFiles", 1).AssertJSONPath("schema.1.schema.0.props.maxFiles", 1).
		AssertJSONPath("schema.1.schema.0.props.image.validateOnly", true)

	portrait := func(file webtest.File) *webtest.Response {
		return client.WithHeader("X-Filament-Upload", "upload").Upload(methodsURL, url.Values{
			"form": {"form"}, "component": {"form.files"}, "state": {`{"kind":"portrait"}`},
		}, file)
	}
	photo := webtest.FakeImage("file", "portrait.png", 8, 16)
	valid := portrait(photo).AssertCreated().JSON[filament.UploadFile]().Reference
	state := map[string]any{"kind": "portrait", "files": []string{valid}}
	assertSubmitted(t, submit(client, state))
	for _, file := range []webtest.File{
		{Field: "file", Name: "notes.txt", Content: bytes.Repeat([]byte("text"), 16)},
		{Field: "file", Name: "small.png", Content: photo.Content[:16]},
		{Field: "file", Name: "large.png", Content: append(photo.Content, make([]byte, 256)...)},
	} {
		portrait(file).AssertUnprocessable()
		other := uploadFile(client, methodsURL, "form.files", file).AssertCreated().JSON[filament.UploadFile]()
		state["files"] = []string{other.Reference}
		assertErrors(t, submit(client, state), "files")
	}
	short := portrait(webtest.FakeImage("file", "short.png", 8, 8)).AssertCreated().JSON[filament.UploadFile]().Reference
	second := portrait(photo).AssertCreated().JSON[filament.UploadFile]().Reference
	for _, files := range [][]string{{}, {short}, {valid, second}} {
		state["files"] = files
		assertErrors(t, submit(client, state), "files")
	}
	assertSubmitted(t, submit(client, map[string]any{"files": []string{valid, short, second}}))
}

func TestFileUploadsAuthorizeEveryReferenceBeforeTheHandlerStoresAnything(t *testing.T) {
	owner := "member"
	var stored string
	var temporary []string
	links := 0
	upload := documents().ScopeUsing(func(*filament.Context) (string, error) { return owner, nil }).
		PreviewURLUsing(func(_ *filament.Context, file filament.UploadFile) (string, error) {
			links++
			temporary = append(temporary, file.Path)

			return "/preview", nil
		})
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(upload).Required(true).Validated(false),
		forms.NewFileUpload("photos").Upload(upload).Multiple(true),
	}).SubmitUsing(func(ctx *filament.Context, values struct {
		Cover  string   `json:"cover"`
		Photos []string `json:"photos"`
	},
	) error {
		var err error
		stored, err = ctx.Upload("form.cover").Store(values.Cover)

		return err
	})
	client := newClient(t, fileUploadPanel(form))
	photo := webtest.FakeImage("file", "cover.png", 10, 10)
	file := uploadFile(client, methodsURL, "form.cover", photo).AssertCreated().JSON[filament.UploadFile]()
	other := uploadFile(client, methodsURL, "form.photos", photo).AssertCreated().JSON[filament.UploadFile]()
	state := map[string]any{"cover": file.Reference}
	for _, owner = range []string{"", "other"} {
		assertErrors(t, submit(client, state), "cover")
	}
	owner = "member"
	for _, photos := range []any{nil, file.Reference, []string{file.Reference}, []string{other.Reference, "missing"}, []string{other.Reference, other.Reference}} {
		state["photos"] = photos
		assertErrors(t, submit(client, state), "photos")
	}
	assertUploadFiles(t, client, "local", temporary...)
	state["photos"] = []string{other.Reference}
	assertSubmitted(t, submit(client, state))
	client.Disk("local").AssertContents(stored, string(photo.Content)).AssertExists(temporary[0])
	if links != 2 {
		t.Errorf("got %d link callbacks, want one per upload only", links)
	}
}

func TestFileUploadsStorePathsOrIDsInOrderOnlyWhenSavingTheForm(t *testing.T) {
	for _, named := range []bool{false, true} {
		var submitted map[string]any
		var processed []string
		store := func(ctx *filament.Context, reference string) (string, error) {
			if _, err := ctx.Upload("").Temporary(reference); err != nil {
				return "", err
			}
			processed = append(processed, reference)

			return fmt.Sprintf("new-%d", len(processed)), nil
		}
		paths := map[string]string{}
		policy := documents().Disk("public").FileNameUsing(func(_ *filament.Context, file filament.UploadFile) (string, error) {
			return paths[file.Reference], nil
		})
		form := recordingForm(&submitted).Schema([]filament.Component{
			forms.NewFileUpload("cover").Upload(policy).WithFileNames(named).StoreFileUsing(store).StoreFiles(true),
			forms.NewFileUpload("gallery").Upload(policy).Multiple(true).WithFileNames(named).StoreFiles(true),
			forms.NewFileUpload("photos").Upload(policy).Multiple(true).WithFileNames(named).StoreFiles(true).StoreFileUsing(store),
			forms.NewFileUpload("other").Upload(policy).StoreFiles(true).StoreFileUsing(nil),
			forms.NewFileUpload("original").Upload(policy).StoreFileUsing(store).StoreFiles(false),
			forms.NewFileUpload("empty").Upload(policy).StoreFiles(true),
			forms.NewFileUpload("unused").Upload(policy).StoreFiles(true).Submitted(false),
			forms.NewTextInput("title").Required(true),
			schemas.NewAction("review").ValidateParentForm(true).Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				return ctx.ParentData(), nil
			})),
		})
		client := newPage(t, form)
		photo := webtest.FakeImage("file", "photo.png", 8, 8)
		const existing = "private/photo.png"
		if err := client.Disk("public").Put(client.Context(), existing, photo.Content); err != nil {
			t.Fatal(err)
		}
		upload := func(field string) string {
			return uploadFile(client, methodsURL, "form."+field, photo).AssertCreated().JSON[filament.UploadFile]().Reference
		}
		file := func(reference, name string) any {
			if named {
				return map[string]any{"reference": reference, "name": name}
			}

			return reference
		}
		cover, gallery, first, second := upload("cover"), upload("gallery"), upload("photos"), upload("photos")
		paths[cover], paths[gallery] = "cover", "gallery"
		state := map[string]any{
			"cover": file(cover, "Cover.php"), "title": "Album", "empty": nil,
			"gallery": []any{file("saved", "Saved"), file(gallery, "Gallery")},
			"photos":  []any{file(second, "Second"), file("saved", "Saved"), file(first, "First")},
			"other":   upload("other"), "original": upload("original"), "unused": upload("unused"),
		}
		forged := []any{file(existing, "Saved")}
		assertErrors(t, submit(client, holding(state, map[string]any{"gallery": forged, "photos": forged})), "gallery", "photos")
		policy.ResolveExistingUsing(func(_ *filament.Context, reference, scope string) (string, error) {
			if reference == "saved" && scope == "member" {
				return existing, nil
			}

			return "", nil
		})
		assertErrors(t, submit(client, holding(state, map[string]any{"gallery": forged})), "gallery")
		assertErrors(t, submit(client, holding(state, map[string]any{"title": nil})), "title")
		review := call("form.review", "action", map[string]any{}, state)
		review["form"] = "form"
		want := holding(state, nil)
		delete(want, "unused")
		client.PostJSON(methodsURL, review).AssertOK().AssertJSONPath("result", want)
		if submitted != nil || len(processed) != 0 {
			t.Fatal("validation stored files or submitted the form")
		}
		assertUploadFiles(t, client, "public", existing)
		assertSubmitted(t, submit(client, state))
		want["cover"] = file("uploads/cover.png", "Cover.php")
		want["gallery"] = []any{file(existing, "Saved"), file("uploads/gallery.png", "Gallery")}
		want["photos"] = []any{file("new-1", "Second"), file("saved", "Saved"), file("new-2", "First")}
		assertJSONEqual(t, processed, []string{second, first})
		assertJSONEqual(t, submitted, want)
		assertUploadFiles(t, client, "public", existing, "uploads/cover.png", "uploads/gallery.png")
	}
}

func TestFileUploadsValidateWithoutStorageWhenTheFormHasNoHandlerOrPersistence(t *testing.T) {
	policy := documents().Disk("public")
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(policy).StoreFiles(true),
		forms.NewFileUpload("photo").Upload(policy).StoreFileUsing(func(*filament.Context, string) (string, error) {
			t.Error("validation invoked the storage callback")

			return "photo", nil
		}),
	}))
	image := webtest.FakeImage("file", "photo.png", 8, 8)
	cover := uploadFile(client, methodsURL, "form.cover", image).AssertCreated().JSON[filament.UploadFile]()
	photo := uploadFile(client, methodsURL, "form.photo", image).AssertCreated().JSON[filament.UploadFile]()
	assertErrors(t, submit(client, map[string]any{"cover": photo.Reference}), "cover")
	assertSubmitted(t, submit(client, map[string]any{"cover": cover.Reference, "photo": photo.Reference}))
	assertUploadFiles(t, client, "public")
}

func TestFileUploadsRequireADurableIDFromTheStorageCallback(t *testing.T) {
	var submitted map[string]any
	var identifier string
	var failure error
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(documents()).StoreFileUsing(func(*filament.Context, string) (string, error) {
			return identifier, failure
		}),
	}))
	photo := webtest.FakeImage("file", "photo.png", 8, 8)
	file := uploadFile(client, methodsURL, "form.cover", photo).AssertCreated().JSON[filament.UploadFile]()
	state := map[string]any{"cover": file.Reference}
	for _, identifier = range []string{"", " ", file.Reference, "stage:ticket"} {
		submit(client, state).AssertServerError()
	}
	identifier, failure = "photo", errors.New("storage failed")
	submit(client, state).AssertServerError()
	if submitted != nil {
		t.Fatal("the form submitted after storage failed")
	}
}

func TestFileUploadsRecheckRestoredReferencesOnSubmission(t *testing.T) {
	form := forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]string{"cover": "no-longer-available"}, nil
	}).Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(documents()).Disabled(true).SubmittedWhenDisabled(true).Validated(false),
	})
	client := newClient(t, fileUploadPanel(form))
	assertErrors(t, submit(client, map[string]any{"cover": nil}), "cover")
}

func TestFileUploadsInspectRestoredHiddenReferencesOnlyDuringValidation(t *testing.T) {
	owner, restored := "member", ""
	policy := documents().ScopeUsing(func(*filament.Context) (string, error) { return owner, nil })
	form := forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]string{"cover": restored}, nil
	}).Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(policy).SubmittedWhenHidden(true).Validated(false).
			Hidden(func(*filament.Context) (bool, error) { return restored != "", nil }),
	}).SubmitUsing(func(ctx *filament.Context, values map[string]string) error {
		if values["cover"] != restored {
			t.Errorf("got %q, want the restored reference", values["cover"])
		}
		if _, _, err := ctx.Upload("form.cover").Inspect(restored, false); web.StatusOf(err) != http.StatusNotFound {
			t.Error("a hidden field allowed inspection outside validation")
		}

		return nil
	})
	client := newPage(t, form)
	image := webtest.FakeImage("file", "cover.png", 8, 8)
	restored = uploadFile(client, methodsURL, "form.cover", image).AssertCreated().JSON[filament.UploadFile]().Reference
	uploadFile(client, methodsURL, "form.cover", image).AssertNotFound()
	metadata(client, methodsURL, "form.cover", restored).AssertNotFound()
	state := map[string]any{"cover": "forged"}
	assertSubmitted(t, submit(client, state))
	owner = "another"
	assertErrors(t, submit(client, state), "cover")
}

func TestFileUploadsStoreTheCurrentRepeaterItemAfterValidationBeforeTheFormHandler(t *testing.T) {
	var paths []string
	var submitted []map[string]string
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("rows").Schema([]filament.Component{
			forms.NewFileUpload("photo").Upload(documents()).Required(true).
				SubmitUsing(func(ctx *filament.Context, value any) (any, error) {
					path, err := ctx.Upload("").Store(value.(string))
					paths = append(paths, path)

					return path, err
				}),
		}),
	}).SubmitUsing(func(_ *filament.Context, values map[string][]map[string]string) error {
		submitted = values["rows"]

		return nil
	})
	client := newPage(t, form)
	image := webtest.FakeImage("file", "photo.png", 8, 8)
	file := client.WithHeader("X-Filament-Upload", "upload").Upload(methodsURL, url.Values{
		"component": {"form.rows.blue.photo"}, "state": {`{"rows":["red","blue"]}`},
	}, image).AssertCreated().JSON[filament.UploadFile]()
	state := map[string]any{"rows": []string{"blue", "red"}, "rows.blue.photo": file.Reference}
	assertErrors(t, submit(client, state), "rows.red.photo")
	if len(paths) != 0 {
		t.Error("stored a file before validating the other row")
	}
	state["rows"] = []string{"blue"}
	assertSubmitted(t, submit(client, state))
	if len(paths) != 1 || len(submitted) != 1 || submitted[0]["photo"] != paths[0] {
		t.Fatalf("got submitted rows %v, want the path from the field callback %v", submitted, paths)
	}
	client.Disk("local").AssertContents(paths[0], string(image.Content))
}

func TestFileUploadsStillEnforceMinimumBytesWithoutBrowserMetadata(t *testing.T) {
	upload := documents().AcceptedMIMETypes("text/plain").MinBytes(1).MinBytes(5).
		ResolveExistingUsing(func(*filament.Context, string, string) (string, error) { return "document.txt", nil })
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("document").Upload(upload).FetchFileInformation(false),
	})
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.fetchFileInformation", false).
		AssertProp("page.schema.0.schema.0.props.minBytes", 5).AssertProp("page.schema.0.schema.0.props.chunkBytes", nil)
	file := webtest.File{Field: "file", Name: "document.txt", Content: []byte("text")}
	uploadFile(client, methodsURL, "form.document", file).AssertUnprocessable()
	if err := client.Disk("local").Put(client.Context(), file.Name, file.Content); err != nil {
		t.Fatal(err)
	}
	metadata(client, methodsURL, "form.document", "existing").AssertNotFound()
	assertErrors(t, submit(client, map[string]any{"document": "existing"}), "document")
	file.Content = []byte("texts")
	uploaded := uploadFile(client, methodsURL, "form.document", file).AssertCreated().JSON[filament.UploadFile]()
	assertSubmitted(t, submit(client, map[string]any{"document": uploaded.Reference}))
}

func TestFileUploadsValidateFileNamesAndCountsBeforeReadingFilesAndKeepTheirOrder(t *testing.T) {
	reads := 0
	upload := documents().ResolveExistingUsing(func(_ *filament.Context, reference, scope string) (string, error) {
		reads++
		if reference == "first" || reference == "second" {
			return "photos/" + reference + ".png", nil
		}

		return "", nil
	})
	var received map[string]any
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("photos").Upload(upload).MaxFiles(2).Multiple(true).MinFiles(2).WithFileNames(true),
	}).SubmitUsing(func(_ *filament.Context, values map[string]any) error {
		received = values

		return nil
	})
	client := newApp(t, true, fileUploadPanel(form))
	photo := webtest.FakeImage("file", "photo.png", 10, 10)
	for _, path := range []string{"photos/first.png", "photos/second.png"} {
		if err := client.Disk("local").Put(client.Context(), path, photo.Content); err != nil {
			t.Fatal(err)
		}
	}
	first := map[string]string{"reference": "first", "name": "sunset.png"}
	second := map[string]string{"reference": "second", "name": strings.Repeat("é", 127) + "a"}
	for _, photos := range []any{
		[]any{first},
		[]any{first, second, first},
		[]any{first, "second"},
		[]any{first, map[string]string{"reference": "first", "name": "other.png"}},
		[]any{first, map[string]string{"reference": "second", "name": "file", "path": "anything"}},
	} {
		assertErrors(t, submit(client, map[string]any{"photos": photos}), "photos")
	}
	for _, name := range []any{nil, 7, "", " ", "a/b", `a\b`, "a\tb", "a\x7fb", strings.Repeat("é", 128)} {
		photos := []any{first, map[string]any{"reference": "second", "name": name}}
		assertErrors(t, submit(client, map[string]any{"photos": photos}), "photos")
	}
	if reads != 0 {
		t.Fatalf("got %d lookups before shape validation, want none", reads)
	}
	state := map[string]any{"photos": []any{second, first}}
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, received, state)
	if reads != 2 {
		t.Errorf("got %d lookups, want two", reads)
	}
}

func TestFileUploadsCheckImageHeadersAndAllowPixelRounding(t *testing.T) {
	upload := filament.NewUpload("documents").MaxBytes(1024).ScopeUsing(func(*filament.Context) (string, error) { return "member", nil })
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(upload).Image(&forms.FileUploadImage{AspectRatio: 16.0 / 9}),
	})
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.acceptedMimeTypes", []string{"image/jpeg", "image/png"})
	uploadFile(client, methodsURL, "form.cover", webtest.File{Field: "file", Name: "photo.png", Content: []byte("%PDF-1.7\n")}).AssertUnprocessable()
	var encoded bytes.Buffer
	if err := jpeg.Encode(&encoded, image.NewRGBA(image.Rect(0, 0, 16, 9)), nil); err != nil {
		t.Fatal(err)
	}
	for _, photo := range []webtest.File{
		webtest.FakeImage("file", "rounded.png", 8, 5),
		{Field: "file", Name: "photo.jpg", Content: encoded.Bytes()},
	} {
		file := uploadFile(client, methodsURL, "form.cover", photo).AssertCreated().JSON[filament.UploadFile]()
		assertSubmitted(t, submit(client, map[string]any{"cover": file.Reference}))
	}
	truncated := webtest.FakeImage("file", "photo.png", 16, 9)
	truncated.Content = truncated.Content[:16]
	for _, photo := range []webtest.File{truncated, webtest.FakeImage("file", "square.png", 16, 16)} {
		file := uploadFile(client, methodsURL, "form.cover", photo).AssertCreated().JSON[filament.UploadFile]()
		assertErrors(t, submit(client, map[string]any{"cover": file.Reference}), "cover")
	}
}

func TestFileUploadsCheckWebPHeadersAndRatiosOnlyWhenTheUploadAcceptsWebP(t *testing.T) {
	// A lossless 16 by 9 WebP, generated with `magick -size 16x9 xc:red -define webp:lossless=true webp:-`.
	photo := webtest.File{Field: "file", Name: "cover.webp", Content: []byte("RIFF\x1c\x00\x00\x00WEBPVP8L\x0f\x00\x00\x00/\x0f\x00\x02\x00\x07\x10\xfd\x8f\xfe\x07\x22\xa2\xff\x01\x00")}
	upload := filament.NewUpload("documents").MaxBytes(1024).ScopeUsing(func(*filament.Context) (string, error) { return "member", nil })
	client := newClient(t, uploadPanel("admin", upload))
	uploadFile(client, methodsURL, "form.reference", photo).AssertUnprocessable()

	upload = documents().AcceptedMIMETypes("image/webp")
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(upload).Image(&forms.FileUploadImage{Editor: true, AspectRatio: 16.0 / 9}),
		forms.NewFileUpload("original").Upload(upload).Image(&forms.FileUploadImage{ValidateOnly: true, AspectRatio: 1, AspectRatioOptions: []float64{16.0 / 9}}),
		forms.NewFileUpload("square").Upload(upload).Image(&forms.FileUploadImage{ValidateOnly: true, AspectRatio: 1}),
	})
	client = newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.acceptedMimeTypes", []string{"image/webp"}).
		AssertProp("page.schema.0.schema.1.props.image.validateOnly", true)
	file := uploadFile(client, methodsURL, "form.cover", photo).AssertCreated().JSON[filament.UploadFile]()
	original := uploadFile(client, methodsURL, "form.original", photo).AssertCreated().JSON[filament.UploadFile]()
	square := uploadFile(client, methodsURL, "form.square", photo).AssertCreated().JSON[filament.UploadFile]()
	assertSubmitted(t, submit(client, map[string]any{"cover": file.Reference, "original": original.Reference}))
	assertErrors(t, submit(client, map[string]any{"square": square.Reference}), "square")
	photo.Content = photo.Content[:16]
	truncated := uploadFile(client, methodsURL, "form.original", photo).AssertCreated().JSON[filament.UploadFile]()
	assertErrors(t, submit(client, map[string]any{"original": truncated.Reference}), "original")
}

func TestFileUploadsCheckInclusivePixelBoundsOnNewAndExistingImagesWithOrWithoutProcessing(t *testing.T) {
	upload := documents().ResolveExistingUsing(func(*filament.Context, string, string) (string, error) { return "photo.png", nil })
	bounds := &forms.FileUploadImage{MinWidth: 8, MaxWidth: 16, MinHeight: 4, MaxHeight: 10}
	processed := forms.NewFileUpload("processed").Upload(upload).Image(bounds)
	bounds.ValidateOnly = true
	form := forms.NewForm("form").Schema([]filament.Component{
		processed,
		forms.NewFileUpload("original").Upload(upload).Image(bounds).FetchFileInformation(false),
	})
	client := newClient(t, fileUploadPanel(form))
	for _, test := range []struct {
		width, height int
		valid         bool
	}{
		{8, 4, true},
		{16, 10, true},
		{7, 6, false},
		{17, 6, false},
		{12, 3, false},
		{12, 11, false},
	} {
		photo := webtest.FakeImage("file", "photo.png", test.width, test.height)
		if err := client.Disk("local").Put(client.Context(), photo.Name, photo.Content); err != nil {
			t.Fatal(err)
		}
		file := uploadFile(client, methodsURL, "form.processed", photo).AssertCreated().JSON[filament.UploadFile]()
		response := submit(client, map[string]any{"processed": file.Reference, "original": "existing"})
		if test.valid {
			assertSubmitted(t, response)
		} else {
			assertErrors(t, response, "original", "processed")
		}
	}
}

func TestFileUploadsAcceptTheConfiguredRatioOrAnEditorOptionWithoutRestrictingFreeCrops(t *testing.T) {
	upload := documents()
	options := []float64{4.0 / 3, 16.0 / 9}
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(upload).Image(&forms.FileUploadImage{Editor: true, AspectRatio: 1, AspectRatioOptions: options}),
		forms.NewFileUpload("free").Upload(upload).Image(&forms.FileUploadImage{Editor: true, AspectRatioOptions: options}),
	})
	options[1] = 2
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.image.aspectRatioOptions", []float64{4.0 / 3, 16.0 / 9})
	for _, height := range []int{16, 12, 9} {
		file := uploadFile(client, methodsURL, "form.cover", webtest.FakeImage("file", "photo.png", 16, height)).AssertCreated().JSON[filament.UploadFile]()
		assertSubmitted(t, submit(client, map[string]any{"cover": file.Reference}))
	}
	wide := uploadFile(client, methodsURL, "form.cover", webtest.FakeImage("file", "wide.png", 16, 8)).AssertCreated().JSON[filament.UploadFile]()
	assertErrors(t, submit(client, map[string]any{"cover": wide.Reference}), "cover")
	free := uploadFile(client, methodsURL, "form.free", webtest.FakeImage("file", "wide.png", 16, 8)).AssertCreated().JSON[filament.UploadFile]()
	assertSubmitted(t, submit(client, map[string]any{"free": free.Reference}))
}

func TestFileUploadsKeepMIMEAndRatioChecksWithSVGImportAndCropOnly(t *testing.T) {
	upload := documents()
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("logo").Upload(upload).Image(&forms.FileUploadImage{Editor: true, ImportSVG: true}),
		forms.NewFileUpload("cover").Upload(upload).Image(&forms.FileUploadImage{CropOnly: true, AspectRatio: 2}),
	})
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.acceptedMimeTypes", []string{"image/png"}).
		AssertProp("page.schema.0.schema.0.props.image.importSvg", true).
		AssertProp("page.schema.0.schema.0.props.image.cropOnly", false).
		AssertProp("page.schema.0.schema.1.props.image.editor", false).
		AssertProp("page.schema.0.schema.1.props.image.cropOnly", true).
		AssertProp("page.schema.0.schema.1.props.image.importSvg", false)
	uploadFile(client, methodsURL, "form.logo", webtest.File{Field: "file", Name: "logo.svg", Content: []byte(`<svg xmlns="http://www.w3.org/2000/svg"/>`)}).AssertUnprocessable()
	logo := uploadFile(client, methodsURL, "form.logo", webtest.FakeImage("file", "logo.png", 8, 8)).AssertCreated().JSON[filament.UploadFile]()
	square := uploadFile(client, methodsURL, "form.cover", webtest.FakeImage("file", "logo.png", 8, 8)).AssertCreated().JSON[filament.UploadFile]()
	wide := uploadFile(client, methodsURL, "form.cover", webtest.FakeImage("file", "cover.png", 16, 8)).AssertCreated().JSON[filament.UploadFile]()
	assertErrors(t, submit(client, map[string]any{"cover": square.Reference}), "cover")
	assertSubmitted(t, submit(client, map[string]any{"logo": logo.Reference, "cover": wide.Reference}))
}

func TestFileUploadsMoveOnlyTemporaryFilesAfterASuccessfulCopy(t *testing.T) {
	var stored string
	upload := documents().Disk("public").ResolveExistingUsing(func(_ *filament.Context, reference, scope string) (string, error) {
		if reference == "existing" {
			return stored, nil
		}

		return "", nil
	})
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(upload),
	}).SubmitUsing(func(ctx *filament.Context, values map[string]string) error {
		var err error
		stored, err = ctx.Upload("form.cover").Move(values["cover"])

		return err
	})
	client := newClient(t, fileUploadPanel(form))
	photo := webtest.FakeImage("file", "photo.png", 8, 8)
	file := uploadFile(client, methodsURL, "form.cover", photo).AssertCreated().JSON[filament.UploadFile]()
	state := map[string]any{"cover": file.Reference}
	disk := client.Disk("public")
	if err := disk.Put(client.Context(), "uploads", []byte("not a directory")); err != nil {
		t.Fatal(err)
	}
	submit(client, state).AssertServerError()
	metadata(client, methodsURL, "form.cover", file.Reference).AssertOK()
	if err := disk.Delete(client.Context(), "uploads"); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, submit(client, state))
	assertUploadFiles(t, client, "local")
	assertErrors(t, submit(client, state), "cover")
	path := stored
	assertSubmitted(t, submit(client, map[string]any{"cover": "existing"}))
	assertUploadFiles(t, client, "public", path)
	disk.AssertContents(path, string(photo.Content))
}
