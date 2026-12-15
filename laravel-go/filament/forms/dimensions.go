package forms

import (
	"context"

	"go.laravel.com/validation"
)

// Dimensions limits an image's size in pixels, inclusively, in its stored
// orientation. Pass it to a [FileUpload]'s Rules, which checks each file
// with it and fails with the "dimensions" validation message. It passes on
// any other field.
type Dimensions struct {
	minWidth, maxWidth, minHeight, maxHeight int
}

var _ validation.Rule = (*Dimensions)(nil)

// NewDimensions returns a rule without limits.
func NewDimensions() *Dimensions {
	return &Dimensions{}
}

// MinWidth requires at least this many pixels wide.
func (d *Dimensions) MinWidth(pixels int) *Dimensions {
	d.minWidth = pixels

	return d
}

// MaxWidth requires at most this many pixels wide.
func (d *Dimensions) MaxWidth(pixels int) *Dimensions {
	d.maxWidth = pixels

	return d
}

// MinHeight requires at least this many pixels high.
func (d *Dimensions) MinHeight(pixels int) *Dimensions {
	d.minHeight = pixels

	return d
}

// MaxHeight requires at most this many pixels high.
func (d *Dimensions) MaxHeight(pixels int) *Dimensions {
	d.maxHeight = pixels

	return d
}

// Validate passes: only a FileUpload can read the image its value refers to.
func (d *Dimensions) Validate(context.Context, validation.Field) error { return nil }

// Problems reports negative limits and a minimum above its maximum. The
// panel's startup check reports them for a field's fixed Rules, and a
// FileUpload rejects them in rules a callback returns.
func (d *Dimensions) Problems() []string {
	var problems []string
	if d.minWidth < 0 || d.maxWidth < 0 || d.minHeight < 0 || d.maxHeight < 0 {
		problems = append(problems, "Dimensions must not be negative")
	}
	if d.maxWidth > 0 && d.minWidth > d.maxWidth || d.maxHeight > 0 && d.minHeight > d.maxHeight {
		problems = append(problems, "Dimensions cannot have a minimum above its maximum")
	}

	return problems
}

func (d *Dimensions) allows(width, height int) bool {
	return width >= d.minWidth && (d.maxWidth == 0 || width <= d.maxWidth) &&
		height >= d.minHeight && (d.maxHeight == 0 || height <= d.maxHeight)
}
