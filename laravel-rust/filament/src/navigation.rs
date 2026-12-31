//! Page links, custom items and groups in a panel's navigation.

mod item;

use std::sync::Arc;

use serde::Serialize;

pub(crate) use self::item::{Badge, setting};
pub use self::item::{BadgeSetting, NavigationItem};
use self::item::{Entry, ItemProps};
use crate::page::filled;
use crate::props::Prop;
#[cfg(feature = "database")]
use crate::resources::pages::SubNavigationEntry;
use crate::{Context, Page};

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
    collapsed: Prop<bool>,
    collapsible: Option<Prop<bool>>,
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
            collapsed: false.into(),
            collapsible: None,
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

    /// Starts the group collapsed and sets [`Self::collapsible`] to the same condition.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn collapsed(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = setting(condition);
        self.collapsed = condition.clone();
        self.collapsible = Some(condition);
        self
    }

    /// Overrides whether users can collapse this group in the sidebar.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn collapsible(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.collapsible = Some(setting(condition));
        self
    }

    /// Inherits the panel's [`collapsible_navigation_groups`](crate::Panel::collapsible_navigation_groups) setting again.
    #[must_use]
    pub fn without_collapsible(mut self) -> Self {
        self.collapsible = None;
        self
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

/// Links from a resource record page to its resource's other pages for the same record, with
/// at least two links.
#[cfg(feature = "database")]
pub(crate) async fn record_sub_navigation(
    current: &Page,
    context: &Context,
) -> laravel::Result<Vec<GroupProps>> {
    let Some(resource) = &current.resource else {
        return Ok(Vec::new());
    };
    let Some((navigation, link)) = resource
        .sub_navigation
        .as_ref()
        .filter(|_| current.binds_record())
    else {
        return Ok(Vec::new());
    };

    let entries = navigation.resolve(context).await?;
    let mut items = Vec::new();
    for entry in &entries {
        let name = match &entry.0 {
            SubNavigationEntry::Item(item) => {
                items.extend(item.resolve(context).await?);
                continue;
            }
            SubNavigationEntry::Page(name) => name,
        };
        let page = context
            .panel
            .resource_page(&resource.slug, name)
            .filter(|page| page.binds_record())
            .ok_or_else(|| {
                laravel::Error::msg(format!(
                    "record sub-navigation page [{name}] must be a record page of resource [{}]",
                    resource.slug
                ))
            })?;
        let Some((url, bound)) = link(context, page, name).await? else {
            continue;
        };
        if page.registers_navigation.resolve(&bound).await? {
            let active = *name == resource.name;
            items.push(Entry::record_page(page, name, url, active, bound).await?);
        }
    }

    let navigation = Navigation::group(context, items, &[]).await?;
    let links: usize = navigation
        .groups
        .iter()
        .flat_map(|group| &group.items)
        .map(|item| usize::from(item.has_url()) + item.children.len())
        .sum();
    // One remaining entry has nowhere else to go.
    if links < 2 {
        return Ok(Vec::new());
    }
    navigation
        .props(
            current,
            "",
            context,
            &context.panel.collapsible_navigation_groups,
        )
        .await
}

/// A request's visible items, before resolving presentation settings such as badge counts.
pub(crate) struct Navigation<'a> {
    groups: Vec<Group<'a>>,
}

impl<'a> Navigation<'a> {
    pub(crate) async fn resolve(
        context: &Context,
        pages: &'a [Arc<Page>],
        custom: &'a [NavigationItem],
        registered: &'a [NavigationGroup],
    ) -> laravel::Result<Self> {
        let mut items = Vec::new();
        for item in custom {
            if let Some(entry) = item.resolve(context).await? {
                items.push(entry);
            }
        }
        for page in pages {
            // Other resource pages belong to their record's sub-navigation.
            if page
                .resource
                .as_ref()
                .is_none_or(|resource| resource.name == "index")
                && page.registers_navigation.resolve(context).await?
                && page.can_access(context).await?
            {
                items.push(Entry::page(page, context).await?);
            }
        }
        Self::group(context, items, registered).await
    }

    async fn group(
        context: &Context,
        mut items: Vec<Entry<'a>>,
        registered: &'a [NavigationGroup],
    ) -> laravel::Result<Self> {
        // Equal sorts keep registration order, with custom items before pages.
        items.sort_by_key(|item| item.sort);

        let mut groups: Vec<Group<'a>> = Vec::new();
        for mut item in items {
            let label = item.group.take();
            if let Some(group) = groups.iter_mut().find(|group| group.label == label) {
                group.items.push(item);
                continue;
            }
            let position = label.as_ref().map(|label| {
                registered
                    .iter()
                    .position(|group| group.label == *label)
                    .unwrap_or(registered.len())
            });
            groups.push(Group {
                label,
                registered: position.and_then(|index| registered.get(index)),
                position,
                items: vec![item],
            });
        }
        for group in &mut groups {
            group.nest(context).await?;
        }
        groups.retain(|group| !group.items.is_empty());
        groups.sort_by_key(|group| group.position);
        Ok(Self { groups })
    }

    pub(crate) fn first_page(&self) -> Option<&'a Arc<Page>> {
        self.groups
            .iter()
            .flat_map(|group| &group.items)
            .flat_map(|item| std::iter::once(item).chain(&item.children))
            .find_map(Entry::linked_page)
    }

    pub(crate) async fn props(
        self,
        current: &Page,
        path: &str,
        context: &Context,
        collapsible_navigation_groups: &Prop<bool>,
    ) -> laravel::Result<Vec<GroupProps>> {
        let mut groups = Vec::new();
        for group in self.groups {
            let (collapsible, collapsed) = if current.is_simple || group.label.is_none() {
                (None, false)
            } else {
                let collapsible = group
                    .registered
                    .and_then(|group| group.collapsible.as_ref())
                    .unwrap_or(collapsible_navigation_groups)
                    .resolve(context)
                    .await?;
                let collapsed = match group.registered {
                    Some(group) => group.collapsed.resolve(context).await?,
                    None => false,
                };
                ((!collapsible).then_some(false), collapsed)
            };
            let mut items = Vec::new();
            for mut item in group.items {
                let children = std::mem::take(&mut item.children);
                let mut props = item.props(current, path, context).await?;
                for child in children {
                    props
                        .child_items
                        .push(child.props(current, path, context).await?);
                }
                items.push(props);
            }
            groups.push(GroupProps {
                label: group.label,
                icon: group.registered.and_then(|group| group.icon.clone()),
                collapsible,
                collapsed,
                items,
            });
        }
        Ok(groups)
    }
}

struct Group<'a> {
    label: Option<String>,
    registered: Option<&'a NavigationGroup>,
    position: Option<usize>,
    items: Vec<Entry<'a>>,
}

impl Group<'_> {
    async fn nest(&mut self, context: &Context) -> laravel::Result<()> {
        let (mut roots, children): (Vec<_>, Vec<_>) = std::mem::take(&mut self.items)
            .into_iter()
            .partition(|item| item.parent.is_none());
        for root in &mut roots {
            root.resolve_children(context).await?;
        }
        for child in children {
            if let Some(parent) = &child.parent
                && child.has_url()
                && let Some(root) = roots
                    .iter_mut()
                    .find(|item| item.key == *parent || item.label == *parent)
            {
                root.children.push(child);
            }
        }
        roots.retain(|item| item.has_url() || !item.children.is_empty());
        for root in &mut roots {
            root.children.sort_by_key(|child| child.sort);
        }
        self.items = roots;
        Ok(())
    }
}

#[derive(Serialize)]
pub(crate) struct GroupProps {
    #[serde(skip_serializing_if = "Option::is_none")]
    label: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    collapsible: Option<bool>,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    collapsed: bool,
    items: Vec<ItemProps>,
}
