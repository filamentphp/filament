package forms

import (
	"errors"
	"regexp"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

// MentionItem is an ordered suggestion. The ID, not the label, is stored.
type MentionItem struct {
	ID    string `json:"id"`
	Label string `json:"label"`
}

// MentionProvider supplies suggestions and resolves IDs for one exact trigger.
type MentionProvider struct {
	trigger                               string
	items                                 filament.Prop[[]MentionItem]
	attributes                            filament.Prop[map[string]string]
	search                                func(*filament.Context, string) ([]MentionItem, error)
	labels                                func(*filament.Context, []string) (map[string]string, error)
	url                                   func(*filament.Context, string, string) (string, error)
	noItems, noResults, searching, prompt *string
}

// NewMentionProvider starts a provider for a trigger such as "@" or "@@".
func NewMentionProvider(char string) *MentionProvider {
	return &MentionProvider{trigger: char}
}

// Items sends all options to the editor for local filtering.
func (p *MentionProvider) Items[V []MentionItem | func(*filament.Context) ([]MentionItem, error)](items V) *MentionProvider {
	p.items = filament.NewProp[[]MentionItem](items)

	return p
}

// GetSearchResultsUsing searches on the server. Search results do not authorize a mention.
func (p *MentionProvider) GetSearchResultsUsing(search func(ctx *filament.Context, search string) ([]MentionItem, error)) *MentionProvider {
	p.search = search

	return p
}

// WithoutGetSearchResultsUsing restores local filtering of Items.
func (p *MentionProvider) WithoutGetSearchResultsUsing() *MentionProvider {
	p.search = nil

	return p
}

// GetLabelsUsing returns only the IDs the current user may reference, in batches of up to 100.
func (p *MentionProvider) GetLabelsUsing(labels func(ctx *filament.Context, ids []string) (map[string]string, error)) *MentionProvider {
	p.labels = labels

	return p
}

// WithoutGetLabelsUsing uses Items to resolve and validate IDs again.
func (p *MentionProvider) WithoutGetLabelsUsing() *MentionProvider {
	p.labels = nil

	return p
}

// URL links a resolved mention when rendering HTML. Return an empty string for no link.
func (p *MentionProvider) URL(url func(ctx *filament.Context, id, label string) (string, error)) *MentionProvider {
	p.url = url

	return p
}

// WithoutURL renders resolved mentions without links.
func (p *MentionProvider) WithoutURL() *MentionProvider {
	p.url = nil

	return p
}

// ExtraAttributes sets presentation attributes on mentions in the editor only.
func (p *MentionProvider) ExtraAttributes[V map[string]string | func(*filament.Context) (map[string]string, error)](attributes V) *MentionProvider {
	p.attributes = filament.NewProp[map[string]string](attributes)

	return p
}

// NoItemsMessage sets the message for an empty list of options.
func (p *MentionProvider) NoItemsMessage(message string) *MentionProvider {
	p.noItems = &message

	return p
}

// WithoutNoItemsMessage restores the translated empty list message.
func (p *MentionProvider) WithoutNoItemsMessage() *MentionProvider {
	p.noItems = nil

	return p
}

// NoSearchResultsMessage sets the message for a search with no matches.
func (p *MentionProvider) NoSearchResultsMessage(message string) *MentionProvider {
	p.noResults = &message

	return p
}

// WithoutNoSearchResultsMessage restores the translated no matches message.
func (p *MentionProvider) WithoutNoSearchResultsMessage() *MentionProvider {
	p.noResults = nil

	return p
}

// SearchingMessage sets the message shown while waiting for results.
func (p *MentionProvider) SearchingMessage(message string) *MentionProvider {
	p.searching = &message

	return p
}

// WithoutSearchingMessage restores the translated search progress message.
func (p *MentionProvider) WithoutSearchingMessage() *MentionProvider {
	p.searching = nil

	return p
}

// SearchPrompt sets the hint shown before the user starts typing.
func (p *MentionProvider) SearchPrompt(message string) *MentionProvider {
	p.prompt = &message

	return p
}

// WithoutSearchPrompt restores the translated search prompt.
func (p *MentionProvider) WithoutSearchPrompt() *MentionProvider {
	p.prompt = nil

	return p
}

var mentionAttribute = regexp.MustCompile(`^(?:class|title|role|lang|dir|(?:aria|data)-[a-z0-9_-]+)$`)

func (p *MentionProvider) props(ctx *filament.Context) (map[string]any, error) {
	items, err := p.items.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if items == nil {
		items = []MentionItem{}
	}
	message := func(value *string, key string) string {
		if value != nil {
			return *value
		}

		return localization.Get(ctx, "filament-forms::components.rich_editor.mentions."+key)
	}
	props := map[string]any{
		"triggerCharacter": p.trigger, "items": items, "isSearchable": p.search != nil,
		"noOptionsMessage":       message(p.noItems, "no_options_message"),
		"noSearchResultsMessage": message(p.noResults, "no_search_results_message"),
		"searchingMessage":       message(p.searching, "searching_message"),
		"searchPrompt":           message(p.prompt, "search_prompt"),
	}
	if p.labels != nil {
		props["hasDynamicLabels"] = true
	}
	attributes, err := p.attributes.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	clean := map[string]any{}
	for name, value := range attributes {
		switch name {
		case "data-id", "data-type", "data-char", "data-label":
			continue
		}
		if mentionAttribute.MatchString(name) {
			clean[name] = value
			if value == "" {
				clean[name] = true
			}
		}
	}
	if len(clean) > 0 {
		props["extraAttributes"] = clean
	}

	return props, nil
}

func (p *MentionProvider) searchResults(ctx *filament.Context, search string) ([]MentionItem, error) {
	results := []MentionItem{}
	if p == nil {
		return results, nil
	}
	if p.search != nil {
		items, err := p.search(ctx.Clone(), search)

		return append(results, items...), err
	}
	items, err := p.items.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	search = strings.ToLower(search)
	blank := strings.TrimSpace(search) == ""
	for _, item := range items {
		if blank || strings.Contains(strings.ToLower(item.Label), search) {
			results = append(results, item)
		}
	}

	return results, nil
}

type mentionProviders struct {
	order     []*MentionProvider
	byTrigger map[string]*MentionProvider
}

func registerMentions(providers []*MentionProvider) (mentionProviders, error) {
	registered := mentionProviders{order: slices.Clone(providers), byTrigger: make(map[string]*MentionProvider, len(providers))}
	for _, provider := range providers {
		if provider == nil || !validRichID(provider.trigger) || registered.byTrigger[provider.trigger] != nil {
			return mentionProviders{}, errors.New("filament: each mention provider needs a unique, non-empty trigger character")
		}
		registered.byTrigger[provider.trigger] = provider
	}

	return registered, nil
}

type mention struct{ trigger, id string }

func documentMentions(document map[string]any) []mention {
	var mentions []mention
	for id, attributes := range richNodesByID(document, "mention") {
		mentions = append(mentions, mention{attributes["char"].(string), id})
	}

	return mentions
}

func (m mentionProviders) resolve(ctx *filament.Context, mentions []mention) (map[string]map[string]string, error) {
	seen := map[mention]bool{}
	groups := map[string][]string{}
	var triggers []string
	for _, pair := range mentions {
		if seen[pair] || m.byTrigger[pair.trigger] == nil {
			continue
		}
		seen[pair] = true
		if groups[pair.trigger] == nil {
			triggers = append(triggers, pair.trigger)
		}
		groups[pair.trigger] = append(groups[pair.trigger], pair.id)
	}

	labels := map[string]map[string]string{}
	for _, trigger := range triggers {
		provider := m.byTrigger[trigger]
		requested := map[string]string{}
		labels[trigger] = requested
		if provider.labels == nil {
			items, fixed := provider.items.Value()
			if !fixed && ctx != nil {
				var err error
				items, err = provider.items.Resolve(ctx)
				if err != nil {
					return nil, err
				}
			}
			for _, item := range items {
				if seen[mention{trigger, item.ID}] {
					requested[item.ID] = item.Label
				}
			}

			continue
		}
		if ctx == nil {
			continue
		}
		for batch := range slices.Chunk(groups[trigger], maxLabels) {
			values, err := provider.labels(ctx.Clone(), slices.Clone(batch))
			if err != nil {
				return nil, err
			}
			for _, id := range batch {
				if label, ok := values[id]; ok {
					requested[id] = label
				}
			}
		}
	}

	return labels, nil
}
