package forms

import (
	"encoding/json"
	"io"
	"iter"
	"math"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"golang.org/x/net/html"
	"golang.org/x/net/html/atom"
)

// RichContentRenderer rebuilds rich content from supported nodes, marks and attributes.
type RichContentRenderer struct {
	value         any
	configuration *RichContent
	protocols     []string
}

// NewRichContentRenderer reads HTML, a decoded TipTap document or raw editor state.
func NewRichContentRenderer(value any) *RichContentRenderer {
	return NewRichContent().Renderer(value)
}

// RichContent replaces the configuration used to filter links.
func (r *RichContentRenderer) RichContent(content *RichContent) *RichContentRenderer {
	if content == nil {
		content = NewRichContent()
	}
	r.configuration = content

	return r
}

// Content replaces the HTML or decoded TipTap document without changing settings.
func (r *RichContentRenderer) Content(value any) *RichContentRenderer {
	r.value = value

	return r
}

// WithoutContent clears the document, keeping the renderer's configuration.
func (r *RichContentRenderer) WithoutContent() *RichContentRenderer { return r.Content(nil) }

// LinkProtocols overrides the shared protocols for this renderer only.
func (r *RichContentRenderer) LinkProtocols(protocols []string) *RichContentRenderer {
	r.protocols = NewRichContent().LinkProtocols(protocols).protocols

	return r
}

// WithoutLinkProtocols restores the shared protocols.
func (r *RichContentRenderer) WithoutLinkProtocols() *RichContentRenderer {
	r.protocols = nil

	return r
}

// ToArray returns a clean TipTap document suitable for editing or storage.
func (r *RichContentRenderer) ToArray() map[string]any {
	parser := richParser{configuration: *r.configuration}
	if r.protocols != nil {
		parser.configuration.protocols = r.protocols
	}

	source := r.value
	switch value := source.(type) {
	case *string:
		if value != nil {
			source = *value
		}
	case *map[string]any:
		if value != nil {
			source = *value
		}
	}

	var children any
	switch value := source.(type) {
	case map[string]any:
		if value["type"] == "doc" {
			children = value["content"]
		} else {
			children = decodeRichDocument(value)
		}
	case string:
		if value != "" {
			// HTML copies one href onto every marked child. JSON already contains each copy.
			parser.remainingLinkBytes = max(1_000_000, 10*len(value))
			if body := parseRichBody(value); body != nil {
				children = parser.parseHTML(body, richHTMLMarks{}, 0)
			}
		}
	}

	return map[string]any{"type": "doc", "content": parser.children("doc", children, 0)}
}

// ToHTML returns HTML for display, never the original markup.
func (r *RichContentRenderer) ToHTML() filament.HTMLString {
	return filament.HTMLString(renderRichContent(r.ToArray(), true))
}

// ToText returns visible text, separating blocks with line breaks.
func (r *RichContentRenderer) ToText() string {
	return renderRichContent(r.ToArray(), false)
}

const (
	maxRichDepth       = 100
	richTrimCharacters = " \t\r\n\v\x00"
)

func decodeRichDocument(state map[string]any) []any {
	encoded, ok := state["document"].(string)
	if !ok || len(state) != 1 {
		return nil
	}

	// Bound nesting before decoding. Each node adds an object and a content
	// list, with room for marks and attributes at the leaf.
	depth := 0
	quoted := false
	for index := 0; index < len(encoded); index++ {
		switch encoded[index] {
		case '"':
			quoted = !quoted
		case '\\':
			if quoted {
				index++
			}
		case '{', '[':
			if !quoted {
				depth++
				if depth >= 2*maxRichDepth+10 {
					return nil
				}
			}
		case '}', ']':
			if !quoted {
				depth--
			}
		}
	}

	decoder := json.NewDecoder(strings.NewReader(encoded))
	decoder.UseNumber()
	var document map[string]any
	if err := decoder.Decode(&document); err != nil || document["type"] != "doc" {
		return nil
	}
	if _, err := decoder.Token(); err != io.EOF {
		return nil
	}

	children, _ := document["content"].([]any)

	return children
}

type richParser struct {
	configuration      RichContent
	remainingLinkBytes int
}

var (
	richMarks = [...]string{"link", "bold", "italic", "underline", "strike", "code"}
	richTags  = map[string]string{
		"link": "a", "bold": "strong", "italic": "em", "underline": "u", "strike": "s", "code": "code",
		"paragraph": "p", "blockquote": "blockquote", "bulletList": "ul", "orderedList": "ol", "listItem": "li",
		"codeBlock": "pre", "horizontalRule": "hr",
	}
	richTypes = func() map[string]string {
		types := map[string]string{"b": "bold", "i": "italic", "del": "strike", "strike": "strike", "div": "paragraph"}
		for kind, tag := range richTags {
			types[tag] = kind
		}

		return types
	}()
	richWhitespace = strings.NewReplacer("\t", " ", "\n", " ", "\r", " ")
	richEscape     = strings.NewReplacer("&", "&amp;", "<", "&lt;", ">", "&gt;", `"`, "&quot;", "'", "&#039;")
)

type richHTMLMarks [len(richMarks)]map[string]any

// ParseFragment limits nesting, but can reopen unclosed marks in every paragraph.
// Check progressively larger prefixes to catch expansion before parsing a long post.
func parseRichBody(markup string) *html.Node {
	tags, limit := 0, 256
	for index := 0; ; index++ {
		if index < len(markup) {
			if markup[index] != '<' || index+1 == len(markup) {
				continue
			}
			letter := markup[index+1]
			if (letter < 'A' || letter > 'Z') && (letter < 'a' || letter > 'z') {
				continue
			}
			if tags < limit {
				tags++
				continue
			}
		}

		body := &html.Node{Type: html.ElementNode, Data: "body", DataAtom: atom.Body}
		nodes, err := html.ParseFragment(strings.NewReader(markup[:index]), body)
		if err != nil {
			return nil
		}
		for _, node := range nodes {
			body.AppendChild(node)
		}
		elements := 0
		for node := range body.Descendants() {
			if node.Type == html.ElementNode {
				elements++
				if elements > 4*tags+1000 {
					return nil
				}
			}
		}
		if index == len(markup) {
			return body
		}
		tags++
		limit *= 2
	}
}

func (p *richParser) parseHTML(parent *html.Node, marks richHTMLMarks, depth int) []any {
	if depth >= maxRichDepth {
		return nil
	}

	var nodes []any
	for child := range parent.ChildNodes() {
		if child.Type == html.TextNode || child.Type == html.ElementNode && child.DataAtom == atom.Br {
			node := map[string]any{"type": "hardBreak"}
			if child.Type == html.TextNode {
				node["type"] = "text"
				node["text"] = richWhitespace.Replace(child.Data)
			}
			var applied []any
			for _, mark := range marks {
				if mark == nil {
					continue
				}
				if attributes, ok := mark["attrs"].(map[string]any); ok {
					size := len(attributes["href"].(string))
					if size > p.remainingLinkBytes {
						continue
					}
					p.remainingLinkBytes -= size
				}
				applied = append(applied, mark)
			}
			node["marks"] = applied
			nodes = append(nodes, node)

			continue
		}
		if child.Type != html.ElementNode {
			continue
		}
		switch child.DataAtom {
		case atom.Script, atom.Style, atom.Template, atom.Noscript, atom.Svg, atom.Math:
			continue
		}

		kind := richTypes[child.Data]
		node := map[string]any{}
		switch child.DataAtom {
		case atom.Div:
			// A wrapper around blocks isn't itself a paragraph.
			for descendant := range child.Descendants() {
				if descendant.Type == html.ElementNode && isRichBlock(descendant.DataAtom) {
					kind = ""

					break
				}
			}
		case atom.H1, atom.H2, atom.H3, atom.H4, atom.H5, atom.H6:
			kind = "heading"
			node["attrs"] = map[string]any{"level": int(child.Data[1] - '0')}
		case atom.Ol:
			start, err := strconv.ParseInt(strings.Trim(htmlAttribute(child, "start"), richTrimCharacters), 10, 64)
			if err != nil {
				start = 1
			}
			node["attrs"] = map[string]any{"start": start}
		case atom.A:
			node["attrs"] = map[string]any{"href": htmlAttribute(child, "href"), "target": htmlAttribute(child, "target")}
		}
		node["type"] = kind
		if index := slices.Index(richMarks[:], kind); kind == "" || index >= 0 {
			nested := marks
			if index >= 0 {
				nested[index] = node
			}
			nodes = append(nodes, p.parseHTML(child, nested, depth+1)...)

			continue
		}

		if kind == "codeBlock" {
			var text strings.Builder
			for descendant := range child.Descendants() {
				if descendant.Type == html.TextNode {
					text.WriteString(descendant.Data)
				}
			}
			node["content"] = []any{map[string]any{"type": "text", "text": text.String()}}
		} else {
			node["content"] = p.parseHTML(child, marks, depth+1)
		}
		nodes = append(nodes, node)
	}

	return nodes
}

func isRichBlock(tag atom.Atom) bool {
	switch tag {
	case atom.P, atom.Div, atom.Blockquote, atom.Ul, atom.Ol, atom.Pre, atom.Hr, atom.H1, atom.H2, atom.H3, atom.H4, atom.H5, atom.H6:
		return true
	}

	return false
}

func htmlAttribute(node *html.Node, name string) string {
	for _, attribute := range node.Attr {
		if attribute.Key == name {
			return attribute.Val
		}
	}

	return ""
}

func richInline(kind string) bool {
	return kind == "paragraph" || kind == "heading" || kind == "codeBlock"
}

// HTML and JSON share this schema. Only rebuilt nodes reach the browser or the renderer.
func (p *richParser) children(parent string, content any, depth int) []any {
	nodes := []any{}
	if depth >= maxRichDepth {
		return nodes
	}

	inline := richInline(parent)
	list := parent == "bulletList" || parent == "orderedList"
	var paragraph map[string]any
	for child := range richObjects(content) {
		kind, _ := child["type"].(string)
		node := map[string]any{"type": kind}
		if kind == "text" || kind == "hardBreak" {
			if list || parent == "codeBlock" && kind != "text" {
				continue
			}
			if kind == "text" {
				text, _ := child["text"].(string)
				if text == "" || !inline && paragraph == nil && strings.Trim(text, richTrimCharacters) == "" {
					continue
				}
				node["text"] = text
			}
			if parent != "codeBlock" {
				if marks := p.marks(child["marks"]); len(marks) != 0 {
					node["marks"] = marks
				}
			}
			if inline {
				nodes = append(nodes, node)
			} else {
				if paragraph == nil {
					paragraph = map[string]any{"type": "paragraph", "content": []any{}}
					nodes = append(nodes, paragraph)
				}
				paragraph["content"] = append(paragraph["content"].([]any), node)
			}

			continue
		}
		if inline || list != (kind == "listItem") || kind != "heading" && (richTags[kind] == "" || slices.Contains(richMarks[:], kind)) {
			continue
		}

		paragraph = nil
		attributes, _ := child["attrs"].(map[string]any)
		switch kind {
		case "heading":
			node["attrs"] = map[string]any{"level": richInteger(attributes["level"], 1, 6)}
		case "orderedList":
			node["attrs"] = map[string]any{"start": richInteger(attributes["start"], -math.MaxInt32, math.MaxInt32)}
		}
		if kind != "horizontalRule" {
			children := p.children(kind, child["content"], depth+1)
			if len(children) == 0 && (kind == "bulletList" || kind == "orderedList" || kind == "blockquote") {
				continue
			}
			if kind == "listItem" && (len(children) == 0 || children[0].(map[string]any)["type"] != "paragraph") {
				children = append([]any{map[string]any{"type": "paragraph"}}, children...)
			}
			if len(children) > 0 {
				node["content"] = children
			}
		}
		nodes = append(nodes, node)
	}

	return nodes
}

func richObjects(value any) iter.Seq[map[string]any] {
	return func(yield func(map[string]any) bool) {
		switch items := value.(type) {
		case []any:
			for _, item := range items {
				if node, ok := item.(map[string]any); ok && !yield(node) {
					return
				}
			}
		case []map[string]any:
			for _, item := range items {
				if !yield(item) {
					return
				}
			}
		}
	}
}

func richInteger(value any, minimum, maximum int) int {
	var number int64
	switch value := value.(type) {
	case int:
		number = int64(value)
	case int64:
		number = value
	case json.Number:
		var err error
		if number, err = value.Int64(); err != nil {
			return 1
		}
	case float64:
		if math.Trunc(value) != value {
			return 1
		}
		number = int64(value)
	default:
		return 1
	}
	if number < int64(minimum) || number > int64(maximum) {
		return 1
	}

	return int(number)
}

func (p *richParser) marks(value any) []any {
	var selected [len(richMarks)]map[string]any
	for mark := range richObjects(value) {
		kind, _ := mark["type"].(string)
		index := slices.Index(richMarks[:], kind)
		if index < 0 {
			continue
		}
		node := map[string]any{"type": kind}
		switch kind {
		case "code":
			return []any{node}
		case "link":
			attributes, _ := mark["attrs"].(map[string]any)
			url, _ := attributes["href"].(string)
			if !p.configuration.AllowsLink(url) {
				continue
			}
			var target any
			if attributes["target"] == "_blank" {
				target = "_blank"
			}
			node["attrs"] = map[string]any{"href": url, "target": target}
		}
		selected[index] = node
	}

	var marks []any
	for _, mark := range selected {
		if mark != nil {
			marks = append(marks, mark)
		}
	}

	return marks
}

func renderRichContent(document map[string]any, markup bool) string {
	var output strings.Builder
	var render func(map[string]any)
	render = func(node map[string]any) {
		kind := node["type"].(string)
		if kind == "text" || kind == "hardBreak" {
			text, _ := node["text"].(string)
			if !markup {
				if kind == "hardBreak" {
					text = "\n"
				}
				output.WriteString(text)

				return
			}
			marks, _ := node["marks"].([]any)
			for _, value := range marks {
				mark := value.(map[string]any)
				output.WriteString("<" + richTags[mark["type"].(string)])
				if attributes, ok := mark["attrs"].(map[string]any); ok {
					output.WriteString(` href="` + richEscape.Replace(attributes["href"].(string)) + `"`)
					if attributes["target"] == "_blank" {
						output.WriteString(` target="_blank" rel="noopener noreferrer"`)
					}
				}
				output.WriteByte('>')
			}
			if kind == "hardBreak" {
				output.WriteString("<br>")
			} else {
				output.WriteString(richEscape.Replace(text))
			}
			for _, value := range slices.Backward(marks) {
				output.WriteString("</" + richTags[value.(map[string]any)["type"].(string)] + ">")
			}

			return
		}

		tag := richTags[kind]
		if markup && kind != "doc" {
			attributes, _ := node["attrs"].(map[string]any)
			htmlAttributes := ""
			switch kind {
			case "heading":
				tag = "h" + strconv.Itoa(attributes["level"].(int))
			case "horizontalRule":
				output.WriteString("<hr>")

				return
			case "orderedList":
				if start := attributes["start"].(int); start != 1 {
					htmlAttributes = ` start="` + strconv.Itoa(start) + `"`
				}
			}
			output.WriteString("<" + tag + htmlAttributes + ">")
			if kind == "codeBlock" {
				output.WriteString("<code>")
			}
		}
		children, _ := node["content"].([]any)
		for index, value := range children {
			if !markup && index > 0 && !richInline(kind) {
				output.WriteByte('\n')
			}
			render(value.(map[string]any))
		}
		if markup && kind != "doc" {
			if kind == "codeBlock" {
				output.WriteString("</code>")
			}
			output.WriteString("</" + tag + ">")
		}
	}
	render(document)

	return output.String()
}
