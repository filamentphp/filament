package forms

import (
	"cmp"
	"math"
	"slices"
	"strconv"
	"strings"

	"golang.org/x/net/html"
	"golang.org/x/net/html/atom"
)

func unsafeRichTag(name string) bool {
	switch name {
	case "script", "style", "template", "noscript", "svg", "math":
		return true
	}

	return false
}

func richElement(child *html.Node) (string, map[string]any) {
	kind := richTypes[child.Data]
	attributes := map[string]any{}
	switch child.DataAtom {
	case atom.Img:
		attributes["id"] = htmlAttribute(child, "data-id")
		attributes["alt"] = htmlAttribute(child, "alt")
		attributes["width"] = richUnsigned(htmlAttribute(child, "width"))
	case atom.Div:
		classes := strings.Fields(htmlAttribute(child, "class"))
		switch {
		case slices.Contains(classes, "grid-layout"):
			return "grid", map[string]any{"data-cols": richUnsigned(htmlAttribute(child, "data-cols")), "data-from-breakpoint": htmlAttribute(child, "data-from-breakpoint")}
		case slices.Contains(classes, "grid-layout-col"):
			return "gridColumn", map[string]any{"data-col-span": richUnsigned(htmlAttribute(child, "data-col-span"))}
		case slices.Contains(classes, "lead"):
			return "lead", nil
		case htmlAttribute(child, "data-type") == "detailsContent":
			return "detailsContent", nil
		}
		// A wrapper around blocks isn't itself a paragraph.
		for descendant := range child.Descendants() {
			if descendant.Type == html.ElementNode && isRichBlock(descendant.DataAtom) {
				return "", nil
			}
		}
	case atom.Span:
		if slices.Contains(strings.Fields(htmlAttribute(child, "class")), "color") {
			color := htmlAttribute(child, "data-color")
			if len(color) <= 128 {
				return "textColor", map[string]any{"data-color": color}
			}
		}
	case atom.H1, atom.H2, atom.H3, atom.H4, atom.H5, atom.H6:
		kind = "heading"
		attributes["level"] = int(child.Data[1] - '0')
	case atom.Ol:
		if start, err := strconv.ParseInt(strings.Trim(htmlAttribute(child, "start"), richTrimCharacters), 10, 64); err == nil {
			attributes["start"] = start
		}
	case atom.A:
		attributes["href"], attributes["target"] = htmlAttribute(child, "href"), htmlAttribute(child, "target")
	case atom.Td, atom.Th:
		attributes["colspan"] = richUnsigned(htmlAttribute(child, "colspan"))
		attributes["rowspan"] = richUnsigned(htmlAttribute(child, "rowspan"))
		attributes["colwidth"] = parseRichWidths(cmp.Or(htmlAttribute(child, "data-colwidth"), htmlAttribute(child, "colwidth")))
	}
	if kind == "paragraph" || kind == "heading" {
		attributes["textAlign"] = richAlignment(htmlAttribute(child, "style"))
	}

	return kind, attributes
}

func richAlignment(style string) string {
	for declaration := range strings.SplitSeq(style, ";") {
		name, value, ok := strings.Cut(declaration, ":")
		if ok && strings.EqualFold(strings.TrimSpace(name), "text-align") {
			return strings.ToLower(strings.TrimSpace(value))
		}
	}

	return ""
}

func richUnsigned(value string) int {
	number, err := strconv.ParseUint(strings.Trim(value, richTrimCharacters), 10, 31)
	if err != nil {
		return -1
	}

	return int(number)
}

func validRichSpan(value string, limit int) bool {
	number := richUnsigned(value)
	return number > 0 && number <= limit && strconv.Itoa(number) == value
}

func parseRichWidths(value string) []int {
	if len(value) > 600 || value == "" {
		return nil
	}
	var widths []int
	for part := range strings.SplitSeq(value, ",") {
		width := richUnsigned(part)
		if width < 0 || width > 10000 || len(widths) >= 100 {
			return nil
		}
		widths = append(widths, width)
	}

	return widths
}

func (p *richParser) blockAttributes(kind string, attributes map[string]any) map[string]any {
	clean := map[string]any{}
	switch kind {
	case "heading":
		clean["level"] = richNumber(attributes["level"], 1, 6, 1)
	case "orderedList":
		clean["start"] = richNumber(attributes["start"], -math.MaxInt32, math.MaxInt32, 1)
	case "grid":
		breakpoint, _ := attributes["data-from-breakpoint"].(string)
		if !slices.Contains(gridBreakpoints, breakpoint) {
			breakpoint = "md"
		}
		clean["data-cols"] = richNumber(attributes["data-cols"], 1, 24, 2)
		clean["data-from-breakpoint"] = breakpoint
	case "gridColumn":
		clean["data-col-span"] = richNumber(attributes["data-col-span"], 1, 12, 1)
	case "tableCell", "tableHeader":
		columns := richNumber(attributes["colspan"], 1, 100, 1)
		if columns > 1 {
			clean["colspan"] = columns
		}
		if rows := richNumber(attributes["rowspan"], 1, 100, 1); rows > 1 {
			clean["rowspan"] = rows
		}
		widths, _ := attributes["colwidth"].([]int)
		if values, ok := attributes["colwidth"].([]any); ok && len(values) == columns {
			for _, value := range values {
				widths = append(widths, richNumber(value, 0, 10000, -1))
			}
		}
		if len(widths) == columns && !slices.ContainsFunc(widths, func(width int) bool { return width < 0 || width > 10000 }) {
			clean["colwidth"] = slices.Clone(widths)
		}
	default:
		if extension, ok := p.extensions[kind]; ok {
			return extension.attributes(attributes)
		}
	}
	if kind == "paragraph" || kind == "heading" {
		if alignment, ok := attributes["textAlign"].(string); ok && slices.Contains(richAlignments, alignment) {
			clean["textAlign"] = alignment
		}
	}

	return clean
}

func richDetails(content []any) []any {
	summary := map[string]any{"type": "detailsSummary"}
	var blocks []any
	for _, value := range content {
		part := value.(map[string]any)
		switch part["type"] {
		case "detailsSummary":
			summary = part
		case "detailsContent":
			children, _ := part["content"].([]any)
			blocks = append(blocks, children...)
		default:
			blocks = append(blocks, part)
		}
	}
	if len(blocks) == 0 {
		blocks = []any{map[string]any{"type": "paragraph"}}
	}

	return []any{summary, map[string]any{"type": "detailsContent", "content": blocks}}
}

// The editor allocates a rectangle including holes and cells spanning multiple rows.
func richTableFits(rows []any) bool {
	var expires [101]int
	width, height, carried := 0, len(rows), 0
	for index, row := range rows {
		carried -= expires[index%len(expires)]
		expires[index%len(expires)] = 0
		for cell := range richObjects(row.(map[string]any)["content"]) {
			attributes, _ := cell["attrs"].(map[string]any)
			columns, _ := attributes["colspan"].(int)
			span, _ := attributes["rowspan"].(int)
			end := index + max(span, 1)
			height = max(height, end)
			expires[end%len(expires)] += max(columns, 1)
			carried += max(columns, 1)
		}
		width = max(width, carried)
		if width > 100 || width*height > 10000 {
			return false
		}
	}

	return width > 0
}

func richBlockHTML(kind string, attributes map[string]any) string {
	switch kind {
	case "paragraph", "heading":
		if alignment, ok := attributes["textAlign"].(string); ok && alignment != "start" {
			return ` style="text-align: ` + alignment + `;"`
		}
	case "orderedList":
		if start := attributes["start"].(int); start != 1 {
			return ` start="` + strconv.Itoa(start) + `"`
		}
	case "lead":
		return ` class="lead"`
	case "detailsContent":
		return ` data-type="detailsContent"`
	case "grid":
		columns := strconv.Itoa(attributes["data-cols"].(int))
		return ` class="grid-layout" data-cols="` + columns + `" style="--cols: repeat(` + columns + `, minmax(0, 1fr));" data-from-breakpoint="` + attributes["data-from-breakpoint"].(string) + `"`
	case "gridColumn":
		span := strconv.Itoa(attributes["data-col-span"].(int))
		return ` class="grid-layout-col" data-col-span="` + span + `" style="--col-span: span ` + span + ` / span ` + span + `;"`
	case "tableCell", "tableHeader":
		var result string
		for _, name := range []string{"rowspan", "colspan"} {
			if span, ok := attributes[name].(int); ok {
				result += ` ` + name + `="` + strconv.Itoa(span) + `"`
			}
		}
		if widths, ok := attributes["colwidth"].([]int); ok {
			values := make([]string, len(widths))
			for index, width := range widths {
				values[index] = strconv.Itoa(width)
			}
			result += ` data-colwidth="` + strings.Join(values, ",") + `"`
		}

		return result
	}

	return ""
}
