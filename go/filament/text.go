package filament

// Text shows a paragraph of text.
type Text struct {
	content prop[string]
}

// NewText returns text with this content.
func NewText(content string) *Text {
	return &Text{content: fixed(content)}
}

// WithContentUsing works out the content from ctx each time the text
// renders, such as a summary of the form's state.
func (t *Text) WithContentUsing(content func(ctx *Context) (string, error)) *Text {
	t.content = using(content)

	return t
}

// textProps are the props of text.
type textProps struct {
	Content string `json:"content"`
}

// Node returns the text with its fixed content.
func (t *Text) Node() Node {
	return Node{Type: "text", Props: textProps{t.content.value}}
}

// Render returns the text as the frontend receives it for the request and
// the form's state in ctx.
func (t *Text) Render(ctx *Context) (Node, error) {
	content, err := t.content.resolve(ctx, ctx.State)
	if err != nil {
		return Node{}, err
	}

	return Node{Type: "text", Props: textProps{content}}, nil
}
