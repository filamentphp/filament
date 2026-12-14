package forms

import (
	"bytes"
	"cmp"
	"image"
	_ "image/jpeg"
	_ "image/png"
	"math"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
	_ "golang.org/x/image/webp"
)

// FileUploadImage configures JPEG, PNG and opt-in WebP processing. Zero
// dimensions leave resizing off and use a 600 by 400 editor viewport. A zero
// aspect ratio leaves the crop free; otherwise give width divided by height.
// `ImportSVG` lets the editor convert a local SVG to PNG before upload.
// `CropOnly` prompts for a fixed ratio only on mismatch, without the editor.
// `ValidateOnly` uploads the original bytes without browser processing.
// `IgnoreExifOrientation` disables EXIF orientation during browser processing.
// On submission the server checks the image header, aspect ratio and inclusive
// pixel limits in stored orientation. Zero leaves a limit unset.
type FileUploadImage struct {
	IgnoreExifOrientation bool
	ValidateOnly          bool
	Editor                bool
	ImportSVG             bool
	CropOnly              bool
	Circle                bool
	AspectRatio           float64
	AspectRatioOptions    []float64
	MinWidth              int `json:"-"`
	MaxWidth              int `json:"-"`
	MinHeight             int `json:"-"`
	MaxHeight             int `json:"-"`
	ResizeWidth           int
	ResizeHeight          int
	ResizeMode            string
	Upscale               bool
	ViewportWidth         int
	ViewportHeight        int
	FillColor             string
}

func (i *FileUploadImage) problems() []string {
	var problems []string
	if i.ValidateOnly && (i.Editor || i.CropOnly || i.Circle || i.ImportSVG || i.ResizeWidth != 0 || i.ResizeHeight != 0 || i.FillColor != "") {
		problems = append(problems, "ValidateOnly cannot be combined with Editor, CropOnly, Circle, ImportSVG, ResizeWidth, ResizeHeight or FillColor")
	}
	if i.ImportSVG && !i.Editor {
		problems = append(problems, "ImportSVG requires Editor")
	}
	if i.CropOnly && (i.Editor || i.AspectRatio == 0) {
		problems = append(problems, "CropOnly requires a fixed AspectRatio without Editor")
	}
	if i.AspectRatio < 0 || math.IsNaN(i.AspectRatio) || math.IsInf(i.AspectRatio, 0) {
		problems = append(problems, "AspectRatio must be finite and positive or zero for a free crop")
	}
	if len(i.AspectRatioOptions) > 0 && !(i.Editor && !i.Circle || i.ValidateOnly && i.AspectRatio > 0) {
		problems = append(problems, "AspectRatioOptions requires Editor without Circle or ValidateOnly with a fixed AspectRatio")
	}
	for _, ratio := range i.AspectRatioOptions {
		if ratio <= 0 || math.IsNaN(ratio) || math.IsInf(ratio, 0) {
			problems = append(problems, "AspectRatioOptions must contain only finite positive ratios")

			break
		}
	}
	if i.Circle && i.AspectRatio != 1 {
		problems = append(problems, "Circle requires an AspectRatio of 1")
	}
	if i.MinWidth < 0 || i.MaxWidth < 0 || i.MaxWidth > 0 && i.MinWidth > i.MaxWidth {
		problems = append(problems, "MinWidth and MaxWidth must be nonnegative and MinWidth cannot exceed a set MaxWidth")
	}
	if i.MinHeight < 0 || i.MaxHeight < 0 || i.MaxHeight > 0 && i.MinHeight > i.MaxHeight {
		problems = append(problems, "MinHeight and MaxHeight must be nonnegative and MinHeight cannot exceed a set MaxHeight")
	}
	if i.ResizeWidth < 0 || i.ResizeHeight < 0 || i.ViewportWidth < 0 || i.ViewportHeight < 0 {
		problems = append(problems, "image dimensions must be positive or zero for the default")
	}
	switch i.ResizeMode {
	case "", "contain", "cover", "force":
	default:
		problems = append(problems, "ResizeMode must be contain, cover or force")
	}

	return problems
}

func (i *FileUploadImage) props() any {
	if i == nil {
		return nil
	}
	var ratio any
	if i.AspectRatio != 0 {
		ratio = i.AspectRatio
	}

	return map[string]any{
		"orientFromExif": !i.IgnoreExifOrientation,
		"validateOnly":   i.ValidateOnly,
		"editor":         i.Editor, "importSvg": i.ImportSVG, "cropOnly": i.CropOnly,
		"circle": i.Circle, "aspectRatio": ratio,
		"aspectRatioOptions": append([]float64{}, i.AspectRatioOptions...),
		"resizeWidth":        positiveOrNull(i.ResizeWidth), "resizeHeight": positiveOrNull(i.ResizeHeight),
		"resizeMode": cmp.Or(i.ResizeMode, "contain"), "upscale": i.Upscale,
		"viewportWidth": cmp.Or(i.ViewportWidth, 600), "viewportHeight": cmp.Or(i.ViewportHeight, 400),
		"fillColor": wire.TextOrNull(i.FillColor),
	}
}

func (i *FileUploadImage) accepts(mimeType string, contents []byte) bool {
	configuration, format, err := image.DecodeConfig(bytes.NewReader(contents))
	if err != nil || "image/"+format != mimeType || configuration.Width <= 0 || configuration.Height <= 0 {
		return false
	}
	if configuration.Width < i.MinWidth || i.MaxWidth > 0 && configuration.Width > i.MaxWidth ||
		configuration.Height < i.MinHeight || i.MaxHeight > 0 && configuration.Height > i.MaxHeight {
		return false
	}
	if i.AspectRatio == 0 {
		return true
	}

	// Allow half a pixel on the short edge, plus floating-point error.
	width, height := float64(configuration.Width), float64(configuration.Height)
	matches := func(ratio float64) bool {
		if ratio >= 1 {
			return math.Abs(height-width/ratio) <= 0.500001
		}

		return math.Abs(width-height*ratio) <= 0.500001
	}

	return matches(i.AspectRatio) || slices.ContainsFunc(i.AspectRatioOptions, matches)
}
