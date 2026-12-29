package forms

import (
	"iter"
	"maps"
	"net/http"
	"regexp"
	"strconv"
	"strings"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/web"
)

var (
	invalidImageID  = regexp.MustCompile(`^\p{Z}|\p{Z}$|[\p{Cc}\x{FEFF}\x{FFFD}]`)
	invalidImageURL = regexp.MustCompile(`[\p{Cc}\p{Z}\\]|^//`)
	imageScheme     = regexp.MustCompile(`^[^:/?#]*:`)
	imageHTTP       = regexp.MustCompile(`(?i)^https?://[^/?#]+`)
	imageAlt        = strings.NewReplacer("\r\n", "\n", "\r", "\n", "\x00", "\uFFFD")
)

// Never trim or repair an ID into a different attachment.
func validImageID(id string) bool {
	return id != "" && !invalidImageID.MatchString(id)
}

func imageAttributes(id string, attributes map[string]any) map[string]any {
	alt, _ := attributes["alt"].(string)
	alt = imageAlt.Replace(strings.ToValidUTF8(alt, "\uFFFD"))
	if utf8.RuneCountInString(alt) > 1000 {
		alt = string([]rune(alt)[:1000])
	}
	image := map[string]any{"id": id, "alt": alt}
	if width := richNumber(attributes["width"], 1, 10000, 0); width != 0 {
		image["width"] = width
	}

	return image
}

// Visit only canonical image nodes, never IDs embedded in unrelated attributes.
func richImages(document map[string]any) iter.Seq2[string, map[string]any] {
	return func(yield func(string, map[string]any) bool) {
		var visit func(map[string]any) bool
		visit = func(node map[string]any) bool {
			if node["type"] == "image" {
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

func attachmentDenied(err error) bool {
	switch web.StatusOf(err) {
	case http.StatusForbidden, http.StatusNotFound, http.StatusUnprocessableEntity:
		return true
	}

	return false
}

func (c *RichContent) imagePreviews(ctx *filament.Context, document map[string]any) (map[string]string, error) {
	if ctx == nil || c.upload == nil {
		return nil, nil
	}
	policy := c.upload.ForAttachments(func(*filament.Context) (bool, error) { return false, nil })
	previews := map[string]string{}
	for id := range richImages(document) {
		if _, checked := previews[id]; checked || strings.HasPrefix(id, "tmp:") {
			continue
		}
		url, err := policy.ResolveAttachmentURL(ctx, id)
		if err != nil && !attachmentDenied(err) {
			return nil, err
		}
		if err != nil || !utf8.ValidString(url) || invalidImageURL.MatchString(url) || imageScheme.MatchString(url) && !imageHTTP.MatchString(url) {
			url = ""
		}
		previews[id] = url
	}
	maps.DeleteFunc(previews, func(_, url string) bool { return url == "" })

	return previews, nil
}

func storedImagePrefix(id string) string {
	return `<img data-id="` + richEscape.Replace(id) + `"`
}

func (p *richParser) imageHTML(attributes map[string]any) string {
	id := attributes["id"].(string)
	alt := richEscape.Replace(attributes["alt"].(string))
	var prefix string
	if p.forStorage {
		prefix = storedImagePrefix(id)
	} else if url := p.previews[id]; url != "" {
		prefix = `<img src="` + richEscape.Replace(url) + `"`
	} else {
		return alt
	}
	var width string
	if pixels, ok := attributes["width"].(int); ok {
		width = ` width="` + strconv.Itoa(pixels) + `"`
	}

	return prefix + ` alt="` + alt + `"` + width + `>`
}
