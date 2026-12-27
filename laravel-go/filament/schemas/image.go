package schemas

import "github.com/filamentphp/filament-laravel-go"

// Image displays an image with alternative text.
type Image struct {
	filament.ComponentBase[*Image]

	url         filament.Prop[string]
	alt         filament.Prop[string]
	imageWidth  any
	imageHeight any
	alignment   filament.Prop[filament.Alignment]
	tooltip     *filament.Prop[string]
	circular    filament.Prop[bool]
}

// ImageDimension accepts integer pixels or a CSS length, a typed callback, or an expression.
type ImageDimension interface {
	int | string | func(ctx *filament.Context) (int, error) | func(ctx *filament.Context) (string, error) | filament.Expression[int] | filament.Expression[string]
}

// NewImage requires alternative text. An empty alt marks a decorative image.
func NewImage[URL string | func(ctx *filament.Context) (string, error) | filament.Expression[string], Alt string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](url URL, alt Alt) *Image {
	image := &Image{
		imageHeight: filament.NewProp[string]("8rem"),
		alignment:   filament.NewProp[filament.Alignment](filament.AlignmentStart),
	}
	image.ComponentBase = filament.NewLeafComponentBase(image, "image")

	return image.URL(url).Alt(alt)
}

// URL sets the image source: a string, a callback, or an expression.
func (i *Image) URL[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](url V) *Image {
	i.url = filament.NewProp[string](url)

	return i
}

// Alt sets alternative text. An empty string marks a decorative image.
func (i *Image) Alt[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](alt V) *Image {
	i.alt = filament.NewProp[string](alt)

	return i
}

// ImageWidth sets the width in pixels or CSS units, a callback, or an expression.
func (i *Image) ImageWidth[V ImageDimension](width V) *Image {
	i.imageWidth = imageDimensionProp(width)

	return i
}

// WithoutImageWidth restores the image's intrinsic width.
func (i *Image) WithoutImageWidth() *Image {
	i.imageWidth = nil

	return i
}

// ImageHeight sets the height in pixels or CSS units, a callback, or an expression.
func (i *Image) ImageHeight[V ImageDimension](height V) *Image {
	i.imageHeight = imageDimensionProp(height)

	return i
}

// WithoutImageHeight restores the default height of 8rem.
func (i *Image) WithoutImageHeight() *Image {
	i.imageHeight = filament.NewProp[string]("8rem")

	return i
}

// ImageSize replaces both dimensions with the same setting.
func (i *Image) ImageSize[V ImageDimension](size V) *Image {
	return i.ImageWidth(size).ImageHeight(size)
}

// Alignment sets the image's horizontal alignment: a value, a callback, or an expression.
func (i *Image) Alignment[V filament.Alignment | func(ctx *filament.Context) (filament.Alignment, error) | filament.Expression[filament.Alignment]](alignment V) *Image {
	i.alignment = filament.NewProp[filament.Alignment](alignment)

	return i
}

// AlignStart aligns the image to the start of the line.
func (i *Image) AlignStart() *Image { return i.Alignment(filament.AlignmentStart) }

// AlignCenter centers the image.
func (i *Image) AlignCenter() *Image { return i.Alignment(filament.AlignmentCenter) }

// AlignEnd aligns the image to the end of the line.
func (i *Image) AlignEnd() *Image { return i.Alignment(filament.AlignmentEnd) }

// AlignLeft aligns the image to the left regardless of text direction.
func (i *Image) AlignLeft() *Image { return i.Alignment(filament.AlignmentLeft) }

// AlignRight aligns the image to the right regardless of text direction.
func (i *Image) AlignRight() *Image { return i.Alignment(filament.AlignmentRight) }

// Tooltip sets supplementary text: a string, a callback, or an expression.
func (i *Image) Tooltip[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](tooltip V) *Image {
	i.tooltip = new(filament.NewProp[string](tooltip))

	return i
}

// WithoutTooltip removes the tooltip.
func (i *Image) WithoutTooltip() *Image {
	i.tooltip = nil

	return i
}

// Circular sets whether the image is circular. Defaults to false.
func (i *Image) Circular[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](circular V) *Image {
	i.circular = filament.NewProp[bool](circular)

	return i
}

// Node returns the image's type.
func (i *Image) Node() filament.Node { return filament.Node{Type: "image"} }

// Render returns settings for the shared prop resolver.
func (i *Image) Render(ctx *filament.Context) (filament.Node, error) {
	alignment, err := filament.AlignmentProp(ctx, i.alignment)
	if err != nil {
		return filament.Node{}, err
	}

	props := map[string]any{
		"url": i.url, "alt": i.alt, "imageWidth": i.imageWidth, "imageHeight": i.imageHeight,
		"alignment": alignment, "tooltip": nil, "circular": i.circular,
	}
	if i.tooltip != nil {
		props["tooltip"] = *i.tooltip
	}

	return filament.Node{Type: "image", Props: props}, nil
}

// LocalItemSupport allows browser-created repeater items without server callbacks.
func (i *Image) LocalItemSupport() filament.LocalItemSupport {
	if filament.HasCallbacks(i.url, i.alt, i.alignment, i.circular) || i.tooltip != nil && filament.HasCallbacks(*i.tooltip) {
		return filament.LocalItemSupport{}
	}
	for _, dimension := range []any{i.imageWidth, i.imageHeight} {
		switch setting := dimension.(type) {
		case filament.Prop[int]:
			if filament.HasCallbacks(setting) {
				return filament.LocalItemSupport{}
			}
		case filament.Prop[string]:
			if filament.HasCallbacks(setting) {
				return filament.LocalItemSupport{}
			}
		}
	}

	return filament.LocalItemSupport{Component: i}
}

func imageDimensionProp[V ImageDimension](dimension V) any {
	switch any(dimension).(type) {
	case int, func(*filament.Context) (int, error), filament.Expression[int]:
		return filament.NewProp[int](dimension)
	default:
		return filament.NewProp[string](dimension)
	}
}
