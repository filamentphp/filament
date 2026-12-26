package filament

import (
	"context"
	"fmt"
	"slices"
	"strings"

	"go.laravel.com/model"
	"go.laravel.com/str"
)

// ListTab filters the resource table on a [NewListRecords] page.
type ListTab struct {
	key, list       string
	modify          any
	label           Prop[string]
	icon            Prop[string]
	iconPosition    Prop[IconPosition]
	hasBadge        Prop[bool]
	extraAttributes []Prop[map[string]string]
}

// NewListTab derives the label from the key used in the URL.
func NewListTab(key string) *ListTab {
	label := str.UpperFirst(strings.ReplaceAll(strings.ReplaceAll(key, "_", " "), "-", " "))

	return &ListTab{key: key, label: fixed(label)}
}

// List selects a named resource list instead of the default list.
func (t *ListTab) List(name string) *ListTab {
	t.list = name

	return t
}

// ModifyQueryUsing narrows the selected list using the resource's model.
func (t *ListTab) ModifyQueryUsing[T any](modify func(ctx context.Context, query *model.Builder[T]) *model.Builder[T]) *ListTab {
	if modify == nil {
		panic("filament: ModifyQueryUsing takes a callback, not nil")
	}
	t.modify = modify

	return t
}

// Label replaces the label inferred from the key.
func (t *ListTab) Label[V textSetting](label V) *ListTab {
	t.label = NewProp[string](label)

	return t
}

// Icon displays an icon beside the label.
func (t *ListTab) Icon[V textSetting](icon V) *ListTab {
	t.icon = NewProp[string](icon)

	return t
}

// IconPosition places the icon before or after the label.
func (t *ListTab) IconPosition[V IconPosition | func(*Context) (IconPosition, error) | Expression[IconPosition]](position V) *ListTab {
	t.iconPosition = NewProp[IconPosition](position)

	return t
}

// Badge loads the tab's record count after the page renders, before table filters.
func (t *ListTab) Badge() *ListTab { return t.BadgeWhen(true) }

// BadgeWhen loads the count only when the condition holds.
func (t *ListTab) BadgeWhen[V bool | func(*Context) (bool, error)](condition V) *ListTab {
	t.hasBadge = NewProp[bool](condition)

	return t
}

// ExtraAttributes replaces the tab's additional HTML attributes.
func (t *ListTab) ExtraAttributes[V map[string]string | func(*Context) (map[string]string, error)](attributes V) *ListTab {
	t.extraAttributes = []Prop[map[string]string]{attributeSetting(attributes)}

	return t
}

// MergeExtraAttributes adds to the tab's earlier attributes.
func (t *ListTab) MergeExtraAttributes[V map[string]string | func(*Context) (map[string]string, error)](attributes V) *ListTab {
	t.extraAttributes = append(slices.Clip(t.extraAttributes), attributeSetting(attributes))

	return t
}

func (t *ListTab) props(ctx *Context) (map[string]any, error) {
	label, err := t.label.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	props := map[string]any{"key": t.key, "label": label}
	icon, err := t.icon.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if icon != "" {
		props["icon"] = icon
	}
	position, err := t.iconPosition.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if position != "" {
		if position != IconPositionBefore && position != IconPositionAfter {
			return nil, fmt.Errorf("filament: unsupported tab icon position %q", position)
		}
		props["iconPosition"] = position
	}
	badge, err := t.hasBadge.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if badge {
		props["hasBadge"] = true
	}
	attributes, err := resolveAttributes(ctx, t.extraAttributes)
	if err != nil {
		return nil, err
	}
	if attributes != nil {
		props["extraAttributes"] = attributes
	}

	return props, nil
}
