package infolists

import (
	"encoding/json"
	"maps"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/images"
	"github.com/filamentphp/filament-laravel-go/internal/uploads"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// ImageEntry displays a stored image, or a list of them, from their paths on
// a disk or their URLs.
type ImageEntry struct {
	filament.EntryBase[*ImageEntry]
	imageSettings

	wrap filament.Prop[bool]
}

type imageSettings = images.Settings[*ImageEntry]

var _ filament.EntryStateNormalizer = (*ImageEntry)(nil)

// NewImageEntry uses name as the lookup path and the source of the default label.
func NewImageEntry(name string) *ImageEntry {
	entry := &ImageEntry{wrap: filament.NewProp[bool](true)}
	entry.EntryBase = filament.NewEntryBase(entry, name)
	entry.imageSettings = images.New(entry)

	return entry
}

// NewImageEntryFromAttribute uses the attribute's name and label.
func NewImageEntryFromAttribute(attributeCase filament.HasAttribute) *ImageEntry {
	return filament.FromAttribute(attributeCase, NewImageEntry)
}

// Wrap sets whether the images wrap onto a new line, true by default.
func (e *ImageEntry) Wrap[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](wrap V) *ImageEntry {
	e.wrap = filament.NewProp[bool](wrap)

	return e
}

// Node returns the entry's type.
func (e *ImageEntry) Node() filament.Node { return filament.Node{Type: "image-entry"} }

// DisplaysStateInBrowser is false, since the server resolves each image's URL.
func (e *ImageEntry) DisplaysStateInBrowser() bool { return false }

// NormalizeEntryState returns the nonblank paths and URLs as a []string.
func (e *ImageEntry) NormalizeEntryState(ctx *filament.Context, state any) (any, error) {
	// The browser can send any value in a form's state, so only a string is an image.
	switch state.(type) {
	case bool, json.Number:
		if uploads.PreviewsFormField(ctx, e) {
			return nil, nil
		}
	}
	paths, err := images.Normalize(state)
	if err != nil || paths == nil {
		return nil, err
	}

	return paths, nil
}

// Render returns the entry with each image the server resolved.
func (e *ImageEntry) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := e.EntryProps(ctx)
	if err != nil {
		return filament.Node{}, err
	}

	state, _ := ctx.EntryState().([]string)
	resolved, err := images.Props(ctx, &e.imageSettings, state, images.Display{
		At: func(state any) *filament.Context { return e.EntryValueContext(ctx, state) },
		ItemProps: func(ctx *filament.Context) (map[string]any, error) {
			url, tooltip, err := e.EntryLink(ctx)

			return map[string]any{"tooltip": wire.TextOrNull(tooltip), "url": wire.TextOrNull(url)}, err
		},
		CanSign: func(ctx *filament.Context, reference string) (bool, error) {
			return uploads.CanSignEntryFile(ctx, e, reference)
		},
	})
	if err != nil {
		return filament.Node{}, err
	}
	maps.Copy(props, resolved)
	props["state"], props["tooltip"], props["wrap"] = nil, nil, e.wrap

	// Without an image, the placeholder takes the entry's link and empty tooltip.
	if len(resolved["items"].([]map[string]any)) > 0 {
		props["url"] = nil
		delete(props, "emptyTooltip")
	}

	return filament.Node{Type: "image-entry", Props: props}, nil
}
