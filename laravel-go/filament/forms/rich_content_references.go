package forms

import (
	"encoding/json"
	"math"
	"slices"
	"strconv"
	"sync"

	"github.com/filamentphp/filament-laravel-go"
)

// MergeTagValue supplies a replacement for display, never for storage or editing.
type MergeTagValue struct {
	id    string
	value func() any
}

// NewMergeTagValue accepts text or trusted application HTML. A callback runs
// once per renderer and document, only if the document uses the ID.
func NewMergeTagValue[V string | filament.HTMLString | func() string | func() filament.HTMLString](id string, value V) MergeTagValue {
	return MergeTagValue{id: id, value: func() any {
		switch value := any(value).(type) {
		case func() string:
			return value()
		case func() filament.HTMLString:
			return value()
		default:
			return value
		}
	}}
}

// MergeTags registers replacements in the order their IDs appear in the editor.
func (c *RichContent) MergeTags(tags []MergeTagValue) *RichContent {
	c.mergeTags = slices.Clone(tags)

	return c
}

// WithoutMergeTags removes the shared replacements, keeping any picker labels.
func (c *RichContent) WithoutMergeTags() *RichContent {
	c.mergeTags = nil

	return c
}

// MergeTagLabels overrides the ID labels and adds any extra picker options.
func (c *RichContent) MergeTagLabels(labels []MergeTag) *RichContent {
	c.mergeTagLabels = slices.Clone(labels)

	return c
}

// WithoutMergeTagLabels restores the IDs as picker labels.
func (c *RichContent) WithoutMergeTagLabels() *RichContent {
	c.mergeTagLabels = nil

	return c
}

// Mentions replaces the providers shared by editors and renderers.
func (c *RichContent) Mentions(providers []*MentionProvider) *RichContent {
	registered, err := registerMentions(providers)
	if err != nil {
		panic(err)
	}
	c.mentions = registered

	return c
}

// WithoutMentions removes the shared providers.
func (c *RichContent) WithoutMentions() *RichContent {
	c.mentions = mentionProviders{}

	return c
}

// MergeTags overrides the shared replacements. An empty slice disables them.
func (r *RichContentRenderer) MergeTags(tags []MergeTagValue) *RichContentRenderer {
	r.mergeTags = new(slices.Clone(tags))
	r.resetMergeTagValues()

	return r
}

// WithoutMergeTags restores the shared replacements.
func (r *RichContentRenderer) WithoutMergeTags() *RichContentRenderer {
	r.mergeTags = nil
	r.resetMergeTagValues()

	return r
}

// Mentions overrides the shared providers. An empty slice disables them.
func (r *RichContentRenderer) Mentions(providers []*MentionProvider) *RichContentRenderer {
	r.mentions = &NewRichContent().Mentions(providers).mentions

	return r
}

// WithoutMentions restores the shared providers.
func (r *RichContentRenderer) WithoutMentions() *RichContentRenderer {
	r.mentions = nil

	return r
}

func referenceAttributes(kind string, attributes map[string]any) map[string]any {
	var id string
	switch value := attributes["id"].(type) {
	case string:
		id = value
	case int:
		id = strconv.Itoa(value)
	case int64:
		id = strconv.FormatInt(value, 10)
	case json.Number:
		if number, err := value.Int64(); err == nil {
			id = strconv.FormatInt(number, 10)
		}
	case float64:
		if math.Trunc(value) == value && math.Abs(value) < 1<<53 {
			id = strconv.FormatInt(int64(value), 10)
		}
	}
	if !validRichID(id) {
		return nil
	}
	clean := map[string]any{"id": id}
	if kind == "mention" {
		trigger, exists := attributes["char"]
		if !exists {
			trigger = "@"
		}
		if char, ok := trigger.(string); !ok || !validRichID(char) {
			return nil
		}
		clean["char"] = trigger
	}

	return clean
}

func (r *RichContentRenderer) resetMergeTagValues() {
	tags := r.configuration.mergeTags
	if r.mergeTags != nil {
		tags = *r.mergeTags
	}
	if len(tags) == 0 {
		r.mergeTagValues = nil
		return
	}
	r.mergeTagValues = make(map[string]func() any, len(tags))
	for _, tag := range tags {
		r.mergeTagValues[tag.id] = sync.OnceValue(tag.value)
	}
}

func (r *RichContentRenderer) replaceMergeTags(document map[string]any) {
	if len(r.mergeTagValues) == 0 {
		return
	}
	var visit func(map[string]any)
	visit = func(node map[string]any) {
		if node["type"] != "mergeTag" {
			for child := range richObjects(node["content"]) {
				visit(child)
			}

			return
		}
		id := node["attrs"].(map[string]any)["id"].(string)
		var value any = ""
		if resolve := r.mergeTagValues[id]; resolve != nil {
			value = resolve()
		}
		if markup, ok := value.(filament.HTMLString); ok {
			node["type"] = "rawHtmlMergeTag"
			node["html"] = string(markup)
		} else {
			node["content"] = []any{map[string]any{"type": "text", "text": value}}
		}
	}
	visit(document)
}

func (p *richParser) resolveMentions(ctx *filament.Context, document map[string]any, links bool) error {
	providers := p.configuration.mentions
	if len(providers.order) == 0 {
		return nil
	}
	mentions := documentMentions(document)
	labels, err := providers.resolve(ctx, mentions)
	if err != nil {
		return err
	}
	p.labels = labels
	if !links || ctx == nil {
		return nil
	}
	p.urls = map[mention]string{}
	for _, pair := range mentions {
		label, resolved := labels[pair.trigger][pair.id]
		if _, checked := p.urls[pair]; !resolved || checked {
			continue
		}
		provider := providers.byTrigger[pair.trigger]
		if provider.url != nil {
			url, err := provider.url(ctx.Clone(), pair.id, label)
			if err != nil {
				return err
			}
			p.urls[pair] = url
		}
	}

	return nil
}

func (p *richParser) reference(node map[string]any, markup bool) string {
	if node["type"] == "rawHtmlMergeTag" {
		value := node["html"].(string)
		if !markup {
			return filament.HTMLString(value).Plain()
		}

		return value
	}
	attributes := node["attrs"].(map[string]any)
	id := attributes["id"].(string)
	text, tag, extra := "", "span", ""
	if node["type"] == "mention" {
		trigger := attributes["char"].(string)
		if !p.forStorage {
			label, resolved := p.labels[trigger][id]
			if !resolved {
				label = id
			}
			text = trigger + label
		}
		if markup {
			extra = ` data-char="` + richEscape.Replace(trigger) + `"`
			if url := p.urls[mention{trigger, id}]; p.configuration.AllowsLink(url) {
				tag = "a"
				extra += ` href="` + richEscape.Replace(url) + `"`
			}
		}
	} else if children, ok := node["content"].([]any); ok {
		text = children[0].(map[string]any)["text"].(string)
	}
	if !markup {
		return text
	}

	return `<` + tag + ` data-type="` + node["type"].(string) + `" data-id="` + richEscape.Replace(id) + `"` + extra + `>` + richEscape.Replace(text) + `</` + tag + `>`
}
