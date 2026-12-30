package forms

import (
	"cmp"
	"errors"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// MergeTag is a picker option. Label defaults to ID.
type MergeTag struct {
	ID    string `json:"id"`
	Label string `json:"label"`
}

// MergeTags replaces the shared picker options. A nil callback result inherits
// them and an empty slice disables the picker.
func (r *RichEditor) MergeTags[V []MergeTag | func(*filament.Context) ([]MergeTag, error)](tags V) *RichEditor {
	r.mergeTags = filament.NewProp[[]MergeTag](tags)

	return r
}

// WithoutMergeTags restores the shared picker options.
func (r *RichEditor) WithoutMergeTags() *RichEditor {
	r.mergeTags = filament.Prop[[]MergeTag]{}

	return r
}

// NoMergeTagSearchResultsMessage sets the message when no merge tags match.
func (r *RichEditor) NoMergeTagSearchResultsMessage[V filament.TextContent](message V) *RichEditor {
	r.noMergeTagSearchResults = filament.TextContentProp(message)

	return r
}

// WithoutNoMergeTagSearchResultsMessage restores the translated message.
func (r *RichEditor) WithoutNoMergeTagSearchResultsMessage() *RichEditor {
	r.noMergeTagSearchResults = nil

	return r
}

// Mentions replaces the shared providers. A nil callback result inherits them
// and an empty slice disables mentions.
func (r *RichEditor) Mentions[V []*MentionProvider | func(*filament.Context) ([]*MentionProvider, error)](providers V) *RichEditor {
	r.mentions = filament.NewProp[[]*MentionProvider](providers)

	return r
}

// WithoutMentions restores the shared providers.
func (r *RichEditor) WithoutMentions() *RichEditor {
	r.mentions = filament.Prop[[]*MentionProvider]{}

	return r
}

func (r *RichEditor) resolveMergeTags(ctx *filament.Context) ([]MergeTag, error) {
	labels, fixed := r.mergeTags.Value()
	if !fixed {
		if ctx == nil {
			return nil, nil
		}
		var err error
		labels, err = r.mergeTags.Resolve(ctx)
		if err != nil {
			return nil, err
		}
	}
	var tags []MergeTag
	positions := map[string]int{}
	add := func(tag MergeTag) {
		tag.Label = cmp.Or(tag.Label, tag.ID)
		if index, exists := positions[tag.ID]; exists {
			tags[index] = tag
			return
		}
		positions[tag.ID] = len(tags)
		tags = append(tags, tag)
	}
	if labels == nil {
		for _, tag := range r.content.mergeTags {
			add(MergeTag{ID: tag.id})
		}
		labels = r.content.mergeTagLabels
	}
	for _, tag := range labels {
		add(tag)
	}

	return tags, nil
}

func (r *RichEditor) resolveReferences(ctx *filament.Context, includeTags bool) (mentionProviders, []MergeTag, error) {
	local, fixed := r.mentions.Value()
	var err error
	if !fixed {
		if ctx == nil {
			return mentionProviders{}, nil, nil
		}
		local, err = r.mentions.Resolve(ctx)
		if err != nil {
			return mentionProviders{}, nil, err
		}
	}
	providers := r.content.mentions
	if local != nil {
		providers, err = registerMentions(local)
		if err != nil {
			return mentionProviders{}, nil, err
		}
	}

	// Mention lookups only need the picker if both could claim its trigger.
	usesMergeTrigger := providers.byTrigger["{{"] != nil
	if !includeTags && !usesMergeTrigger {
		return providers, nil, nil
	}
	tags, err := r.resolveMergeTags(ctx)
	if err != nil {
		return mentionProviders{}, nil, err
	}
	if usesMergeTrigger && len(tags) > 0 {
		return mentionProviders{}, nil, errors.New(`filament: mention triggers must be unique; "{{" is used by merge tags`)
	}

	return providers, tags, nil
}

func (r *RichEditor) mentionSearchResults(ctx *filament.Context, arguments map[string]any) ([]MentionItem, error) {
	trigger, _ := arguments["triggerCharacter"].(string)
	search, ok := arguments["search"].(string)
	if !validRichID(trigger) || !ok {
		return nil, wire.InvalidArguments("arguments", localization.Get(ctx, "filament-forms::validation.items.invalid_arguments"))
	}
	providers, _, err := r.resolveReferences(ctx, false)
	if err != nil {
		return nil, err
	}

	return providers.byTrigger[trigger].searchResults(ctx, search)
}

func (r *RichEditor) mentionLabels(ctx *filament.Context, arguments map[string]any) (map[string]map[string]string, error) {
	items, ok := arguments["mentions"].([]any)
	if !ok || len(items) > maxLabels {
		return nil, wire.InvalidArguments("arguments", localization.Get(ctx, "filament-forms::validation.items.invalid_arguments"))
	}
	mentions := make([]mention, len(items))
	for index, value := range items {
		item, _ := value.(map[string]any)
		trigger, _ := item["triggerCharacter"].(string)
		id, _ := item["id"].(string)
		if !validRichID(trigger) || !validRichID(id) {
			return nil, wire.InvalidArguments("arguments", localization.Get(ctx, "filament-forms::validation.items.invalid_arguments"))
		}
		mentions[index] = mention{trigger, id}
	}
	providers, _, err := r.resolveReferences(ctx, false)
	if err != nil {
		return nil, err
	}

	return providers.resolve(ctx, mentions)
}

func (r *RichEditor) validateMentions(ctx *filament.Context, parser *richParser, document map[string]any, field filament.ResolvedField) (string, error) {
	if field.ResolveInitialValue == nil {
		return "", nil
	}
	mentions := documentMentions(document)
	if len(mentions) == 0 {
		return "", nil
	}
	providers, _, err := r.resolveReferences(ctx, false)
	if err != nil {
		return "", err
	}
	labels, err := providers.resolve(ctx, mentions)
	if err != nil {
		return "", err
	}

	// An unavailable mention may move but cannot occur more often than at fill.
	var remaining map[mention]int
	for _, pair := range mentions {
		if _, resolved := labels[pair.trigger][pair.id]; resolved {
			continue
		}
		if remaining == nil {
			initial, err := field.ResolveInitialValue()
			if err != nil {
				return "", err
			}
			remaining = map[mention]int{}
			for _, original := range documentMentions(parser.document(initial)) {
				remaining[original]++
			}
		}
		if remaining[pair] == 0 {
			return field.ValidationMessage("mention", localization.Get(ctx, "filament-forms::validation.rich_editor.mention")), nil
		}
		remaining[pair]--
	}

	return "", nil
}
