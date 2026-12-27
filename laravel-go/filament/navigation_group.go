package filament

// NavigationGroup is a group of a panel's navigation that
// [Panel.NavigationGroups] registers. Pages join it with
// [Page.NavigationGroup] and its label.
type NavigationGroup struct {
	label       string
	icon        string
	collapsed   Prop[bool]
	collapsible *Prop[bool]
}

// NewNavigationGroup returns a navigation group with this label.
func NewNavigationGroup(label string) *NavigationGroup {
	return &NavigationGroup{label: label}
}

// Icon sets the icon shown beside the group's label, such as
// [HeroiconOutlinedCog6Tooth].
func (g *NavigationGroup) Icon(icon string) *NavigationGroup {
	g.icon = icon

	return g
}

// Collapsed sets whether the group starts collapsed and sets [NavigationGroup.Collapsible]
// to the same condition, even when false.
func (g *NavigationGroup) Collapsed[V bool | func(*Context) (bool, error)](condition V) *NavigationGroup {
	g.collapsed = NewProp[bool](condition)

	return g.Collapsible(condition)
}

// Collapsible overrides whether users can collapse this sidebar group.
func (g *NavigationGroup) Collapsible[V bool | func(*Context) (bool, error)](condition V) *NavigationGroup {
	g.collapsible = new(NewProp[bool](condition))

	return g
}

// WithoutCollapsible restores inheritance from [Panel.CollapsibleNavigationGroups].
func (g *NavigationGroup) WithoutCollapsible() *NavigationGroup {
	g.collapsible = nil

	return g
}
