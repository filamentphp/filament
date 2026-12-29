package filament

import (
	"cmp"
	"context"
	"fmt"
	"slices"
	"strings"
)

type navigationGroup struct {
	Label       string            `json:"label,omitempty"`
	Icon        string            `json:"icon,omitempty"`
	Collapsible *bool             `json:"collapsible,omitempty"`
	Collapsed   bool              `json:"collapsed,omitzero"`
	Items       []*navigationItem `json:"items"`
	sort        int
}

// Only request-local items hold resolved settings and the merged children.
type navigationItem struct {
	Label           string            `json:"label"`
	Key             string            `json:"key,omitempty"`
	URL             string            `json:"url,omitempty"`
	Custom          bool              `json:"custom,omitzero"`
	OpenURLInNewTab bool              `json:"openUrlInNewTab,omitzero"`
	Icon            string            `json:"icon,omitempty"`
	Active          bool              `json:"active"`
	Badge           string            `json:"badge,omitempty"`
	BadgeColor      Color             `json:"badgeColor,omitempty"`
	BadgeTooltip    string            `json:"badgeTooltip,omitempty"`
	ExtraAttributes map[string]any    `json:"extraAttributes,omitempty"`
	ChildItems      []*navigationItem `json:"childItems,omitempty"`
	settings        *NavigationItem
	page            *Page
	sort            int
	group, parent   string
}

func (p *Panel) navigation(ctx context.Context, current *Page) ([]navigationGroup, error) {
	here := newContext(ctx, nil)
	items := make([]*navigationItem, 0, len(p.navigationItems)+len(p.pages))
	for _, custom := range p.navigationItems {
		item, err := custom.resolve(here)
		if err != nil {
			return nil, err
		}
		if item == nil {
			continue
		}
		item.group, err = custom.group.Resolve(here)
		if err != nil {
			return nil, err
		}
		item.parent, err = custom.parentItem.Resolve(here)
		if err != nil {
			return nil, err
		}
		items = append(items, item)
	}

	path := p.requestPath(ctx)
	for _, page := range p.pages {
		if page.hiddenFromNavigation || page.resource != nil && page.name != "index" {
			continue
		}
		listed, err := page.registerNavigation.Resolve(here)
		if err != nil {
			return nil, err
		}
		if !listed {
			continue
		}
		allowed, err := resourceAllowed(page.authorize(ctx))
		if err != nil {
			return nil, err
		}
		if !allowed {
			continue
		}
		parent, err := page.navigationParentItem.Resolve(here)
		if err != nil {
			return nil, err
		}
		items = append(items, &navigationItem{
			page: page, sort: page.navigationSort, group: page.navigationGroup, parent: parent,
			Label: cmp.Or(page.navigationLabel, page.localizedTitle(ctx)), URL: pageURL(path, page),
		})
	}

	groups, err := p.groupNavigation(here, items)
	if err != nil || current == nil {
		return groups, err
	}
	for index := range groups {
		group := &groups[index]
		if !current.simple && group.Label != "" {
			settings := NewNavigationGroup(group.Label)
			if group.sort < len(p.groups) {
				settings = p.groups[group.sort]
			}
			collapsible, err := cmp.Or(settings.collapsible, &p.collapsibleNavigationGroups).Resolve(here)
			if err != nil {
				return nil, err
			}
			if !collapsible {
				group.Collapsible = &collapsible
			}
			group.Collapsed, err = settings.collapsed.Resolve(here)
			if err != nil {
				return nil, err
			}
		}
		for _, item := range group.Items {
			if err := item.render(here, current); err != nil {
				return nil, err
			}
		}
	}

	return groups, nil
}

func (i *NavigationItem) resolve(ctx *Context) (*navigationItem, error) {
	if hidden, err := i.hidden.Resolve(ctx); err != nil || hidden {
		return nil, err
	}
	if visible, err := i.visible.Resolve(ctx); err != nil || !visible {
		return nil, err
	}
	label, err := i.label.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	key, err := i.key.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	url, err := i.url.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	sort, err := i.sort.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return &navigationItem{Label: label, Key: cmp.Or(key, label), URL: strings.TrimSpace(url), Custom: true, sort: sort, settings: i}, nil
}

func (p *Panel) groupNavigation(ctx *Context, items []*navigationItem) ([]navigationGroup, error) {
	bySort := func(first, second *navigationItem) int { return cmp.Compare(first.sort, second.sort) }
	slices.SortStableFunc(items, bySort)
	groups := []navigationGroup{{sort: -1}}
	indices := map[string]int{"": 0}
	type reference struct{ group, key string }
	parents := map[reference]*navigationItem{}
	for _, item := range items {
		index, found := indices[item.group]
		if !found {
			index = len(groups)
			indices[item.group] = index
			group := navigationGroup{Label: item.group, sort: len(p.groups)}
			for position, registered := range p.groups {
				if registered.label == group.Label {
					group.sort, group.Icon = position, registered.icon
					break
				}
			}
			groups = append(groups, group)
		}
		if item.parent != "" {
			continue
		}
		groups[index].Items = append(groups[index].Items, item)
		key := item.Key
		if item.page != nil {
			key = item.page.slug
		}
		for _, name := range []string{key, item.Label} {
			ref := reference{item.group, name}
			if parents[ref] == nil {
				parents[ref] = item
			}
		}
		if item.Custom {
			for _, child := range item.settings.childItems {
				resolved, err := child.resolve(ctx)
				if err != nil {
					return nil, err
				}
				if resolved != nil && resolved.URL != "" {
					item.ChildItems = append(item.ChildItems, resolved)
				}
			}
		}
	}

	// References may precede their parents. Explicit children win a sort tie.
	for _, item := range items {
		if item.parent != "" && item.URL != "" {
			if parent := parents[reference{item.group, item.parent}]; parent != nil {
				parent.ChildItems = append(parent.ChildItems, item)
			}
		}
	}
	for index := range groups {
		group := &groups[index]
		group.Items = slices.DeleteFunc(group.Items, func(item *navigationItem) bool {
			return item.URL == "" && len(item.ChildItems) == 0
		})
		for _, item := range group.Items {
			slices.SortStableFunc(item.ChildItems, bySort)
		}
	}
	groups = slices.DeleteFunc(groups, func(group navigationGroup) bool { return len(group.Items) == 0 })
	slices.SortStableFunc(groups, func(first, second navigationGroup) int { return cmp.Compare(first.sort, second.sort) })

	return groups, nil
}

func (i *navigationItem) render(ctx *Context, current *Page) error {
	var badge navigationBadge
	var err error
	if page := i.page; page != nil {
		i.Active = page == current || page.resource != nil && page.resource == current.resource
		i.Icon = page.navigationIcon
		if i.Active {
			i.Icon = cmp.Or(page.activeNavigationIcon, i.Icon)
		}
		badge = page.navigationBadge
	} else {
		settings := i.settings
		i.Active, err = settings.active.Resolve(ctx)
		if err != nil {
			return err
		}
		if i.Active {
			i.Icon, err = settings.activeIcon.Resolve(ctx)
			if err != nil {
				return err
			}
		}
		if i.Icon == "" {
			i.Icon, err = settings.icon.Resolve(ctx)
			if err != nil {
				return err
			}
		}
		i.OpenURLInNewTab, err = settings.openInNewTab.Resolve(ctx)
		if err != nil {
			return err
		}
		i.ExtraAttributes, err = resolveAttributes(ctx, settings.extraAttributes)
		if err != nil {
			return err
		}
		badge = settings.badge
	}

	text, err := badge.value.Resolve(ctx)
	if err != nil {
		return err
	}
	if strings.TrimSpace(text) != "" {
		i.Badge = text
		if badge.color != nil {
			i.BadgeColor, err = badge.color(newContext(ctx, nil), text)
			if err != nil {
				return err
			}
			if i.BadgeColor != "" && !colorName.MatchString(string(i.BadgeColor)) {
				return fmt.Errorf("filament: unsupported navigation badge color [%q]", i.BadgeColor)
			}
		}
		if badge.tooltip != nil {
			i.BadgeTooltip, err = badge.tooltip(newContext(ctx, nil), text)
			if err != nil {
				return err
			}
		}
	}
	for _, child := range i.ChildItems {
		if err := child.render(ctx, current); err != nil {
			return err
		}
	}

	return nil
}

func firstPageURL(groups []navigationGroup) string {
	for _, group := range groups {
		for _, item := range group.Items {
			if item.page != nil {
				return item.URL
			}
			for _, child := range item.ChildItems {
				if child.page != nil {
					return child.URL
				}
			}
		}
	}

	return ""
}
