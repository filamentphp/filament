package forms

import (
	"cmp"
	"errors"
	"html"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

var _ filament.UploadComponent = (*RichEditor)(nil)

// Upload overrides the shared policy for this editor only.
func (r *RichEditor) Upload(policy *filament.Upload) *RichEditor {
	if policy == nil {
		panic("filament: Upload takes a policy, not nil")
	}
	r.upload = policy

	return r
}

// WithoutUpload restores the shared upload policy.
func (r *RichEditor) WithoutUpload() *RichEditor {
	r.upload = nil

	return r
}

// UploadPolicy restricts the editor's policy to image attachments.
func (r *RichEditor) UploadPolicy() *filament.Upload {
	if policy := r.uploadPolicy(); policy != nil {
		return policy.ForAttachments(r.HasFileAttachments)
	}

	return nil
}

// SaveUploadedFileAttachmentUsing stores each new image after validation
// and returns the permanent ID to include in the submitted document.
func (r *RichEditor) SaveUploadedFileAttachmentUsing(save func(ctx *filament.Context, reference string) (string, error)) *RichEditor {
	if save == nil {
		panic("filament: SaveUploadedFileAttachmentUsing takes a callback, not nil")
	}
	r.saveAttachment = save

	return r
}

// WithoutSaveUploadedFileAttachmentUsing disables new uploads while keeping the policy for existing images.
func (r *RichEditor) WithoutSaveUploadedFileAttachmentUsing() *RichEditor {
	r.saveAttachment = nil

	return r
}

// FileAttachments overrides whether users can upload, paste or drop images.
// Existing images still require authorization through the upload policy.
func (r *RichEditor) FileAttachments[V bool | func(*filament.Context) (bool, error)](condition V) *RichEditor {
	r.fileAttachments = new(filament.NewProp[bool](condition))

	return r
}

// WithoutFileAttachments restores the toolbar's control over new uploads.
func (r *RichEditor) WithoutFileAttachments() *RichEditor {
	r.fileAttachments = nil

	return r
}

// HasFileAttachments reports whether new uploads are enabled for this editor.
func (r *RichEditor) HasFileAttachments(ctx *filament.Context) (bool, error) {
	if r.uploadPolicy() == nil || r.saveAttachment == nil || ctx != nil && len(ctx.AncestorDrafts()) != 0 {
		return false, nil
	}
	if r.fileAttachments != nil {
		return r.fileAttachments.Resolve(ctx)
	}

	return r.HasToolbarButton(ctx, "attachFiles")
}

// ResizableImages lets users change an image's width in the editor.
func (r *RichEditor) ResizableImages[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](condition V) *RichEditor {
	r.resizableImages = filament.NewProp[bool](condition)

	return r
}

// UploadingFileMessage sets the status shown while an image uploads.
func (r *RichEditor) UploadingFileMessage[V string | func(*filament.Context) (string, error) | filament.Expression[string]](message V) *RichEditor {
	r.uploadingFileMessage = new(filament.NewProp[string](message))

	return r
}

// WithoutUploadingFileMessage restores the translated progress message.
func (r *RichEditor) WithoutUploadingFileMessage() *RichEditor {
	r.uploadingFileMessage = nil

	return r
}

// ValidatesProtectedState rechecks even a document restored from the server.
func (r *RichEditor) ValidatesProtectedState() bool { return true }

// SaveFileAttachments replaces temporary references in the submitted copy only.
func (r *RichEditor) SaveFileAttachments(ctx *filament.Context, value any) (any, error) {
	if value == nil || r.saveAttachment == nil {
		return value, nil
	}
	stored := map[string]string{}
	store := func(id string) (string, error) {
		if replacement, saved := stored[id]; saved {
			return replacement, nil
		}
		replacement, err := ctx.CurrentUpload().StoreNewUsing(id, r.saveAttachment)
		if err != nil {
			return "", err
		}
		if !validImageID(replacement) {
			return "", errors.New("filament: SaveUploadedFileAttachmentUsing must return a valid attachment ID")
		}
		stored[id] = replacement

		return replacement, nil
	}
	switch document := value.(type) {
	case string:
		// Reimporting the HTML could lose deep images or change whitespace and plugin markup.
		var output strings.Builder
		for {
			before, after, found := strings.Cut(document, `<img data-id="tmp:`)
			if !found {
				break
			}
			token, rest, ok := strings.Cut(after, `"`)
			if !ok {
				break
			}
			replacement, err := store("tmp:" + html.UnescapeString(token))
			if err != nil {
				return nil, err
			}
			output.WriteString(before)
			output.WriteString(storedImagePrefix(replacement))
			document = rest
		}
		if len(stored) != 0 {
			output.WriteString(document)
			return output.String(), nil
		}
	case map[string]any:
		for id, attributes := range richNodesByID(document, "image") {
			if !strings.HasPrefix(id, "tmp:") {
				continue
			}
			replacement, err := store(id)
			if err != nil {
				return nil, err
			}
			attributes["id"] = replacement
		}
	}

	return value, nil
}

func (r *RichEditor) uploadPolicy() *filament.Upload {
	return cmp.Or(r.upload, r.content.upload)
}

func (r *RichEditor) attachmentProps(ctx *filament.Context, field filament.ResolvedField, content *RichContent, enabled bool) (map[string]any, error) {
	resizable, err := r.resizableImages.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	message := localization.Get(ctx, "filament-forms::components.rich_editor.uploading_file_message")
	if r.uploadingFileMessage != nil {
		message, err = r.uploadingFileMessage.Resolve(ctx)
		if err != nil {
			return nil, err
		}
	}
	transfer := r.UploadPolicy().TransferSettings()
	props := map[string]any{
		"enabled": enabled, "resizableImages": resizable, "uploadingFileMessage": message,
		"acceptedFileTypes": transfer.AcceptedFileTypes, "minSize": transfer.MinSize, "maxSize": transfer.MaxSize,
		"direct": transfer.Direct, "chunkSize": transfer.ChunkSize,
	}
	// Modal drafts have no metadata transport. Resolve their stored IDs here.
	if len(ctx.AncestorDrafts()) != 0 {
		document := content.Renderer(ctx.State.Get(field.StatePath())).storageDocument()
		previews, err := content.imagePreviews(ctx, document)
		if err != nil {
			return nil, err
		}
		if len(previews) != 0 {
			props["previews"] = previews
		}
	}

	return props, nil
}

func (r *RichEditor) validateAttachments(ctx *filament.Context, document map[string]any, field filament.ResolvedField) (string, error) {
	checked := map[string]bool{}
	var upload filament.BoundUpload
	for id := range richNodesByID(document, "image") {
		if checked[id] {
			continue
		}
		if len(checked) == 0 {
			upload = ctx.CurrentUpload()
		}
		_, _, err := upload.Inspect(id, false)
		if err != nil {
			if attachmentDenied(err) {
				return field.ValidationMessage("tampered", localization.Get(ctx, "filament-forms::validation.tampered_file_path")), nil
			}

			return "", err
		}
		checked[id] = true
	}

	return "", nil
}
