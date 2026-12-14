// Package infolists provides read-only entries for page and form schemas.
package infolists

import "github.com/filamentphp/filament-laravel-go"

// TextEntry displays a labeled value as plain text without adding a form field.
type TextEntry struct {
	filament.EntryBase[*TextEntry]
}

// NewTextEntry returns a text entry whose name supplies the default label and lookup path.
func NewTextEntry(name string) *TextEntry {
	entry := &TextEntry{}
	entry.EntryBase = filament.NewEntryBase(entry, name)

	return entry
}

// Node returns the entry's type.
func (e *TextEntry) Node() filament.Node { return filament.Node{Type: "text-entry"} }

// LocalItemSupport allows text and expressions the browser can resolve.
func (e *TextEntry) LocalItemSupport() filament.LocalItemSupport {
	if e.HasEntryCallbacks() {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{Component: e}
}

// Render returns the entry with its state and presentation settings.
func (e *TextEntry) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := e.EntryProps(ctx)

	return filament.Node{Type: "text-entry", Props: props}, err
}
