package app

import (
	"html"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type QuoteBlock struct{}

var _ forms.RichContentCustomBlock = QuoteBlock{}

func (QuoteBlock) ID() string { return "quote" }

func (QuoteBlock) Icon() string { return filament.HeroiconOutlinedChatBubbleLeftRight }

func (QuoteBlock) ConfigureEditorAction(action *actions.Action) *actions.Action {
	return action.Schema([]filament.Component{
		forms.NewTextarea("quote").Required(true).MaxLength(500),
		forms.NewTextInput("author").Required(true).MaxLength(100),
	})
}

func (b QuoteBlock) ToPreviewHTML(config map[string]any) string {
	return b.ToHTML(config, nil)
}

func (QuoteBlock) ShouldApplyProseStylingToPreview(map[string]any) bool { return true }

func (QuoteBlock) ToHTML(config, _ map[string]any) string {
	quote, _ := config["quote"].(string)
	author, _ := config["author"].(string)
	lines := strings.ReplaceAll(html.EscapeString(quote), "\n", "<br>\n")

	return "<blockquote><p>" + lines + "</p><cite>" + html.EscapeString(author) + "</cite></blockquote>"
}
