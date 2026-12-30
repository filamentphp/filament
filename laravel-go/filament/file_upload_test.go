package filament_test

import (
	"bytes"
	"errors"
	"fmt"
	"image"
	"image/jpeg"
	"net/http"
	"net/url"
	"path"
	"slices"
	"strconv"
	"strings"
	"testing"

	"go.laravel.com/validation"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func fileUploadPanel(form *forms.Form) *filament.Panel {
	return filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{form}))
}

func TestFileUploadsUseThePageURLAndReplaceSettingsIndependently(t *testing.T) {
	upload := documents().AcceptedFileTypes("image/png", "image/jpeg")
	options := []string{"4:3"}
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("avatar").Upload(filament.NewUpload("old")).Upload(upload).
			ImageEditor(true).ImageEditor(false),
		forms.NewFileUpload("photos").Upload(upload).Multiple(true).
			ImageEditor(true).CircleCropper(true).ImageAspectRatio("2:1").ImageAspectRatio("1:1").
			ImageEditorAspectRatioOptions(options).ImageEditorFreeAspectRatio(true).OrientImagesFromExif(false).
			AutomaticallyResizeImagesToWidth(64).AutomaticallyResizeImagesToHeight(64).
			AutomaticallyResizeImagesMode("invalid").AutomaticallyResizeImagesMode("contain").
			AutomaticallyUpscaleImagesWhenResizing(false).
			ImageEditorEmptyFillColor("#fff").PanelLayout("grid").
			MinFiles(1).Reorderable(true).Pasteable(false).
			Previewable(false).Deletable(false).Openable(true).Downloadable(true).
			Placeholder("Choose photos").UploadingMessage(func(ctx *filament.Context) (string, error) {
			return "Sending to " + ctx.Request().URL.Query().Get("record"), nil
		}).UploadFailedMessage(filament.When(filament.State("avatar").IsBlank(), "Try again", "Choose another photo")),
	})
	options[0] = "invalid"
	client := newClient(t, fileUploadPanel(form).Path("/desk"))
	client.Get("/desk/edit?record=a%2Fb").AssertOK().
		AssertProp("page.methodsUrl", "/desk/edit?record=a%2Fb").
		AssertProp("page.schema.0.props.state", map[string]any{"avatar": nil, "photos": []any{}}).
		AssertProp("page.schema.0.schema.0.props.panelLayout", nil).
		AssertProp("page.schema.0.schema.0.props.image", nil).
		AssertProp("page.schema.0.schema.1.props", map[string]any{
			"name": "photos", "label": "Photos", "helperText": nil, "live": nil, "disabled": false, "required": false,
			"acceptedFileTypes": []string{"image/png", "image/jpeg"},
			"minSize":           nil, "chunkSize": nil, "fetchFileInformation": true, "mimeTypeMap": map[string]string{},
			"maxSize": 1, "direct": false, "multiple": true, "minFiles": 1, "maxFiles": 30, "maxParallelUploads": 2,
			"withFileNames": false, "reorderable": true, "pasteable": false, "deletable": false,
			"previewable": false, "openable": true, "downloadable": true, "panelLayout": "grid", "avatar": false,
			"placeholder": "Choose photos", "uploadingMessage": "Sending to a/b", "uploadFailedMessage": "Try again",
			"image": map[string]any{
				"imageEditor": true, "circleCropper": true, "editableSvgs": false, "orientImagesFromExif": false,
				"imageAspectRatio": 1, "automaticallyCropImagesToAspectRatio": false,
				"automaticallyOpenImageEditorForAspectRatio": false, "imageEditorAspectRatioOptions": []any{nil, 4.0 / 3},
				"automaticallyResizeImagesMode": "contain", "automaticallyResizeImagesToWidth": 64,
				"automaticallyResizeImagesToHeight": 64, "automaticallyUpscaleImagesWhenResizing": false,
				"imageEditorEmptyFillColor": "#fff",
			},
		})
}

func TestFileUploadsSendAvatarPropsAndReplaceItsSettingsAndExtensionHintsIndependently(t *testing.T) {
	upload := documents()
	hints := map[string]string{"png8": "image/png"}
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("avatar").Upload(upload).Multiple(true).MaxFiles(3).
			ImageEditor(true).AutomaticallyUpscaleImagesWhenResizing(true).Avatar().
			MIMETypeMap(map[string]string{"jpg": "image/jpeg"}).MIMETypeMap(hints),
		forms.NewFileUpload("portrait").Upload(upload).Avatar().CircleCropper(true).
			AutomaticallyResizeImagesToWidth(300).AutomaticallyResizeImagesToHeight(200).
			MIMETypeMap(hints).MIMETypeMap(map[string]string{"jfif": "image/jpeg"}),
	})
	hints["png8"] = "application/pdf"
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.avatar", true).
		AssertProp("page.schema.0.schema.0.props.panelLayout", nil).
		AssertProp("page.schema.0.schema.0.props.multiple", false).
		AssertProp("page.schema.0.schema.0.props.maxFiles", 1).
		AssertProp("page.schema.0.schema.0.props.acceptedFileTypes", []string{"image/jpeg", "image/png", "image/webp"}).
		AssertProp("page.schema.0.schema.0.props.mimeTypeMap", map[string]string{"png8": "image/png"}).
		AssertProp("page.schema.0.schema.0.props.image", map[string]any{
			"imageEditor": true, "circleCropper": false, "editableSvgs": false, "orientImagesFromExif": true,
			"imageAspectRatio": 1, "automaticallyCropImagesToAspectRatio": true,
			"automaticallyOpenImageEditorForAspectRatio": false, "imageEditorAspectRatioOptions": []any{},
			"automaticallyResizeImagesMode": "cover", "automaticallyResizeImagesToWidth": 500,
			"automaticallyResizeImagesToHeight": 500, "automaticallyUpscaleImagesWhenResizing": false,
			"imageEditorEmptyFillColor": nil,
		}).
		AssertProp("page.schema.0.schema.1.props.avatar", true).
		AssertProp("page.schema.0.schema.1.props.image.circleCropper", true).
		AssertProp("page.schema.0.schema.1.props.image.automaticallyResizeImagesToWidth", 300).
		AssertProp("page.schema.0.schema.1.props.image.automaticallyResizeImagesToHeight", 200).
		AssertProp("page.schema.0.schema.1.props.mimeTypeMap", map[string]string{"jfif": "image/jpeg"})
	uploadFile(client, methodsURL, "form.avatar", webtest.File{Field: "file", Name: "photo.png8", Content: []byte("text")}).AssertUnprocessable()
}

func TestFileUploadsCanRemoveThePolicyMinimumSizeForOneField(t *testing.T) {
	policy := documents().AcceptedFileTypes("text/plain").MaxSize(2).MinSize(1)
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("notes").Upload(policy).MinSize(2).WithoutMinSize(),
		forms.NewFileUpload("document").Upload(policy),
	})
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.minSize", nil).
		AssertProp("page.schema.0.schema.1.props.minSize", 1)
	file := webtest.File{Field: "file", Name: "notes.txt", Content: []byte("t")}
	uploadFile(client, methodsURL, "form.notes", file).AssertCreated()
	uploadFile(client, methodsURL, "form.document", file).AssertUnprocessable()
}

func TestFileUploadsRejectNilCallbacksAndEmptySettingsWhenConfigured(t *testing.T) {
	field := func() *forms.FileUpload { return forms.NewFileUpload("cover") }
	for name, configure := range map[string]func(){
		"Upload":                        func() { field().Upload(nil) },
		"ScopeUsing":                    func() { documents().ScopeUsing(nil) },
		"AcceptUsing":                   func() { documents().AcceptUsing(nil) },
		"ResolveExistingUsing":          func() { documents().ResolveExistingUsing(nil) },
		"ThumbnailURLUsing":             func() { documents().ThumbnailURLUsing(nil) },
		"SaveUploadedFileUsing":         func() { field().SaveUploadedFileUsing(nil) },
		"GetDownloadableFileURLUsing":   func() { field().GetDownloadableFileURLUsing(nil) },
		"MIMETypeMap":                   func() { field().MIMETypeMap(map[string]string{}) },
		"AcceptedFileTypes":             func() { field().AcceptedFileTypes() },
		"AcceptedFileTypes policy":      func() { documents().AcceptedFileTypes() },
		"ImageAspectRatio":              func() { field().ImageAspectRatio("") },
		"ImageAspectRatio list":         func() { field().ImageAspectRatio([]string{}) },
		"ImageEditorAspectRatioOptions": func() { field().ImageEditorAspectRatioOptions([]string{}) },
		"ImageEditorEmptyFillColor":     func() { field().ImageEditorEmptyFillColor("") },
	} {
		func() {
			defer func() {
				if recovered := recover(); recovered == nil || !strings.Contains(fmt.Sprint(recovered), strings.Fields(name)[0]) {
					t.Errorf("%s: got %v, want a panic naming it", name, recovered)
				}
			}()
			configure()
		}()
	}
}

func TestFileUploadsEvaluateSettingCallbacksAndRejectInvalidResults(t *testing.T) {
	parallel, layout, width, fill := 3, "grid", 64, "#fff"
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("photos").Upload(documents()).
			Multiple(func(*filament.Context) (bool, error) { return true, nil }).
			MaxParallelUploads(func(*filament.Context) (int, error) { return parallel, nil }).
			PanelLayout(func(*filament.Context) (string, error) { return layout, nil }).
			AutomaticallyResizeImagesToWidth(func(*filament.Context) (int, error) { return width, nil }).
			ImageEditorEmptyFillColor(func(*filament.Context) (string, error) { return fill, nil }),
	})
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state.photos", []any{}).
		AssertProp("page.schema.0.schema.0.props.multiple", true).
		AssertProp("page.schema.0.schema.0.props.maxFiles", 30).
		AssertProp("page.schema.0.schema.0.props.maxParallelUploads", 3).
		AssertProp("page.schema.0.schema.0.props.panelLayout", "grid")
	parallel = 0
	client.Get(editPage).AssertServerError()
	parallel, layout = 3, ""
	client.Get(editPage).AssertServerError()
	layout, width = "grid", 0
	client.Get(editPage).AssertServerError()
	width, fill = 64, ""
	client.Get(editPage).AssertServerError()
}

func TestFileUploadsRejectInvalidSettingsBeforeHandlingRequests(t *testing.T) {
	field := func() *forms.FileUpload { return forms.NewFileUpload("cover").Upload(documents()) }
	for _, test := range []struct {
		field   *forms.FileUpload
		problem string
	}{
		{field().MinFiles(-1), "MinFiles"},
		{field().MaxFiles(2).Multiple(true).MinFiles(3), "MinFiles"},
		{field().Multiple(true).MaxFiles(-1), "MaxFiles"},
		{field().MaxFiles(0), "MaxFiles"},
		{field().Multiple(true).MaxFiles(0), "MaxFiles"},
		{field().MaxFiles(2).Multiple(false), "MaxFiles"},
		{field().MaxParallelUploads(0), "MaxParallelUploads"},
		{field().PanelLayout("list"), "PanelLayout"},
		{field().PanelLayout(""), "PanelLayout"},
		{field().Avatar().Multiple(true).MaxFiles(2), "Avatar"},
		{field().MIMETypeMap(map[string]string{".png": "image/png"}), "MIMETypeMap"},
		{field().MIMETypeMap(map[string]string{"PNG": "image/png"}), "MIMETypeMap"},
		{field().MIMETypeMap(map[string]string{"": "image/png"}), "MIMETypeMap"},
		{field().MIMETypeMap(map[string]string{"jpg": "image/jpeg"}), "MIMETypeMap"},
		{field().ImageAspectRatio("16/9"), "ImageAspectRatio"},
		{field().ImageAspectRatio([]string{"1:1", "0:1"}), "ImageAspectRatio"},
		{field().ImageAspectRatio("Inf:1"), "ImageAspectRatio"},
		{field().ImageAspectRatio("NaN:1"), "ImageAspectRatio"},
		{field().ImageAspectRatio("1:-1"), "ImageAspectRatio"},
		{field().ImageAspectRatio(" 1:1"), "ImageAspectRatio"},
		{field().ImageAspectRatio("+1:1"), "ImageAspectRatio"},
		{field().ImageAspectRatio("1e2:1"), "ImageAspectRatio"},
		{field().ImageAspectRatio("0x10:1"), "ImageAspectRatio"},
		{field().ImageAspectRatio("1.:1"), "ImageAspectRatio"},
		{field().ImageAspectRatio("0.0:1"), "ImageAspectRatio"},
		{field().Rules([]validation.Rule{forms.NewDimensions().MinWidth(10).MaxWidth(5)}), "Dimensions"},
		{field().Rules([]validation.Rule{forms.NewDimensions().MinHeight(-1)}), "Dimensions"},
		{field().ImageEditor(true).ImageEditorAspectRatioOptions([]string{"1:1", "0:1"}), "ImageEditorAspectRatioOptions"},
		{field().ImageEditor(true).ImageEditorAspectRatioOptions([]string{"1:1", ""}), "ImageEditorAspectRatioOptions"},
		{field().AutomaticallyCropImagesToAspectRatio(true), "AutomaticallyCropImagesToAspectRatio"},
		{field().ImageAspectRatio([]string{"1:1", "4:3"}).AutomaticallyCropImagesToAspectRatio(true), "AutomaticallyCropImagesToAspectRatio"},
		{field().AutomaticallyOpenImageEditorForAspectRatio(true), "AutomaticallyOpenImageEditorForAspectRatio"},
		{field().EditableSVGs(true), "EditableSVGs requires ImageEditor"},
		{field().AutomaticallyResizeImagesToWidth(-1), "AutomaticallyResizeImagesToWidth"},
		{field().AutomaticallyResizeImagesToHeight(-1), "AutomaticallyResizeImagesToHeight"},
		{field().AutomaticallyResizeImagesToWidth(0), "AutomaticallyResizeImagesToWidth"},
		{field().AutomaticallyResizeImagesToHeight(0), "AutomaticallyResizeImagesToHeight"},
		{field().AutomaticallyResizeImagesMode("stretch"), "AutomaticallyResizeImagesMode"},
	} {
		form := forms.NewForm("form").Schema([]filament.Component{test.field})
		if err := startupError(fileUploadPanel(form)); err == nil || !strings.Contains(err.Error(), test.problem) {
			t.Errorf("got %v, want a problem with %s", err, test.problem)
		}
	}

	for _, types := range [][]string{{"image/jpeg"}, {"image/png", "image/svg+xml"}} {
		form := forms.NewForm("form").Schema([]filament.Component{
			field().AcceptedFileTypes(types...).ImageEditor(true).EditableSVGs(true),
		})
		if err := startupError(fileUploadPanel(form)); err == nil || !strings.Contains(err.Error(), "AcceptedFileTypes") {
			t.Errorf("got %v, want a problem with AcceptedFileTypes %v for EditableSVGs", err, types)
		}
	}

	upload := documents().AcceptedFileTypes("image/png", "image/gif")
	cover := field().Upload(upload).AutomaticallyResizeImagesToWidth(100)
	form := forms.NewForm("form").Schema([]filament.Component{cover})
	if err := startupError(fileUploadPanel(form)); err == nil || !strings.Contains(err.Error(), "AcceptedFileTypes") {
		t.Errorf("got %v, want a problem with AcceptedFileTypes", err)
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
			upload := documents().AcceptedFileTypes("image/png", "text/plain").MaxSize(4)
			field := forms.NewFileUpload("files").Upload(upload).Multiple(true).MaxFiles(3)
			if ctx.String("kind") == "portrait" {
				upload.AcceptedFileTypes("image/png").MinSize(1).MaxSize(2)
				field.MinFiles(1).MaxFiles(1).Rules([]validation.Rule{forms.NewDimensions().MinHeight(16)})
			}

			return []filament.Component{field}, nil
		}),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.schema.0.props.acceptedFileTypes", []string{"image/png", "text/plain"}).
		AssertProp("page.schema.0.schema.1.schema.0.props.minSize", nil).
		AssertProp("page.schema.0.schema.1.schema.0.props.maxSize", 4).
		AssertProp("page.schema.0.schema.1.schema.0.props.maxFiles", 3)
	client.PostJSON(methodsURL, map[string]any{
		"form": "form", "component": "form", "method": "afterStateUpdated", "updated": []string{"kind"}, "state": map[string]string{"kind": "portrait"},
	}).AssertOK().
		AssertJSONPath("schema.1.schema.0.props.acceptedFileTypes", []string{"image/png"}).
		AssertJSONPath("schema.1.schema.0.props.minSize", 1).AssertJSONPath("schema.1.schema.0.props.maxSize", 2).
		AssertJSONPath("schema.1.schema.0.props.minFiles", 1).AssertJSONPath("schema.1.schema.0.props.maxFiles", 1).
		AssertJSONPath("schema.1.schema.0.props.image", nil)

	portrait := func(file webtest.File) *webtest.Response {
		return client.WithHeader("X-Filament-Upload", "upload").Upload(methodsURL, url.Values{
			"form": {"form"}, "component": {"form.files"}, "state": {`{"kind":"portrait"}`},
		}, file)
	}
	// PNG decoders ignore trailing bytes, so padding reaches the minimum size.
	padded := func(name string, width, height int) webtest.File {
		photo := webtest.FakeImage("file", name, width, height)
		photo.Content = append(photo.Content, make([]byte, 1024-len(photo.Content))...)

		return photo
	}
	photo := padded("portrait.png", 8, 16)
	valid := portrait(photo).AssertCreated().JSON[filament.UploadFile]().Reference
	state := map[string]any{"kind": "portrait", "files": []string{valid}}
	assertSubmitted(t, submit(client, state))
	for _, file := range []webtest.File{
		{Field: "file", Name: "notes.txt", Content: bytes.Repeat([]byte("text"), 256)},
		{Field: "file", Name: "small.png", Content: photo.Content[:16]},
		{Field: "file", Name: "large.png", Content: append(slices.Clone(photo.Content), make([]byte, 2048)...)},
	} {
		portrait(file).AssertUnprocessable()
		other := uploadFile(client, methodsURL, "form.files", file).AssertCreated().JSON[filament.UploadFile]()
		state["files"] = []string{other.Reference}
		assertErrors(t, submit(client, state), "files")
	}
	short := portrait(padded("short.png", 8, 8)).AssertCreated().JSON[filament.UploadFile]().Reference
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
		forms.NewFileUpload("cover").Upload(upload).Required(true).Validated(false).StoreFiles(false),
		forms.NewFileUpload("photos").Upload(upload).Multiple(true).StoreFiles(false),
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
			if _, err := ctx.CurrentUpload().Temporary(reference); err != nil {
				return "", err
			}
			processed = append(processed, reference)

			return fmt.Sprintf("new-%d", len(processed)), nil
		}
		paths := map[string]string{}
		policy := documents().Disk("public").Directory("uploads").GetUploadedFileNameForStorageUsing(func(_ *filament.Context, file filament.UploadFile) (string, error) {
			return paths[file.Reference], nil
		})
		form := recordingForm(&submitted).Schema([]filament.Component{
			forms.NewFileUpload("cover").Upload(policy).WithFileNames(named).MoveFiles(true),
			forms.NewFileUpload("gallery").Upload(policy).Multiple(true).WithFileNames(named).StoreFiles(false).StoreFiles(true),
			forms.NewFileUpload("photos").Upload(policy).Multiple(true).WithFileNames(named).SaveUploadedFileUsing(store),
			forms.NewFileUpload("other").Upload(policy).StoreFiles(false),
			forms.NewFileUpload("original").Upload(policy).SaveUploadedFileUsing(store).StoreFiles(false),
			forms.NewFileUpload("empty").Upload(policy),
			forms.NewFileUpload("unused").Upload(policy).Submitted(false),
			forms.NewTextInput("title").Required(true),
			actions.NewAction("review").ValidateParentForm(true).Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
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
		policy.ResolveExistingUsing(func(ctx *filament.Context, reference string) (string, error) {
			if reference == "saved" && ctx.UploadScope() == "member" {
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
		want["gallery"] = []any{file("saved", "Saved"), file("uploads/gallery.png", "Gallery")}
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
		forms.NewFileUpload("photo").Upload(policy).SaveUploadedFileUsing(func(*filament.Context, string) (string, error) {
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
		forms.NewFileUpload("cover").Upload(documents()).SaveUploadedFileUsing(func(*filament.Context, string) (string, error) {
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

func TestFileUploadsSubmitRestoredFilledReferencesWithoutReadingThem(t *testing.T) {
	var submitted map[string]any
	form := recordingForm(&submitted).FillUsing(func(*filament.Context) (any, error) {
		return map[string]string{"cover": "no-longer-available"}, nil
	}).Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(documents()).Disabled(true).SubmittedWhenDisabled(true).Validated(false),
	})
	client := newClient(t, fileUploadPanel(form))
	// The disabled field keeps the value the form filled, which needs no policy.
	assertSubmitted(t, submit(client, map[string]any{"cover": nil}))
	assertJSONEqual(t, submitted, map[string]any{"cover": "no-longer-available"})
}

func TestFileUploadsShowAndSubmitFilesTheFormFillsInAnyRepeaterItemButDenyOtherPaths(t *testing.T) {
	var submitted map[string]any
	form := forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{
			"cover": "covers/a.png", "rows": []any{map[string]any{"photo": "rows/b.png"}, map[string]any{"photo": "rows/c.png"}},
			"groups": []any{map[string]any{"items": []any{map[string]any{"photo": "nested/d.png"}}}},
		}, nil
	}).Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(documents()),
		forms.NewRepeater("rows").Schema([]filament.Component{forms.NewFileUpload("photo").Upload(documents())}),
		forms.NewRepeater("groups").Schema([]filament.Component{
			forms.NewRepeater("items").Schema([]filament.Component{forms.NewFileUpload("photo").Upload(documents())}),
		}),
	}).SubmitUsing(func(_ *filament.Context, values map[string]any) error {
		submitted = values

		return nil
	})
	client := newClient(t, fileUploadPanel(form))
	image := webtest.FakeImage("file", "photo.png", 8, 8)
	for _, name := range []string{"covers/a.png", "rows/b.png", "rows/c.png", "nested/d.png", "secret.png"} {
		if err := client.Disk("local").Put(client.Context(), name, image.Content); err != nil {
			t.Fatal(err)
		}
	}
	itemMetadata := func(component, reference string, state map[string]any) *webtest.Response {
		return client.WithHeader("X-Filament-Upload", "metadata").PostJSON(methodsURL, map[string]any{"component": component, "reference": reference, "state": state})
	}

	file := metadata(client, methodsURL, "form.cover", "covers/a.png").AssertOK().JSON[filament.UploadFile]()
	if file.Reference != "covers/a.png" || file.MIMEType != "image/png" {
		t.Errorf("got %+v, want the filled PNG", file)
	}
	metadata(client, methodsURL, "form.cover", "secret.png").AssertNotFound()
	// Items match in any order: a value filled in one item may move to another.
	itemMetadata("form.rows.moved.photo", "rows/c.png", map[string]any{"rows": []string{"moved"}}).AssertOK()
	metadata(client, methodsURL, "form.cover", "rows/c.png").AssertNotFound()
	nested := map[string]any{"groups": []string{"g"}, "groups.g.items": []string{"i"}}
	itemMetadata("form.groups.g.items.i.photo", "nested/d.png", nested).AssertOK()
	itemMetadata("form.groups.g.items.i.photo", "rows/c.png", nested).AssertNotFound()
	itemMetadata("form.rows.moved.photo", "nested/d.png", map[string]any{"rows": []string{"moved"}}).AssertNotFound()

	state := map[string]any{
		"cover": "covers/a.png", "rows": []string{"moved", "added"}, "rows.moved.photo": "rows/c.png", "rows.added.photo": "secret.png",
		"groups": []string{"g"}, "groups.g.items": []string{"i", "j"}, "groups.g.items.i.photo": "nested/d.png", "groups.g.items.j.photo": "secret.png",
	}
	assertErrors(t, submit(client, state), "rows.added.photo", "groups.g.items.j.photo")
	state["rows"], state["rows.added.photo"] = []string{"moved"}, nil
	state["groups.g.items"], state["groups.g.items.j.photo"] = []string{"i"}, nil
	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, submitted, map[string]any{
		"cover": "covers/a.png", "rows": []any{map[string]any{"photo": "rows/c.png"}},
		"groups": []any{map[string]any{"items": []any{map[string]any{"photo": "nested/d.png"}}}},
	})
}

func TestFileUploadsAcceptAFilledStorageCallbackIDWithoutReadingADiskFileOfThatName(t *testing.T) {
	// The callback's IDs are never disk paths, even while files aren't stored.
	for _, store := range []bool{true, false} {
		var submitted map[string]any
		form := recordingForm(&submitted).FillUsing(func(*filament.Context) (any, error) {
			return map[string]string{"avatar": "42"}, nil
		}).Schema([]filament.Component{
			forms.NewFileUpload("avatar").Upload(documents()).StoreFiles(store).SaveUploadedFileUsing(func(*filament.Context, string) (string, error) {
				return "43", nil
			}),
		})
		client := newClient(t, fileUploadPanel(form))
		// A readable image named like the ID: previewing it would show the wrong file.
		if err := client.Disk("local").Put(client.Context(), "42", webtest.FakeImage("file", "photo.png", 8, 8).Content); err != nil {
			t.Fatal(err)
		}

		metadata(client, methodsURL, "form.avatar", "42").AssertNotFound()
		assertSubmitted(t, submit(client, map[string]any{"avatar": "42"}))
		assertJSONEqual(t, submitted, map[string]any{"avatar": "42"})
		assertErrors(t, submit(client, map[string]any{"avatar": "41"}), "avatar")
	}
}

func TestFileUploadsInspectRestoredHiddenReferencesOnlyDuringValidation(t *testing.T) {
	owner, restored := "member", ""
	policy := documents().ScopeUsing(func(*filament.Context) (string, error) { return owner, nil })
	form := forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]string{"cover": restored}, nil
	}).Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(policy).SubmittedWhenHidden(true).Validated(false).StoreFiles(false).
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
		forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
			forms.NewFileUpload("photo").Upload(documents()).Required(true).StoreFiles(false).
				SubmitUsing(func(ctx *filament.Context, value any) (any, error) {
					path, err := ctx.CurrentUpload().Store(value.(string))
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

func TestFileUploadsStillEnforceMinimumSizesWithoutBrowserMetadata(t *testing.T) {
	upload := documents().AcceptedFileTypes("text/plain").MaxSize(2).MinSize(2).MinSize(1).
		ResolveExistingUsing(func(*filament.Context, string) (string, error) { return "document.txt", nil })
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("document").Upload(upload).FetchFileInformation(false),
	})
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.fetchFileInformation", false).
		AssertProp("page.schema.0.schema.0.props.minSize", 1).AssertProp("page.schema.0.schema.0.props.chunkSize", nil)
	file := webtest.File{Field: "file", Name: "document.txt", Content: bytes.Repeat([]byte("t"), 1023)}
	uploadFile(client, methodsURL, "form.document", file).AssertUnprocessable()
	if err := client.Disk("local").Put(client.Context(), file.Name, file.Content); err != nil {
		t.Fatal(err)
	}
	metadata(client, methodsURL, "form.document", "existing").AssertNotFound()
	assertErrors(t, submit(client, map[string]any{"document": "existing"}), "document")
	file.Content = bytes.Repeat([]byte("t"), 1024)
	uploaded := uploadFile(client, methodsURL, "form.document", file).AssertCreated().JSON[filament.UploadFile]()
	assertSubmitted(t, submit(client, map[string]any{"document": uploaded.Reference}))
}

func TestFileUploadsValidateFileNamesAndCountsBeforeReadingFilesAndKeepTheirOrder(t *testing.T) {
	reads := 0
	upload := documents().ResolveExistingUsing(func(_ *filament.Context, reference string) (string, error) {
		reads++
		if reference == "first" || reference == "second" {
			return "photos/" + reference + ".png", nil
		}

		return "", nil
	})
	var received map[string]any
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("photos").Upload(upload).MaxFiles(2).Multiple(true).MinFiles(2).WithFileNames(true).StoreFiles(false),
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
	upload := filament.NewUpload("documents").MaxSize(1).ScopeUsing(func(*filament.Context) (string, error) { return "member", nil })
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(upload).ImageAspectRatio("16:9"),
	})
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.acceptedFileTypes", []string{"image/jpeg", "image/png"}).
		AssertProp("page.schema.0.schema.0.props.image", nil)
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
	upload := filament.NewUpload("documents").MaxSize(1).ScopeUsing(func(*filament.Context) (string, error) { return "member", nil })
	client := newClient(t, uploadPanel("admin", upload))
	uploadFile(client, methodsURL, "form.reference", photo).AssertUnprocessable()

	upload = documents().AcceptedFileTypes("image/webp")
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(upload).ImageEditor(true).ImageAspectRatio("16:9"),
		forms.NewFileUpload("original").Upload(upload).ImageAspectRatio([]string{"1:1", "16:9"}),
		forms.NewFileUpload("square").Upload(upload).ImageAspectRatio("1:1"),
	})
	client = newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.acceptedFileTypes", []string{"image/webp"}).
		AssertProp("page.schema.0.schema.1.props.image", nil)
	file := uploadFile(client, methodsURL, "form.cover", photo).AssertCreated().JSON[filament.UploadFile]()
	original := uploadFile(client, methodsURL, "form.original", photo).AssertCreated().JSON[filament.UploadFile]()
	square := uploadFile(client, methodsURL, "form.square", photo).AssertCreated().JSON[filament.UploadFile]()
	assertSubmitted(t, submit(client, map[string]any{"cover": file.Reference, "original": original.Reference}))
	assertErrors(t, submit(client, map[string]any{"square": square.Reference}), "square")
	photo.Content = photo.Content[:16]
	truncated := uploadFile(client, methodsURL, "form.original", photo).AssertCreated().JSON[filament.UploadFile]()
	assertErrors(t, submit(client, map[string]any{"original": truncated.Reference}), "original")
}

func TestFileUploadsCheckInclusiveDimensionsOnNewAndExistingImagesWithOrWithoutProcessing(t *testing.T) {
	upload := documents().ResolveExistingUsing(func(*filament.Context, string) (string, error) { return "photo.png", nil })
	bounds := []validation.Rule{forms.NewDimensions().MinWidth(8).MaxWidth(16).MinHeight(4).MaxHeight(10)}
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("processed").Upload(upload).ImageEditor(true).Rules(bounds),
		forms.NewFileUpload("original").Upload(upload).Rules(bounds).FetchFileInformation(false),
		forms.NewTextInput("caption").Rules(bounds),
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
		response := submit(client, map[string]any{"processed": file.Reference, "original": "existing", "caption": "Sunset"})
		if test.valid {
			assertSubmitted(t, response)
		} else {
			assertErrors(t, response, "original", "processed")
		}
	}
}

func TestFileUploadsAcceptAnyConfiguredRatioWithoutEditorOptionsRestrictingImages(t *testing.T) {
	upload := documents()
	options := []string{"4:3", "16:9"}
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(upload).ImageEditor(true).ImageAspectRatio([]string{"1:1", "4:3", "16:9"}),
		forms.NewFileUpload("free").Upload(upload).ImageEditor(true).ImageEditorAspectRatioOptions(options).ImageEditorFreeAspectRatio(true),
	})
	options[1] = "2:1"
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.image.imageAspectRatio", 1).
		AssertProp("page.schema.0.schema.1.props.image.imageAspectRatio", nil).
		AssertProp("page.schema.0.schema.1.props.image.imageEditorAspectRatioOptions", []any{nil, 4.0 / 3, 16.0 / 9})
	for _, height := range []int{16, 12, 9} {
		file := uploadFile(client, methodsURL, "form.cover", webtest.FakeImage("file", "photo.png", 16, height)).AssertCreated().JSON[filament.UploadFile]()
		assertSubmitted(t, submit(client, map[string]any{"cover": file.Reference}))
	}
	wide := uploadFile(client, methodsURL, "form.cover", webtest.FakeImage("file", "wide.png", 16, 8)).AssertCreated().JSON[filament.UploadFile]()
	assertErrors(t, submit(client, map[string]any{"cover": wide.Reference}), "cover")
	free := uploadFile(client, methodsURL, "form.free", webtest.FakeImage("file", "wide.png", 16, 8)).AssertCreated().JSON[filament.UploadFile]()
	assertSubmitted(t, submit(client, map[string]any{"free": free.Reference}))
}

func TestFileUploadsKeepMIMEAndRatioChecksWithEditableSVGsAndTheCropPrompt(t *testing.T) {
	upload := documents()
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("logo").Upload(upload).ImageEditor(true).EditableSVGs(true),
		forms.NewFileUpload("cover").Upload(upload).ImageAspectRatio("2:1").AutomaticallyOpenImageEditorForAspectRatio(true),
	})
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.acceptedFileTypes", []string{"image/png"}).
		AssertProp("page.schema.0.schema.0.props.image.editableSvgs", true).
		AssertProp("page.schema.0.schema.0.props.image.automaticallyOpenImageEditorForAspectRatio", false).
		AssertProp("page.schema.0.schema.1.props.image.imageEditor", false).
		AssertProp("page.schema.0.schema.1.props.image.automaticallyOpenImageEditorForAspectRatio", true).
		AssertProp("page.schema.0.schema.1.props.image.editableSvgs", false)
	uploadFile(client, methodsURL, "form.logo", webtest.File{Field: "file", Name: "logo.svg", Content: []byte(`<svg xmlns="http://www.w3.org/2000/svg"/>`)}).AssertUnprocessable()
	logo := uploadFile(client, methodsURL, "form.logo", webtest.FakeImage("file", "logo.png", 8, 8)).AssertCreated().JSON[filament.UploadFile]()
	square := uploadFile(client, methodsURL, "form.cover", webtest.FakeImage("file", "logo.png", 8, 8)).AssertCreated().JSON[filament.UploadFile]()
	wide := uploadFile(client, methodsURL, "form.cover", webtest.FakeImage("file", "cover.png", 16, 8)).AssertCreated().JSON[filament.UploadFile]()
	assertErrors(t, submit(client, map[string]any{"cover": square.Reference}), "cover")
	assertSubmitted(t, submit(client, map[string]any{"logo": logo.Reference, "cover": wide.Reference}))
}

func TestFileUploadsMoveOnlyTemporaryFilesAfterASuccessfulCopy(t *testing.T) {
	var stored string
	upload := documents().Disk("public").Directory("uploads").ResolveExistingUsing(func(_ *filament.Context, reference string) (string, error) {
		if reference == "existing" {
			return stored, nil
		}

		return "", nil
	})
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(upload).StoreFiles(false),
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

type uploadingUser struct {
	ID int64
}

func (u uploadingUser) AuthIdentifier() string {
	return strconv.FormatInt(u.ID, 10)
}

func (uploadingUser) AuthPassword() string {
	return ""
}

func (uploadingUser) AuthRememberToken() string {
	return ""
}

func TestFileUploadsWithoutAPolicyLetOnlyTheSignedInUserUploadAndStoreAtTheDiskRoot(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{forms.NewFileUpload("cover")}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.acceptedFileTypes", []string{"image/jpeg", "image/png"}).
		AssertProp("page.schema.0.schema.0.props.maxSize", 12288).
		AssertProp("page.schema.0.schema.0.props.minSize", nil)
	photo := webtest.FakeImage("file", "cover.png", 8, 8)
	uploadFile(client, methodsURL, "form.cover", photo).AssertForbidden()

	member := client.ActingAs(&uploadingUser{ID: 7})
	file := uploadFile(member, methodsURL, "form.cover", photo).AssertCreated().JSON[filament.UploadFile]()
	metadata(member, methodsURL, "form.cover", file.Reference).AssertOK()
	metadata(client.ActingAs(&uploadingUser{ID: 8}), methodsURL, "form.cover", file.Reference).AssertNotFound()
	metadata(client, methodsURL, "form.cover", file.Reference).AssertForbidden()

	assertSubmitted(t, submit(member, map[string]any{"cover": file.Reference}))
	stored, _ := submitted["cover"].(string)
	if path.Dir(stored) != "." || path.Ext(stored) != ".png" {
		t.Fatalf("got %q, want a stored PNG at the disk root", stored)
	}
	client.Disk("local").AssertContents(stored, string(photo.Content))
}

func TestFileUploadsOverridePolicySettingsForTheFieldInEitherOrder(t *testing.T) {
	var submitted map[string]any
	link := func(url string) func(*filament.Context, filament.UploadFile) (string, error) {
		return func(*filament.Context, filament.UploadFile) (string, error) { return url, nil }
	}
	policy := documents().Disk("public").Directory("shared").MaxSize(4)
	notes := forms.NewFileUpload("notes").Upload(policy).
		Disk("local").Directory(func(*filament.Context) (string, error) { return "notes", nil }).
		MaxSize(2).MinSize(1).AcceptedFileTypes("text/plain").
		GetUploadedFileNameForStorageUsing(func(*filament.Context, filament.UploadFile) (string, error) { return "minutes", nil }).
		GetOpenableFileURLUsing(link("/open")).GetDownloadableFileURLUsing(link("/download"))
	policy.Disk("public").Directory("later").MaxSize(1).AcceptedFileTypes("image/png").
		GetUploadedFileNameForStorageUsing(func(*filament.Context, filament.UploadFile) (string, error) { return "photo", nil }).
		GetOpenableFileURLUsing(link("/policy")).GetDownloadableFileURLUsing(link("/policy"))
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		notes,
		forms.NewFileUpload("photo").Upload(policy),
		forms.NewFileUpload("cover").Upload(policy).Image(),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.acceptedFileTypes", []string{"text/plain"}).
		AssertProp("page.schema.0.schema.0.props.minSize", 1).
		AssertProp("page.schema.0.schema.0.props.maxSize", 2).
		AssertProp("page.schema.0.schema.1.props.acceptedFileTypes", []string{"image/png"}).
		AssertProp("page.schema.0.schema.1.props.minSize", nil).
		AssertProp("page.schema.0.schema.1.props.maxSize", 1).
		AssertProp("page.schema.0.schema.2.props.acceptedFileTypes", []string{"image/jpeg", "image/png", "image/webp"})

	text := webtest.File{Field: "file", Name: "minutes.txt", Content: bytes.Repeat([]byte("t"), 1500)}
	uploadFile(client, methodsURL, "form.photo", text).AssertUnprocessable()
	note := uploadFile(client, methodsURL, "form.notes", text).AssertCreated()
	note.AssertJSONPath("openUrl", "/open").AssertJSONPath("downloadUrl", "/download")
	photo := webtest.FakeImage("file", "photo.png", 8, 8)
	uploadFile(client, methodsURL, "form.notes", photo).AssertUnprocessable()
	picture := uploadFile(client, methodsURL, "form.photo", photo).AssertCreated()
	picture.AssertJSONPath("openUrl", "/policy")

	assertSubmitted(t, submit(client, map[string]any{
		"notes": note.JSON[filament.UploadFile]().Reference, "photo": picture.JSON[filament.UploadFile]().Reference,
	}))
	if submitted["notes"] != "notes/minutes.txt" || submitted["photo"] != "later/photo.png" {
		t.Fatalf("got %v, want the field's and the policy's own destinations", submitted)
	}
	client.Disk("local").AssertContents("notes/minutes.txt", string(text.Content))
	client.Disk("public").AssertContents("later/photo.png", string(photo.Content))
}

func TestFileUploadsCanRetryMovesWhenTheSubmitHandlerRejectsAnotherField(t *testing.T) {
	policy := documents().Disk("public").Directory("uploads").GetUploadedFileNameForStorageUsing(func(*filament.Context, filament.UploadFile) (string, error) {
		return "cover", nil
	})
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(policy).MoveFiles(true),
		forms.NewTextInput("title"),
	}).SubmitUsing(func(_ *filament.Context, values map[string]string) error {
		if values["cover"] != "uploads/cover.png" {
			t.Fatalf("got %q, want uploads/cover.png", values["cover"])
		}
		if values["title"] == "Taken" {
			var invalid validation.Errors
			invalid.Add("title", "Unavailable.")

			return &web.InputError{Fields: invalid}
		}

		return nil
	}))
	photo := webtest.FakeImage("file", "cover.png", 8, 8)
	file := uploadFile(client, methodsURL, "form.cover", photo).AssertCreated().JSON[filament.UploadFile]()
	assertErrors(t, submit(client, map[string]any{"cover": file.Reference, "title": "Taken"}), "title")
	metadata(client, methodsURL, "form.cover", file.Reference).AssertOK()
	assertUploadFiles(t, client, "public")
	assertSubmitted(t, submit(client, map[string]any{"cover": file.Reference, "title": "Available"}))
	client.Disk("public").AssertContents("uploads/cover.png", string(photo.Content))
	metadata(client, methodsURL, "form.cover", file.Reference).AssertNotFound()
}

func TestSavingAFormComponentRequiresARefillBeforeStoringTemporaryUploads(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(documents().Disk("public")).MoveFiles(true),
		actions.NewAction("save").SaveFormComponentOnly("cover"),
	}))
	photo := webtest.FakeImage("file", "cover.png", 8, 8)
	file := uploadFile(client, methodsURL, "form.cover", photo).AssertCreated().JSON[filament.UploadFile]()
	request := call("form.save", "action", nil, map[string]any{"cover": file.Reference})
	client.PostJSON(methodsURL, request).AssertServerError()
	metadata(client, methodsURL, "form.cover", file.Reference).AssertOK()
	assertUploadFiles(t, client, "public")
	if submitted != nil {
		t.Fatal("the form submitted without a way to refill the stored reference")
	}
}

func TestSavingAFormComponentKeepsMovedFilesTemporaryWhenTheActionRollsBack(t *testing.T) {
	halt := true
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).FillUsing(func(*filament.Context) (map[string]any, error) {
		return submitted, nil
	}).Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(documents().Disk("public")).MoveFiles(true),
		actions.NewAction("save").SaveFormComponentOnly("cover").DatabaseTransaction(true).
			After(func(ctx *filament.Context) error {
				if halt {
					return filament.ErrHalt
				}
				ctx.PartialSuccess("Saved without notifying the editor.")

				return nil
			}),
	}))
	photo := webtest.FakeImage("file", "cover.png", 8, 8)
	file := uploadFile(client, methodsURL, "form.cover", photo).AssertCreated().JSON[filament.UploadFile]()
	request := call("form.save", "action", nil, map[string]any{"cover": file.Reference})
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("outcome", "halt").AssertJSONMissingPath("savedPaths")
	metadata(client, methodsURL, "form.cover", file.Reference).AssertOK()
	assertUploadFiles(t, client, "public")

	halt = false
	response := client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("savedPaths", []string{"cover"}).
		AssertJSONPath("outcome", "partialSuccess").AssertJSONPath("message", "Saved without notifying the editor.")
	stored := submitted["cover"].(string)
	response.AssertJSONPath("state.cover", stored)
	metadata(client, methodsURL, "form.cover", file.Reference).AssertNotFound()
	assertSubmitted(t, submit(client, map[string]any{"cover": stored}))
	assertUploadFiles(t, client, "public", stored)
}

func TestFileUploadsMoveStoredFilesOnlyWhenAsked(t *testing.T) {
	var submitted map[string]any
	moving := true
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewFileUpload("moved").Upload(documents().Disk("public")).MoveFiles(true),
		forms.NewFileUpload("copied").Upload(documents().Disk("public")).MoveFiles(true).
			MoveFiles(func(*filament.Context) (bool, error) { return !moving, nil }),
	}))
	photo := webtest.FakeImage("file", "photo.png", 8, 8)
	moved := uploadFile(client, methodsURL, "form.moved", photo).AssertCreated().JSON[filament.UploadFile]()
	copied := uploadFile(client, methodsURL, "form.copied", photo).AssertCreated().JSON[filament.UploadFile]()
	assertSubmitted(t, submit(client, map[string]any{"moved": moved.Reference, "copied": copied.Reference}))
	assertUploadFiles(t, client, "public", submitted["moved"].(string), submitted["copied"].(string))
	metadata(client, methodsURL, "form.moved", moved.Reference).AssertNotFound()
	metadata(client, methodsURL, "form.copied", copied.Reference).AssertOK()
}

func TestFileUploadsResolveImageAspectRatiosFromACallbackOnEachRequest(t *testing.T) {
	ratios := []string{"2:1"}
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("cover").Upload(documents()).ImageEditor(true).
			ImageAspectRatio(func(*filament.Context) ([]string, error) { return ratios, nil }),
	})
	client := newClient(t, fileUploadPanel(form))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.image.imageAspectRatio", 2)
	wide := uploadFile(client, methodsURL, "form.cover", webtest.FakeImage("file", "wide.png", 16, 8)).AssertCreated().JSON[filament.UploadFile]()
	square := uploadFile(client, methodsURL, "form.cover", webtest.FakeImage("file", "square.png", 8, 8)).AssertCreated().JSON[filament.UploadFile]()
	assertSubmitted(t, submit(client, map[string]any{"cover": wide.Reference}))
	assertErrors(t, submit(client, map[string]any{"cover": square.Reference}), "cover")
	ratios = []string{"1:1", "4:3"}
	assertSubmitted(t, submit(client, map[string]any{"cover": square.Reference}))
	ratios = []string{"1 : 1"}
	client.Get(editPage).AssertServerError()
}

func TestFileUploadsOnlyDecodeImagesForARatioOrDimensionsRule(t *testing.T) {
	// The PNG signature passes MIME detection but its header can't be decoded.
	broken := webtest.File{Field: "file", Name: "broken.png", Content: []byte("\x89PNG\r\n\x1a\nbroken")}
	form := forms.NewForm("form").Schema([]filament.Component{
		forms.NewFileUpload("edited").Upload(documents()).ImageEditor(true).AutomaticallyResizeImagesToWidth(100),
		forms.NewFileUpload("bounded").Upload(documents()).ImageEditor(true).Rules([]validation.Rule{forms.NewDimensions().MaxWidth(100)}),
	})
	client := newClient(t, fileUploadPanel(form))
	edited := uploadFile(client, methodsURL, "form.edited", broken).AssertCreated().JSON[filament.UploadFile]()
	bounded := uploadFile(client, methodsURL, "form.bounded", broken).AssertCreated().JSON[filament.UploadFile]()
	assertSubmitted(t, submit(client, map[string]any{"edited": edited.Reference}))
	assertErrors(t, submit(client, map[string]any{"bounded": bounded.Reference}), "bounded")
}

func TestFileUploadsSubmitExistingReferencesUnchangedWhileStoringNewFiles(t *testing.T) {
	var submitted map[string]any
	saves := 0
	policy := documents().Disk("public").ResolveExistingUsing(func(_ *filament.Context, reference string) (string, error) {
		if reference == "saved" {
			return "photos/saved.png", nil
		}

		return "", nil
	})
	form := recordingForm(&submitted).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"locked": "saved", "moved": "saved", "custom": "saved"}, nil
	}).Schema([]filament.Component{
		forms.NewFileUpload("locked").Upload(policy).Disabled(true).SubmittedWhenDisabled(true),
		forms.NewFileUpload("moved").Upload(policy).MoveFiles(true),
		forms.NewFileUpload("custom").Upload(policy).SaveUploadedFileUsing(func(*filament.Context, string) (string, error) {
			saves++

			return "new", nil
		}),
	})
	client := newClient(t, fileUploadPanel(form))
	photo := webtest.FakeImage("file", "saved.png", 8, 8)
	if err := client.Disk("public").Put(client.Context(), "photos/saved.png", photo.Content); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, submit(client, map[string]any{"locked": "saved", "moved": "saved", "custom": "saved"}))
	assertJSONEqual(t, submitted, map[string]any{"locked": "saved", "moved": "saved", "custom": "saved"})
	if saves != 0 {
		t.Fatalf("got %d saves, want existing references to skip the callback", saves)
	}
	assertUploadFiles(t, client, "public", "photos/saved.png")
}
