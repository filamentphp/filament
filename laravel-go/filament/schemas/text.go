package schemas

import "github.com/filamentphp/filament-laravel-go"

// Text shows a paragraph of text.
type Text = filament.Text

// NewText returns text with the given [Text.Content].
func NewText[V filament.TextContent](content V) *Text { return filament.NewText(content) }
