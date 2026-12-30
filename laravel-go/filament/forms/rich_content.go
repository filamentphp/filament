package forms

import (
	"slices"
	"strings"
	"unicode"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go"
)

var richLinkProtocols = []string{"http", "https", "mailto", "tel"}

// RichContent shares storage, links, colors and extensions between editors and renderers.
type RichContent struct {
	json           bool
	upload         *filament.Upload
	protocols      []string
	colors         []TextColor
	customColors   bool
	plugins        []RichContentPlugin
	blocks         customBlocks
	mentions       mentionProviders
	mergeTags      []MergeTagValue
	mergeTagLabels []MergeTag
}

// NewRichContent defaults to HTML and the supported link protocols.
func NewRichContent() *RichContent {
	return &RichContent{protocols: richLinkProtocols, colors: DefaultTextColors()}
}

// JSON submits a TipTap document instead of HTML.
func (c *RichContent) JSON(condition bool) *RichContent {
	c.json = condition

	return c
}

// IsJSON reports whether editors inherit JSON storage.
func (c *RichContent) IsJSON() bool { return c.json }

// Upload sets the policy shared by editors and readers of image attachments.
func (c *RichContent) Upload(policy *filament.Upload) *RichContent {
	if policy == nil {
		panic("filament: Upload takes a policy, not nil")
	}
	c.upload = policy

	return c
}

// WithoutUpload removes the shared image policy.
func (c *RichContent) WithoutUpload() *RichContent {
	c.upload = nil

	return c
}

// LinkProtocols restricts links to a subset of http, https, mailto and tel.
// Relative links remain available even with an empty list.
func (c *RichContent) LinkProtocols(protocols []string) *RichContent {
	c.protocols = []string{}
	for _, protocol := range richLinkProtocols {
		if slices.Contains(protocols, protocol) {
			c.protocols = append(c.protocols, protocol)
		}
	}

	return c
}

// AllowsLink reports whether a URL can be used in this content.
func (c *RichContent) AllowsLink(url string) bool {
	if url == "" || !utf8.ValidString(url) || strings.HasPrefix(url, "//") || strings.ContainsAny(url, " \\") || strings.IndexFunc(url, unicode.IsControl) >= 0 {
		return false
	}

	end := strings.IndexAny(url, ":/?#")
	if end < 0 || url[end] != ':' {
		return true
	}
	protocol := url[:end]
	for _, letter := range protocol {
		if letter > unicode.MaxASCII {
			return false
		}
	}

	return slices.Contains(c.protocols, strings.ToLower(protocol))
}

// Renderer reads HTML or a decoded TipTap document using this configuration.
func (c *RichContent) Renderer(value any) *RichContentRenderer {
	return (&RichContentRenderer{value: value}).RichContent(c)
}

func validRichID(id string) bool {
	return validRichAttributeText(id) && strings.TrimSpace(id) != "" && !strings.ContainsRune(id, '\uFFFD')
}
