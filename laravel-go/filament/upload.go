package filament

import (
	"bytes"
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/json/jsontext"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"maps"
	"math"
	"mime"
	"net/http"
	"os"
	"path"
	"regexp"
	"slices"
	"strings"
	"time"

	"github.com/gabriel-vasile/mimetype"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/crypt"
	"go.laravel.com/date"
	"go.laravel.com/middleware"
	"go.laravel.com/storage"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/uploads"
)

// UploadComponent opts a keyed field or editor into uploads on its page.
type UploadComponent interface {
	Component
	UploadPolicy() *Upload
}

type uploadStorage interface {
	UploadComponent
	FileStorage(ctx *Context) (store, move bool, save func(*Context, string) (string, error), err error)
}

type attachmentStorage interface {
	UploadComponent
	SaveFileAttachments(ctx *Context, value any) (any, error)
}

// Upload is a reusable policy for a forms.FileUpload, custom field or editor.
// Sizes are in kilobytes.
type Upload struct {
	name              string
	authorize         func(*Context) (string, error)
	minSize           int64
	hasMinSize        bool
	maxSize           int64
	chunkSize         int64
	hasChunkSize      bool
	accepted          []string
	accept            func(*Context, []byte, string) (bool, error)
	temporaryDisk     string
	direct            bool
	rateLimit         int
	metadataRateLimit int
	expiresAfter      time.Duration
	disk              Prop[string]
	directory         Prop[string]
	fileName          func(*Context, UploadFile) (string, error)
	resolveExisting   func(*Context, string) (string, error)
	canAttach         func(*Context) (bool, error)
	previewURL        func(*Context, UploadFile) (string, error)
	openURL           func(*Context, UploadFile) (string, error)
	thumbnailURL      func(*Context, UploadFile) (string, error)
	downloadURL       func(*Context, UploadFile) (string, error)
}

// UploadTransferSettings is a snapshot of the browser-facing upload policy,
// with sizes in kilobytes. MinSize is nil when any nonempty file passes, and
// ChunkSize is nil when the browser should transfer whole files.
type UploadTransferSettings struct {
	Direct            bool     `json:"direct"`
	AcceptedFileTypes []string `json:"acceptedFileTypes"`
	MinSize           *int64   `json:"minSize"`
	MaxSize           int64    `json:"maxSize"`
	ChunkSize         *int64   `json:"chunkSize"`
}

// UploadFile describes an authorized file. Disk, Path and ExpiresAt are for
// server-side processing only. A zero ExpiresAt identifies an existing file.
type UploadFile struct {
	Reference    string        `json:"reference"`
	Size         int64         `json:"size"`
	MIMEType     string        `json:"mimeType"`
	PreviewURL   string        `json:"previewUrl,omitempty"`
	OpenURL      string        `json:"openUrl,omitempty"`
	ThumbnailURL string        `json:"thumbnailUrl,omitempty"`
	DownloadURL  string        `json:"downloadUrl,omitempty"`
	Disk         *storage.Disk `json:"-"`
	Path         string        `json:"-"`
	ExpiresAt    time.Time     `json:"-"`
}

// NewUpload accepts JPEG and PNG files up to 12 MB by default, for signed-in
// users only. The policy name identifies its rate limits and is part of every
// ticket and reference.
func NewUpload(name string) *Upload {
	return &Upload{
		name: name, temporaryDisk: "local", expiresAfter: time.Hour,
		maxSize: 12288, accepted: []string{"image/jpeg", "image/png"},
		rateLimit: 60, metadataRateLimit: 60,
		disk: fixed("local"),
	}
}

// ScopeUsing checks access on every operation. Return an owner-specific scope,
// including any record and row, or an empty string to deny access.
// By default, the scope is "user:" followed by the signed-in user's ID, and
// guests are denied. On tenant pages, temporary references and staging tickets
// also require the original user and tenant, even with a custom scope.
func (u *Upload) ScopeUsing(authorize func(ctx *Context) (string, error)) *Upload {
	if authorize == nil {
		panic("filament: ScopeUsing takes a callback, not nil")
	}
	u.authorize = authorize

	return u
}

// MinSize sets the minimum size of a complete file in kilobytes. By default,
// any nonempty file is allowed.
func (u *Upload) MinSize(kilobytes int64) *Upload {
	u.minSize, u.hasMinSize = kilobytes, true

	return u
}

// MaxSize limits each file in kilobytes, excluding multipart framing, by
// default 12288 (12 MB).
func (u *Upload) MaxSize(kilobytes int64) *Upload {
	u.maxSize = kilobytes

	return u
}

// ChunkSize enables native multipart transfers for larger [Upload.Direct]
// uploads, with parts of this many kilobytes. Choose 5120 (5 MB) to 5242880
// (5 GB) below [Upload.MaxSize], for at most 1000 parts. By default, the
// browser transfers whole files.
func (u *Upload) ChunkSize(kilobytes int64) *Upload {
	u.chunkSize, u.hasChunkSize = kilobytes, true

	return u
}

// AcceptedFileTypes replaces the exact MIME types allowed for the file bytes,
// by default image/jpeg and image/png. Attachment policies only allow images.
func (u *Upload) AcceptedFileTypes(types ...string) *Upload {
	if len(types) == 0 {
		panic("filament: AcceptedFileTypes takes at least one MIME type")
	}
	u.setAcceptedFileTypes(types)

	return u
}

// AcceptUsing adds a check after the size and MIME checks, on upload and on
// every read. Return false to reject the file.
func (u *Upload) AcceptUsing(accept func(ctx *Context, contents []byte, mimeType string) (bool, error)) *Upload {
	if accept == nil {
		panic("filament: AcceptUsing takes a callback, not nil")
	}
	u.accept = accept

	return u
}

// TemporaryDisk selects a private local or S3 disk, by default "local".
// Keep the bucket private through its policy, not just the disk settings.
func (u *Upload) TemporaryDisk(name string) *Upload {
	u.temporaryDisk = name

	return u
}

// Direct also allows signed PUTs to a private S3 temporary disk. Enforce
// ingress limits at the bucket: Filament checks the bytes after the PUT.
func (u *Upload) Direct(enabled bool) *Upload {
	u.direct = enabled

	return u
}

// RateLimit sets the per-client requests per minute for panel uploads, direct
// completions and aborts together, and separately for signing. Defaults to 60.
func (u *Upload) RateLimit(limit int) *Upload {
	u.rateLimit = limit

	return u
}

// MetadataRateLimit sets the per-client metadata requests per minute, by default 60.
func (u *Upload) MetadataRateLimit(limit int) *Upload {
	u.metadataRateLimit = limit

	return u
}

// ExpiresAfter sets how long temporary references work, by default one hour.
// The application must remove expired files from filament-uploads/.
func (u *Upload) ExpiresAfter(lifetime time.Duration) *Upload {
	u.expiresAfter = lifetime

	return u
}

// Disk selects the permanent disk for new and existing files, by default
// "local". Its configuration controls visibility; Laravel Go has no per-file
// visibility setting. Choose the disk using trusted server data.
func (u *Upload) Disk[V string | func(ctx *Context) (string, error)](name V) *Upload {
	u.disk = NewProp[string](name)

	return u
}

// Directory sets the directory for new files relative to the permanent disk,
// by default its root.
func (u *Upload) Directory[V string | func(ctx *Context) (string, error)](directory V) *Upload {
	u.directory = NewProp[string](directory)

	return u
}

// GetUploadedFileNameForStorageUsing supplies a unique name for each new
// permanent copy: 1 to 128 ASCII letters, digits, `-` and `_`. Filament
// appends the extension of the detected MIME type. By default, names are
// random. The destination check and write aren't atomic.
func (u *Upload) GetUploadedFileNameForStorageUsing(name func(ctx *Context, file UploadFile) (string, error)) *Upload {
	if name == nil {
		panic("filament: GetUploadedFileNameForStorageUsing takes a callback, not nil")
	}
	u.fileName = name

	return u
}

// ResolveExistingUsing authorizes an application ID in the current scope and
// returns its trusted path on the permanent disk, or "" to deny access. The
// callback can read the scope with [Context.UploadScope].
func (u *Upload) ResolveExistingUsing(resolve func(ctx *Context, reference string) (string, error)) *Upload {
	if resolve == nil {
		panic("filament: ResolveExistingUsing takes a callback, not nil")
	}
	u.resolveExisting = resolve

	return u
}

// PreviewURLUsing supplies a full-size link to preview or edit an authorized file.
func (u *Upload) PreviewURLUsing(link func(ctx *Context, file UploadFile) (string, error)) *Upload {
	if link == nil {
		panic("filament: PreviewURLUsing takes a callback, not nil")
	}
	u.previewURL = link

	return u
}

// GetOpenableFileURLUsing supplies a link to open an authorized file
// separately from its preview.
func (u *Upload) GetOpenableFileURLUsing(link func(ctx *Context, file UploadFile) (string, error)) *Upload {
	if link == nil {
		panic("filament: GetOpenableFileURLUsing takes a callback, not nil")
	}
	u.openURL = link

	return u
}

// ThumbnailURLUsing supplies a display-only image for an authorized file.
// Without it the field displays the full-size preview.
func (u *Upload) ThumbnailURLUsing(link func(ctx *Context, file UploadFile) (string, error)) *Upload {
	if link == nil {
		panic("filament: ThumbnailURLUsing takes a callback, not nil")
	}
	u.thumbnailURL = link

	return u
}

// GetDownloadableFileURLUsing supplies a download link only for authorized files.
func (u *Upload) GetDownloadableFileURLUsing(link func(ctx *Context, file UploadFile) (string, error)) *Upload {
	if link == nil {
		panic("filament: GetDownloadableFileURLUsing takes a callback, not nil")
	}
	u.downloadURL = link

	return u
}

// TransferSettings returns a detached copy for custom fields and editors.
func (u *Upload) TransferSettings() UploadTransferSettings {
	settings := UploadTransferSettings{
		Direct: u.direct, AcceptedFileTypes: slices.Clone(u.accepted), MaxSize: u.maxSize,
	}
	if u.hasMinSize {
		settings.MinSize = new(u.minSize)
	}
	if u.hasChunkSize {
		settings.ChunkSize = new(u.chunkSize)
	}

	return settings
}

// ForAttachments restricts a copy of the policy to image IDs. Reading an
// existing image doesn't require permission to add new ones.
func (u *Upload) ForAttachments(canAttach func(*Context) (bool, error)) *Upload {
	if canAttach == nil {
		panic("filament: ForAttachments takes a callback, not nil")
	}
	policy := *u
	policy.canAttach = canAttach
	policy.setAcceptedFileTypes(u.accepted)

	return &policy
}

// ResolveAttachmentURL checks a permanent image ID for display outside its
// editor, using the reader's scope and only the preview URL callback.
func (u *Upload) ResolveAttachmentURL(ctx *Context, reference string) (string, error) {
	if ctx == nil || u.canAttach == nil || u.previewURL == nil || strings.HasPrefix(reference, "tmp:") {
		return "", nil
	}
	bound := BoundUpload{ctx: ctx, policy: u}
	file, _, err := bound.resolve(reference, false, false)
	if err != nil {
		return "", err
	}

	return u.previewURL(ctx.Clone(), file)
}

func (u *Upload) setAcceptedFileTypes(types []string) {
	u.accepted = slices.Clone(types)
	if u.canAttach == nil {
		return
	}
	u.accepted = slices.DeleteFunc(u.accepted, func(mimeType string) bool {
		switch mimeType {
		case "image/avif", "image/bmp", "image/gif", "image/jpeg", "image/png", "image/webp", "image/x-icon", "image/vnd.microsoft.icon":
			return false
		}

		return true
	})
}

func (u *Upload) minBytes() int64   { return max(1, u.minSize<<10) }
func (u *Upload) maxBytes() int64   { return u.maxSize << 10 }
func (u *Upload) chunkBytes() int64 { return u.chunkSize << 10 }

// BoundUpload uses the policy and context of one resolved component. Its
// operations reauthorize each reference, including after validation.
type BoundUpload struct {
	ctx            *Context
	policy         *Upload
	tree           *tree
	index          int
	disabled       bool
	inspectionOnly bool
	err            error
}

// Upload selects a component by absolute key. Use the item key, not its
// position, in repeaters.
func (c *Context) Upload(key string) BoundUpload {
	resolved := c.where.tree
	if resolved == nil || key == "" || memoOf(c) == nil {
		return BoundUpload{err: web.Errorf(http.StatusNotFound, "%s", localization.Get(c, "filament-forms::uploads.errors.unavailable"))}
	}

	return resolved.bindUpload(c, key)
}

// CurrentUpload selects the component the callback belongs to.
func (c *Context) CurrentUpload() BoundUpload {
	return c.Upload(c.where.key)
}

func init() {
	uploads.IsFilled = func(ctx context.Context, reference string) (bool, error) {
		c, ok := ctx.(*Context)
		if !ok {
			return false, nil
		}

		return c.CurrentUpload().isFilled(reference)
	}
	uploads.PreviewsFormField = func(ctx context.Context, entry any) bool {
		c, ok := ctx.(*Context)
		previewer, isEntry := entry.(interface{ browserStatePath(ctx *Context) string })

		return ok && c != nil && isEntry && previewer.browserStatePath(c) != ""
	}
	uploads.CanSignEntryFile = func(ctx context.Context, entry any, reference string) (bool, error) {
		c, ok := ctx.(*Context)
		previewer, isEntry := entry.(interface{ browserStatePath(ctx *Context) string })
		if !ok || !isEntry {
			return false, nil
		}
		path := previewer.browserStatePath(c)
		request := c.Request()
		if path == "" || request != nil && (request.Method == http.MethodGet || request.Method == http.MethodHead) {
			return true, nil
		}

		// Without an image in its field as the entry reads it, the entry shows its own default, which the browser can't choose.
		if value, _ := State("/" + path).node.evaluate(c).(string); strings.TrimSpace(value) == "" {
			return true, nil
		}

		// A form request's state comes from the browser, so only the file the server filled into the previewed field is trusted.
		var fill func() (*FormState, error)
		if c.where.tree != nil {
			fill = memoOf(c).filler(strings.Join(c.where.tree.rootKeys, "."))
		}
		if fill == nil {
			return false, nil
		}
		filled, err := fill()
		if err != nil {
			return false, err
		}

		return filled.String(path) == reference, nil
	}
	uploads.WithoutMinSize = func(policy any) {
		upload := policy.(*Upload)
		upload.minSize, upload.hasMinSize = 0, false
	}
}

func (t *tree) bindUpload(ctx context.Context, key string) BoundUpload {
	index := t.indexOf(key)
	if index < 0 || t.entries[index].upload == nil || t.values == nil {
		return BoundUpload{err: web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament-forms::uploads.errors.unavailable"))}
	}
	// A modal draft has no upload transport. It can only recheck existing
	// image IDs in the field being submitted.
	memo := memoOf(ctx)
	place := whereOf(ctx)
	if memo.page == nil && (memo.owner == nil || place.key != key || t.entries[index].upload.canAttach == nil) {
		return BoundUpload{err: web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament-forms::uploads.errors.unavailable"))}
	}
	usable, disabled, err := t.usable(ctx, index, t.values, false)
	if err != nil {
		return BoundUpload{err: err}
	}
	if !usable && (!place.validatingHidden || place.key != key) {
		return BoundUpload{err: web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament-forms::uploads.errors.unavailable"))}
	}
	here := t.contextFor(ctx, index, copyState(t.values))
	for parent := t.entries[index].parent; parent >= 0; parent = t.entries[parent].parent {
		if item := &t.entries[parent]; item.item != "" {
			here.itemKey = item.item
			here.itemIndex = item.position

			break
		}
	}

	return BoundUpload{
		ctx: here, policy: t.entries[index].upload, tree: t, index: index,
		disabled: disabled, inspectionOnly: !usable || memo.page == nil,
	}
}

func (b BoundUpload) check(operation string) error {
	if b.err != nil {
		return b.err
	}
	if b.policy == nil || b.inspectionOnly && operation != "inspect" {
		ctx := context.Context(context.Background())
		if b.ctx != nil {
			ctx = b.ctx
		}

		return web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament-forms::uploads.errors.unavailable"))
	}
	if operation == "inspect" || operation == "metadata" {
		return nil
	}
	if b.disabled {
		return errDisabledComponent(b.ctx)
	}
	if b.policy.canAttach != nil {
		allowed, err := b.policy.canAttach(b.ctx.Clone())
		if err != nil {
			return err
		}
		if !allowed {
			return errDisabledComponent(b.ctx)
		}
	}

	return nil
}

// Resolve authorizes a temporary or existing reference and returns its
// current metadata and any links supplied by the application.
func (b BoundUpload) Resolve(reference string) (UploadFile, error) {
	if err := b.check("metadata"); err != nil {
		return UploadFile{}, err
	}
	file, _, err := b.resolve(reference, false, false)
	if err != nil {
		return UploadFile{}, err
	}

	return b.policy.links(b.ctx, file)
}

// Inspect checks a temporary or existing reference without generating links.
// For attachment policies, temporary references require permission to upload.
// Set withContents to return the checked bytes for further validation, such
// as checking image dimensions. Otherwise the returned byte slice is nil.
func (b BoundUpload) Inspect(reference string, withContents bool) (UploadFile, []byte, error) {
	operation := "inspect"
	if b.policy != nil && b.policy.canAttach != nil && strings.HasPrefix(reference, "tmp:") {
		operation = "temporary"
	}
	if err := b.check(operation); err != nil {
		return UploadFile{}, nil, err
	}
	file, contents, err := b.resolve(reference, false, withContents)
	if !withContents {
		contents = nil
	}

	return file, contents, err
}

// isFilled reports whether the form filled the component with the existing
// reference itself, rather than the browser sending it alone.
func (b BoundUpload) isFilled(reference string) (bool, error) {
	if b.err != nil || b.policy == nil || strings.HasPrefix(reference, "tmp:") || strings.HasPrefix(reference, "stage:") {
		return false, nil
	}
	filled, err := b.filled(reference)

	return filled != nil, err
}

// Temporary authorizes a temporary file for processing without copying it.
// Read it through file.Disk.ReadStream(ctx, file.Path) before expiry.
func (b BoundUpload) Temporary(reference string) (UploadFile, error) {
	if err := b.check("temporary"); err != nil {
		return UploadFile{}, err
	}
	file, _, err := b.resolve(reference, true, false)

	return file, err
}

// Store authorizes a reference and returns its permanent disk-relative path.
// It copies a temporary file and leaves the original available until expiry.
// An existing file stays in place.
func (b BoundUpload) Store(reference string) (string, error) {
	return b.store(reference, false, nil)
}

// Move works like [BoundUpload.Store] but deletes the authorized temporary file
// after the copy succeeds. If deletion fails it returns the new path and
// the error. It never deletes an existing file.
func (b BoundUpload) Move(reference string) (string, error) {
	return b.store(reference, true, nil)
}

// StoreNewUsing passes a validated temporary reference to the application's
// storage callback in the upload's own scope. Existing IDs pass through unchanged.
func (b BoundUpload) StoreNewUsing(reference string, save func(*Context, string) (string, error)) (string, error) {
	if !strings.HasPrefix(reference, "tmp:") {
		return reference, nil
	}
	if err := b.check("store"); err != nil {
		return "", err
	}
	stored, err := save(b.ctx.Clone(), reference)
	if err != nil {
		return "", err
	}
	if strings.TrimSpace(stored) == "" || strings.HasPrefix(stored, "tmp:") || strings.HasPrefix(stored, "stage:") {
		return "", errors.New("filament: SaveUploadedFileUsing must return a durable file ID")
	}

	return stored, nil
}

type uploadMoves []func(saved bool)

// Validation has already checked every reference, including existing IDs.
// Only replace references in the submitted copy, never in the browser draft.
func (b BoundUpload) storeSubmitted(value any, move bool, custom func(*Context, string) (string, error), moves *uploadMoves, canStore bool) (any, error) {
	if value == nil {
		return nil, nil
	}
	items, multiple := value.([]any)
	if !multiple {
		items = []any{value}
	}
	for index, item := range items {
		named, _ := item.(map[string]any)
		if named != nil {
			item = named["reference"]
		}
		reference, ok := item.(string)
		if !ok {
			return nil, errors.New("filament: expected a file reference")
		}

		// Validation authorized existing IDs; submit them unchanged without
		// a write check, so a disabled field can still submit what it holds.
		if !strings.HasPrefix(reference, "tmp:") {
			continue
		}
		// A scoped save leaves the editor open. Only a server fill can
		// supply an authorized reference for the next submission.
		if !canStore {
			return nil, errors.New("filament: storing an upload in a component save requires FillUsing or Persistence")
		}

		var stored string
		var err error
		if custom == nil {
			stored, err = b.store(reference, move, moves)
		} else {
			stored, err = b.StoreNewUsing(reference, custom)
		}
		if err != nil {
			return nil, err
		}
		if named != nil {
			named["reference"] = stored
		} else {
			items[index] = stored
		}
	}
	if multiple {
		return items, nil
	}

	return items[0], nil
}

func (b BoundUpload) store(reference string, move bool, moves *uploadMoves) (string, error) {
	if err := b.check("store"); err != nil {
		return "", err
	}
	u, ctx := b.policy, b.ctx
	file, err := b.locate(reference, false)
	if err != nil {
		return "", err
	}
	// Validate into a private snapshot before writing to a potentially public
	// destination. Never reopen a source which could have changed meanwhile.
	var snapshot *os.File
	if !file.ExpiresAt.IsZero() && u.accept == nil {
		snapshot, err = os.CreateTemp("", "filament-upload-*")
		if err != nil {
			return "", err
		}
		defer func() {
			_ = snapshot.Close()
			if err := os.Remove(snapshot.Name()); err != nil {
				ctx.Request().Report(err)
			}
		}()
	}
	contents, err := u.inspect(ctx, &file, false, snapshot)
	if err != nil {
		return "", err
	}
	if file.ExpiresAt.IsZero() {
		return file.Path, nil
	}

	disk, err := u.permanentDisk(ctx)
	if err != nil {
		return "", err
	}
	directory, err := u.directory.resolve(ctx, ctx.State)
	if err != nil {
		return "", err
	}
	if directory != "" && !permanentPath(directory) {
		return "", location{"upload", u.name}.problem(invalidUploadDirectory)
	}

	var stem string
	if u.fileName == nil {
		stem = rand.Text()
	} else {
		stem, err = u.fileName(ctx.Clone(), file)
		if err != nil {
			return "", err
		}
		if !uploadName.MatchString(stem) {
			return "", location{"upload", u.name}.problem("GetUploadedFileNameForStorageUsing must return a simple name without an extension")
		}
	}

	// Native disk writes replace files. This check cannot exclude concurrent writers.
	destination := path.Join(directory, stem+uploadExtensions[file.MIMEType])
	exists, err := disk.Exists(ctx, destination)
	if err != nil {
		return "", &web.Error{Status: http.StatusInternalServerError, Err: err}
	}
	if exists {
		return "", fs.ErrExist
	}
	var source io.Reader = bytes.NewReader(contents)
	if snapshot != nil {
		source = io.NewSectionReader(snapshot, 0, file.Size)
	}
	if err := disk.WriteStream(ctx, destination, source); err != nil {
		return "", &web.Error{Status: http.StatusInternalServerError, Err: err}
	}
	if move && moves != nil {
		*moves = append(*moves, func(saved bool) {
			cleanupDisk, cleanupPath := disk, destination
			if saved {
				cleanupDisk, cleanupPath = file.Disk, file.Path
			}
			if err := cleanupDisk.Delete(context.WithoutCancel(ctx), cleanupPath); err != nil {
				ctx.Request().Report(err)
			}
		})
	} else if move {
		if err := file.Disk.Delete(ctx, file.Path); err != nil {
			return destination, &web.Error{Status: http.StatusInternalServerError, Err: err}
		}
	}

	return destination, nil
}

const (
	uploadOverhead         = 64 << 10
	temporaryDirectory     = "filament-uploads"
	stagingDirectory       = temporaryDirectory + "/staging"
	stagingLifetime        = 5 * time.Minute
	maxSinglePutBytes      = 5 << 30
	maxUploadParts         = 1000
	invalidUploadDirectory = "Directory must be relative and outside filament-uploads"
)

var (
	uploadName = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9_-]{0,127}$`)
	uploadMIME = regexp.MustCompile(`^[a-z0-9][a-z0-9_.+-]*/[a-z0-9][a-z0-9_.+-]*$`)
	uploadPath = regexp.MustCompile(`^[a-zA-Z0-9_-]+([./][a-zA-Z0-9_-]+)*$`)
	// Omit links that JavaScript's `trim()` would leave empty.
	blankUploadURL = regexp.MustCompile(`^[\p{Z}\x09-\x0D\x{FEFF}]*$`)
	// Laravel Go infers the stored content type from the extension.
	uploadExtensions = map[string]string{
		"image/avif":               ".avif",
		"image/bmp":                ".bmp",
		"image/x-icon":             ".ico",
		"image/vnd.microsoft.icon": ".ico",
		"image/png":                ".png",
		"image/jpeg":               ".jpg",
		"image/gif":                ".gif",
		"image/webp":               ".webp",
		"application/json":         ".json",
		"application/pdf":          ".pdf",
		"text/plain":               ".txt",
	}
)

func (e *entry) checkUpload(ctx context.Context) error {
	if field, ok := e.component.(Field); ok {
		if problems := validationProblems(field.Validate()); len(problems) > 0 {
			return fmt.Errorf("field %q: %s", field.base().name, strings.Join(problems, "; "))
		}
	}
	if e.upload == nil {
		return nil
	}

	return errors.Join(e.upload.check(location{"upload", e.upload.name}, config.From(ctx).Filesystems)...)
}

func (u *Upload) check(at location, filesystems config.Filesystems) []error {
	var problems []error
	if !uploadName.MatchString(u.name) {
		problems = append(problems, at.problem("use a simple upload name"))
	}
	if u.maxSize <= 0 || u.maxSize > (math.MaxInt64-uploadOverhead-maxMethodBody)>>10 {
		problems = append(problems, at.problem("it needs a positive MaxSize with room for multipart framing"))
	}
	if u.hasMinSize && (u.minSize < 1 || u.minSize > u.maxSize) {
		problems = append(problems, at.problem("MinSize must be positive and no greater than MaxSize"))
	}
	if size := u.chunkSize; u.hasChunkSize {
		if !u.direct || size < 5<<10 || size > maxSinglePutBytes>>10 || size >= u.maxSize || u.maxSize > size*maxUploadParts {
			problems = append(problems, at.problem("ChunkSize requires Direct, 5120 to 5242880 kilobytes below MaxSize and at most 1000 parts"))
		}
	} else if u.direct && u.maxBytes() > maxSinglePutBytes {
		problems = append(problems, at.problem("Direct requires ChunkSize when MaxSize exceeds 5 GB"))
	}
	if len(u.accepted) == 0 || slices.ContainsFunc(u.accepted, func(value string) bool { return !uploadMIME.MatchString(value) }) {
		problems = append(problems, at.problem("AcceptedFileTypes must contain at least one exact MIME type and no wildcards"))
	}
	disk := filesystems.Disks[u.temporaryDisk]
	local, isLocal := disk.(config.LocalDisk)
	bucket, isS3 := disk.(config.S3Disk)
	privateS3 := isS3 && strings.TrimSpace(bucket.Bucket) != "" && bucket.URL == ""
	if u.direct && !privateS3 {
		problems = append(problems, at.problem("Direct requires a private S3 TemporaryDisk without a public URL"))
	} else if !privateS3 && (!isLocal || local.Public) {
		problems = append(problems, at.problem("TemporaryDisk must name a private local disk or an S3 bucket without a public URL"))
	}
	if u.rateLimit <= 0 {
		problems = append(problems, at.problem("RateLimit must be positive"))
	}
	if u.metadataRateLimit <= 0 {
		problems = append(problems, at.problem("MetadataRateLimit must be positive"))
	}
	if u.expiresAfter < time.Second {
		problems = append(problems, at.problem("ExpiresAfter must be at least one second"))
	}
	if name, ok := u.disk.Value(); ok {
		if problem := u.diskProblem(filesystems, name); problem != "" {
			problems = append(problems, at.problem(problem))
		}
	}
	if directory, ok := u.directory.Value(); ok && directory != "" && !permanentPath(directory) {
		problems = append(problems, at.problem(invalidUploadDirectory))
	}

	return problems
}

func (u *Upload) diskProblem(filesystems config.Filesystems, name string) string {
	if filesystems.Disks[name] == nil {
		return "Disk must name a configured disk"
	}
	if promotesOnRead(filesystems, name, map[string]bool{}) {
		return "Disk requires config.PromoteNever on every read-through disk"
	}

	return ""
}

func (u *Upload) permanentDisk(ctx *Context) (*storage.Disk, error) {
	name, err := u.disk.resolve(ctx, ctx.State)
	if err != nil {
		return nil, err
	}
	if problem := u.diskProblem(config.From(ctx).Filesystems, name); problem != "" {
		return nil, location{"upload", u.name}.problem(problem)
	}

	return storage.Use(name), nil
}

// Opening a fallback file to inspect its bytes must not copy it before
// validation. Laravel checks cycles separately when it opens the disks.
func promotesOnRead(filesystems config.Filesystems, name string, seen map[string]bool) bool {
	disk, ok := filesystems.Disks[name].(config.ReadThroughDisk)
	if !ok || seen[name] {
		return false
	}
	seen[name] = true

	return disk.Promotion != config.PromoteNever ||
		promotesOnRead(filesystems, disk.Primary, seen) || promotesOnRead(filesystems, disk.Fallback, seen)
}

func permanentPath(name string) bool {
	root, _, _ := strings.Cut(name, "/")

	return uploadPath.MatchString(name) && !strings.EqualFold(root, temporaryDirectory)
}

func (p *Page) handleUpload(ctx context.Context, operations []string) *web.Response {
	request := memoOf(ctx).request
	if _, visit := request.Header["X-Inertia"]; visit {
		return localization.Abort(ctx, http.StatusBadRequest)
	}
	if len(operations) != 1 {
		return localization.Abort(ctx, http.StatusUnprocessableEntity)
	}
	operation := operations[0]
	switch operation {
	case "upload", "metadata", "sign", "finish", "start", "sign-part", "complete", "abort":
	default:
		return localization.Abort(ctx, http.StatusNotFound)
	}
	mediaType, _, _ := mime.ParseMediaType(request.Header.Get("Content-Type"))
	if operation == "upload" && mediaType != "multipart/form-data" || operation != "upload" && mediaType != "application/json" {
		return localization.Abort(ctx, http.StatusUnsupportedMediaType)
	}

	input, stateBytes, err := uploadInput(request, operation)
	if err != nil || strings.TrimSpace(input.Component) == "" || len(input.Component) > maxNameBytes || len(input.Form) > maxNameBytes {
		return invalidUploadBody(ctx, err)
	}
	if operation != "upload" {
		limit := uploadOverhead + stateBytes
		if request.ContentLength < 0 {
			data, err := request.PeekBody(limit + 1)
			if err != nil || len(data) > limit {
				return localization.Abort(ctx, http.StatusRequestEntityTooLarge)
			}
		} else if request.ContentLength > int64(limit) {
			return localization.Abort(ctx, http.StatusRequestEntityTooLarge)
		}
	}
	resolved, err := p.tree(ctx, NewFormState(nil))
	if err != nil {
		return uploadFailure(request, err)
	}
	index := resolved.requestTarget(input.Component, input.Form)
	if index < 0 {
		return localization.Abort(ctx, http.StatusNotFound)
	}
	entry := &resolved.entries[index]
	if form := entry.form(); form != nil {
		usable, disabled, err := resolved.usable(ctx, index, resolved.values, false)
		if err != nil {
			return uploadFailure(request, err)
		}
		if !usable {
			return localization.Abort(ctx, http.StatusNotFound)
		}
		outer := at(ctx, where{disabled: disabled, locked: disabled}, nil)
		ctx, _, resolved, err = form.requestTree(outer, entry.key, input.State, form.submittedSource(outer, input.State, true))
		if err != nil {
			return uploadFailure(request, err)
		}
	}
	bound := resolved.bindUpload(ctx, input.Component)
	if err := bound.check(operation); err != nil {
		return uploadFailure(request, err)
	}
	upload := bound.policy
	if operation == "upload" && request.ContentLength-int64(stateBytes) > upload.maxBytes()+uploadOverhead {
		return localization.Abort(ctx, http.StatusRequestEntityTooLarge)
	}

	return bound.handle(operation)
}

type uploadInputKey struct{}

type multipartUploadState struct {
	size int
	err  error
}

// Register before Laravel's input middleware. When `ParseInput` reaches the
// multipart `state` string, the remaining transforms then see the same nested
// paths as they do for a method's JSON body, including configured exceptions.
func (p *Panel) decodeUploadState(limits map[*Page]int64) web.Middleware {
	paths := make(map[string]bool, len(limits))
	var recordPaths []*regexp.Regexp
	for page := range limits {
		path := p.url(page)
		if strings.Contains(path, "{") {
			recordPaths = append(recordPaths, pagePathPattern(path))
		} else {
			paths[path] = true
		}
	}

	return web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		if request.Method != http.MethodPost || request.Header.Get("X-Filament-Upload") != "upload" {
			return next(request)
		}
		path := request.URL.Path
		if p.HasTenancy() && p.tenancy.domain == "" && strings.HasPrefix(path, p.tenantPrefix(p.path)) {
			if _, page, ok := strings.Cut(strings.TrimPrefix(path, p.tenantPrefix(p.path)), "/"); ok {
				path = strings.TrimSuffix(p.path, "/") + "/" + page
			}
		}
		mediaType, _, _ := mime.ParseMediaType(request.Header.Get("Content-Type"))
		if mediaType != "multipart/form-data" || !paths[path] && !slices.ContainsFunc(recordPaths, func(pattern *regexp.Regexp) bool { return pattern.MatchString(path) }) {
			return next(request)
		}

		// `Transform` also runs for query values. Cache those before routing so
		// only the matched page's body can supply the embedded state.
		if request.URL.RawQuery != "" {
			if _, err := request.Query[struct{}](); err != nil {
				return web.Fail(err)
			}
		}
		input := &multipartUploadState{}
		request.Transform(func(key string, value any) any {
			if key != "state" || !request.RouteIs("filament."+p.id+".*.methods") {
				return value
			}
			raw, _ := value.(string)
			input.size = len(raw)
			state, err := parseUploadState(request, raw)
			input.err = err

			return state
		})

		return next(request.WithContext(context.WithValue(request.Context(), uploadInputKey{}, input)))
	})
}

func parseUploadState(request *web.Request, raw string) (map[string]any, error) {
	if value := jsontext.Value(raw); value.Kind() != '{' || !value.IsValid() {
		return nil, errors.New("upload state must be an object")
	}
	// Enforce the same nesting, field count and cumulative key limits as a method.
	message, err := http.NewRequestWithContext(request, http.MethodPost, "/", strings.NewReader(`{"state":`+raw+`}`))
	if err != nil {
		return nil, err
	}
	message.Header.Set("Content-Type", "application/json")
	decoder := web.NewRequest(message)
	limits := request.Limits()
	limits.Body = maxMethodBody
	decoder.SetLimits(limits)
	body, err := decoder.Bind[struct {
		State map[string]any `json:"state"`
	}]()

	return body.State, err
}

type uploadRequest struct {
	Component string         `json:"component"`
	Form      string         `json:"form"`
	State     map[string]any `json:"state"`
}

func uploadInput(request *web.Request, operation string) (uploadRequest, int, error) {
	var size int
	if operation == "upload" {
		if input, ok := request.Value(uploadInputKey{}).(*multipartUploadState); ok {
			if input.err != nil {
				return uploadRequest{}, 0, input.err
			}
			size = input.size
		}
	} else {
		body, err := request.JSON[struct {
			State jsontext.Value `json:"state"`
		}]()
		if err != nil {
			return uploadRequest{}, 0, err
		}
		if body.State != nil && body.State.Kind() != '{' {
			return uploadRequest{}, 0, errors.New("upload state must be an object")
		}
		size = len(body.State)
	}
	input, err := request.Bind[uploadRequest]()
	if size == 0 && input.State != nil {
		return uploadRequest{}, 0, errors.New("upload state must be a JSON object")
	}

	return input, size, err
}

func (b BoundUpload) handle(operation string) *web.Response {
	u, ctx := b.policy, b.ctx
	request := ctx.Request()

	bucket, limit := "upload", u.rateLimit
	var handle func(*Context) (*web.Response, error)
	switch {
	case operation == "upload":
		handle = u.panelUpload
	case operation == "metadata":
		handle, bucket, limit = b.metadata, "metadata", u.metadataRateLimit
	case !u.direct:
		return localization.Abort(ctx, http.StatusNotFound)
	case operation == "sign":
		handle, bucket = u.sign, "sign"
	case operation == "finish":
		handle = u.finish
	case !u.hasChunkSize:
		return localization.Abort(ctx, http.StatusNotFound)
	case operation == "start":
		handle, bucket = u.sign, "sign"
	case operation == "sign-part":
		handle, bucket = u.multipart, "sign"
	case operation == "complete" || operation == "abort":
		handle = u.multipart
	default:
		return localization.Abort(ctx, http.StatusNotFound)
	}
	key := fmt.Sprintf("filament.uploads:%q:%q:%s", memoOf(ctx).panel.id, u.name, bucket)

	return middleware.ThrottlePerMinute(limit).WithBucket(key).Handle(request, func(request *web.Request) *web.Response {
		response, err := handle(ctx)
		if err == nil {
			return response
		}

		return uploadFailure(request, err)
	})
}

func uploadFailure(request *web.Request, err error) *web.Response {
	// Neither storage errors nor callback messages belong in the response.
	if request.Err() != nil && (errors.Is(err, request.Err()) || errors.Is(err, context.Cause(request))) {
		return web.Fail(err)
	}
	request.Report(err)

	return localization.Abort(request, web.StatusOf(err))
}

func (b BoundUpload) metadata(ctx *Context) (*web.Response, error) {
	body, err := ctx.Request().JSON[struct {
		Reference string `json:"reference"`
	}]()
	if err != nil {
		return invalidUploadBody(ctx, err), nil
	}
	file, err := b.Resolve(body.Reference)
	if err != nil {
		return nil, err
	}

	return web.JSON(file), nil
}

func (u *Upload) panelUpload(ctx *Context) (*web.Response, error) {
	scope, err := u.scope(ctx)
	if err != nil {
		return nil, err
	}
	body, err := ctx.Request().Bind[struct {
		File *web.Upload `json:"file"`
	}]()
	if err != nil {
		return invalidUploadBody(ctx, err), nil
	}
	if body.File != nil && body.File.Size > u.maxBytes()+uploadOverhead {
		return localization.Abort(ctx, http.StatusRequestEntityTooLarge), nil
	}
	if body.File == nil || body.File.Size < u.minBytes() || body.File.Size > u.maxBytes() {
		return localization.Abort(ctx, http.StatusUnprocessableEntity), nil
	}
	contents, err := os.ReadFile(body.File.Path())
	if err != nil {
		return nil, err
	}

	return u.create(ctx, scope, contents)
}

func (u *Upload) sign(ctx *Context) (*web.Response, error) {
	scope, err := u.scope(ctx)
	if err != nil {
		return nil, err
	}
	body, err := ctx.Request().JSON[struct {
		Size int64 `json:"size"`
	}]()
	if err != nil {
		return invalidUploadBody(ctx, err), nil
	}
	start := ctx.Request().Header.Get("X-Filament-Upload") == "start"
	if body.Size > u.maxBytes() || !start && body.Size > maxSinglePutBytes {
		return localization.Abort(ctx, http.StatusRequestEntityTooLarge), nil
	}
	if body.Size < u.minBytes() {
		return localization.Abort(ctx, http.StatusUnprocessableEntity), nil
	}
	if start {
		return u.startMultipart(ctx, scope, body.Size)
	}

	key := stagingDirectory + "/" + rand.Text()
	ticket, err := u.seal(ctx, scope, "stage:", uploadToken{Key: key, Size: body.Size, Expires: date.Now(ctx).Add(stagingLifetime).Unix()})
	if err != nil {
		return nil, err
	}
	signed, err := storage.Use(u.temporaryDisk).TemporaryUploadURL(ctx, key, stagingLifetime)
	if err != nil {
		return nil, err
	}

	return web.JSON(map[string]any{"ticket": ticket, "url": signed.URL, "headers": uploadHeaders(signed.Header)}), nil
}

func uploadHeaders(signed http.Header) map[string]string {
	headers := map[string]string{}
	for name, values := range signed {
		if !strings.EqualFold(name, "Host") && !strings.EqualFold(name, "Content-Length") {
			headers[name] = strings.Join(values, ", ")
		}
	}

	return headers
}

func (u *Upload) finish(ctx *Context) (*web.Response, error) {
	scope, err := u.scope(ctx)
	if err != nil {
		return nil, err
	}
	body, err := ctx.Request().JSON[struct {
		Ticket string `json:"ticket"`
	}]()
	if err != nil || strings.TrimSpace(body.Ticket) == "" {
		return invalidUploadBody(ctx, err), nil
	}

	ticket, ok := u.open(ctx, scope, "stage:", body.Ticket)
	if !ok || ticket.UploadID != "" {
		return localization.Abort(ctx, http.StatusNotFound), nil
	}
	contents, err := storage.Use(u.temporaryDisk).GetWithLimit(ctx, ticket.Key, min(u.maxBytes(), maxSinglePutBytes))
	if errors.Is(err, storage.ErrTooLarge) {
		return localization.Abort(ctx, http.StatusRequestEntityTooLarge), nil
	}
	if errors.Is(err, fs.ErrNotExist) {
		return localization.Abort(ctx, http.StatusNotFound), nil
	}
	if err != nil {
		return nil, err
	}
	if int64(len(contents)) != ticket.Size {
		return localization.Abort(ctx, http.StatusUnprocessableEntity), nil
	}

	return u.create(ctx, scope, contents)
}

// A signed PUT can still replace staging objects. Only publish a fresh
// reference to the exact bytes we checked, never a disk-side copy.
func (u *Upload) create(ctx *Context, scope string, contents []byte) (*web.Response, error) {
	mimeType, err := u.acceptedMIME(ctx, contents)
	if err != nil {
		return nil, err
	}
	if mimeType == "" {
		return localization.Abort(ctx, http.StatusUnprocessableEntity), nil
	}

	file := UploadFile{
		Disk: storage.Use(u.temporaryDisk), Path: temporaryDirectory + "/" + rand.Text() + uploadExtensions[mimeType],
		Size: int64(len(contents)), MIMEType: mimeType,
	}
	if err := file.Disk.Put(ctx, file.Path, contents); err != nil {
		return nil, &web.Error{Status: http.StatusInternalServerError, Err: err}
	}

	return u.publish(ctx, scope, file)
}

func (u *Upload) publish(ctx *Context, scope string, file UploadFile) (*web.Response, error) {
	if file.ExpiresAt.IsZero() {
		file.ExpiresAt = date.Now(ctx).Add(u.expiresAfter).Truncate(time.Second)
	}
	if !file.ExpiresAt.After(date.Now(ctx)) {
		return localization.Abort(ctx, http.StatusNotFound), nil
	}
	reference, err := u.seal(ctx, scope, "tmp:", uploadToken{Key: file.Path, Size: file.Size, MIMEType: file.MIMEType, Expires: file.ExpiresAt.Unix()})
	if err != nil {
		return nil, err
	}
	file.Reference = reference
	file, err = u.links(ctx, file)
	if err != nil {
		return nil, err
	}

	return web.Created(file), nil
}

func invalidUploadBody(ctx context.Context, err error) *web.Response {
	if web.StatusOf(err) == http.StatusRequestEntityTooLarge {
		return localization.Abort(ctx, http.StatusRequestEntityTooLarge)
	}

	return localization.Abort(ctx, http.StatusUnprocessableEntity)
}

func (u *Upload) scope(ctx *Context) (string, error) {
	var scope string
	if u.authorize == nil {
		if user := auth.ID(ctx.Request()); user != "" {
			scope = "user:" + user
		}
	} else {
		var err error
		if scope, err = u.authorize(ctx.Clone()); err != nil {
			return "", err
		}
	}
	if strings.TrimSpace(scope) == "" {
		return "", web.Errorf(http.StatusForbidden, "%s", localization.Get(ctx, "filament-forms::uploads.errors.access_denied"))
	}

	return scope, nil
}

func (u *Upload) acceptedMIME(ctx *Context, contents []byte) (string, error) {
	if int64(len(contents)) < u.minBytes() || int64(len(contents)) > u.maxBytes() {
		return "", nil
	}

	// Use the same detector as `web.Upload.ContentType`, not storage metadata.
	mimeType, _, _ := strings.Cut(mimetype.Detect(contents).String(), ";")
	if !slices.Contains(u.accepted, mimeType) {
		return "", nil
	}
	if u.accept != nil {
		// A callback must not change the bytes we detected and will write.
		accepted, err := u.accept(ctx.Clone(), slices.Clone(contents), mimeType)
		if err != nil || !accepted {
			return "", err
		}
	}

	return mimeType, nil
}

type uploadToken struct {
	Binding    string
	Key        string
	Size       int64
	Expires    int64
	MIMEType   string
	UploadID   string
	ChunkBytes int64
}

// Authenticate the purpose too: changing `stage:` to `tmp:` must never turn
// an unverified object into a usable file reference.
func (u *Upload) binding(ctx *Context, scope, purpose string) string {
	disk, _ := config.From(ctx).Filesystems.Disks[u.temporaryDisk].(config.S3Disk)
	memo := memoOf(ctx)
	form := strings.Join(ctx.where.tree.rootKeys, ".")
	identity := fmt.Appendf(nil, "filament:%q:%q:%q:%q:%q:%q:%q:%q:%q:%q", purpose, memo.panel.id, memo.page.slug, form, ctx.where.key, u.name, scope, u.temporaryDisk, disk.Bucket, disk.Endpoint)
	if memo.page.resource != nil {
		identity = fmt.Appendf(identity, ":%q", memo.request.PathValue("record"))
		if parents := routeParents(memo.request); len(parents) > 0 {
			identity = fmt.Appendf(identity, ":%q", fmt.Sprint(parents))
		}
	}
	if tenant, ok := ctx.Value(tenantKey{}).(*identifiedTenant); ok {
		identity = fmt.Appendf(identity, ":%q", tenant.signature)
	}

	return fmt.Sprintf("%x", sha256.Sum256(identity))
}

func (u *Upload) seal(ctx *Context, scope, purpose string, token uploadToken) (string, error) {
	token.Binding = u.binding(ctx, scope, purpose)
	sealed, err := crypt.Encrypt(ctx, token)
	if err != nil {
		return "", err
	}

	return purpose + sealed, nil
}

func (u *Upload) open(ctx *Context, scope, purpose, value string) (uploadToken, bool) {
	sealed, ok := strings.CutPrefix(value, purpose)
	if !ok {
		return uploadToken{}, false
	}
	token, err := crypt.Decrypt[uploadToken](ctx, sealed)

	return token, err == nil && token.Binding == u.binding(ctx, scope, purpose) && token.Expires > date.Now(ctx).Unix() &&
		token.Size >= u.minBytes() && token.Size <= u.maxBytes()
}

func (b BoundUpload) resolve(reference string, temporaryOnly, needsContents bool) (UploadFile, []byte, error) {
	file, err := b.locate(reference, temporaryOnly)
	if err != nil {
		return UploadFile{}, nil, err
	}
	contents, err := b.policy.inspect(b.ctx, &file, needsContents, nil)
	if err != nil {
		return UploadFile{}, nil, err
	}

	return file, contents, nil
}

func (b BoundUpload) locate(reference string, temporaryOnly bool) (UploadFile, error) {
	u, ctx := b.policy, b.ctx
	scope, err := u.scope(ctx)
	if err != nil {
		return UploadFile{}, err
	}
	if strings.TrimSpace(reference) == "" {
		return UploadFile{}, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-forms::uploads.errors.reference_required"))
	}

	unavailable := web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament-forms::components.file_upload.errors.unavailable"))
	if strings.HasPrefix(reference, "tmp:") {
		if memoOf(ctx).page == nil {
			return UploadFile{}, unavailable
		}
		token, ok := u.open(ctx, scope, "tmp:", reference)
		if !ok || !slices.Contains(u.accepted, token.MIMEType) {
			return UploadFile{}, unavailable
		}

		return UploadFile{
			Reference: reference, Disk: storage.Use(u.temporaryDisk), ExpiresAt: time.Unix(token.Expires, 0),
			MIMEType: token.MIMEType, Path: token.Key, Size: token.Size,
		}, nil
	}
	if temporaryOnly || strings.HasPrefix(reference, "stage:") {
		return UploadFile{}, unavailable
	}
	filled, err := b.filled(reference)
	if err != nil {
		return UploadFile{}, err
	}
	savesIDs := false
	if filled != nil {
		if savesIDs, err = b.savesFileIDs(); err != nil {
			return UploadFile{}, err
		}
	}

	// A filled value is a disk path, unless the field saves files itself and stores their IDs.
	var name string
	if filled != nil && !savesIDs {
		name, ctx = reference, filled
	} else {
		if u.resolveExisting == nil {
			return UploadFile{}, unavailable
		}
		called := ctx.Clone()
		called.uploadScope = scope
		if name, err = u.resolveExisting(called, reference); err != nil {
			return UploadFile{}, err
		}
	}
	if !permanentPath(name) {
		return UploadFile{}, unavailable
	}
	disk, err := u.permanentDisk(ctx)
	if err != nil {
		return UploadFile{}, err
	}

	return UploadFile{Reference: reference, Disk: disk, Path: name}, nil
}

// filled returns the context of the value the server filled the field with,
// when it holds reference, or nil. Items match in any order, as only the
// field's own filled values can move between them.
func (b BoundUpload) filled(reference string) (*Context, error) {
	// Even a server-filled document can contain IDs supplied by an untrusted author.
	if b.policy.canAttach != nil {
		return nil, nil
	}
	entry := &b.tree.entries[b.index]
	if fill := memoOf(b.ctx).filler(strings.Join(b.tree.rootKeys, ".")); fill != nil {
		state, err := fill()
		if err != nil {
			return nil, err
		}

		segments := strings.Split(entry.path, ".")
		for parent := entry.parent; parent >= 0; parent = b.tree.entries[parent].parent {
			if item := &b.tree.entries[parent]; item.item != "" {
				segments[strings.Count(item.path, ".")] = "*"
			}
		}
		if found, ok := filledPath(state.values(), segments, nil, reference); ok {
			here := at(b.ctx, b.ctx.where, copyState(state))
			here.where.container = found[:len(entry.container)]
			here.where.path = strings.Join(found, ".")

			return here, nil
		}
	}

	// A constant default is the same in every item, so the current one holds it.
	if entry.field != nil {
		settings := entry.field.base()
		value, fixed := settings.fieldDefault.Value()
		if settings.hasDefault && fixed && settings.fillUsing == nil && slices.Contains(fileReferences(value), reference) {
			return b.ctx, nil
		}
	}

	return nil, nil
}

// filledPath returns the first path that segments, with `*` for each item
// key, match in value, where reference is filled, trying items in order and
// object keys sorted, so the same values always give the same path.
func filledPath(value any, segments, path []string, reference string) ([]string, bool) {
	if len(path) == len(segments) {
		return path, slices.Contains(fileReferences(value), reference)
	}

	segment := segments[len(path)]
	switch value := value.(type) {
	case map[string]any:
		keys := []string{segment}
		if segment == "*" {
			keys = slices.Sorted(maps.Keys(value))
		}
		for _, key := range keys {
			if inner, exists := value[key]; exists {
				if found, ok := filledPath(inner, segments, with(path, key), reference); ok {
					return found, true
				}
			}
		}
	case Items:
		for _, item := range value {
			if segment == "*" || item.Key == segment {
				if found, ok := filledPath(item.Values, segments, with(path, item.Key), reference); ok {
					return found, true
				}
			}
		}
	}

	return nil, false
}

// fileReferences returns the references in a file value: one, a list, or
// objects holding a `reference` and a `name`.
func fileReferences(value any) []string {
	var files []any
	switch value := value.(type) {
	case []any:
		files = value
	case []string:
		return value
	default:
		files = []any{value}
	}

	references := make([]string, 0, len(files))
	for _, file := range files {
		if named, ok := file.(map[string]any); ok {
			file = named["reference"]
		}
		if reference, ok := file.(string); ok {
			references = append(references, reference)
		}
	}

	return references
}

func (b BoundUpload) savesFileIDs() (bool, error) {
	field, ok := b.tree.entries[b.index].component.(uploadStorage)
	if !ok {
		return false, nil
	}
	_, _, save, err := field.FileStorage(b.ctx.Clone())

	return save != nil, err
}

func (u *Upload) inspect(ctx *Context, file *UploadFile, needsContents bool, snapshot *os.File) ([]byte, error) {
	unavailable := web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament-forms::components.file_upload.errors.unavailable"))
	stream, err := file.Disk.ReadStream(ctx, file.Path)
	if errors.Is(err, fs.ErrNotExist) {
		return nil, unavailable
	}
	if err != nil {
		return nil, &web.Error{Status: http.StatusInternalServerError, Err: err}
	}
	defer func() {
		if err := stream.Close(); err != nil {
			ctx.Request().Report(err)
		}
	}()

	rejected := unavailable
	if file.Reference == "" {
		rejected = web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-forms::uploads.errors.rejected"))
		// A retry after S3 consumed the upload ID must not renew the reference.
		if !stream.LastModified.IsZero() {
			file.ExpiresAt = stream.LastModified.Add(u.expiresAfter).Truncate(time.Second)
		}
		if !file.ExpiresAt.After(date.Now(ctx)) {
			return nil, unavailable
		}
	}
	limit := file.Size
	if limit == 0 {
		limit = u.maxBytes()
	}
	if stream.Size > limit {
		return nil, rejected
	}
	reader := &io.LimitedReader{R: stream, N: limit + 1}
	var contents []byte
	var mimeType string
	if needsContents || u.accept != nil {
		contents, err = io.ReadAll(reader)
		if err != nil {
			return nil, err
		}
		if file.Size != 0 && int64(len(contents)) != file.Size {
			return nil, rejected
		}
		file.Size = int64(len(contents))
		mimeType, err = u.acceptedMIME(ctx, contents)
		if err != nil {
			return nil, err
		}
	} else {
		// Detection only consumes a prefix. Count the remaining bytes too,
		// even when storage doesn't send a `Content-Length`.
		if snapshot != nil {
			reader.R = io.TeeReader(stream, snapshot)
		}
		detected, err := mimetype.DetectReader(reader)
		if err != nil {
			return nil, err
		}
		if _, err := io.Copy(io.Discard, reader); err != nil {
			return nil, err
		}
		size := limit + 1 - reader.N
		mimeType, _, _ = strings.Cut(detected.String(), ";")
		if size < u.minBytes() || size > u.maxBytes() || (file.Size != 0 && size != file.Size) || !slices.Contains(u.accepted, mimeType) {
			return nil, rejected
		}
		file.Size = size
	}
	if mimeType == "" || file.MIMEType != "" && file.MIMEType != mimeType {
		return nil, rejected
	}
	file.MIMEType = mimeType

	return contents, nil
}

func (u *Upload) links(ctx *Context, file UploadFile) (UploadFile, error) {
	for _, link := range []struct {
		resolve func(*Context, UploadFile) (string, error)
		url     *string
	}{
		{u.previewURL, &file.PreviewURL},
		{u.openURL, &file.OpenURL},
		{u.thumbnailURL, &file.ThumbnailURL},
		{u.downloadURL, &file.DownloadURL},
	} {
		if link.resolve == nil {
			continue
		}
		url, err := link.resolve(ctx.Clone(), file)
		if err != nil {
			return UploadFile{}, err
		}
		if !blankUploadURL.MatchString(url) {
			*link.url = url
		}
	}

	return file, nil
}
