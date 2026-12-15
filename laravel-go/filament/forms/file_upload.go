package forms

import (
	"bytes"
	"cmp"
	"fmt"
	"image"
	_ "image/jpeg"
	_ "image/png"
	"maps"
	"math"
	"net/http"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/uploads"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/web"
	_ "golang.org/x/image/webp"
)

// FileUpload holds a reference to an authorized file, or several references
// with [FileUpload.Multiple]. Without [FileUpload.Upload] it uses a default
// policy named "file-upload". When the form submits to a handler, new files are
// stored on the policy's disk and their paths submitted; see
// [FileUpload.StoreFiles].
type FileUpload struct {
	filament.FieldBase[*FileUpload]

	policy                *filament.Upload
	defaultPolicy         *filament.Upload
	overrides             map[string]func(*filament.Upload)
	storeFiles            filament.Prop[bool]
	moveFiles             filament.Prop[bool]
	saveUploadedFileUsing func(*filament.Context, string) (string, error)
	multiple              filament.Prop[bool]
	minFiles              filament.Prop[int]
	maxFiles              filament.Prop[int]
	hasMIMETypeMap        bool
	hasEmptyFillColor     bool
	hasImageAspectRatio   bool
	hasEditorRatioOptions bool
	hasMaxFiles           bool
	maxParallelUploads    filament.Prop[int]
	withFileNames         bool
	fetchFileInformation  filament.Prop[bool]
	mimeTypeMap           filament.Prop[map[string]string]
	reorderable           filament.Prop[bool]
	deletable             filament.Prop[bool]
	pasteable             filament.Prop[bool]
	previewable           filament.Prop[bool]
	openable              filament.Prop[bool]
	downloadable          filament.Prop[bool]
	panelLayout           filament.Prop[string]
	hasPanelLayout        bool
	avatar                bool
	placeholder           filament.Prop[string]
	uploadingMessage      filament.Prop[string]
	uploadFailedMessage   filament.Prop[string]

	imageEditor              filament.Prop[bool]
	circleCropper            filament.Prop[bool]
	imageAspectRatios        filament.Prop[[]string]
	cropToAspectRatio        filament.Prop[bool]
	openEditorForAspectRatio filament.Prop[bool]
	editorAspectRatioOptions filament.Prop[[]string]
	editorFreeAspectRatio    filament.Prop[bool]
	resizeMode               filament.Prop[string]
	resizeWidth              filament.Prop[int]
	resizeHeight             filament.Prop[int]
	hasResizeWidth           bool
	hasResizeHeight          bool
	upscale                  filament.Prop[bool]
	viewportWidth            filament.Prop[int]
	viewportHeight           filament.Prop[int]
	emptyFillColor           filament.Prop[string]
	editableSVGs             filament.Prop[bool]
	orientFromExif           filament.Prop[bool]
}

var (
	_ filament.Field           = (*FileUpload)(nil)
	_ filament.UploadComponent = (*FileUpload)(nil)
)

var (
	invalidFileName = regexp.MustCompile(`[\\/\x00-\x1f\x7f]`)
	fileExtension   = regexp.MustCompile(`^[a-z0-9]+$`)
	aspectRatio     = regexp.MustCompile(`^[0-9]+(\.[0-9]+)?:[0-9]+(\.[0-9]+)?$`)
	imageFileTypes  = []string{"image/jpeg", "image/png", "image/webp"}
	resizeModes     = []string{"contain", "cover", "force"}
)

// NewFileUpload returns a single file picker.
func NewFileUpload(name string) *FileUpload {
	field := &FileUpload{
		defaultPolicy:        filament.NewUpload("file-upload"),
		overrides:            map[string]func(*filament.Upload){},
		storeFiles:           filament.NewProp[bool](true),
		maxParallelUploads:   filament.NewProp[int](2),
		fetchFileInformation: filament.NewProp[bool](true),
		mimeTypeMap:          filament.NewProp[map[string]string](map[string]string{}),
		deletable:            filament.NewProp[bool](true),
		pasteable:            filament.NewProp[bool](true),
		previewable:          filament.NewProp[bool](true),
		resizeMode:           filament.NewProp[string]("cover"),
		upscale:              filament.NewProp[bool](true),
		viewportWidth:        filament.NewProp[int](600),
		viewportHeight:       filament.NewProp[int](400),
		orientFromExif:       filament.NewProp[bool](true),
	}
	field.FieldBase = filament.NewFieldBase(field, "file-upload", name)

	return field
}

// Upload selects the policy that accepts and authorizes files instead of the
// default one.
func (f *FileUpload) Upload(upload *filament.Upload) *FileUpload {
	if upload == nil {
		panic("filament: Upload takes a policy, not nil")
	}
	f.policy = upload

	return f
}

// UploadPolicy returns the field's effective policy: its [FileUpload.Upload]
// policy, or the default one, with the settings the field overrides, such as
// [FileUpload.Disk] and [FileUpload.MaxSize].
func (f *FileUpload) UploadPolicy() *filament.Upload {
	policy := f.policy
	if policy == nil {
		policy = f.defaultPolicy
	}
	if len(f.overrides) == 0 {
		return policy
	}

	effective := *policy
	for _, override := range f.overrides {
		override(&effective)
	}

	return &effective
}

// Disk selects the permanent disk for this field's files instead of the policy's.
func (f *FileUpload) Disk[V string | func(ctx *filament.Context) (string, error)](name V) *FileUpload {
	f.overrides["disk"] = func(upload *filament.Upload) { upload.Disk(name) }

	return f
}

// Directory selects the directory for this field's new files instead of the policy's.
func (f *FileUpload) Directory[V string | func(ctx *filament.Context) (string, error)](directory V) *FileUpload {
	f.overrides["directory"] = func(upload *filament.Upload) { upload.Directory(directory) }

	return f
}

// AcceptedFileTypes replaces the exact MIME types this field accepts instead of the policy's.
func (f *FileUpload) AcceptedFileTypes(types ...string) *FileUpload {
	if len(types) == 0 {
		panic("filament: AcceptedFileTypes takes at least one MIME type")
	}
	types = slices.Clone(types)
	f.overrides["acceptedFileTypes"] = func(upload *filament.Upload) { upload.AcceptedFileTypes(types...) }

	return f
}

// Image accepts JPEG, PNG and WebP images, replacing [FileUpload.AcceptedFileTypes].
func (f *FileUpload) Image() *FileUpload {
	return f.AcceptedFileTypes(imageFileTypes...)
}

// MaxSize limits this field's files in kilobytes instead of the policy's limit.
func (f *FileUpload) MaxSize(kilobytes int64) *FileUpload {
	f.overrides["maxSize"] = func(upload *filament.Upload) { upload.MaxSize(kilobytes) }

	return f
}

// MinSize sets the minimum size of this field's files in kilobytes instead of
// the policy's.
func (f *FileUpload) MinSize(kilobytes int64) *FileUpload {
	f.overrides["minSize"] = func(upload *filament.Upload) { upload.MinSize(kilobytes) }

	return f
}

// WithoutMinSize allows any nonempty file in this field, even when the policy
// sets a minimum size.
func (f *FileUpload) WithoutMinSize() *FileUpload {
	f.overrides["minSize"] = func(upload *filament.Upload) { uploads.WithoutMinSize(upload) }

	return f
}

// GetUploadedFileNameForStorageUsing names this field's stored files instead
// of the policy's callback, as [filament.Upload.GetUploadedFileNameForStorageUsing]
// describes.
func (f *FileUpload) GetUploadedFileNameForStorageUsing(name func(ctx *filament.Context, file filament.UploadFile) (string, error)) *FileUpload {
	if name == nil {
		panic("filament: GetUploadedFileNameForStorageUsing takes a callback, not nil")
	}
	f.overrides["fileName"] = func(upload *filament.Upload) { upload.GetUploadedFileNameForStorageUsing(name) }

	return f
}

// GetOpenableFileURLUsing supplies this field's open links instead of the policy's.
func (f *FileUpload) GetOpenableFileURLUsing(link func(ctx *filament.Context, file filament.UploadFile) (string, error)) *FileUpload {
	if link == nil {
		panic("filament: GetOpenableFileURLUsing takes a callback, not nil")
	}
	f.overrides["openableFileURL"] = func(upload *filament.Upload) { upload.GetOpenableFileURLUsing(link) }

	return f
}

// GetDownloadableFileURLUsing supplies this field's download links instead of the policy's.
func (f *FileUpload) GetDownloadableFileURLUsing(link func(ctx *filament.Context, file filament.UploadFile) (string, error)) *FileUpload {
	if link == nil {
		panic("filament: GetDownloadableFileURLUsing takes a callback, not nil")
	}
	f.overrides["downloadableFileURL"] = func(upload *filament.Upload) { upload.GetDownloadableFileURLUsing(link) }

	return f
}

// StoreFiles stores new files when the form submits to a handler and submits
// their permanent paths, or the IDs from [FileUpload.SaveUploadedFileUsing].
// It's on by default; pass false to submit temporary references instead.
func (f *FileUpload) StoreFiles[V bool | func(ctx *filament.Context) (bool, error)](store V) *FileUpload {
	f.storeFiles = filament.NewProp[bool](store)

	return f
}

// MoveFiles deletes each temporary file after the form saves. A failed save
// discards the new copy instead so the same upload can be submitted again.
func (f *FileUpload) MoveFiles[V bool | func(ctx *filament.Context) (bool, error)](move V) *FileUpload {
	f.moveFiles = filament.NewProp[bool](move)

	return f
}

// SaveUploadedFileUsing stores each new temporary file itself while
// [FileUpload.StoreFiles] is on, and submits the durable ID it returns.
// Authorized existing IDs pass through. By default, files are stored on the
// policy's disk.
func (f *FileUpload) SaveUploadedFileUsing(save func(ctx *filament.Context, reference string) (string, error)) *FileUpload {
	if save == nil {
		panic("filament: SaveUploadedFileUsing takes a callback, not nil")
	}
	f.saveUploadedFileUsing = save

	return f
}

// FileStorage reports whether to store files on submission, whether to move
// them, and the optional custom handler, even when files aren't stored, as its
// IDs are never disk paths. It's exported only for the filament package's form
// handling; applications don't call it.
func (f *FileUpload) FileStorage(ctx *filament.Context) (store, move bool, save func(*filament.Context, string) (string, error), err error) {
	if store, err = f.storeFiles.Resolve(ctx); err != nil {
		return false, false, nil, err
	}
	if store {
		if move, err = f.moveFiles.Resolve(ctx); err != nil {
			return false, false, nil, err
		}
	}

	return store, move, f.saveUploadedFileUsing, nil
}

// Multiple switches the value from one reference or nil to an ordered list.
func (f *FileUpload) Multiple[V bool | func(ctx *filament.Context) (bool, error)](multiple V) *FileUpload {
	f.multiple = filament.NewProp[bool](multiple)

	return f
}

// MinFiles requires at least this many files, zero by default.
func (f *FileUpload) MinFiles[V int | func(ctx *filament.Context) (int, error)](minimum V) *FileUpload {
	f.minFiles = filament.NewProp[int](minimum)

	return f
}

// MaxFiles limits the number of files, one by default or 30 for a list.
func (f *FileUpload) MaxFiles[V int | func(ctx *filament.Context) (int, error)](maximum V) *FileUpload {
	f.maxFiles = filament.NewProp[int](maximum)
	f.hasMaxFiles = true

	return f
}

// MaxParallelUploads limits simultaneous transfers in the browser, two by default.
func (f *FileUpload) MaxParallelUploads[V int | func(ctx *filament.Context) (int, error)](maximum V) *FileUpload {
	f.maxParallelUploads = filament.NewProp[int](maximum)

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
func (f *FileUpload) FetchFileInformation[V bool | func(ctx *filament.Context) (bool, error)](enabled V) *FileUpload {
	f.fetchFileInformation = filament.NewProp[bool](enabled)

	return f
}

// MIMETypeMap replaces the browser's extension hints. Use lowercase extensions
// without dots and only types the field accepts.
func (f *FileUpload) MIMETypeMap[V map[string]string | func(ctx *filament.Context) (map[string]string, error)](hints V) *FileUpload {
	f.mimeTypeMap = filament.NewProp[map[string]string](hints)
	f.hasMIMETypeMap = true
	if fixedHints, ok := any(hints).(map[string]string); ok {
		if len(fixedHints) == 0 {
			panic("filament: MIMETypeMap takes at least one extension, not an empty map")
		}
		f.mimeTypeMap = filament.NewProp[map[string]string](maps.Clone(fixedHints))
	}

	return f
}

// Reorderable lets the user change the order of a list of files.
func (f *FileUpload) Reorderable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](reorderable V) *FileUpload {
	f.reorderable = filament.NewProp[bool](reorderable)

	return f
}

// Deletable shows the delete action by default. Deleting a file from the
// form doesn't delete it from storage.
func (f *FileUpload) Deletable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](deletable V) *FileUpload {
	f.deletable = filament.NewProp[bool](deletable)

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

// Openable offers to open a file with the link from
// [FileUpload.GetOpenableFileURLUsing] or its preview link.
func (f *FileUpload) Openable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](openable V) *FileUpload {
	f.openable = filament.NewProp[bool](openable)

	return f
}

// Downloadable offers a download with the link from
// [FileUpload.GetDownloadableFileURLUsing].
func (f *FileUpload) Downloadable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](downloadable V) *FileUpload {
	f.downloadable = filament.NewProp[bool](downloadable)

	return f
}

// PanelLayout lists files in a "grid", the only layout, instead of rows,
// the default.
func (f *FileUpload) PanelLayout[V string | func(ctx *filament.Context) (string, error)](layout V) *FileUpload {
	f.panelLayout = filament.NewProp[string](layout)
	f.hasPanelLayout = true

	return f
}

// Avatar shows one image as a compact circle. It also accepts only images and
// crops them to a square resized to cover 500 by 500 pixels, without
// upscaling; later calls replace each of those settings.
func (f *FileUpload) Avatar() *FileUpload {
	f.avatar = true

	return f.Multiple(false).MaxFiles(1).Image().ImageAspectRatio("1:1").
		AutomaticallyCropImagesToAspectRatio(true).AutomaticallyResizeImagesMode("cover").
		AutomaticallyResizeImagesToWidth(500).AutomaticallyResizeImagesToHeight(500).
		AutomaticallyUpscaleImagesWhenResizing(false)
}

// Placeholder sets the file picker's hint, "Choose file" when empty, or
// "Choose files" for several.
func (f *FileUpload) Placeholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *FileUpload {
	f.placeholder = filament.NewProp[string](placeholder)

	return f
}

// UploadingMessage sets the message during a transfer, "Uploading file..." when empty.
func (f *FileUpload) UploadingMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *FileUpload {
	f.uploadingMessage = filament.NewProp[string](message)

	return f
}

// UploadFailedMessage sets the message when a transfer fails, "Upload failed." when empty.
func (f *FileUpload) UploadFailedMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *FileUpload {
	f.uploadFailedMessage = filament.NewProp[string](message)

	return f
}

// ImageEditor lets the user crop, rotate and adjust each image before it
// uploads. Turn it off, the default, to upload images as chosen.
func (f *FileUpload) ImageEditor[V bool | func(ctx *filament.Context) (bool, error)](enabled V) *FileUpload {
	f.imageEditor = filament.NewProp[bool](enabled)

	return f
}

// CircleCropper masks the editor's crop as a circle, cropping it 1:1.
func (f *FileUpload) CircleCropper[V bool | func(ctx *filament.Context) (bool, error)](enabled V) *FileUpload {
	f.circleCropper = filament.NewProp[bool](enabled)

	return f
}

// ImageAspectRatio requires each image to match a "W:H" ratio, such as
// "16:9", or one of a list of them, within half a pixel, checked on the
// server when the form submits. It takes a ratio, a list, or a callback that
// returns the list. The first ratio is the one the browser crops to with
// [FileUpload.AutomaticallyCropImagesToAspectRatio] and the editor starts
// with.
func (f *FileUpload) ImageAspectRatio[V string | []string | func(ctx *filament.Context) ([]string, error)](ratios V) *FileUpload {
	f.hasImageAspectRatio = true
	switch ratios := any(ratios).(type) {
	case string:
		if ratios == "" {
			panic(`filament: ImageAspectRatio takes a "W:H" ratio, not an empty string`)
		}
		f.imageAspectRatios = filament.NewProp[[]string]([]string{ratios})
	case []string:
		if len(ratios) == 0 {
			panic("filament: ImageAspectRatio takes at least one ratio, not an empty list")
		}
		f.imageAspectRatios = filament.NewProp[[]string](slices.Clone(ratios))
	default:
		f.imageAspectRatios = filament.NewProp[[]string](ratios)
	}

	return f
}

// AutomaticallyCropImagesToAspectRatio crops each image in the browser to
// its single [FileUpload.ImageAspectRatio], around the centre, before it uploads.
func (f *FileUpload) AutomaticallyCropImagesToAspectRatio[V bool | func(ctx *filament.Context) (bool, error)](enabled V) *FileUpload {
	f.cropToAspectRatio = filament.NewProp[bool](enabled)

	return f
}

// AutomaticallyOpenImageEditorForAspectRatio asks the user to crop an image
// that doesn't match its single [FileUpload.ImageAspectRatio], even without
// [FileUpload.ImageEditor].
func (f *FileUpload) AutomaticallyOpenImageEditorForAspectRatio[V bool | func(ctx *filament.Context) (bool, error)](enabled V) *FileUpload {
	f.openEditorForAspectRatio = filament.NewProp[bool](enabled)

	return f
}

// ImageEditorAspectRatioOptions lists the "W:H" ratios the editor offers.
// Use [FileUpload.ImageEditorFreeAspectRatio] to also offer a free crop.
func (f *FileUpload) ImageEditorAspectRatioOptions[V []string | func(ctx *filament.Context) ([]string, error)](ratios V) *FileUpload {
	f.editorAspectRatioOptions = filament.NewProp[[]string](ratios)
	f.hasEditorRatioOptions = true
	if fixedRatios, ok := any(ratios).([]string); ok {
		if len(fixedRatios) == 0 {
			panic("filament: ImageEditorAspectRatioOptions takes at least one ratio, not an empty list")
		}
		f.editorAspectRatioOptions = filament.NewProp[[]string](slices.Clone(fixedRatios))
	}

	return f
}

// ImageEditorFreeAspectRatio also lets the editor crop freely, listed before
// the [FileUpload.ImageEditorAspectRatioOptions].
func (f *FileUpload) ImageEditorFreeAspectRatio[V bool | func(ctx *filament.Context) (bool, error)](enabled V) *FileUpload {
	f.editorFreeAspectRatio = filament.NewProp[bool](enabled)

	return f
}

// AutomaticallyResizeImagesMode sets how the browser resizes images to the
// width and height: "contain" within them, "cover" them (the default) or
// "force" both.
func (f *FileUpload) AutomaticallyResizeImagesMode[V string | func(ctx *filament.Context) (string, error)](mode V) *FileUpload {
	f.resizeMode = filament.NewProp[string](mode)

	return f
}

// AutomaticallyResizeImagesToWidth resizes images in the browser to this many
// pixels wide before they upload. By default, images keep their width.
func (f *FileUpload) AutomaticallyResizeImagesToWidth[V int | func(ctx *filament.Context) (int, error)](width V) *FileUpload {
	f.resizeWidth = filament.NewProp[int](width)
	f.hasResizeWidth = true

	return f
}

// AutomaticallyResizeImagesToHeight resizes images in the browser to this many
// pixels high before they upload. By default, images keep their height.
func (f *FileUpload) AutomaticallyResizeImagesToHeight[V int | func(ctx *filament.Context) (int, error)](height V) *FileUpload {
	f.resizeHeight = filament.NewProp[int](height)
	f.hasResizeHeight = true

	return f
}

// AutomaticallyUpscaleImagesWhenResizing enlarges smaller images to the
// resize width and height, by default.
func (f *FileUpload) AutomaticallyUpscaleImagesWhenResizing[V bool | func(ctx *filament.Context) (bool, error)](enabled V) *FileUpload {
	f.upscale = filament.NewProp[bool](enabled)

	return f
}

// ImageEditorViewportWidth sets the editor's crop area width in pixels, 600 by default.
func (f *FileUpload) ImageEditorViewportWidth[V int | func(ctx *filament.Context) (int, error)](width V) *FileUpload {
	f.viewportWidth = filament.NewProp[int](width)

	return f
}

// ImageEditorViewportHeight sets the editor's crop area height in pixels, 400 by default.
func (f *FileUpload) ImageEditorViewportHeight[V int | func(ctx *filament.Context) (int, error)](height V) *FileUpload {
	f.viewportHeight = filament.NewProp[int](height)

	return f
}

// ImageEditorEmptyFillColor fills the area the editor's crop leaves empty,
// such as "#000000". By default, it's transparent.
func (f *FileUpload) ImageEditorEmptyFillColor[V string | func(ctx *filament.Context) (string, error)](color V) *FileUpload {
	if fixedColor, ok := any(color).(string); ok && fixedColor == "" {
		panic("filament: ImageEditorEmptyFillColor takes a color, not an empty string")
	}
	f.emptyFillColor = filament.NewProp[string](color)
	f.hasEmptyFillColor = true

	return f
}

// EditableSVGs lets the editor convert a local SVG to a PNG before it
// uploads. It requires [FileUpload.ImageEditor] and accepting image/png.
func (f *FileUpload) EditableSVGs[V bool | func(ctx *filament.Context) (bool, error)](enabled V) *FileUpload {
	f.editableSVGs = filament.NewProp[bool](enabled)

	return f
}

// OrientImagesFromExif applies an image's EXIF orientation before the browser
// processes it, by default.
func (f *FileUpload) OrientImagesFromExif[V bool | func(ctx *filament.Context) (bool, error)](enabled V) *FileUpload {
	f.orientFromExif = filament.NewProp[bool](enabled)

	return f
}

// Validate reports invalid fixed file limits, layout and image settings.
// Callback results are checked when the field evaluates them.
func (f *FileUpload) Validate() error {
	settings, known, _ := f.settings(nil)

	return joinProblems(f.problems(settings, f.UploadPolicy().TransferSettings().AcceptedFileTypes, known))
}

// Props derives the transfer settings from the field's effective upload policy.
func (f *FileUpload) Props(ctx *filament.Context, field filament.ResolvedField) (any, error) {
	settings, err := f.resolve(ctx, field)
	if err != nil {
		return nil, err
	}

	transfer := f.UploadPolicy().TransferSettings()
	var panelLayout any
	if settings.panelLayout != "" {
		panelLayout = settings.panelLayout
	}
	placeholder := "Choose file"
	if settings.multiple {
		placeholder = "Choose files"
	}

	return map[string]any{
		"direct":               transfer.Direct,
		"acceptedFileTypes":    transfer.AcceptedFileTypes,
		"minSize":              transfer.MinSize,
		"maxSize":              transfer.MaxSize,
		"chunkSize":            transfer.ChunkSize,
		"mimeTypeMap":          hintsOrEmpty(settings.mimeTypeMap),
		"fetchFileInformation": settings.fetchFileInformation,
		"multiple":             settings.multiple,
		"minFiles":             settings.minFiles,
		"maxFiles":             settings.maximum(),
		"maxParallelUploads":   settings.maxParallelUploads,
		"withFileNames":        f.withFileNames,
		"reorderable":          f.reorderable,
		"deletable":            f.deletable,
		"pasteable":            f.pasteable,
		"previewable":          f.previewable,
		"openable":             f.openable,
		"downloadable":         f.downloadable,
		"panelLayout":          panelLayout,
		"avatar":               f.avatar,
		"placeholder":          filament.MapProp(f.placeholder, textOr(placeholder)),
		"uploadingMessage":     filament.MapProp(f.uploadingMessage, textOr("Uploading file...")),
		"uploadFailedMessage":  filament.MapProp(f.uploadFailedMessage, textOr("Upload failed.")),
		"image":                f.imageProps(settings),
	}, nil
}

// textOr sends fallback for empty text. The browser receives an Expression's
// result unchanged.
func textOr(fallback string) func(string) any {
	return func(text string) any { return cmp.Or(text, fallback) }
}

// DefaultState returns nil for one file or an empty list for several.
func (f *FileUpload) DefaultState(ctx *filament.Context) (any, error) {
	return f.BrowserState(ctx, nil)
}

// BrowserState starts an empty multiple picker with a list, even when filled with nil.
func (f *FileUpload) BrowserState(ctx *filament.Context, value any) (any, error) {
	multiple, err := f.multiple.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if multiple && value == nil {
		return []any{}, nil
	}

	return value, nil
}

// ValidatesProtectedState rechecks references even when restored from a record.
func (f *FileUpload) ValidatesProtectedState() bool { return true }

// ValidateState checks all shapes and counts before reading files, then each
// file's image ratio and any [Dimensions] in its rules. It never creates
// links, copies files or deletes them.
func (f *FileUpload) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	settings, err := f.resolve(ctx, field)
	if err != nil {
		return "", err
	}

	invalid := field.ValidationMessage("file", "The selected :attribute is invalid.")
	var items []any
	if settings.multiple {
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
	if len(items) < settings.minFiles {
		message := field.ValidationMessage("min", "The :attribute field must have at least :min files.")

		return strings.ReplaceAll(message, ":min", strconv.Itoa(settings.minFiles)), nil
	}
	if maximum := settings.maximum(); len(items) > maximum {
		message := field.ValidationMessage("max", "The :attribute field must not have more than :max files.")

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

	var dimensions []*Dimensions
	for _, rule := range field.Rules() {
		if limits, ok := rule.(*Dimensions); ok {
			if problems := limits.Problems(); len(problems) > 0 {
				return "", fmt.Errorf("filament: file upload %q: %s", field.StatePath(), strings.Join(problems, "; "))
			}
			dimensions = append(dimensions, limits)
		}
	}
	ratios := make([]float64, 0, len(settings.imageAspectRatios))
	for _, text := range settings.imageAspectRatios {
		ratio, _ := parseRatio(text)
		ratios = append(ratios, ratio)
	}
	checksImage := len(ratios) > 0 || len(dimensions) > 0

	upload := ctx.CurrentUpload()
	for _, reference := range references {
		// The server filled this value itself, so it needs no check, as Classic
		// doesn't check saved files.
		filled, err := uploads.IsFilled(ctx, reference)
		if err != nil {
			return "", err
		}
		if filled {
			continue
		}
		file, contents, err := upload.Inspect(reference, checksImage)
		if err != nil {
			switch web.StatusOf(err) {
			case http.StatusForbidden, http.StatusNotFound, http.StatusUnprocessableEntity:
				return invalid, nil
			}

			return "", err
		}
		if checksImage && !imageMatches(file.MIMEType, contents, ratios, dimensions) {
			return field.ValidationMessage("dimensions", "The :attribute field has invalid image dimensions."), nil
		}
	}

	return "", nil
}

type fileUploadSettings struct {
	multiple                 bool
	minFiles                 int
	maxFiles                 int
	hasMaxFiles              bool
	maxParallelUploads       int
	fetchFileInformation     bool
	mimeTypeMap              map[string]string
	panelLayout              string
	imageEditor              bool
	circleCropper            bool
	imageAspectRatios        []string
	cropToAspectRatio        bool
	openEditorForAspectRatio bool
	editorAspectRatioOptions []string
	editorFreeAspectRatio    bool
	resizeMode               string
	resizeWidth              int
	resizeHeight             int
	upscale                  bool
	viewportWidth            int
	viewportHeight           int
	emptyFillColor           string
	editableSVGs             bool
	orientFromExif           bool
}

func (s fileUploadSettings) maximum() int {
	switch {
	case s.hasMaxFiles:
		return s.maxFiles
	case s.multiple:
		return 30
	}

	return 1
}

// The browser only processes images when one of these asks it to.
func (s fileUploadSettings) processesImages() bool {
	return s.imageEditor || s.cropToAspectRatio || s.openEditorForAspectRatio || s.resizeWidth > 0 || s.resizeHeight > 0
}

// settingReader evaluates settings for a request, or reads their fixed values
// at startup without a context, noting which are callbacks.
type settingReader struct {
	ctx     *filament.Context
	dynamic map[string]bool
	err     error
}

func read[T any](reader *settingReader, name string, setting filament.Prop[T]) T {
	if reader.ctx == nil {
		value, fixed := setting.Value()
		if !fixed {
			reader.dynamic[name] = true
		}

		return value
	}
	value, err := setting.Resolve(reader.ctx)
	if reader.err == nil {
		reader.err = err
	}

	return value
}

// settings returns the field's settings and whether each named one is known.
// Without a context, callbacks are unknown.
func (f *FileUpload) settings(ctx *filament.Context) (fileUploadSettings, func(names ...string) bool, error) {
	reader := &settingReader{ctx: ctx, dynamic: map[string]bool{}}
	settings := fileUploadSettings{
		multiple:                 read(reader, "Multiple", f.multiple),
		minFiles:                 read(reader, "MinFiles", f.minFiles),
		maxFiles:                 read(reader, "MaxFiles", f.maxFiles),
		hasMaxFiles:              f.hasMaxFiles,
		maxParallelUploads:       read(reader, "MaxParallelUploads", f.maxParallelUploads),
		fetchFileInformation:     read(reader, "FetchFileInformation", f.fetchFileInformation),
		mimeTypeMap:              read(reader, "MIMETypeMap", f.mimeTypeMap),
		panelLayout:              read(reader, "PanelLayout", f.panelLayout),
		imageEditor:              read(reader, "ImageEditor", f.imageEditor),
		circleCropper:            read(reader, "CircleCropper", f.circleCropper),
		imageAspectRatios:        read(reader, "ImageAspectRatio", f.imageAspectRatios),
		cropToAspectRatio:        read(reader, "AutomaticallyCropImagesToAspectRatio", f.cropToAspectRatio),
		openEditorForAspectRatio: read(reader, "AutomaticallyOpenImageEditorForAspectRatio", f.openEditorForAspectRatio),
		editorAspectRatioOptions: read(reader, "ImageEditorAspectRatioOptions", f.editorAspectRatioOptions),
		editorFreeAspectRatio:    read(reader, "ImageEditorFreeAspectRatio", f.editorFreeAspectRatio),
		resizeMode:               read(reader, "AutomaticallyResizeImagesMode", f.resizeMode),
		resizeWidth:              read(reader, "AutomaticallyResizeImagesToWidth", f.resizeWidth),
		resizeHeight:             read(reader, "AutomaticallyResizeImagesToHeight", f.resizeHeight),
		upscale:                  read(reader, "AutomaticallyUpscaleImagesWhenResizing", f.upscale),
		viewportWidth:            read(reader, "ImageEditorViewportWidth", f.viewportWidth),
		viewportHeight:           read(reader, "ImageEditorViewportHeight", f.viewportHeight),
		emptyFillColor:           read(reader, "ImageEditorEmptyFillColor", f.emptyFillColor),
		editableSVGs:             read(reader, "EditableSVGs", f.editableSVGs),
		orientFromExif:           read(reader, "OrientImagesFromExif", f.orientFromExif),
	}
	known := func(names ...string) bool {
		return !slices.ContainsFunc(names, func(name string) bool { return reader.dynamic[name] })
	}

	return settings, known, reader.err
}

// resolve evaluates the settings for a request and rejects invalid callback
// results, which are mistakes in the program.
func (f *FileUpload) resolve(ctx *filament.Context, field filament.ResolvedField) (fileUploadSettings, error) {
	settings, _, err := f.settings(ctx)
	if err != nil {
		return settings, err
	}
	everything := func(...string) bool { return true }
	if problems := f.problems(settings, f.UploadPolicy().TransferSettings().AcceptedFileTypes, everything); len(problems) > 0 {
		return settings, fmt.Errorf("filament: file upload %q: %s", field.StatePath(), strings.Join(problems, "; "))
	}

	return settings, nil
}

func (f *FileUpload) problems(settings fileUploadSettings, accepted []string, known func(names ...string) bool) []string {
	var problems []string
	add := func(failed bool, problem string) {
		if failed {
			problems = append(problems, problem)
		}
	}

	maximum := settings.maximum()
	counts := known("Multiple", "MaxFiles")
	add(counts && (maximum < 1 || !settings.multiple && maximum != 1), "MaxFiles must be positive and exactly one unless Multiple is enabled")
	add(known("MinFiles") && (settings.minFiles < 0 || counts && settings.minFiles > maximum), "MinFiles must be between zero and MaxFiles")
	add(known("MaxParallelUploads") && settings.maxParallelUploads < 1, "MaxParallelUploads must be positive")
	add(known("PanelLayout") && f.hasPanelLayout && settings.panelLayout != "grid", `PanelLayout must be "grid"`)
	add(f.avatar && counts && maximum > 1, "Avatar allows at most one file")
	add(known("MIMETypeMap") && slices.ContainsFunc(slices.Collect(maps.Keys(settings.mimeTypeMap)), func(extension string) bool {
		return !fileExtension.MatchString(extension) || !slices.Contains(accepted, settings.mimeTypeMap[extension])
	}), "MIMETypeMap must map lowercase ASCII letters and digits without a dot to accepted file types")

	add(known("MIMETypeMap") && f.hasMIMETypeMap && len(settings.mimeTypeMap) == 0, "MIMETypeMap must not be empty")
	add(known("ImageAspectRatio") && f.hasImageAspectRatio && len(settings.imageAspectRatios) == 0, "ImageAspectRatio must not be empty")
	add(known("ImageEditorAspectRatioOptions") && f.hasEditorRatioOptions && len(settings.editorAspectRatioOptions) == 0,
		"ImageEditorAspectRatioOptions must not be empty")
	add(known("ImageEditorEmptyFillColor") && f.hasEmptyFillColor && settings.emptyFillColor == "", "ImageEditorEmptyFillColor must not be empty")

	invalidRatio := func(ratio string) bool {
		_, ok := parseRatio(ratio)

		return !ok
	}
	add(known("ImageAspectRatio") && slices.ContainsFunc(settings.imageAspectRatios, invalidRatio), `ImageAspectRatio must be "W:H" with positive decimal numbers`)
	add(known("ImageEditorAspectRatioOptions") && slices.ContainsFunc(settings.editorAspectRatioOptions, invalidRatio),
		`ImageEditorAspectRatioOptions must be "W:H" with positive decimal numbers`)
	add(known("AutomaticallyCropImagesToAspectRatio", "ImageAspectRatio") && settings.cropToAspectRatio && len(settings.imageAspectRatios) != 1,
		"AutomaticallyCropImagesToAspectRatio requires exactly one ImageAspectRatio")
	add(known("AutomaticallyOpenImageEditorForAspectRatio", "ImageAspectRatio") && settings.openEditorForAspectRatio && len(settings.imageAspectRatios) != 1,
		"AutomaticallyOpenImageEditorForAspectRatio requires exactly one ImageAspectRatio")
	add(known("EditableSVGs", "ImageEditor") && settings.editableSVGs && !settings.imageEditor, "EditableSVGs requires ImageEditor")
	add(known("EditableSVGs") && settings.editableSVGs && !slices.Contains(accepted, "image/png"), "EditableSVGs requires AcceptedFileTypes to include image/png")
	processing := known("ImageEditor", "AutomaticallyCropImagesToAspectRatio", "AutomaticallyOpenImageEditorForAspectRatio",
		"AutomaticallyResizeImagesToWidth", "AutomaticallyResizeImagesToHeight") && settings.processesImages()
	add(processing && slices.ContainsFunc(accepted, func(mimeType string) bool { return !slices.Contains(imageFileTypes, mimeType) }),
		"browser image processing requires AcceptedFileTypes limited to image/jpeg, image/png and image/webp")
	add(known("AutomaticallyResizeImagesToWidth", "AutomaticallyResizeImagesToHeight") &&
		(f.hasResizeWidth && settings.resizeWidth < 1 || f.hasResizeHeight && settings.resizeHeight < 1),
		"AutomaticallyResizeImagesToWidth and AutomaticallyResizeImagesToHeight must be positive")
	add(known("ImageEditorViewportWidth", "ImageEditorViewportHeight") && (settings.viewportWidth < 1 || settings.viewportHeight < 1),
		"ImageEditorViewportWidth and ImageEditorViewportHeight must be positive")
	add(known("AutomaticallyResizeImagesMode") && !slices.Contains(resizeModes, settings.resizeMode),
		"AutomaticallyResizeImagesMode must be contain, cover or force")

	return problems
}

func (f *FileUpload) imageProps(settings fileUploadSettings) any {
	if !settings.processesImages() {
		return nil
	}

	var ratio any
	if len(settings.imageAspectRatios) > 0 {
		ratio, _ = parseRatio(settings.imageAspectRatios[0])
	}
	options := make([]any, 0, len(settings.editorAspectRatioOptions)+1)
	// The browser lists a free crop as `null`, first.
	if settings.editorFreeAspectRatio {
		options = append(options, nil)
	}
	for _, option := range settings.editorAspectRatioOptions {
		value, _ := parseRatio(option)
		options = append(options, value)
	}

	return map[string]any{
		"imageEditor":                                settings.imageEditor,
		"circleCropper":                              settings.circleCropper,
		"editableSvgs":                               settings.editableSVGs,
		"orientImagesFromExif":                       settings.orientFromExif,
		"imageAspectRatio":                           ratio,
		"automaticallyCropImagesToAspectRatio":       settings.cropToAspectRatio,
		"automaticallyOpenImageEditorForAspectRatio": settings.openEditorForAspectRatio,
		"imageEditorAspectRatioOptions":              options,
		"automaticallyResizeImagesMode":              settings.resizeMode,
		"automaticallyResizeImagesToWidth":           positiveOrNull(settings.resizeWidth),
		"automaticallyResizeImagesToHeight":          positiveOrNull(settings.resizeHeight),
		"automaticallyUpscaleImagesWhenResizing":     settings.upscale,
		"imageEditorViewportWidth":                   settings.viewportWidth,
		"imageEditorViewportHeight":                  settings.viewportHeight,
		"imageEditorEmptyFillColor":                  wire.TextOrNull(settings.emptyFillColor),
	}
}

// parseRatio returns a "W:H" ratio of plain decimal numbers as width divided
// by height.
func parseRatio(ratio string) (float64, bool) {
	if !aspectRatio.MatchString(ratio) {
		return 0, false
	}
	widthText, heightText, _ := strings.Cut(ratio, ":")
	width, widthErr := strconv.ParseFloat(widthText, 64)
	height, heightErr := strconv.ParseFloat(heightText, 64)
	value := width / height

	return value, widthErr == nil && heightErr == nil && width > 0 && height > 0 &&
		value > 0 && !math.IsInf(value, 0) && !math.IsNaN(value)
}

func imageMatches(mimeType string, contents []byte, ratios []float64, dimensions []*Dimensions) bool {
	configuration, format, err := image.DecodeConfig(bytes.NewReader(contents))
	if err != nil || "image/"+format != mimeType || configuration.Width <= 0 || configuration.Height <= 0 {
		return false
	}
	for _, limits := range dimensions {
		if !limits.allows(configuration.Width, configuration.Height) {
			return false
		}
	}
	if len(ratios) == 0 {
		return true
	}

	// Allow half a pixel on the short edge, plus floating-point error.
	width, height := float64(configuration.Width), float64(configuration.Height)

	return slices.ContainsFunc(ratios, func(ratio float64) bool {
		if ratio >= 1 {
			return math.Abs(height-width/ratio) <= 0.500001
		}

		return math.Abs(width-height*ratio) <= 0.500001
	})
}

func hintsOrEmpty(hints map[string]string) map[string]string {
	if hints == nil {
		return map[string]string{}
	}

	return maps.Clone(hints)
}
