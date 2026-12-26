package schemas

import (
	"encoding/json"
	"errors"
	"fmt"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
)

// Timeline displays entries from multiple sources in chronological order.
type Timeline struct {
	filament.ComponentBase[*Timeline]

	sources []filament.TimelineSource
}

// NewTimeline returns a timeline with the key "timeline".
func NewTimeline() *Timeline {
	timeline := &Timeline{}
	timeline.ComponentBase = filament.NewLeafComponentBase(timeline, "timeline")

	return timeline.Key("timeline")
}

// Sources replaces the streams displayed together on this timeline.
func (t *Timeline) Sources(sources []filament.TimelineSource) *Timeline {
	t.sources = slices.Clone(sources)

	return t
}

// Validate checks that each source has its own method namespace.
func (t *Timeline) Validate() error {
	keys := make(map[string]bool, len(t.sources))
	for _, source := range t.sources {
		key := source.Key()
		if strings.TrimSpace(key) == "" || strings.Contains(key, ":") || keys[key] {
			return errors.Join(t.ComponentBase.Validate(), errors.New("its timeline sources need unique, nonempty keys without colons"))
		}
		keys[key] = true
	}

	return t.ComponentBase.Validate()
}

// Node identifies the timeline without loading entries.
func (*Timeline) Node() filament.Node { return filament.Node{Type: "timeline"} }

// InheritsDisabledState lets source controls follow the surrounding schema.
func (*Timeline) InheritsDisabledState() {}

// Render loads the initial page of each visible source.
func (t *Timeline) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := t.page(ctx, timelineArguments{})
	if err != nil {
		return filament.Node{}, err
	}

	node := t.Node()
	props["disabled"] = false
	node.Props = props

	return node, nil
}

// Methods exposes getTimeline and each source's methods under its key.
func (t *Timeline) Methods() map[string]filament.Method {
	methods := map[string]filament.Method{"getTimeline": filament.NewMethod(t.page)}
	for _, source := range t.sources {
		for name, method := range source.Methods() {
			methods[source.Key()+":"+name] = method
		}
	}

	return methods
}

// TimelineSource is internal to Filament components. It finds a link's original
// source by key, or nil if it is no longer registered.
func (t *Timeline) TimelineSource(key string) filament.TimelineSource {
	for _, source := range t.sources {
		if source.Key() == key {
			return source
		}
	}

	return nil
}

// ResolveDatabaseNotification lets the original source reauthorize its reference.
func (t *Timeline) ResolveDatabaseNotification(ctx *filament.Context, componentKey, sourceKey string, reference json.RawMessage) (*filament.Notification, error) {
	resolver, ok := t.TimelineSource(sourceKey).(interface {
		ResolveDatabaseNotification(*filament.Context, string, string, json.RawMessage) (*filament.Notification, error)
	})
	if !ok {
		return nil, nil
	}

	return resolver.ResolveDatabaseNotification(ctx, componentKey, sourceKey, reference)
}

// ProvidedSurfaces adds the surfaces its sources open, such as the review of a proposal.
func (t *Timeline) ProvidedSurfaces() (map[string]filament.Surface, error) {
	surfaces := map[string]filament.Surface{}
	for _, source := range t.sources {
		provider, ok := source.(interface {
			Surfaces() map[string]filament.Surface
		})
		if !ok {
			continue
		}
		for name, surface := range provider.Surfaces() {
			if surfaces[name] != nil {
				return nil, fmt.Errorf("filament: the timeline surface %q is already registered", name)
			}
			surfaces[name] = surface
		}
	}

	return surfaces, nil
}

type timelineArguments struct {
	Cursors map[string]string `json:"cursors,omitempty"`
	Focus   *struct {
		Source string `json:"source"`
		ID     string `json:"id"`
	} `json:"focus"`
}

func (t *Timeline) page(ctx *filament.Context, arguments timelineArguments) (map[string]any, error) {
	sources := make([]map[string]any, 0, len(t.sources))
	for _, source := range t.sources {
		key := source.Key()
		var cursor, focus *string
		if value, ok := arguments.Cursors[key]; ok {
			cursor = &value
		}
		if arguments.Focus != nil && arguments.Focus.Source == key {
			focus = &arguments.Focus.ID
		}

		page, err := source.Page(ctx.Clone(), cursor, focus)
		if err != nil {
			return nil, err
		}
		if page == nil {
			continue
		}

		props := page.Props
		if props == nil {
			props = map[string]any{}
		}
		entries := make([]map[string]any, len(page.Entries))
		for index, entry := range page.Entries {
			if entry.Data == nil {
				entry.Data = map[string]any{}
			}
			entries[index] = map[string]any{"id": entry.ID, "occurredAt": entry.OccurredAt, "data": entry.Data}
		}
		sources = append(sources, map[string]any{
			"key": key, "type": source.Type(), "props": props, "entries": entries, "nextCursor": page.NextCursor,
		})
	}

	return map[string]any{"sources": sources}, nil
}
