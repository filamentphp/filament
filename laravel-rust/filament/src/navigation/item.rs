use std::collections::BTreeMap;
use std::fmt;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Map, Value};

use crate::forms::CallbackFuture;
use crate::props::{self, Prop};
use crate::{Color, Context, Page};

/// A custom link or parent registered with [`Panel::navigation_items`](crate::Panel::navigation_items).
/// Settings take fixed values or request callbacks, not form expressions.
#[derive(Clone, Debug)]
pub struct NavigationItem {
    label: Prop<String>,
    key: Prop<String>,
    group: Prop<String>,
    parent: Prop<String>,
    icon: Prop<String>,
    active_icon: Prop<String>,
    sort: Prop<i32>,
    url: Prop<String>,
    open_url_in_new_tab: Prop<bool>,
    visible: Prop<bool>,
    hidden: Prop<bool>,
    active: Prop<bool>,
    badge: Badge,
    children: Vec<Self>,
    extra_attributes: Vec<Prop<BTreeMap<String, Value>>>,
}

impl NavigationItem {
    /// Creates an item with a plain text label.
    #[must_use]
    pub fn new(label: impl Into<Prop<String>>) -> Self {
        Self {
            label: setting(label),
            key: "".into(),
            group: "".into(),
            parent: "".into(),
            icon: "".into(),
            active_icon: "".into(),
            sort: (-1).into(),
            url: "".into(),
            open_url_in_new_tab: false.into(),
            visible: true.into(),
            hidden: false.into(),
            active: false.into(),
            badge: Badge::default(),
            children: Vec::new(),
            extra_attributes: Vec::new(),
        }
    }

    /// Replaces the item's label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.label = setting(label);
        self
    }

    /// Identifies the item independently of its label.
    #[must_use]
    pub fn key(mut self, key: impl Into<Prop<String>>) -> Self {
        self.key = setting(key);
        self
    }

    /// Uses the label as the key again.
    #[must_use]
    pub fn without_key(self) -> Self {
        self.key("")
    }

    /// Joins the navigation group with this label.
    #[must_use]
    pub fn group(mut self, group: impl Into<Prop<String>>) -> Self {
        self.group = setting(group);
        self
    }

    /// Moves the item outside all groups.
    #[must_use]
    pub fn without_group(self) -> Self {
        self.group("")
    }

    /// Nests the link under a key, label or page slug in the same group.
    #[must_use]
    pub fn parent_item(mut self, parent: impl Into<Prop<String>>) -> Self {
        self.parent = setting(parent);
        self
    }

    /// Restores the link as a top-level item.
    #[must_use]
    pub fn without_parent_item(self) -> Self {
        self.parent_item("")
    }

    /// Shows a Heroicon or named icon beside the label.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.icon = setting(icon);
        self
    }

    /// Removes the item's usual icon.
    #[must_use]
    pub fn without_icon(self) -> Self {
        self.icon("")
    }

    /// Replaces the icon while this item is active.
    #[must_use]
    pub fn active_icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.active_icon = setting(icon);
        self
    }

    /// Restores the usual icon while the item is active.
    #[must_use]
    pub fn without_active_icon(self) -> Self {
        self.active_icon("")
    }

    /// Sets the position among pages and links, lowest first. Defaults to `-1`.
    #[must_use]
    pub fn sort(mut self, sort: impl Into<Prop<i32>>) -> Self {
        self.sort = setting(sort);
        self
    }

    /// Restores the default sort position.
    #[must_use]
    pub fn without_sort(self) -> Self {
        self.sort(-1)
    }

    /// Sets a trusted destination without changing whether it opens in a new tab.
    #[must_use]
    pub fn url(mut self, url: impl Into<Prop<String>>) -> Self {
        self.url = setting(url);
        self
    }

    /// Makes this item a heading for its children instead of a link.
    #[must_use]
    pub fn without_url(self) -> Self {
        self.url("")
    }

    /// Whether the link opens in a new tab.
    #[must_use]
    pub fn open_url_in_new_tab(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.open_url_in_new_tab = setting(condition);
        self
    }

    /// Shows the item when the condition holds and it isn't hidden.
    #[must_use]
    pub fn visible(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.visible = setting(condition);
        self
    }

    /// Hides the item even when `visible()` is true.
    #[must_use]
    pub fn hidden(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.hidden = setting(condition);
        self
    }

    /// Marks only this link as current, independently of its children.
    #[must_use]
    pub fn active_when(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.active = setting(condition);
        self
    }

    /// Removes the active check, leaving the link inactive.
    #[must_use]
    pub fn without_active_when(self) -> Self {
        self.active_when(false)
    }

    /// Replaces the badge text and resets its color. Blank text hides the badge.
    #[must_use]
    pub fn badge(mut self, badge: impl Into<Prop<String>>) -> Self {
        self.badge.text = Some(setting(badge));
        self.badge.color = None;
        self
    }

    /// Clears the badge and its color.
    #[must_use]
    pub fn without_badge(mut self) -> Self {
        self.badge.text = None;
        self.badge.color = None;
        self
    }

    /// Sets the badge color. A callback may also receive the resolved badge text.
    #[must_use]
    pub fn badge_color<Kind>(mut self, color: impl BadgeSetting<Color, Kind>) -> Self {
        self.badge.color = Some(color.into_setting());
        self
    }

    /// Restores the default badge color.
    #[must_use]
    pub fn without_badge_color(mut self) -> Self {
        self.badge.color = None;
        self
    }

    /// Sets the tooltip. A callback may also receive the resolved badge text.
    #[must_use]
    pub fn badge_tooltip<Kind>(mut self, tooltip: impl BadgeSetting<String, Kind>) -> Self {
        self.badge.tooltip = Some(tooltip.into_setting());
        self
    }

    /// Removes the badge tooltip.
    #[must_use]
    pub fn without_badge_tooltip(mut self) -> Self {
        self.badge.tooltip = None;
        self
    }

    /// Replaces the child links. Links registered by parent key are sorted alongside them.
    #[must_use]
    pub fn child_items(mut self, items: impl IntoIterator<Item = Self>) -> Self {
        self.children = items.into_iter().collect();
        self
    }

    /// Replaces the item's extra HTML attributes.
    #[must_use]
    pub fn extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.extra_attributes = vec![setting(attributes)];
        self
    }

    /// Adds HTML attributes, joining classes and replacing other names.
    #[must_use]
    pub fn merge_extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.extra_attributes.push(setting(attributes));
        self
    }

    pub(super) async fn resolve(&self, context: &Context) -> laravel::Result<Option<Entry<'_>>> {
        if self.hidden.resolve(context).await? || !self.visible.resolve(context).await? {
            return Ok(None);
        }
        let label = self.label.resolve(context).await?;
        Ok(Some(Entry {
            source: Source::Custom(self, text(&self.url, context).await?),
            key: text(&self.key, context)
                .await?
                .unwrap_or_else(|| label.clone()),
            label,
            sort: self.sort.resolve(context).await?,
            group: text(&self.group, context).await?,
            parent: text(&self.parent, context).await?,
            children: Vec::new(),
        }))
    }
}

pub(crate) fn setting<T: Clone + Send + 'static>(value: impl Into<Prop<T>>) -> Prop<T> {
    let value = value.into();
    assert!(
        !value.is_expression(),
        "navigation settings do not support form expressions"
    );
    value
}

async fn text(value: &Prop<String>, context: &Context) -> laravel::Result<Option<String>> {
    let value = value.resolve(context).await?;
    Ok((!value.trim().is_empty()).then_some(value))
}

/// A color or tooltip, or a callback taking the context and optionally the badge text.
/// `Kind` is inferred.
pub trait BadgeSetting<T, Kind> {
    #[doc(hidden)]
    fn into_setting(self) -> BadgeDetail<T>;
}

impl<T: Clone + Send + 'static, V: Into<Prop<T>>> BadgeSetting<T, ()> for V {
    fn into_setting(self) -> BadgeDetail<T> {
        BadgeDetail::Simple(setting(self))
    }
}

impl<T, F, Fut> BadgeSetting<T, (String,)> for F
where
    F: Fn(Context, String) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<T>> + Send + 'static,
{
    fn into_setting(self) -> BadgeDetail<T> {
        BadgeDetail::WithText(Arc::new(move |context, badge| {
            Box::pin(self(context, badge))
        }))
    }
}

#[doc(hidden)]
#[derive(Clone)]
pub enum BadgeDetail<T> {
    Simple(Prop<T>),
    WithText(Arc<dyn Fn(Context, String) -> CallbackFuture<T> + Send + Sync>),
}

impl<T: Clone + Send + 'static> BadgeDetail<T> {
    async fn resolve(&self, context: &Context, badge: &str) -> laravel::Result<T> {
        match self {
            Self::Simple(prop) => prop.resolve(context).await,
            Self::WithText(callback) => {
                callback(
                    context.with_state(context.state().snapshot()),
                    badge.to_owned(),
                )
                .await
            }
        }
    }
}

impl<T: fmt::Debug> fmt::Debug for BadgeDetail<T> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Simple(prop) => prop.fmt(formatter),
            Self::WithText(_) => formatter.write_str("<callback>"),
        }
    }
}

#[derive(Clone, Debug, Default)]
pub(crate) struct Badge {
    pub(crate) text: Option<Prop<String>>,
    pub(crate) color: Option<BadgeDetail<Color>>,
    pub(crate) tooltip: Option<BadgeDetail<String>>,
}

impl Badge {
    async fn apply(&self, props: &mut ItemProps, context: &Context) -> laravel::Result<()> {
        if let Some(value) = &self.text
            && let Some(badge) = text(value, context).await?
        {
            if let Some(color) = &self.color {
                props.badge_color = Some(color.resolve(context, &badge).await?);
            }
            if let Some(tooltip) = &self.tooltip {
                props.badge_tooltip = Some(tooltip.resolve(context, &badge).await?);
            }
            props.badge = Some(badge);
        }
        Ok(())
    }
}

enum Source<'a> {
    Page(&'a Arc<Page>),
    Custom(&'a NavigationItem, Option<String>),
    /// A resource record page for the current record, with a context bound to that page.
    #[cfg(feature = "database")]
    RecordPage {
        page: &'a Page,
        url: String,
        active: bool,
        context: Box<Context>,
    },
}

pub(super) struct Entry<'a> {
    source: Source<'a>,
    pub(super) key: String,
    pub(super) label: String,
    pub(super) sort: i32,
    pub(super) group: Option<String>,
    pub(super) parent: Option<String>,
    pub(super) children: Vec<Self>,
}

impl<'a> Entry<'a> {
    pub(super) async fn page(page: &'a Arc<Page>, context: &Context) -> laravel::Result<Self> {
        Ok(Self {
            source: Source::Page(page),
            key: page.slug().to_owned(),
            label: page.navigation_label_text(),
            sort: page.navigation_sort_value(),
            group: page.navigation_group_label().map(str::to_owned),
            parent: text(&page.navigation_parent_item, context).await?,
            children: Vec::new(),
        })
    }

    #[cfg(feature = "database")]
    pub(super) async fn record_page(
        page: &'a Page,
        name: &str,
        url: String,
        active: bool,
        context: Context,
    ) -> laravel::Result<Self> {
        Ok(Self {
            key: name.to_owned(),
            label: page.navigation_label_text(),
            sort: page.navigation_sort_value(),
            group: page.navigation_group_label().map(str::to_owned),
            parent: text(&page.navigation_parent_item, &context).await?,
            children: Vec::new(),
            source: Source::RecordPage {
                page,
                url,
                active,
                context: Box::new(context),
            },
        })
    }

    pub(super) fn linked_page(&self) -> Option<&'a Arc<Page>> {
        match self.source {
            Source::Page(page) => Some(page),
            _ => None,
        }
    }

    pub(super) fn has_url(&self) -> bool {
        !matches!(self.source, Source::Custom(_, None))
    }

    pub(super) async fn resolve_children(&mut self, context: &Context) -> laravel::Result<()> {
        if let Source::Custom(item, _) = self.source {
            for child in &item.children {
                if let Some(child) = child.resolve(context).await?
                    && child.has_url()
                {
                    self.children.push(child);
                }
            }
        }
        Ok(())
    }

    pub(super) async fn props(
        self,
        current: &Page,
        path: &str,
        context: &Context,
    ) -> laravel::Result<ItemProps> {
        let mut props = ItemProps {
            label: self.label,
            ..ItemProps::default()
        };
        let (badge, context) = match &self.source {
            Source::Page(page) => {
                props.active = page.slug() == current.slug()
                    || page
                        .resource
                        .as_ref()
                        .zip(current.resource.as_ref())
                        .is_some_and(|(item, current)| item.slug == current.slug);
                props.url = Some(format!("{}/{}", path.trim_end_matches('/'), page.slug()));
                props.icon = page.navigation_icon_name(props.active).map(str::to_owned);
                (&page.navigation_badge, context)
            }
            #[cfg(feature = "database")]
            Source::RecordPage {
                page,
                url,
                active,
                context,
            } => {
                props.active = *active;
                props.url = Some(url.clone());
                props.icon = page.navigation_icon_name(*active).map(str::to_owned);
                (&page.navigation_badge, &**context)
            }
            Source::Custom(item, url) => {
                props.custom = true;
                props.key = Some(self.key);
                props.url = url.clone();
                props.active = item.active.resolve(context).await?;
                if props.active {
                    props.icon = text(&item.active_icon, context).await?;
                }
                if props.icon.is_none() {
                    props.icon = text(&item.icon, context).await?;
                }
                props.open_url_in_new_tab = item.open_url_in_new_tab.resolve(context).await?;
                props.extra_attributes =
                    props::attributes(&item.extra_attributes, None, context, context.state())
                        .await?;
                (&item.badge, context)
            }
        };
        badge.apply(&mut props, context).await?;
        Ok(props)
    }
}

#[derive(Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub(super) struct ItemProps {
    label: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    key: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    url: Option<String>,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    custom: bool,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    open_url_in_new_tab: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon: Option<String>,
    active: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    badge: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    badge_color: Option<Color>,
    #[serde(skip_serializing_if = "Option::is_none")]
    badge_tooltip: Option<String>,
    #[serde(skip_serializing_if = "Map::is_empty")]
    extra_attributes: Map<String, Value>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub(super) child_items: Vec<Self>,
}
