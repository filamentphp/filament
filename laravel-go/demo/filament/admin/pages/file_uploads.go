package pages

import (
	"net/url"
	"path"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type namedFile struct {
	Reference string `json:"reference"`
	Name      string `json:"name"`
}

type profile struct {
	Avatar  *namedFile  `json:"avatar"`
	Gallery []namedFile `json:"gallery"`
}

func Documents() *filament.Upload {
	return sessionUpload("documents").
		AcceptedFileTypes("application/pdf").
		MaxSize(8 << 10).
		GetDownloadableFileURLUsing(func(ctx *filament.Context, file filament.UploadFile) (string, error) {
			// Cross-origin downloads need an attachment header that `TemporaryURL()` can't set.
			link, err := signedFileURL(ctx, file)
			if err != nil || !strings.HasPrefix(link, "/") {
				return "", err
			}

			return link, nil
		})
}

func sessionUpload(name string) *filament.Upload {
	return filament.NewUpload(name).
		ScopeUsing(func(ctx *filament.Context) (string, error) {
			return name + ":" + ctx.Request().Session().ID(), nil
		}).
		Directory(name).
		ResolveExistingUsing(func(ctx *filament.Context, reference, _ string) (string, error) {
			paths, _ := ctx.Request().Session().Value[map[string]string](name + "-paths")

			return paths[reference], nil
		}).
		PreviewURLUsing(signedFileURL)
}

func signedFileURL(ctx *filament.Context, file filament.UploadFile) (string, error) {
	link, err := file.Disk.TemporaryURL(ctx, file.Path, 5*time.Minute)
	if err != nil {
		return "", err
	}
	preview, err := url.Parse(link)
	if err != nil {
		return "", err
	}
	if preview.Query().Has("X-Amz-Signature") {
		return link, nil
	}

	return preview.RequestURI(), nil
}

func FileUploads(documents *filament.Upload) *filament.Page {
	photos := sessionUpload("photos").
		AcceptedFileTypes("image/jpeg", "image/png", "image/webp").
		MaxSize(2 << 10)

	return filament.NewPage("file-uploads").Title("File uploads").Content([]filament.Component{
		schemas.NewSection("Profile photos").
			Description("Crop your avatar and arrange your gallery. Photos are saved for this browser session.").
			Schema([]filament.Component{
				forms.NewForm("profile").
					SubmitActionLabel("Save photos").
					FillUsing(fillFromSession("profile", map[string]any{})).
					SubmitUsing(func(ctx *filament.Context, data profile) error {
						rememberFiles(ctx, "photos", data.Gallery, data.Avatar)
						ctx.Request().Session().Put("profile", data)

						return nil
					}).
					Schema([]filament.Component{
						forms.NewFileUpload("avatar").Upload(photos).WithFileNames(true).Avatar().Openable(true).
							ImageEditor(true).CircleCropper(true).
							AutomaticallyResizeImagesToWidth(256).AutomaticallyResizeImagesToHeight(256),
						forms.NewFileUpload("gallery").Upload(photos).WithFileNames(true).Multiple(true).MaxFiles(4).Reorderable(true).Openable(true).
							ImageEditor(true).EditableSVGs(true).ImageEditorAspectRatioOptions([]string{"1:1", "4:3", "16:9"}).
							AutomaticallyResizeImagesToWidth(480),
					}),
			}),
		schemas.NewSection("Attachments").
			Description("Keep up to three PDFs with your profile.").
			Schema([]filament.Component{
				forms.NewForm("documents").
					SubmitActionLabel("Save documents").
					FillUsing(fillFromSession("documents", map[string]any{})).
					SubmitUsing(func(ctx *filament.Context, data map[string][]namedFile) error {
						rememberFiles(ctx, "documents", data["documents"], nil)
						ctx.Request().Session().Put("documents", data)

						return nil
					}).
					Schema([]filament.Component{
						forms.NewFileUpload("documents").Upload(documents).Multiple(true).MaxFiles(3).
							WithFileNames(true).Reorderable(true).Previewable(false).Openable(true).Downloadable(true),
					}),
			}),
	})
}

// The form has stored new files and submits their paths. Keep only each
// file's name in the browser and remember where it is for this session.
func rememberFiles(ctx *filament.Context, name string, files []namedFile, avatar *namedFile) {
	paths := make(map[string]string)
	remember := func(file *namedFile) {
		location := file.Reference
		file.Reference = path.Base(location)
		paths[file.Reference] = location
	}
	if avatar != nil {
		remember(avatar)
	}
	for index := range files {
		remember(&files[index])
	}
	ctx.Request().Session().Put(name+"-paths", paths)
}
