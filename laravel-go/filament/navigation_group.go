package filament

// NavigationGroup is a group of a panel's navigation that
// [Panel.NavigationGroups] registers. Pages join it with
// [Page.NavigationGroup] and its label.
type NavigationGroup struct {
	label string
	icon  string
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
