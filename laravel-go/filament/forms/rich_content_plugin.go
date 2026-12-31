package forms

import (
	"fmt"
	"maps"
	"math"
	"regexp"
	"slices"
	"strings"
	"unicode"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go"
	"golang.org/x/net/html"
)

// RichContentPlugin supplies native document extensions, registered browser
// extension names, toolbar tools and separately mounted modal actions.
type RichContentPlugin interface {
	TipTapGoExtensions() []TipTapExtension
	TipTapJSExtensions() []string
	EditorTools() []*RichEditorTool
	EditorActions() map[string]filament.Surface
}

// HasToolbarButtons lets a plugin adjust the toolbar before the editor's modifications.
type HasToolbarButtons interface {
	EnabledToolbarButtons() ToolbarButtons
	DisabledToolbarButtons() []string
}

// TipTapExtension maps a document node or mark to an HTML tag. ParseHTML may
// match an element and extract its attributes instead. Only declared, safe
// values reach the document. RenderHTML receives the node and rendered children;
// its output is sanitized before display.
type TipTapExtension struct {
	Name       string
	Tag        string
	Mark       bool
	Attributes []string
	ParseHTML  func(element *html.Node) (attributes map[string]any, matched bool)
	RenderHTML func(node map[string]any, content string) string
}

// Plugins adds extensions shared by editors and renderers.
func (c *RichContent) Plugins(plugins []RichContentPlugin) *RichContent {
	c.plugins = append(c.plugins, plugins...)

	return c
}

// Plugins adds extensions to this renderer without changing its shared settings.
func (r *RichContentRenderer) Plugins(plugins []RichContentPlugin) *RichContentRenderer {
	r.plugins = append(r.plugins, plugins...)

	return r
}

// ProcessNodesUsing modifies the normalized document for HTML display only.
func (r *RichContentRenderer) ProcessNodesUsing(callback func(node map[string]any)) *RichContentRenderer {
	r.processors = append(r.processors, callback)

	return r
}

// Plugins adds plugins after any supplied by the shared content.
func (r *RichEditor) Plugins[V []RichContentPlugin | func(*filament.Context) ([]RichContentPlugin, error)](plugins V) *RichEditor {
	r.plugins = append(r.plugins, filament.NewProp[[]RichContentPlugin](plugins))

	return r
}

func (r *RichEditor) resolvePlugins(ctx *filament.Context) ([]RichContentPlugin, error) {
	plugins := slices.Clip(r.content.plugins)
	for _, registration := range r.plugins {
		values, fixed := registration.Value()
		if !fixed {
			if ctx == nil {
				continue
			}
			var err error
			values, err = registration.Resolve(ctx)
			if err != nil {
				return nil, err
			}
		}
		plugins = append(plugins, values...)
	}

	return plugins, nil
}

// DefaultActions resolves plugin and block actions at render and dispatch. Startup
// checks only the fixed declarations, before a form state exists.
func (r *RichEditor) DefaultActions(ctx *filament.Context) (map[string]filament.Surface, error) {
	plugins, err := r.resolvePlugins(ctx)
	if err != nil {
		return nil, err
	}
	blocks, err := r.resolveBlocks(ctx)
	if err != nil || len(plugins) == 0 && r.uploadPolicy() == nil && len(blocks.order) == 0 {
		return r.defaultActions, err
	}
	actions := maps.Clone(r.defaultActions)
	if r.uploadPolicy() != nil {
		actions["attachFiles"] = r.attachFilesAction()
	}
	for _, plugin := range plugins {
		maps.Copy(actions, plugin.EditorActions())
	}
	for _, id := range blocks.order {
		action, modal, available, err := blocks.byID[id].editorAction(ctx)
		if err != nil {
			return nil, err
		}
		if available && modal != nil {
			actions[action.GetKey()] = modal
		}
	}

	return actions, nil
}

var (
	unsafeRichAttribute  = regexp.MustCompile(`(?i)^(?:on|style$|src|href$|class$|formaction$|__proto__$|prototype$|constructor$)`)
	richDisplayAttribute = regexp.MustCompile(`^(?:data-[a-z0-9_-]+|title|datetime)$`)
	richDisplayClass     = regexp.MustCompile(`^[a-zA-Z0-9_-]+(?: [a-zA-Z0-9_-]+)*$`)
	richDisplayTags      = strings.Fields("p div span br hr blockquote ul ol li pre code h1 h2 h3 h4 h5 h6 table thead tbody tfoot tr th td details summary a small sub sup mark strong em b i s u del ins kbd abbr time cite q aside section article figure figcaption")
)

// Declared text is document data. Validate the HTML the extension emits separately.
func validRichAttributeText(value string) bool {
	return value != "" && utf8.ValidString(value) && strings.IndexFunc(value, unicode.IsControl) < 0
}

func (e TipTapExtension) attributes(attributes map[string]any) map[string]any {
	clean := map[string]any{}
	for _, name := range e.Attributes {
		value, ok := attributes[name]
		if !ok || unsafeRichAttribute.MatchString(name) {
			continue
		}
		if name == "color" || name == "data-color" {
			if color, ok := value.(string); ok && safeColor(color) {
				clean[name] = color
			}

			continue
		}
		switch value := value.(type) {
		case string:
			if len(value) <= 256 && validRichAttributeText(value) {
				clean[name] = value
			}
		case bool:
			clean[name] = value
		default:
			if number := richNumber(value, -math.MaxInt32, math.MaxInt32, math.MinInt32); number != math.MinInt32 {
				clean[name] = number
			}
		}
	}

	return clean
}

func (p *richParser) parseExtension(element *html.Node) (string, map[string]any) {
	for _, name := range p.extensionOrder {
		extension := p.extensions[name]
		if extension.ParseHTML != nil {
			if attributes, matched := extension.ParseHTML(element); matched {
				return name, extension.attributes(attributes)
			}
		} else if element.Data == extension.Tag {
			attributes := make(map[string]any)
			for _, attribute := range element.Attr {
				attributes[attribute.Key] = attribute.Val
			}

			return name, extension.attributes(attributes)
		}
	}

	return "", nil
}

func (e TipTapExtension) render(node map[string]any, content string) string {
	if e.RenderHTML != nil {
		return e.RenderHTML(node, content)
	}
	if !slices.Contains(richDisplayTags, e.Tag) {
		return content
	}
	var output strings.Builder
	output.WriteString("<" + e.Tag)
	attributes, _ := node["attrs"].(map[string]any)
	for _, name := range e.Attributes {
		if value, exists := attributes[name]; exists && richDisplayAttribute.MatchString(name) {
			output.WriteString(` ` + name + `="` + richEscape.Replace(fmt.Sprint(value)) + `"`)
		}
	}
	output.WriteString(">" + content + "</" + e.Tag + ">")

	return output.String()
}

// Re-parse custom HTML rather than assuming a plugin emits only its declared tag.
func (p *richParser) sanitize(markup string, images, blocks, references map[string]string) string {
	body := parseRichBody(markup)
	if body == nil {
		return ""
	}
	var output strings.Builder
	var visit func(*html.Node)
	visit = func(parent *html.Node) {
		for child := range parent.ChildNodes() {
			if child.Type == html.TextNode {
				output.WriteString(richEscape.Replace(child.Data))
				continue
			}
			if child.Type != html.ElementNode || unsafeRichTag(child.Data) {
				continue
			}
			tag := child.Data
			if tag == "img" {
				output.WriteString(images[htmlAttribute(child, "data-image")])
				continue
			}
			if tag == "div" && blocks != nil {
				if block, ok := blocks[htmlAttribute(child, "data-block")]; ok {
					output.WriteString(block)
					continue
				}
			}
			if tag == "span" && references != nil {
				if reference, ok := references[htmlAttribute(child, "data-reference")]; ok {
					output.WriteString(reference)
					continue
				}
			}
			if !slices.Contains(richDisplayTags, tag) || tag == "a" && !p.configuration.AllowsLink(htmlAttribute(child, "href")) {
				visit(child)
				continue
			}
			output.WriteString("<" + tag)
			blank := false
			for _, attribute := range child.Attr {
				name, value := attribute.Key, attribute.Val
				if safeDisplayAttribute(tag, name, value) {
					output.WriteString(` ` + name + `="` + richEscape.Replace(value) + `"`)
					blank = blank || name == "target"
				}
			}
			if blank {
				output.WriteString(` rel="noopener noreferrer"`)
			}
			output.WriteByte('>')
			visit(child)
			if tag != "br" && tag != "hr" {
				output.WriteString("</" + tag + ">")
			}
		}
	}
	visit(body)

	return output.String()
}

func safeDisplayAttribute(tag, name, value string) bool {
	switch name {
	case "href":
		return tag == "a"
	case "target":
		return tag == "a" && value == "_blank"
	case "class":
		return richDisplayClass.MatchString(value)
	case "data-color":
		return safeColor(value) || richColorName.MatchString(value)
	case "data-cols", "data-col-span":
		limit := 24
		if name == "data-col-span" {
			limit = 12
		}

		return tag == "div" && validRichSpan(value, limit)
	case "data-from-breakpoint":
		return tag == "div" && slices.Contains(gridBreakpoints, value)
	case "start":
		return tag == "ol" && richListStart.MatchString(value)
	case "rowspan", "colspan":
		return (tag == "td" || tag == "th") && validRichSpan(value, 100)
	case "data-colwidth":
		return (tag == "td" || tag == "th") && parseRichWidths(value) != nil
	case "style":
		switch tag {
		case "p", "h1", "h2", "h3", "h4", "h5", "h6":
			alignment := richAlignment(value)
			return slices.Contains(richAlignments, alignment) && value == "text-align: "+alignment+";"
		case "div":
			matches := richGridStyle.FindStringSubmatch(value)
			return matches != nil && matches[1] == matches[2]
		case "mark":
			color := strings.TrimSuffix(strings.TrimPrefix(value, "background-color: "), ";")
			return safeColor(color) && value == "background-color: "+color+";"
		case "span":
			color, dark, ok := strings.Cut(strings.TrimPrefix(value, "--color: "), "; --dark-color: ")
			return ok && strings.HasPrefix(value, "--color: ") && safeColor(color) && safeColor(dark)
		}

		return false
	}

	return richDisplayAttribute.MatchString(name) && utf8.RuneCountInString(value) <= 512 && validRichAttributeText(value)
}
