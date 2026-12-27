//! Navigation: the groups that a panel's navigation puts its pages in.

use crate::page::filled;

/// A group in a panel's navigation, which [`Panel::navigation_groups`] registers. Pages join
/// it by its label, using [`Page::navigation_group`].
///
/// A plain label converts into a group, and so can your own enum:
///
/// ```
/// use filament::Heroicon;
/// use filament::navigation::NavigationGroup;
///
/// enum Group {
///     Settings,
///     Content,
/// }
///
/// impl From<Group> for NavigationGroup {
///     fn from(group: Group) -> Self {
///         match group {
///             Group::Settings => NavigationGroup::new("Settings").icon(Heroicon::OutlinedCog6Tooth),
///             Group::Content => NavigationGroup::new("Content"),
///         }
///     }
/// }
/// ```
///
/// [`Panel::navigation_groups`]: crate::Panel::navigation_groups
/// [`Page::navigation_group`]: crate::Page::navigation_group
#[derive(Clone, Debug)]
pub struct NavigationGroup {
    label: String,
    icon: Option<String>,
}

impl NavigationGroup {
    /// Creates a group with this label, which pages name in [`Page::navigation_group`].
    ///
    /// [`Page::navigation_group`]: crate::Page::navigation_group
    #[must_use]
    pub fn new(label: impl Into<String>) -> Self {
        Self {
            label: label.into(),
            icon: None,
        }
    }

    /// Sets the icon beside the group's label, such as [`Heroicon`] or an icon name.
    ///
    /// [`Heroicon`]: crate::Heroicon
    #[must_use]
    pub fn icon(mut self, icon: impl Into<String>) -> Self {
        self.icon = filled(icon.into());
        self
    }

    pub(crate) fn label(&self) -> &str {
        &self.label
    }

    pub(crate) fn icon_name(&self) -> Option<&str> {
        self.icon.as_deref()
    }
}

impl From<&str> for NavigationGroup {
    fn from(label: &str) -> Self {
        Self::new(label)
    }
}

impl From<String> for NavigationGroup {
    fn from(label: String) -> Self {
        Self::new(label)
    }
}
