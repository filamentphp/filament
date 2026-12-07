package filament

// Text shows a paragraph of text.
type Text struct {
	content prop[string]
}

// NewText returns text with this content.
func NewText(content string) *Text {
	return &Text{content: fixed(content)}
}

// Content sets the content: a string, a callback that works it out from
// ctx each time the text renders, such as a summary of the form's state, or
// an [Expr] the browser follows as the user changes the form.
func (t *Text) Content[V string | func(ctx *Context) (string, error) | Expr[string]](content V) *Text {
	t.content = setting[string](content)

	return t
}

// Node returns the text with its fixed content.
func (t *Text) Node() Node {
	return Node{Type: "text", Props: map[string]any{"content": t.content.value}}
}

// Render returns the text as the frontend receives it for the request and
// the form's state in ctx.
func (t *Text) Render(*Context) (Node, error) {
	return Node{Type: "text", Props: map[string]any{"content": Prop[string]{t.content}}}, nil
}
