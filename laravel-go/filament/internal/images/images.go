// Package images shares the image settings and storage access of components
// that display stored images, such as image entries and image columns.
package images

import (
	"encoding/json"
	"fmt"
	"reflect"
	"regexp"
	"strings"
	"time"

	"go.laravel.com/config"
	"go.laravel.com/date"
	"go.laravel.com/storage"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

var passesThrough = regexp.MustCompile(`(?i)\A(?:https?://|data:image/)`)

// Settings are the image settings of the component owner. Callbacks for
// one image, such as Alt, read it as [filament.Context.EntryState] in an
// entry, or [filament.Context.ColumnState] in a column.
type Settings[Self any] struct {
	owner Self

	disk                        filament.Prop[string]
	visibility                  filament.Prop[filament.Visibility]
	checkFileExistence          filament.Prop[bool]
	imageWidth                  any
	imageHeight                 any
	circular                    filament.Prop[bool]
	square                      filament.Prop[bool]
	stacked                     filament.Prop[bool]
	alt                         filament.Prop[string]
	defaultImageURL             filament.Prop[string]
	limit                       *filament.Prop[int]
	limitedRemainingText        filament.Prop[bool]
	limitedRemainingTextTooltip filament.Prop[string]
	extraImgAttributes          []filament.Prop[map[string]string]
}

// Display is how a component shows each image.
type Display struct {
	// At returns the context of one image, or of the empty state for nil.
	At func(state any) *filament.Context
	// ItemProps returns the component's own props of one image, such as its
	// tooltip and link.
	ItemProps func(ctx *filament.Context) (map[string]any, error)
	// CanSign reports whether the current user may see the private stored
	// file reference, so it can be signed. A signed URL alone grants no access.
	CanSign func(ctx *filament.Context, reference string) (bool, error)
}

// New returns the settings of owner, reading images from the "local" disk.
func New[Self any](owner Self) Settings[Self] {
	return Settings[Self]{
		owner:              owner,
		disk:               filament.NewProp[string]("local"),
		checkFileExistence: filament.NewProp[bool](true),
	}
}

// Disk selects the disk that stores the images, by default "local".
func (s *Settings[Self]) Disk[V string | func(ctx *filament.Context) (string, error)](name V) Self {
	s.disk = filament.NewProp[string](name)

	return s.owner
}

// Visibility chooses permanent URLs for [filament.VisibilityPublic] or
// temporary URLs for [filament.VisibilityPrivate]. It doesn't change the disk.
// By default, images on the "public" disk are public and others are private.
func (s *Settings[Self]) Visibility[V filament.Visibility | func(ctx *filament.Context) (filament.Visibility, error)](visibility V) Self {
	s.visibility = filament.NewProp[filament.Visibility](visibility)

	return s.owner
}

// CheckFileExistence sets whether a stored image is checked before it's shown,
// true by default, so a missing file shows the default image.
func (s *Settings[Self]) CheckFileExistence[V bool | func(ctx *filament.Context) (bool, error)](check V) Self {
	s.checkFileExistence = filament.NewProp[bool](check)

	return s.owner
}

// ImageWidth sets the width in pixels or CSS units, a callback, or an
// expression. A callback's empty text restores the automatic width.
func (s *Settings[Self]) ImageWidth[V schemas.ImageDimension](width V) Self {
	s.imageWidth = dimension(width)

	return s.owner
}

// ImageHeight sets the height in pixels or CSS units, a callback, or an
// expression. A callback's empty text restores the default height.
func (s *Settings[Self]) ImageHeight[V schemas.ImageDimension](height V) Self {
	s.imageHeight = dimension(height)

	return s.owner
}

// ImageSize replaces both dimensions with the same setting.
func (s *Settings[Self]) ImageSize[V schemas.ImageDimension](size V) Self {
	s.imageWidth, s.imageHeight = dimension(size), dimension(size)

	return s.owner
}

// Circular sets whether the images are fully rounded.
func (s *Settings[Self]) Circular[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](circular V) Self {
	s.circular = filament.NewProp[bool](circular)

	return s.owner
}

// Square sets whether the images have a 1:1 aspect ratio.
func (s *Settings[Self]) Square[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](square V) Self {
	s.square = filament.NewProp[bool](square)

	return s.owner
}

// Stacked sets whether the images overlap.
func (s *Settings[Self]) Stacked[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](stacked V) Self {
	s.stacked = filament.NewProp[bool](stacked)

	return s.owner
}

// Alt sets the alternative text of each image. Without it, images are
// decorative.
func (s *Settings[Self]) Alt[V string | func(ctx *filament.Context) (string, error)](alt V) Self {
	s.alt = filament.NewProp[string](alt)

	return s.owner
}

// DefaultImageURL sets the image shown for an empty state, and for each image
// whose file is missing or can't be signed.
func (s *Settings[Self]) DefaultImageURL[V string | func(ctx *filament.Context) (string, error)](url V) Self {
	s.defaultImageURL = filament.NewProp[string](url)

	return s.owner
}

// Limit sets the most images shown. Hidden images are never resolved.
func (s *Settings[Self]) Limit[V int | func(ctx *filament.Context) (int, error)](limit V) Self {
	s.limit = new(filament.NewProp[int](limit))

	return s.owner
}

// LimitedRemainingText sets whether the count of images the limit hides is shown.
func (s *Settings[Self]) LimitedRemainingText[V bool | func(ctx *filament.Context) (bool, error)](show V) Self {
	s.limitedRemainingText = filament.NewProp[bool](show)

	return s.owner
}

// LimitedRemainingTextTooltip sets the tooltip of the count of hidden images.
// A callback reads every image as [filament.Context.EntryState] in an entry,
// or [filament.Context.ColumnState] in a column.
func (s *Settings[Self]) LimitedRemainingTextTooltip[V string | func(ctx *filament.Context) (string, error)](tooltip V) Self {
	s.limitedRemainingTextTooltip = filament.NewProp[string](tooltip)

	return s.owner
}

// ExtraImgAttributes sets HTML attributes for each <img>, replacing those set
// before. The browser ignores event handlers and the attributes the image sets
// itself. An empty value adds an attribute without a value.
func (s *Settings[Self]) ExtraImgAttributes[V map[string]string | func(ctx *filament.Context) (map[string]string, error)](attributes V) Self {
	s.extraImgAttributes = []filament.Prop[map[string]string]{filament.NewProp[map[string]string](attributes)}

	return s.owner
}

// MergeExtraImgAttributes adds HTML attributes for each <img> to those set
// before. A later class joins an earlier one, and other names replace earlier
// values.
func (s *Settings[Self]) MergeExtraImgAttributes[V map[string]string | func(ctx *filament.Context) (map[string]string, error)](attributes V) Self {
	s.extraImgAttributes = append(s.extraImgAttributes, filament.NewProp[map[string]string](attributes))

	return s.owner
}

// Normalize returns the path or URL of each image in state, a string or a
// list, skipping blank ones, or nil without any.
func Normalize(state any) ([]string, error) {
	list := reflect.Indirect(reflect.ValueOf(state))
	// A model's db.JSON column holds its value in V.
	if list.IsValid() && wire.JSONColumn(list.Type()) {
		list = reflect.Indirect(list.FieldByName("V"))
	}
	if !list.IsValid() {
		return nil, nil
	}
	if list.Kind() != reflect.Slice && list.Kind() != reflect.Array {
		list = reflect.ValueOf([]any{list.Interface()})
	}

	var images []string
	for index := range list.Len() {
		item := list.Index(index)
		for (item.Kind() == reflect.Interface || item.Kind() == reflect.Pointer) && !item.IsNil() {
			item = item.Elem()
		}
		switch item.Kind() {
		case reflect.Interface, reflect.Pointer:
		case reflect.String:
			if item.Type() == reflect.TypeFor[json.Number]() {
				return nil, fmt.Errorf("filament: an image must be a path or URL string, got %s", item.Type())
			}
			if image := item.String(); strings.TrimSpace(image) != "" {
				images = append(images, image)
			}
		default:
			return nil, fmt.Errorf("filament: an image must be a path or URL string, got %s", item.Type())
		}
	}

	return images, nil
}

// Props resolves the images up to the limit, in ctx, whose entry or column
// state is every image.
func Props[Self any](ctx *filament.Context, settings *Settings[Self], images []string, display Display) (map[string]any, error) {
	props := map[string]any{
		"imageWidth": settings.imageWidth, "imageHeight": settings.imageHeight,
		"circular": settings.circular, "square": settings.square, "stacked": settings.stacked,
	}

	if len(images) == 0 {
		empty := display.At(nil)
		url, err := settings.defaultImage(empty)
		if err != nil || url == "" {
			props["items"] = []map[string]any{}

			return props, err
		}
		item, err := settings.item(empty, url, display)
		props["items"] = []map[string]any{item}

		return props, err
	}

	shown := images
	if settings.limit != nil {
		limit, err := settings.limit.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if limit < 1 {
			return nil, fmt.Errorf("filament: an image limit must be a positive integer, got %d", limit)
		}
		shown = images[:min(limit, len(images))]
	}

	items := []map[string]any{}
	for _, image := range shown {
		here := display.At(image)
		url, err := settings.url(here, image, display)
		if err == nil && url == "" {
			url, err = settings.defaultImage(here)
		}
		if err != nil {
			return nil, err
		}
		if url == "" {
			continue
		}
		item, err := settings.item(here, url, display)
		if err != nil {
			return nil, err
		}
		items = append(items, item)
	}
	props["items"] = items

	if remaining := len(images) - len(shown); remaining > 0 {
		show, err := settings.limitedRemainingText.Resolve(ctx)
		if err != nil || !show {
			return props, err
		}
		tooltip, err := settings.limitedRemainingTextTooltip.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		props["limitedRemainingCount"], props["limitedRemainingTextTooltip"] = remaining, wire.TextOrNull(tooltip)
	}

	return props, nil
}

// url returns the URL that displays image, or "" when it can't be shown.
func (s *Settings[Self]) url(ctx *filament.Context, image string, display Display) (string, error) {
	if passesThrough.MatchString(image) {
		return image, nil
	}

	name, err := s.disk.Resolve(ctx)
	if err != nil {
		return "", err
	}
	if config.From(ctx).Filesystems.Disks[name] == nil {
		return "", fmt.Errorf("filament: the image disk %q isn't in config.Filesystems.Disks", name)
	}
	visibility, err := s.visibility.Resolve(ctx)
	if err != nil {
		return "", err
	}
	switch visibility {
	case "":
		visibility = filament.VisibilityPrivate
		if name == "public" {
			visibility = filament.VisibilityPublic
		}
	case filament.VisibilityPublic, filament.VisibilityPrivate:
	default:
		return "", fmt.Errorf("filament: an image visibility must be %q or %q, got %q", filament.VisibilityPublic, filament.VisibilityPrivate, visibility)
	}
	private := visibility == filament.VisibilityPrivate
	if private {
		if allowed, err := display.CanSign(ctx, image); err != nil || !allowed {
			return "", err
		}
	}
	check, err := s.checkFileExistence.Resolve(ctx)
	if err != nil {
		return "", err
	}

	// Any storage error, such as a disk that can't sign, hides the image
	// rather than falling back to a permanent URL for a private file.
	disk := storage.Use(name)
	if check {
		if exists, err := disk.Exists(ctx, image); err != nil || !exists {
			return "", nil
		}
	}
	var url string
	if private {
		now := date.Now(ctx)
		later := now.Add(30 * time.Minute)
		end := time.Date(later.Year(), later.Month(), later.Day(), later.Hour(), 59, 59, 0, later.Location())
		url, err = disk.TemporaryURL(ctx, image, end.Sub(now))
	} else {
		url, err = disk.URL(ctx, image)
	}
	if err != nil || strings.TrimSpace(url) == "" {
		return "", nil
	}

	return url, nil
}

func (s *Settings[Self]) defaultImage(ctx *filament.Context) (string, error) {
	url, err := s.defaultImageURL.Resolve(ctx)
	if err != nil || strings.TrimSpace(url) == "" {
		return "", err
	}

	return url, nil
}

func (s *Settings[Self]) item(ctx *filament.Context, url string, display Display) (map[string]any, error) {
	alt, err := s.alt.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	item, err := display.ItemProps(ctx)
	if err != nil {
		return nil, err
	}
	item["src"], item["alt"] = url, alt

	attributes, err := fields.ResolveAttributes(ctx, s.extraImgAttributes)
	if err != nil {
		return nil, err
	}
	if len(attributes) > 0 {
		item["extraImgAttributes"] = attributes
	}

	return item, nil
}

func dimension[V schemas.ImageDimension](value V) any {
	switch any(value).(type) {
	case int, func(*filament.Context) (int, error), filament.Expression[int]:
		return filament.NewProp[int](value)
	}

	return filament.MapProp(filament.NewProp[string](value), func(text string) any { return wire.TextOrNull(text) })
}
