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
		AcceptedMIMETypes("application/pdf").
		MaxBytes(8 << 20).
		DownloadURLUsing(func(ctx *filament.Context, file filament.UploadFile) (string, error) {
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
		AcceptedMIMETypes("image/jpeg", "image/png", "image/webp").
		MaxBytes(2 << 20)

	return filament.NewPage("file-uploads").Title("File uploads").Schema([]filament.Component{
		schemas.NewSection("Profile photos").
			Description("Crop your avatar and arrange your gallery. Photos are saved for this browser session.").
			Schema([]filament.Component{
				forms.NewForm("profile").
					SubmitActionLabel("Save photos").
					FillUsing(fillFromSession("profile", map[string]any{})).
					SubmitUsing(func(ctx *filament.Context, data profile) error {
						if err := storeFiles(ctx, "photos", "profile.gallery", data.Gallery, data.Avatar); err != nil {
							return err
						}
						ctx.Request().Session().Put("profile", data)

						return nil
					}).
					Schema([]filament.Component{
						forms.NewFileUpload("avatar").Upload(photos).WithFileNames(true).Layout("avatar").Openable(true).
							Image(&forms.FileUploadImage{Editor: true, Circle: true, AspectRatio: 1, ResizeWidth: 256}),
						forms.NewFileUpload("gallery").Upload(photos).WithFileNames(true).Multiple(true).MaxFiles(4).Reorderable(true).Openable(true).
							Image(&forms.FileUploadImage{Editor: true, ImportSVG: true, AspectRatio: 1, AspectRatioOptions: []float64{4.0 / 3, 16.0 / 9}, ResizeWidth: 480}),
					}),
			}),
		schemas.NewSection("Attachments").
			Description("Keep up to three PDFs with your profile.").
			Schema([]filament.Component{
				forms.NewForm("documents").
					SubmitActionLabel("Save documents").
					FillUsing(fillFromSession("documents", map[string]any{})).
					SubmitUsing(func(ctx *filament.Context, data map[string][]namedFile) error {
						if err := storeFiles(ctx, "documents", "documents.documents", data["documents"], nil); err != nil {
							return err
						}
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

func storeFiles(ctx *filament.Context, name, key string, files []namedFile, avatar *namedFile) error {
	paths := make(map[string]string)
	store := func(key string, file *namedFile) error {
		location, err := ctx.Upload(key).Store(file.Reference)
		if err != nil {
			return err
		}
		file.Reference = path.Base(location)
		paths[file.Reference] = location

		return nil
	}
	if avatar != nil {
		if err := store("profile.avatar", avatar); err != nil {
			return err
		}
	}
	for index := range files {
		if err := store(key, &files[index]); err != nil {
			return err
		}
	}
	ctx.Request().Session().Put(name+"-paths", paths)

	return nil
}
