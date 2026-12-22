package filament

import (
	"context"
	"slices"
)

const maxLoadedSchemas = 500

type lazyLoading struct {
	Target      string   `json:"target"`
	Placeholder *string  `json:"placeholder,omitempty"`
	Fields      []string `json:"fields,omitempty"`
}

type loadingPlaceholderContent interface {
	HTMLString | func(ctx *Context) (HTMLString, error) | func(ctx *Context) (*HTMLString, error)
}

func loadingPlaceholderSetting[V loadingPlaceholderContent](placeholder V) Prop[*HTMLString] {
	switch placeholder := any(placeholder).(type) {
	case HTMLString:
		return fixed(&placeholder)
	case func(ctx *Context) (HTMLString, error):
		if placeholder == nil {
			panic("filament: a loading placeholder takes a callback, not nil")
		}

		return NewProp[*HTMLString](func(ctx *Context) (*HTMLString, error) {
			markup, err := placeholder(ctx)

			return &markup, err
		})
	default:
		return NewProp[*HTMLString](placeholder)
	}
}

func (s *Schema) hasLazyLoadingConfiguration() bool {
	return s != nil && (s.lazyLoaded.value || s.lazyLoaded.dynamic())
}

func (c *componentSettings) hasLazyLoadingConfiguration() bool {
	return c != nil && (c.lazyLoaded.value || c.lazyLoaded.dynamic())
}

// A named slot already renders independently of its owner's body.
func (t *tree) lazyAncestors(index int) []int {
	ancestors := t.ancestors(index)
	owners := ancestors[:0]
	for _, ancestor := range ancestors {
		if _, named := t.entries[index].component.(*slot); !named && t.entries[ancestor].lazySchema != nil {
			owners = append(owners, ancestor)
		}
		index = ancestor
	}

	return owners
}

func (t *tree) revealLazyAncestors(index int, only map[string]bool) {
	for _, ancestor := range t.lazyAncestors(index) {
		owner := &t.entries[ancestor]
		if only == nil || only[owner.key] {
			owner.lazySchema = nil
		}
	}
}

func (e *entry) lazyTarget(ctx *Context) (string, error) {
	if settings := settingsOf(e.component); settings.hasLazyLoadingConfiguration() {
		if lazy, err := settings.lazyLoaded.Resolve(ctx); err != nil || lazy {
			return "component", err
		}
	}
	if e.lazySchema != nil {
		if lazy, err := e.lazySchema.lazyLoaded.Resolve(ctx); err != nil || lazy {
			return "schema", err
		}
	}

	return "", nil
}

func (t *tree) lazyLoading(ctx *Context, index int) (*lazyLoading, error) {
	entry := &t.entries[index]
	target, err := entry.lazyTarget(ctx)
	if err != nil || target == "" {
		return nil, err
	}
	loading := &lazyLoading{Target: target}
	placeholder := settingsOf(entry.component).lazyLoadingPlaceholder
	if target == "schema" {
		placeholder = entry.lazySchema.loadingPlaceholder

		// Keep draft values and let validation errors reveal deferred fields.
		for _, field := range t.fieldIndexes {
			if !slices.Contains(t.lazyAncestors(field), index) {
				continue
			}
			hidden, err := t.schemaHidden(ctx, field, ctx.State)
			if err != nil {
				return nil, err
			}
			if !hidden {
				loading.Fields = append(loading.Fields, t.entries[field].path)
			}
		}
	}
	markup, err := placeholder.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if markup != nil {
		loading.Placeholder = new(string(*markup))
	}

	return loading, nil
}

func (t *tree) load(ctx context.Context, key string, state *FormState) (response methodResponse, ok bool, err error) {
	index := t.indexOf(key)
	if index < 0 {
		return response, false, nil
	}
	if usable, _, err := t.usable(ctx, index, state, false); !usable {
		return response, err != nil, err
	}
	here, err := t.contextAround(ctx, index, state)
	if err != nil {
		return response, true, err
	}
	if target, err := t.entries[index].lazyTarget(here); err != nil || target == "" {
		return response, err != nil, err
	}
	response.Result, err = t.render(ctx, index, state, &targetRead{})

	return response, true, err
}
