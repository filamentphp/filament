package filament

// Text shows a paragraph of text.
type Text struct {
	content string
}

// NewText returns text with this content.
func NewText(content string) *Text {
	return &Text{content: content}
}

// Node returns the text as the frontend receives it.
func (t *Text) Node() Node {
	return Node{
		Type: "text",
		Props: struct {
			Content string `json:"content"`
		}{t.content},
	}
}
