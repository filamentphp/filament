package filament

import (
	"regexp"
	"strings"

	"go.laravel.com/str"
)

type tabLabel[Self Component] struct {
	ComponentBase[Self]
	label       any // Prop[string] or Prop[HTMLString]
	slug        string
	hiddenLabel Prop[bool]
}

func newTabLabel[Self Component](self Self, label []string) tabLabel[Self] {
	base := tabLabel[Self]{ComponentBase: NewComponentBase(self)}
	switch len(label) {
	case 0:
	case 1:
		base.Label(label[0])
	default:
		panic("filament: expected at most one tab label")
	}

	return base
}

// Drop punctuation inside words rather than splitting them into separate words.
var tabPunctuation = regexp.MustCompile(`[^a-zA-Z0-9\s_-]`)

// Label sets plain text, HTML, a callback or a string expression. Only a
// fixed plain-text label supplies a default key.
func (t *tabLabel[Self]) Label[V TextContent](label V) Self {
	t.label = TextContentProp(label)
	t.slug = ""
	if text, ok := any(label).(string); ok {
		text = strings.ReplaceAll(str.ASCII(text), "@", "-at-")
		t.slug = str.Slug(tabPunctuation.ReplaceAllString(text, ""))
	}

	return t.self
}

// WithoutLabel removes the label and any key inferred from it.
func (t *tabLabel[Self]) WithoutLabel() Self {
	t.label = nil
	t.slug = ""

	return t.self
}

// HiddenLabel visually hides the label without removing its accessible name.
func (t *tabLabel[Self]) HiddenLabel[V flagSetting](hidden V) Self {
	t.hiddenLabel = NewProp[bool](hidden)

	return t.self
}

// GetKey returns the explicit key or one inferred from the label and state path.
func (t *tabLabel[Self]) GetKey() string {
	if t.key != "" || t.slug == "" {
		return t.key
	}

	key := t.slug + "::"
	if t.statePath != "" {
		key += t.statePath + "::"
	}

	return key + t.self.Node().Type
}

func (t *tabLabel[Self]) componentBase() *componentSettings {
	settings := t.ComponentBase.componentBase()
	if settings.key != "" || t.slug == "" {
		return settings
	}

	inferred := *settings
	inferred.key = t.GetKey()

	return &inferred
}

func (t *tabLabel[Self]) labelProps() map[string]any {
	props := map[string]any{"label": t.label}
	if hidden, isFixed := t.hiddenLabel.Value(); !isFixed || hidden {
		props["hiddenLabel"] = t.hiddenLabel
	}

	return props
}
