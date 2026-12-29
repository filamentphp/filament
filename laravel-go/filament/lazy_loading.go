package filament

import (
	"context"
	"slices"
	"strings"
)

const maxLoadedSchemas = 500

type lazyLoading struct {
	Target           string           `json:"target"`
	RelativeKey      string           `json:"relativeKey,omitempty"`
	Placeholder      *string          `json:"placeholder,omitempty"`
	Fields           []string         `json:"fields,omitempty"`
	TypedCollections []string         `json:"typedCollections,omitempty"`
	Entry            *lazyLoadedEntry `json:"entry,omitempty"`
	Group            string           `json:"group,omitempty"`
	// key replaces the component's key on its placeholder.
	key string
	// body is whether a deferred entry's own child schema is deferred too.
	body bool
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

func (t *tree) schemaContext(ctx *Context, index int) *Context {
	entry := &t.entries[index]
	if entry.item == "" {
		return ctx
	}
	ctx = ctx.Inside(entry.item)
	if path := t.entries[entry.parent].field.ItemDataPath(); path != "" {
		ctx = ctx.Inside(path)
	}

	return ctx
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
	ctx = t.schemaContext(ctx, index)
	loading := &lazyLoading{Target: "component"}
	settings := settingsOf(entry.component)
	meta, err := lazyStateContext(ctx, entry)
	if err != nil {
		return nil, err
	}
	if deferred, err := t.stateDeferred(meta, index); err != nil {
		return nil, err
	} else if deferred {
		if loading.Entry, err = entry.component.(lazyStateEntry).lazyLoadedEntry(meta); err != nil {
			return nil, err
		}
		if group := settings.lazyState.group; group != nil {
			if loading.Group, err = lazyStateGroupDigest(meta, group); err != nil {
				return nil, err
			}
			if entry.entryScope.displayItem {
				resultKey, err := lazyStateResultKey(meta, entry.component.(lazyStateEntry), settings)
				if err != nil {
					return nil, err
				}
				loading.key = entry.key + resultKeySuffix(resultKey)
			}
		}
		if entry.lazySchema != nil {
			if loading.body, err = entry.lazySchema.lazyLoaded.Resolve(ctx); err != nil {
				return nil, err
			}
		}
	} else if loading.Target, err = entry.lazyTarget(ctx); err != nil || loading.Target == "" {
		return nil, err
	} else if loading.Target == "component" && strings.Contains(settings.key, ".") {
		loading.RelativeKey = settings.key
	}
	var placeholder Prop[*HTMLString]
	if loading.Target == "schema" {
		placeholder = entry.lazySchema.loadingPlaceholder
	} else {
		placeholder = settings.lazyLoadingPlaceholder
	}
	if loading.Target == "schema" || loading.body {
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
				if t.entries[field].field.ItemIdentity() == "type" {
					loading.TypedCollections = append(loading.TypedCollections, t.entries[field].path)
				}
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

func (t *tree) load(ctx context.Context, key string, arguments map[string]any, state *FormState) (response methodResponse, ok bool, err error) {
	keys, digest, grouped, err := lazyStateRequest(ctx, key, arguments)
	if err != nil {
		return response, true, err
	}
	targets := map[string]loadTarget{}
	if err := t.loadTargets(ctx, keys, state, targets); err != nil {
		return response, true, err
	}
	if grouped {
		nodes, ok, err := loadGroup(keys, digest, targets, nil)
		response.Result = nodes

		return response, ok, err
	}

	target, found := targets[key]
	if !found || target.result != "" {
		return response, false, nil
	}
	tree, index := target.tree, target.index
	if usable, _, err := tree.usable(target.ctx, index, target.state, false); !usable {
		return response, err != nil, err
	}
	here, err := tree.contextAround(target.ctx, index, target.state)
	if err != nil {
		return response, true, err
	}
	meta, err := lazyStateContext(here, &tree.entries[index])
	if err != nil {
		return response, true, err
	}
	// A grouped entry loads only with its group.
	if deferred, err := tree.stateDeferred(meta, index); err != nil || deferred && settingsOf(tree.entries[index].component).lazyState.group != nil {
		return response, err != nil, err
	} else if !deferred {
		if target, err := tree.entries[index].lazyTarget(tree.schemaContext(here, index)); err != nil || target == "" {
			return response, err != nil, err
		}
	}
	response.Result, err = tree.render(target.ctx, index, target.state, &targetRead{})

	return response, true, err
}
