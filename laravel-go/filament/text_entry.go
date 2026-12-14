package filament

// TextEntry displays a labeled value as plain text without adding a form field.
type TextEntry struct {
	EntryBase[*TextEntry]
}

// NewTextEntry returns a text entry whose name supplies the default label and lookup path.
func NewTextEntry(name string) *TextEntry {
	entry := &TextEntry{}
	entry.EntryBase = NewEntryBase(entry, name)

	return entry
}

// Node returns the entry's type.
func (e *TextEntry) Node() Node { return Node{Type: "text-entry"} }

// Render returns the entry with its state and presentation settings.
func (e *TextEntry) Render(ctx *Context) (Node, error) {
	props, err := e.EntryProps(ctx)

	return Node{Type: "text-entry", Props: props}, err
}
