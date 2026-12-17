// Package schemas provides layout and content components for any schema.
package schemas

import "github.com/filamentphp/filament-laravel-go"

// HeadingLevel is the semantic HTML heading element, independent of its appearance.
type HeadingLevel = filament.HeadingLevel

// Supported heading levels.
const (
	HeadingLevelH1 = filament.HeadingLevelH1
	HeadingLevelH2 = filament.HeadingLevelH2
	HeadingLevelH3 = filament.HeadingLevelH3
	HeadingLevelH4 = filament.HeadingLevelH4
	HeadingLevelH5 = filament.HeadingLevelH5
	HeadingLevelH6 = filament.HeadingLevelH6
)

// Section groups components under a heading.
type Section = filament.Section

// NewSection returns a section with this heading. An empty heading is left out.
func NewSection[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](heading V) *Section {
	return filament.NewSection(heading)
}
