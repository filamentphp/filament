package forms

import "github.com/filamentphp/filament-laravel-go"

// Affixes holds the text and icons shown before and after a field's input.
type Affixes[Self any] = filament.Affixes[Self]

// NewAffixes returns affixes whose setters return self.
func NewAffixes[Self any](self Self) Affixes[Self] { return filament.NewAffixes(self) }
