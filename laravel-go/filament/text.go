package filament

// Text shows a paragraph of text. It embeds [ComponentBase] for its key and
// whether it's hidden or disabled.
type Text struct {
	ComponentBase[*Text]

	content Prop[string]
}

// NewText returns text with this content.
func NewText(content string) *Text {
	text := &Text{content: fixed(content)}
	text.ComponentBase = NewComponentBase(text)

	return text
}

// Content sets the content: a string, a callback that works it out from
// ctx each time the text renders, such as a summary of the form's state, or
// an [Expression] the browser follows as the user changes the form.
func (t *Text) Content[V string | func(ctx *Context) (string, error) | Expression[string]](content V) *Text {
	t.content = NewProp[string](content)

	return t
}

// Node returns the text's type.
func (t *Text) Node() Node {
	return Node{Type: "text"}
}

// Render returns the text with its content for the request and the form's
// state in ctx.
func (t *Text) Render(*Context) (Node, error) {
	return Node{Type: "text", Props: map[string]any{"content": t.content}}, nil
}

// Check the public base's settings before traversal, since text renders no children.
func (t *Text) componentBase() *componentSettings {
	children, fixed := t.schema.Value()
	if !fixed || len(children.children()) > 0 {
		panic("filament: text cannot contain a schema")
	}

	return &t.componentSettings
}
