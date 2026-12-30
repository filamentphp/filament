package forms

import (
	"cmp"
	"crypto/rand"
	"encoding/json"
	"io"
	"iter"
	"math"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"golang.org/x/net/html"
	"golang.org/x/net/html/atom"
)

// RichContentRenderer rebuilds rich content from supported nodes, marks and attributes.
type RichContentRenderer struct {
	value          any
	configuration  *RichContent
	protocols      []string
	colors         *[]TextColor
	blocks         *customBlocks
	mentions       *mentionProviders
	mergeTags      *[]MergeTagValue
	mergeTagValues map[string]func() any
	plugins        []RichContentPlugin
	processors     []func(map[string]any)
}

// NewRichContentRenderer reads HTML, a decoded TipTap document or raw editor state.
func NewRichContentRenderer(value any) *RichContentRenderer {
	return NewRichContent().Renderer(value)
}

// RichContent replaces the shared configuration.
func (r *RichContentRenderer) RichContent(content *RichContent) *RichContentRenderer {
	if content == nil {
		content = NewRichContent()
	}
	r.configuration = content
	r.resetMergeTagValues()

	return r
}

// Content replaces the HTML or decoded TipTap document without changing settings.
func (r *RichContentRenderer) Content(value any) *RichContentRenderer {
	r.value = value
	r.resetMergeTagValues()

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

// ToArray returns the TipTap document for display, including merge tag replacements.
func (r *RichContentRenderer) ToArray() map[string]any {
	document := r.storageDocument()
	r.replaceMergeTags(document)

	return document
}

// ToHTML returns HTML for display, using alternative text in place of images.
func (r *RichContentRenderer) ToHTML() filament.HTMLString {
	markup, _ := r.ToHTMLWithContext(nil)

	return markup
}

// ToHTMLWithContext resolves permitted images, mention labels and links for the current reader.
func (r *RichContentRenderer) ToHTMLWithContext(ctx *filament.Context) (filament.HTMLString, error) {
	parser := r.parser()
	document := parser.document(r.value)
	for _, process := range r.processors {
		var visit func(map[string]any, int)
		visit = func(node map[string]any, depth int) {
			if depth >= maxRichDepth {
				return
			}
			for child := range richObjects(node["content"]) {
				process(child)
				visit(child, depth+1)
			}
		}
		visit(document, 0)
		document = parser.document(document)
	}

	previews, err := parser.configuration.imagePreviews(ctx, document)
	if err != nil {
		return "", err
	}
	parser.previews = previews
	if err := parser.resolveMentions(ctx, document, true); err != nil {
		return "", err
	}
	r.replaceMergeTags(document)

	return filament.HTMLString(parser.render(document, true)), nil
}

// ToText returns visible text, separating blocks with line breaks.
func (r *RichContentRenderer) ToText() string {
	text, _ := r.ToTextWithContext(nil)

	return text
}

// ToTextWithContext resolves mention labels for the current reader without generating URLs.
func (r *RichContentRenderer) ToTextWithContext(ctx *filament.Context) (string, error) {
	parser := r.parser()
	document := parser.document(r.value)
	if err := parser.resolveMentions(ctx, document, false); err != nil {
		return "", err
	}
	r.replaceMergeTags(document)

	return parser.render(document, false), nil
}

func (r *RichContentRenderer) storageDocument() map[string]any {
	return r.parser().document(r.value)
}

func (r *RichContentRenderer) parser() *richParser {
	parser := &richParser{configuration: *r.configuration, markOrder: richMarks}
	if r.protocols != nil {
		parser.configuration.protocols = r.protocols
	}
	if r.colors != nil {
		parser.configuration.colors = *r.colors
	}
	if r.blocks != nil {
		parser.configuration.blocks = *r.blocks
	}
	if r.mentions != nil {
		parser.configuration.mentions = *r.mentions
	}
	for _, plugin := range slices.Concat(r.configuration.plugins, r.plugins) {
		for _, extension := range plugin.TipTapGoExtensions() {
			name := extension.Name
			// Links and colors must always use the configured protocols and palette.
			switch name {
			case "", "doc", "text", "hardBreak", "heading", "link", "textColor", "customBlock", "renderedCustomBlock", "mention", "mergeTag", "rawHtmlMergeTag":
				continue
			}
			if unsafeRichTag(name) || richTags[name] != "" && !(extension.Mark && slices.Contains(richMarks, name)) {
				continue
			}
			if parser.extensions == nil {
				parser.extensions = make(map[string]TipTapExtension)
			}
			if _, exists := parser.extensions[name]; !exists {
				parser.extensionOrder = append(parser.extensionOrder, name)
			}
			parser.extensions[name] = extension
		}
	}
	for _, name := range parser.extensionOrder {
		if parser.extensions[name].Mark && !slices.Contains(richMarks, name) {
			parser.markOrder = append(parser.markOrder, name)
		}
	}

	return parser
}

func (p *richParser) document(source any) map[string]any {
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
			p.remainingLinkBytes = max(1_000_000, 10*len(value))
			if body := parseRichBody(value); body != nil {
				children = p.parseHTML(body, make([]map[string]any, len(p.markOrder)), 0)
			}
		}
	}

	return map[string]any{"type": "doc", "content": p.children("doc", children, 0)}
}

func (p *richParser) empty(node map[string]any) bool {
	kind := node["type"].(string)
	switch kind {
	case "text":
		return strings.TrimSpace(node["text"].(string)) == ""
	case "table", "grid", "horizontalRule", "details", "image", "customBlock", "mention", "mergeTag":
		return false
	}
	if extension, ok := p.extensions[kind]; ok && !extension.Mark {
		return false
	}
	for child := range richObjects(node["content"]) {
		if !p.empty(child) {
			return false
		}
	}

	return true
}

const (
	maxRichDepth       = 100
	maxRichHTMLDepth   = 150
	richTrimCharacters = " \t\r\n\v\x00"
)

func decodeRichDocument(state map[string]any) []any {
	encoded, ok := state["document"].(string)
	if !ok || len(state) != 1 {
		return nil
	}

	// Bound nesting before decoding. Each node adds an object and a content
	// list, with room for marks and attributes at the leaf.
	document := decodeRichObject(encoded, 2*maxRichDepth+10)
	if document["type"] != "doc" {
		return nil
	}
	children, _ := document["content"].([]any)

	return children
}

func decodeRichObject(encoded string, limit int) map[string]any {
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
				if depth >= limit {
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
	if err := decoder.Decode(&document); err != nil {
		return nil
	}
	if _, err := decoder.Token(); err != io.EOF {
		return nil
	}

	return document
}

type richParser struct {
	configuration      RichContent
	forStorage         bool
	previews           map[string]string
	labels             map[string]map[string]string
	urls               map[mention]string
	remainingLinkBytes int
	colors             map[string]colorPair
	markOrder          []string
	extensionOrder     []string
	extensions         map[string]TipTapExtension
}

var (
	richMarks       = []string{"link", "bold", "italic", "underline", "strike", "code", "subscript", "superscript", "small", "highlight", "textColor"}
	richAlignments  = []string{"start", "center", "end", "justify", "left", "right"}
	richListStart   = regexp.MustCompile(`^-?[0-9]{1,10}$`)
	richGridStyle   = regexp.MustCompile(`^(?:--cols: repeat\((?:[1-9]|1[0-9]|2[0-4]), minmax\(0, 1fr\)\)|--col-span: span ([1-9]|1[0-2]) / span ([1-9]|1[0-2]));$`)
	gridBreakpoints = []string{"default", "sm", "md", "lg", "xl", "2xl"}
	richChildren    = map[string][]string{
		"bulletList": {"listItem"}, "orderedList": {"listItem"}, "grid": {"gridColumn"},
		"table": {"tableRow"}, "tableRow": {"tableCell", "tableHeader"},
	}
	richTags = map[string]string{
		"link": "a", "bold": "strong", "italic": "em", "underline": "u", "strike": "s", "code": "code",
		"subscript": "sub", "superscript": "sup", "small": "small", "highlight": "mark", "textColor": "span",
		"paragraph": "p", "blockquote": "blockquote", "bulletList": "ul", "orderedList": "ol", "listItem": "li",
		"codeBlock": "pre", "horizontalRule": "hr", "image": "img",
		"lead": "div", "grid": "div", "gridColumn": "div", "detailsContent": "div", "details": "details", "detailsSummary": "summary",
		"table": "table", "tableRow": "tr", "tableHeader": "th", "tableCell": "td",
	}
	richTypes = func() map[string]string {
		types := map[string]string{"b": "bold", "i": "italic", "del": "strike", "strike": "strike", "div": "paragraph"}
		for kind, tag := range richTags {
			if tag != "div" && tag != "span" {
				types[tag] = kind
			}
		}

		return types
	}()
	richWhitespace = strings.NewReplacer("\t", " ", "\n", " ", "\r", " ")
	richEscape     = strings.NewReplacer("&", "&amp;", "<", "&lt;", ">", "&gt;", `"`, "&quot;", "'", "&#039;")
)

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

func (p *richParser) parseHTML(parent *html.Node, marks []map[string]any, depth int) []any {
	// Marks and wrappers like `tbody` add HTML levels without adding document
	// nodes. `children()` enforces the same document limit as for JSON.
	if depth >= maxRichHTMLDepth {
		return nil
	}

	var nodes []any
	for child := range parent.ChildNodes() {
		var reference string
		if child.DataAtom == atom.Span || child.DataAtom == atom.A {
			reference = htmlAttribute(child, "data-type")
		}
		if child.Type == html.TextNode || child.Type == html.ElementNode && (child.DataAtom == atom.Br || child.DataAtom == atom.Img || reference == "mention" || reference == "mergeTag" && child.DataAtom == atom.Span) {
			node := map[string]any{"type": "hardBreak"}
			if child.Type == html.TextNode {
				node["type"] = "text"
				node["text"] = richWhitespace.Replace(child.Data)
			} else if child.DataAtom == atom.Img {
				node["type"], node["attrs"] = richElement(child)
			} else if reference != "" {
				attributes := map[string]any{"id": htmlAttribute(child, "data-id")}
				for _, attribute := range child.Attr {
					if attribute.Key == "data-char" {
						attributes["char"] = attribute.Val
						break
					}
				}
				node["type"], node["attrs"] = reference, attributes
			}
			var applied []any
			for _, mark := range marks {
				if mark == nil {
					continue
				}
				if mark["type"] == "link" {
					size := len(mark["attrs"].(map[string]any)["href"].(string))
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
		if child.Type != html.ElementNode || unsafeRichTag(child.Data) {
			continue
		}
		if child.DataAtom == atom.Div {
			switch htmlAttribute(child, "data-type") {
			case "renderedCustomBlock":
				continue
			case "customBlock":
				nodes = append(nodes, map[string]any{"type": "customBlock", "attrs": map[string]any{
					"id": htmlAttribute(child, "data-id"), "config": decodeRichObject(htmlAttribute(child, "data-config"), 64),
				}})
				continue
			}
		}

		kind, attributes := p.parseExtension(child)
		if kind == "" {
			kind, attributes = richElement(child)
		}
		node := map[string]any{"type": kind}
		if len(attributes) > 0 {
			node["attrs"] = attributes
		}
		if index := slices.Index(p.markOrder, kind); kind == "" || index >= 0 {
			nested := marks
			if index >= 0 {
				nested = slices.Clone(marks)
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
	case atom.P, atom.Div, atom.Blockquote, atom.Ul, atom.Ol, atom.Pre, atom.Hr, atom.H1, atom.H2, atom.H3, atom.H4, atom.H5, atom.H6, atom.Details, atom.Table:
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
	return kind == "paragraph" || kind == "heading" || kind == "codeBlock" || kind == "detailsSummary"
}

func richInlineNode(kind string) bool {
	return kind == "text" || kind == "hardBreak" || kind == "image" || kind == "mergeTag" || kind == "rawHtmlMergeTag" || kind == "mention"
}

// HTML and JSON share this schema. Only rebuilt nodes reach the browser or the renderer.
func (p *richParser) children(parent string, content any, depth int) []any {
	nodes := []any{}
	if depth >= maxRichDepth {
		return nodes
	}

	inline := richInline(parent)
	allowed := richChildren[parent]
	_, pluginParent := p.extensions[parent]
	hasSummary := false
	var paragraph map[string]any
	for child := range richObjects(content) {
		kind, ok := child["type"].(string)
		if !ok {
			continue
		}
		// Drop invalid images before they can split text or introduce empty wrappers.
		var image map[string]any
		if kind == "image" {
			attributes, _ := child["attrs"].(map[string]any)
			id, _ := attributes["id"].(string)
			if !validImageID(id) {
				continue
			}
			image = imageAttributes(id, attributes)
		}
		if len(allowed) > 0 && !slices.Contains(allowed, kind) {
			if text, _ := child["text"].(string); kind == "text" && strings.Trim(text, richTrimCharacters) == "" {
				continue
			}
			kind = allowed[0]
			child = map[string]any{"type": kind, "content": []any{child}}
		}
		if kind == "detailsSummary" {
			if parent != "details" || hasSummary {
				kind = "paragraph"
			}
			hasSummary = true
		}
		if kind == "rawHtmlMergeTag" {
			kind = "mergeTag"
		}
		node := map[string]any{"type": kind}
		if richInlineNode(kind) {
			if parent == "codeBlock" && kind != "text" {
				continue
			}
			if kind == "text" {
				text, _ := child["text"].(string)
				if text == "" || !inline && !pluginParent && paragraph == nil && strings.Trim(text, richTrimCharacters) == "" {
					continue
				}
				node["text"] = text
			} else if kind == "image" {
				node["attrs"] = image
			} else if kind == "mention" || kind == "mergeTag" {
				attributes, _ := child["attrs"].(map[string]any)
				clean := referenceAttributes(kind, attributes)
				if clean == nil {
					continue
				}
				node["attrs"] = clean
			}
			if parent != "codeBlock" {
				if marks := p.marks(child["marks"], kind == "mention"); len(marks) != 0 {
					node["marks"] = marks
				}
			}
			if inline || pluginParent {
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
		paragraph = nil
		if kind == "renderedCustomBlock" {
			continue
		}
		if kind == "customBlock" {
			attributes, _ := child["attrs"].(map[string]any)
			id, _ := attributes["id"].(string)
			if inline || !validRichID(id) {
				continue
			}
			node["attrs"] = map[string]any{"id": id, "config": blockConfiguration(attributes["config"])}
			nodes = append(nodes, node)
			continue
		}
		extension, plugin := p.extensions[kind]
		orphan := len(allowed) == 0 && (kind == "listItem" || kind == "tableRow" || kind == "tableHeader" || kind == "tableCell" || kind == "gridColumn")
		if orphan || kind == "detailsContent" && parent != "details" || (!plugin || extension.Mark) && (inline || kind != "heading" && (richTags[kind] == "" || slices.Contains(richMarks, kind))) {
			// A removed extension shouldn't discard its contents.
			if !unsafeRichTag(kind) {
				nodes = append(nodes, p.children(parent, child["content"], depth+1)...)
			}
			continue
		}

		attributes, _ := child["attrs"].(map[string]any)
		if clean := p.blockAttributes(kind, attributes); len(clean) != 0 {
			node["attrs"] = clean
		}
		if kind != "horizontalRule" {
			children := p.children(kind, child["content"], depth+1)
			if len(children) == 0 && (kind == "bulletList" || kind == "orderedList" || kind == "blockquote" || kind == "table" || kind == "grid") {
				continue
			}
			if kind == "table" && !richTableFits(children) || kind == "grid" && len(children) > 12 {
				node["content"] = children
				if text := p.render(node, false); text != "" {
					nodes = append(nodes, map[string]any{"type": "paragraph", "content": []any{map[string]any{"type": "text", "text": text}}})
				}
				continue
			}
			if kind == "details" {
				children = richDetails(children)
			}
			if len(children) == 0 && (kind == "tableCell" || kind == "tableHeader" || kind == "gridColumn" || kind == "detailsContent" || kind == "lead") {
				children = []any{map[string]any{"type": "paragraph"}}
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

// Visit only canonical nodes, never IDs embedded in unrelated attributes.
func richNodesByID(document map[string]any, kind string) iter.Seq2[string, map[string]any] {
	return func(yield func(string, map[string]any) bool) {
		var visit func(map[string]any) bool
		visit = func(node map[string]any) bool {
			if node["type"] == kind {
				attributes := node["attrs"].(map[string]any)
				return yield(attributes["id"].(string), attributes)
			}
			for child := range richObjects(node["content"]) {
				if !visit(child) {
					return false
				}
			}

			return true
		}
		visit(document)
	}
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

func richNumber(value any, minimum, maximum, fallback int) int {
	var number int64
	switch value := value.(type) {
	case int:
		number = int64(value)
	case int64:
		number = value
	case json.Number:
		var err error
		if number, err = value.Int64(); err != nil {
			return fallback
		}
	case float64:
		if math.Trunc(value) != value {
			return fallback
		}
		number = int64(value)
	default:
		return fallback
	}
	if number < int64(minimum) || number > int64(maximum) {
		return fallback
	}

	return int(number)
}

func (p *richParser) marks(value any, isMention bool) []any {
	var selected []map[string]any
	for mark := range richObjects(value) {
		kind, _ := mark["type"].(string)
		index := slices.Index(p.markOrder, kind)
		if index < 0 {
			continue
		}
		node := map[string]any{"type": kind}
		attributes, _ := mark["attrs"].(map[string]any)
		switch kind {
		case "textColor":
			if p.colors == nil {
				p.colors = p.configuration.palette()
			}
			color, _ := attributes["data-color"].(string)
			if _, exists := p.colors[color]; !safeColor(color) && !(exists && richColorName.MatchString(color)) {
				continue
			}
			node["attrs"] = map[string]any{"data-color": color}
		case "link":
			url, _ := attributes["href"].(string)
			if isMention || !p.configuration.AllowsLink(url) {
				continue
			}
			var target any
			if attributes["target"] == "_blank" {
				target = "_blank"
			}
			node["attrs"] = map[string]any{"href": url, "target": target}
		default:
			if extension, ok := p.extensions[kind]; ok {
				if clean := extension.attributes(attributes); len(clean) > 0 {
					node["attrs"] = clean
				}
			}
			if kind == "code" {
				return []any{node}
			}
		}
		if selected == nil {
			selected = make([]map[string]any, len(p.markOrder))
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

func (p *richParser) render(document map[string]any, markup bool) string {
	var output strings.Builder
	var images, blocks, references map[string]string
	var render func(*strings.Builder, map[string]any)
	render = func(output *strings.Builder, node map[string]any) {
		kind := node["type"].(string)
		if richInlineNode(kind) {
			text, _ := node["text"].(string)
			if kind == "mergeTag" || kind == "rawHtmlMergeTag" || kind == "mention" {
				text = p.reference(node, markup)
				if markup && len(p.extensions) != 0 {
					if references == nil {
						references = make(map[string]string)
					}
					token := rand.Text()
					references[token] = text
					text = `<span data-reference="` + token + `"></span>`
				}
			}
			if !markup {
				if kind == "hardBreak" {
					text = "\n"
				} else if kind == "image" {
					text = node["attrs"].(map[string]any)["alt"].(string)
				}
				output.WriteString(text)

				return
			}
			switch kind {
			case "text":
				text = richEscape.Replace(text)
			case "hardBreak":
				text = "<br>"
			case "image":
				text = p.imageHTML(node["attrs"].(map[string]any))
				if len(p.extensions) != 0 && strings.HasPrefix(text, "<img") {
					// Only our own images may survive sanitizing raw plugin output.
					if images == nil {
						images = make(map[string]string)
					}
					token := rand.Text()
					images[token] = text
					text = `<img data-image="` + token + `">`
				}
			}
			marks, _ := node["marks"].([]any)
			for _, value := range slices.Backward(marks) {
				mark := value.(map[string]any)
				name := mark["type"].(string)
				if extension, ok := p.extensions[name]; ok {
					text = extension.render(mark, text)
					continue
				}
				attributes, _ := mark["attrs"].(map[string]any)
				tag, extra := richTags[name], ""
				switch name {
				case "link":
					extra = ` href="` + richEscape.Replace(attributes["href"].(string)) + `"`
					if attributes["target"] == "_blank" {
						extra += ` target="_blank" rel="noopener noreferrer"`
					}
				case "textColor":
					key := attributes["data-color"].(string)
					pair := p.colors[key]
					color, dark := cmp.Or(pair.Color, key), cmp.Or(pair.DarkColor, key)
					if safeColor(color) && safeColor(dark) {
						extra = ` data-color="` + key + `" class="color" style="--color: ` + color + `; --dark-color: ` + dark + `"`
					}
				}
				text = "<" + tag + extra + ">" + text + "</" + tag + ">"
			}
			output.WriteString(text)

			return
		}

		children, _ := node["content"].([]any)
		tag := richTags[kind]
		if markup && kind != "doc" {
			if extension, ok := p.extensions[kind]; ok {
				var content strings.Builder
				for _, child := range children {
					render(&content, child.(map[string]any))
				}
				output.WriteString(extension.render(node, content.String()))
				return
			}
			attributes, _ := node["attrs"].(map[string]any)
			switch kind {
			case "customBlock":
				html := p.customBlockHTML(attributes)
				if len(p.extensions) != 0 && html != "" {
					if blocks == nil {
						blocks = make(map[string]string)
					}
					token := rand.Text()
					blocks[token] = html
					html = `<div data-block="` + token + `"></div>`
				}
				output.WriteString(html)

				return
			case "heading":
				tag = "h" + strconv.Itoa(attributes["level"].(int))
			case "horizontalRule":
				output.WriteString("<hr>")

				return
			}
			output.WriteString("<" + tag + richBlockHTML(kind, attributes) + ">")
			if kind == "codeBlock" {
				output.WriteString("<code>")
			} else if kind == "table" {
				output.WriteString("<tbody>")
			}
		}
		previousInline := false
		for index, value := range children {
			child := value.(map[string]any)
			inline := richInlineNode(child["type"].(string))
			if !markup && index > 0 && !richInline(kind) && kind != "table" && kind != "tableRow" && !(previousInline && inline) {
				output.WriteByte('\n')
			}
			render(output, child)
			previousInline = inline
		}
		if markup && kind != "doc" {
			if kind == "codeBlock" {
				output.WriteString("</code>")
			} else if kind == "table" {
				output.WriteString("</tbody>")
			}
			output.WriteString("</" + tag + ">")
		}
	}
	render(&output, document)
	if markup && len(p.extensions) != 0 {
		return p.sanitize(output.String(), images, blocks, references)
	}

	return output.String()
}
