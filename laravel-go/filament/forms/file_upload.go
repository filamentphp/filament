package forms

import (
	"maps"
	"net/http"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/web"
)

// FileUpload holds a reference to an authorized file, or several references
// with [FileUpload.Multiple]. The submit handler decides whether to keep them.
type FileUpload struct {
	filament.FieldBase[*FileUpload]

	upload               *filament.Upload
	storeFiles           bool
	storeFileUsing       func(*filament.Context, string) (string, error)
	multiple             bool
	minFiles             int
	maxFiles             *int
	maxParallelUploads   int
	withFileNames        bool
	fetchFileInformation bool
	mimeTypeMap          map[string]string
	appendFiles          filament.Prop[bool]
	reorderable          filament.Prop[bool]
	removable            filament.Prop[bool]
	pasteable            filament.Prop[bool]
	previewable          filament.Prop[bool]
	openable             filament.Prop[bool]
	downloadable         filament.Prop[bool]
	layout               string
	placeholder          filament.Prop[string]
	uploadingMessage     filament.Prop[string]
	uploadFailedMessage  filament.Prop[string]
	image                *FileUploadImage
}

var (
	_ filament.Field           = (*FileUpload)(nil)
	_ filament.UploadComponent = (*FileUpload)(nil)
)

var (
	invalidFileName = regexp.MustCompile(`[\\/\x00-\x1f\x7f]`)
	fileExtension   = regexp.MustCompile(`^[a-z0-9]+$`)
)

// NewFileUpload returns a single file picker. Set [FileUpload.Upload] to its policy.
func NewFileUpload(name string) *FileUpload {
	field := &FileUpload{
		maxParallelUploads:   2,
		fetchFileInformation: true,
		layout:               "list",
		mimeTypeMap:          map[string]string{},
		appendFiles:          filament.NewProp[bool](true),
		removable:            filament.NewProp[bool](true),
		pasteable:            filament.NewProp[bool](true),
		previewable:          filament.NewProp[bool](true),
	}
	field.FieldBase = filament.NewFieldBase(field, "file-upload", name)

	return field
}

// Upload selects the policy that accepts and authorizes files.
func (f *FileUpload) Upload(upload *filament.Upload) *FileUpload {
	f.upload = upload

	return f
}

// UploadPolicy declares this field's upload capability.
func (f *FileUpload) UploadPolicy() *filament.Upload { return f.upload }

// StoreFiles submits permanent paths instead of references. It replaces any
// StoreFileUsing callback. Pass false to submit references again.
func (f *FileUpload) StoreFiles(enabled bool) *FileUpload {
	f.storeFiles, f.storeFileUsing = enabled, nil

	return f
}

// StoreFileUsing submits the durable ID returned for each new temporary file
// and keeps authorized existing IDs. Pass nil to submit references again.
func (f *FileUpload) StoreFileUsing(store func(ctx *filament.Context, reference string) (string, error)) *FileUpload {
	f.storeFiles, f.storeFileUsing = store != nil, store

	return f
}

// FileStorage declares whether to store files on submission and the optional custom handler.
func (f *FileUpload) FileStorage() (bool, func(*filament.Context, string) (string, error)) {
	return f.storeFiles, f.storeFileUsing
}

// Multiple switches the value from one reference or nil to an ordered list.
func (f *FileUpload) Multiple(multiple bool) *FileUpload {
	f.multiple = multiple

	return f
}

// MinFiles requires at least this many files, zero by default.
func (f *FileUpload) MinFiles(minimum int) *FileUpload {
	f.minFiles = minimum

	return f
}

// MaxFiles limits the number of files, one by default or 30 for a list.
func (f *FileUpload) MaxFiles(maximum int) *FileUpload {
	f.maxFiles = &maximum

	return f
}

// MaxParallelUploads limits simultaneous transfers in the browser, two by default.
func (f *FileUpload) MaxParallelUploads(maximum int) *FileUpload {
	f.maxParallelUploads = maximum

	return f
}

// WithFileNames replaces each reference with an object containing reference
// and name. The name is untrusted display text, never a storage path.
func (f *FileUpload) WithFileNames(enabled bool) *FileUpload {
	f.withFileNames = enabled

	return f
}

// FetchFileInformation enables browser metadata requests for existing files by
// default. Disabling them doesn't skip server-side validation on submission.
func (f *FileUpload) FetchFileInformation(enabled bool) *FileUpload {
	f.fetchFileInformation = enabled

	return f
}

// MIMETypeMap replaces the browser's extension hints. Use lowercase extensions
// without dots and only types the upload already accepts. Pass nil to clear.
func (f *FileUpload) MIMETypeMap(hints map[string]string) *FileUpload {
	f.mimeTypeMap = make(map[string]string, len(hints))
	maps.Copy(f.mimeTypeMap, hints)

	return f
}

// AppendFiles places new files last by default, or first when false.
func (f *FileUpload) AppendFiles[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](appendFiles V) *FileUpload {
	f.appendFiles = filament.NewProp[bool](appendFiles)

	return f
}

// Reorderable lets the user change the order of a list of files.
func (f *FileUpload) Reorderable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](reorderable V) *FileUpload {
	f.reorderable = filament.NewProp[bool](reorderable)

	return f
}

// Removable shows the remove action by default. Removing a file from the
// form doesn't delete it from storage.
func (f *FileUpload) Removable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](removable V) *FileUpload {
	f.removable = filament.NewProp[bool](removable)

	return f
}

// Pasteable lets the user paste files by default.
func (f *FileUpload) Pasteable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](pasteable V) *FileUpload {
	f.pasteable = filament.NewProp[bool](pasteable)

	return f
}

// Previewable shows previews by default.
func (f *FileUpload) Previewable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](previewable V) *FileUpload {
	f.previewable = filament.NewProp[bool](previewable)

	return f
}

// Openable offers to open a file with [filament.Upload.OpenURLUsing] or the preview link.
func (f *FileUpload) Openable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](openable V) *FileUpload {
	f.openable = filament.NewProp[bool](openable)

	return f
}

// Downloadable offers a download with a link from [filament.Upload.DownloadURLUsing].
func (f *FileUpload) Downloadable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](downloadable V) *FileUpload {
	f.downloadable = filament.NewProp[bool](downloadable)

	return f
}

// Layout selects list (the default), grid or avatar without changing image settings.
func (f *FileUpload) Layout(layout string) *FileUpload {
	f.layout = layout

	return f
}

// Avatar configures a single square image with a 500 by 500 cover resize,
// without upscaling. Call [FileUpload.Image] afterwards to replace those options.
func (f *FileUpload) Avatar() *FileUpload {
	return f.Multiple(false).MaxFiles(1).Layout("avatar").Image(&FileUploadImage{
		AspectRatio: 1, ResizeWidth: 500, ResizeHeight: 500, ResizeMode: "cover",
	})
}

// Placeholder sets the file picker's hint.
func (f *FileUpload) Placeholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *FileUpload {
	f.placeholder = filament.NewProp[string](placeholder)

	return f
}

// UploadingMessage sets the message during a transfer.
func (f *FileUpload) UploadingMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *FileUpload {
	f.uploadingMessage = filament.NewProp[string](message)

	return f
}

// UploadFailedMessage sets the message when a transfer fails.
func (f *FileUpload) UploadFailedMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *FileUpload {
	f.uploadFailedMessage = filament.NewProp[string](message)

	return f
}

// Image replaces the image settings, or disables image mode with nil.
func (f *FileUpload) Image(options *FileUploadImage) *FileUpload {
	f.image = nil
	if options != nil {
		f.image = new(*options)
		f.image.AspectRatioOptions = slices.Clone(options.AspectRatioOptions)
	}

	return f
}

// Problems reports invalid file limits, layout or image settings.
func (f *FileUpload) Problems() []string {
	var problems []string
	maximum := f.maximum()
	if maximum < 1 || !f.multiple && maximum != 1 {
		problems = append(problems, "MaxFiles must be positive and exactly one unless Multiple is enabled")
	}
	if f.minFiles < 0 || f.minFiles > maximum {
		problems = append(problems, "MinFiles must be between zero and MaxFiles")
	}
	if f.maxParallelUploads < 1 {
		problems = append(problems, "MaxParallelUploads must be positive")
	}
	if f.layout != "list" && f.layout != "grid" && f.layout != "avatar" {
		problems = append(problems, "Layout must be list, grid or avatar")
	}
	if f.layout == "avatar" && maximum > 1 {
		problems = append(problems, "The avatar layout requires MaxFiles of one")
	}
	if f.image != nil {
		problems = append(problems, f.image.problems()...)
	}
	if problem := f.transferProblem(); problem != "" {
		problems = append(problems, problem)
	}

	return problems
}

// Props derives the transfer settings from the field's upload policy.
func (f *FileUpload) Props(*filament.Context, filament.ResolvedField) (any, error) {
	settings := f.upload.TransferSettings()

	return map[string]any{
		"direct":               settings.Direct,
		"acceptedMimeTypes":    settings.AcceptedMIMETypes,
		"minBytes":             settings.MinBytes,
		"maxBytes":             settings.MaxBytes,
		"chunkBytes":           settings.ChunkBytes,
		"mimeTypeMap":          maps.Clone(f.mimeTypeMap),
		"fetchFileInformation": f.fetchFileInformation,
		"multiple":             f.multiple,
		"minFiles":             f.minFiles,
		"maxFiles":             f.maximum(),
		"maxParallelUploads":   f.maxParallelUploads,
		"withFileNames":        f.withFileNames,
		"appendFiles":          f.appendFiles,
		"reorderable":          f.reorderable,
		"removable":            f.removable,
		"pasteable":            f.pasteable,
		"previewable":          f.previewable,
		"openable":             f.openable,
		"downloadable":         f.downloadable,
		"layout":               f.layout,
		"placeholder":          filament.MapProp(f.placeholder, wire.TextOrNull),
		"uploadingMessage":     filament.MapProp(f.uploadingMessage, wire.TextOrNull),
		"uploadFailedMessage":  filament.MapProp(f.uploadFailedMessage, wire.TextOrNull),
		"image":                f.image.props(),
	}, nil
}

// DefaultState returns nil for one file or an empty list for several.
func (f *FileUpload) DefaultState(ctx *filament.Context) (any, error) {
	return f.BrowserState(ctx, nil)
}

// BrowserState starts an empty multiple picker with a list, even when filled with nil.
func (f *FileUpload) BrowserState(_ *filament.Context, value any) (any, error) {
	if f.multiple && value == nil {
		return []any{}, nil
	}

	return value, nil
}

// ValidatesProtectedState rechecks references even when restored from a record.
func (f *FileUpload) ValidatesProtectedState() bool { return true }

// ValidateState checks all shapes and counts before reading files. It never
// creates links, copies files or deletes them.
func (f *FileUpload) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	invalid := field.ValidationMessage("file", "The selected :attribute is invalid.")
	var items []any
	if f.multiple {
		var ok bool
		items, ok = value.([]any)
		if !ok {
			return invalid, nil
		}
	} else if value != nil {
		items = []any{value}
	}
	if len(items) == 0 && field.IsRequired() {
		return field.RequiredError(nil), nil
	}
	if len(items) < f.minFiles {
		message := field.ValidationMessage("min_files", "The :attribute field must have at least :min files.")

		return strings.ReplaceAll(message, ":min", strconv.Itoa(f.minFiles)), nil
	}
	if maximum := f.maximum(); len(items) > maximum {
		message := field.ValidationMessage("max_files", "The :attribute field must not have more than :max files.")

		return strings.ReplaceAll(message, ":max", strconv.Itoa(maximum)), nil
	}

	references := make([]string, 0, len(items))
	seen := map[string]bool{}
	for _, item := range items {
		if f.withFileNames {
			object, _ := item.(map[string]any)
			name, _ := object["name"].(string)
			if len(object) != 2 || len(name) > 255 || !utf8.ValidString(name) || strings.TrimSpace(name) == "" || invalidFileName.MatchString(name) {
				return invalid, nil
			}
			item = object["reference"]
		}
		reference, _ := item.(string)
		if strings.TrimSpace(reference) == "" || seen[reference] {
			return invalid, nil
		}
		seen[reference] = true
		references = append(references, reference)
	}

	upload := ctx.Upload("")
	for _, reference := range references {
		file, contents, err := upload.Inspect(reference, f.image != nil)
		if err != nil {
			switch web.StatusOf(err) {
			case http.StatusForbidden, http.StatusNotFound, http.StatusUnprocessableEntity:
				return invalid, nil
			}

			return "", err
		}
		if f.image != nil && !f.image.accepts(file.MIMEType, contents) {
			return field.ValidationMessage("dimensions", "The :attribute field has invalid image dimensions."), nil
		}
	}

	return "", nil
}

func (f *FileUpload) maximum() int {
	if f.maxFiles != nil {
		return *f.maxFiles
	}
	if f.multiple {
		return 30
	}

	return 1
}

func (f *FileUpload) transferProblem() string {
	if f.upload == nil {
		return "Upload requires a policy"
	}
	settings := f.upload.TransferSettings()
	for extension, mimeType := range f.mimeTypeMap {
		if !fileExtension.MatchString(extension) || !slices.Contains(settings.AcceptedMIMETypes, mimeType) {
			return "MIMETypeMap must map lowercase ASCII letters and digits without a dot to accepted MIME types"
		}
	}
	if f.image != nil {
		for _, mimeType := range settings.AcceptedMIMETypes {
			if mimeType != "image/png" && mimeType != "image/jpeg" && mimeType != "image/webp" {
				return "Image requires AcceptedMIMETypes limited to image/png, image/jpeg and image/webp"
			}
		}
		if f.image.ImportSVG && !slices.Contains(settings.AcceptedMIMETypes, "image/png") {
			return "ImportSVG requires AcceptedMIMETypes to include image/png"
		}
	}

	return ""
}
