package filament

import (
	"encoding/json"
	"strings"

	"go.laravel.com/str"
	"golang.org/x/net/html"
	"golang.org/x/net/html/atom"
)

// HTMLString marks content as HTML for the browser to sanitize before rendering.
// Convert it to a string for the original markup, or use [HTMLString.Plain] for text.
type HTMLString string

// Plain returns the text without markup or non-content elements, with entities
// decoded and whitespace collapsed. It returns an empty string if parsing fails.
func (h HTMLString) Plain() string {
	document, err := html.Parse(strings.NewReader("<!doctype html><body>" + string(h)))
	if err != nil {
		return ""
	}

	var text strings.Builder
	appendPlainText(&text, document)

	return str.Squish(text.String())
}

// MarshalJSON sends both the original HTML and its plain text to the browser.
func (h HTMLString) MarshalJSON() ([]byte, error) {
	return json.Marshal(struct {
		HTML  string `json:"html"`
		Plain string `json:"plain"`
	}{HTML: string(h), Plain: h.Plain()})
}

func appendPlainText(text *strings.Builder, node *html.Node) {
	if node.Type == html.TextNode {
		text.WriteString(node.Data)

		return
	}

	switch node.DataAtom {
	case atom.Head, atom.Script, atom.Style, atom.Template, atom.Noscript, atom.Svg, atom.Math:
		return
	case atom.Br, atom.Hr, atom.P, atom.Div, atom.Ul, atom.Ol, atom.Li, atom.Blockquote, atom.Pre,
		atom.H1, atom.H2, atom.H3, atom.H4, atom.H5, atom.H6, atom.Table, atom.Td, atom.Th:
		text.WriteString(" ")
		defer text.WriteString(" ")
	}

	for child := range node.ChildNodes() {
		appendPlainText(text, child)
	}
}
